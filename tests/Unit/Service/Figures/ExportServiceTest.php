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
use OCA\NextFleet\Db\CostCentreMapper;
use OCA\NextFleet\Db\Energy;
use OCA\NextFleet\Db\EnergyMapper;
use OCA\NextFleet\Db\Expense;
use OCA\NextFleet\Db\ExpenseMapper;
use OCA\NextFleet\Db\Maintenance;
use OCA\NextFleet\Db\MaintenanceMapper;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\TripMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Entries\CostsShown;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCA\NextFleet\Service\Figures\EnteredBy;
use OCA\NextFleet\Service\Figures\ExportService;
use OCA\NextFleet\Service\Figures\LogbookPeriods;
use OCA\NextFleet\Tests\Stub\SpyLogger;
use OCP\IGroupManager;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

/**
 * What the CSV export tells the log and what it calls the file. Which rows a file holds is
 * tests/Integration/ExportTest's.
 */
class ExportServiceTest extends TestCase {
	private const VEHICLE = '0195e2f1-0000-4000-8000-000000000001';

	public function testAnExportIsOneInfoLineNamingWhoWhatAndHowManyRows(): void {
		$logger = new SpyLogger();
		$expenses = $this->createMock(ExpenseMapper::class);
		// The window reaches into the next year, so a row of New Year's Eve is caught and left out.
		$expenses->method('findBetween')->willReturn([
			self::expense('Parking at the Theater', gmmktime(10, 0, 0, 3, 1, 2026)),
			self::expense('Car wash', gmmktime(10, 0, 0, 6, 1, 2026)),
			self::expense('Toll', gmmktime(2, 0, 0, 1, 1, 2027)),
		]);

		$this->service($expenses, $logger)->csv('alice', self::VEHICLE, 2026, 'expenses');

		$this->assertSame([[
			'level' => LogLevel::INFO,
			'message' => 'CSV export',
			'context' => ['app' => 'nextfleet', 'user' => 'alice', 'vehicle' => self::VEHICLE, 'year' => 2026, 'table' => 'expenses', 'rows' => 2],
		]], $logger->lines);
	}

	/** The route takes any word for the table; one with no file is a 400, and nothing was handed out. */
	public function testATableWithNoFileIsRefusedAndNotLogged(): void {
		$logger = new SpyLogger();

		try {
			$this->service($this->createMock(ExpenseMapper::class), $logger)->csv('alice', self::VEHICLE, 2026, 'readings');
			$this->fail('exported');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('No such export', $e->getMessage());
		}
		$this->assertSame([], $logger->lines);
	}

	/**
	 * The file is called by the vehicle's name, as a notice calls it: the plate, else the display
	 * name, else make and model. What a file system could misread goes; with nothing left, the uuid.
	 *
	 * @param array<string, string> $vehicle
	 */
	#[DataProvider('names')]
	public function testTheFileIsCalledByTheVehiclesName(array $vehicle, string $name): void {
		$file = $this->service($this->createMock(ExpenseMapper::class), new SpyLogger(), $vehicle)->csv('alice', self::VEHICLE, 2026, 'expenses');

		$this->assertSame($name, $file['name']);
	}

