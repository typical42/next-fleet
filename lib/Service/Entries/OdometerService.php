<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Entries;

use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Db\OdoReadingMapper;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Exception\RefusedException;
use OCA\NextFleet\Service\Account\ErasureService;
use OCA\NextFleet\Service\Support\Field;
use OCA\NextFleet\Service\Units\ShownUnits;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;

/**
 * The odometer rules of docs/architecture.md#odometer-rules, in the one place that writes a
 * Reading.
 *
 * @psalm-type Drift = array{counter: OdoReading::MAIN|OdoReading::SECOND, table: string, row: string, column: string, before: int|bool|null, after: int|bool|null}
 */
class OdometerService {
	use TTransactional;

	public const OBSERVED = 'observed';
	public const DERIVED = 'derived';

	/** Why reset() refuses: the Reading asks no question it could answer. */
	public const NOT_IN_QUESTION = 'not_in_question';

	/**
	 * The chains a batch() has written to and not settled yet; null outside one.
	 *
	 * @var array<OdoReading::MAIN|OdoReading::SECOND, true>|null
	 */
	private ?array $unsettled = null;

	public function __construct(
		private OdoReadingMapper $readings,
		private VehicleMapper $vehicles,
		private VehicleGate $gate,
		private IDBConnection $db,
		private Publisher $activity,
	) {
	}

	/**
	 * Writes one Reading and re-states the vehicle's odometer around it.
	 *
	 * @param array<string, mixed> $fields
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not log on this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \InvalidArgumentException if a field is not what its column holds
	 */
	public function record(string $userId, string $vehicleUuid, array $fields): OdoReading {
		$vehicle = $this->gate->reach($userId, VehicleAccess::LOG, $vehicleUuid);
		$once = Once::of(
			$fields,
			$this->readings,
			// An Odometer Entry's, not a Reading another Entry wrote.
			static fn (OdoReading $row): bool => $row->getVehicleId() === (int)$vehicle->getId() && $row->getSourceType() === OdoReading::MANUAL,
			static fn (OdoReading $row): OdoReading => $row,
		);

		// Retried on a deadlock (docs/architecture.md#concurrency).
		$written = $once->run(fn (): OdoReading => $this->atomicRetry(function () use ($vehicle, $userId, $fields, $once): OdoReading {
			// Held before the distance is counted from the chain, as settle() asks.
			$this->vehicles->holdUnits($vehicle);
			$once->check();
			ShownUnits::check($vehicle, $fields);

			return $this->add($vehicle, $userId, $fields, $once);
		}, $this->db));
		$this->activity->publish($vehicle, Publisher::ENTRY, ['kind' => 'odometer', 'entry' => $written->getUuid()], $userId);

		return $written;
	}

	/**
	 * What record() writes, for a caller that has reached the vehicle and holds it: an import
	 * writes many under one hold (ImportService).
	 *
	 * @param array<string, mixed> $fields
	 * @param Once<OdoReading>|null $once the client's uuid for the row, if it sent one
	 * @throws \InvalidArgumentException if a field is not what its column holds
	 */
	public function add(Vehicle $vehicle, string $userId, array $fields, ?Once $once = null): OdoReading {
		$readAt = Field::count('read_at', $fields['read_at'] ?? null, Field::MOMENT);
		$readAtOff = Field::offset('read_at_off', $fields['read_at_off'] ?? null);
		$counter = self::counterOf($vehicle, $fields['counter'] ?? null);
		[$value, $origin] = $this->entryReadingValue((int)$vehicle->getId(), $counter, $readAt, $fields);

		return $this->write($vehicle, $userId, $readAt, $readAtOff, $value, $origin, $counter, OdoReading::MANUAL, null, $once);
	}

	/**
	 * Runs many add() and followEntry() writes on one vehicle and settles each chain they touched
	 * once, after the last (docs/architecture.md#import). The Readings handed back meanwhile are as
	 * inserted, their flags not yet decided; update() and restore() cannot run inside, since they
	 * pick their row out of a settled chain.
	 *
	 * Inside the transaction that holds the vehicle, so nobody reads a chain left unsettled. A
	 * write that throws settles nothing; the rollback takes it.
	 *
	 * @template T
	 * @param \Closure(): T $writes
	 * @return T
	 */
	public function batch(Vehicle $vehicle, \Closure $writes): mixed {
		$this->unsettled = [];
		try {
			$done = $writes();
			// Filled by the writes, which Psalm does not follow into the closure.
			/** @var array<OdoReading::MAIN|OdoReading::SECOND, true> $unsettled */
			$unsettled = $this->unsettled;
			$chains = array_keys($unsettled);
		} finally {
			$this->unsettled = null;
		}
		foreach ($chains as $counter) {
			$this->settle($vehicle, $counter);
		}

		return $done;
	}

