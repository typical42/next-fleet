<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Figures;

use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\Audit;
use OCA\NextFleet\Db\AuditMapper;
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
use OCA\NextFleet\Exception\AccessDeniedException;
use OCA\NextFleet\Jurisdiction\IJurisdiction;
use OCA\NextFleet\Jurisdiction\ILogbookRules;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Service\Entries\CostsShown;
use OCA\NextFleet\Service\Entries\EnergyService;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCA\NextFleet\Service\Figures\Completeness;
use OCA\NextFleet\Service\Figures\ConsumptionService;
use OCA\NextFleet\Service\Figures\EnteredBy;
use OCA\NextFleet\Service\Figures\Gaps;
use OCA\NextFleet\Service\Figures\LogbookPeriods;
use OCA\NextFleet\Service\Figures\TimelineService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IGroupManager;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * A vehicle's one timeline (docs/ui.md#one-timeline-not-a-tab-per-table): every kind of Entry
 * merged into one order, newest first, a page at a time.
 *
 * The mappers are stores, not expectations: what counts is the merge, not which query produced a
 * row. The real queries are tests/Integration/TimelineTest.php's.
 */
class TimelineServiceTest extends TestCase {
	private const VEHICLE = '0195e2f1-0000-4000-8000-000000000001';
	/** What the gate hands back for that uuid, and so the id every row here is written under. */
	private const VEHICLE_ID = 7;
	private const OWNER = 'alice';
	private const DRIVER = 'carol';
	private const STRANGER = 'bob';

	/** @var list<Trip> */
	private array $tripRows = [];
	/** @var list<OdoReading> */
	private array $readingRows = [];
	/** @var list<Energy|Maintenance|Expense> */
	private array $costRows = [];
	private int $nextTripId = 1;
	private int $nextReadingId = 1;
	private int $nextCostId = 1;
	/** What the gate hands back: the vehicle's own fields, over its id and uuid. */
	private array $vehicleRow = [];
	/** How often consumption read the whole fill-up history. */
	private int $historyReads = 0;
	/** @var list<string> what the ruleset asks of a business trip */
	private array $required = ['partner'];
	/** @var list<Audit> the vehicle's trail */
	private array $trail = [];

	private TripMapper&MockObject $trips;
	private OdoReadingMapper&MockObject $readings;
	private EnergyMapper&MockObject $energy;
	private MaintenanceMapper&MockObject $maintenance;
	private ExpenseMapper&MockObject $expenses;
	private VehicleGate&MockObject $gate;

	protected function setUp(): void {
		$this->tripRows = [];
		$this->readingRows = [];
		$this->costRows = [];
		$this->nextTripId = 1;
		$this->nextReadingId = 1;
		$this->nextCostId = 1;
		$this->vehicleRow = [];
		$this->historyReads = 0;
		$this->required = ['partner'];
		$this->trail = [];

		// The three cost tables page alike, each over its own rows.
		foreach ([
			'energy' => [EnergyMapper::class, Energy::class],
			'maintenance' => [MaintenanceMapper::class, Maintenance::class],
			'expenses' => [ExpenseMapper::class, Expense::class],
		] as $property => [$mapper, $entity]) {
			$this->$property = $this->createMock($mapper);
			// Expenses may be narrowed to one author, in the query, so a page stays a page.
			$this->$property->method('findBefore')->willReturnCallback(
				fn (int $vehicleId, int $at, int $id, int $limit, ?string $createdBy = null): array => $this->before(
					array_values(array_filter(
						$this->costRows,
						static fn (object $row): bool => $row instanceof $entity && ($createdBy === null || $row->getCreatedBy() === $createdBy),
					)),
					$vehicleId,
					[$at, $id],
					$limit,
				),
			);
		}

		// What consumption reads: every fill-up, oldest first.
		$this->energy->method('findAllForVehicle')->willReturnCallback(
			function (int $vehicleId): array {
				$this->historyReads++;
				return array_reverse($this->before(
					array_values(array_filter($this->costRows, static fn (object $row): bool => $row instanceof Energy)),
					$vehicleId,
					[PHP_INT_MAX, PHP_INT_MAX],
					PHP_INT_MAX,
				));
			},
		);

		$this->trips = $this->createMock(TripMapper::class);
		$this->trips->method('findBefore')->willReturnCallback(
			fn (int $vehicleId, int $at, int $id, int $limit): array => $this->before(
				$this->tripRows,
				$vehicleId,
				[$at, $id],
				$limit,
			),
		);

		$this->trips->method('findOverlapping')->willReturnCallback(
			fn (int $vehicleId, int $from, int $to): array => array_values(array_filter(
				$this->tripRows,
				static fn (Trip $trip): bool => $trip->getVehicleId() === $vehicleId
					&& $trip->getDeletedAt() === null
					&& $trip->getStartedAt() < $to
					&& $trip->getEndedAt() > $from,
			)),
		);

		$this->readings = $this->createMock(OdoReadingMapper::class);
		$this->readings->method('findEntriesBefore')->willReturnCallback(
			fn (int $vehicleId, int $at, int $id, int $limit): array => $this->before(
				array_values(array_filter(
					$this->readingRows,
					static fn (OdoReading $row): bool => $row->getSourceType() === OdoReading::MANUAL,
				)),
				$vehicleId,
				[$at, $id],
				$limit,
			),
		);

		// What gap detection reads: every trip and the whole chain, oldest first. What it makes of
		// them is GapsTest's.
		$this->trips->method('findAllForVehicle')->willReturnCallback(
			fn (int $vehicleId): array => array_reverse($this->before($this->tripRows, $vehicleId, [PHP_INT_MAX, PHP_INT_MAX], PHP_INT_MAX)),
		);
		$this->readings->method('findChain')->willReturnCallback(
			fn (int $vehicleId): array => array_reverse($this->before($this->readingRows, $vehicleId, [PHP_INT_MAX, PHP_INT_MAX], PHP_INT_MAX)),
		);

		$this->readings->method('findForSources')->willReturnCallback(
			fn (int $vehicleId, string $sourceType, array $sourceIds): array => array_values(array_filter(
				$this->readingRows,
				static fn (OdoReading $row): bool => $row->getVehicleId() === $vehicleId
					&& $row->getSourceType() === $sourceType
					&& in_array((int)$row->getSourceId(), $sourceIds, true),
			)),
		);
		$this->readings->method('findOfSourceType')->willReturnCallback(
			fn (int $vehicleId, string $sourceType, string $counter): array => array_values(array_filter(
				$this->readingRows,
				static fn (OdoReading $row): bool => $row->getVehicleId() === $vehicleId
					&& $row->getSourceType() === $sourceType
					&& $row->getCounter() === $counter
					&& $row->getDeletedAt() === null,
			)),
		);

		// Who reaches which vehicle is VehicleAccessTest's; what this states is which operation
		// reading the timeline asks the gate for, and what the gate leaves on the vehicle.
		$this->gate = $this->createMock(VehicleGate::class);
		$this->gate->method('reach')->willReturnCallback(
			function (string $userId, string $operation): Vehicle {
				$allowed = match ($userId) {
					self::OWNER => true,
					self::DRIVER => $operation === VehicleAccess::VIEW,
					default => false,
				};
				if (!$allowed) {
					throw new AccessDeniedException();
				}

				$vehicle = Vehicle::fromRow(['id' => self::VEHICLE_ID, 'uuid' => self::VEHICLE] + $this->vehicleRow);
				$vehicle->setMay(match ($userId) {
					self::OWNER => ['view', 'log', 'edit', 'delete', 'own', 'costs'],
					default => $vehicle->sharesCosts() ? ['view', 'log', 'costs'] : ['view', 'log'],
				});

				return $vehicle;
			},
		);
	}

