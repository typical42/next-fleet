<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Units;

use OCA\NextFleet\Db\Audit;
use OCA\NextFleet\Db\AuditMapper;
use OCA\NextFleet\Db\Energy;
use OCA\NextFleet\Db\MeasuredRows;
use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Db\ReminderReceiptMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Exception\AccessDeniedException;
use OCA\NextFleet\Exception\RefusedException;
use OCA\NextFleet\Exception\StaleUpdateException;
use OCA\NextFleet\Exception\UndoEndedException;
use OCA\NextFleet\ResponseDefinitions;
use OCA\NextFleet\Service\Entries\OdometerService;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Figures\LogbookPeriods;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;

/**
 * A frozen unit changed after all (docs/architecture.md#the-unit-change): a relabel says the
 * numbers already are in the new unit and changes none; a conversion changes each once, through
 * the unit table. Only the owner, or an admin through `occ nextfleet:units`.
 *
 * Nothing is stored beside the audit rows. The vehicle's row names the units and where its rows
 * stood afterwards; each converted row's names its values before and after. The undo reads them
 * back, until a value in one of the vehicle's units changes.
 *
 * @psalm-import-type Measured from MeasuredRows
 * @psalm-import-type NextFleetUnitPreview from ResponseDefinitions as Preview
 * @psalm-type Ask = array{units: non-empty-array<string, array{from: string, to: string}>, convert: list<string>}
 * @psalm-type Conversion = array{table: key-of<MeasuredRows::TABLES>, id: int, uuid: string, token: int, deleted: bool, before: non-empty-array<string, ?int>, after: non-empty-array<string, ?int>}
 */
class UnitChange {
	use TTransactional;

	/** The frozen units, each with the kind it converts through in the unit table. */
	public const COLUMNS = ['odo_unit' => Units::DISTANCE, 'volume_unit' => Units::VOLUME, 'gas_unit' => Units::GAS];

	/** The words the audit rows carry (docs/architecture.md#the-audit-trail). */
	public const CHANGE = Audit::UNIT_CHANGE;
	public const CONVERTED = 'converted';
	/** How many audit rows the undo reads at a time. */
	private const PAGE = 1000;

	/** Each table's columns in the counter unit. A Reading's own is read by findMainReadings(). */
	private const COUNTED = [
		'fleet_trips' => ['start_odo', 'end_odo', 'distance'],
		'fleet_energy' => ['odo'],
		'fleet_maintenance' => ['odo', 'closed_due_odo', 'next_due_odo'],
		'fleet_reminders' => ['due_odo', 'lead_odo', 'recur_odo'],
		'fleet_bookings' => ['out_odo', 'in_odo'],
	];

	public function __construct(
		private VehicleService $vehicleService,
		private VehicleGate $gate,
		private VehicleMapper $vehicles,
		private MeasuredRows $rows,
		private AuditMapper $audit,
		private OdometerService $odometer,
		private LogbookPeriods $periods,
		private ReminderReceiptMapper $receipts,
		private IDBConnection $db,
	) {
	}

	/**
	 * What a change would do, written nowhere: the newest Reading and fill-up before and after, how
	 * many values change, and each trip whose converted distance no longer fits its Readings.
	 *
	 * @param array<string, mixed> $fields the units asked for and `convert`, as change() takes them
	 * @return Preview
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user does not own the vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws RefusedException `logbook_kept` for a conversion of a vehicle that keeps a logbook
	 * @throws \InvalidArgumentException if the request asks no change, or one the units cannot make
	 */
	public function preview(string $userId, string $uuid, array $fields): array {
		return $this->previewOf($this->gate->reach($userId, VehicleAccess::OWN, $uuid), $fields);
	}

	/**
	 * preview() for an admin, who needs no access (`occ nextfleet:units`).
	 *
	 * @param array<string, mixed> $fields
	 * @return Preview
	 * @throws RefusedException
	 * @throws \InvalidArgumentException
	 */
	public function previewOf(Vehicle $vehicle, array $fields): array {
		$ask = self::ask($vehicle, $fields);
		$this->refuseLogbook($vehicle, $ask);
		$conversions = $this->conversions($vehicle, $ask);

		$units = [];
		foreach ($ask['units'] as $column => $pair) {
			$units[$column] = $pair + ['convert' => in_array($column, $ask['convert'], true)];
		}
		$tank = $this->tank($vehicle, $ask);

		return [
			'units' => $units,
			'reading' => $this->lastReading($vehicle, $ask),
			'fill_up' => $this->lastFillUp($vehicle, $ask),
			'tank_ml' => $tank === null ? null : ['before' => (int)$vehicle->getTankMl(), 'after' => $tank],
			'values' => self::values($conversions, $tank),
			'unfit' => $this->unfit($vehicle, $ask),
		];
	}