	/**
	 * Corrects one Odometer Entry in place: the number somebody read, the moment and the counter.
	 * A number, not a distance - what is corrected is what the dashboard said, so the row becomes
	 * Observed. Every chain the Reading was on or is now on is settled again.
	 *
	 * @param array<string, mixed> $fields
	 * @param int $expectedUpdatedAt the `updated_at` the client read
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not edit this Odometer Entry
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if it is no Odometer Entry on this vehicle
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if it has changed since
	 * @throws \InvalidArgumentException if a field is not what its column holds
	 */
	public function update(string $userId, string $vehicleUuid, string $readingUuid, int $expectedUpdatedAt, array $fields): OdoReading {
		$vehicle = $this->gate->reach($userId, VehicleAccess::LOG, $vehicleUuid);

		$readAt = Field::count('read_at', $fields['read_at'] ?? null, Field::MOMENT);
		$readAtOff = Field::offset('read_at_off', $fields['read_at_off'] ?? null);
		$value = Field::count('value', $fields['value'] ?? null, Field::COUNTER);

		// Looked up inside the transaction: a replay starts from the row as stored, not one a
		// rolled-back attempt stamped.
		return $this->atomicRetry(function () use ($userId, $vehicle, $readingUuid, $expectedUpdatedAt, $readAt, $readAtOff, $value, $fields): OdoReading {
			$this->vehicles->holdUnits($vehicle);
			$reading = self::entry($this->readings->findOnVehicle((int)$vehicle->getId(), $readingUuid));
			$this->gate->change($userId, VehicleAccess::EDIT, $vehicle, $reading->getCreatedBy());
			ShownUnits::check($vehicle, $fields);
			$was = $reading->getCounter();
			$counter = self::counterOf($vehicle, $fields['counter'] ?? null, $was);

			self::renumber($reading, $value, $counter);
			$reading->setReadAt($readAt);
			$reading->setReadAtOff($readAtOff);
			$reading->setOrigin(self::OBSERVED);
			$reading->setCounter($counter);
			$this->readings->updateChecked($reading, $expectedUpdatedAt);

			if ($was !== $counter) {
				$this->settle($vehicle, $was);
			}

			return $this->settleAndFind($vehicle, $counter, $reading->getUuid());
		}, $this->db);
	}

	/**
	 * Soft-deletes one Odometer Entry, and answers with the token the undo is checked against. No
	 * audit row: Logbook Mode covers trips only (docs/architecture.md#logbook-mode).
	 *
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not delete this Odometer Entry
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if it is no Odometer Entry on this vehicle
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if it has changed since
	 */
	public function delete(string $userId, string $vehicleUuid, string $readingUuid, int $expectedUpdatedAt): OdoReading {
		$vehicle = $this->gate->reach($userId, VehicleAccess::LOG, $vehicleUuid);

		return $this->atomicRetry(function () use ($userId, $vehicle, $readingUuid, $expectedUpdatedAt): OdoReading {
			$this->vehicles->hold((int)$vehicle->getId());
			$reading = self::entry($this->readings->findAnyOnVehicle((int)$vehicle->getId(), $readingUuid));
			$this->gate->change($userId, VehicleAccess::DELETE, $vehicle, $reading->getCreatedBy());

			return $reading->getDeletedAt() !== null ? $reading : $this->remove($vehicle, $reading, $expectedUpdatedAt);
		}, $this->db);
	}

	/**
	 * What delete() writes, for a caller that holds the vehicle and found the Odometer Entry on it:
	 * undoing an import takes back many under one hold. Inside a batch() too: unlike restore(), it
	 * picks nothing out of the chain.
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the Reading is no Odometer Entry
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if it has changed since
	 */
	public function remove(Vehicle $vehicle, OdoReading $reading, int $expectedUpdatedAt): OdoReading {
		$deleted = $this->readings->softDelete(self::entry($reading), $expectedUpdatedAt);
		$this->settle($vehicle, $deleted->getCounter());

		return $deleted;
	}

