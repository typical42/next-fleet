<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Figures;

use OCA\NextFleet\Db\BudgetMapper;
use OCA\NextFleet\Db\CostCentreMapper;
use OCA\NextFleet\Db\Energy;
use OCA\NextFleet\Db\EnergyMapper;
use OCA\NextFleet\Db\Expense;
use OCA\NextFleet\Db\ExpenseMapper;
use OCA\NextFleet\Db\Maintenance;
use OCA\NextFleet\Db\MaintenanceMapper;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\TripMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Account\PreferencesService;
use OCA\NextFleet\Service\Entries\CostsShown;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Reminders\BudgetWarnings;
use OCA\NextFleet\Service\Support\Field;
use OCA\NextFleet\Service\Units\FigureUnits;
use OCA\NextFleet\Service\Units\UnitDefaults;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * The Statistics screen's figures: one vehicle or every one the reader sees, over a range the
 * reader picks, cut into months or years at the reader's midnight (docs/api.md#statistics).
 *
 * @psalm-import-type NextFleetCost from \OCA\NextFleet\ResponseDefinitions as Cost
 * @psalm-import-type NextFleetCostSum from \OCA\NextFleet\ResponseDefinitions as CostSum
 * @psalm-import-type NextFleetCostSeries from \OCA\NextFleet\ResponseDefinitions as CostSeries
 * @psalm-import-type NextFleetConsumptionLine from \OCA\NextFleet\ResponseDefinitions as ConsumptionLine
 * @psalm-import-type NextFleetDistanceSeries from \OCA\NextFleet\ResponseDefinitions as DistanceSeries
 * @psalm-import-type NextFleetDriverSeries from \OCA\NextFleet\ResponseDefinitions as DriverSeries
 * @psalm-import-type NextFleetTripDistance from \OCA\NextFleet\ResponseDefinitions as TripDistance
 * @psalm-import-type NextFleetDistanceCost from \OCA\NextFleet\ResponseDefinitions as DistanceCost
 * @psalm-import-type NextFleetPerDistance from \OCA\NextFleet\ResponseDefinitions as PerDistance
 * @psalm-import-type NextFleetStatistics from \OCA\NextFleet\ResponseDefinitions as Statistics
 * @psalm-import-type NextFleetCostCentreSum from \OCA\NextFleet\ResponseDefinitions as CentreSum
 * @psalm-import-type NextFleetBudgetUse from \OCA\NextFleet\ResponseDefinitions as BudgetUse
 * @psalm-import-type NextFleetSegment from \OCA\NextFleet\ResponseDefinitions
 * @psalm-import-type Segment from ConsumptionService
 * @psalm-type Part = array{?int, ?int, int, int}
 */
class StatisticsService {
	/** Months as buckets up to this many, years beyond. */
	public const MONTHS = 24;
	private const YEARS = 100;

	public function __construct(
		private VehicleService $vehicleService,
		private VehicleGate $gate,
		private CostService $cost,
		private ConsumptionService $consumption,
		private EnergyMapper $energy,
		private MaintenanceMapper $maintenance,
		private ExpenseMapper $expenses,
		private TripMapper $trips,
		private VehicleAccess $access,
		private EnteredBy $names,
		private EmissionService $emissions,
		private PreferencesService $preferences,
		private ITimeFactory $time,
		private CostCentreMapper $costCentres,
		private BudgetMapper $budgets,
		private BudgetWarnings $budgetWarnings,
		private UnitDefaults $defaults,
	) {
	}

