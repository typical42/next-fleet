<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Figures;

use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Account\PreferencesService;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCA\NextFleet\Service\Support\Field;

/**
 * The figures a vehicle's header states for one period
 * (docs/ui.md#one-timeline-not-a-tab-per-table). The client names the period, since "this year"
 * starts at midnight where the person is; the period before it is the client's to ask for too, with
 * a second read.
 *
 * @psalm-import-type NextFleetCost from \OCA\NextFleet\ResponseDefinitions as Cost
 * @psalm-import-type NextFleetCo2 from \OCA\NextFleet\ResponseDefinitions as Co2
 * @psalm-import-type NextFleetFigures from \OCA\NextFleet\ResponseDefinitions as Figures
 */
class KpiService {
	public function __construct(
		private VehicleGate $gate,
		private ConsumptionService $consumption,
		private CostService $cost,
		private EmissionService $emissions,
		private PreferencesService $preferences,
	) {
	}

	/**
	 * `hours` is how far the second counter moved, and `consumption_per_hour` each energy's
	 * consumption against it; both are null on a vehicle that has none. On one that has, the list
	 * is empty when no segment with engine hours at both ends closed in the period.
	 * `measured` and `measured_per_hour` name the energies that ever closed a segment on each
	 * counter, so the screen can tell an energy never measured from a quiet period.
	 *
	 * @param array<string, mixed> $fields `from` and `to` in unix seconds, half-open; `net` for
	 *                                     "I reclaim VAT"
	 * @return Figures
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not see this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \InvalidArgumentException if the period is not one
	 */
	public function of(string $userId, string $vehicleUuid, array $fields): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::VIEW, $vehicleUuid);
		$from = Field::read('from', 'count', Field::MOMENT, $fields['from'] ?? null);
		$to = Field::read('to', 'count', Field::MOMENT, $fields['to'] ?? null);
		if (!is_int($from) || !is_int($to) || $from >= $to) {
			throw new \InvalidArgumentException('from and to are a period, the one before the other');
		}

		return $this->figures($vehicle, $from, $to, self::net($fields));
	}

	/**
	 * One year of a vehicle, as v1 serves it: the header's figures for all of it, and each month's
	 * cost. The months are cut at midnight in the zone the client names: a month starts at midnight
	 * where the person is, and only the client knows where that is. A month with no rows has the
	 * null cost `CostService` gives any empty period. The year's CO₂ is read at the reader's own
	 * grid factor: whoever looks at a shared car states the tariff they know.
	 *
	 * @param string $year four digits, as the route carries it
	 * @param array<string, mixed> $fields `tz`, an IANA zone; `net` as for `of()`
	 * @return array{year: Figures, co2: ?Co2, months: list<array{month: int, from: int, to: int, cost: Cost}>}
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not see this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \InvalidArgumentException if the year or the zone is not one
	 */
	public function year(string $userId, string $vehicleUuid, string $year, array $fields): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::VIEW, $vehicleUuid);
		// Not an `int`: a cast would read `2025.5` as a year (ReportController::parseYear()).
		if (preg_match('/^\d{4}$/', $year) !== 1) {
			throw new \InvalidArgumentException('A year is four digits');
		}
		$net = self::net($fields);

		$january = new \DateTimeImmutable($year . '-01-01', Field::zone('tz', $fields['tz'] ?? null));
		$starts = [];
		for ($i = 0; $i <= 12; $i++) {
			$starts[] = $january->add(new \DateInterval('P' . $i . 'M'))->getTimestamp();
		}
		$periods = [];
		for ($i = 0; $i < 12; $i++) {
			$periods[] = [$starts[$i], $starts[$i + 1]];
		}
		// The year last, so its edges are the months' and cost no lookup of their own. It is rated
		// over its months, so it has the rate the Statistics screen gives it read by month.
		$costs = $this->cost->periods($vehicle, [...$periods, [$starts[0], $starts[12]]], $net, whole: true);
		if (!$vehicle->showsCosts()) {
			$costs = array_map(CostService::withheld(...), $costs);
		}
		$months = [];
		foreach ($periods as $i => [$from, $to]) {
			$months[] = ['month' => $i + 1, 'from' => $from, 'to' => $to, 'cost' => $costs[$i]];
		}

		return [
			'year' => $this->figures($vehicle, $starts[0], $starts[12], $net, $costs[12]),
			'co2' => $this->emissions->of($vehicle, $starts[0], $starts[12], $this->preferences->gridFactor($userId)),
			'months' => $months,
		];
	}

	/**
	 * Without a sum to a reader the costs are kept from (CostService::withheld()): an answer
	 * rather than a refusal, because what the car used is theirs to see.
	 *
	 * @param Cost|null $cost the period's cost when the caller read it already
	 * @return Figures
	 */
	private function figures(Vehicle $vehicle, int $from, int $to, bool $net, ?array $cost = null): array {
		$cost ??= $this->cost->of($vehicle, $from, $to, $net);
		if (!$vehicle->showsCosts()) {
			$cost = CostService::withheld($cost);
		}
		$measured = $this->consumption->measuredOnEachCounter($vehicle, $from, $to);
		$perDistance = $measured[OdoReading::MAIN];
		$perHour = $measured[OdoReading::SECOND] ?? null;

		return [
			'consumption' => $perDistance['period'],
			'consumption_per_hour' => $perHour['period'] ?? null,
			'measured' => $perDistance['measured'],
			'measured_per_hour' => $perHour['measured'] ?? null,
			'wall_side' => $this->consumption->wallSide($vehicle, $from, $to),
			'cost' => $cost,
			'hours' => $cost['hours'],
		];
	}

	/** @param array<string, mixed> $fields */
	private static function net(array $fields): bool {
		return Field::read('net', 'flag', null, $fields['net'] ?? null) === true;
	}
}
