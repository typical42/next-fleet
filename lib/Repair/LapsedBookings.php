<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Repair;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Service\Entries\BookingService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Cancels the bookings whose booker lost `log` before 1.1.0, when no write cancelled them
 * (BookingService::lapse(), docs/architecture.md#bookings). Only on the upgrade from before 1.1.0:
 * since then every write that takes `log` cancels them itself. The bookers hear why, as after such
 * a write: the booking ends now, not when they lost the right.
 */
class LapsedBookings implements IRepairStep {
	use TTransactional;

	public function __construct(
		private BookingMapper $bookings,
		private VehicleMapper $vehicles,
		private BookingService $pool,
		private ITimeFactory $time,
		private IAppConfig $config,
		private IDBConnection $db,
	) {
	}

	public function getName(): string {
		return 'Cancel the bookings of drivers who may no longer book the vehicle';
	}

	public function run(IOutput $output): void {
		$installed = $this->config->getValueString(Application::APP_ID, 'installed_version');
		// Empty on a first install, which has no booking.
		if ($installed === '' || version_compare($installed, '1.1.0', '>=')) {
			return;
		}
		$cancelled = 0;
		foreach ($this->bookings->findVehicleIdsBooked($this->time->getTime()) as $vehicleId) {
			try {
				[$vehicle, $lapsed] = $this->atomicRetry(function () use ($vehicleId): array {
					$this->vehicles->hold($vehicleId);
					$vehicle = $this->vehicles->findAnyById($vehicleId);

					return [$vehicle, $this->pool->lapse($vehicle)];
				}, $this->db);
			} catch (DoesNotExistException) {
				// Vehicles are never deleted for good; a booking naming one that is gone holds nothing.
				continue;
			} catch (\Throwable $e) {
				// A failed step fails the upgrade; one vehicle's bookings are not worth that.
				$output->warning('The bookings of vehicle ' . $vehicleId . ' were not checked: ' . $e->getMessage());
				continue;
			}
			$cancelled += count($lapsed);
			try {
				$this->pool->tellLapsed($vehicle, $lapsed, '');
			} catch (\Throwable $e) {
				// The cancels have committed, and a rerun finds them cancelled: only this notice is lost.
				$output->warning('The drivers of vehicle ' . $vehicleId . ' were not told of their cancelled bookings: ' . $e->getMessage());
			}
		}
		if ($cancelled > 0) {
			$output->info('Cancelled ' . $cancelled . ' bookings whose driver may no longer book the vehicle');
		}
	}
}