	/**
	 * Undo, on the token the delete answered with (TripService::restore()).
	 *
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not delete this Odometer Entry
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if it is no Odometer Entry on this vehicle
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if it has changed since, or was never deleted
	 */
	public function restore(string $userId, string $vehicleUuid, string $readingUuid, int $expectedUpdatedAt): OdoReading {
		$vehicle = $this->gate->reach($userId, VehicleAccess::LOG, $vehicleUuid);

		return $this->atomicRetry(function () use ($userId, $vehicle, $readingUuid, $expectedUpdatedAt): OdoReading {
			$this->vehicles->hold((int)$vehicle->getId());
			$reading = self::entry($this->readings->findAnyOnVehicle((int)$vehicle->getId(), $readingUuid));
			$this->gate->change($userId, VehicleAccess::DELETE, $vehicle, $reading->getCreatedBy());
			$back = $this->readings->restoreChecked($reading, $expectedUpdatedAt);

			return $this->settleAndFind($vehicle, $back->getCounter(), $back->getUuid());
		}, $this->db);
	}

	/**
	 * The answer "the counter was replaced" to a Reading the chain questions (rule 3): it becomes a
	 * `reset`, stands, and starts a new segment. Any Entry's Reading, by whoever may change that
	 * Entry. Only one somebody read: a derived Reading in question is the app's arithmetic,
	 * contradicted, and no counter was swapped under it.
	 *
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not edit the Entry
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if no live Reading on this vehicle has the uuid
	 * @throws RefusedException `not_in_question` when the Reading asks no such question
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if it has changed since
	 */
	public function reset(string $userId, string $vehicleUuid, string $readingUuid, int $expectedUpdatedAt): OdoReading {
		$vehicle = $this->gate->reach($userId, VehicleAccess::LOG, $vehicleUuid);

		return $this->atomicRetry(function () use ($userId, $vehicle, $readingUuid, $expectedUpdatedAt): OdoReading {
			$this->vehicles->hold((int)$vehicle->getId());
			$reading = $this->readings->findOnVehicle((int)$vehicle->getId(), $readingUuid);
			$this->gate->change($userId, VehicleAccess::EDIT, $vehicle, $reading->getCreatedBy());
			if (!$reading->getFlagged() || $reading->getOrigin() !== self::OBSERVED) {
				throw new RefusedException('only a reading in question that somebody read can be a reset', self::NOT_IN_QUESTION);
			}

			$reading->setKind(OdoReading::RESET);
			$this->readings->updateChecked($reading, $expectedUpdatedAt);

			return $this->settleAndFind($vehicle, $reading->getCounter(), $reading->getUuid());
		}, $this->db);
	}

	/**
	 * The Reading, where it is an Odometer Entry. One a trip, a fill-up or a maintenance record
	 * wrote belongs to that Entry and moves with it (rule 5); editing it here would leave the two
	 * saying different things. Not found rather than refused, as a Reading on another vehicle is.
	 *
	 * @throws DoesNotExistException
	 */
	private static function entry(OdoReading $reading): OdoReading {
		if ($reading->getSourceType() !== OdoReading::MANUAL) {
			throw new DoesNotExistException('reading ' . $reading->getUuid() . ' is not an Odometer Entry');
		}

		return $reading;
	}

	/**
	 * Which chain an Odometer Entry reads (rule 4): `main` unless the request names the engine
	 * hours of a vehicle that counts them. A trip never asks - it is on `main` by definition.
	 *
	 * An edit that names none keeps the chain the Entry is on, as does one naming it again: once
	 * hours are switched off the sheet asks for no counter, and an hour Reading moved onto `main`
	 * would cache hours as the vehicle's km.
	 *
	 * @param OdoReading::MAIN|OdoReading::SECOND|null $stored the Entry's chain; null for a new one
	 * @return OdoReading::MAIN|OdoReading::SECOND
	 * @throws \InvalidArgumentException
	 */
	private static function counterOf(Vehicle $vehicle, mixed $counter, ?string $stored = null): string {
		if ($counter === null || $counter === '') {
			return $stored ?? OdoReading::MAIN;
		}
		$counters = $vehicle->getSecondUnit() === null && $stored !== OdoReading::SECOND
			? [OdoReading::MAIN]
			: [OdoReading::MAIN, OdoReading::SECOND];

		return Field::word('counter', $counter, $counters) === OdoReading::SECOND
			? OdoReading::SECOND
			: OdoReading::MAIN;
	}