	/**
	 * What both mapper reads answer: one vehicle's rows strictly before `(instant, id)`, newest
	 * first, at most `$limit` of them.
	 *
	 * @param list<Trip|OdoReading|Energy|Maintenance|Expense> $rows
	 * @param array{int, int} $before
	 * @return list<Trip|OdoReading|Energy|Maintenance|Expense>
	 */
	private function before(array $rows, int $vehicleId, array $before, int $limit): array {
		$mine = array_values(array_filter(
			$rows,
			static fn (object $row): bool => $row->getVehicleId() === $vehicleId
				&& $row->getDeletedAt() === null
				&& self::key($row) < $before,
		));
		usort($mine, static fn (object $a, object $b): int => self::key($b) <=> self::key($a));

		return array_slice($mine, 0, $limit);
	}

	/**
	 * What every read orders by: when the row happened, then its id. Each table names that moment
	 * its own way - one fact under five names.
	 *
	 * @return array{int, int}
	 */
	private static function key(Trip|OdoReading|Energy|Maintenance|Expense $row): array {
		return [
			match (true) {
				$row instanceof Trip => $row->getStartedAt(),
				$row instanceof OdoReading => $row->getReadAt(),
				$row instanceof Energy => $row->getFilledAt(),
				$row instanceof Maintenance => $row->getDoneAt(),
				$row instanceof Expense => $row->getSpentAt(),
			},
			(int)$row->getId(),
		];
	}

	private function service(): TimelineService {
		return new TimelineService(
			$this->trips,
			$this->readings,
			$this->energy,
			$this->maintenance,
			$this->expenses,
			// No record here closes a reminder: that lookup is TimelineTest's, over real SQL.
			$this->createMock(ReminderMapper::class),
			$this->gate,
			$this->completeness(),
			new Gaps($this->trips, $this->readings),
			new ConsumptionService($this->energy, $this->readings),
			// Who entered a row is TimelineTest's: it reads accounts and grants.
			$this->createMock(EnteredBy::class),
			// The real rule: it reads only what the gate left on the vehicle.
			new CostsShown(new VehicleAccess($this->createMock(AccessMapper::class), $this->createMock(IUserManager::class), $this->createMock(IGroupManager::class))),
		);
	}

	/**
	 * Measured against a ruleset that asks a business trip for `required`, its partner unless a case
	 * says otherwise. What a trip misses is CompletenessTest's; what this states is that the row
	 * carries the answer.
	 */
	private function completeness(): Completeness {
		$rules = $this->createMock(ILogbookRules::class);
		$rules->method('mandatoryFields')->willReturnCallback(
			fn (string $category): array => $category === Trip::BUSINESS ? $this->required : [],
		);
		$profile = $this->createMock(IJurisdiction::class);
		$profile->method('logbookRules')->willReturn($rules);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($profile);
		$audit = $this->createMock(AuditMapper::class);
		$audit->method('findForEntity')->willReturnCallback(fn (): array => $this->trail);

		return new Completeness(new Jurisdictions($container), new LogbookPeriods($audit));
	}

