<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Units;

use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Exception\UnitsChangedException;

/**
 * The request field `units`: the vehicle's units as the sheet showed them. A unit change between
 * the read and the write gives each typed number another meaning, so the write is refused
 * (docs/api.md#units-the-sheet-showed). Optional, so a client that never sends it is checked as
 * before.
 */
final class ShownUnits {
	public const FIELD = 'units';

	/**
	 * @param Vehicle $held the vehicle as read under its hold (VehicleMapper::holdUnits())
	 * @param array<string, mixed> $fields the request
	 * @throws UnitsChangedException if a unit the sheet showed is no longer the vehicle's
	 * @throws \InvalidArgumentException if `units` is not a map of unit columns to words
	 */
	public static function check(Vehicle $held, array $fields): void {
		$shown = $fields[self::FIELD] ?? null;
		if ($shown === null) {
			return;
		}
		if (!is_array($shown)) {
			throw new \InvalidArgumentException('units maps odo_unit, volume_unit or gas_unit to the unit the sheet showed');
		}
		$now = ['odo_unit' => $held->getOdoUnit(), 'volume_unit' => $held->getVolumeUnit(), 'gas_unit' => $held->getGasUnit()];
		foreach ($shown as $column => $unit) {
			if (!is_string($column) || !array_key_exists($column, $now) || !is_string($unit)) {
				throw new \InvalidArgumentException('units maps odo_unit, volume_unit or gas_unit to the unit the sheet showed');
			}
		}
		foreach ($shown as $column => $unit) {
			if ($now[$column] !== $unit) {
				throw new UnitsChangedException($column . ' is ' . $now[$column] . ' now, not ' . $unit);
			}
		}
	}
}
