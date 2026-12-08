<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Figures;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Db\Audit;
use OCA\NextFleet\Db\AuditMapper;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\TripMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Jurisdiction\LogbookReport;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCA\NextFleet\Service\Support\LocalYear;
use OCA\NextFleet\Service\Units\UnitChange;
use OCP\IDateTimeZone;
use Psr\Log\LoggerInterface;

/**
 * One vehicle's logbook for one year, read by the core and printed by its jurisdiction
 * (docs/architecture.md#logbook-mode). Which trips, what each one lacks and when the mode was on are
 * decided here; the country only lays them out (`IReportRenderer`).
 *
 * @psalm-import-type LateChange from LogbookReport
 */
class LogbookExport {
	/**
	 * The trail's words that are never a late change: the entry itself (TripService), and a unit
	 * change, which the page states once in its own line (UnitChange). A conversion is refused for a
	 * trip of a kept logbook, so it reaches only trips the logbook never vouched for.
	 */
	private const NOT_LATE = ['created', UnitChange::CONVERTED];

	public function __construct(
		private VehicleGate $gate,
		private TripMapper $trips,
		private AuditMapper $audit,
		private Completeness $completeness,
		private Jurisdictions $jurisdictions,
		private EnteredBy $enteredBy,
		private LoggerInterface $logger,
		private LogbookPeriods $modePeriods,
		private IDateTimeZone $zone,
	) {
	}

	/**
	 * The printable page, or null where the vehicle's jurisdiction has no export for it. Reading it
	 * takes what reading the timeline takes: it shows nothing the timeline does not.
	 *
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not see this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 */
	public function year(string $userId, string $vehicleUuid, int $year): ?string {
		$vehicle = $this->modePeriods->ofYear($this->gate->reach($userId, VehicleAccess::VIEW, $vehicleUuid), $year);
		$jurisdiction = $this->jurisdictions->get($vehicle->getJurisdiction());
		$renderer = $jurisdiction->logbookRenderer();
		if ($renderer === null) {
			return null;
		}

		// docs/security.md: the most sensitive thing this app hands out, so it is logged - by ids.
		$this->logger->info('Logbook export', [
			'app' => Application::APP_ID,
			'user' => $userId,
			'vehicle' => $vehicleUuid,
			'year' => $year,
		]);

		$zone = $this->zone->getTimeZone();
		[$start, $end] = LocalYear::window($year);
		// One reading of the plates, so a line lacks the plate exactly where its period names none.
		$plates = $this->modePeriods->plates($vehicle);
		$periods = $this->periods($vehicle, $start, $end, $plates);
		$lines = $this->lines($vehicle, $year, $start, $end, $periods, $plates);

		return $renderer->render(new LogbookReport(
			$vehicle,
			$year,
			$lines,
			$periods,
			$jurisdiction->logbookRules()?->sourceUrl(),
			$this->enteredBy->names($vehicle, array_map(static fn (array $line): string => $line['trip']->getCreatedBy(), $lines)),
			$zone,
			LogbookPeriods::onPage($this->modePeriods->counterUnits($vehicle), $year, $zone, array_map(static fn (array $line): Trip => $line['trip'], $lines)),
		));
	}

	/**
	 * The trips that set off in the year by their local date, voided ones included, with their late
	 * changes. One set off under the mode carries the fields its ruleset finds missing, and when
	 * it was changed by something that left no row (docs/architecture.md#the-fahrtenbuch-export).
	 *
	 * @param list<array{from: int, to: ?int, plates: list<array{plate: ?string, from: int}>}> $periods
	 * @param non-empty-list<array{plate: ?string, from: int}> $plates
	 * @return list<array{trip: Trip, missing: list<string>, late: list<LateChange>, unlogged: ?int}>
	 */
	private function lines(Vehicle $vehicle, int $year, int $start, int $end, array $periods, array $plates): array {
		$trips = array_values(array_filter(
			$this->trips->findAnyStartedBetween((int)$vehicle->getId(), $start, $end),
			static fn (Trip $trip): bool => LocalYear::holds($year, $trip->getStartedAt(), $trip->getStartedAtOff()),
		));
		[$late, $logged] = $this->trails($trips, $this->jurisdictions->get($vehicle->getJurisdiction())->logbookRules()?->lockDelayDays());

		$missing = $this->completeness->missing($vehicle, $plates);

		return array_map(function (Trip $trip) use ($missing, $periods, $late, $logged): array {
			$period = LogbookPeriods::covering($periods, $trip->getStartedAt());

			return [
				'trip' => $trip,
				'missing' => $period !== null ? $missing($trip) : [],
				'late' => $late[(int)$trip->getId()] ?? [],
				'unlogged' => $period !== null && self::unlogged($trip, $period['from'], $logged) ? $trip->getUpdatedAt() : null,
			];
		}, $trips);
	}

