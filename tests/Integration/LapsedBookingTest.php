<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\BackgroundJob\ForgetMemberJob;
use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\Audit;
use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Repair\LapsedBookings;
use OCA\NextFleet\Service\Account\ErasureService;
use OCA\NextFleet\Service\Account\GrantService;
use OCA\NextFleet\Service\Account\PreferencesService;
use OCA\NextFleet\Service\Account\TransferService;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCP\App\IAppManager;
use OCP\BackgroundJob\IJobList;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Notification\IManager;
use PHPUnit\Framework\TestCase;

/**
 * A booking stands on its booker's `log` (docs/architecture.md#bookings): every write that takes
 * `log` from a person cancels their bookings on the vehicle that are not yet taken, tells them
 * why, and leaves a car that is out with them. Whoever keeps `log` another way keeps them.
 *
 * It writes to the instance it runs against (docs/development.md#testing), and it needs real
 * accounts.
 */
class LapsedBookingTest extends TestCase {
	use Accounts;
	use Installed;

	private const OWNER = 'nextfleet-test-lapse-owner';
	/** A driver by a grant of their own, reading German. */
	private const BEN = 'nextfleet-test-lapse-ben';
	/** A driver by a grant of their own and through `CREW`. */
	private const CLEO = 'nextfleet-test-lapse-cleo';
	/** A driver only through `CREW`. */
	private const DORA = 'nextfleet-test-lapse-dora';
	/** A driver by a grant of their own whose account is gone: no account is ever made for it. */
	private const GONE = 'nextfleet-test-lapse-gone';
	private const CREW = 'nextfleet-test-lapse-crew';
	private const LANGUAGES = [self::OWNER => 'en', self::BEN => 'de', self::CLEO => 'en', self::DORA => 'en'];
	private const HOUR = 3600;
	private const PLATE = 'NF-LA 100';
	/** The one notice a booker of this suite gets, in English. */
	private const LAPSED = '/^Your booking of NF-LA 100 on .+ at .+ was cancelled, as you may no longer book this vehicle$/';
	/** Why a booking of somebody who may no longer book is neither moved nor taken. */
	private const LAPSED_REFUSAL = 'the booker may no longer book this vehicle, so the booking is only cancelled';

	private static string $password;
	private BookingService $bookings;
	private GrantService $grants;
	/** @var array<string, string> the uuid of each grant scene() wrote, by `grantee/type` */
	private array $granted = [];
	/** @var array<string, array<string, mixed>> each booking scene() made, by its name */
	private array $made = [];

	public static function setUpBeforeClass(): void {
		self::deleteAccounts(array_keys(self::LANGUAGES));
		\OCP\Server::get(IGroupManager::class)->get(self::CREW)?->delete();
		self::$password = bin2hex(random_bytes(16));
		$users = \OCP\Server::get(IUserManager::class);
		$config = \OCP\Server::get(IConfig::class);
		foreach (self::LANGUAGES as $uid => $language) {
			$users->createUser($uid, self::$password);
			$config->setUserValue($uid, 'core', 'lang', $language);
		}
	}

	public static function tearDownAfterClass(): void {
		\OCP\Server::get(IGroupManager::class)->get(self::CREW)?->delete();
		self::deleteAccounts(array_keys(self::LANGUAGES));
	}

	protected function setUp(): void {
		// Without the notifications app booted a notification has nowhere to go (ReminderJobTest).
		\OCP\Server::get(IAppManager::class)->loadApps();
		$this->bookings = \OCP\Server::get(BookingService::class);
		$this->grants = \OCP\Server::get(GrantService::class);
		$this->forget();
		$groups = \OCP\Server::get(IGroupManager::class);
		$crew = $groups->get(self::CREW) ?? $groups->createGroup(self::CREW);
		foreach ([self::CLEO, self::DORA] as $uid) {
			$user = \OCP\Server::get(IUserManager::class)->get($uid);
			if ($crew !== null && $user !== null) {
				$crew->addUser($user);
			}
		}
	}

	protected function tearDown(): void {
		$this->forget();
	}

