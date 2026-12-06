<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Figures;

use OCA\NextFleet\Db\Energy;
use OCA\NextFleet\Db\EnergyMapper;
use OCA\NextFleet\Db\Expense;
use OCA\NextFleet\Db\ExpenseMapper;
use OCA\NextFleet\Db\Maintenance;
use OCA\NextFleet\Db\MaintenanceMapper;
use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Db\OdoReadingMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Entries\OdometerService;
use OCA\NextFleet\Service\Figures\ConsumptionService;
use OCA\NextFleet\Service\Figures\CostService;
use PHPUnit\Framework\TestCase;

/**
 * Cost per 100 km over a period (docs/architecture.md#numbers-consumption-cost-emissions). The
 * mappers are stores: the period filter is the mapper's, so each store holds only in-period rows.
 */
class CostServiceTest extends TestCase {
	private const VEHICLE_ID = 7;

	/** @var list<Energy> */
	private array $fills = [];
	/** @var list<Maintenance> */
	private array $records = [];
	/** @var list<Expense> */
	private array $expenses = [];
	/** @var list<OdoReading> */
	private array $readingRows = [];

	protected function setUp(): void {
		$this->fills = [];
		$this->records = [];
		$this->expenses = [];
		$this->readingRows = [];
	}

	public function testEveryCostInThePeriodOverTheDistanceDrivenInIt(): void {
		$this->reading(100, 10000);
		$this->reading(900, 11000);
		$this->fill(8000, 1900);
		$this->maintain(12000, 1900);
		$this->spend(5000, null);

		$this->assertSame([
			'currency' => 'EUR',
			'net' => false,
			'per' => 'km',
			'distance' => 1000,
			'hours' => null,
			'total' => 25000,
			'energy' => 8000,
			'maintenance' => 12000,
			'expenses' => [['category' => null, 'total' => 5000]],
			'value' => 2500.0,
			'energy_value' => 800.0,
			'value_per_hour' => null,
			'energy_value_per_hour' => null,
			'tco' => null,
			'incomplete' => false,
			'unstated' => false,
		], $this->of($this->vehicle()));
	}

	public function testTcoAddsTheDepreciationPerHundredKilometresOverTheHoldingPeriod(): void {
		$this->reading(-500, 5000);
		$this->reading(0, 10000);
		$this->reading(900, 11000);
		$this->reading(1500, 15000);
		$this->fill(8000, 1900);
		$this->maintain(12000, 1900);
		$this->spend(5000, null);

		$cost = $this->of($this->vehicle(purchase: 3000000, residual: 1000000));

		$this->assertSame(2500.0, $cost['value']);
		$this->assertSame(22500.0, $cost['tco']);
	}

	public function testTcoHidesWhenPurchaseOrResidualIsEmpty(): void {
		$this->reading(100, 10000);
		$this->reading(900, 11000);
		$this->fill(8000, 1900);

		$this->assertNull($this->of($this->vehicle(purchase: 3000000))['tco']);
		$this->assertNull($this->of($this->vehicle(residual: 1000000))['tco']);
		$this->assertSame(200800.0, $this->of($this->vehicle(purchase: 3000000, residual: 1000000))['tco']);
	}

	public function testAReclaimerSeesEachRowNetOfItsOwnRate(): void {
		$this->reading(100, 10000);
		$this->reading(900, 11000);
		$this->fill(11900, 1900);
		$this->maintain(10700, 700);
		$this->spend(5000, 0);

		$cost = $this->of($this->vehicle(), net: true);

		$this->assertTrue($cost['net']);
		$this->assertSame(25000, $cost['total']);
		$this->assertSame(10000, $cost['energy']);
		$this->assertSame(2500.0, $cost['value']);
		$this->assertFalse($cost['unstated']);
	}

	public function testUnderNetARowWithoutAStatedRateCountsGrossAndTheFigureSaysSo(): void {
		$this->reading(100, 10000);
		$this->reading(900, 11000);
		$this->fill(11900, 1900);
		$this->spend(5000, null);

		$cost = $this->of($this->vehicle(), net: true);

		$this->assertSame(15000, $cost['total']);
		$this->assertTrue($cost['unstated']);
	}

	public function testAFillUpWithoutAPriceMakesTheFigureIncomplete(): void {
		$this->reading(100, 10000);
		$this->reading(900, 11000);
		$this->fill(8000, 1900);
		$this->fill(null, 1900);

		$cost = $this->of($this->vehicle());

		$this->assertSame(8000, $cost['energy']);
		$this->assertTrue($cost['incomplete']);
	}