	/** One journey in the store, dated as the driver entered it. */
	private function trip(int $startedAt, int $endOdo = 120450): Trip {
		$trip = new Trip();
		$trip->setId($this->nextTripId);
		$trip->setUuid('0195e2f1-1111-4000-8000-' . sprintf('%012d', $this->nextTripId++));
		$trip->setVehicleId(self::VEHICLE_ID);
		$trip->setStartedAt($startedAt);
		$trip->setStartedAtOff(120);
		$trip->setEndedAt($startedAt + 5400);
		$trip->setEndedAtOff(120);
		$trip->setEndOdo($endOdo);
		$trip->setCategory(Trip::BUSINESS);
		$trip->setCreatedBy(self::OWNER);
		$this->tripRows[] = $trip;

		return $trip;
	}

	/** One Odometer Entry in the store: the Entry that is its own Reading (CONTEXT.md). */
	private function entry(int $readAt, int $value = 120000): OdoReading {
		return $this->reading($readAt, $value, OdoReading::MANUAL, null);
	}

	private function reading(int $readAt, int $value, string $sourceType, ?int $sourceId): OdoReading {
		$reading = new OdoReading();
		$reading->setId($this->nextReadingId);
		$reading->setUuid('0195e2f1-2222-4000-8000-' . sprintf('%012d', $this->nextReadingId++));
		$reading->setVehicleId(self::VEHICLE_ID);
		$reading->setReadAt($readAt);
		$reading->setReadAtOff(120);
		$reading->setValue($value);
		$reading->setKind('reading');
		$reading->setOrigin('observed');
		$reading->setSourceType($sourceType);
		$reading->setSourceId($sourceId);
		$this->readingRows[] = $reading;

		return $reading;
	}

	/** One fill-up in the store, full and priced unless told otherwise. */
	private function fillUp(int $filledAt, int $amount = 42000, ?int $total = 7500, string $energy = 'petrol'): Energy {
		$fill = new Energy();
		$fill->setFilledAt($filledAt);
		$fill->setFilledAtOff(120);
		$fill->setEnergy($energy);
		$fill->setAmount($amount);
		$fill->setTotal($total);
		$fill->setFullTank(true);

		return $this->cost($fill);
	}

	private function work(int $doneAt): Maintenance {
		$work = new Maintenance();
		$work->setDoneAt($doneAt);
		$work->setDoneAtOff(120);
		$work->setTitle('Brake pads');

		return $this->cost($work);
	}

	private function expense(int $spentAt): Expense {
		$expense = new Expense();
		$expense->setSpentAt($spentAt);
		$expense->setSpentAtOff(120);
		$expense->setAmount(1200);

		return $this->cost($expense);
	}

	/**
	 * @template T of Energy|Maintenance|Expense
	 * @param T $row
	 * @return T
	 */
	private function cost(Energy|Maintenance|Expense $row): Energy|Maintenance|Expense {
		$row->setId($this->nextCostId);
		$row->setUuid('0195e2f1-3333-4000-8000-' . sprintf('%012d', $this->nextCostId++));
		$row->setVehicleId(self::VEHICLE_ID);
		$row->setCreatedBy(self::OWNER);
		$this->costRows[] = $row;

		return $row;
	}

	/**
	 * The page as a reader sees it: what kind each row is and which uuid it names, in the order
	 * they are on screen.
	 *
	 * @param array{rows: list<array<string, mixed>>, next: ?string} $page
	 * @return list<string>
	 */
	private function shown(array $page): array {
		return array_map(
			static function (array $row): string {
				$entry = $row[$row['type']];

				return $row['type'] . ' ' . $entry->getUuid();
			},
			$page['rows'],
		);
	}

	/**
	 * One order across tables (docs/ui.md#one-timeline-not-a-tab-per-table): a tab per table
	 * answers no question anybody asks.
	 */
	public function testTripsAndOdometerEntriesAreOneOrder(): void {
		$older = $this->trip(1750000000);
		$entry = $this->entry(1750100000);
		$newer = $this->trip(1750200000);

		$page = $this->service()->page(self::OWNER, self::VEHICLE, null, null);

		$this->assertSame(
			['trip ' . $newer->getUuid(), 'odometer ' . $entry->getUuid(), 'trip ' . $older->getUuid()],
			$this->shown($page),
		);
		$this->assertNull($page['next']);
	}

	/** The chips above the timeline (docs/ui.md#one-timeline-not-a-tab-per-table). */
	public function testAChipNarrowsTheTimelineToOneKind(): void {
		$this->trip(1750000000);
		$entry = $this->entry(1750100000);
		$this->trip(1750200000);

		$page = $this->service()->page(self::OWNER, self::VEHICLE, TimelineService::ODOMETER, null);

		$this->assertSame(['odometer ' . $entry->getUuid()], $this->shown($page));
	}

	/**
	 * Fill-ups, maintenance and expenses are things that happened to the vehicle as much as a trip
	 * is, so they are in the same one order (docs/ui.md#one-timeline-not-a-tab-per-table), not a
	 * tab each.
	 */
	public function testEveryKindOfEntryIsInTheOneOrder(): void {
		$expense = $this->expense(1750000000);
		$trip = $this->trip(1750100000);
		$work = $this->work(1750200000);
		$entry = $this->entry(1750300000);
		$fill = $this->fillUp(1750400000);

		$this->assertSame(
			[
				'energy ' . $fill->getUuid(),
				'odometer ' . $entry->getUuid(),
				'maintenance ' . $work->getUuid(),
				'trip ' . $trip->getUuid(),
				'expense ' . $expense->getUuid(),
			],
			$this->shown($this->service()->page(self::OWNER, self::VEHICLE, null, null)),
		);
	}

