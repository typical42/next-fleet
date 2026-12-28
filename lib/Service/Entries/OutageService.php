<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Entries;

use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\Outage;
use OCA\NextFleet\Db\OutageMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Exception\OutageConflictException;
use OCA\NextFleet\Exception\RefusedException;
use OCA\NextFleet\Exception\StaleUpdateException;
use OCA\NextFleet\Service\Reminders\OutageNotices;
use OCA\NextFleet\Service\Reminders\UserZone;
use OCA\NextFleet\Service\Support\Field;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * A vehicle's Status and the Outages behind it (CONTEXT.md): the open Outage is the Status, and a
 * vehicle without one is Ready. Whoever edits the vehicle writes them, whoever sees it reads them.
 *
 * One Outage is open at a time and none overlap. Both are checked under the vehicle's hold: no
 * index says either on every database.
 *
 * @psalm-import-type NextFleetOutage from \OCA\NextFleet\ResponseDefinitions
 */
class OutageService {
	use TTransactional;

	/** The refusals a client words (RefusedException). */
	public const DISPOSED = 'disposed';
	public const IN_FUTURE = 'in_future';
	public const SAME_STATUS = 'same_status';
	public const ENDS_BEFORE_START = 'ends_before_start';
	public const ENDED = 'ended';

	public function __construct(
		private OutageMapper $outages,
		private VehicleGate $gate,
		private VehicleMapper $vehicles,
		private ITimeFactory $time,
		private IDBConnection $db,
		private UserZone $zones,
		private OutageNotices $notices,
		private Publisher $publisher,
	) {
	}