	/**
	 * The one Reading a Trip writes, at the moment it ended, on the main chain (rules 4 and 5).
	 * `start_odo` is a claim about the counter and never a Reading.
	 *
	 * The vehicle is passed in, not looked up: the caller reached it through
	 * `VehicleGate::reach`, and a second gate here would be a second place to forget one.
	 *
	 * @throws \InvalidArgumentException if the trip ended on neither a counter nor a distance
	 */
	public function fromTrip(Vehicle $vehicle, Trip $trip): OdoReading {
		[$value, $origin] = $this->tripReadingValue($vehicle, $trip, null);

		return $this->write(
			$vehicle,
			$trip->getCreatedBy(),
			$trip->getEndedAt(),
			$trip->getEndedAtOff(),
			$value,
			$origin,
			OdoReading::MAIN,
			OdoReading::TRIP,
			(int)$trip->getId(),
		);
	}

	/**
	 * The Readings of a fill-up or a maintenance record, brought in line with it as it now stands:
	 * one Observed Reading per counter it states, none without, and none while it is deleted
	 * (rule 5). Called after every write to the Entry - its creation, an edit, a delete and its
	 * undo. A Reading keeps its row through all of it; only a counter the Entry never stated gets
	 * a new one.
	 *
	 * The caller has reached and held the vehicle, as for fromTrip().
	 *
	 * @param string $author the Entry's author, who owns a Reading it writes, as fromTrip()'s does
	 * @param string $writer who writes the Entry now; owns what it writes where the author is erased (owner())
	 * @param OdoReading::ENERGY|OdoReading::MAINTENANCE $sourceType
	 * @param bool $fresh the Entry was inserted just now, so it has no Reading to look for
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if a Reading is not as it was read
	 */
	public function followEntry(
		Vehicle $vehicle,
		string $author,
		string $writer,
		string $sourceType,
		int $sourceId,
		int $readAt,
		int $readAtOff,
		?int $odo,
		?int $secondOdo,
		bool $deleted,
		bool $fresh = false,
	): void {
		$written = $fresh ? [] : $this->readings->findAnyForSource((int)$vehicle->getId(), $sourceType, $sourceId);
		$owner = self::owner($author, $writer);

		foreach ([OdoReading::MAIN => $odo, OdoReading::SECOND => $secondOdo] as $counter => $value) {
			$own = array_values(array_filter(
				$written,
				static fn (OdoReading $reading): bool => $reading->getCounter() === $counter,
			));
			$newest = $own === [] ? null : end($own);
			$wanted = $deleted ? null : $value;

			if ($newest === null) {
				if ($wanted !== null) {
					$this->write($vehicle, $owner, $readAt, $readAtOff, $wanted, self::OBSERVED, $counter, $sourceType, $sourceId);
				}
				continue;
			}

			$live = $newest->getDeletedAt() === null;
			if ($wanted === null) {
				if ($live) {
					$this->readings->softDelete($newest, $newest->getUpdatedAt());
					$this->settle($vehicle, $counter);
				}
				continue;
			}

			$changed = [$newest->getValue(), $newest->getReadAt(), $newest->getReadAtOff()] !== [$wanted, $readAt, $readAtOff];
			if (!$live || $changed) {
				$this->answerable($newest, $owner);
			}
			if (!$live) {
				$this->readings->restoreChecked($newest, $newest->getUpdatedAt());
			}
			if ($changed) {
				self::renumber($newest, $wanted);
				$newest->setReadAt($readAt);
				$newest->setReadAtOff($readAtOff);
				$this->readings->updateChecked($newest, $newest->getUpdatedAt());
			} elseif ($live) {
				continue;
			}
			$this->settle($vehicle, $counter);
		}
	}

	/**
	 * Who a Reading an Entry's write leaves standing belongs to, and so who may answer the
	 * questions it raises (reset()): the Entry's author, or the writer where the author is erased,
	 * since a pseudonym is nobody's to answer (docs/architecture.md#odometer-rules, rule 5).
	 */
	private static function owner(string $author, string $writer): string {
		return ErasureService::isPseudonym($author) ? $writer : $author;
	}

	/**
	 * A Reading an Entry's write brings back or restates asks its questions again, so one left
	 * under a pseudonym passes to owner() first. One under a live account stays where it is.
	 */
	private function answerable(OdoReading $reading, string $owner): void {
		if ($reading->getCreatedBy() !== $owner && ErasureService::isPseudonym($reading->getCreatedBy())) {
			$this->readings->reown($reading, $owner);
		}
	}

