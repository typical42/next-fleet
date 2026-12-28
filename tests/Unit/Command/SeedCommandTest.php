<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Command;

use OCA\NextFleet\Command\SeedCommand;
use OCA\NextFleet\Command\SeedPapers;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\AuditMapper;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Db\OutageMapper;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Db\ReminderRecipientMapper;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Service\Account\GrantService;
use OCA\NextFleet\Service\Account\SyncEpoch;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\DocumentService;
use OCA\NextFleet\Service\Entries\EnergyService;
use OCA\NextFleet\Service\Entries\ExpenseService;
use OCA\NextFleet\Service\Entries\MaintenanceService;
use OCA\NextFleet\Service\Entries\OdometerService;
use OCA\NextFleet\Service\Entries\OutageService;
use OCA\NextFleet\Service\Entries\TripService;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Pool\BudgetService;
use OCA\NextFleet\Service\Pool\CostCentreLinks;
use OCA\NextFleet\Service\Pool\CostCentreService;
use OCA\NextFleet\Service\Reminders\BookingNotices;
use OCA\NextFleet\Service\Reminders\BudgetWarnings;
use OCA\NextFleet\Service\Reminders\GrantNotices;
use OCA\NextFleet\Service\Reminders\NotificationService;
use OCA\NextFleet\Service\Reminders\RecipientService;
use OCA\NextFleet\Service\Reminders\ReminderService;
use OCA\NextFleet\Service\Units\MoneyRows;
use OCA\NextFleet\Service\Units\UnitDefaults;
use OCA\NextFleet\Service\Units\UnitRows;
use OCA\NextFleet\Tests\Stub\RegisteredProfiles;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The demo fleet, written through the same service the sheet writes through: what it invents has
 * to be a fleet the app itself could have been given.
 */
class SeedCommandTest extends TestCase {
	private const OWNER = 'alice';
	private const DRIVER = 'bob';
	private const SECOND = 'cara';
	private const ACCOUNTS = [self::OWNER, self::DRIVER, self::SECOND];

	/**
	 * The vehicles that each measure in their own way, by plate: counter, volume, gas and consumption
	 * unit, currency and country.
	 */
	private const MEASURED = [
		'NF-SD 801' => ['mi', 'us_gal', 'kg', 'mpg_us', 'USD', 'generic'],
		'NF-SL 802' => ['mi', 'l', 'kg', 'mpg_uk', 'GBP', 'generic'],
		'NF-SC 803' => ['km', 'l', 'kg', 'mpg_uk', 'CAD', 'generic'],
		'NF-SO 804' => ['km', 'l', 'kg', 'km_l', 'JPY', 'generic'],
		self::IMPORTED => ['mi', 'l', 'kg', 'l_100km', 'EUR', 'de'],
	];

	/** The car brought in from abroad, still counting miles under German law. */
	private const IMPORTED = 'NF-SM 805';

	/** The vehicles the mapper was handed, in the order the command wrote them. @var list<Vehicle> */
	private array $written = [];
	/** The ones a read still reaches, by uuid. @var array<string, Vehicle> */
	private array $live = [];
	/** Every reading the odometer was asked to record, by vehicle uuid. @var array<string, list<array<string, int>>> */
	private array $recorded = [];
	/** Every reminder the command planned, by vehicle uuid. @var array<string, list<array<string, mixed>>> */
	private array $planned = [];
	private int $nextId = 1;
	/**
	 * Every cost Entry the command wrote, as the sheet would have posted it.
	 *
	 * @var list<array{kind: string, plate: string, fields: array<string, mixed>}>
	 */
	private array $costs = [];

	private IUserManager&MockObject $users;
	private VehicleMapper&MockObject $mapper;
	private OdometerService&MockObject $odometer;
	private EnergyService&MockObject $energy;
	private MaintenanceService&MockObject $maintenance;
	private ExpenseService&MockObject $expenses;
	private ReminderService&MockObject $reminders;
	private TripService&MockObject $trips;
	private GrantService&MockObject $grants;
	private BookingService&MockObject $bookings;
	/** Every trip the command wrote: who entered it, on which plate, and the fields. @var list<array{by: string, plate: string, fields: array<string, mixed>}> */
	private array $driven = [];
	/**
	 * Every booking the command made, by its uuid: who made it, on which plate, and what each step
	 * sent.
	 *
	 * @var array<string, array{by: string, plate: string, booked: array<string, mixed>, out?: array<string, mixed>, in?: array<string, mixed>}>
	 */
	private array $handed = [];
	/** Every outage the command set, in order. @var list<array{plate: string, started_at: int, ended_at: ?int}> */
	private array $outOfUse = [];

	protected function setUp(): void {
		$this->written = [];
		$this->recorded = [];
		$this->planned = [];
		$this->costs = [];
		$this->driven = [];
		$this->nextId = 1;

		$this->users = $this->createMock(IUserManager::class);
		// Whatever the case, as the database backend finds a uid.
		$this->users->method('userExists')->willReturnCallback(
			static fn (string $userId): bool => in_array(strtolower($userId), self::ACCOUNTS, true),
		);
		$this->users->method('get')->willReturnCallback(function (string $name): ?IUser {
			$uid = in_array(strtolower($name), self::ACCOUNTS, true) ? strtolower($name) : null;
			if ($uid === null) {
				return null;
			}
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);

			return $user;
		});

		$this->mapper = $this->createMock(VehicleMapper::class);
		$this->mapper->method('insert')->willReturnCallback(function (Vehicle $vehicle): Vehicle {
			// The identity is the base mapper's (BaseMapperTest); without it the command has
			// no uuid to hang the readings off.
			$vehicle->setId($this->nextId);
			$vehicle->setUuid('0195e2f1-0000-4000-8000-00000000000' . $this->nextId++);
			$this->written[] = $vehicle;

			return $vehicle;
		});
		$this->mapper->method('findAllVisible')->willReturnCallback(fn (): array => $this->written);