	public function testAMaintenanceRecordWithoutACostLeavesTheFigureComplete(): void {
		$this->reading(100, 10000);
		$this->reading(900, 11000);
		$this->maintain(null, null);

		$cost = $this->of($this->vehicle(), net: true);

		$this->assertFalse($cost['incomplete']);
		$this->assertFalse($cost['unstated']);
	}

	public function testWithoutADistanceInThePeriodTheCostIsATotalForThePeriod(): void {
		$this->reading(100, 10000);
		$this->reading(900, 11000, flagged: true);
		$this->fill(8000, 1900);
		$this->spend(5000, null);

		$cost = $this->of($this->vehicle());

		$this->assertNull($cost['distance']);
		$this->assertSame(13000, $cost['total']);
		$this->assertSame(8000, $cost['energy']);
		$this->assertNull($cost['value']);
		$this->assertNull($cost['energy_value']);
	}

	public function testAPeriodWithoutRowsHasNoCostRatherThanZero(): void {
		$this->reading(100, 10000);
		$this->reading(900, 11000);

		$cost = $this->of($this->vehicle(purchase: 3000000, residual: 1000000));

		$this->assertSame(1000, $cost['distance']);
		$this->assertNull($cost['total']);
		$this->assertNull($cost['energy']);
		$this->assertNull($cost['value']);
		$this->assertNull($cost['energy_value']);
		$this->assertNull($cost['tco']);
	}

	public function testARecordWithoutACostStillMakesThePeriodCostZero(): void {
		$this->reading(100, 10000);
		$this->reading(900, 11000);
		$this->maintain(null, null);

		$cost = $this->of($this->vehicle());

		$this->assertSame(0, $cost['total']);
		$this->assertSame(0, $cost['energy']);
		$this->assertSame(0.0, $cost['value']);
	}

	/**
	 * The Statistics table breaks the expenses out by category, in the sheet's order; one
	 * without a category is not "other", it is unstated, and comes last.
	 */
	public function testExpensesAreItemisedByCategoryNetOfTheirOwnRate(): void {
		$this->spend(5000, null);
		$this->spend(11900, 1900, 'toll');
		$this->spend(30000, null, 'insurance');
		$this->spend(2380, 1900, 'toll');

		$cost = $this->of($this->vehicle(), net: true);

		$this->assertSame([
			['category' => 'insurance', 'total' => 30000],
			['category' => 'toll', 'total' => 12000],
			['category' => null, 'total' => 5000],
		], $cost['expenses']);
		$this->assertSame(0, $cost['maintenance']);
		$this->assertSame(47000, $cost['total']);
	}

	/** The column takes any word, so one the sheet does not offer still adds up to the total. */
	public function testACategoryTheSheetDoesNotOfferIsStillItemised(): void {
		$this->spend(5000, null);
		$this->spend(700, null, 'ferry');
		$this->spend(900, null, 'tax');

		$this->assertSame([
			['category' => 'tax', 'total' => 900],
			['category' => 'ferry', 'total' => 700],
			['category' => null, 'total' => 5000],
		], $this->of($this->vehicle())['expenses']);
	}

	public function testAPeriodWithoutRowsItemisesNothing(): void {
		$cost = $this->of($this->vehicle());

		$this->assertNull($cost['maintenance']);
		$this->assertNull($cost['expenses']);
	}

	public function testAnHourCountedVehicleCostsPerHour(): void {
		$this->reading(100, 1000);
		$this->reading(900, 1040);
		$this->fill(8000, null);

		$cost = $this->of($this->vehicle(odoUnit: 'h'));

		$this->assertSame('h', $cost['per']);
		$this->assertSame(200.0, $cost['value']);
	}

	public function testATwoCounterVehicleCostsPerHundredKilometres(): void {
		$this->reading(100, 10000);
		$this->reading(900, 10500);
		$this->fill(8000, null);

		$cost = $this->of($this->vehicle(secondUnit: 'h'));

		$this->assertSame('km', $cost['per']);
		$this->assertSame(1600.0, $cost['value']);
	}

	public function testATwoCounterVehicleAlsoCostsPerEngineHour(): void {
		$this->reading(100, 10000);
		$this->reading(900, 10500);
		$this->reading(100, 2000, counter: OdoReading::SECOND);
		$this->reading(900, 2040, counter: OdoReading::SECOND);
		$this->fill(8000, null);
		$this->maintain(4000, null);

		$cost = $this->of($this->vehicle(secondUnit: 'h'));

		$this->assertSame(40, $cost['hours']);
		$this->assertSame(300.0, $cost['value_per_hour']);
		$this->assertSame(200.0, $cost['energy_value_per_hour']);
	}

