<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Exception\AlreadyCreatedException;
use OCA\NextFleet\Notification\Notifier;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\OutageService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Reminders\OutageNotices;
use OCP\App\IAppManager;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Notification\IManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * A booker learns from their notifications that the vehicle they booked is out of use, once per
 * Outage, read over OCS the way the phone reads them (CONTEXT.md, Outage).
 *
 * It writes to the instance it runs against (docs/development.md#testing), and it needs real
 * accounts.
 */
class OutageNotificationTest extends TestCase {
	use Accounts;
	use FormalGerman;

	private const OWNER = 'nextfleet-test-otn-owner';
	/** A manager, who may set a Status and books like a driver. */
	private const MANAGER = 'nextfleet-test-otn-manager';
	/** A driver by name, reading German. */
	private const BEN = 'nextfleet-test-otn-ben';
	/** A driver by name. */
	private const CLEO = 'nextfleet-test-otn-cleo';
	/** A driver through `CREW` alone. */
	private const DORA = 'nextfleet-test-otn-dora';
	private const CREW = 'nextfleet-test-otn-crew';
	private const LANGUAGES = [self::OWNER => 'en', self::MANAGER => 'en', self::BEN => 'de', self::CLEO => 'en', self::DORA => 'en'];
	private const HOUR = 3600;
	private const DAY = 86400;

	private static string $password;
	private BookingService $bookings;
	private OutageService $outages;
	private VehicleService $vehicles;
	private Vehicle $vehicle;

	public static function setUpBeforeClass(): void {
		self::deleteAccounts(array_keys(self::LANGUAGES));
		Server::get(IGroupManager::class)->get(self::CREW)?->delete();
		self::$password = bin2hex(random_bytes(16));
		$users = Server::get(IUserManager::class);
		$config = Server::get(IConfig::class);
		foreach (self::LANGUAGES as $uid => $language) {
			$users->createUser($uid, self::$password);
			$config->setUserValue($uid, 'core', 'lang', $language);
			// The zone the bookings are made in, so its days are the setter's.
			$config->setUserValue($uid, 'core', 'timezone', 'Etc/GMT-2');
		}
		Server::get(IGroupManager::class)->createGroup(self::CREW);
	}

	public static function tearDownAfterClass(): void {
		Server::get(IGroupManager::class)->get(self::CREW)?->delete();
		self::deleteAccounts(array_keys(self::LANGUAGES));
	}

	protected function setUp(): void {
		// Without the notifications app booted a notification has nowhere to go (ReminderJobTest).
		Server::get(IAppManager::class)->loadApps();
		$this->bookings = Server::get(BookingService::class);
		$this->outages = Server::get(OutageService::class);
		$this->vehicles = Server::get(VehicleService::class);
		$this->forget();
		$dora = Server::get(IUserManager::class)->get(self::DORA);
		$this->assertNotNull($dora);
		Server::get(IGroupManager::class)->get(self::CREW)?->addUser($dora);
		$this->vehicle = $this->vehicle();
	}

	/** Before the accounts go: a deleted account's uid is on none of its rows. */
	protected function tearDown(): void {
		$this->forget();
	}

	/** The rows and the notifications this suite invents, gone for real. */
	private function forget(): void {
		$db = Server::get(IDBConnection::class);
		$people = array_keys(self::LANGUAGES);
		foreach (['fleet_outages' => 'created_by', 'fleet_bookings' => 'created_by', 'fleet_access' => 'created_by', 'fleet_reminder_recipients' => 'user_id', 'fleet_vehicles' => 'user_id'] as $table => $column) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter($people, $qb::PARAM_STR_ARRAY)));
			$qb->executeStatement();
		}
		$manager = Server::get(IManager::class);
		foreach ($people as $uid) {
			$manager->markProcessed($manager->createNotification()->setApp(Application::APP_ID)->setUser($uid));
		}
	}

	/** Once per booker, naming their first affected booking; a start after the day is none. */
	public function testEachAffectedBookerIsToldOnceWithALinkToTheVehicle(): void {
		$this->book(self::BEN, 2);
		$this->book(self::BEN, 3);
		$this->book(self::CLEO, 5);

		$this->set(['expected_back' => self::day(4)]);

		$told = $this->notifications(self::BEN);
		$this->assertSame(
			['Deine Buchung von NF-ON 1 ab ' . self::start(2)->format('d.m.Y') . ', 09:00: Das Fahrzeug ist in der Werkstatt, zurück erwartet am ' . self::start(4)->format('d.m.Y')],
			array_column($told, 'subject'),
		);
		$this->assertStringContainsString('vehicle=' . $this->vehicle->getUuid(), $told[0]['link']);
		$this->assertTold([self::BEN]);
	}

	/** Read with no request to take the language from, as core's notification mail does. */
	public function testAFormalGermanReaderIsToldFormally(): void {
		$booking = $this->book(self::BEN, 2);
		$this->set([], 'defective');
		$stored = Server::get(IManager::class)->createNotification()
			->setApp(Application::APP_ID)->setUser(self::BEN)
			->setObject(OutageNotices::OBJECT, $this->vehicle->getUuid())
			->setSubject(OutageNotices::OBJECT, ['vehicle' => $this->vehicle->getUuid(), 'booking' => $booking['uuid'], 'starts_at' => $booking['starts_at']])
			->setDateTime(new \DateTime());

		$told = Server::get(Notifier::class)->prepare($stored, 'de_DE');

		$this->assertStringStartsWith(self::formalOr('Ihre', 'Deine') . ' Buchung von NF-ON 1 ab ', $told->getParsedSubject());
		$this->assertStringEndsWith(': Das Fahrzeug ist defekt', $told->getParsedSubject());
	}

	/** A request waits for an answer, and its booker plans on it all the same. */
	public function testARequestIsABookingToo(): void {
		$read = $this->vehicles->find(self::OWNER, $this->vehicle->getUuid());
		$this->vehicles->update(self::OWNER, $read->getUuid(), $read->getUpdatedAt(), ['booking_approval' => true]);
		$asked = $this->book(self::CLEO, 2);
		$this->assertSame('requested', $asked['approval']);
		$this->clear();

		$this->set([], 'defective');

		$this->assertTold([self::CLEO]);
	}

	/** A cancelled booking is no plan, and a car taken is with its driver. */
	public function testOnlyABookingStillToBeTakenIsTold(): void {
		$cancelled = $this->book(self::BEN, 2);
		$this->bookings->cancel(self::BEN, $this->vehicle->getUuid(), $cancelled['uuid'], $cancelled['updated_at']);
		$now = time();
		$taken = $this->bookings->book(self::CLEO, $this->vehicle->getUuid(), ['starts_at' => $now, 'starts_at_off' => 120, 'ends_at' => $now + self::HOUR, 'ends_at_off' => 120]);
		$this->bookings->checkOut(self::CLEO, $this->vehicle->getUuid(), $taken['uuid'], ['odo' => 1000, 'at_off' => 120]);

		$this->set([], 'defective');

		$this->assertTold([]);
	}

	public function testAMovedDayTellsOnlyTheNewlyAffected(): void {
		$this->book(self::BEN, 2);
		$this->book(self::CLEO, 5);
		$this->book(self::DORA, 9);
		$set = $this->set(['expected_back' => self::day(3)]);
		$this->clear();

		$this->change($set, ['expected_back' => self::day(6)]);

		$this->assertTold([self::CLEO]);
	}

	public function testADayTakenAwayTellsTheRest(): void {
		$this->book(self::BEN, 2);
		$this->book(self::CLEO, 5);
		$set = $this->set(['expected_back' => self::day(3)]);
		$this->clear();

		$this->change($set, ['expected_back' => null]);

		$this->assertTold([self::CLEO]);
	}

	public function testADayMovedBackAndForthTellsNobodyTwice(): void {
		$this->book(self::BEN, 5);
		$set = $this->set(['expected_back' => self::day(3)]);
		$later = $this->change($set, ['expected_back' => self::day(6)]);
		$this->assertTold([self::BEN]);
		$this->clear();

		$back = $this->change($later, ['expected_back' => self::day(3)]);
		$this->change($back, ['expected_back' => self::day(6)]);

		$this->assertTold([]);
	}

	/** Whoever booked on a day already affected was warned as they did. */
	public function testABookingMadeSinceIsNotNewlyAffected(): void {
		$set = $this->set(['expected_back' => self::day(3)]);
		$this->book(self::BEN, 2);

		$this->change($set, ['expected_back' => self::day(6)]);

		$this->assertTold([]);
	}

	/**
	 * The day passing tells nobody, nor does an edit that leaves the day; the next day named tells
	 * those it reaches.
	 */
	public function testAnOverdueDayTellsNobodyUntilItIsMoved(): void {
		$this->book(self::BEN, 2);
		$set = $this->set(['expected_back' => self::day(1)]);
		$this->assertTold([]);
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('fleet_outages')
			->set('expected_back', $qb->createNamedParameter(self::day(-1)))
			->where($qb->expr()->eq('uuid', $qb->createNamedParameter($set['uuid'])));
		$qb->executeStatement();

		$noted = $this->change($set, ['note' => 'Waiting for a part', 'expected_back' => self::day(-1)]);
		$this->assertTold([]);

		$this->change($noted, ['expected_back' => self::day(3)]);
		$this->assertTold([self::BEN]);
	}

	/** Corrected while it is overdue, the day still says nothing. */
	public function testADayAlreadyPastTellsNobody(): void {
		$this->book(self::BEN, 2);
		$set = $this->set(['expected_back' => self::day(1)]);

		$past = $this->change($set, ['expected_back' => self::day(-1)]);
		$this->change($past, ['expected_back' => self::day(-2)]);

		$this->assertTold([]);
	}

	/** They know the car is out; the switch tells only those it affects for the first time. */
	public function testASwitchTellsNobodyAgain(): void {
		$this->book(self::BEN, 2);
		$this->book(self::CLEO, 5);
		$set = $this->set(['expected_back' => self::day(3)]);
		$this->assertTold([self::BEN]);
		$this->clear();

		$defective = $this->replace($set, 'defective');
		$this->assertTold([self::CLEO]);
		$this->clear();

		$this->replace($defective, 'workshop');
		$this->assertTold([]);
	}

	/** A notice not read yet says what the Status is now. */
	public function testAnUnreadNoticeFollowsTheSwitch(): void {
		$this->book(self::CLEO, 2);
		$this->replace($this->set(), 'defective');

		$subjects = array_column($this->notifications(self::CLEO), 'subject');
		$this->assertCount(1, $subjects);
		$this->assertStringEndsWith(': the vehicle is defective', $subjects[0]);
	}

	public function testNobodyIsToldOfTheStatusTheySetThemselves(): void {
		$this->book(self::MANAGER, 2);
		$this->book(self::BEN, 3);

		$set = $this->set([], by: self::MANAGER);
		$this->assertTold([self::BEN]);
		$this->clear();

		$this->replace($set, 'defective');
		$this->assertTold([self::MANAGER]);
	}

	/** The maker saw the warning, and the driver did not. */
	public function testADriverBookedForSinceIsTold(): void {
		$set = $this->set(['expected_back' => self::day(3)]);

		$this->book(self::OWNER, 5, for: self::CLEO);
		$this->assertTold([]);

		$this->book(self::OWNER, 2, for: self::BEN);
		$this->assertTold([self::BEN]);
		$this->assertSame($set['updated_at'], $this->outages->list(self::OWNER, $this->vehicle->getUuid())[0]['updated_at'], 'a sheet open on the outage still saves');
		$this->clear();

		$this->replace($set, 'defective');
		$this->assertTold([self::CLEO]);
	}

	/** Once per Outage, however the bookings came about. */
	public function testADriverToldAlreadyIsNotToldOfTheNextBooking(): void {
		$this->book(self::BEN, 2);
		$this->set([], 'defective');
		$this->clear();

		$this->book(self::OWNER, 3, for: self::BEN);

		$this->assertTold([]);
	}

	/** The mover saw the warning, and the driver did not. */
	public function testADriverWhoseBookingAnotherMovesIntoTheOutageIsTold(): void {
		$booking = $this->book(self::BEN, 5);
		$this->set(['expected_back' => self::day(3)]);
		$this->assertTold([]);

		$later = $this->move(self::OWNER, $booking, 6);
		$this->assertTold([]);

		$this->move(self::OWNER, $later, 2);
		$this->assertTold([self::BEN]);
	}

	public function testWhoMovesTheirOwnBookingIsNotTold(): void {
		$booking = $this->book(self::BEN, 5);
		$this->set(['expected_back' => self::day(3)]);

		$this->move(self::BEN, $booking, 2);

		$this->assertTold([]);
	}

	/** Affected before the move as after it, they were warned as they booked. */
	public function testAMoveWithinTheOutageTellsNobody(): void {
		$this->set(['expected_back' => self::day(4)]);
		$booking = $this->book(self::BEN, 2);

		$this->move(self::OWNER, $booking, 3);

		$this->assertTold([]);
	}

	/** The setter knows, whoever books for them. */
	public function testWhoSetTheStatusIsNotToldWhenBookedFor(): void {
		$this->set([], 'defective', self::MANAGER);

		$this->book(self::OWNER, 2, for: self::MANAGER);

		$this->assertTold([]);
	}

	/** They were warned as they booked. */
	public function testWhoBooksForThemselvesIsNotTold(): void {
		$this->set([], 'defective');

		$this->book(self::BEN, 2);

		$this->assertTold([]);
	}

	/** The member's bookings are cancelled by a job, so one may still stand. */
	public function testAGroupMemberWhoLostAccessIsNotTold(): void {
		$this->book(self::DORA, 2);
		$this->book(self::BEN, 3);
		$dora = Server::get(IUserManager::class)->get(self::DORA);
		$this->assertNotNull($dora);
		Server::get(IGroupManager::class)->get(self::CREW)?->removeUser($dora);

		$this->set([], 'defective');

		$this->assertTold([self::BEN]);
	}

	/** A backdated stay that is over keeps nobody from their booking. */
	public function testAnOutageThatIsOverTellsNobody(): void {
		$set = $this->set(['started_at' => time() - 2 * self::DAY, 'expected_back' => self::day(1)]);
		$ended = $this->outages->end(self::OWNER, $this->vehicle->getUuid(), $set['uuid'], $set['updated_at'], ['ended_at' => time() - self::DAY, 'ended_at_off' => 120]);
		$this->book(self::BEN, 2);

		$this->change($ended, ['expected_back' => null, 'started_at' => time() - 3 * self::DAY, 'started_at_off' => 120]);

		$this->assertTold([]);
	}

	/** The answer to the first try was lost: the second writes nothing and tells nobody. */
	public function testARetriedCreateTellsNobodyAgain(): void {
		$this->book(self::BEN, 2);
		$fields = ['client_uuid' => '3f0c1b1e-6f0a-4f7e-9a51-0d5a7c1e2b01'];
		$this->set($fields);
		$this->clear();

		try {
			$this->set($fields);
			$this->fail('written twice');
		} catch (AlreadyCreatedException) {
		}

		$this->assertTold([]);
	}

	/** Ready again, the vehicle is there for the booking, and the notice is untrue. */
	public function testANoticeIsGoneOnceTheVehicleIsReady(): void {
		$this->book(self::BEN, 2);
		$set = $this->set();
		$this->assertTold([self::BEN]);

		$this->outages->end(self::OWNER, $this->vehicle->getUuid(), $set['uuid'], $set['updated_at'], ['ended_at_off' => 120]);

		$this->assertTold([]);
	}

	/** Told of each stay, the booker reads the second notice alone. */
	public function testASecondOutageReplacesTheUnreadNoticeOfTheFirst(): void {
		$this->book(self::BEN, 2);
		$first = $this->set();
		$this->outages->end(self::OWNER, $this->vehicle->getUuid(), $first['uuid'], $first['updated_at'], ['ended_at_off' => 120]);

		$this->set([], 'defective');

		$this->assertTold([self::BEN]);
	}

	/** An unread notice of a stay that is over does not come back with the next one. */
	public function testANoticeOfAnEarlierOutageIsNoneOfTheNext(): void {
		$this->book(self::BEN, 5);
		$first = $this->set();
		$this->outages->end(self::OWNER, $this->vehicle->getUuid(), $first['uuid'], $first['updated_at'], ['ended_at_off' => 120]);

		$this->set(['expected_back' => self::day(2)]);

		$this->assertTold([]);
	}

	public function testANoticeIsGoneOnceTheBookingIsCancelled(): void {
		$booking = $this->book(self::BEN, 2);
		$this->set();

		$this->bookings->cancel(self::BEN, $this->vehicle->getUuid(), $booking['uuid'], $booking['updated_at']);

		$this->assertTold([]);
	}

	/** What the notice asks for: the booking is out of the way. */
	public function testANoticeIsGoneOnceTheBookingIsMovedPastTheDay(): void {
		$booking = $this->book(self::BEN, 2);
		$this->set(['expected_back' => self::day(3)]);
		$start = self::start(5)->getTimestamp();

		$this->bookings->change(self::BEN, $this->vehicle->getUuid(), $booking['uuid'], $booking['updated_at'], ['starts_at' => $start, 'starts_at_off' => 120, 'ends_at' => $start + self::HOUR, 'ends_at_off' => 120]);

		$this->assertTold([]);
	}

	/** One notice speaks for all their bookings, so it moves on to the next. */
	public function testTheNoticeNamesTheNextBookingOnceTheFirstIsCancelled(): void {
		$first = $this->book(self::CLEO, 2);
		$this->book(self::CLEO, 3);
		$this->set([], 'defective');

		$this->bookings->cancel(self::CLEO, $this->vehicle->getUuid(), $first['uuid'], $first['updated_at']);

		$subjects = array_column($this->notifications(self::CLEO), 'subject');
		$this->assertCount(1, $subjects);
		$this->assertStringContainsString(self::start(3)->format('M j, Y'), $subjects[0]);
	}

	public function testEachNoticeNamesItsReadersOwnBooking(): void {
		$this->book(self::BEN, 2);
		$this->book(self::CLEO, 3);

		$this->set([], 'defective');

		$this->assertStringContainsString(self::start(3)->format('M j, Y'), $this->notifications(self::CLEO)[0]['subject']);
	}

	/** Dropped, it would not come again should the day move once more. */
	public function testANoticeStaysWhenTheDayMovesBeforeTheBooking(): void {
		$this->book(self::BEN, 5);
		$set = $this->set(['expected_back' => self::day(6)]);

		$this->change($set, ['expected_back' => self::day(3)]);

		$this->assertTold([self::BEN]);
	}

	public function testDeletingTheVehicleTakesTheNoticesBack(): void {
		$this->book(self::BEN, 2);
		$this->set();
		$this->assertSame(1, $this->stored());
		$read = $this->vehicles->find(self::OWNER, $this->vehicle->getUuid());

		$this->vehicles->delete(self::OWNER, $read->getUuid(), $read->getUpdatedAt());

		$this->assertSame(0, $this->stored());
	}

	/** @return array<string, mixed> a booking of three hours from 09:00, that many days ahead */
	private function book(string $uid, int $days, ?string $for = null): array {
		$start = self::start($days)->getTimestamp();

		return $this->bookings->book($uid, $this->vehicle->getUuid(), ['starts_at' => $start, 'starts_at_off' => 120, 'ends_at' => $start + 3 * self::HOUR, 'ends_at_off' => 120, 'user_id' => $for]);
	}

	/**
	 * @param array<string, mixed> $booking
	 * @return array<string, mixed>
	 */
	private function move(string $uid, array $booking, int $days): array {
		$start = self::start($days)->getTimestamp();

		return $this->bookings->change($uid, $this->vehicle->getUuid(), $booking['uuid'], $booking['updated_at'], ['starts_at' => $start, 'starts_at_off' => 120, 'ends_at' => $start + 3 * self::HOUR, 'ends_at_off' => 120]);
	}

	/**
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private function set(array $fields = [], string $status = 'workshop', string $by = self::OWNER): array {
		return $this->outages->set($by, $this->vehicle->getUuid(), $fields + ['status' => $status, 'started_at_off' => 120]);
	}

	/**
	 * @param array<string, mixed> $open
	 * @return array<string, mixed>
	 */
	private function replace(array $open, string $status): array {
		return $this->set(['replaces' => $open['uuid'], 'updated_at' => $open['updated_at']], $status);
	}

	/**
	 * @param array<string, mixed> $outage
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private function change(array $outage, array $fields): array {
		return $this->outages->update(self::OWNER, $this->vehicle->getUuid(), $outage['uuid'], $outage['updated_at'], $fields);
	}

	private static function start(int $days): \DateTimeImmutable {
		return new \DateTimeImmutable(sprintf('today 09:00 %+d days', $days), new \DateTimeZone('+02:00'));
	}

	private static function day(int $days): string {
		return self::start($days)->format('Y-m-d');
	}

	/**
	 * Who reads a notice of the Status, and one each.
	 *
	 * @param list<string> $uids
	 */
	private function assertTold(array $uids): void {
		$told = [];
		foreach (array_keys(self::LANGUAGES) as $uid) {
			array_push($told, ...array_fill(0, count($this->notifications($uid)), $uid));
		}
		sort($uids);
		sort($told);
		$this->assertSame($uids, $told);
	}

	/** Takes every notice of the Status off every list, as somebody who read and closed it does. */
	private function clear(): void {
		$manager = Server::get(IManager::class);
		$manager->markProcessed($manager->createNotification()->setApp(Application::APP_ID)->setObject(OutageNotices::OBJECT, $this->vehicle->getUuid()));
	}

	/** How many notices of the Status the store holds, to anyone. */
	private function stored(): int {
		$manager = Server::get(IManager::class);

		return $manager->getCount($manager->createNotification()->setApp(Application::APP_ID)->setObject(OutageNotices::OBJECT, $this->vehicle->getUuid()));
	}

	/** The owner's car, which hears of no bookings; the grant rows are written directly, so they tell nobody. */
	private function vehicle(): Vehicle {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'NF-ON 1', 'booking_approval' => false, 'booking_notices' => []]);
		foreach ([[self::MANAGER, Access::USER, 'manager'], [self::BEN, Access::USER, 'driver'], [self::CLEO, Access::USER, 'driver'], [self::CREW, Access::GROUP, 'driver']] as [$grantee, $type, $role]) {
			$grant = new Access();
			$grant->setVehicleId((int)$vehicle->getId());
			$grant->setGrantee($grantee);
			$grant->setGranteeType($type);
			$grant->setRole($role);
			$grant->setCreatedBy(self::OWNER);
			Server::get(AccessMapper::class)->insert($grant);
		}

		return $vehicle;
	}

	/**
	 * The user's notices of the Status, prepared in their language by the notifier.
	 *
	 * @return list<array{subject: string, message: string, link: string}>
	 */
	private function notifications(string $uid): array {
		$response = Server::get(IClientService::class)->newClient()->get(
			Endpoints::server() . '/ocs/v2.php/apps/notifications/api/v2/notifications?format=json',
			[
				'auth' => [$uid, self::$password],
				'headers' => ['OCS-APIRequest' => 'true'],
				'nextcloud' => ['allow_local_address' => true],
			],
		);
		$data = json_decode((string)$response->getBody(), true)['ocs']['data'];

		return array_values(array_filter($data, static fn (array $one): bool => $one['app'] === Application::APP_ID && $one['object_type'] === OutageNotices::OBJECT));
	}
}
