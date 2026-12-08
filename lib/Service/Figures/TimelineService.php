<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Figures;

use OCA\NextFleet\Db\Energy;
use OCA\NextFleet\Db\EnergyMapper;
use OCA\NextFleet\Db\Expense;
use OCA\NextFleet\Db\ExpenseMapper;
use OCA\NextFleet\Db\Maintenance;
use OCA\NextFleet\Db\MaintenanceMapper;
use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Db\OdoReadingMapper;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\TripMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Entries\CostsShown;
use OCA\NextFleet\Service\Entries\EnergyService;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * The one timeline a vehicle has (docs/ui.md#one-timeline-not-a-tab-per-table): everything that
 * happened to it, merged into one order and read a page at a time. The merge is the server's
 * because paging is - a client that asked each table for fifty rows would have to hold both to know
 * which fifty come first.
 */
class TimelineService {
	/**
	 * The kinds of Entry a row can be, oldest-ranking first. The order is the tie-break between
	 * two rows at the same instant (docs/architecture.md#the-timeline), so entries added here go
	 * at the end - moving one would re-order pages that are already being scrolled.
	 */
	private const TYPES = [self::ODOMETER, self::TRIP, self::ENERGY, self::MAINTENANCE, self::EXPENSE];

	public const TRIP = 'trip';
	public const ODOMETER = 'odometer';
	public const ENERGY = 'energy';
	public const MAINTENANCE = 'maintenance';
	/** The Costs chip (docs/ui.md#one-timeline-not-a-tab-per-table). */
	public const EXPENSE = 'expense';

	/** The kinds whose Entry can write Readings of its own, each under its `source_type`. */
	private const SOURCES = [
		self::TRIP => OdoReading::TRIP,
		self::ENERGY => OdoReading::ENERGY,
		self::MAINTENANCE => OdoReading::MAINTENANCE,
	];

	/**
	 * docs/ui.md#one-timeline-not-a-tab-per-table: fifty rows, then more on scroll. Five years of a
	 * company car is thousands.
	 */
	public const PAGE = 50;

	public function __construct(
		private TripMapper $trips,
		private OdoReadingMapper $readings,
		private EnergyMapper $energy,
		private MaintenanceMapper $maintenance,
		private ExpenseMapper $expenses,
		private ReminderMapper $reminders,
		private VehicleGate $gate,
		private Completeness $completeness,
		private Gaps $gaps,
		private ConsumptionService $consumption,
		private EnteredBy $enteredBy,
		private CostsShown $costs,
	) {
	}

	/**
	 * Every Gap in one vehicle's logbook, for the month headers to state
	 * (docs/architecture.md#the-timeline). Not paged: a month's figure is the whole month's, and a
	 * header that grew as its rows scrolled in would state a number that is not yet true.
	 *
	 * @return list<array{trip: string, distance: int, from_at: int, from_at_off: int, to_at: int, to_at_off: int}>
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not see this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 */
	public function gaps(string $userId, string $vehicleUuid): array {
		return $this->gaps->of($this->gate->reach($userId, VehicleAccess::VIEW, $vehicleUuid));
	}

	/**
	 * One page of one vehicle's timeline, newest first: at most PAGE rows and the cursor of the
	 * next page, null when there is none.
	 *
	 * A row names its kind and the moment it happened, and carries the Entry under that kind's
	 * key, with what its kind carries beside it (dressed()).
	 *
	 * @param ?string $type one of TYPES, or null for all of them
	 * @param ?string $cursor what a previous page answered with, or null for the newest rows
	 * @return array{rows: list<array<string, mixed>>, next: ?string}
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not see this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \InvalidArgumentException if the type or the cursor is not one this route hands out
	 */
	public function page(string $userId, string $vehicleUuid, ?string $type, ?string $cursor): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::VIEW, $vehicleUuid);
		$vehicleId = (int)$vehicle->getId();
		$wanted = $this->wanted($type);
		[$at, $from] = $this->cursor($cursor);

		// One row more than the page, from each table: it is what says whether there is a next
		// page, and it costs one row rather than a second count query.
		$keyed = [];
		$expensesBy = CostsShown::expensesBy($userId, $vehicle);
		foreach ($wanted as $kind) {
			foreach ($this->before($kind, $vehicleId, $at, $from[$kind], $expensesBy) as $entry) {
				$keyed[] = $this->row($kind, $entry);
			}
		}

		usort($keyed, static fn (array $a, array $b): int => $b['key'] <=> $a['key']);
		$page = array_slice($keyed, 0, self::PAGE);
		$last = end($page);

		return [
			'rows' => $this->dressed($userId, $vehicle, array_column($page, 'row')),
			// The cursor names the kind rather than its rank: it is read back by the next request,
			// and a number would pin the ranking into every client's scroll position.
			'next' => count($keyed) > self::PAGE
				? $last['key'][0] . ':' . $last['row']['type'] . ':' . $last['key'][2]
				: null,
		];
	}

	/**
	 * One Entry as page() would show it, for the sheet that edits it: an edit that lost a race
	 * writes again under the token this carries (docs/ui.md#the-entry-sheet-in-detail). A Reading
	 * another Entry wrote is that Entry's and no row of its own, so it is not found as an Odometer
	 * Entry.
	 *
	 * @return array<string, mixed>
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not see this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if there is no such live Entry on it, or
	 *                                                    it is an expense kept from the reader
	 * @throws \InvalidArgumentException if the type is not a kind of Entry
	 */
	public function one(string $userId, string $vehicleUuid, string $type, string $entryUuid): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::VIEW, $vehicleUuid);
		$vehicleId = (int)$vehicle->getId();
		$entry = match ($type) {
			self::TRIP => $this->trips->findOnVehicle($vehicleId, $entryUuid),
			self::ODOMETER => $this->readings->findOnVehicle($vehicleId, $entryUuid),
			self::ENERGY => $this->energy->findOnVehicle($vehicleId, $entryUuid),
			self::MAINTENANCE => $this->maintenance->findOnVehicle($vehicleId, $entryUuid),
			self::EXPENSE => $this->expenses->findOnVehicle($vehicleId, $entryUuid),
			default => throw new \InvalidArgumentException('type is one of ' . implode(', ', self::TYPES)),
		};
		if ($entry instanceof OdoReading && $entry->getSourceType() !== OdoReading::MANUAL) {
			throw new DoesNotExistException('reading ' . $entryUuid . ' is not an Odometer Entry');
		}
		// The page leaves it out, so the row is not there either.
		if ($entry instanceof Expense) {
			$this->costs->expense($userId, $vehicle, $entry);
		}

		return $this->dressed($userId, $vehicle, [$this->row($type, $entry)['row']])[0];
	}

	/**
	 * One kind's share of a page: its rows strictly before the cursor, one more than a page.
	 *
	 * @param ?string $expensesBy the one author whose expenses the reader may read (CostsShown)
	 * @return list<Trip|OdoReading|Energy|Maintenance|Expense>
	 */
	private function before(string $kind, int $vehicleId, int $at, int $from, ?string $expensesBy): array {
		if ($kind === self::EXPENSE) {
			return $this->expenses->findBefore($vehicleId, $at, $from, self::PAGE + 1, $expensesBy);
		}
		$mapper = match ($kind) {
			self::TRIP => $this->trips->findBefore(...),
			self::ODOMETER => $this->readings->findEntriesBefore(...),
			self::ENERGY => $this->energy->findBefore(...),
			self::MAINTENANCE => $this->maintenance->findBefore(...),
		};

		return $mapper($vehicleId, $at, $from, self::PAGE + 1);
	}

	/**
	 * One row, with the key it is ordered and paged by: the moment it happened, then where its kind
	 * ranks, then the row's own id. Each table names that moment its own way.
	 *
	 * @return array{key: array{int, int, int}, row: array<string, mixed>}
	 */
	private function row(string $type, Trip|OdoReading|Energy|Maintenance|Expense $entry): array {
		// A Reading is never moved by a sheet, so it names no zone (docs/architecture.md#time).
		[$occurredAt, $offset, $zone] = match (true) {
			$entry instanceof Trip => [$entry->getStartedAt(), $entry->getStartedAtOff(), $entry->getStartedAtTz()],
			$entry instanceof OdoReading => [$entry->getReadAt(), $entry->getReadAtOff(), null],
			$entry instanceof Energy => [$entry->getFilledAt(), $entry->getFilledAtOff(), $entry->getFilledAtTz()],
			$entry instanceof Maintenance => [$entry->getDoneAt(), $entry->getDoneAtOff(), $entry->getDoneAtTz()],
			$entry instanceof Expense => [$entry->getSpentAt(), $entry->getSpentAtOff(), $entry->getSpentAtTz()],
		};

		return [
			'key' => [$occurredAt, self::rank($type), (int)$entry->getId()],
			'row' => [
				'type' => $type,
				'occurred_at' => $occurredAt,
				'occurred_at_off' => $offset,
				'occurred_at_tz' => $zone,
				$type => $entry,
			],
		];
	}

	/**
	 * Where a kind sorts against another at the same instant: its place in TYPES. The merge and the
	 * cursor both read it here; two rankings would drift apart silently, at a page boundary inside
	 * one instant.
	 */
	private static function rank(string $type): int {
		return (int)array_search($type, self::TYPES, true);
	}

	/**
	 * Rows as the screen shows them: each with what its kind carries beside the Entry.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	private function dressed(string $userId, Vehicle $vehicle, array $rows): array {
		return $this->withCosts($userId, $vehicle, $this->withEnteredBy($vehicle, $this->withMay($userId, $vehicle, $this->withClosing((int)$vehicle->getId(), $this->withConsumption($vehicle, $this->withFlags($vehicle, $this->withOverlaps((int)$vehicle->getId(), $this->withMissing($vehicle, $this->withReadings((int)$vehicle->getId(), $rows)))))))));
	}

	/**
	 * Each fill-up and record without the amounts the reader may not see (CostsShown). Last, so
	 * every other step reads the row as it is: a priced fill-up is not flagged as unpriced.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	private function withCosts(string $userId, Vehicle $vehicle, array $rows): array {
		foreach ($rows as $index => $row) {
			$entry = $row[$row['type']];
			if ($entry instanceof Energy || $entry instanceof Maintenance) {
				$rows[$index][$row['type']] = $this->costs->amounts($userId, $vehicle, $entry);
			}
		}

		return $rows;
	}

	/**
	 * The name of whoever entered each Entry on the page, as `entered_by`, or null on every row of
	 * a vehicle nobody else was ever given access to (EnteredBy).
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	private function withEnteredBy(Vehicle $vehicle, array $rows): array {
		$names = $this->enteredBy->names($vehicle, array_map(static fn (array $row): string => $row[$row['type']]->getCreatedBy(), $rows));
		foreach ($rows as $index => $row) {
			$rows[$index]['entered_by'] = $names[$row[$row['type']]->getCreatedBy()] ?? null;
		}

		return $rows;
	}

	/**
	 * What the reader may do to each Entry on the page, `edit` and `delete` or neither
	 * (VehicleGate::changes()). Read off the `may` the gate left on the vehicle, so it asks
	 * nothing more.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	private function withMay(string $userId, Vehicle $vehicle, array $rows): array {
		foreach ($rows as $index => $row) {
			$rows[$index]['may'] = $this->gate->changes($userId, $vehicle, $row[$row['type']]->getCreatedBy());
		}

		return $rows;
	}

	/**
	 * The reminder each maintenance record on the page closed, by uuid, or null - one query for
	 * the page. The sheet that edits the record sends it back.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	private function withClosing(int $vehicleId, array $rows): array {
		$ids = [];
		foreach ($rows as $row) {
			if ($row['type'] === self::MAINTENANCE && $row[self::MAINTENANCE]->getReminderId() !== null) {
				$ids[] = (int)$row[self::MAINTENANCE]->getReminderId();
			}
		}
		$reminders = $this->reminders->findAnyByIds($vehicleId, $ids);

		foreach ($rows as $index => $row) {
			if ($row['type'] === self::MAINTENANCE) {
				$id = $row[self::MAINTENANCE]->getReminderId();
				$rows[$index]['closes'] = $id === null ? null : ($reminders[$id] ?? null)?->getUuid();
			}
		}

		return $rows;
	}

	/**
	 * The segment each fill-up on the page closes, or null. Measured over the vehicle's whole
	 * chain, because the fill-up that opened it may be pages away - and only when the page holds a
	 * fill-up at all. A vehicle that also counts engine hours gets the segment per hour beside it,
	 * from its own chain: a fill-up may close one and not the other.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	private function withConsumption(Vehicle $vehicle, array $rows): array {
		if (!in_array(self::ENERGY, array_column($rows, 'type'), true)) {
			return $rows;
		}

		$chains = $this->consumption->ofEachCounter($vehicle);
		$closing = array_column($chains[OdoReading::MAIN], null, 'closes');
		$closingPerHour = isset($chains[OdoReading::SECOND]) ? array_column($chains[OdoReading::SECOND], null, 'closes') : null;
		foreach ($rows as $index => $row) {
			if ($row['type'] === self::ENERGY) {
				$uuid = $row[self::ENERGY]->getUuid();
				$rows[$index]['consumption'] = $closing[$uuid] ?? null;
				if ($closingPerHour !== null) {
					$rows[$index]['consumption_per_hour'] = $closingPerHour[$uuid] ?? null;
				}
			}
		}

		return $rows;
	}

	/**
	 * The Readings each Entry on the page left on the counter, hung on its row with one query per
	 * kind. It makes an Entry and its Readings one row on screen
	 * (docs/architecture.md#odometer-rules, rule 5), flag and all.
	 *
	 * A trip leaves exactly one, as `reading`. A fill-up or maintenance record leaves one per
	 * counter it was given, none to two, as `readings`.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	private function withReadings(int $vehicleId, array $rows): array {
		$ids = [];
		foreach ($rows as $row) {
			if (isset(self::SOURCES[$row['type']])) {
				$ids[$row['type']][] = (int)$row[$row['type']]->getId();
			}
		}

		$bySource = [];
		foreach ($ids as $kind => $sourceIds) {
			foreach ($this->readings->findForSources($vehicleId, self::SOURCES[$kind], $sourceIds) as $reading) {
				$bySource[$kind][(int)$reading->getSourceId()][] = $reading;
			}
		}

		foreach ($rows as $index => $row) {
			$kind = $row['type'];
			if (!isset(self::SOURCES[$kind])) {
				continue;
			}
			$found = $bySource[$kind][(int)$row[$kind]->getId()] ?? [];
			// The row is the Entry, so no lookup names it (OdoReadingMapper::nameSources()).
			foreach ($found as $reading) {
				$reading->setSourceUuid($row[$kind]->getUuid());
			}
			if ($kind === self::TRIP) {
				$rows[$index]['reading'] = $found[0] ?? null;
			} else {
				$rows[$index]['readings'] = $found;
			}
		}

		return $rows;
	}

	/**
	 * What each fill-up on the page is flagged for, computed on read against the vehicle as it is
	 * now (EnergyService::flags()).
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	private function withFlags(Vehicle $vehicle, array $rows): array {
		foreach ($rows as $index => $row) {
			if ($row['type'] === self::ENERGY) {
				$rows[$index]['flags'] = EnergyService::flags($vehicle, $row[self::ENERGY]);
			}
		}

		return $rows;
	}

	/**
	 * What each trip on the page is flagged for, computed on read: `overlap` when another live trip
	 * of the vehicle shares part of its span - one vehicle drives one journey at a time - and
	 * `overtaken` on a Reconciliation Trip overlapped by a trip entered after it, whose kilometres
	 * it now counts twice (CONTEXT.md). One query for the page, which reaches trips off it too.
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	private function withOverlaps(int $vehicleId, array $rows): array {
		$trips = array_column(array_filter($rows, static fn (array $row): bool => $row['type'] === self::TRIP), self::TRIP);
		if ($trips === []) {
			return $rows;
		}

		$others = $this->trips->findOverlapping(
			$vehicleId,
			min(array_map(static fn (Trip $trip): int => $trip->getStartedAt(), $trips)),
			max(array_map(static fn (Trip $trip): int => $trip->getEndedAt(), $trips)),
		);
		foreach ($rows as $index => $row) {
			if ($row['type'] !== self::TRIP) {
				continue;
			}
			$trip = $row[self::TRIP];
			$flags = [];
			foreach ($others as $other) {
				if ($other->getId() === $trip->getId()
					|| $other->getStartedAt() >= $trip->getEndedAt()
					|| $other->getEndedAt() <= $trip->getStartedAt()) {
					continue;
				}
				$flags['overlap'] = true;
				if ($trip->getReconciled() && $other->getCreatedAt() > $trip->getCreatedAt()) {
					$flags['overtaken'] = true;
				}
			}
			$rows[$index]['flags'] = array_keys($flags);
		}

		return $rows;
	}

	/**
	 * What each trip on the page leaves unstated of what its jurisdiction requires. Measured on
	 * every vehicle; the screen decides whether to say so (docs/architecture.md#logbook-mode).
	 *
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	private function withMissing(Vehicle $vehicle, array $rows): array {
		$missing = $this->completeness->missing($vehicle);
		foreach ($rows as $index => $row) {
			if ($row['type'] === self::TRIP) {
				$rows[$index]['missing'] = $missing($row[self::TRIP]);
			}
		}

		return $rows;
	}

	/**
	 * Which kinds the chips asked for: one, or all when the filter is absent
	 * (docs/ui.md#one-timeline-not-a-tab-per-table). An unknown kind is refused: answering
	 * everything would look like a filter that does nothing.
	 *
	 * @return list<string>
	 * @throws \InvalidArgumentException
	 */
	private function wanted(?string $type): array {
		if ($type === null || $type === '') {
			return self::TYPES;
		}
		if (!in_array($type, self::TYPES, true)) {
			throw new \InvalidArgumentException('type is one of ' . implode(', ', self::TYPES));
		}

		return [$type];
	}

	/**
	 * Where the next page starts, as each table has to ask for it: the instant, and the id each
	 * kind must stay under at that instant.
	 *
	 * A kind that sorts under the cursor's own has that whole instant still to come, so it gets an
	 * id no row reaches; a kind that sorts over it is done with it and gets one no row is under.
	 * Otherwise a page boundary inside one instant would drop the rows on the wrong side of it.
	 *
	 * @return array{int, array<string, int>}
	 * @throws \InvalidArgumentException if the cursor is not one this route handed out
	 */
	private function cursor(?string $cursor): array {
		if ($cursor === null || $cursor === '') {
			return [PHP_INT_MAX, array_fill_keys(self::TYPES, PHP_INT_MAX)];
		}

		$parts = explode(':', $cursor);
		if (count($parts) !== 3
			|| filter_var($parts[0], FILTER_VALIDATE_INT) === false
			|| !in_array($parts[1], self::TYPES, true)
			|| filter_var($parts[2], FILTER_VALIDATE_INT) === false) {
			throw new \InvalidArgumentException('cursor is not one this timeline handed out');
		}

		$rank = self::rank($parts[1]);
		$from = [];
		foreach (self::TYPES as $index => $type) {
			$from[$type] = match (true) {
				$index === $rank => (int)$parts[2],
				$index < $rank => PHP_INT_MAX,
				default => 0,
			};
		}

		return [(int)$parts[0], $from];
	}
}
