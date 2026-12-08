<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Units;

use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Units\FigureUnits;
use PHPUnit\Framework\TestCase;

/**
 * The units a reader's Worked-out Figures are shown in: each vehicle's own, or the reader's Unit
 * Defaults (CONTEXT.md).
 */
class FigureUnitsTest extends TestCase {
	private const METRIC = ['odo_unit' => 'km', 'volume_unit' => 'l', 'gas_unit' => 'kg', 'consumption_unit' => 'l_100km'];
	private const US = ['odo_unit' => 'mi', 'volume_unit' => 'us_gal', 'gas_unit' => 'gge', 'consumption_unit' => 'mpg_us'];

	public function testEachVehiclesUnitsLeaveADistanceAsItIs(): void {
		$units = FigureUnits::each();

		$this->assertSame('mi', $units->counter('mi'));
		$this->assertSame(161, $units->distance(161, 'mi'));
	}

	/**
	 * A trip's distance converts alone, half up to a whole unit, as the German papers convert it:
	 * 100 mi is 160.9344 km, and 12 573 km is exactly 7 812.5 mi.
	 */
	public function testTheReadersUnitsConvertADistanceToAWholeUnit(): void {
		$this->assertSame('km', FigureUnits::of(self::METRIC)->counter('mi'));
		$this->assertSame(161, FigureUnits::of(self::METRIC)->distance(100, 'mi'));
		$this->assertSame(7813, FigureUnits::of(self::US)->distance(12573, 'km'));
		$this->assertSame(500, FigureUnits::of(self::METRIC)->distance(500, 'km'));
	}

	/** Hours have no distance to convert to: a counter of hours stays its own. */
	public function testHoursStayHours(): void {
		$units = FigureUnits::of(self::US);

		$this->assertSame('h', $units->counter('h'));
		$this->assertSame(12, $units->distance(12, 'h'));
	}

	/** Each vehicle's own units leave its figure as the vehicle works it out. */
	public function testEachVehiclesUnitsLeaveAConsumptionAsItIs(): void {
		$figure = ['energy' => 'petrol', 'amount' => 10000, 'distance' => 300, 'per' => 'mi', 'value' => 30.0, 'unit' => 'mpg_us'];

		$this->assertSame(['amount' => 10000, 'distance' => 300, 'per' => 'mi', 'value' => 30.0, 'unit' => 'mpg_us'], FigureUnits::each()->consumption($figure, self::vehicle('mi', 'us_gal', 'kg', 'mpg_us')));
		$this->assertSame('us_gal', FigureUnits::each()->amountUnit('petrol', self::vehicle('mi', 'us_gal', 'kg', 'mpg_us')));
		$this->assertSame('m3', FigureUnits::each()->amountUnit('cng', self::vehicle('km', 'l', 'm3', 'l_100km')));
		$this->assertNull(FigureUnits::each()->amountUnit('electricity', self::vehicle('km', 'l', 'kg', 'l_100km')));
	}

	/**
	 * 10 US gallons over 300 miles is 30 mpg, which is 7.84 l/100 km: the amount and the distance
	 * are shown in the reader's units, and the figure is worked out from them unrounded.
	 */
	public function testALiquidIsWorkedOutInTheReadersConsumptionUnit(): void {
		$units = FigureUnits::of(self::METRIC);
		$vehicle = self::vehicle('mi', 'us_gal', 'kg', 'mpg_us');

		$shown = $units->consumption(['energy' => 'petrol', 'amount' => 10000, 'distance' => 300, 'per' => 'mi', 'value' => 30.0, 'unit' => 'mpg_us'], $vehicle);

		$this->assertNotNull($shown);
		$this->assertSame([37854, 483, 'km', 'l_100km'], [$shown['amount'], $shown['distance'], $shown['per'], $shown['unit']]);
		$this->assertEqualsWithDelta(7.8404, $shown['value'], 0.0001);
		$this->assertSame('l', $units->amountUnit('petrol', $vehicle));
	}

