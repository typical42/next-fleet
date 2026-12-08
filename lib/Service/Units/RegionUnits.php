<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Units;

/**
 * The units a new vehicle takes in each region, from the unit preferences of CLDR 46
 * (common/supplemental/units.xml). Written by tools/cldr-units.mjs; do not edit, run it again.
 *
 * @psalm-type RegionUnitsRow = array{odo_unit: string, volume_unit: string, consumption_unit: string}
 */
final class RegionUnits {
	/** The CLDR release the table is from. */
	public const CLDR = '46';

	/**
	 * The world's units: what a region takes that the table does not list.
	 *
	 * @var RegionUnitsRow
	 */
	public const WORLD = ['odo_unit' => 'km', 'volume_unit' => 'l', 'consumption_unit' => 'l_100km'];

	/**
	 * Each region whose units differ from the world's, by its ISO 3166 code.
	 *
	 * @var array<string, RegionUnitsRow>
	 */
	public const REGIONS = [
		'BR' => ['odo_unit' => 'km', 'volume_unit' => 'l', 'consumption_unit' => 'km_l'],
		'CA' => ['odo_unit' => 'km', 'volume_unit' => 'l', 'consumption_unit' => 'mpg_uk'],
		'GB' => ['odo_unit' => 'mi', 'volume_unit' => 'l', 'consumption_unit' => 'mpg_uk'],
		'IT' => ['odo_unit' => 'km', 'volume_unit' => 'l', 'consumption_unit' => 'km_l'],
		'JP' => ['odo_unit' => 'km', 'volume_unit' => 'l', 'consumption_unit' => 'km_l'],
		'KR' => ['odo_unit' => 'km', 'volume_unit' => 'l', 'consumption_unit' => 'km_l'],
		'MX' => ['odo_unit' => 'km', 'volume_unit' => 'l', 'consumption_unit' => 'km_l'],
		'MY' => ['odo_unit' => 'km', 'volume_unit' => 'l', 'consumption_unit' => 'km_l'],
		'NL' => ['odo_unit' => 'km', 'volume_unit' => 'l', 'consumption_unit' => 'km_l'],
		'TH' => ['odo_unit' => 'km', 'volume_unit' => 'l', 'consumption_unit' => 'km_l'],
		'TR' => ['odo_unit' => 'km', 'volume_unit' => 'l', 'consumption_unit' => 'km_l'],
		'US' => ['odo_unit' => 'mi', 'volume_unit' => 'us_gal', 'consumption_unit' => 'mpg_us'],
	];

	/**
	 * @param string|null $region an ISO 3166 code, or null for a locale without one
	 * @return RegionUnitsRow
	 */
	public static function of(?string $region): array {
		return self::REGIONS[$region ?? ''] ?? self::WORLD;
	}
}
