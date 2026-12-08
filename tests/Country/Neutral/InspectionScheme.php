<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Country\Neutral;

use OCA\NextFleet\Db\Reminder;
use OCA\NextFleet\Jurisdiction\IInspectionScheme;
use OCA\NextFleet\Jurisdiction\ReminderTemplate;

/** The same for every type: first after three years, then every year. */
class InspectionScheme implements IInspectionScheme {
	public function template(string $vehicleType): ReminderTemplate {
		return new ReminderTemplate('inspection', Reminder::DATE, 12, null, null);
	}

	public function firstDueMonths(string $vehicleType): int {
		return 36;
	}
}