	/**
	 * @param array<string, mixed> $fields `vehicle`, a uuid, or none for all; `from` and `to`, days
	 *                                     as YYYY-MM-DD, `to` the day after the last; `tz`, an IANA
	 *                                     zone; `net` for "I reclaim VAT"; `units`,
	 *                                     `mine` or `vehicle` (FigureUnits)
	 * @return Statistics
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not see the vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \InvalidArgumentException if the range, the zone or the vehicle is not one
	 */
	public function of(string $userId, array $fields): array {
		$zone = Field::zone('tz', $fields['tz'] ?? null);
		$net = Field::read('net', 'flag', null, $fields['net'] ?? null) === true;
		$units = $this->defaults->figures($userId, self::given($fields, 'units'));
		$uuid = self::given($fields, 'vehicle');
		$vehicles = $uuid === null
			? $this->vehicleService->list($userId)
			: [$this->gate->reach($userId, VehicleAccess::VIEW, Field::text('vehicle', $uuid, 64))];

		[$from, $to, $all] = $this->range($userId, $vehicles, $fields, $zone);
		// All of it is years side by side however short: that is the year-over-year comparison.
		$bucket = !$all && count(self::cut($from, $to, 'month')) <= self::MONTHS ? 'month' : 'year';
		$periods = self::cut($from, $to, $bucket);

		// Read once for the costs, the consumption and the cost centres.
		$fills = array_map(fn (Vehicle $vehicle): array => $this->energy->findAllForVehicle((int)$vehicle->getId()), $vehicles);
		$entries = $this->entries($vehicles, $fills, $from->getTimestamp(), $to->getTimestamp());
		$costs = $this->priced($vehicles, $fills, $entries, $periods, $from->getTimestamp(), $to->getTimestamp(), $net);
		// Nobody drove a Reconciliation Trip: it is the counter's word for distance no trip claims.
		$trips = array_map(fn (Vehicle $vehicle): array => array_values(array_filter(
			$this->trips->findBetween((int)$vehicle->getId(), $from->getTimestamp(), $to->getTimestamp()),
			static fn (Trip $trip): bool => !$trip->getReconciled(),
		)), $vehicles);

		return [
			'from' => $from->getTimestamp(),
			'to' => $to->getTimestamp(),
			'bucket' => $bucket,
			'buckets' => array_map(static fn (array $period): array => ['from' => $period[0], 'to' => $period[1]], $periods),
			'vehicles' => array_map(fn (Vehicle $vehicle): array => [
				'uuid' => $vehicle->getUuid(),
				'costs' => $vehicle->showsCosts(),
				'drivers' => $this->access->mayCompareDrivers($userId, $vehicle),
			], $vehicles),
			'costs' => self::costs($costs),
			'per_distance' => self::perDistance($vehicles, $costs, $units),
			'consumption' => $this->consumption($vehicles, $fills, $from->getTimestamp(), $to->getTimestamp(), $uuid !== null, $units),
			'distance' => self::distance($vehicles, $trips, $periods, $units),
			'by_driver' => $this->byDriver($userId, $vehicles, $trips, $units),
			'by_cost_centre' => $this->byCostCentre($vehicles, $entries, $trips, $net, $units),
			// At the reader's own grid factor: whoever looks at a shared car states the tariff they
			// know.
			'co2' => $uuid === null
				? null
				: $this->emissions->of($vehicles[0], $from->getTimestamp(), $to->getTimestamp(), $this->preferences->gridFactor($userId)),
			'budget' => $uuid === null ? null : $this->budget($vehicles[0], $from, $to),
		];
	}

	/**
	 * The fill-ups, maintenance records and expenses in the range of every vehicle whose costs the
	 * reader sees: a vehicle without a currency has no sum to add.
	 *
	 * @param list<Vehicle> $vehicles
	 * @param list<list<Energy>> $fills each vehicle's, by its index in `$vehicles`
	 * @return array<int, array{list<Energy>, list<Maintenance>, list<Expense>}> by the vehicle's index
	 */
	private function entries(array $vehicles, array $fills, int $from, int $to): array {
		$entries = [];
		foreach ($vehicles as $i => $vehicle) {
			if ($vehicle->getCurrency() !== null && $vehicle->showsCosts()) {
				$vehicleId = (int)$vehicle->getId();
				$entries[$i] = [
					array_values(array_filter($fills[$i], static fn (Energy $fill): bool => $fill->getFilledAt() >= $from && $fill->getFilledAt() < $to)),
					$this->maintenance->findBetween($vehicleId, $from, $to),
					$this->expenses->findBetween($vehicleId, $from, $to),
				];
			}
		}

		return $entries;
	}

