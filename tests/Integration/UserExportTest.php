<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use Doctrine\DBAL\Schema\Table;
use OCA\NextFleet\Db\AccountTables;
use OCA\NextFleet\Db\Audit;
use OCA\NextFleet\Db\AuditMapper;
use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\EnergyMapper;
use OCA\NextFleet\Db\MaintenanceMapper;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Service\Account\GrantService;
use OCA\NextFleet\Service\Account\TransferService;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\EnergyService;
use OCA\NextFleet\Service\Entries\ExpenseService;
use OCA\NextFleet\Service\Entries\MaintenanceService;
use OCA\NextFleet\Service\Entries\OutageService;
use OCA\NextFleet\Service\Entries\TripService;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Reminders\RecipientService;
use OCA\NextFleet\Service\Reminders\ReminderService;
use OCA\NextFleet\Service\Support\Catalogues;
use OCA\NextFleet\Service\Units\UnitChange;
use OCA\NextFleet\Tests\Stub\SpyLogger;
use OCA\NextFleet\UserMigration\FleetMigrator;
use OCP\Files\Folder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\UserMigration\IExportDestination;
use OCP\UserMigration\IImportSource;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The personal data export (Art. 15, 20 GDPR) through Nextcloud's user migration: every row that
 * names the account, a JSON file per table, and nothing else.
 *
 * It writes to the instance it runs against (docs/development.md#testing).
 */
class UserExportTest extends TestCase {
	use FormalGerman;

	private const OWNER = 'nextfleet-test-export-owner';
	private const DRIVER = 'nextfleet-test-export-driver';
	private const MANAGER = 'nextfleet-test-export-manager';
	private const ACCOUNTS = [self::OWNER, self::DRIVER, self::MANAGER];
	private const TABLES = [
		'fleet_vehicles', 'fleet_access', 'fleet_odo_readings', 'fleet_trips', 'fleet_energy', 'fleet_maintenance', 'fleet_expenses',
		'fleet_reminders', 'fleet_reminder_receipts', 'fleet_reminder_recipients', 'fleet_documents', 'fleet_audit', 'fleet_bookings',
		'fleet_booking_recipients', 'fleet_outages',
	];
	private const WITHHELD_BY_ROLE = 'Your access to this vehicle no longer shows the rest of this row.';

	private VehicleService $vehicles;
	private TripService $trips;
	private FleetMigrator $migrator;
	/** @var list<int> */
	private array $vehicleIds = [];

	protected function setUp(): void {
		$this->vehicles = \OCP\Server::get(VehicleService::class);
		$this->trips = \OCP\Server::get(TripService::class);
		$this->migrator = \OCP\Server::get(FleetMigrator::class);
		$this->forget();

		$users = \OCP\Server::get(IUserManager::class);
		foreach (self::ACCOUNTS as $uid) {
			$users->createUser($uid, bin2hex(random_bytes(16)));
		}
	}

	protected function tearDown(): void {
		$this->forget();
	}

	/** Rows first, by vehicle: once an account is deleted its uid is on none of them. */
	private function forget(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		if ($this->vehicleIds !== []) {
			foreach (self::TABLES as $table) {
				if (in_array($table, ['fleet_vehicles', 'fleet_audit', 'fleet_reminder_receipts'], true)) {
					continue;
				}
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->in('vehicle_id', $qb->createNamedParameter($this->vehicleIds, $qb::PARAM_INT_ARRAY)));
				$qb->executeStatement();
			}
			$qb = $db->getQueryBuilder();
			$qb->delete('fleet_audit')
				->where($qb->expr()->eq('entity', $qb->createNamedParameter(Audit::VEHICLE)))
				->andWhere($qb->expr()->in('entity_id', $qb->createNamedParameter($this->vehicleIds, $qb::PARAM_INT_ARRAY)));
			$qb->executeStatement();
			// A unit change's rows name the entries they convert, not the vehicle.
			$qb = $db->getQueryBuilder();
			$qb->delete('fleet_audit')->where($qb->expr()->in('created_by', $qb->createNamedParameter(self::ACCOUNTS, $qb::PARAM_STR_ARRAY)));
			$qb->executeStatement();
			$qb = $db->getQueryBuilder();
			$qb->delete('fleet_vehicles')->where($qb->expr()->in('id', $qb->createNamedParameter($this->vehicleIds, $qb::PARAM_INT_ARRAY)));
			$qb->executeStatement();
		}
		$this->vehicleIds = [];

		$users = \OCP\Server::get(IUserManager::class);
		foreach (self::ACCOUNTS as $uid) {
			$users->get($uid)?->delete();
		}
	}

	/** Grants and list entries that name the account count too. */
	public function testTheExportHoldsEveryRowNamingTheAccountAndNoOther(): void {
		$vehicle = $this->vehicle(self::OWNER, 'B-XY 123');
		[$grant] = \OCP\Server::get(GrantService::class)->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => self::DRIVER, 'grantee_type' => 'user', 'role' => 'driver']);
		\OCP\Server::get(RecipientService::class)->add(self::OWNER, $vehicle->getUuid(), self::DRIVER);
		$this->trip(self::OWNER, $vehicle, 1750000000, 12000);
		$driven = $this->trip(self::DRIVER, $vehicle, 1750010000, 12040);
		$expense = \OCP\Server::get(ExpenseService::class)->record(self::DRIVER, $vehicle->getUuid(), ['spent_at' => 1750000000, 'spent_at_off' => 120, 'amount' => 6400]);

		$files = $this->export(self::DRIVER);

		$this->assertEqualsCanonicalizing(array_map(static fn (string $table): string => 'nextfleet/' . $table . '.json', $this->fleetTables()), array_keys($files), 'a table is missing');
		$this->assertSame([$driven->getUuid()], array_column($files['nextfleet/fleet_trips.json'], 'uuid'));
		$this->assertSame([$expense['uuid']], array_column($files['nextfleet/fleet_expenses.json'], 'uuid'));
		$this->assertSame([$grant['uuid']], array_column($files['nextfleet/fleet_access.json'], 'uuid'));
		$this->assertSame([self::DRIVER], array_column($files['nextfleet/fleet_reminder_recipients.json'], 'user_id'));
		$this->assertSame([], $files['nextfleet/fleet_vehicles.json'], 'the vehicle is the owner\'s');
		// Every column as stored, so the file is the row and not a reading of it.
		$this->assertSame(12040, $files['nextfleet/fleet_trips.json'][0]['end_odo']);
		$this->assertSame(self::DRIVER, $files['nextfleet/fleet_trips.json'][0]['created_by']);
	}

	/** A date is the day the table holds, not PHP's reading of it; the export is a bulk read and logged as one. */
	public function testADateIsExportedAsStoredAndTheExportIsLogged(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'first_reg' => '2020-03-01']);
		$this->vehicleIds[] = (int)$vehicle->getId();
		$logger = new SpyLogger();
		$this->migrator = self::migrator($logger);

		$files = $this->export(self::OWNER);

		$this->assertSame('2020-03-01', $files['nextfleet/fleet_vehicles.json'][0]['first_reg']);
		$this->assertSame([[
			'level' => LogLevel::INFO,
			'message' => 'User data export',
			'context' => ['app' => 'nextfleet', 'user' => self::OWNER, 'rows' => array_sum(array_map('count', $files))],
		]], $logger->lines);
	}

	/** A transfer's audit row names both owners inside its diff, not in a column, and is theirs to see. */
	public function testATransferNamingTheAccountIsInTheExport(): void {
		$vehicle = $this->vehicle(self::OWNER, 'B-XY 123');
		\OCP\Server::get(TransferService::class)->transfer($vehicle->getUuid(), self::DRIVER);

		$audit = $this->export(self::OWNER)['nextfleet/fleet_audit.json'];

		$this->assertCount(1, $audit);
		$this->assertSame(Audit::TRANSFERRED_BY, $audit[0]['created_by']);
		$this->assertSame([self::OWNER, self::DRIVER], $audit[0]['diff_json']['fields']['user_id']);
	}

	/**
	 * A row that mirrors a vehicle's shared state is the account's only while it may see the
	 * vehicle: handed on, the vehicle is the new owner's, and the copy must not show its VIN or
	 * notes as they are now (Art. 15(4) GDPR). What the account wrote of its own doing stays whole.
	 */
	public function testARowOnAVehicleTheAccountNoLongerSeesIsWithheld(): void {
		$vehicle = $this->vehicle(self::OWNER, 'B-XY 123');
		$driven = $this->trip(self::OWNER, $vehicle, 1750000000, 12000);
		\OCP\Server::get(TransferService::class)->transfer($vehicle->getUuid(), self::DRIVER);
		\OCP\Server::get(VehicleService::class)->update(self::DRIVER, $vehicle->getUuid(), $this->vehicles->find(self::DRIVER, $vehicle->getUuid())->getUpdatedAt(), ['vin' => 'WVWZZZ1KZBW000001']);
		[$viewer] = array_values(array_filter(
			\OCP\Server::get(GrantService::class)->list(self::DRIVER, $vehicle->getUuid()),
			static fn (array $grant): bool => $grant['grantee'] === self::OWNER,
		));
		\OCP\Server::get(GrantService::class)->revoke(self::DRIVER, $vehicle->getUuid(), $viewer['uuid']);

		$files = $this->export(self::OWNER);

		$this->assertSame([[
			'uuid' => $vehicle->getUuid(),
			'created_by' => self::OWNER,
			'created_at' => $vehicle->getCreatedAt(),
			'withheld' => 'The rest of this row belongs to a vehicle you can no longer see.',
		]], $files['nextfleet/fleet_vehicles.json']);
		$this->assertSame([$driven->getUuid()], array_column($files['nextfleet/fleet_trips.json'], 'uuid'));
		$this->assertSame(12000, $files['nextfleet/fleet_trips.json'][0]['end_odo']);
	}

	/** A manager's outage is theirs whole while they see the vehicle, a deleted one too. */
	public function testAnOutageTheAccountSetIsExportedWhole(): void {
		$vehicle = $this->vehicle(self::OWNER, 'B-XY 123');
		\OCP\Server::get(GrantService::class)->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => self::MANAGER, 'grantee_type' => 'user', 'role' => 'manager']);
		$outages = \OCP\Server::get(OutageService::class);
		$made = $outages->set(self::MANAGER, $vehicle->getUuid(), ['status' => 'workshop', 'started_at' => 1750000000, 'started_at_off' => 120, 'expected_back' => '2031-05-06', 'workshop' => 'Autohaus Becker', 'note' => 'Brakes']);
		$outages->delete(self::MANAGER, $vehicle->getUuid(), $made['uuid'], $made['updated_at']);

		$rows = $this->export(self::MANAGER)['nextfleet/fleet_outages.json'];

		$this->assertCount(1, $rows);
		$this->assertSame(
			[$made['uuid'], 'workshop', 1750000000, '2031-05-06', 'Autohaus Becker', 'Brakes', self::MANAGER],
			[$rows[0]['uuid'], $rows[0]['status'], $rows[0]['started_at'], $rows[0]['expected_back'], $rows[0]['workshop'], $rows[0]['note'], $rows[0]['created_by']],
		);
		$this->assertNotNull($rows[0]['deleted_at']);
		$this->assertArrayNotHasKey('withheld', $rows[0]);
		$this->assertSame([], $this->export(self::OWNER)['nextfleet/fleet_outages.json'], 'the manager\'s, not the owner\'s');
	}

	/** What another set and the account ended: the note and who set it are not the account's own. */
	public function testAnOutageTheAccountOnlyEndedKeepsOnlyThatOnceTheGrantIsGone(): void {
		$vehicle = $this->vehicle(self::OWNER, 'B-XY 123');
		$grants = \OCP\Server::get(GrantService::class);
		[$grant] = $grants->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => self::MANAGER, 'grantee_type' => 'user', 'role' => 'manager']);
		$outages = \OCP\Server::get(OutageService::class);
		$made = $outages->set(self::OWNER, $vehicle->getUuid(), ['status' => 'defective', 'started_at_off' => 120, 'note' => 'No brakes']);
		$ended = $outages->end(self::MANAGER, $vehicle->getUuid(), $made['uuid'], $made['updated_at'], ['ended_at_off' => 120]);
		$grants->revoke(self::OWNER, $vehicle->getUuid(), $grant['uuid']);

		$this->assertSame([[
			'uuid' => $made['uuid'],
			'ended_by' => self::MANAGER,
			'ended_at' => $ended['ended_at'],
			'withheld' => 'The rest of this row belongs to a vehicle you can no longer see.',
		]], $this->export(self::MANAGER)['nextfleet/fleet_outages.json']);
	}

	/**
	 * The export runs with no request, under `occ` or a background job: it speaks the account's
	 * language.
	 */
	public function testAWithheldRowSaysWhyInTheAccountsLanguage(): void {
		\OCP\Server::get(IConfig::class)->setUserValue(self::OWNER, 'core', 'lang', 'de_DE');
		$gone = $this->vehicle(self::OWNER, 'B-XY 123');
		$grants = \OCP\Server::get(GrantService::class);
		\OCP\Server::get(TransferService::class)->transfer($gone->getUuid(), self::DRIVER);
		[$viewer] = array_values(array_filter($grants->list(self::DRIVER, $gone->getUuid()), static fn (array $grant): bool => $grant['grantee'] === self::OWNER));
		$grants->revoke(self::DRIVER, $gone->getUuid(), $viewer['uuid']);
		$kept = $this->vehicle(self::OWNER, 'B-XY 124');
		$grants->grant(self::OWNER, $kept->getUuid(), ['grantee' => self::DRIVER, 'grantee_type' => 'user', 'role' => 'driver']);
		\OCP\Server::get(TransferService::class)->transfer($kept->getUuid(), self::MANAGER);

		$withheld = array_unique(array_merge(...array_values(array_map(static fn (array $rows): array => array_column($rows, 'withheld'), $this->export(self::OWNER)))));
		sort($withheld);

		$expected = [
			'Der Rest dieser Zeile gehört zu einem Fahrzeug, das ' . self::formalOr('Sie nicht mehr sehen können.', 'du nicht mehr sehen kannst.'),
			self::formalOr('Ihr', 'Dein') . ' Zugriff auf dieses Fahrzeug zeigt den Rest dieser Zeile nicht mehr.',
		];
		sort($expected);
		$this->assertSame($expected, $withheld);
	}

	/**
	 * A former owner keeps `view`. In the app a viewer reads neither the grants (`own`) nor the
	 * recipient lists (`edit`), and the rows it wrote there now hold the new owner's choices. So
	 * the export withholds them as well. A row that names the account itself stays whole.
	 */
	public function testAFormerOwnerGetsNoGrantOrListRowAViewerCannotRead(): void {
		$vehicle = $this->vehicle(self::OWNER, 'B-XY 123');
		$uuid = $vehicle->getUuid();
		$grants = \OCP\Server::get(GrantService::class);
		$listed = $grants->grant(self::OWNER, $uuid, ['grantee' => self::DRIVER, 'grantee_type' => 'user', 'role' => 'driver']);
		[$grant] = array_values(array_filter($listed, static fn (array $grant): bool => $grant['grantee'] === self::DRIVER));
		$recipients = \OCP\Server::get(RecipientService::class);
		$recipients->add(self::OWNER, $uuid, self::DRIVER);
		$recipients->addBooking(self::OWNER, $uuid, self::DRIVER, 'user');
		\OCP\Server::get(TransferService::class)->transfer($uuid, self::MANAGER);
		$grants->grant(self::MANAGER, $uuid, ['grantee' => self::DRIVER, 'grantee_type' => 'user', 'role' => 'viewer']);

		$files = $this->export(self::OWNER);

		$access = array_column($files['nextfleet/fleet_access.json'], null, 'uuid');
		$this->assertSame(self::WITHHELD_BY_ROLE, $access[$grant['uuid']]['withheld'] ?? null, 'the new owner\'s grant to the driver');
		$this->assertArrayNotHasKey('role', $access[$grant['uuid']]);
		$this->assertSame([self::OWNER => 'viewer'], array_column($files['nextfleet/fleet_access.json'], 'role', 'grantee'), 'the account\'s own grant');
		$this->assertSame([self::OWNER], array_column($files['nextfleet/fleet_reminder_recipients.json'], 'user_id'), 'the account on the list is its own');
		$this->assertSame([self::WITHHELD_BY_ROLE], array_column($files['nextfleet/fleet_reminder_recipients.json'], 'withheld'));
		$this->assertSame([], array_column($files['nextfleet/fleet_booking_recipients.json'], 'user_id'));
		$this->assertSame([self::WITHHELD_BY_ROLE], array_column($files['nextfleet/fleet_booking_recipients.json'], 'withheld'));
	}

	/** A manager reads the reminder list; made a viewer, it no longer does, here or in the app. */
	public function testAListRowIsWholeOnlyWhileTheAccountMayEditTheVehicle(): void {
		$vehicle = $this->vehicle(self::OWNER, 'B-XY 123');
		$uuid = $vehicle->getUuid();
		$grants = \OCP\Server::get(GrantService::class);
		$grants->grant(self::OWNER, $uuid, ['grantee' => self::DRIVER, 'grantee_type' => 'user', 'role' => 'driver']);
		$grants->grant(self::OWNER, $uuid, ['grantee' => self::MANAGER, 'grantee_type' => 'user', 'role' => 'manager']);
		\OCP\Server::get(RecipientService::class)->add(self::MANAGER, $uuid, self::DRIVER);

		$managing = $this->export(self::MANAGER)['nextfleet/fleet_reminder_recipients.json'];
		$grants->grant(self::OWNER, $uuid, ['grantee' => self::MANAGER, 'grantee_type' => 'user', 'role' => 'viewer']);
		// A migrator keeps what it read of each account's role for the run.
		$this->migrator = self::migrator(new SpyLogger());
		$viewing = $this->export(self::MANAGER)['nextfleet/fleet_reminder_recipients.json'];

		$this->assertSame([self::DRIVER], array_column($managing, 'user_id'));
		$this->assertSame([], array_column($viewing, 'user_id'));
		$this->assertSame([self::WITHHELD_BY_ROLE], array_column($viewing, 'withheld'));
	}

	/**
	 * A maintenance record is the account's own doing, but what it kept for the reminder it closed
	 * is the reminder's state, which others write once their records close it too. So that part is
	 * the account's only while it may see the vehicle (Art. 15(4) GDPR). Each of the twelve holds a
	 * value, so a leak of any one shows.
	 */
	public function testAMaintenanceRecordKeepsWhatItKeptForItsReminderOnlyWhileTheAccountSeesTheVehicle(): void {
		$vehicle = $this->vehicle(self::OWNER, 'B-XY 123');
		$grants = \OCP\Server::get(GrantService::class);
		$listed = $grants->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => self::DRIVER, 'grantee_type' => 'user', 'role' => 'driver']);
		[$grant] = array_values(array_filter($listed, static fn (array $grant): bool => $grant['grantee'] === self::DRIVER));
		$oil = \OCP\Server::get(ReminderService::class)->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'oil_change', 'due_date' => '2027-03-01', 'due_odo' => 60000]);
		$record = \OCP\Server::get(MaintenanceService::class)->record(self::DRIVER, $vehicle->getUuid(), [
			'done_at' => 1802253600, 'done_at_off' => 0, 'title' => 'Oil change', 'odo' => 58500, 'closes' => $oil['uuid'],
		]);
		$kept = ['closed_due_date', 'closed_due_odo', 'closed_snoozed_until', 'closed_snoozed_off', 'closed_occurrence', 'next_snoozed_until', 'next_snoozed_off', 'handed_to', 'kept_occurrence', 'next_due_date', 'next_due_odo', 'took_back'];
		// The close leaves these seven null; a snooze, a delete and a hand-up would set them.
		$records = \OCP\Server::get(MaintenanceMapper::class);
		$row = $records->findAnyByUuid($record['uuid']);
		$row->setClosedSnoozedUntil(new \DateTime('2031-03-01'));
		$row->setClosedSnoozedOff(-300);
		$row->setNextSnoozedUntil(new \DateTime('2032-06-01'));
		$row->setNextSnoozedOff(60);
		$row->setHandedTo((int)$row->getId());
		$row->setKeptOccurrence(2);
		$row->setTookBack(true);
		$records->writeKept($row);

		[$whole] = $this->export(self::DRIVER)['nextfleet/fleet_maintenance.json'];
		$grants->revoke(self::OWNER, $vehicle->getUuid(), $grant['uuid']);
		// A new instance: one remembers what an account may, for the length of its export.
		$this->migrator = self::migrator(new SpyLogger());
		[$withheld] = $this->export(self::DRIVER)['nextfleet/fleet_maintenance.json'];

		$this->assertSame(
			['2027-03-01', 60000, '2031-03-01', -300, 1, '2032-06-01', 60, (int)$row->getId(), 2, '2028-02-10', 73500, true],
			array_map(static fn (string $column): mixed => $whole[$column], $kept),
		);
		$this->assertSame(array_fill_keys($kept, null), array_intersect_key($withheld, array_flip($kept)));
		$this->assertSame([$record['uuid'], 'Oil change', 58500], [$withheld['uuid'], $withheld['title'], $withheld['odo']]);
	}

	/**
	 * A booking the account only answered is the booker's: whole while the account may still see
	 * the vehicle, else only the answer and the span it answered (Art. 15(4) GDPR).
	 */
	public function testABookingTheAccountOnlyAnsweredKeepsOnlyTheAnswerAndItsSpanOnceTheGrantIsGone(): void {
		[$vehicle, $booking, $grant] = $this->askedBack();
		\OCP\Server::get(GrantService::class)->revoke(self::OWNER, $vehicle->getUuid(), $grant['uuid']);

		$this->assertSame([self::sorted([
			'uuid' => $booking['uuid'],
			'created_at' => $booking['created_at'],
			'starts_at' => $booking['starts_at'],
			'starts_at_off' => 120,
			'starts_at_tz' => null,
			'ends_at' => $booking['ends_at'],
			'ends_at_off' => 120,
			'ends_at_tz' => null,
			'approval' => Booking::ASKED,
			'approval_comment' => 'Which site?',
			'approval_by' => self::MANAGER,
		])], array_map(self::sorted(...), $this->export(self::MANAGER)['nextfleet/fleet_bookings.json']));
	}

	/**
	 * A vehicle in its owner's trash is one a grantee no longer sees, as every route finds it gone:
	 * their reminder on it and the booking they answered are withheld. The owner still sees their
	 * trash, so their copy of the vehicle stays whole.
	 */
	public function testAVehicleInTheTrashIsOneOnlyItsOwnerStillSees(): void {
		[$vehicle, $booking] = $this->askedBack();
		$reminder = \OCP\Server::get(ReminderService::class)->create(self::MANAGER, $vehicle->getUuid(), ['template_key' => 'oil_change', 'due_date' => '2027-03-01', 'due_odo' => 60000]);
		$this->vehicles->delete(self::OWNER, $vehicle->getUuid(), $this->vehicles->find(self::OWNER, $vehicle->getUuid())->getUpdatedAt());

		$files = $this->export(self::MANAGER);

		$this->assertSame([[
			'uuid' => $reminder['uuid'],
			'created_by' => self::MANAGER,
			'created_at' => $reminder['created_at'],
			'withheld' => 'The rest of this row belongs to a vehicle you can no longer see.',
		]], $files['nextfleet/fleet_reminders.json']);
		$this->assertSame(['approval', 'approval_by', 'approval_comment', 'created_at', 'ends_at', 'ends_at_off', 'ends_at_tz', 'starts_at', 'starts_at_off', 'starts_at_tz', 'uuid'], array_keys(self::sorted($files['nextfleet/fleet_bookings.json'][0])));
		$this->assertSame($booking['uuid'], $files['nextfleet/fleet_bookings.json'][0]['uuid']);
		[$owned] = $this->export(self::OWNER)['nextfleet/fleet_vehicles.json'];
		$this->assertSame(['B-XY 123', true], [$owned['plate'], $owned['deleted_at'] !== null]);
	}

	public function testABookingTheAccountAnsweredIsWholeWhileItSeesTheVehicle(): void {
		[, $booking] = $this->askedBack();

		[$row] = $this->export(self::MANAGER)['nextfleet/fleet_bookings.json'];

		$this->assertSame([$booking['uuid'], 'Site visit', self::DRIVER], [$row['uuid'], $row['purpose'], $row['user_id']]);
	}

	/**
	 * A booking the account made for somebody else is the driver's: their purpose, counter and
	 * notes. Once the account no longer sees the vehicle, it keeps that it made and approved it,
	 * and for when.
	 */
	public function testABookingTheAccountMadeForADriverKeepsOnlyThatOnceTheGrantIsGone(): void {
		[$vehicle, $booking, $grant] = $this->madeForTheDriver();
		\OCP\Server::get(BookingService::class)->checkOut(self::DRIVER, $vehicle->getUuid(), (string)$booking['uuid'], ['odo' => 12000, 'notes' => 'Scratch on the left door', 'at_off' => 120]);
		\OCP\Server::get(GrantService::class)->revoke(self::OWNER, $vehicle->getUuid(), $grant['uuid']);

		$this->assertSame([self::sorted([
			'uuid' => $booking['uuid'],
			'created_at' => $booking['created_at'],
			'created_by' => self::MANAGER,
			'starts_at' => $booking['starts_at'],
			'starts_at_off' => 120,
			'starts_at_tz' => null,
			'ends_at' => $booking['ends_at'],
			'ends_at_off' => 120,
			'ends_at_tz' => null,
			'approval' => Booking::APPROVED,
			'approval_comment' => null,
			'approval_by' => self::MANAGER,
		])], array_map(self::sorted(...), $this->export(self::MANAGER)['nextfleet/fleet_bookings.json']));
	}

	/**
	 * What the account stated handing the car over is its own: the counter, the level, the note
	 * and the moment. The return the driver stated is the driver's.
	 */
	public function testABookingTheAccountHandedOverKeepsItsHandoverOnceTheGrantIsGone(): void {
		[$vehicle, $booking, $grant] = $this->madeForTheDriver();
		$bookings = \OCP\Server::get(BookingService::class);
		$out = $bookings->checkOut(self::MANAGER, $vehicle->getUuid(), (string)$booking['uuid'], ['odo' => 12000, 'level' => 80, 'notes' => 'Scratch on the left door', 'at_off' => 120]);
		$bookings->checkIn(self::DRIVER, $vehicle->getUuid(), (string)$booking['uuid'], ['odo' => 12100, 'notes' => 'Washed', 'at_off' => 120]);
		\OCP\Server::get(GrantService::class)->revoke(self::OWNER, $vehicle->getUuid(), $grant['uuid']);

		[$row] = $this->export(self::MANAGER)['nextfleet/fleet_bookings.json'];

		$this->assertSame(
			[$out['out_at'], 120, 12000, 80, 'Scratch on the left door', self::MANAGER],
			[$row['out_at'], $row['out_at_off'], $row['out_odo'], $row['out_level'], $row['out_notes'], $row['out_by']],
		);
		$this->assertSame([], array_filter(array_keys($row), static fn (string $column): bool => str_starts_with($column, 'in_')));
	}

	/** Handed over by the account alone, a booking is in its export. */
	public function testABookingTheAccountOnlyHandedOverIsInItsExport(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123']);
		$this->vehicleIds[] = (int)$vehicle->getId();
		$grants = \OCP\Server::get(GrantService::class);
		$grants->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => self::DRIVER, 'grantee_type' => 'user', 'role' => 'driver']);
		$grants->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => self::MANAGER, 'grantee_type' => 'user', 'role' => 'manager']);
		$bookings = \OCP\Server::get(BookingService::class);
		$booking = $bookings->book(self::DRIVER, $vehicle->getUuid(), ['starts_at' => time() + 3600, 'starts_at_off' => 120, 'ends_at' => time() + 3 * 3600, 'ends_at_off' => 120]);
		$bookings->checkOut(self::OWNER, $vehicle->getUuid(), (string)$booking['uuid'], ['odo' => 12000, 'at_off' => 120]);
		$bookings->checkIn(self::MANAGER, $vehicle->getUuid(), (string)$booking['uuid'], ['odo' => 12100, 'at_off' => 120]);

		$this->assertSame([$booking['uuid']], array_column($this->export(self::MANAGER)['nextfleet/fleet_bookings.json'], 'uuid'));
	}

	/** The driver moves the booking, so it asks again, and the owner answers: that answer is the owner's. */
	public function testABookingTheAccountMadeKeepsNoAnswerSomebodyElseGave(): void {
		[$vehicle, $booking, $grant] = $this->madeForTheDriver();
		$bookings = \OCP\Server::get(BookingService::class);
		$moved = $bookings->change(self::DRIVER, $vehicle->getUuid(), (string)$booking['uuid'], (int)$booking['updated_at'], ['starts_at' => $booking['starts_at'], 'starts_at_off' => 120, 'ends_at' => (int)$booking['ends_at'] + 3600, 'ends_at_off' => 120]);
		$bookings->answer(self::OWNER, $vehicle->getUuid(), (string)$booking['uuid'], (int)$moved['updated_at'], Booking::ASKED, ['comment' => 'Why longer?']);
		\OCP\Server::get(GrantService::class)->revoke(self::OWNER, $vehicle->getUuid(), $grant['uuid']);

		[$row] = $this->export(self::MANAGER)['nextfleet/fleet_bookings.json'];

		$this->assertSame(['created_at', 'created_by', 'ends_at', 'ends_at_off', 'ends_at_tz', 'starts_at', 'starts_at_off', 'starts_at_tz', 'uuid'], array_keys(self::sorted($row)));
	}

	public function testABookingTheAccountMadeForADriverIsWholeWhileItSeesTheVehicle(): void {
		[, $booking] = $this->madeForTheDriver();

		[$row] = $this->export(self::MANAGER)['nextfleet/fleet_bookings.json'];

		$this->assertSame([$booking['uuid'], self::DRIVER, 'Site visit'], [$row['uuid'], $row['user_id'], $row['purpose']]);
	}

	/**
	 * Whole, but without what the app shows only the booker and the approvers: somebody else's
	 * question, which may be about the booker, and when the booker read the notice.
	 */
	public function testABookingTheAccountMadeForADriverHidesTheApproversPartOnceTheAccountNoLongerApproves(): void {
		[$vehicle, $booking, $grant] = $this->madeForTheDriver();
		$bookings = \OCP\Server::get(BookingService::class);
		$seen = $bookings->seen(self::DRIVER, $vehicle->getUuid(), (string)$booking['uuid']);
		$moved = $bookings->change(self::DRIVER, $vehicle->getUuid(), (string)$booking['uuid'], (int)$seen['updated_at'], ['starts_at' => $booking['starts_at'], 'starts_at_off' => 120, 'ends_at' => (int)$booking['ends_at'] + 3600, 'ends_at_off' => 120, 'purpose' => 'Site visit']);
		$bookings->answer(self::OWNER, $vehicle->getUuid(), (string)$booking['uuid'], (int)$moved['updated_at'], Booking::ASKED, ['comment' => 'Your licence check is overdue. Why longer?']);
		\OCP\Server::get(GrantService::class)->change(self::OWNER, $vehicle->getUuid(), $grant['uuid'], ['role' => 'driver']);

		[$row] = $this->export(self::MANAGER)['nextfleet/fleet_bookings.json'];

		$this->assertSame(['Site visit', self::OWNER, null, null], [$row['purpose'], $row['approval_by'], $row['approval_comment'], $row['seen_at']]);
	}

	/** What the account asked is its own, whether or not it still answers. */
	public function testABookingTheAccountAnsweredKeepsItsQuestionOnceTheAccountNoLongerApproves(): void {
		[$vehicle, , $grant] = $this->askedBack();
		\OCP\Server::get(GrantService::class)->change(self::OWNER, $vehicle->getUuid(), $grant['uuid'], ['role' => 'driver']);

		[$row] = $this->export(self::MANAGER)['nextfleet/fleet_bookings.json'];

		$this->assertSame(['Site visit', 'Which site?'], [$row['purpose'], $row['approval_comment']]);
	}

	/**
	 * The manager books the owner's car, which asks for approval, for the driver; making it
	 * approves it.
	 *
	 * @return array{Vehicle, array<string, mixed>, array<string, mixed>} the vehicle, the booking, the manager's grant
	 */
	private function madeForTheDriver(): array {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'booking_approval' => true]);
		$this->vehicleIds[] = (int)$vehicle->getId();
		$grants = \OCP\Server::get(GrantService::class);
		$grants->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => self::DRIVER, 'grantee_type' => 'user', 'role' => 'driver']);
		$listed = $grants->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => self::MANAGER, 'grantee_type' => 'user', 'role' => 'manager']);
		[$grant] = array_values(array_filter($listed, static fn (array $grant): bool => $grant['grantee'] === self::MANAGER));
		$bookings = \OCP\Server::get(BookingService::class);
		$start = time() + 86400;
		$booked = $bookings->book(self::MANAGER, $vehicle->getUuid(), ['user_id' => self::DRIVER, 'starts_at' => $start, 'starts_at_off' => 120, 'ends_at' => $start + 3600, 'ends_at_off' => 120, 'purpose' => 'Site visit']);

		return [$vehicle, $booked, $grant];
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed> the row by column name, so a comparison does not hang on column order
	 */
	private static function sorted(array $row): array {
		ksort($row);

		return $row;
	}

	/** A vehicle the account made and handed on shows its prices only while the account may see costs. */
	public function testAVehicleRowCarriesItsPricesOnlyWhileTheAccountMaySeeCosts(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'purchase_price' => 3200000, 'residual_est' => 1200000, 'costs_shared' => false]);
		$this->vehicleIds[] = (int)$vehicle->getId();
		\OCP\Server::get(TransferService::class)->transfer($vehicle->getUuid(), self::DRIVER);

		[$former] = $this->export(self::OWNER)['nextfleet/fleet_vehicles.json'];
		[$current] = $this->export(self::DRIVER)['nextfleet/fleet_vehicles.json'];

		$this->assertSame(['B-XY 123', null, null], [$former['plate'], $former['purchase_price'], $former['residual_est']]);
		$this->assertSame([3200000, 1200000], [$current['purchase_price'], $current['residual_est']]);
	}

	/**
	 * A unit change writes one audit row per converted row, keyed by that row's id, not the
	 * vehicle's. The owner sees the vehicle, so each is theirs whole.
	 */
	public function testTheOwnersConversionTrailIsExportedWhole(): void {
		[, $driven, $fill] = $this->converted(['plate' => 'B-XY 123']);

		$audit = self::byEntity($this->export(self::OWNER)['nextfleet/fleet_audit.json']);

		$this->assertSame((int)$driven->getId(), $audit[Audit::TRIP]['entity_id'] ?? null);
		$this->assertSame($fill, $audit[Audit::ENERGY]['entity_id'] ?? null, 'the fill-up\'s conversion is withheld');
		$this->assertSame([40000, 10567], $audit[Audit::ENERGY]['diff_json']['fields']['amount']);
	}

	/**
	 * A viewer without costs reads the amount of somebody else's fill-up but not its price, as the
	 * app shows it. So the conversion keeps the amount and loses the price. The former owner keeps
	 * `view`: the trip's conversion stays whole.
	 */
	public function testAFillUpsConversionLosesItsPriceOnceTheAccountMayNotSeeCosts(): void {
		[$vehicle, $driven] = $this->converted(['plate' => 'B-XY 123', 'costs_shared' => false], self::DRIVER);
		\OCP\Server::get(TransferService::class)->transfer($vehicle->getUuid(), self::DRIVER);

		$audit = self::byEntity($this->export(self::OWNER)['nextfleet/fleet_audit.json']);

		$this->assertSame((int)$driven->getId(), $audit[Audit::TRIP]['entity_id'] ?? null);
		$this->assertSame(['odo' => [12050, 7488], 'amount' => [40000, 10567]], $audit[Audit::ENERGY]['diff_json']['fields'] ?? null, 'a price shown to a viewer without costs');
		$this->assertArrayNotHasKey('withheld', $audit);
	}

	/** The app shows a reader without costs the price of a fill-up they entered: so does the export. */
	public function testTheConversionOfTheAccountsOwnFillUpKeepsItsPrice(): void {
		[$vehicle] = $this->converted(['plate' => 'B-XY 123', 'costs_shared' => false]);
		\OCP\Server::get(TransferService::class)->transfer($vehicle->getUuid(), self::DRIVER);

		$audit = self::byEntity($this->export(self::OWNER)['nextfleet/fleet_audit.json']);

		$this->assertSame([1799, 6810], $audit[Audit::ENERGY]['diff_json']['fields']['unit_price'] ?? null);
	}

	/**
	 * The owner's vehicle with a trip and a priced fill-up, both converted to miles and US gallons.
	 *
	 * @param array<string, mixed> $fields the vehicle's
	 * @param string $filler who enters the fill-up; the owner grants a driver `driver` first
	 * @return array{Vehicle, Trip, int} the vehicle, the trip, the fill-up's id
	 */
	private function converted(array $fields, string $filler = self::OWNER): array {
		$vehicle = $this->vehicles->create(self::OWNER, $fields);
		$this->vehicleIds[] = (int)$vehicle->getId();
		if ($filler !== self::OWNER) {
			\OCP\Server::get(GrantService::class)->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => $filler, 'grantee_type' => 'user', 'role' => 'driver']);
		}
		$driven = $this->trip(self::OWNER, $vehicle, 1750000000, 12000);
		$fill = \OCP\Server::get(EnergyService::class)->record($filler, $vehicle->getUuid(), [
			'filled_at' => 1750010000, 'filled_at_off' => 120, 'energy' => 'petrol', 'amount' => 40000, 'unit_price' => 1799, 'odo' => 12050,
		]);
		\OCP\Server::get(UnitChange::class)->change(
			self::OWNER,
			$vehicle->getUuid(),
			$this->vehicles->find(self::OWNER, $vehicle->getUuid())->getUpdatedAt(),
			['odo_unit' => 'mi', 'volume_unit' => 'us_gal', 'convert' => ['odo_unit', 'volume_unit']],
		);

		return [$vehicle, $driven, (int)\OCP\Server::get(EnergyMapper::class)->findAnyByUuid($fill['uuid'])->getId()];
	}

	/**
	 * The conversion rows of an export, by the entity each converts; a withheld row has no entity,
	 * so only their count is kept.
	 *
	 * @param list<array<string, mixed>> $audit
	 * @return array<string, mixed>
	 */
	private static function byEntity(array $audit): array {
		$rows = [];
		foreach ($audit as $row) {
			if (array_key_exists('withheld', $row)) {
				$rows['withheld'] = ($rows['withheld'] ?? 0) + 1;
			} elseif (($row['diff_json']['change'] ?? null) === UnitChange::CONVERTED) {
				$rows[$row['entity']] = $row;
			}
		}

		return $rows;
	}

	/**
	 * The driver books the owner's car, which asks for approval; the manager asks back.
	 *
	 * @return array{Vehicle, array<string, mixed>, array<string, mixed>} the vehicle, the booking, the manager's grant
	 */
	private function askedBack(): array {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'booking_approval' => true]);
		$this->vehicleIds[] = (int)$vehicle->getId();
		$grants = \OCP\Server::get(GrantService::class);
		$grants->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => self::DRIVER, 'grantee_type' => 'user', 'role' => 'driver']);
		$listed = $grants->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => self::MANAGER, 'grantee_type' => 'user', 'role' => 'manager']);
		[$grant] = array_values(array_filter($listed, static fn (array $grant): bool => $grant['grantee'] === self::MANAGER));
		$bookings = \OCP\Server::get(BookingService::class);
		$start = time() + 86400;
		$booked = $bookings->book(self::DRIVER, $vehicle->getUuid(), ['starts_at' => $start, 'starts_at_off' => 120, 'ends_at' => $start + 3600, 'ends_at_off' => 120, 'purpose' => 'Site visit']);
		$asked = $bookings->answer(self::MANAGER, $vehicle->getUuid(), (string)$booked['uuid'], (int)$booked['updated_at'], Booking::ASKED, ['comment' => 'Which site?']);

		return [$vehicle, $asked, $grant];
	}

	/** NextFleet does not restore from an export, and says so rather than failing the whole import. */
	public function testAnImportRestoresNothingAndSaysSo(): void {
		$output = new BufferedOutput();

		$this->migrator->import($this->user(self::DRIVER), $this->createMock(IImportSource::class), $output);

		$this->assertStringContainsString('does not restore', $output->fetch());
		$this->assertTrue($this->migrator->canImport($this->createMock(IImportSource::class)));
	}

	private static function migrator(SpyLogger $logger): FleetMigrator {
		return new FleetMigrator(
			\OCP\Server::get(AccountTables::class),
			\OCP\Server::get(VehicleMapper::class),
			\OCP\Server::get(AuditMapper::class),
			\OCP\Server::get(VehicleAccess::class),
			\OCP\Server::get(IFactory::class),
			\OCP\Server::get(Catalogues::class),
			$logger,
		);
	}

	/** @return array<string, list<array<string, mixed>>> each file the export wrote, decoded */
	private function export(string $uid): array {
		$destination = new class implements IExportDestination {
			/** @var array<string, string> */
			public array $files = [];

			public function addFileContents(string $path, string $content): void {
				$this->files[$path] = $content;
			}

			public function addFileAsStream(string $path, $stream): void {
				$this->files[$path] = (string)stream_get_contents($stream);
			}

			public function copyFolder(Folder $folder, string $destinationPath, ?callable $nodeFilter = null): void {
				throw new \LogicException('not expected');
			}

			public function setMigratorVersions(array $versions): void {
			}

			public function close(): void {
			}
		};

		$this->migrator->export($this->user($uid), $destination, new BufferedOutput());

		return array_map(static fn (string $json): array => json_decode($json, true, 512, JSON_THROW_ON_ERROR), $destination->files);
	}

	/** @return list<string> the app's tables in the live schema, without the server's prefix */
	private function fleetTables(): array {
		$prefix = \OCP\Server::get(IConfig::class)->getSystemValueString('dbtableprefix', 'oc_');
		$names = array_map(static fn (Table $table): string => $table->getName(), \OCP\Server::get(IDBConnection::class)->createSchema()->getTables());

		return array_values(array_map(
			static fn (string $name): string => substr($name, strlen($prefix)),
			array_filter($names, static fn (string $name): bool => str_starts_with($name, $prefix . 'fleet_')),
		));
	}

	private function user(string $uid): IUser {
		$user = \OCP\Server::get(IUserManager::class)->get($uid);
		$this->assertNotNull($user);

		return $user;
	}

	private function vehicle(string $owner, string $plate): Vehicle {
		$vehicle = $this->vehicles->create($owner, ['plate' => $plate]);
		$this->vehicleIds[] = (int)$vehicle->getId();

		return $vehicle;
	}

	private function trip(string $author, Vehicle $vehicle, int $startedAt, int $endOdo): Trip {
		return $this->trips->record($author, $vehicle->getUuid(), [
			'started_at' => $startedAt,
			'started_at_off' => 120,
			'ended_at' => $startedAt + 3600,
			'ended_at_off' => 120,
			'end_odo' => $endOdo,
			'category' => Trip::BUSINESS,
		]);
	}
}
