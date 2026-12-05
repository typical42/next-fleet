<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Notification;

/**
 * A counter reading with its unit, for a sentence that takes both in one placeholder, so a
 * language orders them once and not once per unit.
 */
final class CounterWords {
	/**
	 * The symbol is not translated: km, mi and h read the same in every language the app ships.
	 *
	 * @param string $unit the counter's unit, the vehicle's `odo_unit`
	 */
	public static function reading(int|string $value, string $unit): string {
		return $value . ' ' . $unit;
	}
}