	/**
	 * The counters a fill-up or a maintenance record was posted with, `odo` and `second_odo`, each
	 * null when not given - what followEntry() takes.
	 *
	 * Hours left out are kept: a sheet hides them while the vehicle counts none, and the vehicle
	 * may count them again by the time it saves. A vehicle that counts no engine hours keeps them
	 * on a null too: the field is not the editor's to empty, and switching hours on again shows
	 * them as they were (docs/architecture.md#odometer-rules, rule 4).
	 *
	 * @param array<string, mixed> $fields
	 * @param ?int $storedSecond the hours the Entry holds; null for a new one
	 * @return array{?int, ?int}
	 * @throws \InvalidArgumentException if a counter is not one, or names a chain the vehicle lacks
	 */
	public static function entryCounters(Vehicle $vehicle, array $fields, ?int $storedSecond = null): array {
		$odo = Field::read('odo', 'count', Field::COUNTER, $fields['odo'] ?? null);
		if (!array_key_exists('second_odo', $fields)) {
			return [is_int($odo) ? $odo : null, $storedSecond];
		}
		$secondOdo = Field::read('second_odo', 'count', Field::COUNTER, $fields['second_odo']);
		$secondOdo = is_int($secondOdo) ? $secondOdo : null;
		if ($vehicle->getSecondUnit() === null) {
			// Refused as an Odometer Entry naming the hour counter is (counterOf()): a new number
			// would be a Reading on a chain the vehicle does not have.
			if ($secondOdo !== null && $secondOdo !== $storedSecond) {
				throw new \InvalidArgumentException('second_odo is for a vehicle that counts engine hours');
			}
			$secondOdo = $storedSecond;
		}

		return [is_int($odo) ? $odo : null, $secondOdo];
	}

	/**
	 * What a trip's Reading holds, and where the number came from.
	 *
	 * @param ?int $own the trip's own Reading, which a distance never counts from
	 * @return array{int, string}
	 * @throws \InvalidArgumentException if the trip ended on neither a counter nor a distance
	 */
	private function tripReadingValue(Vehicle $vehicle, Trip $trip, ?int $own): array {
		$endOdo = $trip->getEndOdo();
		$distance = $trip->getDistance();
		if ($endOdo !== null) {
			return [$endOdo, self::OBSERVED];
		}
		if ($distance !== null) {
			// Counted from where the vehicle stood when the journey began, and not from
			// `start_odo`: that one is the driver's claim, and rule 6 counts from a Reading.
			return [$this->derivedValue((int)$vehicle->getId(), OdoReading::MAIN, $trip->getStartedAt(), $distance, $own), self::DERIVED];
		}

		throw new \InvalidArgumentException('a trip writes its Reading off a counter or a distance');
	}

	/**
	 * An edited trip's Reading, restated only as far as the edit reached (rules 5 and 6). Its date
	 * follows the journey's end; its number is counted again only when what it was counted from
	 * changed, since a recount would move it off an Entry typed in since.
	 *
	 * The Reading keeps its row; the checked write is against the Reading as read here: nothing
	 * else writes it, and the token the client holds is the trip's, spent on the trip itself.
	 *
	 * @param string $writer who edits the trip; owns the Reading where the author is erased (owner())
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if the Reading is not as it was read
	 */
	public function followEdit(Vehicle $vehicle, Trip $was, Trip $trip, string $writer): void {
		$recount = self::basis($was) !== self::basis($trip);
		if (!$recount && [$was->getEndedAt(), $was->getEndedAtOff()] === [$trip->getEndedAt(), $trip->getEndedAtOff()]) {
			return;
		}

		$reading = $this->readings->findAnyForTrip((int)$vehicle->getId(), (int)$trip->getId());
		if ($reading === null) {
			throw new \RuntimeException('the trip has no Reading of its own to follow it');
		}

		$this->answerable($reading, self::owner($trip->getCreatedBy(), $writer));
		$reading->setReadAt($trip->getEndedAt());
		$reading->setReadAtOff($trip->getEndedAtOff());
		if ($recount) {
			[$value, $origin] = $this->tripReadingValue($vehicle, $trip, (int)$reading->getId());
			self::renumber($reading, $value);
			$reading->setOrigin($origin);
		}
		$this->readings->updateChecked($reading, $reading->getUpdatedAt());

		$this->settle($vehicle, OdoReading::MAIN);
	}

