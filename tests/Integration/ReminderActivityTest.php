<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Entries\MaintenanceService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Reminders\ReminderService;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/**
 * A reminder snoozed or skipped is an Activity Row for everyone who sees the car but the one who
 * did it (CONTEXT.md, Activity Row). A close is none: the maintenance record's row tells it.
 *
 * It writes to the instance it runs against (docs/development.md#testing), and needs the activity
 * app enabled there.
 */
class ReminderActivityTest extends TestCase {
	use Accounts;
	use ActivityRows;

	/** Owns the car, shown as "Anna". */
	private const OWNER = 'nextfleet-test-ract-owner';
	/** Drives it. */
	private const BEN = 'nextfleet-test-ract-ben';
	/** Views it. */
	private const CLEO = 'nextfleet-test-ract-cleo';
	/** Manages it, shown as "Dora". */
	private const DORA = 'nextfleet-test-ract-dora';
	/** Sees nothing of it. */
	private const EVE = 'nextfleet-test-ract-eve';
	private const PEOPLE = [self::OWNER, self::BEN, self::CLEO, self::DORA, self::EVE];
	/** 2025-06-15 14:40 UTC, a past day. */
	private const AT = 1_750_000_000;

	private static string $password;
	private ReminderService $reminders;
	/** @var list<int> */
	private array $vehicleIds = [];

	public static function setUpBeforeClass(): void {
		self::deleteAccounts(self::PEOPLE);
		self::$password = bin2hex(random_bytes(16));
		$users = \OCP\Server::get(IUserManager::class);
		foreach (self::PEOPLE as $uid) {
			$users->createUser($uid, self::$password);
			\OCP\Server::get(IConfig::class)->setUserValue($uid, 'core', 'lang', 'en');
		}
		foreach ([self::OWNER => 'Anna', self::DORA => 'Dora'] as $uid => $name) {
			$users->get($uid)?->setDisplayName($name);
		}
	}

	public static function tearDownAfterClass(): void {
		self::deleteAccounts(self::PEOPLE);
	}

	protected function setUp(): void {
		$this->assertTrue(\OCP\Server::get(IAppManager::class)->isEnabledForUser('activity'), 'the activity app is off on this server');
		$this->reminders = \OCP\Server::get(ReminderService::class);
		self::forgetActivityRows(self::PEOPLE);
	}

	/** The rows this suite invents, NextFleet's and the Activity app's. */
	protected function tearDown(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		foreach ($this->vehicleIds as $id) {
			foreach (['fleet_maintenance', 'fleet_odo_readings', 'fleet_reminders', 'fleet_access', 'fleet_reminder_recipients', 'fleet_vehicles'] as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq($table === 'fleet_vehicles' ? 'id' : 'vehicle_id', $qb->createNamedParameter($id, $qb::PARAM_INT)));
				$qb->executeStatement();
			}
		}
		$this->vehicleIds = [];
		$qb = $db->getQueryBuilder();
		$qb->delete('fleet_audit')->where($qb->expr()->in('created_by', $qb->createNamedParameter(self::PEOPLE, $qb::PARAM_STR_ARRAY)));
		$qb->executeStatement();
		self::forgetActivityRows(self::PEOPLE);
	}

	public function testASnoozeAndASkipReachEveryoneWhoSeesTheCarButWhoDidIt(): void {
		$uuid = $this->vehicle()->getUuid();
		$reminder = $this->reminders->create(self::OWNER, $uuid, ['template_key' => 'tyre_swap', 'due_date' => '2036-04-15']);

		$snoozed = $this->reminders->snooze(self::DORA, $uuid, $reminder['uuid'], $reminder['updated_at'], '2036-05-01');
		$this->reminders->dismiss(self::DORA, $uuid, $reminder['uuid'], $snoozed['updated_at']);

		$readers = [self::BEN, self::CLEO, self::OWNER];
		$this->assertSame([[Publisher::SNOOZED, self::DORA, $readers], [Publisher::DISMISSED, self::DORA, $readers]], $this->rows());
		$this->assertSame(['actor' => self::DORA, 'reminder' => $reminder['uuid']], self::activityRows(self::PEOPLE)[0]['parameters']);
		$this->assertSame([
			'Dora skipped the reminder Tyre swap of NF-RA 100 this time',
			'Dora snoozed the reminder Tyre swap of NF-RA 100',
		], $this->subjects(self::CLEO));
	}

	/** Its rows go with the reminder. */
	public function testADeletedRemindersRowsLeaveTheStream(): void {
		$uuid = $this->vehicle()->getUuid();
		$reminder = $this->reminders->create(self::OWNER, $uuid, ['template_key' => 'tyre_swap', 'due_date' => '2036-04-15']);
		$snoozed = $this->reminders->snooze(self::DORA, $uuid, $reminder['uuid'], $reminder['updated_at'], '2036-05-01');
		$this->assertCount(1, $this->subjects(self::OWNER));

		$this->reminders->delete(self::OWNER, $uuid, $reminder['uuid'], $snoozed['updated_at']);

		$this->assertSame([], $this->subjects(self::OWNER));
	}

	/** A close is the maintenance record's row: the reminder gets none of its own. */
	public function testACloseIsNoRowOfItsOwn(): void {
		$uuid = $this->vehicle()->getUuid();
		$reminder = $this->reminders->create(self::OWNER, $uuid, ['template_key' => 'tyre_swap', 'due_date' => '2036-04-15']);

		\OCP\Server::get(MaintenanceService::class)->record(self::DORA, $uuid, ['done_at' => self::AT, 'done_at_off' => 120, 'title' => 'Oil', 'closes' => $reminder['uuid']]);

		$this->assertSame([[Publisher::ENTRY, self::DORA, [self::BEN, self::CLEO, self::OWNER]]], $this->rows());
	}

	/** A car of Anna's that Ben drives, Cleo views and Dora manages, with no row yet. */
	private function vehicle(): Vehicle {
		$vehicle = \OCP\Server::get(VehicleService::class)->create(self::OWNER, ['plate' => 'NF-RA 100']);
		$this->vehicleIds[] = (int)$vehicle->getId();
		foreach ([self::BEN => 'driver', self::CLEO => 'viewer', self::DORA => 'manager'] as $grantee => $role) {
			$grant = new Access();
			$grant->setVehicleId((int)$vehicle->getId());
			$grant->setGrantee($grantee);
			$grant->setGranteeType(Access::USER);
			$grant->setRole($role);
			$grant->setCreatedBy(self::OWNER);
			\OCP\Server::get(AccessMapper::class)->insert($grant);
		}
		self::forgetActivityRows(self::PEOPLE);

		return $vehicle;
	}

	/** @return list<array{string, string, list<string>}> */
	private function rows(): array {
		return self::activityEvents(self::PEOPLE);
	}

	/** @return list<string> the reader's stream, newest first */
	private function subjects(string $uid): array {
		return array_column(self::activityStream($uid, self::$password), 'subject');
	}
}