		$this->odometer = $this->createMock(OdometerService::class);
		$this->odometer->method('record')->willReturnCallback(
			function (string $userId, string $uuid, array $fields): OdoReading {
				$this->recorded[$uuid][] = $fields;

				return new OdoReading();
			},
		);
		$this->energy = $this->createMock(EnergyService::class);
		$this->energy->method('record')->willReturnCallback($this->cost('energy'));
		$this->maintenance = $this->createMock(MaintenanceService::class);
		$this->maintenance->method('record')->willReturnCallback($this->cost('maintenance'));
		$this->expenses = $this->createMock(ExpenseService::class);
		$this->expenses->method('record')->willReturnCallback($this->cost('expense'));
		$this->reminders = $this->createMock(ReminderService::class);
		$this->reminders->method('create')->willReturnCallback(
			function (string $userId, string $uuid, array $fields): array {
				$this->planned[$uuid][] = $fields;

				return $fields;
			},
		);
		$this->trips = $this->createMock(TripService::class);
		$this->trips->method('record')->willReturnCallback(
			function (string $userId, string $uuid, array $fields): Trip {
				$this->driven[] = ['by' => $userId, 'plate' => $this->plateOf($uuid), 'fields' => $fields];

				return new Trip();
			},
		);
		$this->grants = $this->createMock(GrantService::class);
		$this->bookings = $this->createMock(BookingService::class);
		$this->handed = [];
		$this->bookings->method('book')->willReturnCallback(
			function (string $userId, string $uuid, array $fields): array {
				$booking = 'booking-' . count($this->handed);
				$this->handed[$booking] = ['by' => $userId, 'plate' => $this->plateOf($uuid), 'booked' => $fields];

				return ['uuid' => $booking];
			},
		);
		foreach (['checkOut' => 'out', 'checkIn' => 'in'] as $method => $moment) {
			$this->bookings->method($method)->willReturnCallback(
				function (string $userId, string $uuid, string $booking, array $fields) use ($moment): array {
					$this->handed[$booking][$moment] = $fields;

					return ['uuid' => $booking];
				},
			);
		}
	}

	/** @return \Closure(string, string, array<string, mixed>): array<string, mixed> */
	private function cost(string $kind): \Closure {
		return function (string $userId, string $uuid, array $fields) use ($kind): array {
			$this->costs[] = ['kind' => $kind, 'plate' => $this->plateOf($uuid), 'fields' => $fields];

			// A paper links to a maintenance record by the uuid its write answered.
			return $fields + ['uuid' => '0195e2f1-0000-4000-8000-' . str_pad((string)count($this->costs), 12, '0', STR_PAD_LEFT)];
		};
	}

	private function plateOf(string $uuid): string {
		foreach ($this->written as $vehicle) {
			if ($vehicle->getUuid() === $uuid) {
				return (string)$vehicle->getPlate();
			}
		}
		$this->fail('a cost on a vehicle the command did not write: ' . $uuid);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function costsOf(string $kind, ?string $plate = null): array {
		$fields = [];
		foreach ($this->costs as $cost) {
			if ($cost['kind'] === $kind && ($plate === null || $cost['plate'] === $plate)) {
				$fields[] = $cost['fields'];
			}
		}

		return $fields;
	}

	/**
	 * The bookings ahead: every one the command made but the Handovers it took itself, which it
	 * checked out at once.
	 *
	 * @return list<array{by: string, plate: string, booked: array<string, mixed>, out?: array<string, mixed>, in?: array<string, mixed>}>
	 */
	private function bookedAhead(): array {
		return array_values(array_filter($this->handed, static fn (array $booking): bool => !isset($booking['out'])));
	}

	/** What the command wrote, by plate. @return array<string, Vehicle> */
	private function fleet(): array {
		$byPlate = [];
		foreach ($this->written as $vehicle) {
			$byPlate[(string)$vehicle->getPlate()] = $vehicle;
		}

		return $byPlate;
	}

	/**
	 * The seeding account reads American, so a unit the fleet does not state would come out in
	 * miles or gallons (UnitDefaults).
	 *
	 * @param string $setting the jurisdiction the seeding account has chosen for itself
	 * @param int $tick how many seconds pass between two reads of the clock
	 */
	private function tester(string $setting = 'de', ?RecipientService $recipients = null, int $tick = 0): CommandTester {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			static fn (string $uid, string $app, string $key): string => $app === 'core' ? 'en_US' : $setting,
		);

		$access = $this->createMock(VehicleAccess::class);
		$access->method('may')->willReturn(true);
		$access->method('operations')->willReturn(['view', 'log', 'edit', 'delete', 'own', 'costs']);
		$access->method('reachable')->willReturn([]);

		$time = $this->createMock(ITimeFactory::class);
		$now = 1767225600;
		$time->method('getTime')->willReturnCallback(static function () use (&$now, $tick): int {
			$now += $tick;

			return $now;
		});

		// The real service and registration list: the invented fleet must pass the validation and
		// take the country defaults every other write does. It is only created, never updated, so
		// nothing reaches the audit trail or an update's transaction.
		$fleet = new VehicleService(
			$this->mapper,
			$access,
			new VehicleGate($this->mapper, $access, $this->users),
			$config,
			$this->createMock(AuditMapper::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(ReminderRecipientMapper::class),
			$this->createMock(ReminderMapper::class),
			$this->createMock(NotificationService::class),
			$this->createMock(GrantNotices::class),
			$this->createMock(BookingNotices::class),
			$this->createMock(BookingMapper::class),
			$this->createMock(BookingService::class),
			$time,
			$this->users,
			$this->createMock(MoneyRows::class),
			$this->createMock(AccessMapper::class),
			$this->createMock(SyncEpoch::class),
			$this->createMock(CostCentreLinks::class),
			$this->createMock(UnitRows::class),
			new UnitDefaults($config, $this->createMock(IFactory::class), $this->users, RegisteredProfiles::jurisdictions()),
			$this->createMock(OutageMapper::class),
			$this->createMock(OutageService::class),
		);

		return new CommandTester(new SeedCommand(
			$this->users,
			$fleet,
			$this->odometer,
			$this->energy,
			$this->maintenance,
			$this->expenses,
			$this->reminders,
			$this->trips,
			$this->grants,
			$this->bookings,
			$this->centres(),
			$recipients ?? $this->createMock(RecipientService::class),
			$this->createMock(DocumentService::class),
			// SeedTest reads the trips and the papers back for real.
			$this->createMock(SeedPapers::class),
			$time,
			$this->createMock(BudgetService::class),
			$this->createMock(BudgetWarnings::class),
			$this->outages(),
		));
	}

	/** Each outage answers with what its end names; SeedTest reads them back for real. */
	private function outages(): OutageService&MockObject {
		$outages = $this->createMock(OutageService::class);
		$outages->method('set')->willReturnCallback(function (string $userId, string $uuid, array $fields): array {
			$this->outOfUse[] = ['plate' => $this->plateOf($uuid), 'started_at' => $fields['started_at'], 'ended_at' => null];

			return ['uuid' => (string)array_key_last($this->outOfUse), 'updated_at' => 1];
		});
		$outages->method('end')->willReturnCallback(function (string $userId, string $uuid, string $outage, int $updatedAt, array $fields): array {
			$this->outOfUse[(int)$outage]['ended_at'] = $fields['ended_at'];

			return ['uuid' => $outage];
		});

		return $outages;
	}

	/** The breakdown ends as the workshop begins, also when the clock moves on between the writes. */
	public function testThePassatsOutagesMeetWhileTheClockTicks(): void {
		$tester = $this->tester(tick: 1);

		$this->assertSame(0, $tester->execute(['user' => self::OWNER]), $tester->getDisplay());
		[$breakdown, $workshop] = array_values(array_filter($this->outOfUse, static fn (array $one): bool => $one['plate'] === 'NF-DE 100'));
		$this->assertSame($breakdown['ended_at'], $workshop['started_at']);
		$this->assertStringContainsString('and 4 outages for', $tester->getDisplay());
	}

	/** An owner's list with nothing in it yet: each cost centre the seed adds is answered by its code. */
	private function centres(): CostCentreService&MockObject {
		$centres = $this->createMock(CostCentreService::class);
		$centres->method('create')->willReturnCallback(static fn (string $userId, array $fields): array => [
			'uuid' => 'cost-centre-' . (string)$fields['code'],
			'user_id' => $userId,
			'code' => (string)$fields['code'],
			'name' => (string)$fields['name'],
			'archived' => false,
			'created_at' => 1,
			'updated_at' => 1,
		]);

		return $centres;
	}

	/** The name `occ` lists it under, which docs/development.md#testing names too. */
	public function testIsCalledNextfleetSeed(): void {
		$command = new SeedCommand(
			$this->users,
			$this->createMock(VehicleService::class),
			$this->odometer,
			$this->energy,
			$this->maintenance,
			$this->expenses,
			$this->reminders,
			$this->trips,
			$this->grants,
			$this->bookings,
			$this->createMock(CostCentreService::class),
			$this->createMock(RecipientService::class),
			$this->createMock(DocumentService::class),
			$this->createMock(SeedPapers::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(BudgetService::class),
			$this->createMock(BudgetWarnings::class),
			$this->outages(),
		);

		$this->assertSame('nextfleet:seed', $command->getName());
	}

	/**
	 * A uid nobody has is a typo, and seeding it would write a demo fleet no screen can reach.
	 */
	public function testAUserThatDoesNotExistIsRefusedBeforeAnythingIsWritten(): void {
		$this->mapper->expects($this->never())->method('insert');

		$tester = $this->tester();

		$this->assertSame(1, $tester->execute(['user' => 'nobody']));
		$this->assertStringContainsString('nobody', $tester->getDisplay());
	}

	/** Without an account to give access to, the fleet is the owner's alone. */
	public function testWithoutAnAccountToGrantNobodyIsGranted(): void {
		$this->grants->expects($this->never())->method('grant');

		$this->assertSame(0, $this->tester()->execute(['user' => self::OWNER]));
		$this->assertSame([self::OWNER], array_values(array_unique(array_column($this->driven, 'by'))));
		// Not even a handover: bookings show only on a vehicle somebody else may drive.
		$this->assertSame([], $this->handed);
	}

	/**
	 * `--grant-to` makes the Passat a car two people use: the account drives it, and one of its
	 * trips is theirs, so the timeline and the Fahrtenbuch have somebody else to name.
	 */
	public function testTheAccountItIsAskedToGrantDrivesThePassat(): void {
		$tester = $this->tester();
		$granted = [];
		$this->grants->method('grant')->willReturnCallback(
			function (string $userId, string $uuid, array $fields) use (&$granted): array {
				$this->assertSame(self::OWNER, $userId);
				$this->assertSame(['grantee' => self::DRIVER, 'grantee_type' => 'user', 'role' => 'driver'], array_diff_key($fields, ['take_now' => true]));
				$granted[] = [$this->plateOf($uuid), $fields['take_now']];

				return [];
			},
		);

		$this->assertSame(0, $tester->execute(['user' => self::OWNER, '--grant-to' => [self::DRIVER]]), $tester->getDisplay());
		// And the Volvo, whose costs the owner keeps from drivers, so the switch has a car to show
		// on - and where this driver asks for each Take it now.
		// And the vehicles that measure in their own units, so their bookings show the handovers.
		$this->assertSame([['NF-DE 100', true], ['NF-PH 200', false], ...array_map(static fn (string $plate): array => [$plate, true], array_keys(self::MEASURED))], $granted);
		$this->assertFalse($this->fleet()['NF-PH 200']->sharesCosts());
		$this->assertTrue($this->fleet()['NF-DE 100']->sharesCosts());

		$theirs = array_values(array_filter($this->driven, static fn (array $trip): bool => $trip['by'] === self::DRIVER));
		$this->assertCount(1, $theirs);
		$this->assertSame('NF-DE 100', $theirs[0]['plate']);
		// It sets off where the owner's last Reading left the counter, so no Gap opens before it.
		$this->assertSame(max(array_column($this->readOn('NF-DE 100'), 'value')), $theirs[0]['fields']['start_odo']);
		$this->assertStringContainsString(self::DRIVER, $tester->getDisplay());
	}

	/**
	 * A booking of theirs, so the Bookings section and the overview have a pool to show: the
	 * Passat tomorrow from 09:00 to 12:00 in Berlin. The clock reads 01:00 on 2026-01-01 there
	 * (CET, +60 minutes), so tomorrow 09:00 is 08:00 UTC on the 2nd. And the Volvo from 14:00 to
	 * 17:00, which waits for the owner's answer. The owner booked the Volvo for them from 18:00 to
	 * 20:00, so the account is never booked twice at once.
	 */
	public function testTheAccountItIsAskedToGrantBooksThePassatTomorrowMorningAndAsksForTheVolvo(): void {
		$tester = $this->tester();

		$this->assertSame(0, $tester->execute(['user' => self::OWNER, '--grant-to' => [self::DRIVER]]), $tester->getDisplay());
		$booked = array_map(
			static fn (array $booking): array => [$booking['by'], $booking['booked']['user_id'] ?? null, $booking['plate'], $booking['booked']['starts_at'], $booking['booked']['starts_at_off'], $booking['booked']['ends_at'], $booking['booked']['ends_at_off']],
			$this->bookedAhead(),
		);
		$this->assertSame([
			[self::DRIVER, null, 'NF-DE 100', 1767340800, 60, 1767351600, 60],
			[self::DRIVER, null, 'NF-PH 200', 1767358800, 60, 1767369600, 60],
			[self::OWNER, self::DRIVER, 'NF-PH 200', 1767373200, 60, 1767380400, 60],
		], $booked);
	}

	/**
	 * The Volvo is the pool car: it follows the owner's default, which the seed turns on before the
	 * first booking, so the request waits. The Passat says Never.
	 */
	public function testThePoolCarFollowsTheOwnersDefaultAndThePassatNeverAsks(): void {
		$tester = $this->tester();

		$this->assertSame(0, $tester->execute(['user' => self::OWNER, '--grant-to' => [self::DRIVER]]), $tester->getDisplay());
		$this->assertSame(Vehicle::APPROVAL_DEFAULT, $this->fleet()['NF-PH 200']->approvalRule());
		$this->assertSame(Vehicle::APPROVAL_NEVER, $this->fleet()['NF-DE 100']->approvalRule());
	}

	/**
	 * The default it turns on is the account's, so the admin is told that it reaches a real vehicle
	 * beside the demo ones.
	 */
	public function testTheOutputSaysTheDefaultIsOnForAllTheAccountsVehicles(): void {
		$tester = $this->tester();

		$this->assertSame(0, $tester->execute(['user' => self::OWNER, '--grant-to' => [self::DRIVER]]), $tester->getDisplay());
		$this->assertStringContainsString(
			'"Bookings need approval" is now on for all of ' . self::OWNER . '\'s vehicles that follow the default, not only the demo ones.',
			$tester->getDisplay(),
		);
	}

	/**
	 * A second account shares only the pool car and may take it at once; the owner books it for
	 * them, the last one named.
	 */
	public function testASecondAccountSharesThePoolCarAndIsBookedFor(): void {
		$tester = $this->tester();
		$granted = [];
		$this->grants->method('grant')->willReturnCallback(
			function (string $userId, string $uuid, array $fields) use (&$granted): array {
				$granted[] = [$fields['grantee'], $this->plateOf($uuid), $fields['take_now']];

				return [];
			},
		);

		$this->assertSame(0, $tester->execute(['user' => self::OWNER, '--grant-to' => [self::DRIVER, self::SECOND]]), $tester->getDisplay());
		$bookedFor = [];
		foreach ($this->bookedAhead() as $booking) {
			if (isset($booking['booked']['user_id'])) {
				$bookedFor[] = [$booking['by'], $booking['booked']['user_id'], $booking['plate']];
			}
		}
		$this->assertSame([
			[self::DRIVER, 'NF-DE 100', true],
			[self::DRIVER, 'NF-PH 200', false],
			...array_map(static fn (string $plate): array => [self::DRIVER, $plate, true], array_keys(self::MEASURED)),
			[self::SECOND, 'NF-PH 200', true],
		], $granted);
		$this->assertSame([[self::OWNER, self::SECOND, 'NF-PH 200']], $bookedFor);
	}

	/** On the pool car's notice list, the owner hears of everything and each driver only of a take. */
	public function testThePoolCarsNoticeListHearsPerRow(): void {
		$recipients = $this->createMock(RecipientService::class);
		$heard = [];
		$recipients->method('addBooking')->willReturnCallback(
			function (string $userId, string $uuid, mixed $recipient, mixed $type, mixed $events) use (&$heard): array {
				$heard[] = [$this->plateOf($uuid), $recipient, $type, $events];

				return [];
			},
		);
		$tester = $this->tester(recipients: $recipients);

		$this->assertSame(0, $tester->execute(['user' => self::OWNER, '--grant-to' => [self::DRIVER, self::SECOND]]), $tester->getDisplay());
		$this->assertSame([
			['NF-PH 200', self::OWNER, 'user', Vehicle::NOTICES],
			['NF-PH 200', self::DRIVER, 'user', [Vehicle::NOTICE_TAKEN]],
			['NF-PH 200', self::SECOND, 'user', [Vehicle::NOTICE_TAKEN]],
		], $heard);
	}

	/** One to drive the Passat and one to share the pool car: a third has nothing to show. */
	public function testAThirdAccountIsRefusedBeforeAnythingIsWritten(): void {
		$this->mapper->expects($this->never())->method('insert');

		$tester = $this->tester();

		$this->assertSame(1, $tester->execute(['user' => self::OWNER, '--grant-to' => [self::DRIVER, self::SECOND, 'carl']]));
		$this->assertStringContainsString('at most 2', $tester->getDisplay());
	}

	/**
	 * Nobody, or the owner, whom GrantService refuses: either would stop the run with the fleet
	 * half written, so it is refused before anything is.
	 */
	#[DataProvider('accountsNobodyCanBeGranted')]
	public function testAnAccountThatCannotBeGrantedIsRefusedBeforeAnythingIsWritten(string $account): void {
		$this->mapper->expects($this->never())->method('insert');

		$tester = $this->tester();

		$this->assertSame(1, $tester->execute(['user' => self::OWNER, '--grant-to' => [$account]]));
		$this->assertStringContainsString($account, $tester->getDisplay());
	}

	/**
	 * The same account twice would get the pool car twice: the second grant only re-roles the
	 * first, and the pool would have one driver where the run said two.
	 */
	public function testTheSameAccountTwiceIsRefusedBeforeAnythingIsWritten(): void {
		$this->mapper->expects($this->never())->method('insert');

		$tester = $this->tester();

		$this->assertSame(1, $tester->execute(['user' => self::OWNER, '--grant-to' => [self::DRIVER, 'Bob']]));
		$this->assertStringContainsString('Bob', $tester->getDisplay());
	}

	/**
	 * Sharing off, or "share only with group members" and no group in common: GrantService refuses
	 * the grant only after the fleet is written. The fleet stays, nothing is written in the
	 * driver's name, and the run says why in a sentence instead of a stack trace.
	 */
	public function testAGrantTheSharingSettingsRefuseIsExplainedAfterTheFleetIsWritten(): void {
		$tester = $this->tester();
		$this->grants->method('grant')->willThrowException(new \InvalidArgumentException('grantee is no user you may grant to'));

		$this->assertSame(1, $tester->execute(['user' => self::OWNER, '--grant-to' => [self::DRIVER]]));
		$this->assertSame([], $this->bookedAhead());

		$this->assertNotEmpty($this->written);
		$this->assertSame([self::OWNER], array_values(array_unique(array_column($this->driven, 'by'))));
		$this->assertStringContainsString('Seeded', $tester->getDisplay());
		$this->assertStringContainsString('sharing settings', $tester->getDisplay());
		$this->assertStringContainsString(self::DRIVER, $tester->getDisplay());
	}

	/** @return array<string, array{string}> */
	public static function accountsNobodyCanBeGranted(): array {
		return ['no such account' => ['nobody'], 'the owner' => [self::OWNER], 'the owner, spelt otherwise' => ['Alice']];
	}

	/**
	 * The fleet is one user's, and every row of it passes the validation a request passes -
	 * the service is the real one, so a vehicle_type or a plate the app would refuse fails here.
	 */
	public function testTheFleetIsWrittenForTheUserItWasAskedFor(): void {
		$tester = $this->tester();

		$this->assertSame(0, $tester->execute(['user' => self::OWNER]));
		$this->assertNotEmpty($this->written);
		foreach ($this->written as $vehicle) {
			$this->assertSame(self::OWNER, $vehicle->getUserId());
			$this->assertSame(self::OWNER, $vehicle->getCreatedBy());
			$this->assertNotEmpty((string)$vehicle->getPlate(), 'a demo vehicle without a plate');
			$this->assertStringContainsString((string)$vehicle->getPlate(), $tester->getDisplay());
		}
	}

	/**
	 * The rows that are awkward on purpose (docs/development.md#testing): a counter that is not
	 * kilometres, and a plug-in hybrid, which is the vehicle `energy_types` exists for
	 * (docs/architecture.md#data-model).
	 */
	public function testTheFleetHoldsTheVehiclesThatAreAwkwardOnPurpose(): void {
		$this->tester()->execute(['user' => self::OWNER]);
		$units = [];
		$hybrids = [];
		foreach ($this->written as $vehicle) {
			$units[] = $vehicle->getOdoUnit();
			if ($vehicle->getEngine() === 'hybrid') {
				$hybrids[] = $vehicle->getEnergyTypes();
			}
		}

		$this->assertContains('h', $units, 'nothing in the demo fleet is counted in hours');
		$this->assertContains(['petrol', 'electric'], $hybrids);
	}

	/**
	 * One vehicle as left after the four-field create
	 * (docs/ui.md#details-that-decide-whether-it-feels-easy): no identity, no age, no capacity. The
	 * "complete this vehicle" hint (src/utils/complete.js) and the E2E need one.
	 */
	public function testTheFleetHoldsOneVehicleTheHintHasSomethingToAskAbout(): void {
		$this->tester()->execute(['user' => self::OWNER]);

		$asked = [];
		foreach ($this->written as $vehicle) {
			if ($this->missingFrom($vehicle) !== []) {
				$asked[(string)$vehicle->getPlate()] = $this->missingFrom($vehicle);
			}
		}

		$this->assertSame(
			['NF-NE 600' => ['vin', 'first_reg', 'tank_ml']],
			$asked,
			'the demo fleet asks about the wrong vehicles',
		);
	}

	/**
	 * What the hint would ask this vehicle, by the overview's rule (src/utils/complete.js). Written
	 * out here because the rule is the frontend's and the fleet this command's; the two must agree.
	 *
	 * @return list<string>
	 */
	private function missingFrom(Vehicle $vehicle): array {
		$capacity = [
			'petrol' => 'tank_ml',
			'diesel' => 'tank_ml',
			'lpg' => 'tank_ml',
			'electric' => 'battery_wh',
		];
		$asked = ['vin' => $vehicle->getVin(), 'first_reg' => $vehicle->getFirstReg()];
		foreach (array_intersect($vehicle->getEnergyTypes() ?? [], array_keys($capacity)) as $energy) {
			$asked[$capacity[$energy]] = $capacity[$energy] === 'tank_ml' ? $vehicle->getTankMl() : $vehicle->getBatteryWh();
		}
		$asked['currency'] = $vehicle->getCurrency();

		return array_keys(array_filter($asked, static fn (mixed $value): bool => $value === null));
	}

	/** All three of docs/architecture.md's lifecycles, because the overview treats each one differently. */
	public function testTheFleetHoldsOneVehicleOfEachLifecycle(): void {
		$this->tester()->execute(['user' => self::OWNER]);
		$lifecycles = array_map(
			static fn (Vehicle $vehicle): string => $vehicle->getLifecycle(),
			$this->written,
		);

		$this->assertSame(['active', 'disposed', 'laid_up'], array_values(array_unique(
			$this->sorted($lifecycles),
		)));
	}

	/**
	 * The fill-ups the consumption rules exist for (docs/architecture.md#numbers-consumption-cost-emissions):
	 * a partial one that is summed into its segment, and one after a fill-up nobody recorded,
	 * whose segment yields no number.
	 */
	public function testTheFillUpsHoldAPartialAndAMissedPrevious(): void {
		$this->tester()->execute(['user' => self::OWNER]);
		$fills = $this->costsOf('energy');

		$this->assertNotEmpty(array_filter($fills, static fn (array $fill): bool => $fill['full_tank'] === false));
		$this->assertNotEmpty(array_filter($fills, static fn (array $fill): bool => ($fill['missed_previous'] ?? false) === true));
		foreach ($fills as $fill) {
			// The service stores an absent flag as false; "on" is the sheet's default, not the DB's.
			$this->assertIsBool($fill['full_tank'], 'a fill-up that does not say whether it was full');
		}
	}

	/**
	 * The plug-in hybrid takes both its energies, and charges at home and in public - DC among the
	 * public ones - so its header has two figures and the wall-side one to show.
	 */
	public function testTheHybridFillsBothEnergiesAndChargesAtHomeAndInPublic(): void {
		$this->tester()->execute(['user' => self::OWNER]);
		$fills = $this->costsOf('energy', 'NF-PH 200');

		$this->assertSame(['electric', 'petrol'], $this->sorted(array_values(array_unique(array_column($fills, 'energy')))));
		$charges = array_filter($fills, static fn (array $fill): bool => $fill['energy'] === 'electric');
		$this->assertSame(['home', 'public'], $this->sorted(array_values(array_unique(array_column($charges, 'location_kind')))));
		$this->assertContains(true, array_column($charges, 'is_dc'));
		// A charge whose counter nobody read is the common case at home, and the sheet says what
		// it costs: a segment that ends on it yields no number.
		$this->assertNotEmpty(array_filter($charges, static fn (array $fill): bool => !isset($fill['odo'])));
	}

	/** A year of them, before the moment it runs - the period the header opens on. */
	public function testEveryCostFallsInTheYearBeforeItRuns(): void {
		$this->tester()->execute(['user' => self::OWNER]);
		$instants = ['energy' => 'filled_at', 'maintenance' => 'done_at', 'expense' => 'spent_at'];

		$this->assertNotEmpty($this->costsOf('maintenance'));
		$this->assertNotEmpty($this->costsOf('expense'));
		foreach ($this->costs as $cost) {
			$at = $cost['fields'][$instants[$cost['kind']]];
			$this->assertGreaterThan(1767225600 - 365 * 86400, $at);
			$this->assertLessThan(1767225600, $at);
			$this->assertIsInt($cost['fields'][$instants[$cost['kind']] . '_off']);
		}
	}

	/**
	 * Every answer to "which VAT rate": the standard one, none charged, and one nobody stated,
	 * which the net figures count gross and say so. An insurance premium carries no VAT and
	 * states 0, as the sheet prefills it (lib/Jurisdiction/De/RateProvider.php).
	 */
	public function testTheExpensesStateARateOrLeaveItUnstated(): void {
		$this->tester()->execute(['user' => self::OWNER]);
		$rates = array_map(static fn (array $expense): mixed => $expense['vat_rate'] ?? null, $this->costsOf('expense'));
		$insurance = array_filter($this->costsOf('expense'), static fn (array $expense): bool => $expense['category'] === 'insurance');

		$this->assertContains(null, $rates);
		$this->assertContains(0, $rates);
		$this->assertContains(1900, $rates);
		$this->assertNotEmpty($insurance);
		$this->assertSame([0], array_values(array_unique(array_map(static fn (array $expense): mixed => $expense['vat_rate'] ?? null, $insurance))));
	}

	/**
	 * A truck that also counts engine hours, with Readings on both chains and fill-ups that read
	 * both counters (docs/architecture.md#odometer-rules, rule 4).
	 */
	public function testTheTruckKeepsAnHourChainBesideItsKilometres(): void {
		$this->tester()->execute(['user' => self::OWNER]);
		$truck = $this->fleet()['NF-LK 700'] ?? null;

		$this->assertNotNull($truck, 'no truck in the demo fleet');
		$this->assertSame('truck', $truck->getVehicleType());
		$this->assertSame('km', $truck->getOdoUnit());
		$this->assertSame('h', $truck->getSecondUnit());
		$counters = array_map(
			static fn (array $reading): string => (string)($reading['counter'] ?? 'main'),
			$this->recorded[$truck->getUuid()] ?? [],
		);
		$this->assertContains('main', $counters);
		$this->assertContains('second', $counters);
		$this->assertNotEmpty(array_filter(
			$this->costsOf('energy', 'NF-LK 700'),
			static fn (array $fill): bool => isset($fill['odo'], $fill['second_odo']),
		));
	}

	/**
	 * The demo fleet is German whoever seeds it: its plates, VAT rates and HU/AU reminders belong
	 * to one country. A profile without an inspection scheme offers no `hu_au`, so an account set
	 * to another would break the run halfway.
	 */
	public function testTheFleetIsGermanWhateverTheAccountSeedingItHasChosen(): void {
		$tester = $this->tester('generic');

		$this->assertSame(0, $tester->execute(['user' => self::OWNER]), $tester->getDisplay());
		foreach (array_diff_key($this->fleet(), self::MEASURED) as $plate => $vehicle) {
			$this->assertSame('de', $vehicle->getJurisdiction(), $plate);
		}
	}

	/** The fleet's fill-ups are in litres and its counters in kilometres, whoever seeds it. */
	public function testTheFleetKeepsItsUnitsWhateverTheLocaleOfTheAccountSeedingIt(): void {
		$this->tester()->execute(['user' => self::OWNER]);

		foreach (array_diff_key($this->fleet(), self::MEASURED) as $vehicle) {
			$this->assertContains($vehicle->getOdoUnit(), ['km', 'h'], (string)$vehicle->getPlate());
			$this->assertSame(
				['l', 'kg', 'l_100km', 'EUR'],
				[$vehicle->getVolumeUnit(), $vehicle->getGasUnit(), $vehicle->getConsumptionUnit(), $vehicle->getCurrency()],
				(string)$vehicle->getPlate(),
			);
		}
	}

	/**
	 * Beside it, a vehicle for each way of measuring the screens have to speak (ADR 0014): each keeps
	 * its own units, currency and country whatever the seeding account reads and has chosen. The
	 * last one is a car brought in from abroad, whose counter still reads miles under German law.
	 *
	 * @param array{string, string, string, string, string, string} $measured
	 */
	#[DataProvider('measured')]
	public function testAVehicleOfEachWayOfMeasuringKeepsItsUnits(string $plate, array $measured): void {
		$tester = $this->tester();
		$this->assertSame(0, $tester->execute(['user' => self::OWNER]), $tester->getDisplay());
		$vehicle = $this->fleet()[$plate] ?? null;

		$this->assertNotNull($vehicle, 'the demo fleet has no ' . $plate);
		$this->assertSame($measured, [
			$vehicle->getOdoUnit(),
			$vehicle->getVolumeUnit(),
			$vehicle->getGasUnit(),
			$vehicle->getConsumptionUnit(),
			$vehicle->getCurrency(),
			$vehicle->getJurisdiction(),
		]);
	}

	/** @return array<string, array{string, array{string, string, string, string, string, string}}> */
	public static function measured(): array {
		$cases = [];
		foreach (self::MEASURED as $plate => $measured) {
			$cases[$plate] = [$plate, $measured];
		}

		return $cases;
	}

	/**
	 * Each of them has every screen to fill: Readings, full fill-ups a consumption is worked out
	 * between, two trips that set off where the counter stood, a reminder by the counter ahead of
	 * it, and, once somebody else may drive it, a handover of the owner's that took the car out where
	 * the last trip ended and brought it back further on. Every one of those numbers is in the
	 * vehicle's own unit.
	 */
	#[DataProvider('measured')]
	public function testAVehicleOfEachWayOfMeasuringHasEveryScreenToFill(string $plate): void {
		$tester = $this->tester();
		$this->assertSame(0, $tester->execute(['user' => self::OWNER, '--grant-to' => [self::DRIVER]]), $tester->getDisplay());
		$readings = array_column($this->readOn($plate), 'value');
		$fills = array_filter(
			$this->costsOf('energy', $plate),
			static fn (array $fill): bool => $fill['full_tank'] && isset($fill['odo']),
		);
		$trips = array_values(array_filter($this->driven, static fn (array $trip): bool => $trip['plate'] === $plate));
		$handovers = array_values(array_filter($this->handed, static fn (array $booking): bool => $booking['plate'] === $plate));

		$this->assertNotEmpty($readings);
		$this->assertGreaterThanOrEqual(3, count($fills), 'two segments to work a consumption out of');
		$this->assertCount(2, $trips);
		$this->assertSame(max($readings), $trips[0]['fields']['start_odo']);
		$this->assertSame($trips[0]['fields']['end_odo'], $trips[1]['fields']['start_odo']);
		$counter = $trips[1]['fields']['end_odo'];

		$this->assertGreaterThan($counter, $this->plannedOn($plate, 'oil_change')['due_odo']);
		$this->assertSame('odo', $this->plannedOn($plate, 'oil_change')['mode']);

		$this->assertCount(1, $handovers);
		$this->assertSame(self::OWNER, $handovers[0]['by']);
		$this->assertSame($counter, $handovers[0]['out']['odo'] ?? null, 'checked out where the last trip ended');
		$this->assertGreaterThan($counter, $handovers[0]['in']['odo'] ?? null, 'checked in further on');
	}

	/**
	 * The car from abroad under German law has the papers to print: a business trip with what the
	 * Fahrtenbuch asks of it, which the mileage claim values.
	 */
	public function testTheCarFromAbroadHasABusinessTripForTheGermanPapers(): void {
		$this->tester()->execute(['user' => self::OWNER]);
		$business = array_values(array_filter(
			$this->driven,
			static fn (array $trip): bool => $trip['plate'] === self::IMPORTED && $trip['fields']['category'] === 'business',
		));

		$this->assertCount(1, $business);
		$this->assertNotEmpty($business[0]['fields']['purpose']);
		$this->assertNotEmpty($business[0]['fields']['partner']);
		$this->assertNotEmpty($business[0]['fields']['to_label']);
	}

	/**
	 * A due date the fleet definition cannot hold either: a demo whose inspection fell due two
	 * years ago teaches nothing. The clock here reads 2026-01-01, so three weeks out is the 22nd,
	 * and a sticker names a month's end (docs/ui.md#one-timeline-not-a-tab-per-table).
	 */
	public function testTheInspectionsAreDueThreeWeeksAndFiveMonthsOut(): void {
		$this->tester()->execute(['user' => self::OWNER]);

		$this->assertSame('2026-01-22', $this->plannedOn('NF-PH 200', 'hu_au')['due_date']);
		$this->assertSame('2026-06-30', $this->plannedOn('NF-LK 700', 'hu_au')['due_date']);
	}

	/**
	 * The interval each reminder recurs at is the template's, so the fleet states none of them: a
	 * demo that wrote 24 months down would go on saying 24 when the country changed its mind.
	 */
	public function testAReminderStatesWhenItIsDueAndLeavesTheIntervalToItsTemplate(): void {
		$this->tester()->execute(['user' => self::OWNER]);

		foreach ($this->planned as $reminders) {
			foreach ($reminders as $reminder) {
				$this->assertArrayNotHasKey('recur_months', $reminder);
				$this->assertArrayNotHasKey('recur_odo', $reminder);
				$this->assertArrayNotHasKey('lead_odo', $reminder);
				$this->assertArrayNotHasKey('title', $reminder, 'a template titles itself');
			}
		}
	}

	/**
	 * The oil change the banner estimates a date for: by kilometres, and still ahead of the
	 * counter, since an estimate is the day a pace reaches a km that is not reached yet.
	 */
	public function testTheOilChangeIsDueByKilometresAheadOfTheNewestReading(): void {
		$this->tester()->execute(['user' => self::OWNER]);
		$oil = $this->plannedOn('NF-DE 100', 'oil_change');

		$this->assertSame('odo', $oil['mode']);
		$this->assertArrayNotHasKey('due_date', $oil);
		$this->assertGreaterThan(max(array_column($this->readOn('NF-DE 100'), 'value')), $oil['due_odo']);
	}

	/**
	 * The pace that estimate needs (docs/architecture.md#reminder-engine, rule 5): two Readings
	 * somebody took, 30 days apart, inside the 90 days before the day it is read on. Inside the
	 * last 45 here, so the demo still estimates six weeks after it was seeded.
	 */
	public function testTheVehicleWithTheOilChangeKeepsAPaceForWeeksAfterTheRun(): void {
		$this->tester()->execute(['user' => self::OWNER]);
		$recent = array_column(array_filter(
			$this->readOn('NF-DE 100'),
			static fn (array $reading): bool => $reading['read_at'] >= 1767225600 - 45 * 86400,
		), 'read_at');

		$this->assertGreaterThanOrEqual(2, count($recent));
		$this->assertGreaterThanOrEqual(30 * 86400, max($recent) - min($recent));
	}

	/**
	 * The Readings on that vehicle somebody read off a counter: a derived one states a distance
	 * and is the row a later reading puts in question (rule 6), so no pace counts on it.
	 *
	 * @return array<int, array<string, int>>
	 */
	private function readOn(string $plate): array {
		return array_filter(
			$this->recorded[$this->fleet()[$plate]->getUuid()] ?? [],
			static fn (array $reading): bool => isset($reading['value']) && !isset($reading['counter']),
		);
	}

	/**
	 * What the command asked ReminderService to write on that vehicle.
	 *
	 * @return array<string, mixed>
	 */
	private function plannedOn(string $plate, string $key): array {
		$uuid = $this->fleet()[$plate]->getUuid();
		foreach ($this->planned[$uuid] ?? [] as $reminder) {
			if (($reminder['template_key'] ?? null) === $key) {
				return $reminder;
			}
		}
		$this->fail('the demo fleet plans no ' . $key . ' on ' . $plate);
	}

	/**
	 * The navigation's second line (docs/ui.md#one-timeline-not-a-tab-per-table) has each of its
	 * sources to show: a display name, and where there is none, make and model with the body type.
	 * One display name takes all 64 characters the field allows, so the line has something to
	 * truncate.
	 */
	public function testTheFleetCarriesItsRegistrationTypesAndDisplayNames(): void {
		$tester = $this->tester();
		$this->assertSame(0, $tester->execute(['user' => self::OWNER]), $tester->getDisplay());

		$named = [];
		$fallback = [];
		foreach ($this->fleet() as $plate => $vehicle) {
			if ($vehicle->getDisplayName() !== null) {
				$named[$plate] = mb_strlen($vehicle->getDisplayName());
			} elseif ($vehicle->getBodyType() !== null) {
				$fallback[] = $plate;
			}
		}

		$this->assertSame(['NF-DE 100', 'NF-PH 200', 'NF-LK 700', ...array_keys(self::MEASURED)], array_keys($named));
		$this->assertSame(64, $named['NF-LK 700'], 'no display name long enough to truncate');
		// More bytes than characters: Oracle's column counts bytes, and the upgrade check seeds
		// Oracle too.
		$this->assertGreaterThan(64, strlen((string)$this->fleet()['NF-LK 700']->getDisplayName()), 'the longest name is all ASCII');
		$this->assertSame(['NF-AH 400'], $fallback, 'no vehicle whose second line falls back to make, model and body type');
		$this->assertSame('BA03', $this->fleet()['NF-LK 700']->getBodyType(), 'no body type with an add-on');
	}

	/**
	 * The per-hour tiles need a closed segment on the hour chain in the header's default year: two
	 * full fill-ups of the truck that carry engine hours.
	 */
	public function testTheTruckHasFullFillUpsWithEngineHoursInTheYearBeforeItRuns(): void {
		$tester = $this->tester();
		$this->assertSame(0, $tester->execute(['user' => self::OWNER]), $tester->getDisplay());
		$fills = array_filter(
			$this->costsOf('energy', 'NF-LK 700'),
			static fn (array $fill): bool => $fill['full_tank'] && isset($fill['second_odo']) && $fill['filled_at'] > 1767225600 - 365 * 86400,
		);

		$this->assertGreaterThanOrEqual(2, count($fills));
	}

	/** TCO shows only when both prices are set, so one vehicle has both. */
	public function testOneVehicleHasAPurchasePriceAndAResidual(): void {
		$this->tester()->execute(['user' => self::OWNER]);
		$priced = array_filter(
			$this->written,
			static fn (Vehicle $vehicle): bool => $vehicle->getPurchasePrice() !== null && $vehicle->getResidualEst() !== null,
		);

		$this->assertNotEmpty($priced);
	}

	/**
	 * @param list<string> $values
	 * @return list<string>
	 */
	private function sorted(array $values): array {
		sort($values);

		return $values;
	}
}