	/**
	 * The vehicle's outages, the newest first.
	 *
	 * @return list<NextFleetOutage>
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not see the vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 */
	public function list(string $userId, string $vehicleUuid): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::VIEW, $vehicleUuid);

		return array_map(static fn (Outage $outage): array => $outage->jsonSerialize(), $this->outages->findOf((int)$vehicle->getId()));
	}

	/**
	 * Starts an outage. On a vehicle that has one open, `replaces` names that one and `updated_at`
	 * is its token: it ends at the moment the new one starts. Without them the open one is a
	 * conflict, so nobody ends a stay they have not seen. The bookers it affects are told
	 * (OutageNotices).
	 *
	 * @param array<string, mixed> $fields `status` and `started_at_off`; optional `started_at` (left out, now), `started_at_tz`, `expected_back`, `workshop`, `note`, `replaces` with `updated_at`, `client_uuid`
	 * @return NextFleetOutage
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not edit the vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws RefusedException if the vehicle is disposed of, has this Status already, or the start is in the future
	 * @throws OutageConflictException if another outage is open, or covers part of the span
	 * @throws StaleUpdateException if the outage to replace is not the open one as the client read it
	 * @throws \InvalidArgumentException if a field is not what its column holds
	 */
	public function set(string $userId, string $vehicleUuid, array $fields): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::EDIT, $vehicleUuid);
		$vehicleId = (int)$vehicle->getId();
		$once = Once::of(
			$fields,
			$this->outages,
			static fn (Outage $row): bool => $row->getVehicleId() === $vehicleId,
			static fn (Outage $row): array => $row->jsonSerialize(),
		);

		return $once->run(function () use ($userId, $vehicle, $vehicleId, $fields, $once): array {
			/** @var array{Outage, list<Booking>} $result */
			$result = $this->atomicRetry(function () use ($userId, $vehicle, $vehicleId, $fields, $once): array {
				$this->vehicles->hold($vehicleId);
				// Before the open one: on a retry that is this create's own.
				$once->check();

				$outage = new Outage();
				$once->stamp($outage);
				$outage->setVehicleId($vehicleId);
				$outage->setCreatedBy($userId);
				$outage->setStatus(self::statusOf($fields));
				$this->start($outage, $fields);
				self::describe($outage, $fields);
				$this->mustNotBeDisposed($vehicle);

				$open = $this->toReplace($vehicleId, $fields);
				if ($open?->getStatus() === $outage->getStatus()) {
					throw new RefusedException('the vehicle has this status already', self::SAME_STATUS);
				}
				if ($open !== null && $outage->getStartedAt() < $open->getStartedAt()) {
					throw self::conflict($open);
				}
				$this->mustBeFree($outage, $open);
				if ($open !== null) {
					$open->setEndedAt($outage->getStartedAt());
					$open->setEndedAtOff($outage->getStartedAtOff());
					$open->setEndedAtTz($outage->getStartedAtTz());
					$open->setEndedBy($userId);
					$this->outages->updateChecked($open, $open->getUpdatedAt());
					// Whoever heard of the one knows the vehicle is out.
					$outage->setTold($open->getTold());
				}
				$affected = $this->notices->choose($vehicle, $outage, $userId);

				return [$this->outages->insert($outage), $affected];
			}, $this->db);
			[$written, $affected] = $result;
			$this->notices->tell($vehicle, $affected);
			// A switch is this one row: the Status it left needs none.
			$this->publish($vehicle, $written->getStatus() === Outage::WORKSHOP ? Publisher::WORKSHOP : Publisher::DEFECTIVE, $written, $userId);

			return $written->jsonSerialize();
		});
	}

	/**
	 * Changes an outage under the Status it has: its start, the end of one that is over, the day the
	 * vehicle is expected back, the workshop and the note. A field left out stays, and so does who
	 * ended it. A moved day tells the bookers it newly affects.
	 *
	 * @param array<string, mixed> $fields
	 * @return NextFleetOutage
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not edit the vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws RefusedException if the start or the end is in the future, or the end before the start
	 * @throws OutageConflictException if another outage covers part of the span
	 * @throws StaleUpdateException
	 * @throws \InvalidArgumentException if a field is not what its column holds
	 */
	public function update(string $userId, string $vehicleUuid, string $outageUuid, int $expectedUpdatedAt, array $fields): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::EDIT, $vehicleUuid);

		/** @var array{Outage, list<Booking>} $result */
		$result = $this->atomicRetry(function () use ($userId, $vehicle, $outageUuid, $expectedUpdatedAt, $fields): array {
			$outage = $this->read((int)$vehicle->getId(), $outageUuid, $expectedUpdatedAt);
			$was = clone $outage;
			$starts = array_key_exists('started_at', $fields);
			$ends = array_key_exists('ended_at', $fields);
			if ($starts) {
				if (in_array($fields['started_at'], [null, ''], true)) {
					throw new \InvalidArgumentException('started_at is a moment every outage has');
				}
				$this->start($outage, $fields);
			}
			if ($ends) {
				// Reopening one is a new Status, and the open one is ended by end(), which says who did.
				if ($outage->getEndedAt() === null || in_array($fields['ended_at'], [null, ''], true)) {
					throw new \InvalidArgumentException('ended_at is changed only from one moment to another');
				}
				$this->finish($outage, $fields);
			}
			if ($starts || $ends) {
				self::mustEndAfterStart($outage);
				$this->mustBeFree($outage, $outage);
			}
			self::describe($outage, $fields);
			$affected = $this->notices->choose($vehicle, $outage, $userId, $was);

			return [$this->outages->updateChecked($outage, $expectedUpdatedAt), $affected];
		}, $this->db);
		[$written, $affected] = $result;
		$this->notices->tell($vehicle, $affected);

		return $written->jsonSerialize();
	}

	/**
	 * Ends the open outage: the vehicle is Ready again.
	 *
	 * @param array<string, mixed> $fields `ended_at_off`; optional `ended_at` (left out, now) and `ended_at_tz`
	 * @return NextFleetOutage
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not edit the vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws RefusedException if it has ended already, or the end is in the future or before its start
	 * @throws StaleUpdateException
	 * @throws \InvalidArgumentException if a field is not what its column holds
	 */
	public function end(string $userId, string $vehicleUuid, string $outageUuid, int $expectedUpdatedAt, array $fields): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::EDIT, $vehicleUuid);
		$vehicleId = (int)$vehicle->getId();

		$ended = $this->atomicRetry(function () use ($userId, $vehicleId, $outageUuid, $expectedUpdatedAt, $fields): Outage {
			$outage = $this->read($vehicleId, $outageUuid, $expectedUpdatedAt);
			if ($outage->getEndedAt() !== null) {
				throw new RefusedException('the outage has ended already', self::ENDED);
			}
			$this->finish($outage, $fields);
			$outage->setEndedBy($userId);
			self::mustEndAfterStart($outage);

			return $this->outages->updateChecked($outage, $expectedUpdatedAt);
		}, $this->db);
		$this->publish($vehicle, Publisher::READY, $ended, $userId);

		return $ended->jsonSerialize();
	}

	/**
	 * Soft-deletes an outage. Without its open one the vehicle is Ready, and an Activity Row says so:
	 * after a switch the newest row left would name the Status before it.
	 *
	 * @return NextFleetOutage the row as it was left
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not edit the vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws StaleUpdateException
	 */
	public function delete(string $userId, string $vehicleUuid, string $outageUuid, int $expectedUpdatedAt): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::EDIT, $vehicleUuid);
		$vehicleId = (int)$vehicle->getId();

		/** @var array{Outage, bool} $result */
		$result = $this->atomicRetry(function () use ($vehicleId, $outageUuid, $expectedUpdatedAt): array {
			$this->vehicles->hold($vehicleId);
			$outage = $this->outages->findAnyOnVehicle($vehicleId, $outageUuid);
			// A retried delete answers the row the first one left (docs/api.md#retried-deletes).
			if ($outage->getDeletedAt() !== null) {
				return [$outage, false];
			}

			return [$this->outages->softDelete($outage, $expectedUpdatedAt), $outage->getEndedAt() === null];
		}, $this->db);
		[$deleted, $ready] = $result;
		if ($ready) {
			$this->publisher->publish($vehicle, Publisher::READY, ['outage' => $deleted->getUuid(), 'deleted_at' => $deleted->getDeletedAt()], $userId);
		}

		return $deleted->jsonSerialize();
	}

	/**
	 * Undo, on the token the delete answered with.
	 *
	 * @return NextFleetOutage the outage as it now stands
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not edit the vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws RefusedException if it has no end and the vehicle is disposed of
	 * @throws OutageConflictException if another outage covers part of the span by now
	 * @throws StaleUpdateException if it has changed since, or was never deleted
	 */
	public function restore(string $userId, string $vehicleUuid, string $outageUuid, int $expectedUpdatedAt): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::EDIT, $vehicleUuid);
		$vehicleId = (int)$vehicle->getId();

		return $this->atomicRetry(function () use ($vehicle, $vehicleId, $outageUuid, $expectedUpdatedAt): array {
			$this->vehicles->hold($vehicleId);
			// Written first, for the token to be judged before the span; a refusal rolls it back.
			$outage = $this->outages->restoreChecked($this->outages->findAnyOnVehicle($vehicleId, $outageUuid), $expectedUpdatedAt);
			if ($outage->getEndedAt() === null) {
				$this->mustNotBeDisposed($vehicle);
			}
			$this->mustBeFree($outage, $outage);

			return $outage->jsonSerialize();
		}, $this->db);
	}

	/**
	 * Ends the open outage of a vehicle disposed of just now, inside the transaction that wrote it:
	 * that write holds the vehicle. The request names no offset, so the end is stated in the
	 * user's own zone.
	 */
	public function endDisposed(string $userId, Vehicle $vehicle): void {
		$vehicleId = (int)$vehicle->getId();
		$open = $this->outages->findOpenAmong([$vehicleId])[$vehicleId] ?? null;
		if ($open === null) {
			return;
		}
		$zone = $this->zones->of($userId);
		// Another server's clock may have stamped a start this one has not reached.
		$at = max($this->time->getTime(), $open->getStartedAt());
		$open->setEndedAt($at);
		$open->setEndedAtOff(intdiv($zone->getOffset(new \DateTimeImmutable('@' . $at)), 60));
		$open->setEndedAtTz($zone->getName());
		$open->setEndedBy($userId);
		$this->outages->updateChecked($open, $open->getUpdatedAt());
	}

	/** The Activity Row of a change of the present Status; a correction of the history has none. */
	private function publish(Vehicle $vehicle, string $subject, Outage $outage, string $userId): void {
		$this->publisher->publish($vehicle, $subject, ['outage' => $outage->getUuid()], $userId);
	}

	/** Takes back what a deleted vehicle's Status sent (VehicleService::withdraw()). */
	public function withdraw(Vehicle $deleted): void {
		$this->notices->withdrawAll($deleted);
	}

	/**
	 * The outage under the vehicle's hold, as the client read it. A changed one is stale before
	 * anything else is said about it: a refusal would be about a row the client has not seen.
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws StaleUpdateException
	 */
	private function read(int $vehicleId, string $outageUuid, int $expectedUpdatedAt): Outage {
		$this->vehicles->hold($vehicleId);
		$outage = $this->outages->findOnVehicle($vehicleId, $outageUuid);
		if ($outage->getUpdatedAt() !== $expectedUpdatedAt) {
			throw new StaleUpdateException('the outage has changed since it was read');
		}

		return $outage;
	}

	/**
	 * The open outage a new one replaces, or null on a vehicle that is Ready.
	 *
	 * @param array<string, mixed> $fields
	 * @throws OutageConflictException if one is open and the client does not name it
	 * @throws StaleUpdateException if the one it names is not the open one, or has changed
	 * @throws \InvalidArgumentException
	 */
	private function toReplace(int $vehicleId, array $fields): ?Outage {
		$open = $this->outages->findOpenAmong([$vehicleId])[$vehicleId] ?? null;
		$replaces = Field::read('replaces', 'text', 36, $fields['replaces'] ?? null);
		if ($replaces === null) {
			return $open === null ? null : throw self::conflict($open);
		}
		$token = Field::read('updated_at', 'count', Field::MOMENT, $fields['updated_at'] ?? null);
		if ($token === null) {
			throw new \InvalidArgumentException('updated_at is missing, so the outage to replace cannot be checked');
		}
		if ($open?->getUuid() !== $replaces || $open->getUpdatedAt() !== $token) {
			throw new StaleUpdateException('the outage to replace is not the open one as it was read');
		}

		return $open;
	}

	/**
	 * @param array<string, mixed> $fields
	 * @throws \InvalidArgumentException
	 */
	private static function statusOf(array $fields): string {
		$status = Field::read('status', 'word', Outage::STATUSES, $fields['status'] ?? null);
		if (!is_string($status)) {
			throw new \InvalidArgumentException('status is one of ' . implode(', ', Outage::STATUSES));
		}

		return $status;
	}

	/**
	 * @param array<string, mixed> $fields
	 * @throws RefusedException
	 * @throws \InvalidArgumentException
	 */
	private function start(Outage $outage, array $fields): void {
		[$at, $off, $zone] = $this->moment('started_at', $fields, $outage->getStartedAtTz());
		$outage->setStartedAt($at);
		$outage->setStartedAtOff($off);
		$outage->setStartedAtTz($zone);
	}

	/**
	 * @param array<string, mixed> $fields
	 * @throws RefusedException
	 * @throws \InvalidArgumentException
	 */
	private function finish(Outage $outage, array $fields): void {
		[$at, $off, $zone] = $this->moment('ended_at', $fields, $outage->getEndedAtTz());
		$outage->setEndedAt($at);
		$outage->setEndedAtOff($off);
		$outage->setEndedAtTz($zone);
	}

	/**
	 * One end of an outage. Never in the future: an outage planned ahead is a booking or a
	 * reminder, and the vehicle can be used until then.
	 *
	 * @param array<string, mixed> $fields
	 * @param string|null $stored the zone it was stated in before, which a move without one keeps
	 * @return array{int, int, ?string} the moment, its offset and its zone
	 * @throws RefusedException
	 * @throws \InvalidArgumentException
	 */
	private function moment(string $column, array $fields, ?string $stored = null): array {
		$now = $this->time->getTime();
		$at = Field::read($column, 'count', Field::MOMENT, $fields[$column] ?? null) ?? $now;
		$off = Field::read($column . '_off', 'offset', null, $fields[$column . '_off'] ?? null);
		if (!is_int($at) || !is_int($off)) {
			throw new \InvalidArgumentException($column . '_off is the offset of a moment every outage names');
		}
		if ($at > $now) {
			throw new RefusedException($column . ' is in the future', self::IN_FUTURE);
		}

		return [$at, $off, Field::momentZone($column . '_tz', $fields, $stored, $at, $off)];
	}

	/**
	 * The fields that say more than the Status does. A Defective vehicle is at no workshop and has
	 * no day it is expected back, so it keeps neither, whatever was sent.
	 *
	 * @param array<string, mixed> $fields
	 * @throws \InvalidArgumentException
	 */
	private static function describe(Outage $outage, array $fields): void {
		if (array_key_exists('note', $fields)) {
			$note = Field::read('note', 'text', Field::TEXT, $fields['note']);
			$outage->setNote(is_string($note) ? $note : null);
		}
		if ($outage->getStatus() !== Outage::WORKSHOP) {
			return;
		}
		if (array_key_exists('workshop', $fields)) {
			$workshop = Field::read('workshop', 'text', Outage::WORKSHOP_LENGTH, $fields['workshop']);
			$outage->setWorkshop(is_string($workshop) ? $workshop : null);
		}
		if (array_key_exists('expected_back', $fields)) {
			$day = $fields['expected_back'];
			$outage->setExpectedBack(in_array($day, [null, ''], true) ? null : Field::day('expected_back', $day));
		}
	}

	/**
	 * Read again under the hold: it may have been disposed of since the gate.
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws RefusedException
	 */
	private function mustNotBeDisposed(Vehicle $vehicle): void {
		if ($this->vehicles->findByUuid($vehicle->getUuid())->getLifecycle() === Vehicle::DISPOSED) {
			throw new RefusedException('the vehicle is disposed of', self::DISPOSED);
		}
	}

	/** @throws RefusedException */
	private static function mustEndAfterStart(Outage $outage): void {
		$end = $outage->getEndedAt();
		if ($end !== null && $end < $outage->getStartedAt()) {
			throw new RefusedException('the outage ends before it starts', self::ENDS_BEFORE_START);
		}
	}

	/**
	 * @param Outage|null $except the outage that makes room: the one replaced, or the one changed
	 * @throws OutageConflictException
	 */
	private function mustBeFree(Outage $outage, ?Outage $except): void {
		$other = $this->outages->findOverlapping($outage->getVehicleId(), $outage->getStartedAt(), $outage->getEndedAt(), $except?->getId());
		if ($other !== null) {
			throw self::conflict($other);
		}
	}

	private static function conflict(Outage $other): OutageConflictException {
		return new OutageConflictException('another outage of the vehicle covers this time', $other->jsonSerialize());
	}
}
