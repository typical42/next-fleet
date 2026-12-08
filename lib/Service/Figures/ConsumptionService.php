<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Figures;

use OCA\NextFleet\Db\Energy;
use OCA\NextFleet\Db\EnergyMapper;
use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Db\OdoReadingMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Entries\OdometerService;
use OCA\NextFleet\Service\Units\Units;

/**
 * Consumption, full tank to full tank (docs/architecture.md#numbers-consumption-cost-emissions).
 * Each energy is a chain of its own, so a plug-in hybrid gets two figures and never a blended one.
 *
 * @psalm-import-type NextFleetSegment from \OCA\NextFleet\ResponseDefinitions
 * @psalm-import-type NextFleetPeriod from \OCA\NextFleet\ResponseDefinitions
 * @psalm-import-type NextFleetRolling from \OCA\NextFleet\ResponseDefinitions
 * @psalm-type Segment = array{energy: string, closes: string, filled_at: int, amount: int, distance: int, per: string, value: ?float, unit: ?string}
 * @psalm-type Period = array{energy: string, amount: int, distance: int, per: string, value: ?float, unit: ?string}
 *
 * A Segment or a Period has `value` null where the vehicle's form has no figure: km/l of a tank
 * that burnt nothing. Periods sum Segments, so the consumption unit, which only shows a figure,
 * never moves a sum. The wire forms, NextFleetSegment and NextFleetPeriod, carry only those with a
 * figure.
 */
class ConsumptionService {
	public function __construct(
		private EnergyMapper $energy,
		private OdoReadingMapper $readings,
	) {
	}

	/**
	 * Every segment one vehicle's fill-ups close, oldest first. `amount` is thousandths of the
	 * fill-ups' unit or watt-hours, `distance` the counter's advance in `per`. `value` is a liquid's
	 * consumption in `unit`, the vehicle's consumption unit; where `unit` is null, as for
	 * electricity or on a counter of hours, it is the amount's unit per 100 of `per` or per hour. A two-counter vehicle is
	 * measured against its distance by default: the hours are work beside the driving, not instead of it. Against its engine
	 * hours (`SECOND`), a segment needs hours at both ends, as on the main counter.
	 *
	 * @param OdoReading::MAIN|OdoReading::SECOND $counter
	 * @return list<NextFleetSegment>
	 */
	public function of(Vehicle $vehicle, string $counter = OdoReading::MAIN): array {
		return self::withFigure($this->segmentsOn($vehicle, $this->energy->findAllForVehicle((int)$vehicle->getId()), $counter));
	}

	/**
	 * The Segments on the main counter, with a figure or without, from fill-ups the caller has
	 * read already: what summed() takes.
	 *
	 * @param list<Energy> $fills all the vehicle's, as EnergyMapper::findAllForVehicle() reads them
	 * @return list<Segment>
	 */
	public function ofFills(Vehicle $vehicle, array $fills): array {
		return $this->segmentsOn($vehicle, $fills, OdoReading::MAIN);
	}

	/**
	 * of() on every counter the vehicle has, its fill-ups read once for both: the history grows
	 * with the vehicle's age, the Readings per counter do not repeat.
	 *
	 * @return array<OdoReading::MAIN|OdoReading::SECOND, list<NextFleetSegment>> `SECOND` only on a vehicle that counts engine hours
	 */
	public function ofEachCounter(Vehicle $vehicle): array {
		return array_map(self::withFigure(...), $this->segmentsOnEachCounter($vehicle));
	}

	/**
	 * @return array<OdoReading::MAIN|OdoReading::SECOND, list<Segment>>
	 */
	private function segmentsOnEachCounter(Vehicle $vehicle): array {
		$fills = $this->energy->findAllForVehicle((int)$vehicle->getId());
		$byCounter = [OdoReading::MAIN => $this->segmentsOn($vehicle, $fills, OdoReading::MAIN)];
		if ($vehicle->getSecondUnit() !== null) {
			$byCounter[OdoReading::SECOND] = $this->segmentsOn($vehicle, $fills, OdoReading::SECOND);
		}

		return $byCounter;
	}