	/**
	 * Each chip is one kind; Costs is the expenses (docs/ui.md#one-timeline-not-a-tab-per-table).
	 */
	public function testEachNewChipNarrowsTheTimelineToItsKind(): void {
		$fill = $this->fillUp(1750000000);
		$work = $this->work(1750100000);
		$expense = $this->expense(1750200000);
		$this->trip(1750300000);

		$service = $this->service();
		$this->assertSame(['energy ' . $fill->getUuid()], $this->shown($service->page(self::OWNER, self::VEHICLE, TimelineService::ENERGY, null)));
		$this->assertSame(['maintenance ' . $work->getUuid()], $this->shown($service->page(self::OWNER, self::VEHICLE, TimelineService::MAINTENANCE, null)));
		$this->assertSame(['expense ' . $expense->getUuid()], $this->shown($service->page(self::OWNER, self::VEHICLE, TimelineService::EXPENSE, null)));
	}

	/**
	 * The cursor's tie-break holds across the cost tables too: rows of three kinds at one instant,
	 * with the page ending among them, are each served exactly once.
	 */
	public function testAPageBoundaryAmongTheNewKindsLosesAndRepeatsNothing(): void {
		$expected = [];
		for ($i = 0; $i < 20; $i++) {
			$at = 1750000000 - $i * 1000;
			// Inserted out of rank order, so the order below is the tie-break's and not the store's.
			$expense = $this->expense($at);
			$fill = $this->fillUp($at);
			$work = $this->work($at);
			$expected[] = 'expense ' . $expense->getUuid();
			$expected[] = 'maintenance ' . $work->getUuid();
			$expected[] = 'energy ' . $fill->getUuid();
		}

		$shown = [];
		$cursor = null;
		$pages = 0;
		do {
			$page = $this->service()->page(self::OWNER, self::VEHICLE, null, $cursor);
			$shown = array_merge($shown, $this->shown($page));
			$cursor = $page['next'];
			$pages++;
		} while ($cursor !== null && $pages < 10);

		$this->assertSame($expected, $shown);
		$this->assertSame(2, $pages);
	}

	/**
	 * A fill-up's flags are computed on read (docs/architecture.md#data-model), and the timeline is
	 * the read that says them. Overfill is measured against the vehicle's tank or battery, per energy.
	 */
	public function testAFillUpRowSaysWhatItIsFlaggedFor(): void {
		$this->vehicleRow = ['energy_types' => '["petrol","electric"]', 'tank_ml' => 45000, 'battery_wh' => 13000];
		$fine = $this->fillUp(1750000000, 40000);
		$unpriced = $this->fillUp(1750100000, 40000, null);
		$overfilled = $this->fillUp(1750200000, 60000);
		$overcharged = $this->fillUp(1750300000, 20000, 500, 'electric');
		$foreign = $this->fillUp(1750400000, 40000, 7000, 'diesel');

		$flags = [];
		foreach ($this->service()->page(self::OWNER, self::VEHICLE, null, null)['rows'] as $row) {
			$flags[$row['energy']->getUuid()] = $row['flags'];
		}

		$this->assertSame([], $flags[$fine->getUuid()]);
		$this->assertSame([EnergyService::NO_PRICE], $flags[$unpriced->getUuid()]);
		$this->assertSame([EnergyService::OVERFILLED], $flags[$overfilled->getUuid()]);
		$this->assertSame([EnergyService::OVERFILLED], $flags[$overcharged->getUuid()]);
		$this->assertSame([EnergyService::FOREIGN_ENERGY], $flags[$foreign->getUuid()]);
	}

	/**
	 * CNG counts its gas unit, a mass or a volume of gas, and the tank on file counts a liquid
	 * volume: neither says anything about the other.
	 */
	public function testACngFillUpIsNotMeasuredAgainstTheTank(): void {
		$cng = Energy::fromRow(['energy' => 'cng', 'amount' => 20000, 'total' => 2000]);
		$tank = static fn (string $unit): Vehicle => Vehicle::fromRow(['energy_types' => '["petrol","cng"]', 'tank_ml' => 15000, 'volume_unit' => $unit]);

		$this->assertSame([], EnergyService::flags($tank('l'), $cng));
		$this->assertSame([], EnergyService::flags($tank('us_gal'), $cng));
	}

	/** Without a tank or battery on file there is nothing to overfill. */
	public function testNoCapacityOnFileFlagsNoOverfill(): void {
		$this->vehicleRow = ['energy_types' => '["petrol"]'];
		$this->fillUp(1750000000, 900000);

		$this->assertSame([], $this->service()->page(self::OWNER, self::VEHICLE, null, null)['rows'][0]['flags']);
	}

