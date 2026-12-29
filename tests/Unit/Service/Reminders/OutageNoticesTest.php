<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Reminders;

use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\Outage;
use OCA\NextFleet\Db\OutageMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Reminders\Names;
use OCA\NextFleet\Service\Reminders\OutageNotices;
use OCA\NextFleet\Service\Reminders\UserZone;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * What goes wrong around a status notice, and whose day counts; whom one goes to is
 * tests/Integration/OutageNotificationTest.php.
 */
class OutageNoticesTest extends TestCase {
	/** 2031-03-04, 23:00 UTC. */
	private const NOW = 1930431600;

	/** @var list<Booking> */
	private array $standing = [];
	/** The account whose lookup, or whose notice, fails. */
	private string $broken = '';
	/** The account that no longer sees the vehicle. */
	private string $shut = '';
	/** The vehicle's Status, as a booking made since finds it. */
	private ?Outage $open = null;
	/** @var list<string> */
	private array $sent = [];

	/** A user backend that is down costs that booker's notice, not the write, and they stay untold. */
	public function testAFailedLookupLeavesTheBookerOut(): void {
		$this->standing = [$this->booking(1, 'ann'), $this->booking(2, 'bea')];
		$this->broken = 'ann';
		$outage = $this->outage(null);

		$chosen = $this->notices(errors: 1)->choose(new Vehicle(), $outage, 'owner');

		$this->assertSame([$this->standing[1]], $chosen);
		$this->assertSame([2], $outage->getTold());
	}

	/** An account deleted and not renamed yet: a notice would wait for whoever takes the name next. */
	public function testABookerWithoutAnAccountIsNotTold(): void {
		$this->standing = [$this->booking(1, 'gone')];
		$outage = $this->outage(null);

		$this->assertSame([], $this->notices()->choose(new Vehicle(), $outage, 'owner'));
		$this->assertNull($outage->getTold());
	}

	/**
	 * The notifier would drop these as well, but a booking in `told` keeps its booker from ever
	 * hearing of one that counts.
	 */
	public function testABookingCancelledOrTakenIsNotNoted(): void {
		$this->standing = [$this->booking(1, 'ann'), $this->booking(2, 'bea'), $this->booking(3, 'ann')];
		$this->standing[0]->setState(Booking::CANCELLED);
		$this->standing[1]->setState(Booking::OUT);
		$outage = $this->outage(null);

		$this->assertSame([$this->standing[2]], $this->notices()->choose(new Vehicle(), $outage, 'owner'));
		$this->assertSame([3], $outage->getTold());
	}

	public function testWhoNoLongerSeesTheVehicleIsNotNoted(): void {
		$this->standing = [$this->booking(1, 'ann')];
		$this->shut = 'ann';
		$outage = $this->outage(null);

		$this->assertSame([], $this->notices()->choose(new Vehicle(), $outage, 'owner'));
		$this->assertNull($outage->getTold());
	}

	public function testAnOutageThatIsOverNotesNobody(): void {
		$this->standing = [$this->booking(1, 'ann')];
		$outage = $this->outage(null);
		$outage->setEndedAt(self::NOW);

		$this->assertSame([], $this->notices()->choose(new Vehicle(), $outage, 'owner'));
		$this->assertNull($outage->getTold());
	}

	/** Overdue, the day says nothing any more, so a later booking is affected too. */
	public function testADriverBookedForPastAnOverdueDayIsTold(): void {
		$booking = $this->booking(1, 'ann');
		$this->open = $this->outage('2031-03-03');
		$this->assertSame([$booking], $this->notices()->chooseBookedFor(new Vehicle(), $booking, 'owner'));

		$this->open = $this->outage('2031-03-05');
		$this->assertSame([], $this->notices()->chooseBookedFor(new Vehicle(), $booking, 'owner'));
	}

	/** Past midnight where the setter lives, the day is over, and says nothing about a later booking. */
	public function testTheDayIsOverByTheSettersClock(): void {
		$this->standing = [$this->booking(1, 'ann')];

		$this->assertSame([], $this->notices()->choose(new Vehicle(), $this->outage('2031-03-04'), 'owner'));
		$this->assertSame($this->standing, $this->notices('Europe/Berlin')->choose(new Vehicle(), $this->outage('2031-03-04'), 'owner'));
	}

	public function testANoticeThatFailsHoldsUpNoOther(): void {
		$this->broken = 'ann';

		$this->notices(errors: 1)->tell(new Vehicle(), [$this->booking(1, 'ann'), $this->booking(2, 'bea')]);

		$this->assertSame(['bea'], $this->sent);
	}

	private function booking(int $id, string $booker): Booking {
		$booking = new Booking();
		$booking->setId($id);
		$booking->setUserId($booker);
		$booking->setState(Booking::BOOKED);
		$booking->setStartsAt(self::NOW + 5 * 86400);
		$booking->setEndsAt(self::NOW + 6 * 86400);

		return $booking;
	}

	private function outage(?string $back): Outage {
		$outage = new Outage();
		$outage->setStatus(Outage::WORKSHOP);
		$outage->setExpectedBack($back);

		return $outage;
	}

	private function notices(string $zone = 'UTC', int $errors = 0): OutageNotices {
		$bookings = $this->createMock(BookingMapper::class);
		$bookings->method('findSpanning')->willReturnCallback(fn (): array => $this->standing);
		$bookings->method('findAnyByIds')->willReturn([]);
		$names = $this->createMock(Names::class);
		$names->method('spelled')->willReturnCallback(fn (string $type, string $uid): ?string => match ($uid) {
			$this->broken => throw new \RuntimeException('the directory is down'),
			'gone' => null,
			default => $uid,
		});
		$access = $this->createMock(VehicleAccess::class);
		$access->method('may')->willReturnCallback(fn (string $uid): bool => $uid !== $this->shut);
		$outages = $this->createMock(OutageMapper::class);
		$outages->method('findOpenAmong')->willReturnCallback(fn (): array => $this->open === null ? [] : [0 => $this->open]);
		$zones = $this->createMock(UserZone::class);
		$zones->method('of')->willReturn(new \DateTimeZone($zone));
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturnCallback(function (): INotification {
			$notification = $this->createMock(INotification::class);
			$user = '';
			foreach (['setApp', 'setObject', 'setDateTime', 'setSubject'] as $setter) {
				$notification->method($setter)->willReturnSelf();
			}
			$notification->method('setUser')->willReturnCallback(function (string $uid) use (&$user, $notification): INotification {
				$user = $uid;

				return $notification;
			});
			$notification->method('getUser')->willReturnCallback(static function () use (&$user): string {
				return $user;
			});

			return $notification;
		});
		$manager->method('notify')->willReturnCallback(function (INotification $notification): void {
			if ($notification->getUser() === $this->broken) {
				throw new \RuntimeException('the push server broke');
			}
			$this->sent[] = $notification->getUser();
		});
		$clock = $this->createMock(ITimeFactory::class);
		$clock->method('getTime')->willReturn(self::NOW);
		$clock->method('now')->willReturn(new \DateTimeImmutable('@' . self::NOW));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->exactly($errors))->method('error');

		return new OutageNotices($bookings, $outages, $names, $access, $zones, $manager, $clock, $logger);
	}
}