	public function testWithoutEngineHoursInThePeriodThereIsNoCostPerHour(): void {
		$this->reading(100, 10000);
		$this->reading(900, 10500);
		$this->reading(100, 2000, counter: OdoReading::SECOND);
		$this->reading(900, 2000, counter: OdoReading::SECOND);
		$this->fill(8000, null);

		$cost = $this->of($this->vehicle(secondUnit: 'h'));

		$this->assertNull($cost['hours']);
		$this->assertNull($cost['value_per_hour']);
		$this->assertSame(1600.0, $cost['value']);
	}

	public function testAVehicleWithoutACurrencyHasNoCostPerHourEither(): void {
		$this->reading(100, 2000, counter: OdoReading::SECOND);
		$this->reading(900, 2040, counter: OdoReading::SECOND);
		$this->fill(8000, null);

		$cost = $this->of($this->vehicle(currency: null, secondUnit: 'h'));

		$this->assertSame(40, $cost['hours']);
		$this->assertNull($cost['value_per_hour']);
		$this->assertNull($cost['energy_value_per_hour']);
	}

	public function testAVehicleWithoutACurrencyHasNoCostFigures(): void {
		$this->reading(100, 10000);
		$this->reading(900, 11000);
		$this->fill(8000, 1900);

		$cost = $this->of($this->vehicle(currency: null));

		$this->assertNull($cost['currency']);
		$this->assertNull($cost['total']);
		$this->assertNull($cost['energy']);
		$this->assertNull($cost['value']);
		$this->assertNull($cost['energy_value']);
	}

	/**
	 * The year route's months and year in one read: each row counts in the period it fell in,
	 * and only there, and every period spreads the holding's depreciation over the same distance.
	 */
	public function testManyPeriodsEachCountTheRowsThatFellInThem(): void {
		$this->reading(0, 10000);
		$this->reading(1000, 11000);
		$this->reading(2000, 13000);
		$this->fill(8000, null);
		$this->maintain(12000, null);
		$this->records[0]->setDoneAt(1500);

		$costs = $this->service()->periods($this->vehicle(purchase: 3000000, residual: 1000000), [[0, 1000], [1000, 2000], [0, 2000]], false);

		$this->assertSame([8000, 0, 8000], array_column($costs, 'energy'));
		$this->assertSame([0, 12000, 12000], array_column($costs, 'maintenance'));
		$this->assertSame([1000, 2000, 3000], array_column($costs, 'distance'));
		// 2 000 000 cents over 3 000 km is 66 666.67 per 100 km, beside each period's own cost.
		$this->assertEqualsWithDelta([800.0 + 200000 / 3, 600.0 + 200000 / 3, 20000 / 30 + 200000 / 3], array_column($costs, 'tco'), 0.001);
	}

	/**
	 * The year rated over its months, as Statistics rates a range: a month that moved without a
	 * cost counts at 0, a cost where the counter stood still does not count. 70 € over 1,600 km,
	 * and over 20 engine hours.
	 */
	public function testAWholeIsRatedOverThePeriodsThatMoved(): void {
		foreach ([[0, 10000, 100], [1000, 10000, 100], [2000, 10800, 110], [3000, 11600, 120]] as [$at, $km, $hours]) {
			$this->reading($at, $km);
			$this->reading($at, $hours, counter: OdoReading::SECOND);
		}
		$this->fill(6000, null);
		$this->maintain(7000, null);
		$this->records[0]->setDoneAt(2500);

		$costs = $this->service()->periods($this->vehicle(secondUnit: 'h', purchase: 3000000, residual: 1000000), [[0, 1000], [1000, 2000], [2000, 3000], [0, 3000]], false, whole: true);

		$this->assertSame([null, 800, 800, 1600], array_column($costs, 'distance'));
		$this->assertSame([null, 10, 10, 20], array_column($costs, 'hours'));
		$this->assertSame(13000, $costs[3]['total']);
		$this->assertSame(437.5, $costs[3]['value']);
		$this->assertSame(0.0, $costs[3]['energy_value']);
		$this->assertSame(350.0, $costs[3]['value_per_hour']);
		$this->assertSame(0.0, $costs[3]['energy_value_per_hour']);
		// 2 000 000 cents over the holding's 1 600 km.
		$this->assertEqualsWithDelta(437.5 + 125000.0, $costs[3]['tco'], 0.001);
	}

