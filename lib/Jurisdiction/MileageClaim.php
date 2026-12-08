<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Jurisdiction;

use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\Vehicle;

/**
 * The business trips one reader entered on one vehicle in one calendar year, each valued at the
 * rate on its day, as the core read them and before any country lays them out (`IClaimRenderer`).
 * Every figure in it is the core's; a renderer decides only how it reads.
 *
 * @psalm-import-type CounterUnitChange from LogbookReport
 */
final class MileageClaim {
	/**
	 * `$lines` is oldest first. On each, `read` is the trip's distance in the vehicle's
	 * `odo_unit`, as the counter read it, and `distance` the same in `$unit`, the unit the rate
	 * pays for: converted alone and rounded half up to a whole one. Both are null where the driver
	 * stated none. `rate` is null where the table does not cover the trip's day, and `amount` in
	 * cents is null when either is. `missing` names the fields the ruleset requires and the trip leaves unstated, and
	 * `reconciled` marks a Reconciliation Trip; either keeps the line out of the sums, amount or
	 * not. Either may be absent, which means neither.
	 * `$total` and `$distance` count only the lines that remain with an amount, and are null when
	 * none does: "not stated", never a claim of nothing.
	 *
	 * @param Vehicle $vehicle as `LogbookReport` takes it
	 * @param int $year the local calendar year the trips set off in (docs/architecture.md#time)
	 * @param list<array{trip: Trip, read: ?int, distance: ?int, rate: ?int, amount: ?int, missing?: list<string>, reconciled?: bool}> $lines
	 * @param ?int $total cents of the jurisdiction's currency
	 * @param ?int $distance in `$unit`
	 * @param string $sourceUrl where the rate is written down
	 * @param string $unit the distance the rate pays for (`IRateProvider::mileageUnit()`)
	 * @param list<CounterUnitChange> $unitChanges as `LogbookReport` takes them, for the lines here
	 * @param \DateTimeZone $zone the reader's, to date the unit changes in
	 */
	public function __construct(
		public readonly Vehicle $vehicle,
		public readonly int $year,
		public readonly array $lines,
		public readonly ?int $total,
		public readonly ?int $distance,
		public readonly string $sourceUrl,
		public readonly string $unit,
		public readonly array $unitChanges = [],
		public readonly \DateTimeZone $zone = new \DateTimeZone('UTC'),
	) {
	}
}