	/**
	 * Changes the units the request names, in one transaction: the vehicle's row, each converted
	 * value with a new token, and an audit row for each.
	 *
	 * @param int $expectedUpdatedAt the vehicle's `updated_at` the client read
	 * @param array<string, mixed> $fields
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user does not own the vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws StaleUpdateException if the vehicle or one of its rows changed since
	 * @return array{vehicle: Vehicle, change: int} the vehicle in its new units, and the id of the
	 *                                              change, which its undo names
	 * @throws RefusedException `logbook_kept`
	 * @throws \InvalidArgumentException
	 */
	public function change(string $userId, string $uuid, int $expectedUpdatedAt, array $fields): array {
		['change' => $change] = $this->changeOf($this->gate->reach($userId, VehicleAccess::OWN, $uuid), $userId, $expectedUpdatedAt, $fields, $userId);

		return ['vehicle' => $this->vehicleService->find($userId, $uuid), 'change' => $change];
	}

	/**
	 * change() by whoever `$by` names, with no access asked (`occ nextfleet:units`).
	 *
	 * @param array<string, mixed> $fields
	 * @param ?string $owner who must still own the vehicle once it is held, or null for an admin
	 * @return array{values: int, change: int} how many values it changed, as the preview counts
	 *                                         them, and the id of the change
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if `$owner` no longer owns it
	 * @throws StaleUpdateException
	 * @throws DoesNotExistException if the vehicle went to the trash since it was read
	 * @throws RefusedException
	 * @throws \InvalidArgumentException
	 */
	public function changeOf(Vehicle $read, string $by, int $expectedUpdatedAt, array $fields, ?string $owner = null): array {
		return $this->atomic(function () use ($read, $by, $expectedUpdatedAt, $fields, $owner): array {
			$vehicle = $this->held($read, $expectedUpdatedAt, $owner);
			$vehicleId = (int)$vehicle->getId();
			$ask = self::ask($vehicle, $fields);
			$this->refuseLogbook($vehicle, $ask);
			$conversions = $this->conversions($vehicle, $ask);
			$tank = $this->tank($vehicle, $ask);

			$fields = [];
			foreach ($ask['units'] as $column => ['from' => $from, 'to' => $to]) {
				$fields[$column] = [$from, $to];
			}
			if ($tank !== null) {
				$fields['tank_ml'] = [$vehicle->getTankMl(), $tank];
			}
			$this->writeVehicle($vehicle, $fields, 1, $expectedUpdatedAt);

			$written = $this->apply($vehicle, $conversions, 'after', $ask['convert']);
			$newest = $this->rows->mark($vehicleId);
			$diff = [
				'change' => self::CHANGE,
				'fields' => $fields,
				'converted' => $ask['convert'],
				'rows' => count($written),
				'newest' => $newest,
				'measured' => $this->measured($vehicleId, $newest)['digest'],
			];
			if (isset($ask['units']['volume_unit'])) {
				// Also where it stays, so a tank typed since in the new unit ends the undo.
				$diff['tank_ml'] = $vehicle->getTankMl();
			}
			$row = $this->trail($by, $vehicleId, $diff);
			$this->trailRows($by, $written, (int)$row->getId());

			return ['values' => self::values($conversions, $tank), 'change' => (int)$row->getId()];
		}, $this->db);
	}

	/**
	 * How many values the conversions and the tank change.
	 *
	 * @param list<Conversion> $conversions
	 */
	private static function values(array $conversions, ?int $tank): int {
		$values = $tank === null ? 0 : 1;
		foreach ($conversions as $conversion) {
			$values += count(array_diff_assoc($conversion['after'], $conversion['before']));
		}

		return $values;
	}