	/** 30 kWh per 100 mi is 18.64 kWh per 100 km; watt-hours have no other unit. */
	public function testElectricityIsPerHundredOfTheReadersDistance(): void {
		$shown = FigureUnits::of(self::METRIC)->consumption(['energy' => 'electricity', 'amount' => 30000, 'distance' => 100, 'per' => 'mi', 'value' => 30.0, 'unit' => null], self::vehicle('mi', 'l', 'kg', 'l_100km'));

		$this->assertNotNull($shown);
		$this->assertSame([30000, 161, 'km', null], [$shown['amount'], $shown['distance'], $shown['per'], $shown['unit']]);
		$this->assertEqualsWithDelta(30 / 1.609344, $shown['value'], 1e-9);
	}

	/** 10 GGE are 25.673328 kg; over 200 mi (321.8688 km) that is 7.976 kg per 100 km. */
	public function testCngIsShownInTheReadersGasUnit(): void {
		$units = FigureUnits::of(self::METRIC);
		$vehicle = self::vehicle('mi', 'l', 'gge', 'l_100km');

		$shown = $units->consumption(['energy' => 'cng', 'amount' => 10000, 'distance' => 200, 'per' => 'mi', 'value' => 5.0, 'unit' => null], $vehicle);

		$this->assertNotNull($shown);
		$this->assertSame([25673, 322, 'km', null], [$shown['amount'], $shown['distance'], $shown['per'], $shown['unit']]);
		$this->assertEqualsWithDelta(25.673328142 / 321.8688 * 100, $shown['value'], 1e-9);
		$this->assertSame('kg', $units->amountUnit('cng', $vehicle));
	}

	/**
	 * A cubic metre of gas has no mass to convert to, so it stays in cubic metres; the distance
	 * still converts.
	 */
	public function testCubicMetresOfGasStayCubicMetres(): void {
		$units = FigureUnits::of(self::METRIC);
		$vehicle = self::vehicle('mi', 'l', 'm3', 'l_100km');

		$shown = $units->consumption(['energy' => 'cng', 'amount' => 50000, 'distance' => 200, 'per' => 'mi', 'value' => 25.0, 'unit' => null], $vehicle);

		$this->assertNotNull($shown);
		$this->assertSame([50000, 322, 'km'], [$shown['amount'], $shown['distance'], $shown['per']]);
		$this->assertEqualsWithDelta(50 / 321.8688 * 100, $shown['value'], 1e-9);
		$this->assertSame('m3', $units->amountUnit('cng', $vehicle));
	}

	/** On a counter of hours the volume converts and the hours stay: 5 US gallons in 10 h is 1.89 l/h. */
	public function testALiquidPerHourConvertsItsVolumeOnly(): void {
		$shown = FigureUnits::of(self::METRIC)->consumption(['energy' => 'diesel', 'amount' => 5000, 'distance' => 10, 'per' => 'h', 'value' => 0.5, 'unit' => null], self::vehicle('h', 'us_gal', 'kg', 'l_100km'));

		$this->assertNotNull($shown);
		$this->assertSame([18927, 10, 'h', null], [$shown['amount'], $shown['distance'], $shown['per'], $shown['unit']]);
		$this->assertEqualsWithDelta(5 * 3.785411784 / 10, $shown['value'], 1e-9);
	}

	/** A form that divides by the volume has no figure for a segment that burnt nothing. */
	public function testNothingBurntHasNoFigureInDistancePerVolume(): void {
		$units = FigureUnits::of(['odo_unit' => 'km', 'volume_unit' => 'l', 'gas_unit' => 'kg', 'consumption_unit' => 'km_l']);

		$this->assertNull($units->consumption(['energy' => 'petrol', 'amount' => 0, 'distance' => 300, 'per' => 'mi', 'value' => 0.0, 'unit' => 'l_100km'], self::vehicle('mi', 'l', 'kg', 'l_100km')));
	}

	private static function vehicle(string $odo, string $volume, string $gas, string $consumption): Vehicle {
		$vehicle = new Vehicle();
		$vehicle->setOdoUnit($odo);
		$vehicle->setVolumeUnit($volume);
		$vehicle->setGasUnit($gas);
		$vehicle->setConsumptionUnit($consumption);

		return $vehicle;
	}
}
