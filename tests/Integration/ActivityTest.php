<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\Activity\EntrySetting;
use OCA\NextFleet\Activity\Provider;
use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\BackgroundJob\SystemRowJob;
use OCA\NextFleet\Db\Audit;
use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\OdoReadingMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Account\GrantService;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\OdometerService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\Activity\IManager;
use OCP\App\IAppManager;
use OCP\BackgroundJob\IJobList;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/**
 * An Activity Row reaches the Activity app, and its readers read it through that app's OCS API,
 * as the stream and a phone do (CONTEXT.md, Activity Row).
 *
 * It writes to the instance it runs against (docs/development.md#testing), and needs the activity
 * app enabled there.
 */
class ActivityTest extends TestCase {
	use Accounts;
	use ActivityRows;

	/** Shown as "Anna": the rows name the actor. */
	private const OWNER = 'nextfleet-test-act-owner';
	/** Shown as "Ben". */
	private const BEN = 'nextfleet-test-act-ben';
	/** Reads German. */
	private const CARL = 'nextfleet-test-act-carl';
	/** Ben's group, which the vehicle is granted to in the cases on group changes. */
	private const CREW = 'nextfleet-test-act-crew';
	private const LANGUAGES = [self::OWNER => 'en', self::BEN => 'en', self::CARL => 'de'];

	private static string $password;
	private VehicleService $vehicles;
	private GrantService $grants;

	public static function setUpBeforeClass(): void {
		self::deleteAccounts(array_keys(self::LANGUAGES));
		self::$password = bin2hex(random_bytes(16));
		$users = \OCP\Server::get(IUserManager::class);
		$config = \OCP\Server::get(IConfig::class);
		foreach (self::LANGUAGES as $uid => $language) {
			$users->createUser($uid, self::$password);
			$config->setUserValue($uid, 'core', 'lang', $language);
		}
		$users->get(self::OWNER)?->setDisplayName('Anna');
		$users->get(self::BEN)?->setSystemEMailAddress(self::BEN . '@example.org');
		$users->get(self::BEN)?->setDisplayName('Ben');
	}

	public static function tearDownAfterClass(): void {
		self::deleteAccounts(array_keys(self::LANGUAGES));
	}

	protected function setUp(): void {
		\OCP\Server::get(IGroupManager::class)->get(self::CREW)?->delete();
		$apps = \OCP\Server::get(IAppManager::class);
		$this->assertTrue($apps->isEnabledForUser('activity'), 'the activity app is off on this server');
		// As a request does: on Nextcloud 31 the Activity app finds a type's mail setting only once
		// the app that registers it is loaded.
		$apps->loadApp(Application::APP_ID);
		$this->vehicles = \OCP\Server::get(VehicleService::class);
		$this->grants = \OCP\Server::get(GrantService::class);
		$this->forget();
	}

	protected function tearDown(): void {
		$this->forget();
		\OCP\Server::get(IGroupManager::class)->get(self::CREW)?->delete();
	}

