<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Figures;

/**
 * When a change to a trip is late under a ruleset's lock delay (docs/architecture.md#logbook-mode).
 * TripService stores the answer on the change's audit row, and LogbookExport asks again for the
 * page, so the two cannot disagree.
 */
final class LockDelay {
	/**
	 * Whether a change at `$at` arrives after `$days` days. The delay runs from the earliest of
	 * when the trip was entered and every end it had up to and with the change. Re-dating an old
	 * trip to yesterday does not restart the clock. Nor does an end the entry placed ahead of it: the
	 * entry was a statement already. A day is 86 400 seconds of the server's clock, not the driver's
	 * calendar day.
	 *
	 * @param list<int> $ends
	 */
	public static function passed(int $days, int $at, int $entered, array $ends): bool {
		return $at > min([$entered, ...$ends]) + $days * 86400;
	}
}
