<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\BackgroundJob\SystemRowJob;
use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\Audit;
use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Account\GrantService;
use OCA\NextFleet\Service\Account\TransferService;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCP\App\IAppManager;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * Each step of a booking is an Activity Row for everyone who sees the car but the one who took it
 * (CONTEXT.md, Activity Row). The row keeps the span as it was then.
 *
 * It writes to the instance it runs against (docs/development.md#testing), and needs the activity
 * app enabled there.
 */
class BookingActivityTest extends TestCase {
	use Accounts;
	use ActivityRows;

	/** Owns the car, shown as "Anna". */
	private const OWNER = 'nextfleet-test-bact-owner';
	/** Drives it, shown as "Ben". */
	private const BEN = 'nextfleet-test-bact-ben';
	/** Views it. */
	private const CLEO = 'nextfleet-test-bact-cleo';
	/** Manages it, shown as "Dora". */
	private const DORA = 'nextfleet-test-bact-dora';
	/** Sees nothing of it. */
	private const EVE = 'nextfleet-test-bact-eve';
	private const PEOPLE = [self::OWNER, self::BEN, self::CLEO, self::DORA, self::EVE];
	/** Drives it until a case deletes the account. */
	private const GONE = 'nextfleet-test-bact-gone';
	private const HOUR = 3600;

	private static string $password;
	private BookingService $bookings;
	private VehicleService $vehicles;
	/** @var array<string, Access> the grants on the car, by grantee */
	private array $grants = [];
	/** The next full hour a day from now: always to come while a case runs. */
	private int $tomorrow;

	public static function setUpBeforeClass(): void {
		self::deleteAccounts([...self::PEOPLE, self::GONE]);
		self::$password = bin2hex(random_bytes(16));
		$users = \OCP\Server::get(IUserManager::class);
		foreach (self::PEOPLE as $uid) {
			$users->createUser($uid, self::$password);
			\OCP\Server::get(IConfig::class)->setUserValue($uid, 'core', 'lang', 'en');
		}
		foreach ([self::OWNER => 'Anna', self::BEN => 'Ben', self::DORA => 'Dora'] as $uid => $name) {
			$users->get($uid)?->setDisplayName($name);
		}
	}

	public static function tearDownAfterClass(): void {
		self::deleteAccounts(self::PEOPLE);
	}

	protected function setUp(): void {
		$this->assertTrue(\OCP\Server::get(IAppManager::class)->isEnabledForUser('activity'), 'the activity app is off on this server');
		$this->bookings = \OCP\Server::get(BookingService::class);
		$this->vehicles = \OCP\Server::get(VehicleService::class);
		$this->forget();
		$now = time();
		$this->tomorrow = $now + 86400 + self::HOUR - $now % self::HOUR;
	}

	protected function tearDown(): void {
		$this->forget();
		// Its late pass, off the job list.
		self::deleteAccounts([self::GONE]);
	}

	/**
	 * The rows this suite invents, NextFleet's and the Activity app's. By car: an erasure renames
	 * the bookings it ends, and a transfer writes grants and an audit row in no one's name.
	 */
	private function forget(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->select('id')->from('fleet_vehicles')->where($qb->expr()->in('user_id', $qb->createNamedParameter(self::PEOPLE, $qb::PARAM_STR_ARRAY)));
		$ids = array_map('intval', $qb->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
		$tables = ['fleet_access' => 'vehicle_id', 'fleet_bookings' => 'vehicle_id', 'fleet_booking_recipients' => 'vehicle_id',
			'fleet_reminder_recipients' => 'vehicle_id', 'fleet_audit' => 'entity_id', 'fleet_vehicles' => 'id'];
		foreach ($ids === [] ? [] : $tables as $table => $column) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter($ids, $qb::PARAM_INT_ARRAY)));
			if ($table === 'fleet_audit') {
				$qb->andWhere($qb->expr()->eq('entity', $qb->createNamedParameter(Audit::VEHICLE)));
			}
			$qb->executeStatement();
		}
		self::forgetActivityRows(self::PEOPLE);
	}

	/** The row keeps the span it was made for, and reads as who booked which car when. */
	public function testABookingReachesEveryoneWhoSeesTheCarButItsBooker(): void {
		$vehicle = $this->vehicle();

		$booking = $this->bookings->book(self::BEN, $vehicle->getUuid(), $this->span($this->tomorrow, 2));

		$this->assertSame([[Publisher::BOOKED, self::BEN, [self::CLEO, self::DORA, self::OWNER]]], $this->rows());
		$this->assertSame(['actor' => self::BEN] + self::spanOf($booking), $this->parameters());
		$this->assertStringStartsWith('Ben booked NF-BA 100 from ', $this->subjects(self::CLEO)[0]);
	}

	public function testABookingForTheDriverNamesTheDriver(): void {
		$vehicle = $this->vehicle();

		$this->bookings->book(self::DORA, $vehicle->getUuid(), $this->span($this->tomorrow, 2, ['user_id' => self::BEN]));

		$this->assertSame([[Publisher::BOOKED, self::DORA, [self::BEN, self::CLEO, self::OWNER]]], $this->rows());
		$this->assertStringStartsWith('Dora booked NF-BA 100 for Ben from ', $this->subjects(self::BEN)[0]);
	}

	/** A move keeps where the booking was too; a new purpose alone tells nobody anything. */
	public function testAMoveKeepsWhereTheBookingWas(): void {
		$vehicle = $this->vehicle();
		$booking = $this->bookings->book(self::BEN, $vehicle->getUuid(), $this->span($this->tomorrow, 2));
		$reworded = $this->bookings->change(self::BEN, $vehicle->getUuid(), $booking['uuid'], $booking['updated_at'], $this->span($this->tomorrow, 2, ['purpose' => 'Fair']));
		self::forgetActivityRows(self::PEOPLE);

		$moved = $this->bookings->change(self::BEN, $vehicle->getUuid(), $booking['uuid'], $reworded['updated_at'], $this->span($this->tomorrow + self::HOUR, 3));

		$this->assertSame([[Publisher::MOVED, self::BEN, [self::CLEO, self::DORA, self::OWNER]]], $this->rows());
		$this->assertSame(['actor' => self::BEN] + self::spanOf($moved) + [
			'from_starts_at' => $booking['starts_at'],
			'from_starts_at_off' => $booking['starts_at_off'],
			'from_ends_at' => $booking['ends_at'],
			'from_ends_at_off' => $booking['ends_at_off'],
		], $this->parameters());
		$this->assertSame([sprintf(
			'Ben moved their booking of NF-BA 100 from %s – %s to %s – %s',
			self::when($this->tomorrow),
			self::when($this->tomorrow + 2 * self::HOUR),
			self::when($this->tomorrow + self::HOUR),
			self::when($this->tomorrow + 4 * self::HOUR),
		)], $this->subjects(self::CLEO));
	}

	public function testACancel(): void {
		$vehicle = $this->vehicle();
		$booking = $this->bookings->book(self::BEN, $vehicle->getUuid(), $this->span($this->tomorrow, 2));
		self::forgetActivityRows(self::PEOPLE);

		$this->bookings->cancel(self::OWNER, $vehicle->getUuid(), $booking['uuid'], $booking['updated_at']);

		$this->assertSame([[Publisher::CANCELLED, self::OWNER, [self::BEN, self::CLEO, self::DORA]]], $this->rows());
		$this->assertStringStartsWith('Anna cancelled the booking of NF-BA 100 by Ben from ', $this->subjects(self::BEN)[0]);
	}

	/** A request, each answer, and the booker's reply, are a row each. */
	public function testEachAnswerIsARow(): void {
		$vehicle = $this->vehicle(approval: true);
		$asked = $this->bookings->book(self::BEN, $vehicle->getUuid(), $this->span($this->tomorrow, 2));
		$asked = $this->bookings->answer(self::OWNER, $vehicle->getUuid(), $asked['uuid'], $asked['updated_at'], Booking::ASKED, ['comment' => 'Why?']);
		$asked = $this->bookings->change(self::BEN, $vehicle->getUuid(), $asked['uuid'], $asked['updated_at'], $this->span($this->tomorrow + self::HOUR, 2));
		$this->bookings->answer(self::DORA, $vehicle->getUuid(), $asked['uuid'], $asked['updated_at'], Booking::APPROVED, []);
		$declined = $this->bookings->book(self::BEN, $vehicle->getUuid(), $this->span($this->tomorrow + 4 * self::HOUR, 2));
		$this->bookings->answer(self::DORA, $vehicle->getUuid(), $declined['uuid'], $declined['updated_at'], Booking::DECLINED, []);

		$this->assertSame([
			[Publisher::REQUESTED, self::BEN, [self::CLEO, self::DORA, self::OWNER]],
			[Publisher::ASKED, self::OWNER, [self::BEN, self::CLEO, self::DORA]],
			[Publisher::MOVED, self::BEN, [self::CLEO, self::DORA, self::OWNER]],
			[Publisher::APPROVED, self::DORA, [self::BEN, self::CLEO, self::OWNER]],
			[Publisher::REQUESTED, self::BEN, [self::CLEO, self::DORA, self::OWNER]],
			[Publisher::DECLINED, self::DORA, [self::BEN, self::CLEO, self::OWNER]],
		], $this->rows());
		$this->assertSame([
			'Dora declined the booking of NF-BA 100 by Ben from ' . self::when($this->tomorrow + 4 * self::HOUR),
			'Ben asked to book NF-BA 100 from ' . self::when($this->tomorrow + 4 * self::HOUR) . ' to ' . self::when($this->tomorrow + 6 * self::HOUR),
			'Dora approved the booking of NF-BA 100 by Ben from ' . self::when($this->tomorrow + self::HOUR),
			'Ben moved their booking of NF-BA 100 from ' . self::when($this->tomorrow) . ' – ' . self::when($this->tomorrow + 2 * self::HOUR)
				. ' to ' . self::when($this->tomorrow + self::HOUR) . ' – ' . self::when($this->tomorrow + 3 * self::HOUR),
			'Anna asked Ben about the booking of NF-BA 100 from ' . self::when($this->tomorrow),
			'Ben asked to book NF-BA 100 from ' . self::when($this->tomorrow) . ' to ' . self::when($this->tomorrow + 2 * self::HOUR),
		], $this->subjects(self::CLEO));
	}

	/** An approver who moves a request answers it as well. */
	public function testAnApproversMoveApprovesTheRequest(): void {
		$vehicle = $this->vehicle(approval: true);
		$request = $this->bookings->book(self::BEN, $vehicle->getUuid(), $this->span($this->tomorrow, 2));
		self::forgetActivityRows(self::PEOPLE);

		$this->bookings->change(self::DORA, $vehicle->getUuid(), $request['uuid'], $request['updated_at'], $this->span($this->tomorrow + self::HOUR, 2));

		$this->assertSame([
			[Publisher::MOVED, self::DORA, [self::BEN, self::CLEO, self::OWNER]],
			[Publisher::APPROVED, self::DORA, [self::BEN, self::CLEO, self::OWNER]],
		], $this->rows());
	}

	public function testARequestNobodyAnsweredIsDeclinedByNobody(): void {
		$vehicle = $this->vehicle(approval: true);
		$request = $this->bookings->book(self::BEN, $vehicle->getUuid(), $this->span($this->tomorrow, 2));
		$this->pastEnd($vehicle, $request['uuid']);
		self::forgetActivityRows(self::PEOPLE);

		$this->bookings->declineUnanswered();
		self::runSystemRowJobs($vehicle);

		$this->assertSame([[Publisher::UNANSWERED, '', [self::BEN, self::CLEO, self::DORA, self::OWNER]]], $this->rows());
		$this->assertSame(
			['The booking of NF-BA 100 by Ben from ' . self::when((int)$this->parameters()['starts_at']) . ' was declined, as nobody answered it before its end'],
			$this->subjects(self::CLEO),
		);
	}

	/** Nobody answered them: the switch did. */
	public function testTurningApprovalOffApprovesWithNoRow(): void {
		$vehicle = $this->vehicle(approval: true);
		$this->bookings->book(self::BEN, $vehicle->getUuid(), $this->span($this->tomorrow, 2));
		self::forgetActivityRows(self::PEOPLE);
		$read = $this->vehicles->find(self::OWNER, $vehicle->getUuid());

		$this->vehicles->update(self::OWNER, $vehicle->getUuid(), $read->getUpdatedAt(), ['booking_approval' => false]);

		$this->assertSame([], $this->rows());
	}

	/**
	 * The booker no longer sees the car, so they hear of it by their notice only. The owner's revoke
	 * set it off in their own request, and Nextcloud makes a session's user the author of a row with
	 * none: the row waits for a job, so it names nobody, and the owner reads it too.
	 */
	public function testABookingWhoseBookerLostTheCarIsCancelledByNobody(): void {
		$vehicle = $this->vehicle();
		$this->bookings->book(self::BEN, $vehicle->getUuid(), $this->span($this->tomorrow, 2));
		self::forgetActivityRows(self::PEOPLE);
		$session = \OCP\Server::get(IUserSession::class);

		$session->setUser(\OCP\Server::get(IUserManager::class)->get(self::OWNER));
		try {
			\OCP\Server::get(GrantService::class)->revoke(self::OWNER, $vehicle->getUuid(), $this->grants[self::BEN]->getUuid());
		} finally {
			$session->setUser(null);
		}
		$this->assertSame([], $this->lapsed(), 'published in the owner\'s request');
		self::runSystemRowJobs($vehicle);

		$this->assertSame([[Publisher::LAPSED, '', [self::CLEO, self::DORA, self::OWNER]]], $this->lapsed());
		$this->assertSame([self::lapsedText('Ben', $this->tomorrow), 'Anna removed the access of Ben to NF-BA 100'], $this->subjects(self::CLEO));
		foreach (self::activityRows(self::PEOPLE) as $row) {
			if ($row['subject'] === Publisher::LAPSED) {
				$this->assertArrayNotHasKey('actor', $row['parameters']);
			}
		}
	}

	/** In AJAX and webcron mode a request runs one job, so a revoke that ends two bookings queues one. */
	public function testTheBookingsOneRevokeEndsShareAJob(): void {
		$vehicle = $this->vehicle();
		$this->bookings->book(self::BEN, $vehicle->getUuid(), $this->span($this->tomorrow, 2));
		$this->bookings->book(self::BEN, $vehicle->getUuid(), $this->span($this->tomorrow + 4 * self::HOUR, 2));
		self::forgetActivityRows(self::PEOPLE);

		\OCP\Server::get(GrantService::class)->revoke(self::OWNER, $vehicle->getUuid(), $this->grants[self::BEN]->getUuid());

		$queued = [];
		$jobs = \OCP\Server::get(IJobList::class);
		foreach ($jobs->getJobsIterator(SystemRowJob::class, null, 0) as $job) {
			$argument = $job->getArgument();
			if (is_array($argument) && ($argument['vehicle'] ?? null) === (int)$vehicle->getId()) {
				$queued[] = array_column($argument['rows'] ?? [], 0);
			}
		}
		$this->assertSame([[Publisher::LAPSED, Publisher::LAPSED]], $queued);
		self::runSystemRowJobs($vehicle);
		$this->assertCount(2, $this->lapsed());
	}

	/** The rule ended the booking, not the owner: a row by nobody beside the owner's, which Ben reads too. */
	public function testARoleChangeThatEndsABookingCancelsItByNobody(): void {
		$vehicle = $this->vehicle();
		$this->bookings->book(self::BEN, $vehicle->getUuid(), $this->span($this->tomorrow, 2));
		self::forgetActivityRows(self::PEOPLE);

		\OCP\Server::get(GrantService::class)->change(self::OWNER, $vehicle->getUuid(), $this->grants[self::BEN]->getUuid(), ['role' => 'viewer']);
		self::runSystemRowJobs($vehicle);

		$this->assertSame([
			[Publisher::CHANGED, self::OWNER, [self::BEN, self::CLEO, self::DORA]],
			[Publisher::LAPSED, '', [self::BEN, self::CLEO, self::DORA, self::OWNER]],
		], $this->rows());
		$this->assertSame(self::lapsedText('Ben', $this->tomorrow), $this->subjects(self::CLEO)[0] ?? 'no row');
	}

	/**
	 * Anna gives the car to Dora and stays a viewer, which may not book: her booking ends by the
	 * rule. A transfer is no access row.
	 */
	public function testATransferThatEndsTheFormerOwnersBookingCancelsItByNobody(): void {
		$vehicle = $this->vehicle();
		$this->bookings->book(self::OWNER, $vehicle->getUuid(), $this->span($this->tomorrow, 2));
		self::forgetActivityRows(self::PEOPLE);

		\OCP\Server::get(TransferService::class)->transfer($vehicle->getUuid(), self::DORA);
		self::runSystemRowJobs($vehicle);

		$this->assertSame([[Publisher::LAPSED, '', [self::BEN, self::CLEO, self::DORA, self::OWNER]]], $this->rows());
		$this->assertSame([self::lapsedText('Anna', $this->tomorrow)], $this->subjects(self::CLEO));
	}

	/** An erased booker's booking ends by the rule; the row names nobody, the erased person least. */
	public function testAnErasureThatEndsABookingCancelsItByNobody(): void {
		$vehicle = $this->vehicle();
		$users = \OCP\Server::get(IUserManager::class);
		$gone = $users->createUser(self::GONE, self::$password) ?? throw new \LogicException('no account');
		$this->grant($vehicle, self::GONE, 'driver');
		$booking = $this->bookings->book(self::GONE, $vehicle->getUuid(), $this->span($this->tomorrow, 2));
		self::forgetActivityRows(self::PEOPLE);

		$gone->delete();
		self::runSystemRowJobs($vehicle);

		$this->assertSame([[Publisher::LAPSED, '', [self::BEN, self::CLEO, self::DORA, self::OWNER]]], $this->rows());
		foreach (self::activityRows(self::PEOPLE) as $row) {
			$this->assertArrayNotHasKey('actor', $row['parameters']);
		}
		$pseudonym = \OCP\Server::get(BookingMapper::class)->findOnVehicle((int)$vehicle->getId(), $booking['uuid'])->getUserId();
		$this->assertNotSame(self::GONE, $pseudonym);
		$this->assertSame([self::lapsedText($pseudonym, $this->tomorrow)], $this->subjects(self::CLEO));
	}

	public function testTheBookerTakesTheCarAndReturnsIt(): void {
		$vehicle = $this->vehicle();
		$booking = $this->bookings->book(self::BEN, $vehicle->getUuid(), $this->span($this->tomorrow, 2));
		self::forgetActivityRows(self::PEOPLE);

		$this->bookings->checkOut(self::BEN, $vehicle->getUuid(), $booking['uuid'], ['odo' => 1000, 'at_off' => 60]);
		$this->bookings->checkIn(self::BEN, $vehicle->getUuid(), $booking['uuid'], ['odo' => 1100, 'at_off' => 60]);

		$this->assertSame([
			[Publisher::TAKEN, self::BEN, [self::CLEO, self::DORA, self::OWNER]],
			[Publisher::RETURNED, self::BEN, [self::CLEO, self::DORA, self::OWNER]],
		], $this->rows());
		$this->assertSame(['actor' => self::BEN] + self::spanOf($booking), $this->parameters());
		$this->assertSame(['Ben returned NF-BA 100', 'Ben took NF-BA 100'], $this->subjects(self::CLEO));
	}

	public function testTheOwnerHandsTheCarOverForTheDriver(): void {
		$vehicle = $this->vehicle();
		$booking = $this->bookings->book(self::BEN, $vehicle->getUuid(), $this->span($this->tomorrow, 2));
		self::forgetActivityRows(self::PEOPLE);

		$this->bookings->checkOut(self::OWNER, $vehicle->getUuid(), $booking['uuid'], ['odo' => 1000, 'at_off' => 60]);

		$this->assertSame([[Publisher::TAKEN, self::OWNER, [self::BEN, self::CLEO, self::DORA]]], $this->rows());
		$this->assertSame(['Anna handed NF-BA 100 over to Ben'], $this->subjects(self::BEN));
	}

	/** Take it now books and checks out, and is one row: a booking until the check-out, which can still be refused. */
	public function testTakingTheCarNowIsOneRow(): void {
		$vehicle = $this->vehicle();
		$booking = $this->bookings->book(self::BEN, $vehicle->getUuid(), $this->now());
		$this->assertStringStartsWith('Ben booked NF-BA 100 from ', $this->subjects(self::CLEO)[0] ?? 'no row');

		$this->bookings->checkOut(self::BEN, $vehicle->getUuid(), $booking['uuid'], ['odo' => 1000, 'at_off' => $booking['starts_at_off']]);

		$this->assertSame([[Publisher::TAKEN_NOW, self::BEN, [self::CLEO, self::DORA, self::OWNER]]], $this->rows());
		$this->assertStringStartsWith('Ben took NF-BA 100 now, until ', $this->subjects(self::CLEO)[0] ?? 'no row');
	}

	/** The take is not Take it now's: its row still tells the booking, and the take has a row of its own. */
	public function testAManagerHandingOverATakeItNowBookingLeavesItABooking(): void {
		$vehicle = $this->vehicle();
		$booking = $this->bookings->book(self::BEN, $vehicle->getUuid(), $this->now());

		$this->bookings->checkOut(self::DORA, $vehicle->getUuid(), $booking['uuid'], ['odo' => 1000, 'at_off' => $booking['starts_at_off']]);

		$subjects = $this->subjects(self::CLEO);
		sort($subjects);
		$this->assertCount(2, $subjects);
		$this->assertStringStartsWith('Ben booked NF-BA 100 from ', $subjects[0]);
		$this->assertSame('Dora handed NF-BA 100 over to Ben', $subjects[1]);
	}

	/** A check-out refused at first and done later is no longer Take it now's step. */
	public function testTakingTheCarNowLaterIsARowOfItsOwn(): void {
		$vehicle = $this->vehicle();
		$booking = $this->bookings->book(self::BEN, $vehicle->getUuid(), $this->now());
		$db = \OCP\Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->update('fleet_bookings')
			->set('created_at', $qb->createNamedParameter((int)$booking['starts_at'] - 600))
			->set('starts_at', $qb->createNamedParameter((int)$booking['starts_at'] - 600))
			->where($qb->expr()->eq('uuid', $qb->createNamedParameter($booking['uuid'])))
			->executeStatement();

		$this->bookings->checkOut(self::BEN, $vehicle->getUuid(), $booking['uuid'], ['odo' => 1000, 'at_off' => $booking['starts_at_off']]);

		$this->assertSame([[Publisher::TAKEN_NOW, self::BEN, [self::CLEO, self::DORA, self::OWNER]], [Publisher::TAKEN, self::BEN, [self::CLEO, self::DORA, self::OWNER]]], $this->rows());
		$subjects = $this->subjects(self::CLEO);
		sort($subjects);
		$this->assertCount(2, $subjects);
		$this->assertStringStartsWith('Ben booked NF-BA 100 from ', $subjects[0]);
		$this->assertSame('Ben took NF-BA 100', $subjects[1]);
	}

	/** A start moved off now ends Take it now: the early check-out is a take of its own, and nothing else says "took". */
	public function testATakeItNowMovedLaterAndTakenEarlyTellsOneTake(): void {
		$vehicle = $this->vehicle();
		$booking = $this->bookings->book(self::BEN, $vehicle->getUuid(), $this->now());
		$later = ['starts_at' => (int)$booking['starts_at'] + 1200] + $this->now();
		$moved = $this->bookings->change(self::BEN, $vehicle->getUuid(), $booking['uuid'], $booking['updated_at'], $later);

		$this->bookings->checkOut(self::BEN, $vehicle->getUuid(), $moved['uuid'], ['odo' => 1000, 'at_off' => $booking['starts_at_off']]);

		$took = array_filter($this->subjects(self::CLEO), static fn (string $subject): bool => str_starts_with($subject, 'Ben took'));
		$this->assertSame(['Ben took NF-BA 100'], array_values($took));
	}

	/** The row said the booker took it; the manager's handover is news. */
	public function testAManagerHandingOverATakeItNowBookingIsARow(): void {
		$vehicle = $this->vehicle();
		$booking = $this->bookings->book(self::BEN, $vehicle->getUuid(), $this->now());
		self::forgetActivityRows(self::PEOPLE);

		$this->bookings->checkOut(self::DORA, $vehicle->getUuid(), $booking['uuid'], ['odo' => 1000, 'at_off' => $booking['starts_at_off']]);

		$this->assertSame([[Publisher::TAKEN, self::DORA, [self::BEN, self::CLEO, self::OWNER]]], $this->rows());
	}

	/**
	 * Take it now's span: from now for an hour, at noon where the booker is, so it ends on their day.
	 *
	 * @return array<string, int>
	 */
	private function now(): array {
		$now = time();
		$off = intdiv((43200 - $now % 86400 + 86400 + 43200) % 86400 - 43200, 60);

		return ['starts_at' => $now, 'starts_at_off' => $off, 'ends_at' => $now + self::HOUR, 'ends_at_off' => $off];
	}

	/** A car of Anna's that Ben drives, Cleo views and Dora manages, with no row yet. */
	private function vehicle(bool $approval = false): Vehicle {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'NF-BA 100', 'booking_approval' => $approval]);
		$this->grants = [];
		foreach ([self::BEN => 'driver', self::CLEO => 'viewer', self::DORA => 'manager'] as $grantee => $role) {
			$this->grant($vehicle, $grantee, $role);
		}
		self::forgetActivityRows(self::PEOPLE);

		return $vehicle;
	}

	/** A grant as it stands in the table, with no row for it. */
	private function grant(Vehicle $vehicle, string $grantee, string $role): void {
		$grant = new Access();
		$grant->setVehicleId((int)$vehicle->getId());
		$grant->setGrantee($grantee);
		$grant->setGranteeType(Access::USER);
		$grant->setRole($role);
		$grant->setCreatedBy(self::OWNER);
		$this->grants[$grantee] = \OCP\Server::get(AccessMapper::class)->insert($grant);
	}

	/** @return list<array{string, string, list<string>}> */
	private function rows(): array {
		return self::activityEvents(self::PEOPLE);
	}

	/** @return list<array{string, string, list<string>}> the LAPSED events of rows() */
	private function lapsed(): array {
		return array_values(array_filter($this->rows(), static fn (array $row): bool => $row[0] === Publisher::LAPSED));
	}

	/** @return array<string, mixed> the parameters of the last row stored */
	private function parameters(): array {
		$rows = self::activityRows(self::PEOPLE);
		$last = end($rows);
		$this->assertNotFalse($last, 'no row');

		return $last['parameters'];
	}

	/** @return list<string> the reader's stream, newest first */
	private function subjects(string $uid): array {
		return array_column(self::activityStream($uid, self::$password), 'subject');
	}

	/**
	 * @param array<string, mixed> $booking as the service answered it
	 * @return array<string, mixed> what a booking row keeps of it
	 */
	private static function spanOf(array $booking): array {
		return [
			'booking' => $booking['uuid'],
			'starts_at' => $booking['starts_at'],
			'starts_at_off' => $booking['starts_at_off'],
			'ends_at' => $booking['ends_at'],
			'ends_at_off' => $booking['ends_at_off'],
		];
	}

	/**
	 * A time as an English row shows it, where the span's offset puts it: an hour east of UTC.
	 * CLDR's medium date and short time, written out, so the test does not ask the formatter; CLDR
	 * puts a narrow no-break space before AM and PM.
	 */
	private static function when(int $at): string {
		return gmdate('M j, Y, g:i', $at + self::HOUR) . "\u{202F}" . gmdate('A', $at + self::HOUR);
	}

	private static function lapsedText(string $booker, int $start): string {
		return "The booking of NF-BA 100 by $booker from " . self::when($start) . " was cancelled, as $booker could no longer book this vehicle";
	}

	/** Moves the booking to the day that ended a minute ago, which no sheet may book. */
	private function pastEnd(Vehicle $vehicle, string $uuid): void {
		$mapper = \OCP\Server::get(BookingMapper::class);
		$row = $mapper->findOnVehicle((int)$vehicle->getId(), $uuid);
		$row->setStartsAt(time() - 86400);
		$row->setEndsAt(time() - 60);
		$mapper->updateChecked($row, $row->getUpdatedAt());
	}

	/**
	 * @param array<string, mixed> $more
	 * @return array<string, mixed>
	 */
	private function span(int $from, int $hours, array $more = []): array {
		return ['starts_at' => $from, 'starts_at_off' => 60, 'ends_at' => $from + $hours * self::HOUR, 'ends_at_off' => 60] + $more;
	}
}
