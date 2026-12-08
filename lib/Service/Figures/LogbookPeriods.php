<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Figures;

use OCA\NextFleet\Db\Audit;
use OCA\NextFleet\Db\AuditMapper;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Jurisdiction\LogbookReport;
use OCA\NextFleet\Service\Support\LocalYear;
use OCA\NextFleet\Service\Units\UnitChange;

/**
 * When a vehicle's Logbook Mode was on, read off the flips on its trail
 * (docs/architecture.md#logbook-mode). One reading for the export that states the periods and the trip
 * trail that is kept for every trip set off inside one: two readings could disagree about which
 * trips the logbook vouches for. The plates, the counter units and what else a year's papers read
 * off the same trail are here too.
 *
 * @psalm-import-type CounterUnitChange from LogbookReport
 */
class LogbookPeriods {
	public function __construct(
		private AuditMapper $audit,
	) {
	}

	/**
	 * Every period, oldest first; `to` is null while the mode is still on.
	 *
	 * Where the first period begins is not a row: the first flip's `before` says whether the vehicle
	 * was created under the mode, and a vehicle never switched is under it since its creation exactly
	 * when its column says so. The instants are the server's and carry no offset.
	 *
	 * @return list<array{from: int, to: ?int}>
	 */
	public function of(Vehicle $vehicle): array {
		$flips = array_map(
			static fn (array $change): array => [$change[0] === true, $change[1] === true, $change[2]],
			$this->changes($vehicle, 'logbook_mode')['logbook_mode'],
		);

		$on = $flips === [] ? $vehicle->getLogbookMode() === true : $flips[0][0];
		$from = $on ? $vehicle->getCreatedAt() : null;
		$periods = [];
		foreach ($flips as [, $after, $at]) {
			if ($after && $from === null) {
				$from = $at;
			} elseif (!$after && $from !== null) {
				$periods[] = ['from' => $from, 'to' => $at];
				$from = null;
			}
		}
		if ($from !== null) {
			$periods[] = ['from' => $from, 'to' => null];
		}

		return $periods;
	}

	/**
	 * The plates the vehicle carried, oldest first, each with the server instant it took over. Read
	 * off the same trail: the first row that changed it says what it was before, and a vehicle never
	 * renamed has carried today's since it was created.
	 *
	 * The first plate ever stated counts from the start. No car drives on business without one, so
	 * a vehicle saved without its plate and given it later had a gap in its record, not a time
	 * without a plate. A plate cleared later is a fact: the car was deregistered.
	 *
	 * @return non-empty-list<array{plate: ?string, from: int}>
	 */
	public function plates(Vehicle $vehicle): array {
		return self::platesOf($vehicle, $this->changes($vehicle, 'plate')['plate']);
	}

	/**
	 * The vehicle as the papers of the local `$year` name and judge it
	 * (docs/architecture.md#the-fahrtenbuch-export): every plate it carried in the year, oldest
	 * first and joined, as its plate; its type and jurisdiction as they stood when the year ended.
	 * The year is every instant a row of it can fall at (`LocalYear::window()`), so no plate a line
	 * names is missing from the header. A change counts from its instant on, and before the first
	 * one the vehicle had the value it replaced, as for the plate. A copy to print from, never saved.
	 */
	public function ofYear(Vehicle $vehicle, int $year): Vehicle {
		$changes = $this->changes($vehicle, 'plate', 'vehicle_type', 'jurisdiction');
		[$start, $end] = LocalYear::window($year);

		// Read as plateAt() reads them, so the first plate also names a year before it was typed.
		$plates = self::platesOf($vehicle, $changes['plate']);
		$carried = [self::plateAt($plates, $start)];
		foreach ($plates as $plate) {
			if ($plate['from'] > $start && $plate['from'] < $end) {
				$carried[] = $plate['plate'];
			}
		}
		// A plate given back after another is named again, so the last one named is the last carried.
		$named = [];
		foreach ($carried as $plate) {
			if (($plate ?? '') !== '' && $plate !== end($named)) {
				$named[] = $plate;
			}
		}

		$then = clone $vehicle;
		$then->setPlate($named === [] ? null : implode(', ', $named));
		$then->setVehicleType((string)self::valueAt($changes['vehicle_type'], $vehicle->getVehicleType(), $end - 1));
		$then->setJurisdiction((string)self::valueAt($changes['jurisdiction'], $vehicle->getJurisdiction(), $end - 1));

		return $then;
	}

	/**
	 * The value a column held at `$at`: the one the first change after it replaced, or today's.
	 *
	 * @param list<array{mixed, mixed, int}> $changes changes(), oldest first
	 */
	private static function valueAt(array $changes, mixed $today, int $at): mixed {
		foreach ($changes as [$before, , $changedAt]) {
			if ($changedAt > $at) {
				return $before;
			}
		}

		return $today;
	}

	/**
	 * @param list<array{mixed, mixed, int}> $changes the plate's, oldest first
	 * @return non-empty-list<array{plate: ?string, from: int}>
	 */
	private static function platesOf(Vehicle $vehicle, array $changes): array {
		$plates = [];
		foreach ($changes as [$before, $after, $at]) {
			if ($plates === []) {
				// The plate before every change, so it starts no later than the first one, whatever
				// `created_at` says.
				$plates[] = ['plate' => self::plate($before), 'from' => min($vehicle->getCreatedAt(), $at)];
			}
			$plates[] = ['plate' => self::plate($after), 'from' => $at];
		}
		if ($plates === []) {
			return [['plate' => $vehicle->getPlate(), 'from' => $vehicle->getCreatedAt()]];
		}

		$start = $plates[0]['from'];
		while (count($plates) > 1 && ($plates[0]['plate'] ?? '') === '') {
			array_shift($plates);
		}
		$plates[0]['from'] = $start;

		return $plates;
	}