	/**
	 * Takes a unit change back, as long as no value in one of the vehicle's units changed since:
	 * the values the audit rows say each converted row had before, and the units it had. Only those
	 * columns are written, so what else changed on a row stays. The undo is a change too and leaves
	 * rows of its own.
	 *
	 * @param int $expectedUpdatedAt the vehicle's `updated_at` the client read
	 * @param ?int $change the change to take back, as change() answered it, or null for the newest.
	 *                     A token read again after a 412 says nothing of a unit change made since,
	 *                     so only the id keeps that change from being taken back in its place. A
	 *                     change already undone, as a retry finds it, writes nothing.
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user does not own the vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws StaleUpdateException if the vehicle changed since it was read
	 * @throws UndoEndedException `not_undoable`, naming what came after the change; `vehicle` where
	 *                            the newest change is not `$change`
	 * @throws RefusedException `not_undoable` where there is no change to take back; `logbook_kept`
	 *                          where the way back converts what Logbook Mode keeps
	 */
	public function undo(string $userId, string $uuid, int $expectedUpdatedAt, ?int $change = null): Vehicle {
		$this->undoOf($this->gate->reach($userId, VehicleAccess::OWN, $uuid), $userId, $expectedUpdatedAt, $userId, $change);

		return $this->vehicleService->find($userId, $uuid);
	}

	/**
	 * undo() by whoever `$by` names, with no access asked (`occ nextfleet:units --undo`).
	 *
	 * @param ?string $owner who must still own the vehicle once it is held, or null for an admin
	 * @param ?int $named the change to take back, or null for the newest (undo())
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if `$owner` no longer owns it
	 * @throws StaleUpdateException
	 * @throws DoesNotExistException if the vehicle went to the trash since it was read
	 * @throws RefusedException
	 */
	public function undoOf(Vehicle $read, string $by, int $expectedUpdatedAt, ?string $owner = null, ?int $named = null): void {
		$this->atomic(function () use ($read, $by, $expectedUpdatedAt, $owner, $named): void {
			$vehicle = $this->held($read, $expectedUpdatedAt, $owner);
			$vehicleId = (int)$vehicle->getId();
			$change = $this->lastChange($vehicleId);
			$diff = $change?->getDiffJson() ?? [];
			if ($named !== null && ($diff['undoes'] ?? null) === $named) {
				// A retry whose first try landed and lost its answer: the change is undone already.
				return;
			}
			if ($named !== null && $change !== null && (int)$change->getId() !== $named) {
				throw new UndoEndedException('the vehicle\'s units changed again after the change named', UndoEndedException::VEHICLE);
			}
			if ($change === null || isset($diff['undoes'])) {
				throw new RefusedException('the vehicle has no unit change to undo', 'not_undoable');
			}
			/** @var array<string, array{mixed, mixed}> $fields */
			$fields = $diff['fields'];
			self::refuseEdited($vehicle, $fields + (array_key_exists('tank_ml', $diff) ? ['tank_ml' => [null, $diff['tank_ml']]] : []));
			$this->refuseLater($vehicleId, $diff);
			/** @var list<string> $converted */
			$converted = $diff['converted'] ?? [];
			$back = array_map(static fn (array $pair): array => [$pair[1], $pair[0]], $fields);
			// The way back is a change of its own, and passes what a change passes.
			$units = array_map(static fn (array $pair): mixed => $pair[1], array_intersect_key($back, self::COLUMNS));
			$this->refuseLogbook($vehicle, self::ask($vehicle, $units + ['convert' => $converted]));
			$this->writeVehicle($vehicle, $back, 1, $expectedUpdatedAt);

			$conversions = $this->recorded($change);
			$written = $this->apply($vehicle, $conversions, 'before', $converted);
			$row = $this->trail($by, $vehicleId, [
				'change' => self::CHANGE,
				'fields' => $back,
				'converted' => $converted,
				'rows' => count($written),
				'undoes' => (int)$change->getId(),
			]);
			$this->trailRows($by, $written, (int)$row->getId());
		}, $this->db);
	}

	/**
	 * The vehicle held, and read again under the hold. Every write of a value in a unit holds it
	 * too, so none slips in between. The copy read before the hold can miss a write that committed
	 * since, and a refusal decided on it would name a state the client never saw.
	 *
	 * The owner comes first: a transfer moves the token, but to a value the former owner can guess,
	 * the time or one past the old token (BaseMapper::updateChecked()). Then a moved token is a
	 * 412, before anything is decided.
	 *
	 * @param ?string $owner who must still own the vehicle, or null for an admin
	 * @throws AccessDeniedException if `$owner` no longer owns it
	 * @throws StaleUpdateException if the vehicle changed since the client read it
	 * @throws DoesNotExistException if it went to the trash
	 */
	private function held(Vehicle $read, int $expectedUpdatedAt, ?string $owner): Vehicle {
		$vehicleId = (int)$read->getId();
		$this->vehicles->hold($vehicleId);
		$vehicle = $this->vehicles->findAnyById($vehicleId);
		if ($owner !== null && $vehicle->getUserId() !== $owner) {
			throw new AccessDeniedException();
		}
		// Gone, as on every route: its delete moved the token too, but a 412 would say somebody wrote.
		if ($vehicle->getDeletedAt() !== null) {
			throw new DoesNotExistException('fleet_vehicles row ' . $vehicleId . ' is in the trash');
		}
		if ($vehicle->getUpdatedAt() !== $expectedUpdatedAt) {
			throw new StaleUpdateException('fleet_vehicles row ' . $vehicleId . ' has changed since it was read');
		}

		return $vehicle;
	}