	/**
	 * Each period's cost of every vehicle entries() read, the range's last.
	 *
	 * @param list<Vehicle> $vehicles
	 * @param list<list<Energy>> $fills each vehicle's, by its index in `$vehicles`
	 * @param array<int, array{list<Energy>, list<Maintenance>, list<Expense>}> $entries as entries() reads them
	 * @param non-empty-list<array{int, int}> $periods
	 * @return array<int, non-empty-list<Cost>> by the vehicle's index in `$vehicles`
	 */
	private function priced(array $vehicles, array $fills, array $entries, array $periods, int $from, int $to, bool $net): array {
		$costs = [];
		foreach ($entries as $i => [, $records, $expenses]) {
			/** @var non-empty-list<Cost> one per period, as asked */
			$costs[$i] = $this->cost->lean($vehicles[$i], [...$periods, [$from, $to]], $net, $fills[$i], $records, $expenses);
		}

		return $costs;
	}

	/**
	 * CostCentreSums over what entries() read and the trips, with the records they name.
	 *
	 * @param list<Vehicle> $vehicles
	 * @param array<int, array{list<Energy>, list<Maintenance>, list<Expense>}> $entries as entries() reads them
	 * @param list<list<Trip>> $trips each vehicle's in the range, by its index in `$vehicles`
	 * @return list<CentreSum>
	 */
	private function byCostCentre(array $vehicles, array $entries, array $trips, bool $net, FigureUnits $units): array {
		$costed = array_map(static fn (array $rows): array => array_merge(...$rows), $entries);
		// Only a live record is read as named (BaseMapper), and only that one is looked up.
		$ids = [];
		foreach ([...array_values($costed), ...$trips] as $rows) {
			foreach ($rows as $row) {
				if ($row->getCostCentreUuid() !== null) {
					$ids[(int)$row->getCostCentreId()] = true;
				}
			}
		}
		$centres = [];
		foreach ($this->costCentres->findAnyOf(array_keys($ids)) as $centre) {
			$centres[$centre->getUuid()] = $centre;
		}

		return CostCentreSums::of($vehicles, $costed, $trips, $centres, $net, $units);
	}

	/**
	 * The vehicle's budget beside its costs, when the range is one calendar year in the reader's
	 * zone and the reader sees the costs. Spent as the budget counts it (BudgetWarnings::spent()),
	 * so it can differ from the costs beside it, which follow the reader's VAT switch and zone.
	 *
	 * @return ?BudgetUse
	 */
	private function budget(Vehicle $vehicle, \DateTimeImmutable $from, \DateTimeImmutable $to): ?array {
		$year = (int)$from->format('Y');
		$currency = $vehicle->getCurrency();
		if ($currency === null || !$vehicle->showsCosts()
			|| $from != self::january($year, $from->getTimezone()) || $to != self::january($year + 1, $from->getTimezone())) {
			return null;
		}
		$budget = $this->budgets->findYear((int)$vehicle->getId(), $year);

		return $budget === null ? null : [
			'year' => $year,
			'amount' => $budget->getAmount(),
			'net' => $budget->getNet(),
			'currency' => $currency,
			'spent' => $this->budgetWarnings->spent($vehicle, $budget),
		];
	}

	/**
	 * Each currency's sums: nothing is added up across currencies.
	 *
	 * @param array<int, non-empty-list<Cost>> $priced as priced() reads them
	 * @return list<CostSeries> by currency code
	 */
	private static function costs(array $priced): array {
		/** @var array<string, list<list<Cost>>> $byCurrency each period's costs, the range's last */
		$byCurrency = [];
		foreach ($priced as $costs) {
			foreach ($costs as $i => $cost) {
				$byCurrency[(string)$cost['currency']][$i][] = $cost;
			}
		}
		ksort($byCurrency);

		$series = [];
		foreach ($byCurrency as $currency => $costs) {
			$sums = array_map(self::sum(...), $costs);
			$range = array_pop($sums);
			$series[] = ['currency' => $currency, 'buckets' => $sums, 'range' => $range];
		}

		return $series;
	}