	/** Every row this suite writes, gone for real, by the vehicles it made and the uids it invents. */
	private function forget(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		$people = [...array_keys(self::LANGUAGES), self::GONE];
		$qb = $db->getQueryBuilder();
		$qb->select('id')->from('fleet_vehicles')->where($qb->expr()->eq('plate', $qb->createNamedParameter(self::PLATE)));
		$result = $qb->executeQuery();
		$ids = array_map('intval', $result->fetchAll(\PDO::FETCH_COLUMN));
		$result->closeCursor();
		if ($ids !== []) {
			foreach (['fleet_bookings', 'fleet_access', 'fleet_booking_recipients', 'fleet_reminder_recipients'] as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->in('vehicle_id', $qb->createNamedParameter($ids, $qb::PARAM_INT_ARRAY)));
				$qb->executeStatement();
			}
			$qb = $db->getQueryBuilder();
			$qb->delete('fleet_audit')->where($qb->expr()->eq('entity', $qb->createNamedParameter(Audit::VEHICLE)))
				->andWhere($qb->expr()->in('entity_id', $qb->createNamedParameter($ids, $qb::PARAM_INT_ARRAY)));
			$qb->executeStatement();
			$qb = $db->getQueryBuilder();
			$qb->delete('fleet_vehicles')->where($qb->expr()->in('id', $qb->createNamedParameter($ids, $qb::PARAM_INT_ARRAY)));
			$qb->executeStatement();
		}
		\OCP\Server::get(IConfig::class)->deleteUserValue(self::OWNER, Application::APP_ID, Vehicle::OWNER_APPROVAL);
		$manager = \OCP\Server::get(IManager::class);
		foreach ($people as $uid) {
			$manager->markProcessed($manager->createNotification()->setApp(Application::APP_ID)->setUser($uid));
		}
		// What removing a member from the group queued (GroupMemberRemovedListener); this suite runs it itself.
		\OCP\Server::get(IJobList::class)->remove(ForgetMemberJob::class, null);
		$this->granted = [];
		$this->made = [];
	}

	/** A revoke takes `log` from the driver it names, and from nobody who holds it another way. */
	public function testARevokeCancelsTheBookingsOfWhomItTakesLogFrom(): void {
		$vehicle = $this->scene();

		$this->grants->revoke(self::OWNER, $vehicle->getUuid(), $this->granted[self::BEN . '/user']);
		$this->grants->revoke(self::OWNER, $vehicle->getUuid(), $this->granted[self::CLEO . '/user']);

		$this->assertStates(['ben' => Booking::CANCELLED, 'ben out' => Booking::OUT, 'cleo' => Booking::BOOKED, 'dora' => Booking::BOOKED]);
		$this->assertSame(['Deine Buchung von ' . self::PLATE . ' am ' . self::nine()->format('d.m.Y') . ' um 09:00 wurde storniert, da du dieses Fahrzeug nicht mehr buchen darfst'], $this->subjects(self::BEN));
		$this->assertSame([], $this->subjects(self::CLEO));
	}

	/** Granting again as a viewer changes the role in place (GrantService::grant()), and takes `log` as a revoke does. */
	public function testGrantingAgainWithoutLogCancelsAsARevokeDoes(): void {
		$vehicle = $this->scene();

		$this->grants->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => self::BEN, 'grantee_type' => Access::USER, 'role' => 'viewer']);
		$this->grants->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => self::CLEO, 'grantee_type' => Access::USER, 'role' => 'viewer']);

		$this->assertStates(['ben' => Booking::CANCELLED, 'ben out' => Booking::OUT, 'cleo' => Booking::BOOKED, 'dora' => Booking::BOOKED]);
		$this->assertCount(1, $this->subjects(self::BEN));
	}

	/** A manager made a driver keeps `log`, and keeps the bookings. */
	public function testAChangeToViewerCancelsAndOneThatKeepsLogDoesNot(): void {
		$vehicle = $this->scene();

		$this->grants->change(self::OWNER, $vehicle->getUuid(), $this->granted[self::BEN . '/user'], ['role' => 'viewer']);
		$this->grants->change(self::OWNER, $vehicle->getUuid(), $this->granted[self::CREW . '/group'], ['role' => 'manager']);

		$this->assertStates(['ben' => Booking::CANCELLED, 'ben out' => Booking::OUT, 'cleo' => Booking::BOOKED, 'dora' => Booking::BOOKED]);
		$this->assertCount(1, $this->subjects(self::BEN));
	}

	/** Whoever leaves hears which bookings went with it, as anybody who loses `log` does. */
	public function testLeavingCancelsTheLeaversBookingsAndTellsThemWhy(): void {
		$vehicle = $this->scene();

		$this->grants->leave(self::BEN, $vehicle->getUuid());
		$this->grants->leave(self::CLEO, $vehicle->getUuid());

		$this->assertStates(['ben' => Booking::CANCELLED, 'ben out' => Booking::OUT, 'cleo' => Booking::BOOKED, 'dora' => Booking::BOOKED]);
		$this->assertSame(['Deine Buchung von ' . self::PLATE . ' am ' . self::nine()->format('d.m.Y') . ' um 09:00 wurde storniert, da du dieses Fahrzeug nicht mehr buchen darfst'], $this->subjects(self::BEN));
		$this->assertSame([], $this->subjects(self::CLEO));
	}

	/** A member out of the group keeps only what another grant gives them. */
	public function testAMemberOutOfTheGroupLosesTheBookingsTheGroupGave(): void {
		$vehicle = $this->scene();
		$crew = \OCP\Server::get(IGroupManager::class)->get(self::CREW);
		$this->assertNotNull($crew);
		foreach ([self::CLEO, self::DORA] as $uid) {
			$user = \OCP\Server::get(IUserManager::class)->get($uid);
			$this->assertNotNull($user);
			$crew->removeUser($user);
			$this->grants->forgetMember(self::CREW, $uid, time());
		}

		$this->assertStates(['ben' => Booking::BOOKED, 'ben out' => Booking::OUT, 'cleo' => Booking::BOOKED, 'dora' => Booking::CANCELLED]);
		$this->assertMatchesRegularExpression(self::LAPSED, implode("\n", $this->subjects(self::DORA)));
		$this->assertSame([], $this->subjects(self::CLEO));
		$this->assertStringNotContainsString('vehicle=', $this->notifications(self::DORA)[0]['link']);
	}

	/** A deleted group's grants are revoked (GrantService::forgetGroup()), and its members' bookings with them. */
	public function testADeletedGroupCancelsItsMembersBookings(): void {
		$vehicle = $this->scene();

		\OCP\Server::get(IGroupManager::class)->get(self::CREW)?->delete();
		$this->grants->forgetGroup(self::CREW);

		$this->assertStates(['ben' => Booking::BOOKED, 'ben out' => Booking::OUT, 'cleo' => Booking::BOOKED, 'dora' => Booking::CANCELLED]);
		$this->assertMatchesRegularExpression(self::LAPSED, implode("\n", $this->subjects(self::DORA)));
		$this->assertSame([], $this->subjects(self::CLEO));
	}

	/**
	 * The former owner keeps a viewer grant (TransferService::transfer()): their bookings end, a car
	 * out with them stays out. The list hears of the cancel by its rule: the admin acted, not the owner.
	 */
	public function testATransferCancelsTheFormerOwnersBookings(): void {
		$vehicle = $this->scene(self::OWNER);

		\OCP\Server::get(TransferService::class)->transfer($vehicle->getUuid(), self::CLEO);

		$this->assertStates(['owner' => Booking::CANCELLED, 'owner out' => Booking::OUT, 'ben' => Booking::BOOKED, 'cleo' => Booking::BOOKED]);
		$this->assertMatchesRegularExpression(self::LAPSED, implode("\n", $this->subjects(self::OWNER)));
		$this->assertSame(['The booking of ' . self::PLATE . ' by ' . self::OWNER . ' was cancelled'], $this->cancels(self::CLEO));
	}

	/**
	 * An erased booker's bookings end with the erasure, under their pseudonym; nobody is left to
	 * tell, so the list alone hears of it.
	 */
	public function testAnErasureCancelsTheErasedBookersBookings(): void {
		$vehicle = $this->scene(self::GONE);

		\OCP\Server::get(ErasureService::class)->erase(self::GONE);

		$this->assertStates(['gone' => Booking::CANCELLED, 'gone out' => Booking::OUT, 'ben' => Booking::BOOKED]);
		$this->assertStringStartsWith(ErasureService::PREFIX, $this->state('gone')->getUserId());
		$this->assertMatchesRegularExpression('/^The booking of ' . self::PLATE . ' by erased:\w+ was cancelled$/', implode("\n", $this->cancels(self::OWNER)));
	}

	/** A request whose booker lost `log` before 1.1.0 cancelled it is not approved; a decline still goes. */
	public function testARequestWhoseBookerMayNoLongerBookIsNotApproved(): void {
		$vehicle = $this->scene(null, true);
		$this->demote(self::BEN, $vehicle);
		$request = $this->made['ben'];

		$this->assertSame(['cancel', 'decline'], $this->offered($vehicle, 'ben'));
		$this->assertSame(['edit', 'cancel', 'approve', 'ask', 'decline'], $this->offered($vehicle, 'cleo'));
		try {
			$this->bookings->answer(self::OWNER, $vehicle->getUuid(), $request['uuid'], $request['updated_at'], Booking::APPROVED, []);
			$this->fail('approved a request whose booker may not book');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('the booker may no longer book this vehicle', $e->getMessage());
		}
		// A question asked back waits for a booker who could not answer it.
		try {
			$this->bookings->answer(self::OWNER, $vehicle->getUuid(), $request['uuid'], $request['updated_at'], Booking::ASKED, ['comment' => 'Why?']);
			$this->fail('asked back a booker who may not book');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame(self::LAPSED_REFUSAL, $e->getMessage());
		}
		$declined = $this->bookings->answer(self::OWNER, $vehicle->getUuid(), $request['uuid'], $request['updated_at'], Booking::DECLINED, []);

		$this->assertSame(Booking::CANCELLED, $declined['state']);
	}

	/**
	 * Approval turned off approves what waits, but not a request whose booker may no longer book:
	 * that one is cancelled, as lapse() cancels every other, and its booker hears why.
	 *
	 * @dataProvider approvalOff
	 */
	public function testApprovalTurnedOffCancelsARequestWhoseBookerMayNoLongerBook(string $how): void {
		$preferences = \OCP\Server::get(PreferencesService::class);
		$vehicles = \OCP\Server::get(VehicleService::class);
		$preferences->write(self::OWNER, ['booking_approval' => true]);
		$vehicle = $this->scene(null, true);
		if ($how !== 'the vehicle') {
			$vehicle = $vehicles->update(self::OWNER, $vehicle->getUuid(), $vehicle->getUpdatedAt(), ['booking_approval_rule' => Vehicle::APPROVAL_DEFAULT]);
		}
		$this->demote(self::BEN, $vehicle);

		match ($how) {
			'the vehicle' => $vehicles->update(self::OWNER, $vehicle->getUuid(), $vehicle->getUpdatedAt(), ['booking_approval_rule' => Vehicle::APPROVAL_NEVER]),
			'the default' => $preferences->write(self::OWNER, ['booking_approval' => false]),
			'a restore' => (function () use ($vehicles, $preferences, $vehicle): void {
				$trashed = $vehicles->delete(self::OWNER, $vehicle->getUuid(), $vehicle->getUpdatedAt());
				$preferences->write(self::OWNER, ['booking_approval' => false]);
				$vehicles->restore(self::OWNER, $vehicle->getUuid(), $trashed->getUpdatedAt());
			})(),
		};

		$this->assertSame(
			['ben' => Booking::REQUESTED, 'cleo' => Booking::APPROVED, 'dora' => Booking::APPROVED],
			array_map(fn (string $name): ?string => $this->state($name)->getApproval(), ['ben' => 'ben', 'cleo' => 'cleo', 'dora' => 'dora']),
		);
		$this->assertStates(['ben' => Booking::CANCELLED, 'cleo' => Booking::BOOKED, 'dora' => Booking::BOOKED]);
		$this->assertSame(['Deine Buchung von ' . self::PLATE . ' am ' . self::nine()->format('d.m.Y') . ' um 09:00 wurde storniert, da du dieses Fahrzeug nicht mehr buchen darfst'], $this->subjects(self::BEN));
	}

	/**
	 * Every edit of a vehicle that asks for no approval approves what waits on it
	 * (VehicleService::update()). With nothing waiting it stops nothing, and cancels no booking
	 * that stands, also one whose booker may no longer book.
	 */
	public function testAnEditWithApprovalOffCancelsNoBookingThatStands(): void {
		$vehicle = $this->scene();
		$this->demote(self::BEN, $vehicle);

		\OCP\Server::get(VehicleService::class)->update(self::OWNER, $vehicle->getUuid(), $vehicle->getUpdatedAt(), ['model' => 'Caddy']);

		$this->assertStates(['ben' => Booking::BOOKED, 'cleo' => Booking::BOOKED, 'dora' => Booking::BOOKED]);
		$this->assertSame([], $this->subjects(self::BEN));
	}

	/** @return iterable<string, array{string}> each way bookings stop waiting for an answer */
	public static function approvalOff(): iterable {
		yield 'the vehicle stops asking' => ['the vehicle'];
		yield 'the owner\'s default stops asking' => ['the default'];
		yield 'a vehicle comes back under a default that stopped asking' => ['a restore'];
	}

	/** An approver moving a request asks the booker's `log` as an approval does. */
	public function testARequestWhoseBookerMayNoLongerBookIsNotMoved(): void {
		$vehicle = $this->scene(null, true);
		$this->demote(self::BEN, $vehicle);
		$request = $this->made['ben'];

		try {
			$this->bookings->change(self::OWNER, $vehicle->getUuid(), $request['uuid'], $request['updated_at'], self::at(10));
			$this->fail('moved, and so approved, a request whose booker may not book');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame(self::LAPSED_REFUSAL, $e->getMessage());
		}

		$this->assertSame(Booking::REQUESTED, $this->state('ben')->getApproval());
	}

	/** A booking whose booker may no longer book is cancelled, never moved or taken. */
	public function testABookingWhoseBookerMayNoLongerBookIsNeitherMovedNorTaken(): void {
		$vehicle = $this->scene();
		$this->bookings->checkIn(self::OWNER, $vehicle->getUuid(), $this->made['ben out']['uuid'], ['odo' => 1010, 'at_off' => 120]);
		$this->demote(self::BEN, $vehicle);
		$booking = $this->made['ben'];

		$this->assertSame(['cancel'], $this->offered($vehicle, 'ben'));
		$this->assertSame(['edit', 'cancel', 'check_out'], $this->offered($vehicle, 'cleo'));
		foreach ([
			'moved' => fn () => $this->bookings->change(self::OWNER, $vehicle->getUuid(), $booking['uuid'], $booking['updated_at'], self::at(10)),
			'taken' => fn () => $this->bookings->checkOut(self::OWNER, $vehicle->getUuid(), $booking['uuid'], ['odo' => 1010, 'at_off' => 120]),
		] as $what => $write) {
			try {
				$write();
				$this->fail($what . ' a booking whose booker may not book');
			} catch (\InvalidArgumentException $e) {
				$this->assertSame(self::LAPSED_REFUSAL, $e->getMessage(), $what);
			}
		}
		$cancelled = $this->bookings->cancel(self::OWNER, $vehicle->getUuid(), $booking['uuid'], $booking['updated_at']);

		$this->assertSame(Booking::CANCELLED, $cancelled['state']);
	}

	/**
	 * The upgrade from before 1.1.0 cancels what a write before it left, as lapse() would have, and
	 * tells the booker why. Once: an upgrade from 1.1.0 on runs nothing, and a second run finds
	 * nothing left. A request goes as a booking does.
	 *
	 * @dataProvider withAndWithoutApproval
	 */
	public function testTheUpgradeCancelsTheBookingsOfWhomAnEarlierWriteTookLogFrom(bool $approval): void {
		$vehicle = $this->scene(null, $approval);
		$this->demote(self::BEN, $vehicle);
		$repair = \OCP\Server::get(LapsedBookings::class);

		$this->asInstalled('1.1.0', fn () => $repair->run($this->createMock(IOutput::class)));
		$this->assertSame(Booking::BOOKED, $this->state('ben')->getState(), 'installed already: nothing runs');

		$output = $this->createMock(IOutput::class);
		// The step sweeps the whole instance, so the count may hold other suites' leftovers.
		$output->expects($this->once())->method('info')->with($this->matchesRegularExpression('/^Cancelled \d+ bookings whose driver may no longer book the vehicle$/'));
		$this->asInstalled('1.0.0', fn () => $repair->run($output));
		$again = $this->createMock(IOutput::class);
		$again->expects($this->never())->method('info');
		$this->asInstalled('1.0.0', fn () => $repair->run($again));

		$this->assertStates(['ben' => Booking::CANCELLED, 'cleo' => Booking::BOOKED, 'dora' => Booking::BOOKED] + ($approval ? [] : ['ben out' => Booking::OUT]));
		$this->assertSame(['Deine Buchung von ' . self::PLATE . ' am ' . self::nine()->format('d.m.Y') . ' um 09:00 wurde storniert, da du dieses Fahrzeug nicht mehr buchen darfst'], $this->subjects(self::BEN));
		// The list hears of a cancel only where it heard of the booking: a request it never did.
		$this->assertSame($approval ? [] : ['The booking of ' . self::PLATE . ' by ' . self::BEN . ' was cancelled'], $this->cancels(self::OWNER));
	}

	/** @return iterable<string, array{bool}> */
	public static function withAndWithoutApproval(): iterable {
		yield 'a booking' => [false];
		yield 'a request' => [true];
	}

	/** What 1.0.0 left, or what stands until the ForgetMemberJob runs: no `log`, and nothing lapsed. */
	private function demote(string $uid, Vehicle $vehicle): void {
		$mapper = \OCP\Server::get(AccessMapper::class);
		$grant = $mapper->findOnVehicle((int)$vehicle->getId(), $this->granted[$uid . '/user']);
		$grant->setRole('viewer');
		$mapper->updateChecked($grant, $grant->getUpdatedAt());
	}

	/**
	 * The owner's car with its people, and their bookings tomorrow at +02:00: Ben's at 09:00, Cleo's
	 * at 11:00, Dora's at 13:00, and `$own`'s at 15:00 (the owner) or 17:00 (the one gone), as well as
	 * a car out with `$own` now. Without `$own`, Ben has the car out. The list hears every cancel.
	 *
	 * @param bool $approval whether the bookings wait for an answer: then nobody has the car out
	 */
	private function scene(?string $own = null, bool $approval = false): Vehicle {
		$vehicle = \OCP\Server::get(VehicleService::class)->create(self::OWNER, ['plate' => self::PLATE, 'booking_approval' => $approval, 'booking_notices' => [Vehicle::NOTICE_BOOKED, Vehicle::NOTICE_CANCELLED]]);
		foreach ([[self::BEN, Access::USER], [self::CLEO, Access::USER], [self::CREW, Access::GROUP], [self::GONE, Access::USER]] as [$grantee, $type]) {
			$grant = new Access();
			$grant->setVehicleId((int)$vehicle->getId());
			$grant->setGrantee($grantee);
			$grant->setGranteeType($type);
			$grant->setRole('driver');
			$grant->setCreatedBy(self::OWNER);
			$this->granted[$grantee . '/' . $type] = \OCP\Server::get(AccessMapper::class)->insert($grant)->getUuid();
		}
		$uuid = $vehicle->getUuid();
		foreach (['ben' => [self::BEN, 9], 'cleo' => [self::CLEO, 11], 'dora' => [self::DORA, 13], 'owner' => [self::OWNER, 15], 'gone' => [self::GONE, 17]] as $name => [$uid, $hour]) {
			if (in_array($uid, [self::OWNER, self::GONE], true) && $uid !== $own) {
				continue;
			}
			$this->made[$name] = $this->bookings->book($uid, $uuid, self::at($hour));
		}
		if (!$approval) {
			$out = $own ?? self::BEN;
			$now = time();
			$taken = $this->bookings->book($out, $uuid, ['starts_at' => $now, 'starts_at_off' => 120, 'ends_at' => $now + 2 * self::HOUR, 'ends_at_off' => 120]);
			$this->made[($out === self::GONE ? 'gone' : ($out === self::OWNER ? 'owner' : 'ben')) . ' out'] = $this->bookings->checkOut($out, $uuid, $taken['uuid'], ['odo' => 1000, 'at_off' => 120]);
		}
		\OCP\Server::get(IManager::class)->markProcessed(\OCP\Server::get(IManager::class)->createNotification()->setApp(Application::APP_ID)->setUser(self::OWNER));

		return $vehicle;
	}

	/** @return array<string, int> one hour tomorrow from `$hour` at +02:00 */
	private static function at(int $hour): array {
		$start = self::nine()->setTime($hour, 0)->getTimestamp();

		return ['starts_at' => $start, 'starts_at_off' => 120, 'ends_at' => $start + self::HOUR, 'ends_at_off' => 120];
	}

	private static function nine(): \DateTimeImmutable {
		return new \DateTimeImmutable('tomorrow 09:00', new \DateTimeZone('+02:00'));
	}

	/** @param array<string, string> $states each booking scene() made, by name, and the state it should be in */
	private function assertStates(array $states): void {
		$this->assertSame($states, array_map(fn (string $name): string => $this->state($name)->getState(), array_combine(array_keys($states), array_keys($states))));
	}

	/**
	 * What the owner's list offers on the booking scene() made by that name.
	 *
	 * @return list<string>
	 */
	private function offered(Vehicle $vehicle, string $name): array {
		$listed = array_column($this->bookings->list(self::OWNER, $vehicle->getUuid(), []), null, 'uuid');

		return $listed[$this->made[$name]['uuid']]['may'];
	}

	private function state(string $name): Booking {
		$made = $this->made[$name];
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('vehicle_id')->from('fleet_bookings')->where($qb->expr()->eq('uuid', $qb->createNamedParameter($made['uuid'])));
		$result = $qb->executeQuery();
		$vehicleId = (int)$result->fetchOne();
		$result->closeCursor();

		return \OCP\Server::get(BookingMapper::class)->findOnVehicle($vehicleId, $made['uuid']);
	}

	/**
	 * The cancels the user heard of as the vehicle's list, without the span.
	 *
	 * @return list<string>
	 */
	private function cancels(string $uid): array {
		return array_values(array_map(
			static fn (string $subject): string => (string)preg_replace('/ from .+ was cancelled$/', ' was cancelled', $subject),
			array_filter($this->subjects($uid), static fn (string $subject): bool => str_starts_with($subject, 'The booking of ') && str_ends_with($subject, ' was cancelled')),
		));
	}

	/** @return list<string> */
	private function subjects(string $uid): array {
		return array_column($this->notifications($uid), 'subject');
	}

	/**
	 * The user's notifications of this app, prepared in their language by the notifier.
	 *
	 * @return list<array{subject: string, message: string, link: string}>
	 */
	private function notifications(string $uid): array {
		$response = \OCP\Server::get(IClientService::class)->newClient()->get(
			Endpoints::server() . '/ocs/v2.php/apps/notifications/api/v2/notifications?format=json',
			[
				'auth' => [$uid, self::$password],
				'headers' => ['OCS-APIRequest' => 'true'],
				'nextcloud' => ['allow_local_address' => true],
			],
		);
		$data = json_decode((string)$response->getBody(), true)['ocs']['data'];

		return array_values(array_filter($data, static fn (array $one): bool => $one['app'] === Application::APP_ID));
	}
}