	/**
	 * The vehicle's units and tank as the change left them. One edited since, as an empty unit
	 * still may be, would be lost to the undo.
	 *
	 * @param array<string, array{mixed, mixed}> $fields
	 * @throws UndoEndedException
	 */
	private static function refuseEdited(Vehicle $vehicle, array $fields): void {
		foreach ($fields as $column => [, $after]) {
			$now = $column === 'tank_ml' ? $vehicle->getTankMl() : self::unitOf($vehicle, $column);
			if ($now !== $after) {
				throw new UndoEndedException('the vehicle\'s ' . $column . ' changed since its unit change', UndoEndedException::VEHICLE);
			}
		}
	}

	/**
	 * The units the request asks, each against the vehicle's, and which of them convert. A unit
	 * left out or unchanged is no change.
	 *
	 * @param array<string, mixed> $fields
	 * @return Ask
	 * @throws \InvalidArgumentException
	 */
	public static function ask(Vehicle $vehicle, array $fields): array {
		$units = [];
		foreach (array_keys(self::COLUMNS) as $column) {
			$to = $fields[$column] ?? null;
			if ($to === null || $to === '') {
				continue;
			}
			if (!is_string($to) || !in_array($to, self::unitsOf($column), true)) {
				throw new \InvalidArgumentException($column . ' is one of ' . implode(', ', self::unitsOf($column)));
			}
			$from = self::unitOf($vehicle, $column);
			if ($to !== $from) {
				$units[$column] = ['from' => $from, 'to' => $to];
			}
		}
		if ($units === []) {
			throw new \InvalidArgumentException('the request changes no unit');
		}
		if (isset($units['odo_unit']) && $units['odo_unit']['to'] === 'h' && $vehicle->getSecondUnit() !== null) {
			throw new \InvalidArgumentException('odo_unit cannot count hours beside the hours of second_unit');
		}

		$convert = $fields['convert'] ?? [];
		if (is_string($convert)) {
			$convert = $convert === '' ? [] : explode(',', $convert);
		}
		if (!is_array($convert)) {
			throw new \InvalidArgumentException('convert is a list of unit columns');
		}
		$converted = [];
		foreach ($convert as $column) {
			if (!is_string($column) || !isset($units[$column])) {
				throw new \InvalidArgumentException('convert names a unit the request does not change');
			}
			$kind = self::COLUMNS[$column];
			foreach ($units[$column] as $unit) {
				if (!Units::hasFactor($kind, $unit)) {
					// Hours and cubic metres of gas measure what nothing else measures.
					throw new \InvalidArgumentException($column . ' cannot convert ' . $unit . '; relabel it instead');
				}
			}
			$converted[] = $column;
		}

		return ['units' => $units, 'convert' => array_values(array_unique($converted))];
	}

	/** @return list<string> */
	private static function unitsOf(string $column): array {
		return $column === 'odo_unit' ? VehicleService::ODO_UNITS : Units::of(self::COLUMNS[$column]);
	}

	private static function unitOf(Vehicle $vehicle, string $column): string {
		return match ($column) {
			'odo_unit' => $vehicle->getOdoUnit(),
			'volume_unit' => $vehicle->getVolumeUnit(),
			default => $vehicle->getGasUnit(),
		};
	}

	/**
	 * A written logbook is not converted: under Logbook Mode, or where a trip set off while it was
	 * on, only a relabel may change the counter. A relabel changes no number the logbook printed,
	 * and the logbook prints the line that says so.
	 *
	 * @param Ask $ask
	 * @throws RefusedException
	 */
	private function refuseLogbook(Vehicle $vehicle, array $ask): void {
		if ($ask['convert'] === []) {
			return;
		}
		if ($vehicle->getLogbookMode() === true) {
			throw new RefusedException('a vehicle under Logbook Mode keeps its numbers; relabel instead', 'logbook_kept');
		}
		if (!in_array('odo_unit', $ask['convert'], true)) {
			return;
		}
		$periods = $this->periods->of($vehicle);
		if ($periods === []) {
			return;
		}
		foreach ($this->rows->find('fleet_trips', (int)$vehicle->getId(), ['started_at']) as $trip) {
			if (LogbookPeriods::covering($periods, (int)$trip['values']['started_at']) !== null) {
				throw new RefusedException('a trip of the logbook keeps its numbers; relabel instead', 'logbook_kept');
			}
		}
	}

