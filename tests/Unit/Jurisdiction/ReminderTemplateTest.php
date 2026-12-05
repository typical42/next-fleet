<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Jurisdiction;

use OCA\NextFleet\Db\Reminder;
use OCA\NextFleet\Jurisdiction\ReminderTemplate;
use PHPUnit\Framework\TestCase;

class ReminderTemplateTest extends TestCase {
	public function testKilometresStayAsWritten(): void {
		$template = new ReminderTemplate('oil_change', Reminder::EITHER, 12, 15000, 1000);

		$this->assertSame($template, $template->on('km'));
	}

	/** 15000 km is 9320.6 mi, 1000 km 621.4 mi, 30000 km 18641.1 mi. */
	public function testMilesAreRoundedHalfUpToAHundred(): void {
		$this->assertSame([9300, 600], self::odo(new ReminderTemplate('oil_change', Reminder::EITHER, 12, 15000, 1000), 'mi'));
		$this->assertSame([18600, null], self::odo(new ReminderTemplate('belt', Reminder::ODO, null, 30000, null), 'mi'));
		// 241 km is 149.75 mi: a hundred, though its whole miles, 150, would round to two.
		$this->assertSame([100, null], self::odo(new ReminderTemplate('chain', Reminder::ODO, null, 241, null), 'mi'));
	}

	/** A hundred would round a short interval to nothing, and a recurrence of zero is refused. */
	public function testUnderAHundredMilesStaysWhole(): void {
		$this->assertSame([62, 31], self::odo(new ReminderTemplate('chain', Reminder::ODO, null, 100, 50), 'mi'));
	}

	public function testHoursHaveNoFactorAndTakeTheFiguresAsWritten(): void {
		$this->assertSame([15000, 1000], self::odo(new ReminderTemplate('oil_change', Reminder::EITHER, 12, 15000, 1000), 'h'));
	}

	public function testADateTemplateHasNothingToConvert(): void {
		$on = (new ReminderTemplate('tyre_swap', Reminder::DATE, 6, null, null))->on('mi');

		$this->assertSame(['tyre_swap', Reminder::DATE, 6, null, null], [$on->key, $on->mode, $on->recurMonths, $on->recurOdo, $on->leadOdo]);
	}

	/** @return array{?int, ?int} */
	private static function odo(ReminderTemplate $template, string $unit): array {
		$on = $template->on($unit);

		return [$on->recurOdo, $on->leadOdo];
	}
}