	/**
	 * The sum alone, as a budget holds it: of()'s total without a reading of the counter, net of
	 * each row's own rate, a row without one gross.
	 */
	public function testTheTotalSumsTheCostsAndReadsNoCounter(): void {
		$this->fill(11900, 1900);
		$this->maintain(10700, 700);
		$this->spend(5000, null);
		$this->fill(null, 1900);
		$readings = $this->createMock(OdoReadingMapper::class);
		$readings->expects($this->never())->method($this->anything());
		$energy = $this->createMock(EnergyMapper::class);
		$energy->method('findBetween')->willReturnCallback(fn (): array => $this->fills);
		$maintenance = $this->createMock(MaintenanceMapper::class);
		$maintenance->method('findBetween')->willReturnCallback(fn (): array => $this->records);
		$expenses = $this->createMock(ExpenseMapper::class);
		$expenses->method('findBetween')->willReturnCallback(fn (): array => $this->expenses);
		$service = new CostService(new ConsumptionService($energy, $readings), $energy, $maintenance, $expenses);

		$this->assertSame(27600, $service->total($this->vehicle(), 0, 1000, false));
		$this->assertSame(25000, $service->total($this->vehicle(), 0, 1000, true));
	}

	/** @return array<string, mixed> */
	private function of(Vehicle $vehicle, bool $net = false): array {
		return $this->service()->of($vehicle, 0, 1000, $net);
	}

	private function service(): CostService {
		$energy = $this->createMock(EnergyMapper::class);
		$energy->method('findBetween')->willReturnCallback(fn (): array => $this->fills);
		$maintenance = $this->createMock(MaintenanceMapper::class);
		$maintenance->method('findBetween')->willReturnCallback(fn (): array => $this->records);
		$expenses = $this->createMock(ExpenseMapper::class);
		$expenses->method('findBetween')->willReturnCallback(fn (): array => $this->expenses);
		$readings = $this->createMock(OdoReadingMapper::class);
		FakeChain::onto($readings, fn (): array => $this->readingRows);

		return new CostService(new ConsumptionService($energy, $readings), $energy, $maintenance, $expenses);
	}

	private function vehicle(?string $currency = 'EUR', string $odoUnit = 'km', ?string $secondUnit = null, ?int $purchase = null, ?int $residual = null): Vehicle {
		return Vehicle::fromRow([
			'id' => self::VEHICLE_ID,
			'currency' => $currency,
			'odo_unit' => $odoUnit,
			'second_unit' => $secondUnit,
			'purchase_price' => $purchase,
			'residual_est' => $residual,
		]);
	}

	private function reading(int $at, int $value, bool $flagged = false, string $counter = OdoReading::MAIN): void {
		$this->readingRows[] = OdoReading::fromRow([
			'id' => count($this->readingRows) + 1,
			'vehicle_id' => self::VEHICLE_ID,
			'read_at' => $at,
			'read_at_off' => 120,
			'value' => $value,
			'origin' => OdometerService::OBSERVED,
			'flagged' => $flagged,
			'source_type' => OdoReading::MANUAL,
			'counter' => $counter,
		]);
	}

	private function fill(?int $total, ?int $vatRate): void {
		$this->fills[] = Energy::fromRow([
			'id' => count($this->fills) + 1,
			'vehicle_id' => self::VEHICLE_ID,
			'filled_at' => 500,
			'filled_at_off' => 120,
			'energy' => 'petrol',
			'amount' => 40000,
			'total' => $total,
			'vat_rate' => $vatRate,
		]);
	}

	private function maintain(?int $cost, ?int $vatRate): void {
		$this->records[] = Maintenance::fromRow([
			'id' => count($this->records) + 1,
			'vehicle_id' => self::VEHICLE_ID,
			'done_at' => 500,
			'done_at_off' => 120,
			'title' => 'Oil change',
			'cost' => $cost,
			'vat_rate' => $vatRate,
		]);
	}

	private function spend(int $amount, ?int $vatRate, ?string $category = null): void {
		$this->expenses[] = Expense::fromRow([
			'id' => count($this->expenses) + 1,
			'vehicle_id' => self::VEHICLE_ID,
			'spent_at' => 500,
			'spent_at_off' => 120,
			'category' => $category,
			'amount' => $amount,
			'vat_rate' => $vatRate,
		]);
	}
}