	/**
	 * Each row a conversion changes, with its values before and after. A relabel changes none.
	 *
	 * @param Ask $ask
	 * @return list<Conversion>
	 */
	private function conversions(Vehicle $vehicle, array $ask): array {
		$vehicleId = (int)$vehicle->getId();
		$conversions = [];
		foreach ($ask['convert'] as $column) {
			['from' => $from, 'to' => $to] = $ask['units'][$column];
			if ($column === 'odo_unit') {
				$count = static fn (?int $value): ?int => $value === null ? null : Units::whole($value, Units::DISTANCE, $from, $to);
				foreach ($this->rows->findMainReadings($vehicleId) as $row) {
					$conversions[] = self::conversion('fleet_odo_readings', $row, ['value' => $count($row['values']['value'])]);
				}
				foreach (self::COUNTED as $table => $columns) {
					foreach ($this->rows->find($table, $vehicleId, $columns) as $row) {
						$after = array_map($count, $row['values']);
						if ($table === 'fleet_trips') {
							$after['distance'] = self::distance($row['values'], $after);
						}
						$conversions[] = self::conversion($table, $row, $after);
					}
				}
				continue;
			}

			$kind = self::COLUMNS[$column];
			$energies = $column === 'volume_unit' ? Energy::LIQUIDS : [Energy::GAS];
			foreach ($this->rows->find('fleet_energy', $vehicleId, ['amount', 'unit_price'], ['energy' => $energies]) as $row) {
				['amount' => $amount, 'unit_price' => $price] = $row['values'];
				$conversions[] = self::conversion('fleet_energy', $row, [
					'amount' => $amount === null ? null : Units::whole($amount, $kind, $from, $to),
					// A price per one unit grows as the unit does: the other way round.
					'unit_price' => $price === null ? null : Units::whole($price, $kind, $to, $from),
				]);
			}
		}

		// Two conversions of one fill-up, its counter and its amount, are one change of its row.
		$merged = [];
		foreach ($conversions as $conversion) {
			$key = $conversion['table'] . ':' . $conversion['id'];
			if (isset($merged[$key])) {
				$merged[$key]['before'] += $conversion['before'];
				$merged[$key]['after'] += $conversion['after'];
			} else {
				$merged[$key] = $conversion;
			}
		}

		return array_values(array_filter($merged, static fn (array $conversion): bool => $conversion['after'] !== $conversion['before']));
	}

	/**
	 * @param key-of<MeasuredRows::TABLES> $table
	 * @param Measured $row
	 * @param non-empty-array<string, ?int> $after
	 * @return Conversion
	 */
	private static function conversion(string $table, array $row, array $after): array {
		/** @var non-empty-array<string, ?int> $before the same columns as $after */
		$before = array_intersect_key($row['values'], $after);
		// One order on both sides, so comparing them compares the values.
		ksort($before);
		ksort($after);

		return ['table' => $table, 'id' => $row['id'], 'uuid' => $row['uuid'], 'token' => $row['updated_at'], 'deleted' => $row['deleted'], 'before' => $before, 'after' => $after];
	}

	/**
	 * A converted trip takes its distance from its converted counters where it has both, so it
	 * still fits them; otherwise its distance converts alone.
	 *
	 * @param array<string, ?int> $before
	 * @param array<string, ?int> $after
	 */
	public static function distance(array $before, array $after): ?int {
		if ($before['distance'] === null) {
			return null;
		}
		if ($after['start_odo'] !== null && $after['end_odo'] !== null) {
			return $after['end_odo'] - $after['start_odo'];
		}

		return $after['distance'];
	}

	/**
	 * The tank converted, or null where it stays.
	 *
	 * @param Ask $ask
	 */
	private function tank(Vehicle $vehicle, array $ask): ?int {
		$tank = $vehicle->getTankMl();
		if ($tank === null || !in_array('volume_unit', $ask['convert'], true)) {
			return null;
		}
		['from' => $from, 'to' => $to] = $ask['units']['volume_unit'];
		$converted = Units::whole($tank, Units::VOLUME, $from, $to);

		return $converted === $tank ? null : $converted;
	}

