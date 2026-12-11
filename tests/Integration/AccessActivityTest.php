<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\BackgroundJob\ForgetMemberJob;
use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Account\GrantService;
use OCA\NextFleet\Service\Account\TransferService;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/**
 * An access row reaches everyone who sees the car but who did it, like every other row: each of
 * them sees every grantee and role under "Who can see this vehicle" (CONTEXT.md, Activity Row).
 *
 * It writes to the instance it runs against (docs/development.md#testing), and needs the activity
 * app enabled there.
 */
class AccessActivityTest extends TestCase {
	use Accounts;
	use ActivityRows;
	use RunsQueuedJobs;
	use CountsQueries;

	/** Owns the car, shown as "Anna". */
	private const OWNER = 'nextfleet-test-aact-owner';
	/** Drives it, shown as "Ben". */
	private const BEN = 'nextfleet-test-aact-ben';
	/** Views it, and is in the crew; shown as "Cleo". */
	private const CLEO = 'nextfleet-test-aact-cleo';
	/** Manages it, shown as "Dora". */
	private const DORA = 'nextfleet-test-aact-dora';
	/** Sees nothing of it until granted, shown as "Eve". */
	private const EVE = 'nextfleet-test-aact-eve';
	/** In the crew, and nothing else; shown as "Finn". */
	private const FINN = 'nextfleet-test-aact-finn';
	private const PEOPLE = [self::OWNER, self::BEN, self::CLEO, self::DORA, self::EVE, self::FINN];
	/** Cleo and Finn, shown as "Crew". */
	private const CREW = 'nextfleet-test-aact-crew';
	/** A group that goes during a case. */
	private const GONE = 'nextfleet-test-aact-gone';

	private static string $password;
	private GrantService $grants;
	/** @var array<string, Access> the grants on the car, by grantee */
	private array $granted = [];
	/** @var list<int> */
	private array $vehicleIds = [];

	public static function setUpBeforeClass(): void {
		self::forgetPeople();
		self::$password = bin2hex(random_bytes(16));
		$users = \OCP\Server::get(IUserManager::class);
		$names = [self::OWNER => 'Anna', self::BEN => 'Ben', self::CLEO => 'Cleo', self::DORA => 'Dora', self::EVE => 'Eve', self::FINN => 'Finn'];
		foreach ($names as $uid => $name) {
			$users->createUser($uid, self::$password)?->setDisplayName($name);
			\OCP\Server::get(IConfig::class)->setUserValue($uid, 'core', 'lang', 'en');
		}
		$crew = \OCP\Server::get(IGroupManager::class)->createGroup(self::CREW) ?? throw new \RuntimeException('no ' . self::CREW);
		$crew->setDisplayName('Crew');
		foreach ([self::CLEO, self::FINN] as $uid) {
			$crew->addUser($users->get($uid) ?? throw new \RuntimeException('no ' . $uid));
		}
	}

	public static function tearDownAfterClass(): void {
		self::forgetPeople();
	}

	private static function forgetPeople(): void {
		self::deleteAccounts(self::PEOPLE);
		foreach ([self::CREW, self::GONE] as $gid) {
			\OCP\Server::get(IGroupManager::class)->get($gid)?->delete();
		}
	}

	protected function setUp(): void {
		$this->assertTrue(\OCP\Server::get(IAppManager::class)->isEnabledForUser('activity'), 'the activity app is off on this server');
		$this->grants = \OCP\Server::get(GrantService::class);
		self::forgetActivityRows(self::PEOPLE);
	}