	/**
	 * @param list<Segment> $segments
	 * @return list<NextFleetSegment>
	 */
	private static function withFigure(array $segments): array {
		$figured = [];
		foreach ($segments as $segment) {
			if ($segment['value'] !== null) {
				$figured[] = $segment;
			}
		}

		return $figured;
	}

	/**
	 * @param list<Energy> $fills the vehicle's fill-ups, oldest first
	 * @param OdoReading::MAIN|OdoReading::SECOND $counter
	 * @return list<Segment>
	 */
	private function segmentsOn(Vehicle $vehicle, array $fills, string $counter): array {
		$vehicleId = (int)$vehicle->getId();
		$readingOf = [];
		foreach ($this->readings->findOfSourceType($vehicleId, OdoReading::ENERGY, $counter) as $reading) {
			$readingOf[(int)$reading->getSourceId()] = $reading;
		}

		$byEnergy = [];
		foreach ($fills as $fill) {
			$byEnergy[$fill->getEnergy()][] = $fill;
		}

		$resets = $this->readings->findResets($vehicleId, $counter, PHP_INT_MIN, PHP_INT_MAX);
		$segments = [];
		foreach ($byEnergy as $energy => $fillsOfEnergy) {
			array_push($segments, ...self::segmentsOfOneEnergy($fillsOfEnergy, $readingOf, $resets, self::figureFor($vehicle, $counter, (string)$energy)));
		}
		usort($segments, static fn (array $a, array $b): int => $a['filled_at'] <=> $b['filled_at']);

		return $segments;
	}

	/**
	 * Electricity as drawn from the wall: every charge in `[from, to)` over the distance driven in
	 * it, charged or not. Approximate: it includes charging losses and the kilometres a hybrid drove
	 * on its other energy.
	 *
	 * @return NextFleetRolling|null null without a charge or a distance in the period
	 */
	public function wallSide(Vehicle $vehicle, int $from, int $to): ?array {
		$amount = 0;
		foreach ($this->energy->findBetween((int)$vehicle->getId(), $from, $to) as $fill) {
			if ($fill->getEnergy() === 'electric') {
				$amount += $fill->getAmount();
			}
		}
		if ($amount === 0) {
			return null;
		}
		$distance = $this->distance($vehicle, $from, $to);
		if ($distance === null) {
			return null;
		}

		$per = self::per($vehicle);

		return ['amount' => $amount, 'distance' => $distance, 'per' => $per, 'value' => self::raw($amount, $distance, $per)];
	}

	/**
	 * Per counter the vehicle has, keyed as ofEachCounter(): each energy's consumption over the
	 * segments that close in `[from, to)` (`period`), and the energies that closed a segment at
	 * any time (`measured`). The period sums amounts over distances, so a long segment weighs more
	 * than a short one - averaging the segments' values would not. An energy never measured has a
	 * reason the screen can name; a period that closed no segment has none.
	 *
	 * @return array<OdoReading::MAIN|OdoReading::SECOND, array{period: list<NextFleetPeriod>, measured: list<string>}>
	 */
	public function measuredOnEachCounter(Vehicle $vehicle, int $from, int $to): array {
		$measured = [];
		foreach ($this->segmentsOnEachCounter($vehicle) as $counter => $segments) {
			$summed = self::summed($segments, $from, $to, $vehicle, $counter);
			$periods = [];
			foreach ($summed['period'] as $period) {
				$value = $period['value'];
				if ($value !== null) {
					$periods[] = ['energy' => $period['energy'], 'amount' => $period['amount'], 'distance' => $period['distance'], 'per' => $period['per'], 'value' => $value, 'unit' => $period['unit']];
				}
			}
			$measured[$counter] = ['period' => $periods, 'measured' => $summed['measured']];
		}

		return $measured;
	}