	/**
	 * A past year's file is called by the plates the vehicle carried then, not by today's. A plate
	 * changed at 23:30 UTC on New Year's Eve names both years: a row of 2026 in New York and one
	 * of 2027 in Berlin can both fall then.
	 */
	public function testAPastYearsFileIsCalledByThePlateOfItsYear(): void {
		$trail = [Audit::fromRow([
			'id' => 1,
			'entity' => Audit::VEHICLE,
			'entity_id' => 7,
			'diff_json' => json_encode(['change' => 'edited', 'fields' => ['plate' => ['B-XY 123', 'K-ZZ 9']]]),
			'created_at' => gmmktime(23, 30, 0, 12, 31, 2026),
			'created_by' => 'alice',
		])];

		$service = $this->service($this->createMock(ExpenseMapper::class), new SpyLogger(), ['plate' => 'K-ZZ 9'], trail: $trail);

		$this->assertSame('B-XY_123-2025-expenses.csv', $service->csv('alice', self::VEHICLE, 2025, 'expenses')['name']);
		$this->assertSame('B-XY_123_K-ZZ_9-2026-expenses.csv', $service->csv('alice', self::VEHICLE, 2026, 'expenses')['name']);
		$this->assertSame('B-XY_123_K-ZZ_9-2027-expenses.csv', $service->csv('alice', self::VEHICLE, 2027, 'expenses')['name']);
		$this->assertSame('K-ZZ_9-2028-expenses.csv', $service->csv('alice', self::VEHICLE, 2028, 'expenses')['name']);
	}

	/** @return array<string, array{array<string, string>, string}> */
	public static function names(): array {
		return [
			'the plate' => [['plate' => 'B-XY 123', 'display_name' => 'Family van'], 'B-XY_123-2026-expenses.csv'],
			'the display name' => [['display_name' => 'Family van', 'manufacturer' => 'VW'], 'Family_van-2026-expenses.csv'],
			'make and model' => [['manufacturer' => 'VW', 'model' => 'Caddy'], 'VW_Caddy-2026-expenses.csv'],
			'a letter a file system could misread' => [['display_name' => 'Käfer'], 'K_fer-2026-expenses.csv'],
			'nothing left of the name' => [['display_name' => '☀ ☀'], self::VEHICLE . '-2026-expenses.csv'],
			'no name at all' => [[], self::VEHICLE . '-2026-expenses.csv'],
		];
	}

	/**
	 * A driver the costs are kept from exports the year without them: no amount on a row
	 * somebody else entered, and no expense of somebody else's at all. Their own stay whole.
	 */
	public function testAFileHoldsNoAmountTheReaderMayNotSee(): void {
		$may = ['view', 'log'];
		$expenses = $this->createMock(ExpenseMapper::class);
		$expenses->method('findBetween')->willReturn([
			self::expense('Toll', gmmktime(10, 0, 0, 3, 1, 2026), 'alice'),
			self::expense('Car wash', gmmktime(10, 0, 0, 6, 1, 2026), 'carol'),
		]);
		$energy = $this->createMock(EnergyMapper::class);
		$energy->method('findBetween')->willReturn([
			Energy::fromRow(['id' => 1, 'uuid' => 'f1', 'vehicle_id' => 7, 'filled_at' => gmmktime(10, 0, 0, 3, 1, 2026), 'filled_at_off' => 60, 'energy' => 'diesel', 'amount' => 42000, 'unit_price' => 1799, 'total' => 7556, 'created_by' => 'alice']),
		]);
		$maintenance = $this->createMock(MaintenanceMapper::class);
		$maintenance->method('findBetween')->willReturn([
			Maintenance::fromRow(['id' => 1, 'uuid' => 'm1', 'vehicle_id' => 7, 'done_at' => gmmktime(10, 0, 0, 3, 1, 2026), 'done_at_off' => 60, 'title' => 'Brakes', 'cost' => 42000, 'created_by' => 'alice']),
		]);

		$service = $this->service($expenses, new SpyLogger(), may: $may, energy: $energy, maintenance: $maintenance);
		$rows = static fn (string $table): array => array_map('str_getcsv', array_slice(explode("\r\n", trim($service->csv('carol', self::VEHICLE, 2026, $table)['body'])), 1));

		$this->assertSame([['e-' . gmmktime(10, 0, 0, 6, 1, 2026)]], array_map(static fn (array $row): array => [$row[0]], $rows('expenses')));
		[$fill] = $rows('energy');
		$this->assertSame(['42000', '', ''], [$fill[7], $fill[8], $fill[9]]);
		[$record] = $rows('maintenance');
		$this->assertSame(['Brakes', ''], [$record[7], $record[9]]);
	}

