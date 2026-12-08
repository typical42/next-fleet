<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Figures;

/**
 * One matrix for the lock delay (docs/architecture.md#logbook-mode), run by TripServiceTest against
 * the flag each change stores and by LogbookExportTest against the late changes the page prints.
 * Both must find the same changes late.
 *
 * Every instant counts in seconds from when the journey set off. The delay is seven days. No end
 * lies more than a day past the change that states it, as TripService allows.
 */
final class LockDelayCases {
	private const HOUR = 3600;
	private const DAY = 86400;

	/**
	 * Each case: how long the journey ran, when it was entered, and each change after it - when,
	 * and how far it moved the whole journey (null: only the purpose changed) - with whether it is
	 * late.
	 *
	 * @return array<string, array{int, int, list<array{int, ?int}>, list<bool>}>
	 */
	public static function cases(): array {
		return [
			// Entered as it set off, arriving the next day: the entry starts the clock.
			'an entry made before its end' => [
				20 * self::HOUR,
				0,
				[[7 * self::DAY - 60, null], [7 * self::DAY + 2 * self::HOUR, null]],
				[false, true],
			],
			// The end it first had still counts once it moved out of reach.
			'an end moved later, then edited' => [
				self::HOUR,
				2 * self::HOUR,
				[[6 * self::DAY, 6 * self::DAY], [8 * self::DAY, null]],
				[false, true],
			],
			// The move accuses itself and every change after it, never the changes before it.
			'an end moved earlier' => [
				self::HOUR,
				2 * self::HOUR,
				[[self::DAY, null], [3 * self::DAY, -10 * self::DAY], [3 * self::DAY + 60, null]],
				[false, true, true],
			],
			// Entered days after it ended, then moved later: only the trail still knows the first end.
			'an end moved later on an entry made after it' => [
				self::HOUR,
				3 * self::DAY,
				[[4 * self::DAY, 4 * self::DAY], [7 * self::DAY + 2 * self::HOUR, null]],
				[false, true],
			],
			// Entered a month after it ended: the end starts the clock, so every change is late.
			'an entry made long after its end' => [
				self::HOUR,
				30 * self::DAY,
				[[30 * self::DAY + self::HOUR, null]],
				[true],
			],
		];
	}
}