	/**
	 * Each change of the counter unit, oldest first, read off the same trail (UnitChange). A
	 * conversion `stands` while its numbers are still on the rows: not an undo, which gave the
	 * numbers back as read, and not undone since.
	 *
	 * @return list<CounterUnitChange>
	 */
	public function counterUnits(Vehicle $vehicle): array {
		$changes = [];
		$undone = [];
		foreach ($this->audit->findForEntity(Audit::VEHICLE, (int)$vehicle->getId()) as $row) {
			$diff = $row->getDiffJson();
			$pair = $diff['fields']['odo_unit'] ?? null;
			if (($diff['change'] ?? null) === UnitChange::CHANGE && is_array($pair) && count($pair) === 2) {
				$converted = $diff['converted'] ?? [];
				$undoes = $diff['undoes'] ?? null;
				if (is_int($undoes)) {
					$undone[$undoes] = true;
				}
				$isConverted = is_array($converted) && in_array('odo_unit', $converted, true);
				$changes[(int)$row->getId()] = [
					'at' => $row->getCreatedAt(),
					'from' => (string)$pair[0],
					'to' => (string)$pair[1],
					'converted' => $isConverted,
					'stands' => $isConverted && $undoes === null,
				];
			}
		}
		foreach (array_intersect_key($undone, $changes) as $id => $_) {
			$changes[$id]['stands'] = false;
		}

		return array_values($changes);
	}

	/**
	 * The changes the page of `$year` states: each made in it, in the reader's zone the page dates
	 * them in, and each standing conversion made after one of its trips was entered, which
	 * converted that trip's numbers whatever year it set off in. On the page a conversion `stands`
	 * only where it reached one of its trips. A trip entered in the same second counts as reached:
	 * calling a read number converted misleads less than the reverse.
	 *
	 * @param list<CounterUnitChange> $changes counterUnits()
	 * @param list<Trip> $trips the page's
	 * @return list<CounterUnitChange>
	 */
	public static function onPage(array $changes, int $year, \DateTimeZone $zone, array $trips): array {
		$entered = $trips === [] ? null : min(array_map(static fn (Trip $trip): int => $trip->getCreatedAt(), $trips));
		$page = [];
		foreach ($changes as $change) {
			$change['stands'] = $change['stands'] && $entered !== null && $entered <= $change['at'];
			if ($change['stands'] || (int)(new \DateTimeImmutable('@' . $change['at']))->setTimezone($zone)->format('Y') === $year) {
				$page[] = $change;
			}
		}

		return $page;
	}

	private static function plate(mixed $value): ?string {
		return is_string($value) ? $value : null;
	}

	/**
	 * Each change of each column on the vehicle's trail, oldest first, as `[before, after, instant]`,
	 * from one reading of it.
	 *
	 * @return array<string, list<array{mixed, mixed, int}>>
	 */
	private function changes(Vehicle $vehicle, string ...$columns): array {
		$changes = array_fill_keys($columns, []);
		foreach ($this->audit->findForEntity(Audit::VEHICLE, (int)$vehicle->getId()) as $row) {
			foreach ($columns as $column) {
				$pair = $row->getDiffJson()['fields'][$column] ?? null;
				if (is_array($pair) && count($pair) === 2) {
					$changes[$column][] = [$pair[0], $pair[1], $row->getCreatedAt()];
				}
			}
		}

		return $changes;
	}

	/**
	 * The plates `plates()` gives that were on the vehicle at some point of `$period`, the first
	 * starting no earlier than the period does.
	 *
	 * @param non-empty-list<array{plate: ?string, from: int}> $plates
	 * @param array{from: int, to: ?int} $period
	 * @return list<array{plate: ?string, from: int}>
	 */
	public static function within(array $plates, array $period): array {
		$within = [];
		foreach ($plates as $i => $plate) {
			$until = $plates[$i + 1]['from'] ?? null;
			if (($until !== null && $until <= $period['from']) || ($period['to'] !== null && $plate['from'] >= $period['to'])) {
				continue;
			}
			$within[] = ['plate' => $plate['plate'], 'from' => max($plate['from'], $period['from'])];
		}

		return $within;
	}

	/**
	 * The plate `plates()` gives as on the vehicle at `$at`: a change counts from its instant on,
	 * and before the first one the vehicle carried the plate it replaced.
	 *
	 * @param non-empty-list<array{plate: ?string, from: int}> $plates
	 */
	public static function plateAt(array $plates, int $at): ?string {
		$plate = $plates[0]['plate'];
		foreach ($plates as $one) {
			if ($one['from'] > $at) {
				break;
			}
			$plate = $one['plate'];
		}

		return $plate;
	}

	/**
	 * The period a trip that set off at `$startedAt` set off under - from the flip on, up to but not
	 * at the flip off - or null where it set off outside every one.
	 *
	 * @template P of array{from: int, to: ?int, ...<string, mixed>}
	 * @param list<P> $periods
	 * @return ?P
	 */
	public static function covering(array $periods, int $startedAt): ?array {
		foreach ($periods as $period) {
			if ($startedAt >= $period['from'] && ($period['to'] === null || $startedAt < $period['to'])) {
				return $period;
			}
		}

		return null;
	}
}
