<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Figures;

use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Service\Figures\LogbookPeriods;
use PHPUnit\Framework\TestCase;

/** Which unit changes a page of the logbook or the claim states (docs/architecture.md#the-fahrtenbuch-export). */
class LogbookPeriodsTest extends TestCase {
	/** 2026-12-31 22:00 UTC: 23:00 in Berlin, still 2026. */
	private const NEW_YEARS_EVE = 1798754400;

	private static function trip(int $createdAt): Trip {
		return Trip::fromRow(['id' => 1, 'created_at' => $createdAt]);
	}

	/** @return array{at: int, from: string, to: string, converted: bool, stands: bool} */
	private static function change(int $at, bool $converted = true, bool $stands = true): array {
		return ['at' => $at, 'from' => 'km', 'to' => 'mi', 'converted' => $converted, 'stands' => $converted && $stands];
	}

	/** The page dates a change in the reader's zone, and its year is the one that date is in. */
	public function testAChangeBelongsToTheYearOfTheDayItIsDatedOn(): void {
		$zone = new \DateTimeZone('Europe/Berlin');
		$relabel = [self::change(self::NEW_YEARS_EVE, converted: false)];

		$this->assertSame($relabel, LogbookPeriods::onPage($relabel, 2026, $zone, []));
		$this->assertSame([], LogbookPeriods::onPage($relabel, 2027, $zone, []));
	}

	/** A conversion reaches every trip entered by then, so it is on that trip's page whatever the year. */
	public function testAConversionIsOnThePageOfEveryTripItReached(): void {
		$zone = new \DateTimeZone('Europe/Berlin');
		$changes = [self::change(self::NEW_YEARS_EVE)];

		$this->assertSame($changes, LogbookPeriods::onPage($changes, 2024, $zone, [self::trip(self::NEW_YEARS_EVE - 86400)]));
		$this->assertSame($changes, LogbookPeriods::onPage($changes, 2024, $zone, [self::trip(self::NEW_YEARS_EVE)]));
		$this->assertSame([], LogbookPeriods::onPage($changes, 2024, $zone, [self::trip(self::NEW_YEARS_EVE + 1)]));
	}

	/** In its own year a conversion is listed, but it stands on the page only where it reached a trip on it. */
	public function testAConversionThatReachedNoTripOnThePageDoesNotStandThere(): void {
		$zone = new \DateTimeZone('Europe/Berlin');

		$page = LogbookPeriods::onPage([self::change(self::NEW_YEARS_EVE)], 2026, $zone, [self::trip(self::NEW_YEARS_EVE + 1)]);

		$this->assertSame([self::change(self::NEW_YEARS_EVE, stands: false)], $page);
	}

	/** An undo, or a conversion undone, gave the numbers back: it reaches back into no other year. */
	public function testAConversionThatNoLongerStandsStaysInItsOwnYear(): void {
		$zone = new \DateTimeZone('Europe/Berlin');

		$this->assertSame([], LogbookPeriods::onPage([self::change(self::NEW_YEARS_EVE, stands: false)], 2024, $zone, [self::trip(0)]));
	}
}