	/**
	 * Writes each row's `$side`, checked against the token it carries now, then settles the
	 * odometer where its numbers moved. A reminder's mail receipts follow its due, which did not
	 * move (ReminderReceiptMapper::moveDue()). A Reading whose flag the settling turned carries the
	 * token that gave it.
	 *
	 * @param list<Conversion> $conversions
	 * @param 'after'|'before' $side
	 * @param list<string> $converted the unit columns converted
	 * @return list<array{table: key-of<MeasuredRows::TABLES>, id: int, fields: array<string, array{?int, ?int}>, token: int}>
	 * @throws StaleUpdateException
	 */
	private function apply(Vehicle $vehicle, array $conversions, string $side, array $converted): array {
		$written = [];
		$readings = [];
		foreach ($conversions as $conversion) {
			$other = $side === 'after' ? 'before' : 'after';
			$token = $this->rows->rewrite($conversion['table'], $conversion['id'], $conversion[$side], $conversion['token'], $conversion['deleted']);
			$fields = [];
			foreach ($conversion[$side] as $column => $value) {
				$fields[$column] = [$conversion[$other][$column], $value];
			}
			$written[] = ['table' => $conversion['table'], 'id' => $conversion['id'], 'fields' => $fields, 'token' => $token];
			[$was, $is] = $fields['due_odo'] ?? [null, null];
			if ($conversion['table'] === 'fleet_reminders' && $was !== null && $is !== null) {
				$this->receipts->moveDue($conversion['id'], $was, $is);
			}
			if ($conversion['table'] === 'fleet_odo_readings') {
				$readings[] = $conversion['id'];
			}
		}
		if (!in_array('odo_unit', $converted, true)) {
			return $written;
		}

		$this->odometer->settleMain($vehicle);
		$states = $this->rows->states('fleet_odo_readings', $readings);
		foreach ($written as &$one) {
			if ($one['table'] === 'fleet_odo_readings') {
				$one['token'] = $states[$one['id']]['updated_at'] ?? $one['token'];
			}
		}

		return $written;
	}

	/**
	 * The vehicle's units and tank as `$fields` says, on side 1 (after) or 0 (before).
	 *
	 * @param array<string, array{mixed, mixed}> $fields
	 * @param 0|1 $side
	 * @throws StaleUpdateException
	 */
	private function writeVehicle(Vehicle $vehicle, array $fields, int $side, int $expectedUpdatedAt): void {
		foreach ($fields as $column => $pair) {
			$value = $pair[$side];
			match ($column) {
				'odo_unit' => $vehicle->setOdoUnit((string)$value),
				'volume_unit' => $vehicle->setVolumeUnit((string)$value),
				'gas_unit' => $vehicle->setGasUnit((string)$value),
				'tank_ml' => $vehicle->setTankMl(is_int($value) ? $value : null),
				default => null,
			};
		}
		$this->vehicles->updateChecked($vehicle, $expectedUpdatedAt);
	}

	/**
	 * @param array<string, mixed> $diff
	 */
	private function trail(string $by, int $vehicleId, array $diff): Audit {
		$row = new Audit();
		$row->setCreatedBy($by);
		$row->setEntity(Audit::VEHICLE);
		$row->setEntityId($vehicleId);
		$row->setDiffJson($diff);

		return $this->audit->insert($row);
	}

	/**
	 * One audit row per written row, pointing at the vehicle's row of the change. `updated_at` is
	 * the token the row was left with, as a trip's trail states it (LogbookExport).
	 *
	 * @param list<array{table: key-of<MeasuredRows::TABLES>, id: int, fields: array<string, array{?int, ?int}>, token: int}> $written
	 */
	private function trailRows(string $by, array $written, int $changeId): void {
		foreach ($written as $one) {
			$row = new Audit();
			$row->setCreatedBy($by);
			$row->setEntity(MeasuredRows::TABLES[$one['table']]);
			$row->setEntityId($one['id']);
			$row->setDiffJson(['change' => self::CONVERTED, 'fields' => $one['fields'], 'units' => $changeId, 'updated_at' => $one['token']]);
			$this->audit->insert($row);
		}
	}

	/**
	 * The vehicle's newest unit change, an undo included, or null: the one the vehicle read names
	 * (VehicleService::pool()).
	 */
	private function lastChange(int $vehicleId): ?Audit {
		return $this->audit->lastUnitChanges([$vehicleId])[$vehicleId] ?? null;
	}