	/**
	 * Public for StatisticsService, which sums each vehicle's range the same way and works each
	 * period out again in the reader's units. Each period is worked out from its sums, as a
	 * segment is; `value` is null where the vehicle's form has none.
	 *
	 * @param list<Segment> $segments the vehicle's on `counter`
	 * @param OdoReading::MAIN|OdoReading::SECOND $counter
	 * @return array{period: list<Period>, measured: list<string>}
	 */
	public static function summed(array $segments, int $from, int $to, Vehicle $vehicle, string $counter = OdoReading::MAIN): array {
		$sums = [];
		$measured = [];
		foreach ($segments as $segment) {
			$measured[$segment['energy']] = true;
			if ($segment['filled_at'] < $from || $segment['filled_at'] >= $to) {
				continue;
			}
			$sum = $sums[$segment['energy']] ?? ['amount' => 0, 'distance' => 0];
			$sums[$segment['energy']] = [
				'amount' => $sum['amount'] + $segment['amount'],
				'distance' => $sum['distance'] + $segment['distance'],
			];
		}

		$periods = [];
		foreach ($sums as $energy => $sum) {
			$periods[] = [
				'energy' => (string)$energy,
				'amount' => $sum['amount'],
				'distance' => $sum['distance'],
				...self::figureFor($vehicle, $counter, (string)$energy)($sum['amount'], $sum['distance']),
			];
		}

		return ['period' => $periods, 'measured' => array_map(strval(...), array_keys($measured))];
	}

	/**
	 * How far a counter moved between `from` and `to`, segments summed
	 * (docs/architecture.md#numbers-consumption-cost-emissions, "A period's distance"). Null when
	 * no two Readings say it moved, or when a segment ran backwards.
	 *
	 * @param OdoReading::MAIN|OdoReading::SECOND $counter
	 */
	public function distance(Vehicle $vehicle, int $from, int $to, string $counter = OdoReading::MAIN): ?int {
		return $this->distances($vehicle, [[$from, $to]], $counter)[0];
	}

	/**
	 * distance() for many periods at once, as KpiService::year()'s twelve months and their year ask:
	 * an edge two periods share is looked up once, and the resets once for all of them, so the
	 * cost is per edge rather than per period.
	 *
	 * @param list<array{int, int}> $periods each `[from, to]`
	 * @param OdoReading::MAIN|OdoReading::SECOND $counter
	 * @return list<?int> in the periods' order
	 */
	public function distances(Vehicle $vehicle, array $periods, string $counter = OdoReading::MAIN): array {
		$vehicleId = (int)$vehicle->getId();
		/** @var array<int, ?OdoReading> $newest */
		$newest = [];
		$oldest = false;
		/** @var array<int, ?OdoReading> $before */
		$before = [];

		return self::distancesUsing(
			$periods,
			function (int $at) use (&$newest, $vehicleId, $counter): ?OdoReading {
				if (!array_key_exists($at, $newest)) {
					$newest[$at] = $this->readings->findNewestStanding($vehicleId, $counter, $at);
				}
				return $newest[$at];
			},
			function () use (&$oldest, $vehicleId, $counter): ?OdoReading {
				if ($oldest === false) {
					$oldest = $this->readings->findOldestStanding($vehicleId, $counter, PHP_INT_MIN);
				}
				return $oldest;
			},
			fn (int $from, int $to): array => $this->readings->findResets($vehicleId, $counter, $from, $to),
			function (OdoReading $reset) use (&$before, $vehicleId, $counter): ?OdoReading {
				$id = (int)$reset->getId();
				if (!array_key_exists($id, $before)) {
					$before[$id] = $this->readings->findNewestStanding($vehicleId, $counter, $reset->getReadAt(), $id);
				}
				return $before[$id];
			},
		);
	}