	/**
	 * @param list<Cost> $costs one period's, a vehicle each
	 * @return CostSum
	 */
	private static function sum(array $costs): array {
		$recorded = false;
		$energy = 0;
		$maintenance = 0;
		$byCategory = [];
		$incomplete = false;
		$unstated = false;
		foreach ($costs as $cost) {
			$incomplete = $incomplete || $cost['incomplete'];
			$unstated = $unstated || $cost['unstated'];
			if ($cost['total'] === null) {
				continue;
			}
			$recorded = true;
			$energy += (int)$cost['energy'];
			$maintenance += (int)$cost['maintenance'];
			foreach ($cost['expenses'] ?? [] as $item) {
				$key = $item['category'] ?? '';
				$byCategory[$key] = ($byCategory[$key] ?? 0) + $item['total'];
			}
		}

		return [
			'total' => $recorded ? $energy + $maintenance + array_sum($byCategory) : null,
			'energy' => $recorded ? $energy : null,
			'maintenance' => $recorded ? $maintenance : null,
			'expenses' => $recorded ? CostService::itemised($byCategory) : null,
			'incomplete' => $incomplete,
			'unstated' => $unstated,
		];
	}

	/**
	 * Cost per 100 of the counter's distance unit, or per hour, in one series per currency and unit, and each vehicle's over
	 * the range beside it (whole()).
	 *
	 * @param list<Vehicle> $vehicles
	 * @param array<int, non-empty-list<Cost>> $priced as priced() reads them
	 * @return list<PerDistance> by currency code, then unit
	 */
	private static function perDistance(array $vehicles, array $priced, FigureUnits $units): array {
		/** @var array<string, array{currency: string, per: string, buckets: list<list<Part>>, ranges: list<Part>, vehicles: list<array{uuid: string, range: DistanceCost}>}> $series */
		$series = [];
		foreach ($priced as $i => $costs) {
			$costs = self::shown($costs, $units);
			$range = array_pop($costs);
			$per = (string)$range['per'];
			$key = $range['currency'] . ' ' . $per;
			$series[$key] ??= ['currency' => (string)$range['currency'], 'per' => $per, 'buckets' => [], 'ranges' => [], 'vehicles' => []];
			foreach ($costs as $j => $cost) {
				$series[$key]['buckets'][$j][] = self::whole($cost, [$cost]);
			}
			$whole = self::whole($range, $costs);
			$series[$key]['ranges'][] = $whole;
			$series[$key]['vehicles'][] = ['uuid' => $vehicles[$i]->getUuid(), 'range' => self::rate([$whole], $per)];
		}
		ksort($series);

		$answer = [];
		foreach ($series as $one) {
			$answer[] = [
				'currency' => $one['currency'],
				'per' => $one['per'],
				'buckets' => array_map(static fn (array $parts): array => self::rate($parts, $one['per']), $one['buckets']),
				'range' => self::rate($one['ranges'], $one['per']),
				'vehicles' => $one['vehicles'],
			];
		}

		return $answer;
	}

	/**
	 * One vehicle's costs with their distances in `$units`, for rate() to add up. Each bucket
	 * converts alone, as a trip does. The range is its buckets' sum plus what of it no bucket
	 * counts, so a range its buckets add up to still does, and its rate still lies between theirs.
	 *
	 * @param non-empty-list<Cost> $costs each period's, the range's last
	 * @return non-empty-list<Cost>
	 */
	private static function shown(array $costs, FigureUnits $units): array {
		$range = array_pop($costs);
		$own = (string)$range['per'];
		$per = $units->counter($own);
		if ($per === $own) {
			return [...$costs, $range];
		}
		$exact = 0;
		$whole = 0;
		foreach ($costs as $i => $cost) {
			if ($cost['distance'] !== null) {
				$exact += $cost['distance'];
				$costs[$i]['distance'] = $units->distance($cost['distance'], $own);
				$whole += $costs[$i]['distance'];
			}
			$costs[$i]['per'] = $per;
		}
		if ($range['distance'] !== null) {
			$range['distance'] = $whole + $units->distance($range['distance'] - $exact, $own);
		}
		$range['per'] = $per;

		return [...$costs, $range];
	}

