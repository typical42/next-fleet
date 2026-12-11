<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Entries;

use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\Db\Energy;
use OCA\NextFleet\Db\EnergyMapper;
use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Service\Pool\CostCentreLinks;
use OCA\NextFleet\Service\Support\Field;
use OCA\NextFleet\Service\Units\ShownUnits;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;

/**
 * Everything a fill-up or a charging session is written under. The Readings its counters leave
 * are OdometerService's, in the one place that writes one (docs/architecture.md#odometer-rules).
 *
 * @psalm-import-type NextFleetEnergy from \OCA\NextFleet\ResponseDefinitions
 */
class EnergyService {
	use TTransactional;

	/**
	 * What a fill-up can be flagged for (CONTEXT.md). Computed on read and never stored, as a
	 * trip's completeness is: the answer is the row plus the vehicle, and the vehicle's
	 * `energy_types` can change after the fill-up.
	 */
	public const FOREIGN_ENERGY = 'foreign_energy';
	public const NO_PRICE = 'no_price';
	public const OVERFILLED = 'overfilled';

	/**
	 * The columns a request may set, each with the setter it reaches and what it has to look
	 * like - the shape TripService::WRITABLE has. The counters are not among them: each is a
	 * Reading as well as a column, and record() writes both.
	 *
	 * @var array<string, array{string, string, int|list<string>|null}>
	 */
	private const WRITABLE = [
		'filled_at' => ['setFilledAt', 'count', Field::MOMENT],
		'filled_at_off' => ['setFilledAtOff', 'offset', null],
		'energy' => ['setEnergy', 'word', VehicleService::ENERGIES],
		'amount' => ['setAmount', 'count', Field::AMOUNT],
		'unit_price' => ['setUnitPrice', 'count', Field::MONEY],
		'total' => ['setTotal', 'count', Field::MONEY],
		'vat_rate' => ['setVatRate', 'count', Field::RATE],
		'station' => ['setStation', 'text', 255],
		'location_kind' => ['setLocationKind', 'word', ['home', 'public']],
	];

	/**
	 * The booleans, which the database defaults to false. Written every time, because "full tank"
	 * defaults to on in the sheet and not in the column (docs/ui.md#the-entry-sheet-in-detail).
	 *
	 * @var array<string, string>
	 */
	private const SWITCHES = [
		'full_tank' => 'setFullTank',
		'missed_previous' => 'setMissedPrevious',
		'is_dc' => 'setIsDc',
	];

	/** The columns an edit keeps where it leaves them out, unless unkeep() drops them. */
	private const KEPT = ['unit_price', 'location_kind', 'is_dc'];

	/**
	 * The columns the database will not default. The sheet requires the amount and prefills the
	 * rest, so a request without one is a client that did not.
	 */
	private const REQUIRED = ['filled_at', 'filled_at_off', 'energy', 'amount'];

	/** How far back prefill() looks for stations: a few years of weekly fill-ups. */
	private const STATION_HISTORY = 200;

	public function __construct(
		private EnergyMapper $energies,
		private OdometerService $odometer,
		private VehicleGate $gate,
		private VehicleMapper $vehicles,
		private Jurisdictions $jurisdictions,
		private IDBConnection $db,
		private CostsShown $costs,
		private CostCentreLinks $costCentres,
		private Publisher $activity,
	) {
	}