	/** The stored thousandths, with the unit they count beside them, as `currency` stands beside money. */
	public function testAFillUpFileNamesTheVolumeItsAmountsCount(): void {
		$energy = $this->createMock(EnergyMapper::class);
		$energy->method('findBetween')->willReturn([
			Energy::fromRow(['id' => 1, 'uuid' => 'f1', 'vehicle_id' => 7, 'filled_at' => gmmktime(10, 0, 0, 3, 1, 2026), 'filled_at_off' => -300, 'energy' => 'petrol', 'amount' => 10532, 'unit_price' => 3459, 'total' => 3643, 'created_by' => 'alice']),
		]);
		$service = $this->service($this->createMock(ExpenseMapper::class), new SpyLogger(), ['plate' => 'US 1', 'odo_unit' => 'mi', 'volume_unit' => 'us_gal', 'currency' => 'USD'], energy: $energy);

		[$head, $fill] = array_map('str_getcsv', explode("\r\n", trim($service->csv('alice', self::VEHICLE, 2026, 'energy')['body'], "\u{FEFF}\r\n")));
		$row = array_combine(array_map('strval', $head), $fill);

		$this->assertSame(
			['mi', 'us_gal', '10532', '3459', '3643', 'USD'],
			[$row['odo_unit'], $row['volume_unit'], $row['amount'], $row['unit_price'], $row['total'], $row['currency']],
		);
	}

	/** Each file with a counter names what the vehicle's counter counts, hours as well as distance. */
	#[DataProvider('counters')]
	public function testEachFileWithACounterNamesItsUnit(string $unit): void {
		$at = gmmktime(10, 0, 0, 3, 1, 2026);
		$trips = $this->createMock(TripMapper::class);
		$trips->method('findAnyStartedBetween')->willReturn([
			Trip::fromRow(['id' => 1, 'uuid' => 't1', 'vehicle_id' => 7, 'started_at' => $at, 'started_at_off' => 60, 'ended_at' => $at + 3600, 'ended_at_off' => 60, 'start_odo' => 1200, 'end_odo' => 1206, 'category' => 'business', 'created_at' => $at, 'created_by' => 'alice']),
		]);
		$energy = $this->createMock(EnergyMapper::class);
		$energy->method('findBetween')->willReturn([
			Energy::fromRow(['id' => 1, 'uuid' => 'f1', 'vehicle_id' => 7, 'filled_at' => $at, 'filled_at_off' => 60, 'odo' => 1206, 'energy' => 'diesel', 'amount' => 42000, 'created_by' => 'alice']),
		]);
		$maintenance = $this->createMock(MaintenanceMapper::class);
		$maintenance->method('findBetween')->willReturn([
			Maintenance::fromRow(['id' => 1, 'uuid' => 'm1', 'vehicle_id' => 7, 'done_at' => $at, 'done_at_off' => 60, 'odo' => 1206, 'title' => 'Oil', 'created_by' => 'alice']),
		]);
		$service = $this->service($this->createMock(ExpenseMapper::class), new SpyLogger(), ['plate' => 'B-TR 1', 'odo_unit' => $unit], energy: $energy, maintenance: $maintenance, trips: $trips);

		foreach (['trips', 'energy', 'maintenance'] as $table) {
			[$head, $line] = array_map('str_getcsv', explode("\r\n", trim($service->csv('alice', self::VEHICLE, 2026, $table)['body'], "\u{FEFF}\r\n")));
			$this->assertSame($unit, array_combine(array_map('strval', $head), $line)['odo_unit'], $table);
		}
	}

	/** @return array<string, array{string}> */
	public static function counters(): array {
		return ['kilometres' => ['km'], 'miles' => ['mi'], 'engine hours' => ['h']];
	}