	/**
	 * One vehicle's range or bucket as rate() adds it up: what it cost and moved, and what of that
	 * rates (CostService::rated()) over its buckets, a bucket over itself. A bucket that moved
	 * without a cost rates 0. So a range lies between its lowest and highest bucket; a fill-up in
	 * a month the counter stood still would raise it above every month's.
	 *
	 * @param Cost $range
	 * @param list<Cost> $buckets
	 * @return Part
	 */
	private static function whole(array $range, array $buckets): array {
		return [$range['total'], $range['distance'], ...CostService::rated($buckets)];
	}

	/**
	 * Each vehicle's consumption per energy over the segments that close in the range, summed as
	 * ConsumptionService sums a period. Measured on the main counter; an energy that closed no
	 * segment in the range has no line.
	 *
	 * @param list<Vehicle> $vehicles
	 * @param list<list<Energy>> $fills each vehicle's, by its index in `$vehicles`
	 * @param bool $segments whether each line carries its segments, which only one vehicle's draws
	 * @param FigureUnits $units what each figure is shown in (FigureUnits::consumption())
	 * @return list<ConsumptionLine> by vehicle, then the energy's first segment in the range
	 */
	private function consumption(array $vehicles, array $fills, int $from, int $to, bool $segments, FigureUnits $units): array {
		$lines = [];
		foreach ($vehicles as $i => $vehicle) {
			$all = $this->consumption->ofFills($vehicle, $fills[$i]);
			foreach (ConsumptionService::summed($all, $from, $to, $vehicle)['period'] as $summed) {
				$shown = $units->consumption($summed, $vehicle);
				if ($shown === null) {
					continue;
				}
				$period = [...$summed, ...$shown];
				$lines[] = [
					'uuid' => $vehicle->getUuid(),
					'energy' => $period['energy'],
					'per' => $period['per'],
					'amount' => $period['amount'],
					'distance' => $period['distance'],
					'value' => $period['value'],
					'unit' => $period['unit'],
					'amount_unit' => $units->amountUnit($period['energy'], $vehicle),
					'segments' => $segments ? self::segments($all, $period['energy'], $from, $to, $vehicle, $units) : null,
				];
			}
		}

		return $lines;
	}

	/**
	 * One energy's segments that close in the range, each in `$units` as its line is.
	 *
	 * @param list<Segment> $all the vehicle's
	 * @return list<NextFleetSegment>
	 */
	private static function segments(array $all, string $energy, int $from, int $to, Vehicle $vehicle, FigureUnits $units): array {
		$segments = [];
		foreach ($all as $one) {
			if ($one['energy'] !== $energy || $one['filled_at'] < $from || $one['filled_at'] >= $to) {
				continue;
			}
			$shown = $units->consumption($one, $vehicle);
			if ($shown !== null) {
				$segments[] = [...$one, ...$shown];
			}
		}

		return $segments;
	}

	/**
	 * The distance driven by trip category in one series per unit, each trip in the bucket it set
	 * off in. A trip without a distance (Trip::travelled()) counts as a trip and adds no distance.
	 * A unit no trip in the range was driven in has no series.
	 *
	 * @param list<Vehicle> $vehicles
	 * @param list<list<Trip>> $trips each vehicle's in the range, by its index in `$vehicles`
	 * @param non-empty-list<array{int, int}> $periods
	 * @return list<DistanceSeries> by unit
	 */
	private static function distance(array $vehicles, array $trips, array $periods, FigureUnits $units): array {
		$none = ['trips' => 0, Trip::BUSINESS => 0, Trip::PRIVATE => 0, Trip::COMMUTE => 0];
		/** @var array<string, non-empty-list<TripDistance>> $byUnit each period's, the range's last */
		$byUnit = [];
		foreach ($trips as $i => $driven) {
			$own = $vehicles[$i]->getOdoUnit();
			$per = $units->counter($own);
			foreach ($driven as $trip) {
				$byUnit[$per] ??= array_fill(0, count($periods) + 1, $none);
				$travelled = $units->distance((int)$trip->travelled(), $own);
				foreach ([self::periodOf($periods, $trip->getStartedAt()), count($periods)] as $j) {
					$byUnit[$per][$j]['trips']++;
					$byUnit[$per][$j][$trip->getCategory()] += $travelled;
				}
			}
		}
		ksort($byUnit);

		$series = [];
		foreach ($byUnit as $per => $sums) {
			$range = array_pop($sums);
			$series[] = ['per' => $per, 'buckets' => $sums, 'range' => $range];
		}

		return $series;
	}