	/** The rows this suite invents, NextFleet's and the Activity app's. */
	protected function tearDown(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		foreach ($this->vehicleIds as $id) {
			foreach (['fleet_access', 'fleet_reminder_recipients', 'fleet_booking_recipients', 'fleet_bookings', 'fleet_vehicles'] as $table) {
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

	/** The driver, the viewer and the manager hold the car too, and read the grant as the grantee does. */
	public function testAGrantReachesEveryoneWhoSeesTheCar(): void {
		$vehicle = $this->vehicle();

		$this->grants->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => self::EVE, 'grantee_type' => 'user', 'role' => 'viewer']);

		$this->assertSame([[Publisher::GIVEN, self::OWNER, [self::BEN, self::CLEO, self::DORA, self::EVE]]], $this->rows());
		$this->assertSame(['actor' => self::OWNER, 'grantee' => self::EVE, 'grantee_type' => 'user', 'role' => 'viewer'], self::activityRows(self::PEOPLE)[0]['parameters']);
		foreach ([self::BEN, self::CLEO, self::DORA, self::EVE] as $holder) {
			$this->assertSame(['Anna gave Eve access to NF-AA 100 as a viewer'], $this->subjects($holder), $holder);
		}
		$this->assertSame([], $this->subjects(self::OWNER));
	}

	/** A new role, given either way; the same role given again is no change. */
	public function testARoleChangeReachesEveryoneWhoSeesTheCar(): void {
		$vehicle = $this->vehicle();
		$ben = ['grantee' => self::BEN, 'grantee_type' => 'user'];

		$this->grants->change(self::OWNER, $vehicle->getUuid(), $this->granted[self::BEN]->getUuid(), ['role' => 'manager']);
		$this->grants->grant(self::OWNER, $vehicle->getUuid(), $ben + ['role' => 'viewer']);
		$this->grants->grant(self::OWNER, $vehicle->getUuid(), $ben + ['role' => 'viewer']);

		$readers = [self::BEN, self::CLEO, self::DORA];
		$this->assertSame([[Publisher::CHANGED, self::OWNER, $readers], [Publisher::CHANGED, self::OWNER, $readers]], $this->rows());
		$this->assertSame(['Anna made Ben a viewer of NF-AA 100', 'Anna made Ben a manager of NF-AA 100'], $this->subjects(self::BEN));
		$this->assertSame($this->subjects(self::BEN), $this->subjects(self::CLEO));
	}

	/** A member reads their group's grant like any holder; one revoked with it reads no revoke, as they no longer see the car. */
	public function testAGroupsGrantReachesItsMembersAndTheOtherHolders(): void {
		$uuid = $this->vehicle()->getUuid();

		$list = $this->grants->grant(self::OWNER, $uuid, ['grantee' => self::CREW, 'grantee_type' => 'group', 'role' => 'driver']);
		$crew = array_column($list, 'uuid', 'grantee')[self::CREW];
		$this->grants->change(self::OWNER, $uuid, $crew, ['role' => 'viewer']);
		$this->assertSame([
			'Anna made the group Crew a viewer of NF-AA 100',
			'Anna gave the group Crew access to NF-AA 100 as a driver',
		], $this->subjects(self::FINN));
		$this->grants->revoke(self::OWNER, $uuid, $crew);

		$this->assertSame([
			[Publisher::GIVEN, self::OWNER, [self::BEN, self::CLEO, self::DORA, self::FINN]],
			[Publisher::CHANGED, self::OWNER, [self::BEN, self::CLEO, self::DORA, self::FINN]],
			[Publisher::REVOKED, self::OWNER, [self::BEN, self::CLEO, self::DORA]],
		], $this->rows());
		$this->assertSame('Anna removed the access of the group Crew to NF-AA 100', $this->subjects(self::CLEO)[0]);
		$this->assertSame('Anna removed the access of the group Crew to NF-AA 100', $this->subjects(self::BEN)[0]);
		$this->assertSame([], $this->subjects(self::FINN));
	}

	/** Who loses the car sees none of its rows, the revoke included; the others read it. */
	public function testTheRevokedPersonSeesNoRevokeRow(): void {
		$vehicle = $this->vehicle();

		$this->grants->revoke(self::OWNER, $vehicle->getUuid(), $this->granted[self::BEN]->getUuid());

		$this->assertSame([[Publisher::REVOKED, self::OWNER, [self::CLEO, self::DORA]]], $this->rows());
		$this->assertSame([], $this->subjects(self::BEN));
		$this->assertSame(['Anna removed the access of Ben to NF-AA 100'], $this->subjects(self::CLEO));
	}

	/** One who still sees the car through a group reads the revoke of their own grant. */
	public function testARevokedPersonWhoKeepsTheCarThroughAGroupReadsTheRevoke(): void {
		$vehicle = $this->vehicle();
		$this->grants->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => self::CREW, 'grantee_type' => 'group', 'role' => 'viewer']);
		self::forgetActivityRows(self::PEOPLE);

		$this->grants->revoke(self::OWNER, $vehicle->getUuid(), $this->granted[self::CLEO]->getUuid());

