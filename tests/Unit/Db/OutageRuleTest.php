<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Db;

use OCA\NextFleet\Db\Outage;
use OCA\NextFleet\Tests\Fixture\SharedCases;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which bookings a Status affects; src/utils/status.spec.js holds the client to the same cases. */
class OutageRuleTest extends TestCase {
	/** @return iterable<string, array{string, ?string, string, string, bool}> */
	public static function outages(): iterable {
		foreach (SharedCases::read('affected-bookings') as $case) {
			// A ready vehicle has no outage to ask.
			if ($case['status'] !== null) {
				yield $case['case'] => [$case['status'], $case['expected_back'], $case['today'], $case['starts'], $case['affected']];
			}
		}
	}

	#[DataProvider('outages')]
	public function testAnOutageAffectsTheBookingsOfTheSharedCases(string $status, ?string $back, string $today, string $starts, bool $affected): void {
		$start = new \DateTimeImmutable($starts);

		$this->assertSame($affected, self::outage($status, $back)->affects($start->getTimestamp(), intdiv($start->getOffset(), 60), $today));
	}

	/** Without a today no day is overdue. */
	public function testTheDayIsTakenAtItsWordWithoutAToday(): void {
		$outage = self::outage(Outage::WORKSHOP, '2031-03-03');
		$start = new \DateTimeImmutable('2031-03-05T08:00:00+01:00');

		$this->assertTrue($outage->affects($start->getTimestamp(), 60, '2031-03-04'));
		$this->assertFalse($outage->affects($start->getTimestamp(), 60));
	}

	private static function outage(string $status, ?string $back): Outage {
		$outage = new Outage();
		$outage->setStatus($status);
		$outage->setExpectedBack($back === null ? null : new \DateTime($back));

		return $outage;
	}
}
