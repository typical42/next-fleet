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
use OCA\NextFleet\Exception\AlreadyCreatedException;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCA\NextFleet\Service\Pool\CostCentreLinks;
use OCA\NextFleet\Service\Reminders\BookingNotices;
use OCA\NextFleet\Service\Reminders\Names;
use OCA\NextFleet\Service\Reminders\OutageNotices;
use OCA\NextFleet\Service\Reminders\UserZone;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IUserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Only a car in service takes a new booking, asked of the car as it stands under the hold. A retry
 * whose first try landed is no new booking: it answers that one (docs/api.md#retried-creates).
 */
class BookInServiceTest extends TestCase {
	private const DRIVER = 'dora';
	private const MANAGER = 'olga';
	private const UUID = '0195e2f1-0000-4000-8000-0000000000aa';
	/** 2026-11-05 15:00 in Berlin. */
	private const AFTERNOON = 1793887200;

	private BookingMapper&MockObject $bookings;

	protected function setUp(): void {
		$this->bookings = $this->createMock(BookingMapper::class);
		$this->bookings->method('findLiveOverlapping')->willReturn([]);
		$this->bookings->method('findCountersAtOut')->willReturn([]);
	}

	/** @return array<string, array{string}> */
	public static function outOfService(): array {
		return ['laid up' => [Vehicle::LAID_UP], 'disposed of' => [Vehicle::DISPOSED]];
	}

	/** Taken out of service after the first try landed and before its retry: the retry gets the booking. */
	#[DataProvider('outOfService')]
	public function testARetryAfterALayUpAnswersTheBookingItsFirstTryWrote(string $lifecycle): void {
		$landed = new Booking();
		$landed->setId(11);
		$landed->setUuid(self::UUID);
		$landed->setVehicleId(7);
		$landed->setUserId(self::DRIVER);
		$landed->setCreatedBy(self::DRIVER);
		$landed->setState(Booking::BOOKED);
		$this->bookings->method('findAnyByUuid')->with(self::UUID)->willReturn($landed);
		$this->bookings->expects($this->never())->method('insert');

		try {
			$this->book(self::DRIVER, self::vehicle($lifecycle), self::vehicle($lifecycle), ['client_uuid' => self::UUID]);
			$this->fail('the retry wrote or refused instead of answering');
		} catch (AlreadyCreatedException $e) {
			$this->assertSame(self::UUID, $e->answer['uuid'] ?? null);
		}
	}

	/** @return array<string, array{string, string, array<string, mixed>}> */
	public static function newBookings(): array {
		return [
			'laid up, retriable' => [Vehicle::LAID_UP, self::DRIVER, ['client_uuid' => self::UUID]],
			'disposed of, retriable' => [Vehicle::DISPOSED, self::DRIVER, ['client_uuid' => self::UUID]],
			'laid up, sent once' => [Vehicle::LAID_UP, self::DRIVER, []],
			'laid up, for a driver' => [Vehicle::LAID_UP, self::MANAGER, ['user_id' => self::DRIVER]],
		];
	}

	/** Taken out of service between the gate's read and the hold: seen, for whomever the booking is. */
	#[DataProvider('newBookings')]
	public function testACarLaidUpBeforeTheHoldTakesNoNewBooking(string $lifecycle, string $caller, array $request): void {
		$this->bookings->method('findAnyByUuid')->willThrowException(new DoesNotExistException(''));
		$this->bookings->expects($this->never())->method('insert');

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('in service');
		$this->book($caller, self::vehicle(Vehicle::ACTIVE), self::vehicle($lifecycle), $request);
	}

	/** @return array<string, array{string, array<string, mixed>, bool}> */
	public static function refusedOtherwiseToo(): array {
		return [
			'a field error' => [self::DRIVER, ['ends_at' => 'tonight'], true],
			'a span over already' => [self::DRIVER, ['starts_at' => self::AFTERNOON - 7200, 'ends_at' => self::AFTERNOON - 3600], true],
			'a driver named by somebody who answers no bookings' => [self::DRIVER, ['user_id' => self::MANAGER], false],
			'a driver named who may not book' => [self::MANAGER, ['user_id' => 'erin'], true],
		];
	}

	/** Out of service before the request came: that is its answer, whatever else is wrong with it. */
	#[DataProvider('refusedOtherwiseToo')]
	public function testALaidUpCarRefusesANewBookingBeforeAnythingElse(string $caller, array $request, bool $approves): void {
		$this->bookings->method('findAnyByUuid')->willThrowException(new DoesNotExistException(''));
		$this->bookings->expects($this->never())->method('insert');

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('in service');
		$this->book($caller, self::vehicle(Vehicle::LAID_UP), self::vehicle(Vehicle::LAID_UP), $request, $approves, ['erin']);
	}

	private static function vehicle(string $lifecycle): Vehicle {
		$vehicle = new Vehicle();
		$vehicle->setId(7);
		$vehicle->setUuid('0195e2f1-0000-4000-8000-000000000001');
		$vehicle->setUserId(self::MANAGER);
		$vehicle->setLifecycle($lifecycle);
		$vehicle->setApprovalRule(Vehicle::APPROVAL_NEVER);
		$vehicle->setMay([VehicleAccess::VIEW, VehicleAccess::LOG]);

		return $vehicle;
	}

	/**
	 * Books with the gate reading `$read` and the hold reading `$held`.
	 *
	 * @param array<string, mixed> $request what the booking sends beside its span, or in its place
	 * @param bool $approves whether the caller answers the vehicle's bookings
	 * @param list<string> $barred who may not book the vehicle
	 */
	private function book(string $caller, Vehicle $read, Vehicle $held, array $request, bool $approves = true, array $barred = []): void {
		$gate = $this->createMock(VehicleGate::class);
		$gate->method('reach')->willReturn($read);
		$vehicles = $this->createMock(VehicleMapper::class);
		$vehicles->method('findAnyById')->willReturn($held);
		$access = $this->createMock(VehicleAccess::class);
		$access->method('may')->willReturnCallback(static fn (string $uid): bool => !in_array($uid, $barred, true));
		$access->method('mayApprove')->willReturn($approves);
		$users = $this->createMock(IUserManager::class);
		$users->method('userExists')->willReturn(true);
		$names = $this->createMock(Names::class);
		$names->method('spelled')->willReturnArgument(1);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::AFTERNOON);

		(new BookingService(
			$this->bookings,
			$this->createMock(TripMapper::class),
			$gate,
			$vehicles,
			$access,
			$users,
			$names,
			$this->createMock(BookingNotices::class),
			$time,
			$this->createMock(UserZone::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(CostCentreLinks::class),
			$this->createMock(Publisher::class),
			$this->createMock(OutageNotices::class),
		))->book($caller, $read->getUuid(), $request + [
			'starts_at' => self::AFTERNOON + 86400,
			'starts_at_off' => 60,
			'ends_at' => self::AFTERNOON + 86400 + 4 * 3600,
			'ends_at_off' => 60,
		]);
	}
}
