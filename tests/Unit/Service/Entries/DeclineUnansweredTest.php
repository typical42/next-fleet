<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Entries;

use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\TripMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCA\NextFleet\Service\Pool\CostCentreLinks;
use OCA\NextFleet\Service\Reminders\BookingNotices;
use OCA\NextFleet\Service\Reminders\Names;
use OCA\NextFleet\Service\Reminders\OutageNotices;
use OCA\NextFleet\Service\Reminders\UserZone;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** The hourly sweep that declines the requests whose end came unanswered (BookingService::declineUnanswered()). */
class DeclineUnansweredTest extends TestCase {
	private const NOW = 1790000000;

	/** One booking that cannot be read holds none of the others up, and the admin's log says so. */
	public function testABookingThatFailsLeavesTheRestToBeDeclined(): void {
		[$broken, $ended] = [self::request('b-1'), self::request('b-2')];
		$bookings = $this->createMock(BookingMapper::class);
		$bookings->method('findWaitingEnded')->willReturn([$broken, $ended]);
		$failure = new \RuntimeException('deadlock');
		$bookings->method('findOnVehicle')->willReturnCallback(static fn (int $vehicleId, string $uuid): Booking => $uuid === 'b-1' ? throw $failure : $ended);
		$bookings->method('updateChecked')->willReturnArgument(0);
		$vehicles = $this->createMock(VehicleMapper::class);
		$vehicles->method('findAnyById')->willReturn(new Vehicle());
		$notices = $this->createMock(BookingNotices::class);
		$notices->expects($this->once())->method('tellAnswered')->with($this->anything(), $ended, '');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with('A booking request was not declined at its end', ['exception' => $failure]);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);

		(new BookingService(
			$bookings,
			$this->createMock(TripMapper::class),
			$this->createMock(VehicleGate::class),
			$vehicles,
			$this->createMock(VehicleAccess::class),
			$this->createMock(IUserManager::class),
			$this->createMock(Names::class),
			$notices,
			$time,
			$this->createMock(UserZone::class),
			$this->createMock(IDBConnection::class),
			$logger,
			$this->createMock(CostCentreLinks::class),
			$this->createMock(Publisher::class),
			$this->createMock(OutageNotices::class),
		))->declineUnanswered();

		$this->assertSame([Booking::CANCELLED, Booking::DECLINED], [$ended->getState(), $ended->getApproval()]);
	}

	private static function request(string $uuid): Booking {
		$booking = new Booking();
		$booking->setUuid($uuid);
		$booking->setVehicleId(7);
		$booking->setState(Booking::BOOKED);
		$booking->setApproval(Booking::REQUESTED);
		$booking->setEndsAt(self::NOW - 60);

		return $booking;
	}
}