	/**
	 * distances() on the main counter off its chain read once over the periods, the edges found
	 * in it: for a caller whose periods outnumber what one lookup each would cost
	 * (StatisticsService).
	 *
	 * @param non-empty-list<array{int, int}> $periods each `[from, to]`
	 * @return list<?int> in the periods' order
	 */
	public function distancesAlong(Vehicle $vehicle, array $periods): array {
		$vehicleId = (int)$vehicle->getId();
		$from = min(array_column($periods, 0));
		// Every edge, and every reset that splits a period, lies between the Reading standing at
		// the first edge and the last. Without one, the oldest is the first standing after it.
		$first = $this->readings->findNewestStanding($vehicleId, OdoReading::MAIN, $from);
		$chain = $this->readings->findMainWithin([$vehicleId], $first?->getReadAt() ?? $from, max(array_column($periods, 1)))[$vehicleId] ?? [];
		$standing = array_values(array_filter($chain, static fn (OdoReading $reading): bool => !$reading->getFlagged()));
		$resets = array_values(array_filter($chain, static fn (OdoReading $reading): bool => $reading->getKind() === OdoReading::RESET));
		// The newest standing Reading placed before `$place`, as findNewestStanding() picks it.
		$newest = static function (array $place) use ($standing): ?OdoReading {
			$found = null;
			[$low, $high] = [0, count($standing) - 1];
			while ($low <= $high) {
				$middle = intdiv($low + $high, 2);
				if ($standing[$middle]->place() < $place) {
					$found = $standing[$middle];
					$low = $middle + 1;
				} else {
					$high = $middle - 1;
				}
			}
			return $found;
		};

		return self::distancesUsing(
			$periods,
			// Placed before every Reading read later than `$at`.
			static fn (int $at): ?OdoReading => $newest([$at, PHP_INT_MAX]),
			static fn (): ?OdoReading => $standing[0] ?? null,
			static fn (int $from, int $to): array => array_values(array_filter($resets, static fn (OdoReading $reset): bool => $reset->getReadAt() >= $from && $reset->getReadAt() <= $to)),
			static fn (OdoReading $reset): ?OdoReading => $newest($reset->place()),
		);
	}

	/**
	 * The distances, whichever way the Readings are found.
	 *
	 * @param list<array{int, int}> $periods
	 * @param \Closure(int): ?OdoReading $standing the newest unquestioned Reading at or before an instant
	 * @param \Closure(): ?OdoReading $oldest the oldest unquestioned Reading
	 * @param \Closure(int, int): list<OdoReading> $resetsWithin the answered resets read in `[from, to]`
	 * @param \Closure(OdoReading): ?OdoReading $standingBefore the newest unquestioned Reading before a reset
	 * @return list<?int>
	 */
	private static function distancesUsing(array $periods, \Closure $standing, \Closure $oldest, \Closure $resetsWithin, \Closure $standingBefore): array {
		$spans = [];
		foreach ($periods as $i => [$from, $to]) {
			// Nothing stands at or before an edge only while nothing stands at all before it, so
			// the oldest Reading after any such edge is the vehicle's oldest.
			$start = $standing($from) ?? $oldest();
			$end = $start === null ? null : $standing($to);
			if ($start !== null && $end !== null) {
				$spans[$i] = [$start, $end];
			}
		}
		if ($spans === []) {
			return array_fill(0, count($periods), null);
		}

		$resets = $resetsWithin(
			min(array_map(static fn (array $span): int => $span[0]->getReadAt(), $spans)),
			max(array_map(static fn (array $span): int => $span[1]->getReadAt(), $spans)),
		);
		$distances = [];
		foreach (array_keys($periods) as $i) {
			if (!isset($spans[$i])) {
				$distances[] = null;
				continue;
			}
			[$start, $end] = $spans[$i];
			$ends = [];
			foreach ($resets as $reset) {
				if ($reset->place() <= $start->place() || $reset->place() > $end->place()) {
					continue;
				}
				// Never null: the segment's start stands before the reset.
				$ends[] = [$start, $standingBefore($reset) ?? $start];
				$start = $reset;
			}
			$ends[] = [$start, $end];
			$distances[] = self::distanceOver($ends);
		}

		return $distances;
	}

	/**
	 * How far the counter moved over these pieces, summed; null when one ran backwards or nothing
	 * moved.
	 *
	 * @param list<array{OdoReading, OdoReading}> $ends
	 */
	private static function distanceOver(array $ends): ?int {
		$distance = 0;
		foreach ($ends as [$opens, $closes]) {
			$moved = $closes->getValue() - $opens->getValue();
			if ($moved < 0) {
				return null;
			}
			$distance += $moved;
		}

		return $distance > 0 ? $distance : null;
	}

	/**
	 * Whether the counter was replaced after `$open` and up to `$close`, the swap at `$close` itself
	 * included.
	 *
	 * @param list<OdoReading> $resets
	 */
	private static function replacedBetween(array $resets, OdoReading $open, OdoReading $close): bool {
		foreach ($resets as $reset) {
			if ($reset->place() > $open->place() && $reset->place() <= $close->place()) {
				return true;
			}
		}

		return false;
	}