	/**
	 * Refuses the undo once a value in one of the vehicle's units changed after the change: a new
	 * row that holds one, or one changed on a row that was there. Those are in the new unit, and the
	 * undo would give them the old one's meaning. A write that changes none, such as the sweep
	 * moving a reminder's state, leaves the undo open.
	 *
	 * @param array<string, mixed> $diff the change's audit row
	 * @throws UndoEndedException
	 */
	private function refuseLater(int $vehicleId, array $diff): void {
		/** @var array<string, int> $newest */
		$newest = is_array($diff['newest'] ?? null) ? $diff['newest'] : [];
		['digest' => $digest, 'added' => $added] = $this->measured($vehicleId, $newest);
		if ($added) {
			throw new UndoEndedException('an entry with a value in a unit was written to the vehicle after its units changed', UndoEndedException::ENTRY);
		}
		if ($digest !== ($diff['measured'] ?? null)) {
			throw new UndoEndedException('a value in a unit changed on the vehicle after its units changed', UndoEndedException::EDIT);
		}
	}

	/**
	 * Every value in one of the vehicle's units on its rows up to `$newest`, in any state, as one
	 * hash; and whether a row past `$newest` holds one. A delete or its undo changes no value.
	 *
	 * @param array<string, int> $newest the highest id per table, as mark() gave it
	 * @return array{digest: string, added: bool}
	 */
	private function measured(int $vehicleId, array $newest): array {
		$found = ['fleet_odo_readings' => $this->rows->findMainReadings($vehicleId)];
		foreach (self::COUNTED as $table => $columns) {
			if ($table !== 'fleet_energy') {
				$found[$table] = $this->rows->find($table, $vehicleId, $columns);
			}
		}
		$found['fleet_energy'] = array_map(static function (array $row): array {
			// A charge counts watt-hours, in no unit of the vehicle.
			if (!in_array($row['row']['energy'], [...Energy::LIQUIDS, Energy::GAS], true)) {
				$row['values']['amount'] = null;
				$row['values']['unit_price'] = null;
			}

			return $row;
		}, $this->rows->find('fleet_energy', $vehicleId, ['odo', 'amount', 'unit_price'], [], ['energy']));

		$hash = hash_init('sha256');
		$added = false;
		foreach ($found as $table => $rows) {
			foreach ($rows as $row) {
				if (array_filter($row['values'], static fn (?int $value): bool => $value !== null) === []) {
					continue;
				}
				if ($row['id'] > ($newest[$table] ?? 0)) {
					$added = true;
					continue;
				}
				hash_update($hash, $table . ':' . $row['id'] . ':' . json_encode($row['values']) . "\n");
			}
		}

		return ['digest' => hash_final($hash), 'added' => $added];
	}

	/**
	 * The rows a change converted, read back from its audit rows, each with the token it carries
	 * now: refuseLater() found their values as the change left them.
	 *
	 * @return list<Conversion>
	 * @throws RefusedException
	 */
	private function recorded(Audit $change): array {
		$entities = array_flip(MeasuredRows::TABLES);
		$byTable = [];
		$rows = (int)($change->getDiffJson()['rows'] ?? 0);
		$count = 0;
		$after = (int)$change->getId();
		// Paged, so the author's writes since on other vehicles are read only as far as needed.
		while ($count < $rows && ($page = $this->audit->findAfter($after, $change->getCreatedBy(), self::PAGE)) !== []) {
			foreach ($page as $row) {
				$after = (int)$row->getId();
				$diff = $row->getDiffJson();
				if (($diff['units'] ?? null) === (int)$change->getId() && isset($entities[$row->getEntity()])) {
					$byTable[$entities[$row->getEntity()]][$row->getEntityId()] = $diff;
					$count++;
				}
			}
		}
		if ($count !== $rows) {
			throw new RefusedException('the audit rows of the unit change are not all there', 'not_undoable');
		}

		$conversions = [];
		foreach ($byTable as $table => $diffs) {
			$states = $this->rows->states($table, array_keys($diffs));
			foreach ($diffs as $id => $diff) {
				$state = $states[$id] ?? null;
				if ($state === null) {
					throw new RefusedException('a row the unit change converted is gone', 'not_undoable');
				}
				/** @var array<string, array{?int, ?int}> $fields */
				$fields = $diff['fields'];
				$conversions[] = [
					'table' => $table,
					'id' => $id,
					'uuid' => '',
					'token' => $state['updated_at'],
					'deleted' => $state['deleted'],
					'before' => array_map(static fn (array $pair): ?int => $pair[0], $fields),
					'after' => array_map(static fn (array $pair): ?int => $pair[1], $fields),
				];
			}
		}

		return $conversions;
	}

