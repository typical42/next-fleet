<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service;

use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\EnergyMapper;
use OCA\NextFleet\Db\MaintenanceMapper;
use OCA\NextFleet\Db\OdoReadingMapper;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Db\TripMapper;
use OCA\NextFleet\Db\Vehicle;

/**
 * Whether a vehicle has a value recorded in one of its units, deleted rows included: an undo
 * brings them back in the unit they were written in.
 */
class UnitRows {
	public function __construct(
		private OdoReadingMapper $readings,
		private TripMapper $trips,
		private EnergyMapper $energies,
		private MaintenanceMapper $maintenance,
		private ReminderMapper $reminders,
		private BookingMapper $bookings,
	) {
	}

	/**
	 * Any value on the main counter: a Reading, a trip's counter or distance, an entry's counter,
	 * a reminder's point or interval, a due a maintenance record closed or set, a handover's
	 * counter. A reminder or a handover may come before the first Reading, and a new unit would
	 * silently change what its number means.
	 *
	 * @throws \OCP\DB\Exception
	 */
	public function counter(int $vehicleId): bool {
		return $this->readings->hasMain($vehicleId)
			|| $this->trips->hasCounted($vehicleId)
			|| $this->energies->hasCounted($vehicleId)
			|| $this->maintenance->hasCounted($vehicleId)
			|| $this->reminders->hasCounted($vehicleId)
			|| $this->bookings->hasCounted($vehicleId);
	}

	/**
	 * A fill-up of a liquid. The tank capacity is the vehicle's own, which the caller reads.
	 *
	 * @throws \OCP\DB\Exception
	 */
	public function volume(int $vehicleId): bool {
		return $this->energies->hasLiquid($vehicleId);
	}

	/** @throws \OCP\DB\Exception */
	public function gas(int $vehicleId): bool {
		return $this->energies->hasGas($vehicleId);
	}

	/**
	 * Tells each vehicle which of its units the edit refuses (VehicleService::update()), by the
	 * rules above, in a fixed number of queries for the whole list. The tank counts as on file.
	 *
	 * @param list<Vehicle> $vehicles
	 * @throws \OCP\DB\Exception
	 */
	public function frozen(array $vehicles): void {
		$ids = array_map(static fn (Vehicle $vehicle): int => (int)$vehicle->getId(), $vehicles);
		if ($ids === []) {
			return;
		}
		$energy = $this->energies->measuredAmong($ids);
		$counted = $this->readings->mainAmong($ids)
			+ $this->trips->countedAmong($ids)
			+ $energy['counted']
			+ $this->maintenance->countedAmong($ids)
			+ $this->reminders->countedAmong($ids)
			+ $this->bookings->countedAmong($ids);
		foreach ($vehicles as $vehicle) {
			$id = (int)$vehicle->getId();
			$vehicle->setUnitsFrozen([
				'odo_unit' => isset($counted[$id]),
				'volume_unit' => $vehicle->getTankMl() !== null || isset($energy['liquid'][$id]),
				'gas_unit' => isset($energy['gas'][$id]),
			]);
		}
	}
}
