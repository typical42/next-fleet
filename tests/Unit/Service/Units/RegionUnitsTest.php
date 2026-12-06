<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Units;

use OCA\NextFleet\Service\Units\RegionUnits;
use OCA\NextFleet\Service\Units\Units;
use PHPUnit\Framework\TestCase;

/**
 * The table tools/cldr-units.mjs writes from CLDR. Its rows are CLDR's, so these regions are a
 * check that the script read the file it was given, not a second source of truth.
 */
class RegionUnitsTest extends TestCase {
	/** @return iterable<string, array{?string, string, string, string}> region, counter, volume, consumption */
	public static function regions(): iterable {
		yield 'the United States' => ['US', 'mi', 'us_gal', 'mpg_us'];
		yield 'the United Kingdom buys litres and reads miles per gallon' => ['GB', 'mi', 'l', 'mpg_uk'];
		yield 'Canada, as CLDR has it' => ['CA', 'km', 'l', 'mpg_uk'];
		yield 'Japan' => ['JP', 'km', 'l', 'km_l'];
		yield 'Germany' => ['DE', 'km', 'l', 'l_100km'];
		yield 'Brazil' => ['BR', 'km', 'l', 'km_l'];
		yield 'a region CLDR does not name' => ['AQ', 'km', 'l', 'l_100km'];
		yield 'a locale without a region' => [null, 'km', 'l', 'l_100km'];
	}

	/** @dataProvider regions */
	public function testARegionTakesCldrsUnits(?string $region, string $counter, string $volume, string $consumption): void {
		$this->assertSame(
			['odo_unit' => $counter, 'volume_unit' => $volume, 'consumption_unit' => $consumption],
			RegionUnits::of($region),
		);
	}

	/** A unit the vehicle cannot take would fail every create in that region. */
	public function testEveryUnitInTheTableIsOneAVehicleTakes(): void {
		foreach ([RegionUnits::WORLD, ...array_values(RegionUnits::REGIONS)] as $row) {
			$this->assertContains($row['odo_unit'], Units::of(Units::DISTANCE));
			$this->assertContains($row['volume_unit'], Units::of(Units::VOLUME));
			$this->assertContains($row['consumption_unit'], Units::of(Units::CONSUMPTION));
		}
	}

	public function testItNamesItsCldrRelease(): void {
		$this->assertMatchesRegularExpression('/^\d+(\.\d+)*$/', RegionUnits::CLDR);
	}
}