	/**
	 * The newest live Reading on the main counter before and after.
	 *
	 * @param Ask $ask
	 * @return ?array{before: int, after: int}
	 */
	private function lastReading(Vehicle $vehicle, array $ask): ?array {
		$newest = null;
		foreach ($this->rows->findMainReadings((int)$vehicle->getId(), ['read_at']) as $row) {
			if (!$row['deleted'] && ($newest === null || (int)$row['row']['read_at'] >= (int)$newest['row']['read_at'])) {
				$newest = $row;
			}
		}
		if ($newest === null) {
			return null;
		}
		$value = (int)$newest['values']['value'];

		return ['before' => $value, 'after' => $this->convertedCounter($value, $ask)];
	}

	/**
	 * The newest live fill-up before and after: its counter, amount and price.
	 *
	 * @param Ask $ask
	 * @return ?array{energy: string, before: array{odo: ?int, amount: int, unit_price: ?int}, after: array{odo: ?int, amount: int, unit_price: ?int}}
	 */
	private function lastFillUp(Vehicle $vehicle, array $ask): ?array {
		$newest = null;
		foreach ($this->rows->find('fleet_energy', (int)$vehicle->getId(), ['odo', 'amount', 'unit_price'], [], ['energy', 'filled_at']) as $row) {
			if (!$row['deleted'] && ($newest === null || (int)$row['row']['filled_at'] >= (int)$newest['row']['filled_at'])) {
				$newest = $row;
			}
		}
		if ($newest === null) {
			return null;
		}
		$energy = (string)$newest['row']['energy'];
		$before = ['odo' => $newest['values']['odo'], 'amount' => (int)$newest['values']['amount'], 'unit_price' => $newest['values']['unit_price']];
		$after = $before;
		if ($before['odo'] !== null) {
			$after['odo'] = $this->convertedCounter($before['odo'], $ask);
		}
		$column = in_array($energy, Energy::LIQUIDS, true) ? 'volume_unit' : ($energy === Energy::GAS ? 'gas_unit' : null);
		if ($column !== null && in_array($column, $ask['convert'], true)) {
			['from' => $from, 'to' => $to] = $ask['units'][$column];
			$after['amount'] = Units::whole($before['amount'], self::COLUMNS[$column], $from, $to);
			$after['unit_price'] = $before['unit_price'] === null ? null : Units::whole($before['unit_price'], self::COLUMNS[$column], $to, $from);
		}

		return ['energy' => $energy, 'before' => $before, 'after' => $after];
	}

	/**
	 * A counter value as the change leaves it.
	 *
	 * @param Ask $ask
	 */
	private function convertedCounter(int $value, array $ask): int {
		if (!in_array('odo_unit', $ask['convert'], true)) {
			return $value;
		}
		['from' => $from, 'to' => $to] = $ask['units']['odo_unit'];

		return Units::whole($value, Units::DISTANCE, $from, $to);
	}

	/**
	 * Each live trip whose distance converts alone and then no longer fits its Reading: the
	 * converted Reading minus the converted counter it started from (rule 6).
	 *
	 * @param Ask $ask
	 * @return list<array{uuid: string, started_at: int, started_at_off: int, distance: int, counted: int}>
	 */
	private function unfit(Vehicle $vehicle, array $ask): array {
		if (!in_array('odo_unit', $ask['convert'], true)) {
			return [];
		}
		$vehicleId = (int)$vehicle->getId();
		$ends = [];
		foreach ($this->rows->findMainReadings($vehicleId, ['source_type', 'source_id']) as $reading) {
			if ($reading['row']['source_type'] === OdoReading::TRIP && !$reading['deleted']) {
				$ends[(int)$reading['row']['source_id']] = (int)$reading['values']['value'];
			}
		}

		$unfit = [];
		foreach ($this->rows->find('fleet_trips', $vehicleId, ['distance'], [], ['start_odo', 'end_odo', 'started_at', 'started_at_off']) as $trip) {
			$distance = $trip['values']['distance'];
			$end = $ends[$trip['id']] ?? null;
			if ($trip['deleted'] || $distance === null || $end === null
				|| ($trip['row']['start_odo'] !== null && $trip['row']['end_odo'] !== null)) {
				continue;
			}
			$converted = $this->convertedCounter($distance, $ask);
			$counted = $this->convertedCounter($end, $ask) - $this->convertedCounter($end - $distance, $ask);
			if ($converted !== $counted) {
				$unfit[] = [
					'uuid' => $trip['uuid'],
					'started_at' => (int)$trip['row']['started_at'],
					'started_at_off' => (int)$trip['row']['started_at_off'],
					'distance' => $converted,
					'counted' => $counted,
				];
			}
		}

		return $unfit;
	}
}
