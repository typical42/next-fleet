<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\Activity\StatusSetting;
use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Exception\AlreadyCreatedException;
use OCA\NextFleet\Service\Entries\OutageService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * A change of a vehicle's Status is an Activity Row for everyone who sees the vehicle but the one
 * who set it (CONTEXT.md, Activity Row). A correction of its history is none.
 *
 * It writes to the instance it runs against (docs/development.md#testing), and needs the activity
 * app enabled there.
 */
class OutageActivityTest extends TestCase {
	use Accounts;
	use ActivityRows;

	/** Owns the car. */
	private const OWNER = 'nextfleet-test-oact-owner';
	/** Views it, reading German. */
	private const BEN = 'nextfleet-test-oact-ben';
	/** Views it. */
	private const CLEO = 'nextfleet-test-oact-cleo';
	/** Manages it, shown as "Dora". */
	private const DORA = 'nextfleet-test-oact-dora';
	/** Sees nothing of it. */
	private const EVE = 'nextfleet-test-oact-eve';
	private const PEOPLE = [self::OWNER, self::BEN, self::CLEO, self::DORA, self::EVE];
	/** Who gets a copy of what Dora does. */
	private const READERS = [self::BEN, self::CLEO, self::OWNER];
	private const DAY = 86400;

	private static string $password;
	private OutageService $outages;
	private VehicleService $vehicles;
	private Vehicle $vehicle;

	public static function setUpBeforeClass(): void {
		self::deleteAccounts(self::PEOPLE);
		self::$password = bin2hex(random_bytes(16));
		$users = Server::get(IUserManager::class);
		foreach (self::PEOPLE as $uid) {
			$users->createUser($uid, self::$password);
			Server::get(IConfig::class)->setUserValue($uid, 'core', 'lang', $uid === self::BEN ? 'de' : 'en');
		}
		$users->get(self::DORA)?->setDisplayName('Dora');
	}

	public static function tearDownAfterClass(): void {
		self::deleteAccounts(self::PEOPLE);
	}

	protected function setUp(): void {
		$apps = Server::get(IAppManager::class);
		$this->assertTrue($apps->isEnabledForUser('activity'), 'the activity app is off on this server');
		// On Nextcloud 31 the Activity app finds a type's mail setting only once its app is loaded.
		$apps->loadApp(Application::APP_ID);
		$this->outages = Server::get(OutageService::class);
		$this->vehicles = Server::get(VehicleService::class);
		$this->forget();
		$this->vehicle = $this->vehicle();
	}

	protected function tearDown(): void {
		$this->forget();
	}

	/** The rows this suite invents, NextFleet's and the Activity app's. */
	private function forget(): void {
		$db = Server::get(IDBConnection::class);
		foreach (['fleet_outages' => 'created_by', 'fleet_access' => 'created_by', 'fleet_audit' => 'created_by', 'fleet_reminder_recipients' => 'user_id', 'fleet_vehicles' => 'user_id'] as $table => $column) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter(self::PEOPLE, $qb::PARAM_STR_ARRAY)));
			$qb->executeStatement();
		}
		self::forgetActivityRows(self::PEOPLE);
	}

	/** A switch is one row: the Status it left needs none. */
	public function testEachChangeOfTheStatusReachesEveryoneWhoSeesTheCarButWhoDidIt(): void {
		$workshop = $this->set(['workshop' => 'Garage Miller', 'note' => 'Brakes gone', 'started_at' => time() - self::DAY]);
		$defective = $this->set(['status' => 'defective', 'replaces' => $workshop['uuid'], 'updated_at' => $workshop['updated_at']]);
		$this->end($defective);

		$this->assertSame([
			[Publisher::WORKSHOP, self::DORA, self::READERS],
			[Publisher::DEFECTIVE, self::DORA, self::READERS],
			[Publisher::READY, self::DORA, self::READERS],
		], self::activityEvents(self::PEOPLE));
		$this->assertSame(['actor' => self::DORA, 'outage' => $workshop['uuid']], self::activityRows(self::PEOPLE)[0]['parameters']);
		$this->assertSame([
			'Dora set NF-OA 100 back to Ready',
			'Dora set NF-OA 100 to Defective',
			'Dora set NF-OA 100 to In the workshop',
		], $this->subjects(self::CLEO));
		$this->assertSame([
			'Dora hat NF-OA 100 wieder auf „Einsatzbereit“ gesetzt',
			'Dora hat NF-OA 100 auf „Defekt“ gesetzt',
			'Dora hat NF-OA 100 auf „In der Werkstatt“ gesetzt',
		], $this->subjects(self::BEN));
	}

	/** In the stream unasked, by mail only once the reader asks. */
	public function testAMailIsQueuedOnlyForWhoAskedForOne(): void {
		foreach ([self::BEN, self::CLEO] as $uid) {
			Server::get(IUserManager::class)->get($uid)?->setSystemEMailAddress($uid . '@example.org');
		}
		$config = Server::get(IConfig::class);
		$config->setUserValue(self::CLEO, 'activity', 'notify_email_' . StatusSetting::TYPE, '1');
		// From Nextcloud 32 the Activity app mails nobody who has chosen no interval. An hour, so cron takes nothing.
		foreach ([self::BEN, self::CLEO] as $uid) {
			$config->setUserValue($uid, 'activity', 'notify_setting_batchtime', '3600');
		}

		$this->set();

		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('amq_affecteduser')->from('activity_mq')
			->where($qb->expr()->in('amq_affecteduser', $qb->createNamedParameter(self::PEOPLE, $qb::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->eq('amq_type', $qb->createNamedParameter(StatusSetting::TYPE)));
		$result = $qb->executeQuery();
		$mailed = array_column($result->fetchAll(), 'amq_affecteduser');
		$result->closeCursor();
		$this->assertSame([self::CLEO], $mailed);
	}

	/** A new day or note, and a past outage put right, change no present Status. */
	public function testACorrectionIsNoRow(): void {
		$set = $this->set(['started_at' => time() - 2 * self::DAY]);
		$noted = $this->change($set, ['expected_back' => '2036-05-01', 'note' => 'Waiting for a part']);
		$ended = $this->end($noted);

		$this->change($ended, ['ended_at' => time() - self::DAY, 'ended_at_off' => 120]);

		$this->assertSame([Publisher::WORKSHOP, Publisher::READY], array_column(self::activityEvents(self::PEOPLE), 0));
	}

	/** Its rows go with the outage, the one that said Ready too, and come back with the undo. */
	public function testADeletedOutagesRowsLeaveTheStreamUntilTheUndo(): void {
		$ended = $this->end($this->set());
		$this->assertCount(2, $this->subjects(self::CLEO));

		$deleted = $this->outages->delete(self::DORA, $this->vehicle->getUuid(), $ended['uuid'], $ended['updated_at']);
		$this->assertSame([], $this->subjects(self::CLEO));

		$this->outages->restore(self::DORA, $this->vehicle->getUuid(), $deleted['uuid'], $deleted['updated_at']);
		$this->assertCount(2, $this->subjects(self::CLEO));
		$this->assertCount(2, self::activityEvents(self::PEOPLE), 'neither the delete nor the undo is a row');
	}

	/** Else the newest row would name the Status before it, which is over. */
	public function testDeletingThePresentStatusIsReadyAgainUntilTheUndo(): void {
		$workshop = $this->set(['started_at' => time() - self::DAY]);
		$defective = $this->set(['status' => 'defective', 'replaces' => $workshop['uuid'], 'updated_at' => $workshop['updated_at']]);

		$deleted = $this->outages->delete(self::DORA, $this->vehicle->getUuid(), $defective['uuid'], $defective['updated_at']);
		$this->outages->delete(self::DORA, $this->vehicle->getUuid(), $defective['uuid'], $defective['updated_at']);

		$this->assertSame([
			'Dora set NF-OA 100 back to Ready',
			'Dora set NF-OA 100 to In the workshop',
		], $this->subjects(self::CLEO), 'a retried delete is no second row');

		$this->outages->restore(self::DORA, $this->vehicle->getUuid(), $deleted['uuid'], $deleted['updated_at']);
		$this->assertSame([
			'Dora set NF-OA 100 to Defective',
			'Dora set NF-OA 100 to In the workshop',
		], $this->subjects(self::CLEO));
	}

	/** Disposing of the vehicle ends the outage, and nobody made it Ready. */
	public function testTheEndByDisposalIsNoRow(): void {
		$this->set();
		self::forgetActivityRows(self::PEOPLE);
		$read = $this->vehicles->find(self::OWNER, $this->vehicle->getUuid());

		$disposed = $this->vehicles->update(self::OWNER, $read->getUuid(), $read->getUpdatedAt(), ['lifecycle' => Vehicle::DISPOSED]);

		$this->assertSame(Vehicle::DISPOSED, $disposed->getLifecycle());
		$this->assertNotNull($this->outages->list(self::OWNER, $read->getUuid())[0]['ended_at']);
		$this->assertSame([], self::activityEvents(self::PEOPLE));
	}

	/** The answer to the first try was lost: the second writes nothing. */
	public function testARetriedCreateIsOneRow(): void {
		$fields = ['client_uuid' => '7b1d2c3e-6f0a-4f7e-9a51-0d5a7c1e2b02'];
		$this->set($fields);

		try {
			$this->set($fields);
			$this->fail('written twice');
		} catch (AlreadyCreatedException) {
		}

		$this->assertCount(1, self::activityEvents(self::PEOPLE));
	}

	/**
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private function set(array $fields = []): array {
		return $this->outages->set(self::DORA, $this->vehicle->getUuid(), $fields + ['status' => 'workshop', 'started_at_off' => 120]);
	}

	/**
	 * @param array<string, mixed> $outage
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private function change(array $outage, array $fields): array {
		return $this->outages->update(self::DORA, $this->vehicle->getUuid(), $outage['uuid'], $outage['updated_at'], $fields);
	}

	/**
	 * @param array<string, mixed> $open
	 * @return array<string, mixed>
	 */
	private function end(array $open): array {
		return $this->outages->end(self::DORA, $this->vehicle->getUuid(), $open['uuid'], $open['updated_at'], ['ended_at_off' => 120]);
	}

	/** A car of the owner's that Ben and Cleo view and Dora manages, with no row yet. */
	private function vehicle(): Vehicle {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'NF-OA 100']);
		foreach ([self::BEN => 'viewer', self::CLEO => 'viewer', self::DORA => 'manager'] as $grantee => $role) {
			$grant = new Access();
			$grant->setVehicleId((int)$vehicle->getId());
			$grant->setGrantee($grantee);
			$grant->setGranteeType(Access::USER);
			$grant->setRole($role);
			$grant->setCreatedBy(self::OWNER);
			Server::get(AccessMapper::class)->insert($grant);
		}
		self::forgetActivityRows(self::PEOPLE);

		return $vehicle;
	}

	/** @return list<string> the reader's stream, newest first */
	private function subjects(string $uid): array {
		return array_column(self::activityStream($uid, self::$password), 'subject');
	}
}