	/**
	 * A fill-up or maintenance counter writes a Reading per counter
	 * (docs/architecture.md#odometer-rules, rule 5), and the row carries their flags, as a trip's.
	 */
	public function testAFillUpAndAMaintenanceRecordCarryTheReadingsTheyWrote(): void {
		$fill = $this->fillUp(1750000000);
		$km = $this->reading(1750000000, 120450, OdoReading::ENERGY, (int)$fill->getId());
		$hours = $this->reading(1750000000, 3100, OdoReading::ENERGY, (int)$fill->getId());
		$hours->setCounter(OdoReading::SECOND);
		$work = $this->work(1750100000);
		// Same id as the fill-up, other table: it must not borrow the fill-up's Readings.
		$work->setId($fill->getId());
		$bare = $this->expense(1750200000);

		$rows = $this->service()->page(self::OWNER, self::VEHICLE, null, null)['rows'];

		$this->assertSame($bare, $rows[0]['expense']);
		$this->assertArrayNotHasKey('readings', $rows[0]);
		$this->assertSame([], $rows[1]['readings']);
		$this->assertSame([$km, $hours], $rows[2]['readings']);
	}

	/**
	 * A fill-up closing a segment states its consumption
	 * (docs/ui.md#one-timeline-not-a-tab-per-table), even when the one that opened it is on an
	 * earlier page; one that closes none says so with null. Which segments count is
	 * ConsumptionServiceTest's.
	 */
	public function testAFillUpClosingASegmentCarriesItsConsumption(): void {
		$this->vehicleRow = ['energy_types' => '["petrol"]', 'odo_unit' => 'km'];
		$opening = $this->fillUp(1750000000, 40000);
		$this->reading(1750000000, 10000, OdoReading::ENERGY, (int)$opening->getId());
		$closing = $this->fillUp(1750100000, 30000);
		$this->reading(1750100000, 10500, OdoReading::ENERGY, (int)$closing->getId());
		for ($i = 1; $i <= TimelineService::PAGE; $i++) {
			$this->expense(1750000000 + $i);
		}

		$first = $this->service()->page(self::OWNER, self::VEHICLE, null, null);
		$second = $this->service()->page(self::OWNER, self::VEHICLE, null, $first['next']);

		$this->assertSame($closing, $first['rows'][0]['energy']);
		$this->assertSame(6.0, $first['rows'][0]['consumption']['value']);
		$this->assertSame('km', $first['rows'][0]['consumption']['per']);
		$oldest = end($second['rows']);
		$this->assertSame($opening, $oldest['energy']);
		$this->assertNull($oldest['consumption']);
		$this->energy->method('findOnVehicle')->willReturn($closing);
		$this->assertSame(
			6.0,
			$this->service()->one(self::OWNER, self::VEHICLE, TimelineService::ENERGY, $closing->getUuid())['consumption']['value'],
		);
	}

	/**
	 * A km + hours vehicle's fill-up also states its segment per engine hour, when both ends carry
	 * hours; a one-counter vehicle's row has no such key.
	 */
	public function testAFillUpOnAKmAndHoursVehicleCarriesItsConsumptionPerHour(): void {
		$this->vehicleRow = ['energy_types' => '["diesel"]', 'odo_unit' => 'km', 'second_unit' => 'h'];
		$opening = $this->fillUp(1750000000, 40000, 7500, 'diesel');
		$this->reading(1750000000, 10000, OdoReading::ENERGY, (int)$opening->getId());
		$this->reading(1750000000, 3100, OdoReading::ENERGY, (int)$opening->getId())->setCounter(OdoReading::SECOND);
		$closing = $this->fillUp(1750100000, 30000, 7500, 'diesel');
		$this->reading(1750100000, 10500, OdoReading::ENERGY, (int)$closing->getId());
		$this->reading(1750100000, 3105, OdoReading::ENERGY, (int)$closing->getId())->setCounter(OdoReading::SECOND);
		$unmeasured = $this->fillUp(1750200000, 25000, 7500, 'diesel');
		$this->reading(1750200000, 10900, OdoReading::ENERGY, (int)$unmeasured->getId());

		$rows = $this->service()->page(self::OWNER, self::VEHICLE, null, null)['rows'];

		$this->assertSame(6.25, $rows[0]['consumption']['value']);
		$this->assertNull($rows[0]['consumption_per_hour']);
		$this->assertSame(6.0, $rows[1]['consumption_per_hour']['value']);
		$this->assertSame('h', $rows[1]['consumption_per_hour']['per']);
		$this->assertNull($rows[2]['consumption_per_hour']);
		$this->energy->method('findOnVehicle')->willReturn($closing);
		$this->assertSame(
			6.0,
			$this->service()->one(self::OWNER, self::VEHICLE, TimelineService::ENERGY, $closing->getUuid())['consumption_per_hour']['value'],
		);

		$this->vehicleRow = ['energy_types' => '["diesel"]', 'odo_unit' => 'km'];
		$this->assertArrayNotHasKey('consumption_per_hour', $this->service()->page(self::OWNER, self::VEHICLE, null, null)['rows'][1]);
	}

	/**
	 * The one exception to "stores, not expectations": the fill-up history grows with the vehicle's
	 * age, so a page reads it once, whether it measures one counter or two.
	 */
	public function testAPageReadsTheFillUpHistoryOnceForBothCounters(): void {
		$this->vehicleRow = ['energy_types' => '["diesel"]', 'odo_unit' => 'km', 'second_unit' => 'h'];
		$this->fillUp(1750000000, 40000, 7500, 'diesel');

		$this->service()->page(self::OWNER, self::VEHICLE, null, null);

		$this->assertSame(1, $this->historyReads);
	}