	/**
	 * A new number on a Reading, or the same one on the other counter. An answered reset was the
	 * answer for the number it had on its counter, so either change asks the question afresh
	 * (rule 3).
	 *
	 * @param OdoReading::MAIN|OdoReading::SECOND|null $counter null where the counter cannot change
	 */
	private static function renumber(OdoReading $reading, int $value, ?string $counter = null): void {
		if ($reading->getValue() !== $value || ($counter !== null && $reading->getCounter() !== $counter)) {
			$reading->setKind(OdoReading::READING);
		}
		$reading->setValue($value);
	}

	/**
	 * What a trip's number is counted from (rules 5 and 6): the counter it ended on, or the
	 * distance and the moment it began.
	 *
	 * @return list<int|null>
	 */
	private static function basis(Trip $trip): array {
		return [$trip->getEndOdo(), $trip->getDistance(), $trip->getStartedAt()];
	}

	/**
	 * The insert every Reading goes through, and the restating that follows it. Where the numbers
	 * came from is the caller's to say.
	 *
	 * @param OdoReading::MAIN|OdoReading::SECOND $counter
	 * @param Once<OdoReading>|null $once an Odometer Entry's client uuid
	 */
	private function write(
		Vehicle $vehicle,
		string $userId,
		int $readAt,
		int $readAtOff,
		int $value,
		string $origin,
		string $counter,
		string $sourceType,
		?int $sourceId,
		?Once $once = null,
	): OdoReading {
		$reading = new OdoReading();
		$once?->stamp($reading);
		$reading->setVehicleId((int)$vehicle->getId());
		$reading->setCreatedBy($userId);
		$reading->setReadAt($readAt);
		$reading->setReadAtOff($readAtOff);
		$reading->setValue($value);
		// A client never picks the word: `reset` is the answer reset() writes.
		$reading->setKind(OdoReading::READING);
		$reading->setOrigin($origin);
		$reading->setFlagged(false);
		$reading->setSourceType($sourceType);
		$reading->setSourceId($sourceId);
		$reading->setCounter($counter);

		$written = $this->readings->insert($reading);
		if ($this->unsettled !== null) {
			$this->unsettled[$counter] = true;

			return $written;
		}

		return $this->settleAndFind($vehicle, $counter, $written->getUuid());
	}

	/**
	 * The Reading a trip left on the counter follows that trip into the trash and back out of it
	 * (rule 5), deleted exactly when its trip is.
	 *
	 * The checked write is against the Reading as just read, because nothing else writes a
	 * Reading's `deleted_at`: the token a client holds is the trip's, and the caller has already
	 * spent it on the trip itself.
	 *
	 * @param string $writer who voids or restores the trip; owns a restored Reading where the author is erased (owner())
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if the Reading is not as it was read
	 */
	public function followTrip(Vehicle $vehicle, Trip $trip, string $writer): void {
		$reading = $this->readings->findAnyForTrip((int)$vehicle->getId(), (int)$trip->getId());
		if ($reading === null) {
			throw new \RuntimeException('the trip has no Reading of its own to follow it');
		}

		if ($trip->getDeletedAt() === null) {
			$this->answerable($reading, self::owner($trip->getCreatedBy(), $writer));
			$this->readings->restoreChecked($reading, $reading->getUpdatedAt());
		} else {
			$this->readings->softDelete($reading, $reading->getUpdatedAt());
		}

		$this->settle($vehicle, OdoReading::MAIN);
	}