		$this->assertSame([[Publisher::REVOKED, self::OWNER, [self::BEN, self::CLEO, self::DORA, self::FINN]]], $this->rows());
		$this->assertSame(['Anna removed the access of Cleo to NF-AA 100'], $this->subjects(self::CLEO));
	}

	/** Who left no longer sees the car; everyone who still does reads it. */
	public function testLeavingReachesEveryoneWhoStillSeesTheCar(): void {
		$vehicle = $this->vehicle();

		$this->grants->leave(self::CLEO, $vehicle->getUuid());

		$this->assertSame([[Publisher::LEFT, self::CLEO, [self::BEN, self::DORA, self::OWNER]]], $this->rows());
		$this->assertSame(['actor' => self::CLEO, 'grantee' => self::CLEO, 'grantee_type' => 'user', 'role' => 'viewer'], self::activityRows(self::PEOPLE)[0]['parameters']);
		foreach ([self::OWNER, self::BEN, self::DORA] as $holder) {
			$this->assertSame(['Cleo gave up access to NF-AA 100'], $this->subjects($holder), $holder);
		}
		$this->assertSame([], $this->subjects(self::CLEO));
	}

	/** Nobody granted, changed or revoked these by hand: a group gone, a member out of it, a new owner. */
	public function testNoRowForAGroupDeletedAMemberRemovedOrATransfer(): void {
		$vehicle = $this->vehicle();
		$users = \OCP\Server::get(IUserManager::class);
		$gone = \OCP\Server::get(IGroupManager::class)->createGroup(self::GONE) ?? throw new \RuntimeException('no ' . self::GONE);
		foreach ([self::EVE, self::FINN] as $uid) {
			$gone->addUser($users->get($uid) ?? throw new \RuntimeException('no ' . $uid));
		}
		$this->grants->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => self::GONE, 'grantee_type' => 'group', 'role' => 'viewer']);
		self::forgetActivityRows(self::PEOPLE);

		$gone->removeUser($users->get(self::FINN) ?? throw new \RuntimeException('no ' . self::FINN));
		self::runQueued(ForgetMemberJob::class);
		$gone->delete();
		\OCP\Server::get(TransferService::class)->transfer($vehicle->getUuid(), self::DORA);

		$this->assertSame([], $this->rows());
		$grantees = array_map(static fn (Access $grant): string => $grant->getGrantee(), \OCP\Server::get(AccessMapper::class)->findByVehicle((int)$vehicle->getId()));
		$this->assertNotContains(self::GONE, $grantees, 'the group\'s grant outlived the group');
		$this->assertContains(self::OWNER, $grantees, 'the transfer left the former owner no grant');
	}

	/**
	 * Every write publishes to all who see the car, in the writer's request: a bigger group must
	 * cost no more queries to reach. Each count is taken warm, so core's user cache plays no part.
	 */
	public function testABiggerGroupCostsNoMoreQueriesToReach(): void {
		$vehicle = $this->vehicle();
		$users = \OCP\Server::get(IUserManager::class);
		$access = \OCP\Server::get(VehicleAccess::class);
		$group = \OCP\Server::get(IGroupManager::class)->createGroup(self::GONE) ?? throw new \RuntimeException('no ' . self::GONE);
		try {
			$this->grants->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => self::GONE, 'grantee_type' => 'group', 'role' => 'viewer']);
			$reach = static function () use ($access, $vehicle): int {
				$access->holders($vehicle, VehicleAccess::VIEW);

				return self::queriesOf(fn () => $access->holders($vehicle, VehicleAccess::VIEW));
			};
			$group->addUser($users->get(self::EVE) ?? throw new \RuntimeException('no ' . self::EVE));
			$one = $reach();
			$group->addUser($users->get(self::FINN) ?? throw new \RuntimeException('no ' . self::FINN));
			$two = $reach();

			$this->assertSame([self::OWNER, self::BEN, self::CLEO, self::DORA, self::EVE, self::FINN], $access->holders($vehicle, VehicleAccess::VIEW));
			$this->assertSame($one, $two, 'reaching the car costs more queries with each member of a group');
		} finally {
			$group->delete();
		}
	}

	/** A car of Anna's that Ben drives, Cleo views and Dora manages, with no row yet. */
	private function vehicle(): Vehicle {
		$vehicle = \OCP\Server::get(VehicleService::class)->create(self::OWNER, ['plate' => 'NF-AA 100']);
		$this->vehicleIds[] = (int)$vehicle->getId();
		$this->granted = [];
		foreach ([self::BEN => 'driver', self::CLEO => 'viewer', self::DORA => 'manager'] as $grantee => $role) {
			$grant = new Access();
			$grant->setVehicleId((int)$vehicle->getId());
			$grant->setGrantee($grantee);
			$grant->setGranteeType(Access::USER);
			$grant->setRole($role);
			$grant->setCreatedBy(self::OWNER);
			$this->granted[$grantee] = \OCP\Server::get(AccessMapper::class)->insert($grant);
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
