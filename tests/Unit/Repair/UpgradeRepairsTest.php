<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Repair;

use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\Maintenance;
use OCA\NextFleet\Db\MaintenanceMapper;
use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Db\OdoReadingMapper;
use OCA\NextFleet\Db\Reminder;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Repair\InspectionMonthEnds;
use OCA\NextFleet\Repair\LapsedBookings;
use OCA\NextFleet\Repair\ReadingAuthors;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Reminders\NotificationService;
use OCA\NextFleet\Service\Reminders\ReminderService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * The repair steps of the upgrade to 1.1.0 (docs/admin/data.md): a failure on one vehicle warns
 * and goes on with the next, as a failed step fails the whole upgrade.
 */
class UpgradeRepairsTest extends TestCase {
	public function testANoticeThatFailsWarnsAndTheNextVehicleIsStillDone(): void {
		$bookings = $this->createMock(BookingMapper::class);
		$bookings->method('findVehicleIdsBooked')->willReturn([1, 2]);
		$vehicles = $this->createMock(VehicleMapper::class);
		$vehicles->method('findAnyById')->willReturnCallback(static function (int $id): Vehicle {
			$vehicle = new Vehicle();
			$vehicle->setId($id);

			return $vehicle;
		});
		$pool = $this->createMock(BookingService::class);
		$pool->method('lapse')->willReturn([[new Booking(), true]]);
		$told = [];
		$pool->method('tellLapsed')->willReturnCallback(static function (Vehicle $vehicle) use (&$told): void {
			$told[] = $vehicle->getId();
			if ($vehicle->getId() === 1) {
				throw new \RuntimeException('no mail');
			}
		});
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with('The drivers of vehicle 1 were not told of their cancelled bookings: no mail');
		$output->expects($this->once())->method('info')->with('Cancelled 2 bookings whose driver may no longer book the vehicle');

		(new LapsedBookings($bookings, $vehicles, $pool, $this->createMock(ITimeFactory::class), $this->installed(), $this->createMock(IDBConnection::class)))->run($output);

		$this->assertSame([1, 2], $told);
	}

	public function testAVehicleWhoseReadingsFailWarnsAndTheNextIsStillDone(): void {
		$readings = $this->createMock(OdoReadingMapper::class);
		$readings->method('findVehicleIdsOffAuthor')->willReturn([1, 2]);
		$readings->method('findAnyOffAuthor')->willReturnCallback(static function (int $vehicleId): array {
			if ($vehicleId === 1) {
				throw new \RuntimeException('lock wait timeout');
			}

			return [[new OdoReading(), 'nextfleet-test-carol'], [new OdoReading(), 'erased:abcdefghij0123456789']];
		});
		$readings->expects($this->once())->method('reown')->with($this->anything(), 'nextfleet-test-carol');
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with('The counter readings of vehicle 1 were not given back: lock wait timeout');
		$output->expects($this->once())->method('info')->with('Gave 1 counter readings back to the author of their entry');

		(new ReadingAuthors($readings, $this->createMock(VehicleMapper::class), $this->installed(), $this->createMock(IDBConnection::class)))->run($output);
	}

	/**
	 * The second vehicle's HU/AU moves with the record that counted it, and the notice of the
	 * point that moved is withdrawn after the commit.
	 */
	public function testAVehicleWhoseRemindersFailWarnsAndTheNextIsStillDone(): void {
		$huAu = new Reminder();
		$huAu->setId(7);
		$huAu->setVehicleId(2);
		$huAu->setTemplateKey('hu_au');
		$huAu->setRecurMonths(24);
		$huAu->setDueDate(new \DateTime('2029-02-10'));
		$huAu->setOccurrence(2);
		$huAu->setState(Reminder::PLANNED);
		$reminders = $this->createMock(ReminderMapper::class);
		$reminders->method('findVehicleIdsByTemplates')->willReturn([1, 2]);
		$reminders->method('findAnyByTemplates')->willReturnCallback(static function (int $vehicleId) use ($huAu): array {
			if ($vehicleId === 1) {
				throw new \RuntimeException('lock wait timeout');
			}

			return [$huAu];
		});
		$reminders->expects($this->once())->method('updateChecked')->with($huAu)->willReturnArgument(0);
		$record = new Maintenance();
		$record->setClosedDueDate('2027-02-28');
		$record->setClosedOccurrence(1);
		$record->setNextDueDate('2029-02-10');
		$records = $this->createMock(MaintenanceMapper::class);
		$records->method('findAnyClosing')->willReturn([$record]);
		$records->expects($this->once())->method('writeKept')->with($record);
		$notifications = $this->createMock(NotificationService::class);
		$notifications->method('rearm')->willReturn(['nextfleet-test-carol']);
		$notifications->expects($this->once())->method('withdraw')->with($huAu, 'nextfleet-test-carol');
		$output = $this->createMock(IOutput::class);
		$output->expects($this->once())->method('warning')->with('The HU/AU due dates of vehicle 1 were not moved: lock wait timeout');
		$output->expects($this->once())->method('info')->with('Moved 2 HU/AU due dates to the end of their month');

		(new InspectionMonthEnds($reminders, $records, $this->createMock(VehicleMapper::class), $this->createMock(ReminderService::class), $notifications, $this->installed(), $this->createMock(IDBConnection::class)))->run($output);

		$this->assertSame(['2029-02-28', '2029-02-28'], [$huAu->getDueDate()?->format('Y-m-d'), $record->getNextDueDate()?->format('Y-m-d')]);
	}

	private function installed(): IAppConfig {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturn('1.0.0');

		return $config;
	}
}