	/**
	 * The rule docs/architecture.md#the-fahrtenbuch-export states, for a trip set off in a period
	 * that began at `$periodFrom`.
	 *
	 * @param array<int, ?int> $logged
	 */
	private static function unlogged(Trip $trip, int $periodFrom, array $logged): bool {
		$id = (int)$trip->getId();
		$since = array_key_exists($id, $logged) ? $logged[$id] : $trip->getCreatedAt();

		return $since !== null && $trip->getUpdatedAt() > $since && $trip->getUpdatedAt() >= $periodFrom;
	}

	/**
	 * What the trips' trails say: the late rows by trip id, oldest first, and the token the newest
	 * row left each trip with - null for a row older than that key.
	 *
	 * Each late row carries the offsets in force before it, read back from the trip as it is now
	 * through every row on the trail, newest first - and so is `ended_at`. Late is decided here
	 * (docs/architecture.md#the-fahrtenbuch-export), not read off the row's stored flag, which
	 * answered the rules of its day. LockDelay decides, as it does for TripService's flag.
	 *
	 * @param list<Trip> $trips
	 * @param ?int $delayDays the ruleset's lock delay, or null where it has none and nothing is late
	 * @return array{array<int, list<LateChange>>, array<int, ?int>}
	 */
	private function trails(array $trips, ?int $delayDays): array {
		if ($trips === []) {
			return [[], []];
		}

		$offsets = [];
		$ended = [];
		$entered = [];
		foreach ($trips as $trip) {
			$id = (int)$trip->getId();
			$offsets[$id] = ['started_at_off' => $trip->getStartedAtOff(), 'ended_at_off' => $trip->getEndedAtOff()];
			$ended[$id] = $trip->getEndedAt();
			$entered[$id] = $trip->getCreatedAt();
		}

		$changes = [];
		$logged = [];
		foreach (array_reverse($this->audit->findForEntities(Audit::TRIP, array_keys($offsets))) as $row) {
			$id = $row->getEntityId();
			$diff = $row->getDiffJson();
			if (!array_key_exists($id, $logged)) {
				$logged[$id] = is_int($diff['updated_at'] ?? null) ? $diff['updated_at'] : null;
			}
			/** @var array<string, array{mixed, mixed}> $fields */
			$fields = $diff['fields'] ?? [];
			foreach (['started_at_off', 'ended_at_off'] as $column) {
				if (isset($fields[$column])) {
					$offsets[$id][$column] = (int)$fields[$column][0];
				}
			}
			$after = $ended[$id];
			if (isset($fields['ended_at'][0])) {
				$ended[$id] = (int)$fields['ended_at'][0];
			}
			// The ends the row recorded count too, as TripService counts them: a change that left no
			// row breaks the chain read back from the trip.
			$around = [$ended[$id], $after, ...array_filter($fields['ended_at'] ?? [], 'is_int')];
			$changes[] = [$id, (string)($diff['change'] ?? ''), $row->getCreatedAt(), $fields, $offsets[$id], $around];
		}

		// Oldest first, so each change is measured against what the trail had said by then.
		$late = [];
		$ends = [];
		foreach (array_reverse($changes) as [$id, $change, $at, $fields, $before, $around]) {
			$ends[$id] = [...($ends[$id] ?? []), ...$around];
			// Neither a link (ADR 0013) nor a zone is a logbook field (Trip::UNPRINTED), so a merge
			// over a locked year changes no line.
			$printed = array_diff_key($fields, array_flip(Trip::UNPRINTED));
			if ($delayDays !== null && !in_array($change, self::NOT_LATE, true) && $printed !== [] && LockDelay::passed($delayDays, $at, $entered[$id], $ends[$id])) {
				$late[$id][] = ['change' => $change, 'at' => $at, 'fields' => $printed, 'offsets' => $before];
			}
		}

		return [$late, $logged];
	}

	/**
	 * When the mode was on (LogbookPeriods) - every period some trip of the local year `[start, end)`
	 * could have set off in - with the plates the vehicle carried in each. The instants are the
	 * server's and carry no offset, so the bounds here are UTC ones.
	 *
	 * @param non-empty-list<array{plate: ?string, from: int}> $plates
	 * @return list<array{from: int, to: ?int, plates: list<array{plate: ?string, from: int}>}>
	 */
	private function periods(Vehicle $vehicle, int $start, int $end, array $plates): array {
		$periods = array_values(array_filter(
			$this->modePeriods->of($vehicle),
			static fn (array $period): bool => $period['from'] < $end
				&& ($period['to'] === null || $period['to'] > $start),
		));

		return array_map(
			static fn (array $period): array => $period + ['plates' => LogbookPeriods::within($plates, $period)],
			$periods,
		);
	}
}