	/**
	 * Each driver's trips, distance and business distance over the range, in one series per unit,
	 * by who entered the trip: there is no driver column (EnteredBy). Every driver's on a vehicle
	 * the reader may compare them on, else the reader's own (VehicleAccess::mayCompareDrivers()).
	 *
	 * @param list<Vehicle> $vehicles
	 * @param list<list<Trip>> $trips each vehicle's in the range, by its index in `$vehicles`
	 * @return list<DriverSeries> by unit, each by name
	 */
	private function byDriver(string $userId, array $vehicles, array $trips, FigureUnits $units): array {
		/** @var array<string, array<string, array{trips: int, distance: int, business: int}>> $byUnit */
		$byUnit = [];
		foreach ($trips as $i => $driven) {
			$every = $this->access->mayCompareDrivers($userId, $vehicles[$i]);
			$own = $vehicles[$i]->getOdoUnit();
			$per = $units->counter($own);
			foreach ($driven as $trip) {
				$driver = $trip->getCreatedBy();
				if (!$every && $driver !== $userId) {
					continue;
				}
				$byUnit[$per][$driver] ??= ['trips' => 0, 'distance' => 0, 'business' => 0];
				$travelled = $units->distance((int)$trip->travelled(), $own);
				$byUnit[$per][$driver]['trips']++;
				$byUnit[$per][$driver]['distance'] += $travelled;
				if ($trip->getCategory() === Trip::BUSINESS) {
					$byUnit[$per][$driver]['business'] += $travelled;
				}
			}
		}
		ksort($byUnit);

		$series = [];
		foreach ($byUnit as $per => $sums) {
			$drivers = [];
			foreach ($sums as $driver => $sum) {
				$drivers[] = ['user_id' => (string)$driver, 'name' => $this->names->name((string)$driver)] + $sum;
			}
			usort($drivers, static fn (array $a, array $b): int => [$a['name'], $a['user_id']] <=> [$b['name'], $b['user_id']]);
			$series[] = ['per' => (string)$per, 'drivers' => $drivers];
		}

		return $series;
	}

	/**
	 * The index of the period `$at` falls in.
	 *
	 * @param non-empty-list<array{int, int}> $periods in order, each ending where the next begins
	 */
	private static function periodOf(array $periods, int $at): int {
		foreach ($periods as $i => [, $end]) {
			if ($at < $end) {
				return $i;
			}
		}

		return count($periods) - 1;
	}

	/**
	 * Parts added up: their costs and distances, and the rate over what of them rates.
	 *
	 * @param list<Part> $parts each the cents and distance, then the cents and distance that rate,
	 *                          all in one currency and in `$per`
	 * @return DistanceCost
	 */
	private static function rate(array $parts, string $per): array {
		$total = null;
		$distance = null;
		$ratedCents = 0;
		$ratedDistance = 0;
		foreach ($parts as [$cents, $moved, $rated, $ratedMoved]) {
			if ($cents !== null) {
				$total = (int)$total + $cents;
			}
			if ($moved !== null) {
				$distance = (int)$distance + $moved;
			}
			$ratedCents += $rated;
			$ratedDistance += $ratedMoved;
		}

		return [
			'total' => $total,
			'distance' => $distance,
			'value' => $ratedDistance === 0 ? null : CostService::value($ratedCents, $ratedDistance, $per),
		];
	}

