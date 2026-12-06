<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Country\Neutral;

use OCA\NextFleet\Jurisdiction\IJurisdiction;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Tests\Country\JurisdictionTestCase;

/**
 * The test profile (docs/contributing.md#the-second-country-is-a-test) takes the same kit as a
 * shipped country. What it answers is asserted here, because a kit that passes only for answers
 * Germany gives proves nothing about a second country.
 */
class ProfileTest extends JurisdictionTestCase {
	public static function profile(): IJurisdiction {
		return new Profile();
	}

	public function testItsMileageRatePaysPerMile(): void {
		$rates = static::profile()->rates();
		$this->assertNotNull($rates);

		$this->assertSame('mi', $rates->mileageUnit());
		$this->assertSame(333, $rates->mileageRateAt('car', new \DateTimeImmutable('2026-01-01T12:00:00Z')));
	}

	/** Due three years after the first registration and every year after it, for every type. */
	public function testItsInspectionIsFirstDueAfterThreeYearsAndThenEveryYear(): void {
		$scheme = static::profile()->inspectionScheme();
		$this->assertNotNull($scheme);

		foreach (VehicleService::VEHICLE_TYPES as $type) {
			$this->assertSame(36, $scheme->firstDueMonths($type), $type);
			$this->assertSame(12, $scheme->template($type)->recurMonths, $type);
		}
	}

	/** ISO 4217's own code for tests: a real currency would read as a real country's. */
	public function testItsCurrencyIsTheCodeForTesting(): void {
		$this->assertSame('XTS', static::profile()->currency());
	}
}
