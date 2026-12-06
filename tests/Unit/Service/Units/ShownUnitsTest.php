<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Units;

use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Exception\StaleUpdateException;
use OCA\NextFleet\Exception\UnitsChangedException;
use OCA\NextFleet\Service\Units\ShownUnits;
use PHPUnit\Framework\TestCase;

/**
 * A sheet states the units it showed its numbers in; a vehicle whose units changed since refuses
 * them rather than store 12 gal as 12 l (docs/api.md#units-the-sheet-showed).
 */
class ShownUnitsTest extends TestCase {
	private static function held(): Vehicle {
		$vehicle = new Vehicle();
		$vehicle->setOdoUnit('mi');
		$vehicle->setVolumeUnit('l');
		$vehicle->setGasUnit('kg');

		return $vehicle;
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function taken(): iterable {
		yield 'no units: as before' => [[]];
		yield 'null: as before' => [['units' => null]];
		yield 'nothing to compare' => [['units' => []]];
		yield 'the counter only' => [['units' => ['odo_unit' => 'mi']]];
		yield 'all three' => [['units' => ['odo_unit' => 'mi', 'volume_unit' => 'l', 'gas_unit' => 'kg']]];
	}

	/**
	 * @param array<string, mixed> $fields
	 * @dataProvider taken
	 */
	public function testUnitsTheVehicleStillHasAreTaken(array $fields): void {
		$this->expectNotToPerformAssertions();

		ShownUnits::check(self::held(), $fields);
	}

	/** @return iterable<string, array{array<string, string>}> */
	public static function moved(): iterable {
		yield 'the counter' => [['odo_unit' => 'km']];
		yield 'the volume, beside a counter that stayed' => [['odo_unit' => 'mi', 'volume_unit' => 'us_gal']];
		yield 'the gas' => [['gas_unit' => 'gge']];
	}

	/**
	 * @param array<string, string> $units
	 * @dataProvider moved
	 */
	public function testAUnitThatChangedSinceRefusesTheWriteAsStale(array $units): void {
		try {
			ShownUnits::check(self::held(), ['units' => $units]);
			$this->fail('a moved unit was taken');
		} catch (UnitsChangedException $e) {
			$this->assertInstanceOf(StaleUpdateException::class, $e, 'a 412 wherever a stale write is one');
			$this->assertSame('units_changed', $e->reason);
		}
	}

	/** @return iterable<string, array{mixed}> */
	public static function malformed(): iterable {
		yield 'a word' => ['mi'];
		yield 'a list' => [['mi', 'l']];
		yield 'a unit that is not a word' => [['odo_unit' => 5]];
		yield 'a column that is not a unit' => [['consumption_unit' => 'mpg_us']];
	}

	/** @dataProvider malformed */
	public function testUnitsThatAreNotTheVehiclesUnitColumnsAreA400(mixed $units): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('units');

		ShownUnits::check(self::held(), ['units' => $units]);
	}
}
