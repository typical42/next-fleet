<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Country\Neutral;

use OCA\NextFleet\Jurisdiction\IRateProvider;

/**
 * Made-up rates at example.org, so nobody reads them as a law. It pays per mile and states no
 * fuel factor and no grid, the answers Germany never gives.
 */
class RateProvider implements IRateProvider {
	/** Only the types it pays for; every other one is not stated. */
	private const MILEAGE = ['car' => 333, 'van' => 333, 'motorcycle' => 111];

	public function vatRateAt(\DateTimeInterface $when): ?int {
		return $when->format('Y') >= '2010' ? 1500 : null;
	}

	public function vatFreeCategories(): array {
		return ['insurance'];
	}

	public function vatSourceUrl(): string {
		return 'https://example.org/neutral/vat';
	}

	public function emissionFactorAt(string $energy, \DateTimeInterface $when): ?int {
		return null;
	}

	public function emissionSourceUrl(): string {
		return 'https://example.org/neutral/emissions';
	}

	public function emissionSourceYear(): ?int {
		return null;
	}

	public function mileageRateAt(string $vehicleType, \DateTimeInterface $when): ?int {
		return self::MILEAGE[$vehicleType] ?? null;
	}

	public function mileageUnit(): string {
		return 'mi';
	}

	public function mileageSourceUrl(): string {
		return 'https://example.org/neutral/mileage';
	}

	public function gridFactor(): ?array {
		return null;
	}
}
