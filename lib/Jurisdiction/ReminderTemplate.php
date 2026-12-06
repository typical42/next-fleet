<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Jurisdiction;

use OCA\NextFleet\Service\Units\Units;

/**
 * What a Reminder made from a template starts with (CONTEXT.md, Reminder Template). The due date
 * or counter reading is not in it: that is the vehicle's, and the sheet asks for it.
 */
final class ReminderTemplate {
	/** The unit `recurOdo` and `leadOdo` are written in. */
	public const UNIT = 'km';

	/**
	 * @param string $key what `fleet_reminders.template_key` holds, and what the title translates from
	 * @param string $mode `Reminder::DATE`, `ODO` or `EITHER`
	 * @param ?int $recurMonths months to the next occurrence, or null where time does not count
	 * @param ?int $recurOdo km to the next occurrence, or null where the counter does not count
	 * @param ?int $leadOdo km before `due_odo` it warns at
	 */
	public function __construct(
		public readonly string $key,
		public readonly string $mode,
		public readonly ?int $recurMonths,
		public readonly ?int $recurOdo,
		public readonly ?int $leadOdo,
	) {
	}

	/**
	 * The template for a counter in `$unit`. A distance is converted and rounded half up to a
	 * hundred: an interval is a starting point the sheet lets the user change, and 9300 mi reads
	 * as one where 9321 mi reads as a measurement. Under a hundred it stays whole, since a
	 * recurrence of zero is refused. A counter without a factor, hours, takes the figures as
	 * they are.
	 */
	public function on(string $unit): self {
		if ($unit === self::UNIT || !Units::hasFactor(Units::DISTANCE, $unit)) {
			return $this;
		}
		$hundreds = static function (?int $km) use ($unit): ?int {
			if ($km === null) {
				return null;
			}
			$whole = Units::whole($km, Units::DISTANCE, self::UNIT, $unit);

			return $whole < 100 ? $whole : Units::whole($km, Units::DISTANCE, self::UNIT, $unit, 100);
		};

		return new self($this->key, $this->mode, $this->recurMonths, $hundreds($this->recurOdo), $hundreds($this->leadOdo));
	}
}