	/**
	 * A kind nobody serves is refused rather than answered with everything, which would look to a
	 * client like a filter that silently does nothing.
	 */
	public function testAKindTheTimelineDoesNotServeIsRefused(): void {
		$this->expectException(\InvalidArgumentException::class);

		$this->service()->page(self::OWNER, self::VEHICLE, 'fuel', null);
	}

	/** The one row's URL names its kind too; one the timeline has no table for is a 400, not a 404. */
	public function testOneRowOfAKindTheTimelineDoesNotServeIsRefused(): void {
		$this->expectException(\InvalidArgumentException::class);

		$this->service()->one(self::OWNER, self::VEHICLE, 'fuel', '0195e2f1-1111-4000-8000-000000000001');
	}

	/**
	 * Fifty rows, then more on scroll (docs/ui.md#one-timeline-not-a-tab-per-table). A cursor says
	 * more follow and null says none; otherwise every timeline would end on an empty fetch.
	 */
	public function testAPageIsFiftyRowsAndSaysWhetherMoreFollow(): void {
		for ($i = 0; $i < 51; $i++) {
			$this->trip(1750000000 + $i * 1000);
		}

		$page = $this->service()->page(self::OWNER, self::VEHICLE, null, null);

		$this->assertCount(50, $page['rows']);
		$this->assertNotNull($page['next']);
		$this->assertCount(1, $this->service()->page(self::OWNER, self::VEHICLE, null, $page['next'])['rows']);
	}

	/**
	 * The case the cursor exists for: two rows can share an instant (a trip entered as the counter
	 * was read, an import dating a day's rows alike), and a page can end between them. Paging on
	 * the instant alone would silently skip or repeat a row.
	 *
	 * Walked with the boundary inside a trip's instant and inside an Odometer Entry's: the two
	 * sides of the tie-break are different arithmetic.
	 *
	 * @dataProvider boundaries
	 */
	public function testAPageBoundaryInsideOneInstantLosesAndRepeatsNothing(int $lead): void {
		$expected = [];
		// Above every pair, so the fiftieth row falls inside a pair rather than after one.
		for ($i = 0; $i < $lead; $i++) {
			$expected[] = 'odometer ' . $this->entry(1760000000 - $i * 1000)->getUuid();
		}
		for ($pair = 0; $pair < 30; $pair++) {
			$at = 1750000000 - $pair * 1000;
			$trip = $this->trip($at);
			$entry = $this->entry($at);
			// The tie-break: at one instant the trip is the older-ranking row and shows first.
			$expected[] = 'trip ' . $trip->getUuid();
			$expected[] = 'odometer ' . $entry->getUuid();
		}

		$shown = [];
		$pages = 0;
		$cursor = null;
		do {
			$page = $this->service()->page(self::OWNER, self::VEHICLE, null, $cursor);
			$shown = array_merge($shown, $this->shown($page));
			$cursor = $page['next'];
			$pages++;
		} while ($cursor !== null && $pages < 10);

		$this->assertSame($expected, $shown);
		$this->assertSame(2, $pages);
	}

	/**
	 * @return iterable<string, array{int}>
	 */
	public static function boundaries(): iterable {
		yield 'the page ends on a trip' => [1];
		yield 'the page ends on an odometer entry' => [2];
	}

	/**
	 * One row for the two (docs/architecture.md#odometer-rules, rule 5): the journey and the
	 * counter it left behind are one thing that happened, and the screen shows them as one. A
	 * distance-only trip carries no counter of its own, so without the Reading its row could not
	 * say what the vehicle then stood at, nor that the number is in question.
	 */
	public function testATripCarriesTheReadingItLeftOnTheCounter(): void {
		$trip = $this->trip(1750000000);
		$reading = $this->reading(1750005400, 120450, OdoReading::TRIP, (int)$trip->getId());

		$rows = $this->service()->page(self::OWNER, self::VEHICLE, null, null)['rows'];

		$this->assertSame($reading, $rows[0]['reading']);
	}

	/** The vehicle the gate hands back here is not under Logbook Mode (docs/architecture.md#logbook-mode). */
	public function testATripRowSaysWhatItLeavesUnstatedWhetherOrNotTheModeIsOn(): void {
		$bare = $this->trip(1750000000);
		$stated = $this->trip(1750100000);
		$stated->setPartner('Muster GmbH');
		$this->entry(1750200000);

		$rows = $this->service()->page(self::OWNER, self::VEHICLE, null, null)['rows'];

		$this->assertArrayNotHasKey('missing', $rows[0]);
		$this->assertSame($stated, $rows[1]['trip']);
		$this->assertSame([], $rows[1]['missing']);
		$this->assertSame($bare, $rows[2]['trip']);
		$this->assertSame(['partner'], $rows[2]['missing']);
	}

