<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Units;

use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Units\UnitChange;
use PHPUnit\Framework\TestCase;

class UnitChangeTest extends TestCase {
	private function vehicle(string $odo = 'km', string $volume = 'l', string $gas = 'kg', ?string $second = null): Vehicle {
		$vehicle = new Vehicle();
		$vehicle->setOdoUnit($odo);
		$vehicle->setVolumeUnit($volume);
		$vehicle->setGasUnit($gas);
		$vehicle->setSecondUnit($second);

		return $vehicle;
	}

	public function testAChangeNamesEachUnitThatDiffersAndWhatConverts(): void {
		$this->assertSame(
			['units' => ['odo_unit' => ['from' => 'km', 'to' => 'mi'], 'volume_unit' => ['from' => 'l', 'to' => 'us_gal']], 'convert' => ['volume_unit']],
			UnitChange::ask($this->vehicle(), ['odo_unit' => 'mi', 'volume_unit' => 'us_gal', 'gas_unit' => 'kg', 'convert' => ['volume_unit']]),
		);
	}

	public function testTheQueryNamesTheConvertedUnitsInOneWord(): void {
		$this->assertSame(
			['odo_unit', 'gas_unit'],
			UnitChange::ask($this->vehicle(), ['odo_unit' => 'mi', 'gas_unit' => 'gge', 'convert' => 'odo_unit,gas_unit'])['convert'],
		);
	}

	public function testHoursAndCubicMetresAreOnlyRelabelled(): void {
		$this->assertSame([], UnitChange::ask($this->vehicle(), ['odo_unit' => 'h'])['convert']);
		$this->assertSame([], UnitChange::ask($this->vehicle(), ['gas_unit' => 'm3'])['convert']);

		$this->expectExceptionMessage('odo_unit cannot convert h; relabel it instead');
		UnitChange::ask($this->vehicle('h'), ['odo_unit' => 'km', 'convert' => ['odo_unit']]);
	}

	public function testCubicMetresDoNotConvert(): void {
		$this->expectExceptionMessage('gas_unit cannot convert m3; relabel it instead');
		UnitChange::ask($this->vehicle(), ['gas_unit' => 'm3', 'convert' => ['gas_unit']]);
	}

	public function testARequestThatChangesNothingIsRefused(): void {
		$this->expectExceptionMessage('the request changes no unit');
		UnitChange::ask($this->vehicle('mi'), ['odo_unit' => 'mi', 'volume_unit' => '']);
	}

	public function testAnUnknownUnitIsRefused(): void {
		$this->expectExceptionMessage('volume_unit is one of l, us_gal, uk_gal');
		UnitChange::ask($this->vehicle(), ['volume_unit' => 'barrel']);
	}

	public function testOnlyAChangedUnitConverts(): void {
		$this->expectExceptionMessage('convert names a unit the request does not change');
		UnitChange::ask($this->vehicle(), ['odo_unit' => 'mi', 'convert' => ['volume_unit']]);
	}

	public function testTheMainCounterCountsNoHoursBesideTheHourCounter(): void {
		$this->expectExceptionMessage('odo_unit cannot count hours beside the hours of second_unit');
		UnitChange::ask($this->vehicle('km', second: 'h'), ['odo_unit' => 'h']);
	}

	/** @return iterable<string, array{array<string, ?int>, array<string, ?int>, ?int}> */
	public static function trips(): iterable {
		yield 'both counters: from them' => [['start_odo' => 1000, 'end_odo' => 1001, 'distance' => 1], ['start_odo' => 621, 'end_odo' => 622, 'distance' => 1], 1];
		yield 'both counters round apart' => [['start_odo' => 1000, 'end_odo' => 1002, 'distance' => 2], ['start_odo' => 621, 'end_odo' => 623, 'distance' => 1], 2];
		yield 'only a distance: alone' => [['start_odo' => null, 'end_odo' => null, 'distance' => 2], ['start_odo' => null, 'end_odo' => null, 'distance' => 1], 1];
		yield 'one counter: alone' => [['start_odo' => 1000, 'end_odo' => null, 'distance' => 2], ['start_odo' => 621, 'end_odo' => null, 'distance' => 1], 1];
		yield 'counters and no distance' => [['start_odo' => 1000, 'end_odo' => 1002, 'distance' => null], ['start_odo' => 621, 'end_odo' => 623, 'distance' => null], null];
	}

	/**
	 * A trip keeps fitting the counters it states.
	 *
	 * @dataProvider trips
	 * @param array<string, ?int> $before
	 * @param array<string, ?int> $after each value converted alone
	 */
	public function testAConvertedTripTakesItsDistanceFromItsCounters(array $before, array $after, ?int $expected): void {
		$this->assertSame($expected, UnitChange::distance($before, $after));
	}
}
