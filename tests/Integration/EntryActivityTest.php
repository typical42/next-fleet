<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\Activity\EntrySetting;
use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Command\ImportCommand;
use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Exception\AlreadyCreatedException;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\EnergyService;
use OCA\NextFleet\Service\Entries\ExpenseService;
use OCA\NextFleet\Service\Entries\ImportService;
use OCA\NextFleet\Service\Entries\MaintenanceService;
use OCA\NextFleet\Service\Entries\OdometerService;
use OCA\NextFleet\Service\Entries\TripService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Figures\Gaps;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Each entry created, and each import run, is an Activity Row for everyone who sees the car but the
 * one who entered it (CONTEXT.md, Activity Row). The row shows while its entry lives.
 *
 * It writes to the instance it runs against (docs/development.md#testing), and needs the activity
 * app enabled there.
 */
class EntryActivityTest extends TestCase {
	use Accounts;
	use ActivityRows;

	/** Owns the car, shown as "Anna". */
	private const OWNER = 'nextfleet-test-eact-owner';
	/** Drives it, shown as "Ben". */
	private const BEN = 'nextfleet-test-eact-ben';
	/** Views it, without the costs. */
	private const CLEO = 'nextfleet-test-eact-cleo';
	/** Manages it, shown as "Dora". */
	private const DORA = 'nextfleet-test-eact-dora';
	/** Sees nothing of it. */
	private const EVE = 'nextfleet-test-eact-eve';
	private const PEOPLE = [self::OWNER, self::BEN, self::CLEO, self::DORA, self::EVE];
	/** A group Eve is in, when a case makes it. */
	private const CREW = 'nextfleet-test-eact-crew';
	private const FIXTURES = __DIR__ . '/../Fixture/import/';
	/** 2025-06-15 15:06:40 UTC, a past day. */
	private const AT = 1_750_000_000;

	private static string $password;
	private VehicleService $vehicles;
	/** @var list<int> */
	private array $vehicleIds = [];

	/**
	 * The accounts live for the whole class: the server caches a user folder per uid, and an
	 * account deleted and made again under the same uid cannot write to it.
	 */
	public static function setUpBeforeClass(): void {
		self::deleteAccounts(self::PEOPLE);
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
		$apps = \OCP\Server::get(IAppManager::class);
		$this->assertTrue($apps->isEnabledForUser('activity'), 'the activity app is off on this server');
		// As a request does: on Nextcloud 31 the Activity app finds a type's mail setting only once
		// the app that registers it is loaded.
		$apps->loadApp(Application::APP_ID);
		$this->vehicles = \OCP\Server::get(VehicleService::class);
		self::forgetActivityRows(self::PEOPLE);
	}

	/** The rows this suite invents, NextFleet's and the Activity app's. */
	protected function tearDown(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		$tables = ['fleet_trips', 'fleet_energy', 'fleet_maintenance', 'fleet_expenses', 'fleet_odo_readings', 'fleet_bookings',
			'fleet_booking_recipients', 'fleet_access', 'fleet_reminder_recipients'];
		foreach ($this->vehicleIds as $id) {
			foreach ($tables as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('vehicle_id', $qb->createNamedParameter($id, $qb::PARAM_INT)));
				$qb->executeStatement();
			}
			$qb = $db->getQueryBuilder();
			$qb->delete('fleet_vehicles')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, $qb::PARAM_INT)));
			$qb->executeStatement();
		}
		$this->vehicleIds = [];
		\OCP\Server::get(IGroupManager::class)->get(self::CREW)?->delete();
		$qb = $db->getQueryBuilder();
		$qb->delete('fleet_audit')->where($qb->expr()->in('created_by', $qb->createNamedParameter(self::PEOPLE, $qb::PARAM_STR_ARRAY)));
		$qb->executeStatement();
		self::forgetActivityRows(self::PEOPLE);
		$config = \OCP\Server::get(IConfig::class);
		foreach (self::PEOPLE as $uid) {
			foreach (['notify_email_' . EntrySetting::TYPE, 'notify_setting_batchtime'] as $key) {
				$config->deleteUserValue($uid, 'activity', $key);
			}
		}
	}

	/** @param list<string> $readers who get a mail for each Entries row, at once */
	private static function mailEntries(array $readers): void {
		$config = \OCP\Server::get(IConfig::class);
		foreach ($readers as $uid) {
			$config->setUserValue($uid, 'activity', 'notify_email_' . EntrySetting::TYPE, '1');
			$config->setUserValue($uid, 'activity', 'notify_setting_batchtime', '0');
		}
	}

	/** How many NextFleet rows wait in the Activity app's mail queue for the reader. */
	private static function queued(string $reader): int {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from('activity_mq')
			->where($qb->expr()->eq('amq_appid', $qb->createNamedParameter(Application::APP_ID)))
			->andWhere($qb->expr()->eq('amq_affecteduser', $qb->createNamedParameter($reader)));

		return (int)$qb->executeQuery()->fetchOne();
	}

	/** One row per entry: the Readings a trip or a fill-up leaves on the counter are no rows of their own. */
	public function testEachEntryReachesEveryoneWhoSeesTheCarButWhoEnteredIt(): void {
		$uuid = $this->vehicle(['diesel', 'electric'])->getUuid();

		$this->trip($uuid, self::AT, ['start_odo' => 1000, 'end_odo' => 1100]);
		\OCP\Server::get(EnergyService::class)->record(self::BEN, $uuid, ['filled_at' => self::AT + 7200, 'filled_at_off' => 120, 'energy' => 'diesel', 'amount' => 42000, 'odo' => 1110]);
		\OCP\Server::get(EnergyService::class)->record(self::BEN, $uuid, ['filled_at' => self::AT + 9000, 'filled_at_off' => 120, 'energy' => 'electric', 'amount' => 30000]);
		\OCP\Server::get(MaintenanceService::class)->record(self::BEN, $uuid, ['done_at' => self::AT + 10800, 'done_at_off' => 120, 'title' => 'Wipers']);
		\OCP\Server::get(ExpenseService::class)->record(self::BEN, $uuid, ['spent_at' => self::AT + 12600, 'spent_at_off' => 120, 'amount' => 500]);
		\OCP\Server::get(OdometerService::class)->record(self::BEN, $uuid, ['read_at' => self::AT + 14400, 'read_at_off' => 120, 'value' => 1200]);

		$all = [Publisher::ENTRY, self::BEN, [self::CLEO, self::DORA, self::OWNER]];
		// Cleo sees no costs: the expense skips her (testAnotherPersonsExpenseIsNoRowForAReaderWithoutTheCosts).
		$this->assertSame([$all, $all, $all, $all, [Publisher::ENTRY, self::BEN, [self::DORA, self::OWNER]], $all], $this->rows());
		$this->assertSame(['trip', 'energy', 'energy', 'maintenance', 'expense', 'odometer'], array_column($this->parameters(self::OWNER), 'kind'));
		$this->assertSame([
			'Ben logged an odometer reading for NF-EA 100',
			'Ben logged an expense for NF-EA 100',
			'Ben logged a maintenance record for NF-EA 100',
			'Ben logged a charge of NF-EA 100',
			'Ben logged a fill-up of NF-EA 100',
			'Ben logged a trip with NF-EA 100',
		], $this->subjects(self::OWNER));
	}

	/**
	 * Cleo sees the car, but not the expense Ben entered: she gets no copy, so the Activity app
	 * queues her no mail that would list nothing.
	 */
	public function testAnotherPersonsExpenseIsNoRowForAReaderWithoutTheCosts(): void {
		$uuid = $this->vehicle()->getUuid();
		self::mailEntries([self::CLEO, self::DORA]);

		\OCP\Server::get(ExpenseService::class)->record(self::BEN, $uuid, ['spent_at' => self::AT, 'spent_at_off' => 120, 'amount' => 500]);

		$this->assertSame([[Publisher::ENTRY, self::BEN, [self::DORA, self::OWNER]]], $this->rows());
		$this->assertSame(0, self::queued(self::CLEO));
		$this->assertSame(1, self::queued(self::DORA));
		$this->assertSame([], $this->subjects(self::CLEO));
		$this->assertSame(['Ben logged an expense for NF-EA 100'], $this->subjects(self::DORA));
	}

	/** Shown while the entry lives: a delete takes the row from the stream, a restore brings it back. */
	public function testADeletedEntryLeavesTheStream(): void {
		$uuid = $this->vehicle()->getUuid();
		$energy = \OCP\Server::get(EnergyService::class);
		$fill = $energy->record(self::BEN, $uuid, ['filled_at' => self::AT, 'filled_at_off' => 120, 'energy' => 'diesel', 'amount' => 42000]);

		$deleted = $energy->delete(self::BEN, $uuid, $fill['uuid'], $fill['updated_at']);
		$this->assertSame([], $this->subjects(self::OWNER));

		$energy->restore(self::BEN, $uuid, $fill['uuid'], $deleted['updated_at']);
		$this->assertSame(['Ben logged a fill-up of NF-EA 100'], $this->subjects(self::OWNER));
		$this->assertSame([[Publisher::ENTRY, self::BEN, [self::CLEO, self::DORA, self::OWNER]]], $this->rows());
	}

	/** A car in the trash hides its rows from everyone; a restore shows them again. */
	public function testATrashedCarHidesItsRowsUntilItIsRestored(): void {
		$vehicle = $this->vehicle();
		\OCP\Server::get(OdometerService::class)->record(self::BEN, $vehicle->getUuid(), ['read_at' => self::AT, 'read_at_off' => 120, 'value' => 1200]);
		$this->assertSame(['Ben logged an odometer reading for NF-EA 100'], $this->subjects(self::CLEO));

		$trashed = $this->vehicles->delete(self::OWNER, $vehicle->getUuid(), $vehicle->getUpdatedAt());
		$this->assertSame([], $this->subjects(self::CLEO));
		$this->assertSame([], $this->subjects(self::OWNER));

		$this->vehicles->restore(self::OWNER, $vehicle->getUuid(), $trashed->getUpdatedAt());
		$this->assertSame(['Ben logged an odometer reading for NF-EA 100'], $this->subjects(self::CLEO));
		$this->assertSame(['Ben logged an odometer reading for NF-EA 100'], $this->subjects(self::OWNER));
	}

	/** A group that sees the car is expanded when the row is published: each member gets a copy. */
	public function testAGroupThatSeesTheCarGivesEachMemberARow(): void {
		$vehicle = $this->vehicle();
		$group = \OCP\Server::get(IGroupManager::class)->createGroup(self::CREW);
		$this->assertNotNull($group, 'the group was not made');
		$group->addUser(\OCP\Server::get(IUserManager::class)->get(self::EVE) ?? throw new \LogicException('no Eve'));
		$this->grant($vehicle, self::CREW, Access::GROUP, 'viewer');

		\OCP\Server::get(OdometerService::class)->record(self::BEN, $vehicle->getUuid(), ['read_at' => self::AT, 'read_at_off' => 120, 'value' => 1200]);

		$this->assertSame([[Publisher::ENTRY, self::BEN, [self::CLEO, self::DORA, self::EVE, self::OWNER]]], $this->rows());
		$this->assertSame(['Ben logged an odometer reading for NF-EA 100'], $this->subjects(self::EVE));
	}

	/**
	 * Where the owner shares the costs, a viewer reads another's expense too. Once the owner stops
	 * sharing them, the copy she got stays in the table, and its read skips it.
	 */
	public function testAReaderWhoLosesTheCostsNoLongerReadsAnothersExpense(): void {
		$vehicle = $this->vehicle(costsShared: true);

		\OCP\Server::get(ExpenseService::class)->record(self::BEN, $vehicle->getUuid(), ['spent_at' => self::AT, 'spent_at_off' => 120, 'amount' => 500]);

		$this->assertSame([[Publisher::ENTRY, self::BEN, [self::CLEO, self::DORA, self::OWNER]]], $this->rows());
		$this->assertSame(['Ben logged an expense for NF-EA 100'], $this->subjects(self::CLEO));

		$this->stopSharingTheCosts($vehicle);

		$this->assertSame([[Publisher::ENTRY, self::BEN, [self::CLEO, self::DORA, self::OWNER]]], $this->rows());
		$this->assertSame([], $this->subjects(self::CLEO));
		$this->assertSame(['Ben logged an expense for NF-EA 100'], $this->subjects(self::DORA));
	}

	/** The same for an import that made expenses: Ben and Cleo read it while the costs are shared. */
	public function testAReaderWhoLosesTheCostsNoLongerReadsAnImportOfExpenses(): void {
		$vehicle = $this->vehicle(costsShared: true);
		$taxes = "Datum;Km-Stand;Kostenart;Bezeichnung;Kosten;Währung;Bemerkung\n"
			. "15.01.2026;;6;Kfz-Steuer;120,00;EUR;\n";

		\OCP\Server::get(ImportService::class)->import(self::DORA, $vehicle->getUuid(), $this->importRequest(self::DORA, $vehicle, 'spritmonitor-costs.csv', 'costs', 'spritmonitor', $taxes));

		$this->assertSame([[Publisher::IMPORTED, self::DORA, [self::BEN, self::CLEO, self::OWNER]]], $this->rows());
		$this->assertSame(['Dora imported one entry into NF-EA 100'], $this->subjects(self::CLEO));

		$this->stopSharingTheCosts($vehicle);

		$this->assertSame([[Publisher::IMPORTED, self::DORA, [self::BEN, self::CLEO, self::OWNER]]], $this->rows());
		$this->assertSame([], $this->subjects(self::BEN));
		$this->assertSame([], $this->subjects(self::CLEO));
		$this->assertSame(['Dora imported one entry into NF-EA 100'], $this->subjects(self::OWNER));
	}

	/** A create sent again answers the row it wrote, and tells nobody twice. */
	public function testARetriedCreateIsOneRow(): void {
		$uuid = $this->vehicle()->getUuid();
		$fill = ['filled_at' => self::AT, 'filled_at_off' => 120, 'energy' => 'diesel', 'amount' => 42000, 'client_uuid' => '0b7e8c1a-4f2d-4c3e-9a1b-2c3d4e5f6a7b'];
		\OCP\Server::get(EnergyService::class)->record(self::BEN, $uuid, $fill);

		try {
			\OCP\Server::get(EnergyService::class)->record(self::BEN, $uuid, $fill);
			$this->fail('the retry wrote a second fill-up');
		} catch (AlreadyCreatedException) {
		}

		// Copies, not events: activityEvents() would read a second, equal event as the first.
		$this->assertCount(3, self::activityRows(self::PEOPLE));
	}

	/**
	 * Under Logbook Mode: a trip logged from a returned booking is a row beside the return's, and a
	 * Reconciliation Trip is a trip row. A voided trip leaves the stream.
	 */
	public function testTripsUnderLogbookMode(): void {
		$vehicle = $this->vehicle();
		$uuid = $vehicle->getUuid();
		$this->vehicles->update(self::OWNER, $uuid, $this->vehicles->find(self::OWNER, $uuid)->getUpdatedAt(), ['logbook_mode' => true]);
		$bookings = \OCP\Server::get(BookingService::class);
		$tomorrow = time() + 86400;
		$booking = $bookings->book(self::BEN, $uuid, ['starts_at' => $tomorrow, 'starts_at_off' => 60, 'ends_at' => $tomorrow + 3600, 'ends_at_off' => 60]);
		$bookings->checkOut(self::BEN, $uuid, $booking['uuid'], ['odo' => 1000, 'at_off' => 60]);
		$bookings->checkIn(self::BEN, $uuid, $booking['uuid'], ['odo' => 1100, 'at_off' => 60]);
		self::forgetActivityRows(self::PEOPLE);

		$driven = $this->trip($uuid, self::AT, ['start_odo' => 1000, 'end_odo' => 1100, 'booking_uuid' => $booking['uuid'], 'purpose' => 'Fair']);
		$claiming = $this->trip($uuid, self::AT + 3600, ['start_odo' => 1300, 'end_odo' => 1400]);
		[$gap] = \OCP\Server::get(Gaps::class)->of($this->vehicles->find(self::BEN, $uuid));
		$closing = \OCP\Server::get(TripService::class)->reconcile(self::BEN, $uuid, $claiming->getUuid(), $gap['distance'], $gap['from_at'], $gap['to_at']);

		$this->assertSame(array_fill(0, 3, [Publisher::ENTRY, self::BEN, [self::CLEO, self::DORA, self::OWNER]]), $this->rows());
		$this->assertSame(
			[['actor' => self::BEN, 'kind' => 'trip', 'entry' => $driven->getUuid()], ['actor' => self::BEN, 'kind' => 'trip', 'entry' => $claiming->getUuid()], ['actor' => self::BEN, 'kind' => 'trip', 'entry' => $closing->getUuid()]],
			$this->parameters(self::OWNER),
		);

		\OCP\Server::get(TripService::class)->delete(self::BEN, $uuid, $driven->getUuid(), $driven->getUpdatedAt());
		$this->assertCount(2, $this->subjects(self::OWNER));
	}

	/** One row per run, with its count; one sent again is no second run, and an undo takes the row. */
	public function testAnImportIsOneRow(): void {
		$vehicle = $this->vehicle();
		$import = \OCP\Server::get(ImportService::class);
		$request = $this->importRequest(self::DORA, $vehicle, 'lubelogger-fuel.csv', 'fuel');

		$done = $import->import(self::DORA, $vehicle->getUuid(), $request);
		$import->import(self::DORA, $vehicle->getUuid(), $request);

		$this->assertCount(2, $done['created']);
		$this->assertSame([[Publisher::IMPORTED, self::DORA, [self::BEN, self::CLEO, self::OWNER]]], $this->rows());
		$this->assertSame(2, $this->parameters(self::OWNER)[0]['count']);
		$this->assertSame(['Dora imported 2 entries into NF-EA 100'], $this->subjects(self::BEN));

		$import->undo(self::DORA, $vehicle->getUuid(), ['created' => $done['created']]);
		$this->assertSame([], $this->subjects(self::BEN));
	}

	/**
	 * Its expenses are kept from who may not see the costs, so the row is too, though they lie
	 * between maintenance records in the file, or a maintenance record between them: Ben and Cleo
	 * get no copy, and no mail is queued for them.
	 */
	public function testAnImportOfExpensesIsNoRowForAReaderWithoutTheCosts(): void {
		$vehicle = $this->vehicle();
		$taxes = "Datum;Km-Stand;Kostenart;Bezeichnung;Kosten;Währung;Bemerkung\n"
			. "15.01.2026;;6;Kfz-Steuer;120,00;EUR;\n"
			. "10.02.2026;51200;1;Inspektion;289,90;EUR;\n"
			. "15.03.2026;;6;Kfz-Steuer;30,00;EUR;\n";
		self::mailEntries([self::BEN, self::CLEO]);

		\OCP\Server::get(ImportService::class)->import(self::DORA, $vehicle->getUuid(), $this->importRequest(self::DORA, $vehicle, 'spritmonitor-costs.csv', 'costs', 'spritmonitor', $taxes));

		$this->assertSame([[Publisher::IMPORTED, self::DORA, [self::OWNER]]], $this->rows());
		$this->assertSame(0, self::queued(self::BEN) + self::queued(self::CLEO));
		$kinds = array_unique(array_column($this->parameters(self::OWNER)[0]['entries'], 'kind'));
		sort($kinds);
		$this->assertSame(['expense', 'maintenance'], $kinds);
		$this->assertSame([], $this->subjects(self::BEN));
		$this->assertSame([], $this->subjects(self::CLEO));
		$this->assertCount(1, $this->subjects(self::OWNER));
	}

	/** The command's run names the account it imports as. */
	public function testAnImportFromTheCommandLineIsOneRow(): void {
		$vehicle = $this->vehicle();
		$folder = bin2hex(random_bytes(6));
		\OCP\Server::get(IRootFolder::class)->getUserFolder(self::DORA)->newFolder($folder)->newFile('fuel.csv', (string)file_get_contents(self::FIXTURES . 'lubelogger-fuel.csv'));

		$this->assertSame(0, (new CommandTester(\OCP\Server::get(ImportCommand::class)))->execute([
			'user' => self::DORA,
			'vehicle' => $vehicle->getUuid(),
			'path' => $folder . '/fuel.csv',
			'--importer' => 'lubelogger',
			'--record-type' => 'fuel',
			'--units' => 'km,l',
		]));

		$this->assertSame([[Publisher::IMPORTED, self::DORA, [self::BEN, self::CLEO, self::OWNER]]], $this->rows());
	}

	/**
	 * A car of Anna's that Ben drives, Cleo views and Dora manages, with no row yet. It keeps the
	 * costs from Ben and Cleo, and takes one energy, so a fuel import asks none.
	 *
	 * @param list<string> $energies
	 */
	private function vehicle(array $energies = ['diesel'], bool $costsShared = false): Vehicle {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'NF-EA 100', 'currency' => 'EUR', 'energy_types' => $energies, 'costs_shared' => $costsShared]);
		$this->vehicleIds[] = (int)$vehicle->getId();
		foreach ([self::BEN => 'driver', self::CLEO => 'viewer', self::DORA => 'manager'] as $grantee => $role) {
			$this->grant($vehicle, $grantee, Access::USER, $role);
		}
		self::forgetActivityRows(self::PEOPLE);

		return $vehicle;
	}

	private function stopSharingTheCosts(Vehicle $vehicle): void {
		$read = $this->vehicles->find(self::OWNER, $vehicle->getUuid());
		$this->vehicles->update(self::OWNER, $vehicle->getUuid(), $read->getUpdatedAt(), ['costs_shared' => false]);
	}

	/** A grant as it stands in the table, with no row for it. */
	private function grant(Vehicle $vehicle, string $grantee, string $type, string $role): void {
		$grant = new Access();
		$grant->setVehicleId((int)$vehicle->getId());
		$grant->setGrantee($grantee);
		$grant->setGranteeType($type);
		$grant->setRole($role);
		$grant->setCreatedBy(self::OWNER);
		\OCP\Server::get(AccessMapper::class)->insert($grant);
	}

	/** @param array<string, mixed> $more */
	private function trip(string $vehicleUuid, int $startedAt, array $more): Trip {
		return \OCP\Server::get(TripService::class)->record(self::BEN, $vehicleUuid, $more + [
			'started_at' => $startedAt,
			'started_at_off' => 60,
			'ended_at' => $startedAt + 1800,
			'ended_at_off' => 60,
			'category' => Trip::PRIVATE,
		]);
	}

	/**
	 * A fixture in the account's Files, or the content given under its name, previewed as the
	 * screen does it: the import's request.
	 *
	 * @return array<string, mixed>
	 */
	private function importRequest(string $uid, Vehicle $vehicle, string $fixture, string $recordType, string $importer = 'lubelogger', ?string $content = null): array {
		$file = \OCP\Server::get(IRootFolder::class)->getUserFolder($uid)->newFolder(bin2hex(random_bytes(6)))
			->newFile($fixture, $content ?? (string)file_get_contents(self::FIXTURES . $fixture));
		$request = [
			'file_id' => $file->getId(),
			'importer' => $importer,
			'record_type' => $recordType,
			'units' => ['distance' => 'km', 'volume' => 'l'],
			'tz' => 'Europe/Berlin',
		];

		return ['etag' => \OCP\Server::get(ImportService::class)->preview($uid, $vehicle->getUuid(), $request)['etag']] + $request;
	}

	/** @return list<array{string, string, list<string>}> */
	private function rows(): array {
		return self::activityEvents(self::PEOPLE);
	}

	/** @return list<array<string, mixed>> the parameters of the reader's copies, oldest first */
	private function parameters(string $reader): array {
		return array_column(self::activityRows([$reader]), 'parameters');
	}

	/** @return list<string> the reader's stream, newest first */
	private function subjects(string $uid): array {
		return array_column(self::activityStream($uid, self::$password), 'subject');
	}
}