	/** A row lacks the plate by the one the trail says its trip set off under, not by today's. */
	public function testATripRowLacksThePlateItSetOffWithout(): void {
		$this->required = ['plate'];
		$this->vehicleRow = ['plate' => 'M-AB 2', 'created_at' => 1740000000];
		$this->trail[] = Audit::fromRow([
			'id' => 1,
			'entity' => Audit::VEHICLE,
			'entity_id' => self::VEHICLE_ID,
			'diff_json' => json_encode(['change' => 'edited', 'fields' => ['plate' => ['M-AB 1', null]]]),
			'created_at' => 1750050000,
			'created_by' => self::OWNER,
		]);
		$this->trail[] = Audit::fromRow([
			'id' => 2,
			'entity' => Audit::VEHICLE,
			'entity_id' => self::VEHICLE_ID,
			'diff_json' => json_encode(['change' => 'edited', 'fields' => ['plate' => [null, 'M-AB 2']]]),
			'created_at' => 1750150000,
			'created_by' => self::OWNER,
		]);
		$this->trip(1750000000);
		$this->trip(1750100000);
		$this->trip(1750200000);

		$rows = $this->service()->page(self::OWNER, self::VEHICLE, null, null)['rows'];

		$this->assertSame([[], ['plate'], []], array_reverse(array_column($rows, 'missing')));
	}

	/**
	 * One vehicle drives one journey at a time, so two trips whose spans overlap are a mistake in
	 * one of them. Both say so; a trip that ends where the next begins does not.
	 */
	public function testTripsWhoseSpansOverlapAreBothFlagged(): void {
		$first = $this->trip(1750000000);
		$second = $this->trip(1750005000);
		$this->trip(1750005400 + 5000);

		$flags = $this->tripFlags();

		$this->assertSame(['overlap'], $flags[$first->getUuid()]);
		$this->assertSame(['overlap'], $flags[$second->getUuid()]);
		$this->assertSame([], array_values(array_diff_key($flags, [$first->getUuid() => 0, $second->getUuid() => 0]))[0]);
	}

	public function testATripEndingWhereTheNextBeginsOverlapsNothing(): void {
		$this->trip(1750000000);
		$this->trip(1750005400);

		$this->assertSame([[], []], array_values($this->tripFlags()));
	}

	/** The trip it overlaps can be pages away: a long trip that set off long before. */
	public function testAnOverlapWithATripOffThePageIsStillFlagged(): void {
		$long = $this->trip(1740000000);
		$long->setEndedAt(1760000000);
		$inside = $this->trip(1750000000);
		for ($day = 1; $day <= 60; $day++) {
			$this->entry(1750000000 - $day * 1000);
		}

		$page = $this->service()->page(self::OWNER, self::VEHICLE, null, null);
		$rows = array_values(array_filter($page['rows'], static fn (array $row): bool => $row['type'] === TimelineService::TRIP));

		$this->assertSame([$inside], array_column($rows, 'trip'));
		$this->assertSame(['overlap'], $rows[0]['flags']);
	}

	/**
	 * A Reconciliation Trip stood for kilometres nobody had recorded. A trip entered after it that
	 * falls inside its span records some of them, so the two count those kilometres twice.
	 */
	public function testAReconciliationOverlappedByALaterEntryIsOvertaken(): void {
		$closing = $this->trip(1750000000);
		$closing->setReconciled(true);
		$closing->setEndedAt(1750100000);
		$closing->setCreatedAt(1750200000);
		$later = $this->trip(1750050000);
		$later->setCreatedAt(1750300000);

		$flags = $this->tripFlags();

		$this->assertSame(['overlap', 'overtaken'], $flags[$closing->getUuid()]);
		$this->assertSame(['overlap'], $flags[$later->getUuid()]);
	}

	/** Entered before the reconciliation, the trip was already there to see: no Gap was closed over it. */
	public function testAReconciliationOverlappingAnEarlierEntryIsNotOvertaken(): void {
		$earlier = $this->trip(1750050000);
		$earlier->setCreatedAt(1750100000);
		$closing = $this->trip(1750000000);
		$closing->setReconciled(true);
		$closing->setEndedAt(1750100000);
		$closing->setCreatedAt(1750200000);

		$this->assertSame(['overlap'], $this->tripFlags()[$closing->getUuid()]);
	}

	/** A voided trip was not driven, so it overlaps nothing. */
	public function testAVoidedTripOverlapsNothing(): void {
		$this->trip(1750000000);
		$voided = $this->trip(1750005000);
		$voided->setDeletedAt(1750200000);

		$this->assertSame([[]], array_values($this->tripFlags()));
	}

	/**
	 * What each trip row on the first page is flagged for, by uuid.
	 *
	 * @return array<string, list<string>>
	 */
	private function tripFlags(): array {
		$flags = [];
		foreach ($this->service()->page(self::OWNER, self::VEHICLE, null, null)['rows'] as $row) {
			if ($row['type'] === TimelineService::TRIP) {
				$flags[$row['trip']->getUuid()] = $row['flags'];
			}
		}

		return $flags;
	}

	/**
	 * A co-driver who may look at the vehicle may read its timeline: the route shows what is
	 * already theirs to see, and asks the gate for exactly that.
	 */
	public function testAGrantToLookIsAGrantToReadTheTimeline(): void {
		$trip = $this->trip(1750000000);

		$page = $this->service()->page(self::DRIVER, self::VEHICLE, null, null);

		$this->assertSame(['trip ' . $trip->getUuid()], $this->shown($page));
	}

	/** A timeline is the whole movement profile: this refusal matters most (docs/security.md). */
	public function testAStrangerReadsNoTimeline(): void {
		$this->trip(1750000000);
		$this->expectException(AccessDeniedException::class);

		$this->service()->page(self::STRANGER, self::VEHICLE, null, null);
	}