	/** The rows this suite invents, NextFleet's and the Activity app's, and the mail settings it set. */
	private function forget(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		$people = array_keys(self::LANGUAGES);
		$config = \OCP\Server::get(IConfig::class);
		foreach (['notify_email_' . EntrySetting::TYPE, 'notify_setting_batchtime'] as $key) {
			$config->deleteUserValue(self::BEN, 'activity', $key);
		}
		$config->setUserValue(self::CARL, 'core', 'lang', self::LANGUAGES[self::CARL]);
		$qb = $db->getQueryBuilder();
		$qb->select('id')->from('fleet_vehicles')->where($qb->expr()->in('user_id', $qb->createNamedParameter($people, $qb::PARAM_STR_ARRAY)));
		$ids = array_map('intval', $qb->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
		$tables = ['fleet_access' => 'vehicle_id', 'fleet_odo_readings' => 'vehicle_id', 'fleet_bookings' => 'vehicle_id',
			'fleet_booking_recipients' => 'vehicle_id', 'fleet_reminder_recipients' => 'vehicle_id', 'fleet_audit' => 'entity_id', 'fleet_vehicles' => 'id'];
		foreach ($ids === [] ? [] : $tables as $table => $column) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter($ids, $qb::PARAM_INT_ARRAY)));
			if ($table === 'fleet_audit') {
				$qb->andWhere($qb->expr()->eq('entity', $qb->createNamedParameter(Audit::VEHICLE)));
			}
			$qb->executeStatement();
		}
		$this->forgetRows();
	}

	/** Every Activity Row of the suite's people, so a case reads only what it published. */
	private function forgetRows(): void {
		self::forgetActivityRows(array_keys(self::LANGUAGES));
	}

	/**
	 * Everyone who sees the vehicle gets the row, in their own language, but not the one who did
	 * it. The row holds ids; the names come in when it is read.
	 */
	public function testARowReachesEachReaderButTheActor(): void {
		$vehicle = $this->shared();

		$this->logReading($vehicle);

		$this->assertSame([self::BEN, self::CARL], $this->stored());
		$ben = $this->stream(self::BEN);
		$this->assertSame(['Anna logged an odometer reading for NF-AC 100'], array_column($ben, 'subject'));
		$this->assertSame('nextfleet_entries', $ben[0]['type']);
		$this->assertSame('nextfleet_vehicle', $ben[0]['object_type']);
		$this->assertSame((int)$vehicle->getId(), (int)$ben[0]['object_id']);
		$this->assertStringContainsString('vehicle=' . $vehicle->getUuid(), (string)$ben[0]['link']);
		$this->assertSame(['type' => 'user', 'id' => self::OWNER, 'name' => 'Anna'], $ben[0]['subject_rich'][1]['actor'] ?? null);
		$this->assertSame(['Anna hat einen Zählerstand für NF-AC 100 erfasst'], array_column($this->stream(self::CARL), 'subject'));
		$this->assertSame([], $this->stream(self::OWNER));
		$this->assertSame([], $this->mailQueue(), 'mail is on for a reader who never switched it on');
	}

	/** A reader addressed as "Sie" reads the German row too: it speaks of others only. */
	public function testAFormalGermanReaderReadsTheRowInGerman(): void {
		$vehicle = $this->shared();
		\OCP\Server::get(IConfig::class)->setUserValue(self::CARL, 'core', 'lang', 'de_DE');

		$this->logReading($vehicle);

		$this->assertSame(['Anna hat einen Zählerstand für NF-AC 100 erfasst'], array_column($this->stream(self::CARL), 'subject'));
	}

	/**
	 * The Activity app builds a mail from its queue, which keeps no author: the row names who did it.
	 * Its own command sends the mail, in a process of its own as cron would, and Mailpit, the dev
	 * stack's SMTP sink, holds what Ben got.
	 */
	public function testAMailNamesWhoDidIt(): void {
		$vehicle = $this->shared();
		$config = \OCP\Server::get(IConfig::class);
		$config->setUserValue(self::BEN, 'activity', 'notify_email_' . EntrySetting::TYPE, '1');
		$config->setUserValue(self::BEN, 'activity', 'notify_setting_batchtime', '0');
		self::mailpit('DELETE', '/search?query=' . rawurlencode('to:' . self::BEN . '@example.org'));

		$this->logReading($vehicle);

		$queued = $this->mailQueue();
		$this->assertSame([self::BEN], array_column($queued, 'amq_affecteduser'), 'no mail was queued for Ben alone');
		$this->assertSame(self::OWNER, json_decode((string)$queued[0]['amq_subjectparams'], true)['actor'] ?? null);
		// The command sends only what was queued before the second before last.
		$wait = (int)$queued[0]['amq_timestamp'] + 2 - time();
		if ($wait > 0) {
			sleep($wait);
		}
		self::inAnotherProcess([], 'activity:send-mails');

		$this->assertSame([], $this->mailQueue(), 'the mail was not sent');
		$texts = array_column($this->mails(), 'Text');
		$this->assertCount(1, $texts);
		$this->assertStringContainsString('Anna logged an odometer reading for NF-AC 100', $texts[0]);
	}

	/** Each read asks again: a reader who lost the vehicle sees its rows no more. */
	public function testAReaderWhoLostTheVehicleNoLongerSeesItsRows(): void {
		$vehicle = $this->shared();
		$this->logReading($vehicle);
		$carls = array_values(array_filter($this->grants->list(self::OWNER, $vehicle->getUuid()), static fn (array $grant): bool => $grant['grantee'] === self::CARL));

		$this->grants->revoke(self::OWNER, $vehicle->getUuid(), $carls[0]['uuid']);

		$this->assertContains(self::CARL, $this->stored(), 'the copy stays in the table');
		$this->assertSame([], $this->stream(self::CARL));
		$bens = array_column($this->stream(self::BEN), 'subject');
		$this->assertCount(2, $bens);
		$this->assertStringStartsWith('Anna removed the access of ', $bens[0]);
		$this->assertSame('Anna logged an odometer reading for NF-AC 100', $bens[1]);
	}

	/**
	 * With the activity app off, a write still stands, and Nextcloud has nowhere to send its row.
	 * The same write with the app on reaches the readers, so an empty table means the app was off
	 * and nothing else. Each in a process of its own, as a request would be: this one booted the
	 * app already.
	 */
	public function testWithTheActivityAppOffAWriteStandsAndPublishesNothing(): void {
		$vehicle = $this->shared();
		self::readElsewhere($vehicle->getUuid(), 1100);
		$this->assertSame([self::BEN, self::CARL], $this->stored(), 'the write published nothing with the app on');
		$this->forgetRows();

		\OCP\Server::get(IAppManager::class)->disableApp('activity');
		try {
			$reading = self::readElsewhere($vehicle->getUuid(), 1200);
		} finally {
			self::activityOnAgain(self::OWNER, self::$password);
		}

		$this->assertSame(1200, \OCP\Server::get(OdoReadingMapper::class)->findAnyByUuid($reading)->getValue());
		$this->assertSame([], $this->stored());
	}

	/**
	 * A row of the system's waits for a job. With the app off, a revoke that ends a booking still
	 * stands, and leaves no job behind; the same revoke with the app on queues one.
	 */
	public function testWithTheActivityAppOffARevokeThatEndsABookingQueuesNothing(): void {
		[$on, $onBooking] = $this->bookedByCarl();
		self::revokeCarlElsewhere($on);
		$this->assertSame(1, $this->systemRowJobs($on), 'the revoke queued no row with the app on');
		self::runSystemRowJobs($on);
		$this->forgetRows();
		[$off, $offBooking] = $this->bookedByCarl();

		\OCP\Server::get(IAppManager::class)->disableApp('activity');
		try {
			self::revokeCarlElsewhere($off);
		} finally {
			self::activityOnAgain(self::OWNER, self::$password);
		}

		$this->assertNotContains(self::CARL, array_column($this->grants->list(self::OWNER, $off->getUuid()), 'grantee'));
		$bookings = \OCP\Server::get(BookingMapper::class);
		$this->assertSame(Booking::CANCELLED, $bookings->findOnVehicle((int)$off->getId(), $offBooking)->getState());
		$this->assertSame(Booking::CANCELLED, $bookings->findOnVehicle((int)$on->getId(), $onBooking)->getState());
		$this->assertSame(0, $this->systemRowJobs($off));
		$this->assertSame([], $this->stored());
	}

	/**
	 * Nextcloud keeps each user's groups for the life of the process, and the Activity app mails
	 * from a worker that may live for hours. Ben is removed from the crew in another process, so this
	 * one still lists him there; the provider's next window must not.
	 */
	public function testAMemberRemovedFromTheGroupElsewhereReadsNoRowInTheNextWindow(): void {
		$vehicle = $this->grantedToTheCrew();
		$this->logReading($vehicle);
		$this->assertSame([self::BEN], $this->stored());
		$provider = \OCP\Server::get(Provider::class);
		// The process keeps one provider: an earlier case may have left Ben a window from before he joined.
		$provider->parse('en', $this->bensRow($vehicle)->setAffectedUser(self::OWNER));
		$this->assertSame('Anna logged an odometer reading for NF-AC 100', $provider->parse('en', $this->bensRow($vehicle))->getParsedSubject());

		$this->removeBenFromTheCrewElsewhere();
		// The window turns with another reader, as a worker mailing the next person does.
		$provider->parse('en', $this->bensRow($vehicle)->setAffectedUser(self::OWNER));

		$this->expectException(UnknownActivityException::class);

		$provider->parse('en', $this->bensRow($vehicle));
	}

	/** The same worker publishes the rows of the system's changes: the owner gets one, Ben none. */
	public function testAMemberRemovedFromTheGroupElsewhereGetsNoRowOfTheSystem(): void {
		$vehicle = $this->grantedToTheCrew();
		$crew = \OCP\Server::get(IGroupManager::class)->get(self::CREW) ?? throw new \LogicException('no crew');
		$members = static fn (): array => array_map(static fn (IUser $user): string => $user->getUID(), array_values($crew->getUsers()));
		// A worker that published for the crew before holds its members, as this process now does.
		$this->assertSame([self::BEN], $members());

		$this->removeBenFromTheCrewElsewhere();
		$this->assertSame([self::BEN], $members(), 'the cache forgot Ben: this case tests nothing');
		\OCP\Server::get(Publisher::class)->publishQueued($vehicle, [[Publisher::LAPSED, ['booking' => 'b-1']]]);

		$this->assertSame([self::OWNER], $this->stored());
	}

	/** A vehicle granted to the crew as viewers, and Ben in the crew, with no row yet. */
	private function grantedToTheCrew(): Vehicle {
		$groups = \OCP\Server::get(IGroupManager::class);
		$groups->createGroup(self::CREW)?->addUser(\OCP\Server::get(IUserManager::class)->get(self::BEN) ?? throw new \LogicException('no Ben'));
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'NF-AC 100']);
		$this->grants->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => self::CREW, 'grantee_type' => 'group', 'role' => 'viewer']);
		$this->forgetRows();

		return $vehicle;
	}

	/**
	 * Takes Ben out of the crew as another process's `occ group:removeuser` would: in the table
	 * alone, with no hook in this process. This process's cache of his groups still lists it.
	 */
	private function removeBenFromTheCrewElsewhere(): void {
		$groups = \OCP\Server::get(IGroupManager::class);
		$ben = \OCP\Server::get(IUserManager::class)->get(self::BEN) ?? throw new \LogicException('no Ben');
		$this->assertContains(self::CREW, $groups->getUserGroupIds($ben));
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete('group_user')
			->where($qb->expr()->eq('gid', $qb->createNamedParameter(self::CREW)))
			->andWhere($qb->expr()->eq('uid', $qb->createNamedParameter(self::BEN)));
		$this->assertSame(1, $qb->executeStatement());
		$this->assertContains(self::CREW, $groups->getUserGroupIds($ben), 'the cache forgot the crew: this case tests nothing');
	}

	/** Ben's copy of the reading's row, as the Activity app hands it to the provider. */
	private function bensRow(Vehicle $vehicle): IEvent {
		[$row] = self::activityRows([self::BEN]);

		return \OCP\Server::get(IManager::class)->generateEvent()
			->setApp(Application::APP_ID)
			->setType(EntrySetting::TYPE)
			->setAffectedUser(self::BEN)
			->setAuthor($row['author'])
			->setTimestamp(1_750_000_000)
			->setSubject($row['subject'], $row['parameters'])
			->setObject(Publisher::OBJECT, (int)$vehicle->getId());
	}

	/** A vehicle Ben views and Carl drives, with no row yet. */
	private function shared(): Vehicle {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'NF-AC 100']);
		foreach ([self::BEN => 'viewer', self::CARL => 'driver'] as $grantee => $role) {
			$this->grants->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => $grantee, 'grantee_type' => 'user', 'role' => $role]);
		}
		$this->forgetRows();

		return $vehicle;
	}

	/** Anna reads the counter: a row for everyone who sees the car. */
	private function logReading(Vehicle $vehicle): void {
		\OCP\Server::get(OdometerService::class)->record(self::OWNER, $vehicle->getUuid(), ['read_at' => 1_750_000_000, 'read_at_off' => 120, 'value' => 1200]);
	}

	/**
	 * Anna reads the counter through the service, in a new PHP process.
	 *
	 * @return string the reading's uuid, all the process printed
	 */
	private static function readElsewhere(string $vehicleUuid, int $value): string {
		$output = self::elsewhere(
			'echo \OCP\Server::get(\OCA\NextFleet\Service\Entries\OdometerService::class)'
			. '->record($argv[1], $argv[2], ["read_at" => 1_750_000_000, "read_at_off" => 120, "value" => (int)$argv[3]])->getUuid();',
			self::OWNER, $vehicleUuid, (string)$value,
		);
		self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $output, 'the process printed more than the uuid');

		return $output;
	}

	/** Anna revokes Carl through the service, in a new PHP process. */
	private function revokeCarlElsewhere(Vehicle $vehicle): void {
		$carls = array_values(array_filter($this->grants->list(self::OWNER, $vehicle->getUuid()), static fn (array $grant): bool => $grant['grantee'] === self::CARL));
		$output = self::elsewhere(
			'\OCP\Server::get(\OCA\NextFleet\Service\Account\GrantService::class)->revoke($argv[1], $argv[2], $argv[3]);',
			self::OWNER, $vehicle->getUuid(), (string)$carls[0]['uuid'],
		);
		self::assertSame('', $output, 'the process printed something');
	}

	/**
	 * Runs the code with the server's apps loaded, in a new PHP process, as a request would.
	 *
	 * @return string all the process printed
	 */
	private static function elsewhere(string $code, string ...$args): string {
		$root = getenv('NEXTCLOUD_ROOT') ?: '/var/www/html';
		$code = 'require ' . var_export($root . '/lib/base.php', true) . ';'
			. '\OCP\Server::get(\OCP\App\IAppManager::class)->loadApps();' . $code;
		// One pipe for both: a child that fills the unread one would wait for the parent forever.
		$process = proc_open([PHP_BINARY, '-r', $code, '--', ...$args], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
		self::assertIsResource($process, 'php did not start');
		$output = (string)stream_get_contents($pipes[1]);
		self::assertSame(0, proc_close($process), $output);

		return $output;
	}

	/**
	 * A vehicle shared as shared() does, which Carl booked for tomorrow, with no row yet.
	 *
	 * @return array{Vehicle, string} the vehicle, and the booking's uuid
	 */
	private function bookedByCarl(): array {
		$vehicle = $this->shared();
		$tomorrow = time() + 86400;
		$booking = \OCP\Server::get(BookingService::class)->book(self::CARL, $vehicle->getUuid(), [
			'starts_at' => $tomorrow, 'starts_at_off' => 60, 'ends_at' => $tomorrow + 3600, 'ends_at_off' => 60,
		]);
		$this->forgetRows();

		return [$vehicle, (string)$booking['uuid']];
	}

	/** How many jobs wait to publish the system's rows of the vehicle. */
	private function systemRowJobs(Vehicle $vehicle): int {
		$count = 0;
		foreach (\OCP\Server::get(IJobList::class)->getJobsIterator(SystemRowJob::class, null, 0) as $job) {
			$argument = $job->getArgument();
			$count += (int)(is_array($argument) && ($argument['vehicle'] ?? null) === (int)$vehicle->getId());
		}

		return $count;
	}

	/**
	 * Who holds a copy of a NextFleet row in the Activity app's table, whatever its parse says.
	 *
	 * @return list<string>
	 */
	private function stored(): array {
		$readers = array_column(self::activityRows(array_keys(self::LANGUAGES)), 'reader');
		sort($readers);

		return $readers;
	}

	/** @return list<array<string, mixed>> the NextFleet rows waiting in the Activity app's mail queue for the suite's people */
	private function mailQueue(): array {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('*')->from('activity_mq')
			->where($qb->expr()->eq('amq_appid', $qb->createNamedParameter(Application::APP_ID)))
			->andWhere($qb->expr()->in('amq_affecteduser', $qb->createNamedParameter(array_keys(self::LANGUAGES), $qb::PARAM_STR_ARRAY)));

		/** @var list<array<string, mixed>> */
		return $qb->executeQuery()->fetchAll();
	}

	/** @return list<array<string, mixed>> what reached Ben's address, with its plain text */
	private function mails(): array {
		$list = self::mailpit('GET', '/search?query=' . rawurlencode('to:' . self::BEN . '@example.org'));

		return array_map(static fn (array $one): array => self::mailpit('GET', '/message/' . $one['ID']), $list['messages'] ?? []);
	}

	/** @return array<string, mixed> */
	private static function mailpit(string $method, string $path): array {
		$response = \OCP\Server::get(IClientService::class)->newClient()->request($method, Endpoints::mailpit() . $path, [
			'nextcloud' => ['allow_local_address' => true],
		]);

		return json_decode((string)$response->getBody(), true) ?? [];
	}

	/** @return list<array<string, mixed>> */
	private function stream(string $uid): array {
		return self::activityStream($uid, self::$password);
	}
}