	/** A CNG fill-up counts the gas unit, which the file names after the volume unit. */
	public function testAFillUpFileNamesTheGasItsCngAmountsCount(): void {
		$energy = $this->createMock(EnergyMapper::class);
		$energy->method('findBetween')->willReturn([
			Energy::fromRow(['id' => 1, 'uuid' => 'f1', 'vehicle_id' => 7, 'filled_at' => gmmktime(10, 0, 0, 3, 1, 2026), 'filled_at_off' => 60, 'energy' => 'cng', 'amount' => 4200, 'unit_price' => 1399, 'total' => 588, 'created_by' => 'alice']),
		]);
		$service = $this->service($this->createMock(ExpenseMapper::class), new SpyLogger(), ['plate' => 'US 2', 'volume_unit' => 'us_gal', 'gas_unit' => 'gge', 'currency' => 'USD'], energy: $energy);

		[$head, $fill] = array_map('str_getcsv', explode("\r\n", trim($service->csv('alice', self::VEHICLE, 2026, 'energy')['body'], "\u{FEFF}\r\n")));
		$row = array_combine(array_map('strval', $head), $fill);

		$this->assertSame(['us_gal', 'gge', 'cng', '4200'], [$row['volume_unit'], $row['gas_unit'], $row['energy'], $row['amount']]);
	}

	/** A reader that finds a column by its place still finds every 1.0.0 column: new ones come last. */
	public function testAFillUpFileKeepsTheColumnsOf100InTheirPlaces(): void {
		$service = $this->service($this->createMock(ExpenseMapper::class), new SpyLogger());

		$head = str_getcsv(explode("\r\n", ltrim($service->csv('alice', self::VEHICLE, 2026, 'energy')['body'], "\u{FEFF}"))[0]);

		$this->assertSame(
			['uuid', 'filled', 'filled_offset_min', 'odo', 'second_odo', 'odo_unit', 'energy', 'amount', 'unit_price', 'total', 'currency', 'vat_rate', 'full_tank', 'missed_previous', 'station', 'is_dc', 'location_kind', 'entered_by', 'cost_centre_code', 'cost_centre_name', 'volume_unit', 'gas_unit'],
			$head,
		);
	}

	/**
	 * @param array<string, string> $vehicle
	 * @param list<string> $may what the gate leaves on the vehicle
	 */
	private function service(ExpenseMapper $expenses, SpyLogger $logger, array $vehicle = ['plate' => 'B-XY 123'], array $may = ['view', 'costs'], ?EnergyMapper $energy = null, ?MaintenanceMapper $maintenance = null, ?TripMapper $trips = null, array $trail = []): ExportService {
		$reached = Vehicle::fromRow($vehicle + ['id' => 7, 'uuid' => self::VEHICLE, 'currency' => 'EUR', 'vehicle_type' => 'car', 'jurisdiction' => 'de']);
		$reached->setMay($may);
		$gate = $this->createMock(VehicleGate::class);
		$gate->method('reach')->willReturn($reached);
		$audit = $this->createMock(AuditMapper::class);
		$audit->method('findForEntity')->willReturn($trail);

		return new ExportService(
			$gate,
			$trips ?? $this->createMock(TripMapper::class),
			$energy ?? $this->createMock(EnergyMapper::class),
			$maintenance ?? $this->createMock(MaintenanceMapper::class),
			$expenses,
			$this->createMock(EnteredBy::class),
			$logger,
			new CostsShown(new VehicleAccess($this->createMock(AccessMapper::class), $this->createMock(IUserManager::class), $this->createMock(IGroupManager::class))),
			$this->createMock(CostCentreMapper::class),
			new LogbookPeriods($audit),
		);
	}

	private static function expense(string $notes, int $spentAt, string $createdBy = 'alice'): Expense {
		return Expense::fromRow(['id' => 1, 'uuid' => 'e-' . $spentAt, 'vehicle_id' => 7, 'spent_at' => $spentAt, 'spent_at_off' => 60, 'category' => 'other', 'amount' => 500, 'notes' => $notes, 'created_by' => $createdBy]);
	}
}