	/**
	 * One vehicle's odometer, oldest first - the order the timeline reads in
	 * (docs/ui.md#one-timeline-not-a-tab-per-table) - each Reading naming the Entry that wrote it.
	 *
	 * @return list<OdoReading>
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not see this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 */
	public function list(string $userId, string $vehicleUuid): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::VIEW, $vehicleUuid);
		$readings = $this->readings->findAllForVehicle((int)$vehicle->getId());
		$this->readings->nameSources($readings);

		return $readings;
	}

	/**
	 * settle() for the main chain once its numbers changed in place: a unit change converts each
	 * Reading alone, and two that differed may now read the same (UnitChange).
	 */
	public function settleMain(Vehicle $vehicle): void {
		$this->settle($vehicle, OdoReading::MAIN);
	}

	/**
	 * The chain as it now stands, and the row the caller just wrote picked back out of it.
	 *
	 * @param OdoReading::MAIN|OdoReading::SECOND $counter
	 */
	private function settleAndFind(Vehicle $vehicle, string $counter, string $uuid): OdoReading {
		foreach ($this->settle($vehicle, $counter) as $reading) {
			if ($reading->getUuid() === $uuid) {
				return $reading;
			}
		}

		throw new \RuntimeException('the reading just written is not among the vehicle\'s');
	}

	/**
	 * Reads one counter's whole chain back, decides every flag from scratch and caches the newest
	 * value on the vehicle: `odo_value` for the main chain, `second_value` for the hours. Only the
	 * chain the write touched - the other holds no Reading that could flag against it (rule 4).
	 * The caller holds VehicleMapper::hold() from before it read or wrote anything (rule 2).
	 *
	 * The whole chain, not a window around the row that changed: a bounded pass has to know how
	 * far a contradiction can reach backwards, and getting that wrong is silent. So a Reading
	 * leaving the chain settles it as one arriving does - a flag it put on its neighbours goes
	 * with it.
	 *
	 * Inside a batch() it only notes the chain, which the batch settles at its end.
	 *
	 * The flags and the cache are settled, never a value: a derived row whose base was voided
	 * keeps the number it was counted with, since rule 6 corrects no derived value and a
	 * recomputed one would be a counter nobody ever read.
	 *
	 * @param OdoReading::MAIN|OdoReading::SECOND $counter
	 * @return list<OdoReading> the chain the caller's write left behind
	 */
	private function settle(Vehicle $vehicle, string $counter): array {
		if ($this->unsettled !== null) {
			$this->unsettled[$counter] = true;

			return [];
		}
		['readings' => $readings, 'flags' => $flags, 'newest' => $newest] = $this->settledChain((int)$vehicle->getId(), $counter);

		foreach ($flags as $index => $flagged) {
			if ($readings[$index]->getFlagged() !== $flagged) {
				$this->readings->flag($readings[$index], $flagged);
			}
		}

		if ($counter === OdoReading::MAIN) {
			$this->vehicles->cacheOdoValue((int)$vehicle->getId(), $newest);
		} else {
			$this->vehicles->cacheSecondValue((int)$vehicle->getId(), $newest);
		}

		return $readings;
	}

	/**
	 * Settles both chains of one vehicle, live or deleted, as a write's settle() would, and answers
	 * with what that changed. For `occ nextfleet:recompute`: every write already settles, so drift
	 * means a row was written behind the services' back. No reach: the caller is the admin.
	 *
	 * @param bool $dryRun answer what would change, and write nothing
	 * @return list<Drift>
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the vehicle's row is gone
	 */
	public function recompute(Vehicle $vehicle, bool $dryRun): array {
		if ($dryRun) {
			return $this->drift($vehicle);
		}

		return $this->atomicRetry(function () use ($vehicle): array {
			$this->vehicles->hold((int)$vehicle->getId());
			$drift = $this->drift($vehicle);
			$counters = [];
			foreach ($drift as $change) {
				$counters[$change['counter']] = true;
			}
			foreach (array_keys($counters) as $counter) {
				$this->settle($vehicle, $counter);
			}

			return $drift;
		}, $this->db);
	}

	/**
	 * Each flag and cache that settling the vehicle's chains would change, written nowhere: the
	 * stored value against what settle() would leave. `occ nextfleet:check` reports it.
	 *
	 * @return list<Drift>
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the vehicle's row is gone
	 */
	public function drift(Vehicle $vehicle): array {
		// The caches as they stand now, not as the caller read them: a check over every vehicle
		// reads the list long before it reaches the last one, and a write in between moves them.
		$vehicle = $this->vehicles->findAnyById((int)$vehicle->getId());
		$drift = [];
		foreach ([OdoReading::MAIN => 'odo_value', OdoReading::SECOND => 'second_value'] as $counter => $column) {
			['readings' => $readings, 'flags' => $flags, 'newest' => $newest] = $this->settledChain((int)$vehicle->getId(), $counter);
			foreach ($flags as $index => $flagged) {
				if ($readings[$index]->getFlagged() !== $flagged) {
					$drift[] = ['counter' => $counter, 'table' => 'fleet_odo_readings', 'row' => $readings[$index]->getUuid(), 'column' => 'flagged', 'before' => !$flagged, 'after' => $flagged];
				}
			}
			$cached = $counter === OdoReading::MAIN ? $vehicle->getOdoValue() : $vehicle->getSecondValue();
			if ($cached !== $newest) {
				$drift[] = ['counter' => $counter, 'table' => 'fleet_vehicles', 'row' => $vehicle->getUuid(), 'column' => $column, 'before' => $cached, 'after' => $newest];
			}
		}

		return $drift;
	}

	/**
	 * What settle() leaves on one chain, written nowhere: the chain, the flag each of its Readings
	 * should carry, and the value the vehicle should cache.
	 *
	 * @param OdoReading::MAIN|OdoReading::SECOND $counter
	 * @return array{readings: list<OdoReading>, flags: list<bool>, newest: ?int}
	 */
	private function settledChain(int $vehicleId, string $counter): array {
		$readings = $this->readings->findChain($vehicleId, $counter);

		return [
			'readings' => $readings,
			'flags' => $this->flags($readings),
			'newest' => $readings === [] ? null : end($readings)->getValue(),
		];
	}

	/**
	 * What the Reading holds, and where the number came from: the counter as somebody read it,
	 * or the newest reading before this moment plus the distance driven since (rule 6). Which of
	 * the two it is stays the service's to say - `origin` is not a field a client fills in.
	 *
	 * @param OdoReading::MAIN|OdoReading::SECOND $counter
	 * @param array<string, mixed> $fields
	 * @return array{int, string}
	 * @throws \InvalidArgumentException
	 */
	private function entryReadingValue(int $vehicleId, string $counter, int $readAt, array $fields): array {
		$distance = $fields['distance'] ?? null;
		$given = $fields['value'] ?? null;
		if ($distance === null || $distance === '') {
			return [Field::count('value', $given, Field::COUNTER), self::OBSERVED];
		}
		if ($given !== null && $given !== '') {
			// The sheet toggles between the two (docs/ui.md#the-entry-sheet-in-detail). Preferring
			// either would throw away a number the other one contradicts, which is the opposite of
			// what rule 6 asks.
			throw new \InvalidArgumentException('a reading is a value or a distance, not both');
		}

		return [$this->derivedValue($vehicleId, $counter, $readAt, Field::count('distance', $distance, Field::COUNTER)), self::DERIVED];
	}

	/**
	 * Rule 6's arithmetic, in the one place that does it: the newest reading on the same counter at
	 * or before the moment the distance started running, plus the distance. An Odometer Entry
	 * counts from the moment it was read at, a Trip from the moment it set off.
	 *
	 * @param OdoReading::MAIN|OdoReading::SECOND $counter
	 * @param ?int $own the Reading being restated, if any: an edited trip moved past its old end
	 *                  would otherwise find its own Reading before its new start
	 * @throws \InvalidArgumentException if the chain has no reading that early
	 */
	private function derivedValue(int $vehicleId, string $counter, int $from, int $distance, ?int $own = null): int {
		$base = $this->readings->findNewestAtOrBefore($vehicleId, $counter, $from, $own);
		if ($base === null) {
			// Adding a distance to nothing would invent a counter that starts at the distance.
			throw new \InvalidArgumentException('distance has no earlier reading to count from');
		}

		return $base->getValue() + $distance;
	}

	/**
	 * Which of these readings contradict the one before them (rule 3). Decided over the whole
	 * chain and not against the newest row, because a Reading entered late lands between two
	 * that were already there.
	 *
	 * @param list<OdoReading> $readings
	 * @return list<bool>
	 */
	private function flags(array $readings): array {
		$flags = array_fill(0, count($readings), false);

		for ($i = 1; $i < count($readings); $i++) {
			// An answered reset is a new counter: nothing before it can contradict it.
			if ($readings[$i]->getKind() === OdoReading::RESET
				|| $readings[$i]->getValue() >= $readings[$i - 1]->getValue()) {
				continue;
			}
			if ($readings[$i]->getOrigin() !== self::OBSERVED) {
				$flags[$i] = true;
				continue;
			}

			// A number somebody read beats the ones the app computed (rule 6), so the flag goes
			// on every derived row it contradicts, back to the last row it does not.
			for ($j = $i - 1;
				$j >= 0
				&& $readings[$j]->getOrigin() === self::DERIVED
				&& $readings[$j]->getValue() > $readings[$i]->getValue();
				$j--) {
				$flags[$j] = true;
			}

			// Discrediting those says nothing about the reading itself: it is in question when
			// it is still below the last row that stands, which is where the walk stopped.
			$flags[$i] = $j >= 0 && $readings[$j]->getValue() > $readings[$i]->getValue();
		}

		return $flags;
	}
}