	/**
	 * With the costs kept from drivers, a driver reads every row but none of the money others
	 * entered: a fill-up and a record lose their amounts, an expense, which is nothing but its
	 * amount, is not on the page. What they entered themselves stays whole.
	 */
	public function testADriverReadsNoAmountOthersEnteredWhileTheCostsAreKeptFromThem(): void {
		$this->vehicleRow = ['costs_shared' => false, 'energy_types' => '["petrol"]'];
		$theirs = $this->fillUp(1750000000, total: 7500);
		$theirs->setUnitPrice(1790);
		$this->work(1750100000)->setCost(42000);
		$this->expense(1750200000);
		$mine = $this->fillUp(1750300000, total: 6100);
		$myExpense = $this->expense(1750400000);
		$mine->setCreatedBy(self::DRIVER);
		$myExpense->setCreatedBy(self::DRIVER);

		$page = $this->service()->page(self::DRIVER, self::VEHICLE, null, null);

		$this->assertSame(['expense', 'energy', 'maintenance', 'energy'], array_column($page['rows'], 'type'));
		$this->assertSame([1200, 6100, null, null, null], [
			$page['rows'][0]['expense']->getAmount(),
			$page['rows'][1]['energy']->getTotal(),
			$page['rows'][2]['maintenance']->getCost(),
			$page['rows'][3]['energy']->getTotal(),
			$page['rows'][3]['energy']->getUnitPrice(),
		]);
		// The rows read are not the rows handed out: nothing withheld can be written back.
		$this->assertSame(7500, $theirs->getTotal());
		// Withheld after the flags are read, so a priced fill-up is not flagged as having no total.
		$this->assertSame([], $page['rows'][3]['flags']);
	}

	/** The chip asks the same query, so a page of somebody else's expenses is no page of nothing. */
	public function testTheCostsChipShowsADriverOnlyTheirOwnExpensesWhileTheCostsAreKept(): void {
		$this->vehicleRow = ['costs_shared' => false];
		for ($i = 0; $i < TimelineService::PAGE + 1; $i++) {
			$this->expense(1750100000 + $i);
		}
		$mine = $this->expense(1750000000);
		$mine->setCreatedBy(self::DRIVER);

		$page = $this->service()->page(self::DRIVER, self::VEHICLE, TimelineService::EXPENSE, null);

		$this->assertSame(['expense ' . $mine->getUuid()], $this->shown($page));
		$this->assertNull($page['next']);
	}

	/** Shared, as every vehicle is until its owner says otherwise, the driver reads what the owner reads. */
	public function testADriverReadsEveryAmountWhileTheCostsAreShared(): void {
		$this->fillUp(1750000000, total: 7500);
		$this->expense(1750100000);

		$page = $this->service()->page(self::DRIVER, self::VEHICLE, null, null);

		$this->assertSame([1200, 7500], [$page['rows'][0]['expense']->getAmount(), $page['rows'][1]['energy']->getTotal()]);
	}

	/** One row is read as the page reads it; an expense kept from the reader is not there. */
	public function testOneRowKeepsTheAmountsThePageKeeps(): void {
		$this->vehicleRow = ['costs_shared' => false];
		$fill = $this->fillUp(1750000000, total: 7500);
		$expense = $this->expense(1750100000);
		$this->energy->method('findOnVehicle')->willReturn($fill);
		$this->expenses->method('findOnVehicle')->willReturn($expense);

		$this->assertNull($this->service()->one(self::DRIVER, self::VEHICLE, TimelineService::ENERGY, $fill->getUuid())['energy']->getTotal());
		$this->assertSame(7500, $this->service()->one(self::OWNER, self::VEHICLE, TimelineService::ENERGY, $fill->getUuid())['energy']->getTotal());

		$this->expectException(DoesNotExistException::class);
		$this->service()->one(self::DRIVER, self::VEHICLE, TimelineService::EXPENSE, $expense->getUuid());
	}

	/**
	 * The Gaps are read through the timeline's gate: a co-driver who may look at the vehicle may see
	 * what its logbook lacks, as they may see its trips.
	 */
	public function testAGrantToLookIsAGrantToReadTheGaps(): void {
		$this->entry(1750000000, 120000);
		$trip = $this->trip(1750100000);
		$trip->setStartOdo(120040);

		$this->assertSame(
			[[$trip->getUuid(), 40]],
			array_map(
				static fn (array $gap): array => [$gap['trip'], $gap['distance']],
				$this->service()->gaps(self::DRIVER, self::VEHICLE),
			),
		);
	}

	/** Where a vehicle went unrecorded is as much a movement profile as where it went. */
	public function testAStrangerReadsNoGaps(): void {
		$this->expectException(AccessDeniedException::class);

		$this->service()->gaps(self::STRANGER, self::VEHICLE);
	}

	/**
	 * A cursor is the server's own word handed back. One a client invented names a place in an
	 * order it cannot see, so it is refused rather than read as "start at the top".
	 *
	 * @dataProvider forgedCursors
	 */
	public function testACursorThisTimelineDidNotHandOutIsRefused(string $cursor): void {
		$this->expectException(\InvalidArgumentException::class);

		$this->service()->page(self::OWNER, self::VEHICLE, null, $cursor);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function forgedCursors(): iterable {
		yield 'a kind nobody serves' => ['1750000000:fuel:4'];
		yield 'an instant that is not a number' => ['soon:trip:4'];
		yield 'an id that is not a number' => ['1750000000:trip:'];
		yield 'nothing to break a tie with' => ['1750000000:trip'];
		yield 'a word' => ['top'];
	}
}
