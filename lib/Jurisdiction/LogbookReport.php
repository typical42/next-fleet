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
 * One vehicle's logbook for one calendar year, as the core read it and before any country lays it
 * out (`IReportRenderer`). Every judgement in it is the core's: which trips belong to the year,
 * what each one leaves unstated, when Logbook Mode was on. A renderer decides only how that reads.
 *
 * @psalm-type LateChange = array{change: string, at: int, fields: array<string, array{mixed, mixed}>, offsets: array{started_at_off: int, ended_at_off: int}}
 * @psalm-type CounterUnitChange = array{at: int, from: string, to: string, converted: bool, stands: bool}
 */
final class LogbookReport {
	/**
	 * `$trips` is oldest first, voided ones included - a voided trip has a `deleted_at`. On each,
	 * `missing` is empty for a trip set off outside every period, and `late` is every change made
	 * after the lock delay, oldest first: the trail's word for it (`edited`, `voided`, `restored`),
	 * the server instant it was made at, each column it changed as `[before, after]`, and the trip's
	 * offsets as they stood before it. `unlogged` is the server instant a trip set off under the mode
	 * was last changed by something that left no audit row, or null (LogbookExport).
	 *
	 * @param Vehicle $vehicle as the year's papers name it, with its plates of the year as its plate
	 *                         (LogbookPeriods::ofYear())
	 * @param int $year the local calendar year the trips set off in (docs/architecture.md#time)
	 * @param list<array{trip: Trip, missing: list<string>, late: list<LateChange>, unlogged?: ?int}> $trips
	 * @param list<array{from: int, to: ?int, plates?: list<array{plate: ?string, from: int}>}> $periods the instants Logbook Mode was switched on and
	 *                                                                                                   off, for every period that reaches into the year; `to` is null while it is still on. `plates` is
	 *                                                                                                   each plate the vehicle carried in the period, oldest first, with the instant it took over - the
	 *                                                                                                   first no earlier than `from`
	 * @param ?string $sourceUrl where the requirement the logbook claims to meet is written, or null
	 *                           where the jurisdiction states none
	 * @param ?array<string, string> $enteredBy the name of whoever entered each trip, by the trip's
	 *                                          `created_by`, or null on a vehicle nobody else was ever given access to - whose
	 *                                          logbook names nobody (EnteredBy)
	 * @param \DateTimeZone $zone the reader's, to state the server instants in - when a trip was
	 *                            entered, changed or voided and when the mode was switched - which carry no offset of their own
	 * @param list<CounterUnitChange> $unitChanges each change of the counter unit made in the year,
	 *                                             and each standing conversion of a trip listed, oldest first: the server instant, the
	 *                                             units, whether the numbers were converted or only relabelled, and whether a conversion's
	 *                                             numbers are still on the rows (LogbookPeriods::onPage()). The trips print in today's unit
	 */
	public function __construct(
		public readonly Vehicle $vehicle,
		public readonly int $year,
		public readonly array $trips,
		public readonly array $periods,
		public readonly ?string $sourceUrl,
		public readonly ?array $enteredBy = null,
		public readonly \DateTimeZone $zone = new \DateTimeZone('UTC'),
		public readonly array $unitChanges = [],
	) {
	}
}