	/**
	 * Writes one fill-up and a Reading per counter it was given.
	 *
	 * @param array<string, mixed> $fields
	 * @return NextFleetEnergy the row as written, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not log on this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \InvalidArgumentException if a field is not what its column holds
	 */
	public function record(string $userId, string $vehicleUuid, array $fields): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::LOG, $vehicleUuid);
		$once = Once::of(
			$fields,
			$this->energies,
			static fn (Energy $row): bool => $row->getVehicleId() === (int)$vehicle->getId(),
			// The uuid may name somebody else's row, which the reader sees as the timeline shows it.
			fn (Energy $row): array => self::shown($this->costs, $userId, $vehicle, $row),
		);

		// Retried on a deadlock (docs/architecture.md#concurrency).
		$written = $once->run(fn (): array => $this->atomicRetry(function () use ($userId, $vehicle, $fields, $once): array {
			$this->vehicles->holdUnits($vehicle);
			$once->check();
			ShownUnits::check($vehicle, $fields);

			return $this->add($vehicle, $userId, $fields, $once);
		}, $this->db));
		$this->activity->publish($vehicle, Publisher::ENTRY, ['kind' => 'energy', 'entry' => $written['uuid']], $userId);

		return $written;
	}

	/**
	 * What record() writes, for a caller that has reached the vehicle and holds it: an import
	 * writes many under one hold (ImportService).
	 *
	 * @param array<string, mixed> $fields
	 * @param Once<Energy>|null $once the client's uuid for the row, if it sent one
	 * @return NextFleetEnergy the row as written, in its wire form
	 * @throws \InvalidArgumentException if a field is not what its column holds
	 */
	public function add(Vehicle $vehicle, string $userId, array $fields, ?Once $once = null): array {
		$energy = new Energy();
		$once?->stamp($energy);
		$energy->setVehicleId((int)$vehicle->getId());
		$energy->setCreatedBy($userId);
		$this->apply($vehicle, $energy, $fields);
		$this->costCentres->apply($energy, $vehicle, $fields, new: true);
		$written = $this->energies->insert($energy);
		$this->follow($vehicle, $written, $userId, fresh: true);

		// As a retry of it answers (record()).
		return self::shown($this->costs, $userId, $vehicle, $written);
	}

	/**
	 * Rewrites one fill-up in place, and its Readings with it. The request is the whole fill-up:
	 * a field it leaves out is one the driver emptied, but for what a sheet may not show or name:
	 * the hours (OdometerService::entryCounters()), the unit price, the charging place and DC
	 * (unkeep()) and the cost centre (CostCentreLinks::apply()). No audit row - Logbook Mode
	 * covers trips only (docs/architecture.md#logbook-mode).
	 *
	 * @param array<string, mixed> $fields
	 * @param int $expectedUpdatedAt the `updated_at` the client read
	 * @return NextFleetEnergy the row as it now stands, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not edit this fill-up
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if the fill-up has changed since
	 * @throws \InvalidArgumentException if a field is not what its column holds
	 */
	public function update(string $userId, string $vehicleUuid, string $energyUuid, int $expectedUpdatedAt, array $fields): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::LOG, $vehicleUuid);

		// Looked up inside the transaction: a replay starts from the row as stored, not one a
		// rolled-back attempt stamped.
		$edited = $this->atomicRetry(function () use ($userId, $vehicle, $energyUuid, $expectedUpdatedAt, $fields): Energy {
			$this->vehicles->holdUnits($vehicle);
			$energy = $this->energies->findOnVehicle((int)$vehicle->getId(), $energyUuid);
			$this->gate->change($userId, VehicleAccess::EDIT, $vehicle, $energy->getCreatedBy());
			ShownUnits::check($vehicle, $fields);
			$this->apply($vehicle, $energy, $fields);
			$this->costCentres->apply($energy, $vehicle, $fields, new: false);
			$edited = $this->energies->updateChecked($energy, $expectedUpdatedAt);
			$this->follow($vehicle, $edited, $userId);

			return $edited;
		}, $this->db);

		return self::wire($vehicle, $edited);
	}

	/**
	 * Soft-deletes one fill-up and its Readings, and answers with the token the undo is checked
	 * against.
	 *
	 * @return NextFleetEnergy the row as it was left, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not delete this fill-up
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if the fill-up has changed since
	 */
	public function delete(string $userId, string $vehicleUuid, string $energyUuid, int $expectedUpdatedAt): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::LOG, $vehicleUuid);

		$deleted = $this->atomicRetry(function () use ($userId, $vehicle, $energyUuid, $expectedUpdatedAt): Energy {
			$this->vehicles->hold((int)$vehicle->getId());
			$energy = $this->energies->findAnyOnVehicle((int)$vehicle->getId(), $energyUuid);
			$this->gate->change($userId, VehicleAccess::DELETE, $vehicle, $energy->getCreatedBy());

			return $energy->getDeletedAt() !== null ? $energy : $this->remove($vehicle, $userId, $energy, $expectedUpdatedAt);
		}, $this->db);

		return self::wire($vehicle, $deleted);
	}

	/**
	 * What delete() writes, for a caller that has reached the vehicle, holds it and found the
	 * fill-up on it: undoing an import takes back many under one hold.
	 *
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if the fill-up has changed since
	 */
	public function remove(Vehicle $vehicle, string $userId, Energy $energy, int $expectedUpdatedAt): Energy {
		$deleted = $this->energies->softDelete($energy, $expectedUpdatedAt);
		$this->follow($vehicle, $deleted, $userId);

		return $deleted;
	}

	/**
	 * Undo, on the token the delete answered with (TripService::restore()).
	 *
	 * @return NextFleetEnergy the row as it now stands, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not delete this fill-up
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if the fill-up has changed since, or was never deleted
	 */
	public function restore(string $userId, string $vehicleUuid, string $energyUuid, int $expectedUpdatedAt): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::LOG, $vehicleUuid);

		$back = $this->atomicRetry(function () use ($userId, $vehicle, $energyUuid, $expectedUpdatedAt): Energy {
			$this->vehicles->hold((int)$vehicle->getId());
			$energy = $this->energies->findAnyOnVehicle((int)$vehicle->getId(), $energyUuid);
			$this->gate->change($userId, VehicleAccess::DELETE, $vehicle, $energy->getCreatedBy());
			$back = $this->energies->restoreChecked($energy, $expectedUpdatedAt);
			$this->follow($vehicle, $back, $userId);

			return $back;
		}, $this->db);

		return self::wire($vehicle, $back);
	}

	/**
	 * The fill-up's Readings are its author's, whoever wrote this time: the author answers the
	 * questions they raise (OdometerService::reset()). An erased author's pass to the writer.
	 *
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException
	 */
	private function follow(Vehicle $vehicle, Energy $energy, string $userId, bool $fresh = false): void {
		$this->odometer->followEntry(
			$vehicle,
			$energy->getCreatedBy(),
			$userId,
			OdoReading::ENERGY,
			(int)$energy->getId(),
			$energy->getFilledAt(),
			$energy->getFilledAtOff(),
			$energy->getOdo(),
			$energy->getSecondOdo(),
			$energy->getDeletedAt() !== null,
			$fresh,
		);
	}

	/** @return NextFleetEnergy */
	public static function wire(Vehicle $vehicle, Energy $energy): array {
		return $energy->jsonSerialize() + ['flags' => self::flags($vehicle, $energy)];
	}

	/**
	 * The wire form as the reader may see it: the amounts as CostsShown leaves them, the flags of
	 * the row as it is, as the timeline flags it. A priced fill-up is not unpriced to a reader who
	 * may not see its price.
	 *
	 * @return NextFleetEnergy
	 */
	public static function shown(CostsShown $costs, string $userId, Vehicle $vehicle, Energy $energy): array {
		return $costs->amounts($userId, $vehicle, $energy)->jsonSerialize() + ['flags' => self::flags($vehicle, $energy)];
	}

	/**
	 * What the sheet prefills a fill-up with (docs/ui.md#the-entry-sheet-in-detail): the VAT rate
	 * of the vehicle's jurisdiction on the day of the fill-up, and the stations this vehicle has
	 * filled up at, each with the unit price it last charged per energy, null where the reader may
	 * not see that fill-up's cost. Latest first: a driver mostly fills up where they did last time.
	 *
	 * @param array<string, mixed> $fields `at` and `off`: the moment the sheet is on
	 * @return array{vat_rate: ?int, stations: list<array{station: string, energy: string, unit_price: ?int}>}
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not log on this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \InvalidArgumentException if the moment is not one
	 */
	public function prefill(string $userId, string $vehicleUuid, array $fields): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::LOG, $vehicleUuid);
		[$at, $off] = Field::prefillMoment($fields);

		$stations = [];
		foreach ($this->energies->findLatestAtStations((int)$vehicle->getId(), self::STATION_HISTORY) as $energy) {
			$key = $energy->getStation() . "\0" . $energy->getEnergy();
			if (!isset($stations[$key])) {
				$stations[$key] = [
					'station' => (string)$energy->getStation(),
					'energy' => $energy->getEnergy(),
					'unit_price' => $this->costs->amounts($userId, $vehicle, $energy)->getUnitPrice(),
				];
			}
		}

		return [
			'vat_rate' => $this->jurisdictions->vatRateAt($vehicle->getJurisdiction(), $at, $off),
			'stations' => array_values($stations),
		];
	}

	/**
	 * What the fill-up is flagged for: an energy the vehicle does not take
	 * (docs/architecture.md#data-model), no total, which leaves its cost unknown, or more than the
	 * tank or battery on file holds.
	 *
	 * @return list<string>
	 */
	public static function flags(Vehicle $vehicle, Energy $energy): array {
		$flags = [];
		if (!in_array($energy->getEnergy(), $vehicle->getEnergyTypes() ?? [], true)) {
			$flags[] = self::FOREIGN_ENERGY;
		}
		if ($energy->getTotal() === null) {
			$flags[] = self::NO_PRICE;
		}
		// Watt-hours go into the battery and thousandths of a volume into the tank; `amount` says
		// which by `energy` alone. CNG counts its gas unit, which the tank does not. A capacity
		// nobody entered flags nothing.
		$capacity = match (true) {
			$energy->getEnergy() === 'electric' => $vehicle->getBatteryWh(),
			in_array($energy->getEnergy(), Energy::LIQUIDS, true) => $vehicle->getTankMl(),
			default => null,
		};
		if ($capacity !== null && $energy->getAmount() > $capacity) {
			$flags[] = self::OVERFILLED;
		}

		return $flags;
	}

	/**
	 * @param array<string, mixed> $fields
	 * @throws \InvalidArgumentException if a field is not what its column holds
	 */
	private function apply(Vehicle $vehicle, Energy $energy, array $fields): void {
		$was = clone $energy;
		foreach (self::WRITABLE as $column => [$setter, $kind, $limit]) {
			if (self::kept($column, $fields)) {
				continue;
			}
			$value = Field::read($column, $kind, $limit, $fields[$column] ?? null);
			if ($value === null && in_array($column, self::REQUIRED, true)) {
				throw new \InvalidArgumentException($column . ' is a field every fill-up carries');
			}
			$energy->$setter($value);
		}
		foreach (self::SWITCHES as $column => $setter) {
			if (!self::kept($column, $fields)) {
				$energy->$setter(Field::read($column, 'flag', null, $fields[$column] ?? null) ?? false);
			}
		}
		self::unkeep($was, $energy, $fields);
		$energy->setFilledAtTz(Field::momentZone('filled_at_tz', $fields, $energy->getFilledAtTz(), $energy->getFilledAt(), $energy->getFilledAtOff()));

		// A litre, a gallon and a kilowatt-hour are each a thousand of what `amount` counts, so
		// cents over thousandths is tenths of a cent per unit (docs/architecture.md#data-model).
		if ($energy->getUnitPrice() === null && $energy->getTotal() !== null && $energy->getAmount() > 0) {
			$energy->setUnitPrice((int)round($energy->getTotal() * 10000 / $energy->getAmount()));
		}

		[$odo, $secondOdo] = OdometerService::entryCounters($vehicle, $fields, $energy->getSecondOdo());
		$energy->setOdo($odo);
		$energy->setSecondOdo($secondOdo);
	}

	/**
	 * Whether the write leaves a column as stored: one of KEPT that it does not name. A new
	 * fill-up stores none, so it keeps none.
	 *
	 * @param array<string, mixed> $fields
	 */
	private static function kept(string $column, array $fields): bool {
		return in_array($column, self::KEPT, true) && !array_key_exists($column, $fields);
	}

	/**
	 * What a kept column loses with what it belongs to (docs/api.md#writes-and-tokens). The charging
	 * place goes with the energy, and DC with either: the sheet shows each only where it applies. A
	 * unit price derived from the total and the amount goes when either changed, to be derived again.
	 *
	 * @param Energy $was the fill-up before this write
	 * @param array<string, mixed> $fields
	 */
	private static function unkeep(Energy $was, Energy $energy, array $fields): void {
		$sameEnergy = $was->getEnergy() === $energy->getEnergy();
		if (self::kept('location_kind', $fields) && !$sameEnergy) {
			$energy->setLocationKind(null);
		}
		if (self::kept('is_dc', $fields) && (!$sameEnergy || $energy->getLocationKind() !== $was->getLocationKind())) {
			$energy->setIsDc(false);
		}
		$moved = $energy->getTotal() !== null
			&& ($energy->getTotal() !== $was->getTotal() || $energy->getAmount() !== $was->getAmount());
		if (self::kept('unit_price', $fields) && $moved && self::derived($was)) {
			$energy->setUnitPrice(null);
		}
	}

	/**
	 * Whether a stored price is the one its total gives, within what converting the amount and the
	 * price to other units rounds: each to a whole tenth of a cent and a thousandth, so the price
	 * drifts by a few tenths and by its own share of the amount's rounding. A price further off
	 * was typed.
	 */
	private static function derived(Energy $energy): bool {
		$total = $energy->getTotal();
		$amount = $energy->getAmount();
		$price = $energy->getUnitPrice();
		if ($total === null || $price === null || $amount <= 0) {
			return false;
		}
		$exact = $total * 10000 / $amount;

		return abs($price - $exact) <= 3 + $exact / $amount;
	}
}
