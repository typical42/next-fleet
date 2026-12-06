<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use Doctrine\DBAL\Schema\Table;
use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Db\AccountTables;
use OCA\NextFleet\Db\Audit;
use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\MaintenanceMapper;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\TripMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Service\Account\GrantService;
use OCA\NextFleet\Service\Account\TransferService;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\ExpenseService;
use OCA\NextFleet\Service\Entries\MaintenanceService;
use OCA\NextFleet\Service\Entries\TripService;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Reminders\RecipientService;
use OCA\NextFleet\Service\Reminders\ReminderService;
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
	private const OWNER = 'nextfleet-test-export-owner';
	private const DRIVER = 'nextfleet-test-export-driver';
	private const MANAGER = 'nextfleet-test-export-manager';
	private const ACCOUNTS = [self::OWNER, self::DRIVER, self::MANAGER];
	private const TABLES = [
		'fleet_vehicles', 'fleet_access', 'fleet_odo_readings', 'fleet_trips', 'fleet_energy', 'fleet_maintenance', 'fleet_expenses',
		'fleet_reminders', 'fleet_reminder_receipts', 'fleet_reminder_recipients', 'fleet_documents', 'fleet_audit', 'fleet_bookings',
	];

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

	/**
	 * A maintenance record is the account's own doing, but what it kept for the reminder it closed
	 * is the reminder's state, which others write once their records close it too. So that part is
	 * the account's only while it may see the vehicle (Art. 15(4) GDPR). Each of the ten holds a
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
		$kept = ['closed_due_date', 'closed_due_odo', 'closed_snoozed_until', 'closed_occurrence', 'next_snoozed_until', 'handed_to', 'kept_occurrence', 'next_due_date', 'next_due_odo', 'took_back'];
		// The close leaves these five null; a snooze, a delete and a hand-up would set them.
		$records = \OCP\Server::get(MaintenanceMapper::class);
		$row = $records->findAnyByUuid($record['uuid']);
		$row->setClosedSnoozedUntil(new \DateTime('2031-03-01'));
		$row->setNextSnoozedUntil(new \DateTime('2032-06-01'));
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
			['2027-03-01', 60000, '2031-03-01', 1, '2032-06-01', (int)$row->getId(), 2, '2028-02-10', 73500, true],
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
			'ends_at' => $booking['ends_at'],
			'ends_at_off' => 120,
			'approval' => Booking::ASKED,
			'approval_comment' => 'Which site?',
			'approval_by' => self::MANAGER,
		])], array_map(self::sorted(...), $this->export(self::MANAGER)['nextfleet/fleet_bookings.json']));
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
			'ends_at' => $booking['ends_at'],
			'ends_at_off' => 120,
			'approval' => Booking::APPROVED,
			'approval_comment' => null,
			'approval_by' => self::MANAGER,
		])], array_map(self::sorted(...), $this->export(self::MANAGER)['nextfleet/fleet_bookings.json']));
	}

	/** The driver moves the booking, so it asks again, and the owner answers: that answer is the owner's. */
	public function testABookingTheAccountMadeKeepsNoAnswerSomebodyElseGave(): void {
		[$vehicle, $booking, $grant] = $this->madeForTheDriver();
		$bookings = \OCP\Server::get(BookingService::class);
		$moved = $bookings->change(self::DRIVER, $vehicle->getUuid(), (string)$booking['uuid'], (int)$booking['updated_at'], ['starts_at' => $booking['starts_at'], 'starts_at_off' => 120, 'ends_at' => (int)$booking['ends_at'] + 3600, 'ends_at_off' => 120]);
		$bookings->answer(self::OWNER, $vehicle->getUuid(), (string)$booking['uuid'], (int)$moved['updated_at'], Booking::ASKED, ['comment' => 'Why longer?']);
		\OCP\Server::get(GrantService::class)->revoke(self::OWNER, $vehicle->getUuid(), $grant['uuid']);

		[$row] = $this->export(self::MANAGER)['nextfleet/fleet_bookings.json'];

		$this->assertSame(['created_at', 'created_by', 'ends_at', 'ends_at_off', 'starts_at', 'starts_at_off', 'uuid'], array_keys(self::sorted($row)));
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
			\OCP\Server::get(TripMapper::class),
			\OCP\Server::get(VehicleAccess::class),
			\OCP\Server::get(IFactory::class)->get(Application::APP_ID),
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