	/**
	 * The range's two midnights and whether it is all of it. All of it runs from the first
	 * January of the earliest entry the reader sees on any of the vehicles to the end of the
	 * reader's year. It starts no later than the reader's year: with no entry, or only ones dated
	 * ahead, such as next year's insurance, it is that year alone.
	 *
	 * @param list<Vehicle> $vehicles
	 * @param array<string, mixed> $fields
	 * @return array{\DateTimeImmutable, \DateTimeImmutable, bool}
	 * @throws \InvalidArgumentException
	 */
	private function range(string $userId, array $vehicles, array $fields, \DateTimeZone $zone): array {
		$fromDay = self::given($fields, 'from');
		$toDay = self::given($fields, 'to');
		if ($fromDay === null && $toDay === null) {
			$now = (new \DateTimeImmutable('@' . $this->time->getTime()))->setTimezone($zone);
			$first = min($this->firstAt($userId, $vehicles) ?? PHP_INT_MAX, $now->getTimestamp());
			$start = (new \DateTimeImmutable('@' . $first))->setTimezone($zone);
			$from = self::january((int)$start->format('Y'), $zone);
			$to = self::january((int)$now->format('Y') + 1, $zone);
		} else {
			$from = self::day('from', $fromDay, $zone);
			$to = self::day('to', $toDay, $zone);
		}
		if ($from >= $to) {
			throw new \InvalidArgumentException('from and to are a range, the one before the other');
		}
		// A bound on the work one read asks for, well beyond any vehicle's life.
		if ($from->add(new \DateInterval('P' . self::YEARS . 'Y')) < $to) {
			throw new \InvalidArgumentException('A range is ' . self::YEARS . ' years at most');
		}

		return [$from, $to, $fromDay === null];
	}

	/**
	 * Only the expenses the reader sees count: the year of one kept from them would tell it is
	 * there.
	 *
	 * @param list<Vehicle> $vehicles
	 */
	private function firstAt(string $userId, array $vehicles): ?int {
		$all = [];
		$shown = [];
		$kept = [];
		foreach ($vehicles as $vehicle) {
			$all[] = (int)$vehicle->getId();
			if (CostsShown::expensesBy($userId, $vehicle) === null) {
				$shown[] = (int)$vehicle->getId();
			} else {
				$kept[] = (int)$vehicle->getId();
			}
		}
		$firsts = array_filter([
			$this->energy->firstAmong($all),
			$this->maintenance->firstAmong($all),
			$this->expenses->firstAmong($shown),
			$this->expenses->firstAmong($kept, $userId),
			$this->trips->firstAmong($all),
		], is_int(...));

		return $firsts === [] ? null : min($firsts);
	}

	/**
	 * The calendar months or years the range touches, the first and the last cut to it.
	 *
	 * @param 'month'|'year' $bucket
	 * @return non-empty-list<array{int, int}>
	 */
	private static function cut(\DateTimeImmutable $from, \DateTimeImmutable $to, string $bucket): array {
		$periods = [];
		$start = $from;
		while ($start < $to) {
			$next = $bucket === 'month'
				? $start->modify('first day of next month')->setTime(0, 0)
				: self::january((int)$start->format('Y') + 1, $from->getTimezone());
			$end = min($next, $to);
			$periods[] = [$start->getTimestamp(), $end->getTimestamp()];
			$start = $end;
		}
		/** @var non-empty-list<array{int, int}> $periods from < to, so the loop ran */
		return $periods;
	}

	private static function january(int $year, \DateTimeZone $zone): \DateTimeImmutable {
		return new \DateTimeImmutable(sprintf('%04d-01-01', $year), $zone);
	}

	/**
	 * A query field, null when it is absent or empty. Not Field::read(): nothing here is stored,
	 * and each field is checked by what it names.
	 *
	 * @param array<string, mixed> $fields
	 */
	private static function given(array $fields, string $name): mixed {
		$value = $fields[$name] ?? null;

		return $value === '' ? null : $value;
	}

	/** @throws \InvalidArgumentException if it is not a day, or only one end is named */
	private static function day(string $column, mixed $value, \DateTimeZone $zone): \DateTimeImmutable {
		if ($value === null) {
			throw new \InvalidArgumentException('from and to are a range, or neither for all of it');
		}
		$day = Field::day($column, $value);

		return new \DateTimeImmutable($day->format('Y-m-d'), $zone);
	}
}
