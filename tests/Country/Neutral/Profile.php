<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Country\Neutral;

use OCA\NextFleet\Jurisdiction\IClaimRenderer;
use OCA\NextFleet\Jurisdiction\IInspectionScheme;
use OCA\NextFleet\Jurisdiction\IJurisdiction;
use OCA\NextFleet\Jurisdiction\ILogbookRules;
use OCA\NextFleet\Jurisdiction\IRateProvider;
use OCA\NextFleet\Jurisdiction\IReportRenderer;

/**
 * A country nobody lives in, so that the kit meets answers Germany does not give
 * (docs/contributing.md#the-second-country-is-a-test): a rate per mile and an inspection unlike
 * the HU/AU. Never registered in `Jurisdictions`, so no vehicle can take it.
 */
class Profile implements IJurisdiction {
	public function key(): string {
		return 'neutral';
	}

	public function displayName(): string {
		return 'Neutral test profile';
	}

	public function currency(): ?string {
		return 'XTS';
	}

	public function logbookRules(): ?ILogbookRules {
		return null;
	}

	public function logbookRenderer(): ?IReportRenderer {
		return null;
	}

	public function claimRenderer(): ?IClaimRenderer {
		return null;
	}

	public function rates(): ?IRateProvider {
		return new RateProvider();
	}

	public function inspectionScheme(): ?IInspectionScheme {
		return new InspectionScheme();
	}
}