	/**
	 * One energy's segments, full tank to full tank, partials summed in. A missed fill-up, an end
	 * without an observed and unflagged Reading, a counter replaced in between (rule 3) or one that
	 * ran backwards yields no number: a gap must produce no number rather than a wrong one.
	 *
	 * @param list<Energy> $fills one energy's, in time order
	 * @param array<int, OdoReading> $readingOf each fill-up's live Reading on the counter measured, by its id
	 * @param list<OdoReading> $resets that counter's answered resets
	 * @param \Closure(int, int): array{per: string, value: ?float, unit: ?string} $figure from an amount and a distance
	 * @return list<Segment>
	 */
	private static function segmentsOfOneEnergy(array $fills, array $readingOf, array $resets, \Closure $figure): array {
		$segments = [];
		$open = null;
		$amount = 0;
		$missed = false;
		foreach ($fills as $fill) {
			$amount += $fill->getAmount();
			$missed = $missed || $fill->getMissedPrevious();
			if (!$fill->getFullTank()) {
				continue;
			}

			$close = self::trusted($readingOf[(int)$fill->getId()] ?? null);
			if ($open !== null && $close !== null && !$missed && !self::replacedBetween($resets, $open, $close)) {
				$distance = $close->getValue() - $open->getValue();
				// A full tank at the opening reading measures nothing; closing on it would drop its
				// fuel, so the segment runs on to the next full tank.
				if ($distance === 0) {
					continue;
				}
				if ($distance > 0) {
					$segments[] = [
						'energy' => $fill->getEnergy(),
						'closes' => $fill->getUuid(),
						'filled_at' => $fill->getFilledAt(),
						'amount' => $amount,
						'distance' => $distance,
						...$figure($amount, $distance),
					];
				}
			}

			$open = $close;
			$amount = 0;
			$missed = false;
		}

		return $segments;
	}

	/**
	 * The unit a counter counts. The second counter only ever counts hours
	 * (VehicleService::SECOND_UNITS).
	 *
	 * @param OdoReading::MAIN|OdoReading::SECOND $counter
	 */
	public static function per(Vehicle $vehicle, string $counter = OdoReading::MAIN): string {
		return $counter === OdoReading::SECOND ? 'h' : $vehicle->getOdoUnit();
	}

	/**
	 * How one energy's figure is worked out on a counter: a liquid on a distance counter in the
	 * vehicle's consumption unit, through the unit table; anything else in the amount's unit per
	 * 100 of the counter's distance unit, or per hour.
	 *
	 * @param OdoReading::MAIN|OdoReading::SECOND $counter
	 * @return \Closure(int, int): array{per: string, value: ?float, unit: ?string} `value` null where the form has no figure
	 */
	private static function figureFor(Vehicle $vehicle, string $counter, string $energy): \Closure {
		$per = self::per($vehicle, $counter);
		$liquid = $per !== 'h' && in_array($energy, Energy::LIQUIDS, true);
		$unit = $liquid ? $vehicle->getConsumptionUnit() : null;

		return static function (int $amount, int $distance) use ($vehicle, $per, $unit): array {
			$raw = self::raw($amount, $distance, $per);

			return ['per' => $per, 'value' => $unit === null ? $raw : Units::consumption($raw, $vehicle->getVolumeUnit(), $per, $unit), 'unit' => $unit];
		};
	}

	/**
	 * The amount's unit per 100 of the counter's distance unit, or per hour, from an amount in
	 * thousandths. Public for FigureUnits, which works a figure out again in the reader's units.
	 */
	public static function raw(int|float $amount, int|float $distance, string $per): float {
		return $amount / ($per === 'h' ? 1000.0 : 10.0) / $distance;
	}

	/** The Reading when a segment may be measured from it (docs/architecture.md#odometer-rules, rule 6). */
	private static function trusted(?OdoReading $reading): ?OdoReading {
		return $reading !== null && $reading->getOrigin() === OdometerService::OBSERVED && !$reading->getFlagged()
			? $reading
			: null;
	}
}
