<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Figures;

use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Jurisdiction\Jurisdictions;

/**
 * Whether a trip states what its vehicle's jurisdiction requires. An incomplete trip is a Flag,
 * never a refusal (CONTEXT.md), and it is computed on read rather than stored: the answer is the
 * trip plus a ruleset, and a stored one would drift the day the ruleset changes.
 */
class Completeness {
	public function __construct(
		private Jurisdictions $jurisdictions,
		private LogbookPeriods $periods,
	) {
	}

	/**
	 * For each trip of the vehicle, the required fields it leaves unstated, in the order the ruleset
	 * names them - which is the order the follow-up question asks for them in. One measure serves a
	 * page of trips: it reads the vehicle's trail once, at the first trip whose ruleset asks for the
	 * plate, unless the page has read the plates already and states them on it too.
	 *
	 * @param ?non-empty-list<array{plate: ?string, from: int}> $plates LogbookPeriods::plates()
	 * @return \Closure(Trip): list<string>
	 */
	public function missing(Vehicle $vehicle, ?array $plates = null): \Closure {
		$rules = $this->jurisdictions->get($vehicle->getJurisdiction())->logbookRules();
		if ($rules === null) {
			return static fn (Trip $trip): array => [];
		}

		return function (Trip $trip) use ($rules, $vehicle, &$plates): array {
			$required = $rules->mandatoryFields($trip->getCategory());
			// The ruleset names fields as the trip's wire form does, plus the plate, which is the
			// vehicle's (ILogbookRules::mandatoryFields()): the one it carried when the trip set
			// off, read off the trail, so a past year's paper does not change with today's plate.
			$stated = $trip->jsonSerialize();
			if (in_array('plate', $required, true)) {
				$plates ??= $this->periods->plates($vehicle);
				$stated['plate'] = LogbookPeriods::plateAt($plates, $trip->getStartedAt());
			}

			return array_values(array_filter(
				$required,
				static fn (string $field): bool => ($stated[$field] ?? null) === null || $stated[$field] === '',
			));
		};
	}
}
