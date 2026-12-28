<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service;

use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\AccountTables;
use OCA\NextFleet\Db\AuditMapper;
use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\BookingRecipientMapper;
use OCA\NextFleet\Db\Budget;
use OCA\NextFleet\Db\BudgetMapper;
use OCA\NextFleet\Db\CostCentre;
use OCA\NextFleet\Db\CostCentreMapper;
use OCA\NextFleet\Db\Document;
use OCA\NextFleet\Db\DocumentMapper;
use OCA\NextFleet\Db\Energy;
use OCA\NextFleet\Db\EnergyMapper;
use OCA\NextFleet\Db\Expense;
use OCA\NextFleet\Db\ExpenseMapper;
use OCA\NextFleet\Db\Maintenance;
use OCA\NextFleet\Db\MaintenanceMapper;
use OCA\NextFleet\Db\OdoReadingMapper;
use OCA\NextFleet\Db\Outage;
use OCA\NextFleet\Db\OutageMapper;
use OCA\NextFleet\Db\Partner;
use OCA\NextFleet\Db\PartnerMapper;
use OCA\NextFleet\Db\Reminder;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Db\ReminderRecipient;
use OCA\NextFleet\Db\ReminderRecipientMapper;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\TripMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Exception\AccessDeniedException;
use OCA\NextFleet\Exception\UnitsChangedException;
use OCA\NextFleet\Jurisdiction\IServiceTemplates;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Service\Account\ActivityErasure;
use OCA\NextFleet\Service\Account\ErasureService;
use OCA\NextFleet\Service\Account\GrantService;
use OCA\NextFleet\Service\Account\Pending;
use OCA\NextFleet\Service\Account\Sharable;
use OCA\NextFleet\Service\Account\SyncEpoch;
use OCA\NextFleet\Service\Account\TransferService;
use OCA\NextFleet\Service\Entries\AfterCommit;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\CostsShown;
use OCA\NextFleet\Service\Entries\DocumentService;
use OCA\NextFleet\Service\Entries\EnergyService;
use OCA\NextFleet\Service\Entries\ExpenseService;
use OCA\NextFleet\Service\Entries\MaintenanceService;
use OCA\NextFleet\Service\Entries\OdometerService;
use OCA\NextFleet\Service\Entries\OutageService;
use OCA\NextFleet\Service\Entries\OwnFiles;
use OCA\NextFleet\Service\Entries\TripService;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Figures\LogbookPeriods;
use OCA\NextFleet\Service\Pool\BudgetService;
use OCA\NextFleet\Service\Pool\CostCentreLinks;
use OCA\NextFleet\Service\Pool\CostCentreService;
use OCA\NextFleet\Service\Pool\PartnerService;
use OCA\NextFleet\Service\Reminders\BookingNotices;
use OCA\NextFleet\Service\Reminders\BudgetWarnings;
use OCA\NextFleet\Service\Reminders\GrantNotices;
use OCA\NextFleet\Service\Reminders\Names;
use OCA\NextFleet\Service\Reminders\NotificationService;
use OCA\NextFleet\Service\Reminders\OutageNotices;
use OCA\NextFleet\Service\Reminders\RecipientService;
use OCA\NextFleet\Service\Reminders\ReminderCloses;
use OCA\NextFleet\Service\Reminders\ReminderService;
use OCA\NextFleet\Service\Reminders\UserZone;
use OCA\NextFleet\Service\Units\UnitDefaults;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Every write holds the vehicle first, inside its transaction, and only then reads what decides
 * it: the row it changes, the span it claims, the grantee that must still exist. A read before
 * the hold is a race two requests can both win (docs/architecture.md#concurrency).
 */
class HoldOrderTest extends TestCase {
	private const OWNER = 'alice';
	private const VEHICLE = '0195e2f1-0000-4000-8000-000000000001';
	private const ROW = '0195e2f1-0000-4000-8000-000000000002';
	private const CLIENT_UUID = '0195e2f1-0000-4000-8000-000000000003';
	private const NOW = 1790000000;
	private const TOKEN = 1789990000;
	/** What each Entry kind's sheet sends at least. */
	private const BODIES = [
		'energy' => ['filled_at' => 1750000000, 'filled_at_off' => 120, 'energy' => 'diesel', 'amount' => 42000],
		'expense' => ['spent_at' => 1750000000, 'spent_at_off' => 120, 'amount' => 6400],
		'maintenance' => ['done_at' => 1750000000, 'done_at_off' => 120, 'title' => 'Oil change'],
	];

	/** @var list<string> */
	private array $calls = [];
	private Vehicle $vehicle;
	private VehicleGate&MockObject $gate;
	private VehicleMapper&MockObject $vehicles;
	private IDBConnection&MockObject $db;
	private OdometerService&MockObject $odometer;
	/** The counter unit a unit change committed before the hold, if one did. */
	private ?string $heldOdoUnit = null;

	protected function setUp(): void {
		$this->heldOdoUnit = null;
		$this->calls = [];
		$this->vehicle = new Vehicle();
		$this->vehicle->setId(7);
		$this->vehicle->setUuid(self::VEHICLE);
		$this->vehicle->setUserId(self::OWNER);
		$this->vehicle->setLifecycle(Vehicle::ACTIVE);
		$this->vehicle->setEnergyTypes(['diesel']);
		$this->vehicle->setJurisdiction('generic');
		$this->vehicle->setOdoUnit('km');
		$this->vehicle->setVolumeUnit('l');
		$this->vehicle->setGasUnit('kg');
		// What the gate leaves for the owner, who sees every row and paper.
		$this->vehicle->setMay(['view', 'log', 'edit', 'delete', 'own', 'costs']);

		$this->gate = $this->createMock(VehicleGate::class);
		$this->gate->method('reach')->willReturn($this->vehicle);
		$this->gate->method('change')->willReturnCallback($this->noted('change'));
		$this->vehicles = $this->createMock(VehicleMapper::class);
		$this->vehicles->method('hold')->willReturnCallback($this->noted('hold'));
		$this->vehicles->method('holdUnits')->willReturnCallback($this->noted('hold', function (Vehicle $vehicle): void {
			if ($this->heldOdoUnit !== null) {
				$vehicle->setOdoUnit($this->heldOdoUnit);
			}
		}));
		$this->db = $this->createMock(IDBConnection::class);
		$this->db->method('beginTransaction')->willReturnCallback($this->noted('begin'));
		$this->db->method('commit')->willReturnCallback($this->noted('commit'));
		$this->db->method('rollBack')->willReturnCallback($this->noted('rollback'));
		$this->odometer = $this->createMock(OdometerService::class);
		$this->odometer->method('followEntry')->willReturnCallback($this->noted('reading'));
	}

	/**
	 * A mock's answer that records it was asked first.
	 *
	 * @param mixed $answer what the call returns, or a closure over its arguments that does
	 */
	private function noted(string $call, mixed $answer = null): \Closure {
		return function (mixed ...$args) use ($call, $answer): mixed {
			$this->calls[] = $call;

			return $answer instanceof \Closure ? $answer(...$args) : $answer;
		};
	}

	/**
	 * The calls of the `n`th transaction, from its begin to its commit.
	 *
	 * @return list<string>
	 */
	private function transaction(int $n = 1): array {
		$begins = array_keys($this->calls, 'begin', true);
		$this->assertArrayHasKey($n - 1, $begins, 'no transaction ' . $n);
		$from = $begins[$n - 1];
		$to = array_search('commit', array_slice($this->calls, $from, null, true), true);
		$this->assertIsInt($to, 'transaction ' . $n . ' never committed');

		return array_slice($this->calls, $from, $to - $from + 1);
	}

	/**
	 * A row as the mapper hands it back: the vehicle's, entered by the owner, read at TOKEN.
	 *
	 * @template E of Energy|Expense|Maintenance|Booking|Document|Reminder|Budget|Outage
	 * @param E $row
	 * @return E
	 */
	private function row(Energy|Expense|Maintenance|Booking|Document|Reminder|Budget|Outage $row): Energy|Expense|Maintenance|Booking|Document|Reminder|Budget|Outage {
		$row->setId(11);
		$row->setUuid(self::ROW);
		$row->setVehicleId(7);
		$row->setCreatedBy(self::OWNER);
		$row->setUpdatedAt(self::TOKEN);

		return $row;
	}

	/** The row an insert writes, numbered as the database would. */
	private static function inserted(): \Closure {
		return static function (\OCA\NextFleet\Db\BaseEntity $row): \OCA\NextFleet\Db\BaseEntity {
			$row->setId(11);
			$row->setUpdatedAt(self::NOW);

			return $row;
		};
	}

	/**
	 * A mapper that records every lookup, write and client-uuid check this suite cares about.
	 *
	 * @template M of object
	 * @param class-string<M> $class
	 * @return M&MockObject
	 */
	private function rows(string $class, \OCA\NextFleet\Db\BaseEntity $found): MockObject {
		$mapper = $this->createMock($class);
		// The row's own uuid is a delete looking it up in any state; any other a create's client uuid.
		$mapper->method('findAnyByUuid')->willReturnCallback(fn (string $uuid): \OCA\NextFleet\Db\BaseEntity => $uuid === self::ROW
			? $this->noted('find', $found)()
			: $this->noted('client uuid', static fn () => throw new DoesNotExistException('none'))());
		$mapper->method('findOnVehicle')->willReturnCallback($this->noted('find', $found));
		$mapper->method('findAnyOnVehicle')->willReturnCallback($this->noted('find', $found));
		$mapper->method('insert')->willReturnCallback($this->noted('insert', self::inserted()));
		$mapper->method('updateChecked')->willReturnCallback($this->noted('update', static fn ($row) => $row));
		$mapper->method('softDelete')->willReturnCallback($this->noted('delete', static fn ($row) => $row));
		$mapper->method('restoreChecked')->willReturnCallback($this->noted('restore', static fn ($row) => $row));

		return $mapper;
	}

	private function clock(): ITimeFactory {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(self::NOW);

		return $time;
	}

	/** @param array<string, mixed> $fields */
	private function entry(string $kind, string $action, array $fields): void {
		$this->calls = [];
		$service = match ($kind) {
			'energy' => new EnergyService($this->rows(EnergyMapper::class, $this->row(new Energy())), $this->odometer, $this->gate, $this->vehicles, $this->createMock(Jurisdictions::class), $this->db, $this->shown(), $this->createMock(CostCentreLinks::class), $this->createMock(Publisher::class)),
			'expense' => new ExpenseService($this->rows(ExpenseMapper::class, $this->row(new Expense())), $this->gate, $this->vehicles, $this->createMock(Jurisdictions::class), $this->db, $this->shown(), $this->createMock(CostCentreLinks::class), $this->createMock(Publisher::class)),
			'maintenance' => $this->workshop(),
		};
		match ($action) {
			'record' => $service->record(self::OWNER, self::VEHICLE, $fields + ['client_uuid' => self::CLIENT_UUID]),
			'update' => $service->update(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN, $fields),
			'delete' => $service->delete(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN),
			'restore' => $service->restore(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN),
		};
	}

	/** The real rule, read off the owner's `may`: every amount is there for them. */
	private function shown(): CostsShown {
		return new CostsShown(new VehicleAccess($this->createMock(AccessMapper::class), $this->createMock(IUserManager::class), $this->createMock(IGroupManager::class)));
	}

	private function workshop(): MaintenanceService {
		$record = $this->row(new Maintenance());
		$record->setTitle('Oil change');
		$reminders = $this->createMock(ReminderCloses::class);
		$reminders->method('closable')->willReturnCallback($this->noted('reminder'));
		$reminders->method('writeEdited')->willReturnCallback(static fn (Maintenance $before, Maintenance $record, ?Reminder $current, ?Reminder $closes, \Closure $write): Maintenance => $write($record));
		$reminderRows = $this->createMock(ReminderMapper::class);
		$reminderRows->method('findAnyByIds')->willReturnCallback($this->noted('reminder', []));

		return new MaintenanceService(
			$this->rows(MaintenanceMapper::class, $record),
			$this->odometer,
			$this->gate,
			$this->vehicles,
			$this->createMock(Jurisdictions::class),
			$reminders,
			$reminderRows,
			new AfterCommit($this->db, $this->createMock(LoggerInterface::class)),
			$this->createMock(CostsShown::class),
			$this->createMock(CostCentreLinks::class),
			$this->createMock(Publisher::class),
		);
	}

	/**
	 * The three Entry kinds besides the trip, each write. What decides it - the row, the right to
	 * change it, a client uuid already taken, the reminder it closes - is read under the hold.
	 *
	 * @param list<string> $expected
	 * @param array<string, mixed> $fields
	 * @dataProvider entryWrites
	 */
	public function testAnEntryWriteHoldsTheVehicleBeforeItReads(string $kind, string $action, array $fields, array $expected): void {
		$this->entry($kind, $action, $fields);

		$this->assertSame($expected, $this->transaction());
	}

	/** @return iterable<string, array{string, string, array<string, mixed>, list<string>}> */
	public static function entryWrites(): iterable {
		$bodies = self::BODIES;
		$expected = [
			'energy' => [
				'record' => ['begin', 'hold', 'client uuid', 'insert', 'reading', 'commit'],
				'update' => ['begin', 'hold', 'find', 'change', 'update', 'reading', 'commit'],
				'delete' => ['begin', 'hold', 'find', 'change', 'delete', 'reading', 'commit'],
				'restore' => ['begin', 'hold', 'find', 'change', 'restore', 'reading', 'commit'],
			],
			'expense' => [
				'record' => ['begin', 'hold', 'client uuid', 'insert', 'commit'],
				'update' => ['begin', 'hold', 'find', 'change', 'update', 'commit'],
				'delete' => ['begin', 'hold', 'find', 'change', 'delete', 'commit'],
				'restore' => ['begin', 'hold', 'find', 'change', 'restore', 'commit'],
			],
			'maintenance' => [
				'record' => ['begin', 'hold', 'client uuid', 'reminder', 'insert', 'reading', 'commit'],
				'update' => ['begin', 'hold', 'find', 'change', 'reminder', 'update', 'reading', 'commit'],
				'delete' => ['begin', 'hold', 'find', 'change', 'delete', 'reading', 'commit'],
				'restore' => ['begin', 'hold', 'find', 'change', 'restore', 'reading', 'commit'],
			],
		];
		foreach ($expected as $kind => $actions) {
			foreach ($actions as $action => $calls) {
				yield "$kind $action" => [$kind, $action, $bodies[$kind], $calls];
			}
		}
	}

	/**
	 * A BookingService over one booking, whose booker bob, named by the owner, exists or not; and
	 * whoever is asked may book or not.
	 */
	private function pool(Booking $found, bool $exists = true, bool $mayBook = true): BookingService {
		$bookings = $this->rows(BookingMapper::class, $found);
		$bookings->method('findLiveOverlapping')->willReturnCallback($this->noted('overlapping', []));
		$bookings->method('findOut')->willReturnCallback($this->noted('out'));
		$access = $this->createMock(VehicleAccess::class);
		$access->method('mayBooking')->willReturn(true);
		$access->method('mayApprove')->willReturn(true);
		$access->method('may')->willReturnCallback(function (string $userId, string $operation) use ($mayBook): bool {
			$this->calls[] = $operation === VehicleAccess::TAKE_NOW ? 'take now' : 'may';

			return $mayBook;
		});
		$users = $this->createMock(IUserManager::class);
		// Cached, as Nextcloud keeps it per process: the hold asks past it.
		$users->method('userExists')->willReturn(true);
		$names = $this->createMock(Names::class);
		$names->method('spelled')->willReturn('bob');
		$names->method('existsNow')->willReturnCallback($this->noted('exists', $exists));
		$this->vehicles->method('findAnyById')->willReturn($this->vehicle);
		$outages = $this->createMock(OutageNotices::class);
		$outages->method('chooseBookedFor')->willReturnCallback($this->noted('affected', []));
		$outages->method('tell')->willReturnCallback($this->noted('tell'));

		return new BookingService(
			$bookings,
			$this->createMock(TripMapper::class),
			$this->gate,
			$this->vehicles,
			$access,
			$users,
			$names,
			$this->createMock(BookingNotices::class),
			$this->clock(),
			$this->createMock(UserZone::class),
			$this->db,
			$this->createMock(LoggerInterface::class),
			$this->createMock(CostCentreLinks::class),
			$this->createMock(Publisher::class),
			$outages,
		);
	}

	private function booking(string $state): Booking {
		$booking = $this->row(new Booking());
		$booking->setUserId(self::OWNER);
		$booking->setState($state);
		$booking->setStartsAt(self::NOW - 600);
		$booking->setStartsAtOff(120);
		$booking->setEndsAt(self::NOW + 3600);
		$booking->setEndsAtOff(120);

		return $booking;
	}

	/** A span is claimed under the hold, or two bookings checked at once could both find it free. */
	public function testABookingClaimsItsSpanUnderTheHold(): void {
		$span = ['starts_at' => self::NOW + 3600, 'starts_at_off' => 120, 'ends_at' => self::NOW + 7200, 'ends_at_off' => 120];

		$this->pool($this->booking(Booking::BOOKED))->book(self::OWNER, self::VEHICLE, $span + ['client_uuid' => self::CLIENT_UUID]);

		$this->assertSame(['begin', 'hold', 'client uuid', 'may', 'overlapping', 'insert', 'affected', 'commit'], $this->transaction());
	}

	/**
	 * Whom a booking is for is asked again under the hold (BookingService::mayStillBook()): a
	 * revoke that committed after the gate's check cancelled the booker's bookings and would
	 * leave this one standing, and an erasure would leave a raw uid a new account could take.
	 * Whether they are told of the vehicle's Status is chosen under it too, and sent after the commit.
	 *
	 * @param list<string> $expected
	 * @dataProvider bookers
	 */
	public function testABookingAsksAfterItsBookerUnderTheHold(bool $exists, bool $mayBook, array $expected): void {
		$span = ['starts_at' => self::NOW + 3600, 'starts_at_off' => 120, 'ends_at' => self::NOW + 7200, 'ends_at_off' => 120];
		$service = $this->pool($this->booking(Booking::BOOKED), $exists, $mayBook);

		try {
			$service->book(self::OWNER, self::VEHICLE, $span + ['user_id' => 'bob']);
		} catch (\InvalidArgumentException) {
			// A booker gone or no longer allowed, refused under the hold.
		}

		$begin = array_search('begin', $this->calls, true);
		$this->assertIsInt($begin);
		$this->assertSame($expected, array_slice($this->calls, $begin));
	}

	/** @return iterable<string, array{bool, bool, list<string>}> */
	public static function bookers(): iterable {
		// The last `may` is the answer's: whether the booker may still book decides what it offers.
		yield 'still there' => [true, true, ['begin', 'hold', 'exists', 'may', 'overlapping', 'insert', 'affected', 'commit', 'tell', 'may']];
		yield 'deleted meanwhile' => [false, true, ['begin', 'hold', 'exists', 'rollback']];
	}

	/**
	 * A request is approved only while its booker may book, asked under the hold: lapse() cancels
	 * one with its booker's `log`, and the two writes serialise on the vehicle.
	 */
	public function testAnApprovalAsksAfterTheBookerUnderTheHold(): void {
		$request = $this->booking(Booking::BOOKED);
		$request->setApproval(Booking::REQUESTED);
		$request->setStartsAt(self::NOW + 600);

		try {
			$this->pool($request, true, false)->answer(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN, Booking::APPROVED, []);
			$this->fail('approved a request whose booker may not book');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('the booker may no longer book this vehicle', $e->getMessage());
		}

		$this->assertSame(['begin', 'hold', 'find', 'may', 'rollback'], $this->calls);
	}

	/**
	 * Whether a take-now asks nobody is read under the hold (BookingService::takesNow()): the owner
	 * blocks a driver's Take it now under the same hold (GrantService::change()), and a block that
	 * committed first is the one that counts.
	 *
	 * @param list<string> $expected
	 * @dataProvider takenNow
	 */
	public function testATakeNowAsksAfterTheDriversBlockUnderTheHold(string $action, array $expected): void {
		$this->vehicle->setApprovalRule(Vehicle::APPROVAL_ALWAYS);
		$service = $this->pool($this->booking(Booking::BOOKED));
		$span = ['starts_at' => self::NOW, 'starts_at_off' => 120, 'ends_at' => self::NOW + 60, 'ends_at_off' => 120];

		match ($action) {
			'book' => $service->book(self::OWNER, self::VEHICLE, $span),
			'change' => $service->change(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN, $span),
		};

		$this->assertSame($expected, $this->transaction());
	}

	/** @return iterable<string, array{string, list<string>}> */
	public static function takenNow(): iterable {
		yield 'book' => ['book', ['begin', 'hold', 'may', 'take now', 'overlapping', 'insert', 'affected', 'commit']];
		yield 'change' => ['change', ['begin', 'hold', 'find', 'may', 'take now', 'overlapping', 'update', 'affected', 'commit']];
	}

	/**
	 * Every change of a booking finds it in its state under the hold (BookingService::inState()), so
	 * a cancel racing a check-out sees what the other left.
	 *
	 * @param list<string> $expected
	 * @dataProvider bookingChanges
	 */
	public function testABookingIsFoundInItsStateUnderTheHold(string $action, string $state, array $expected): void {
		$service = $this->pool($this->booking($state));
		$span = ['starts_at' => self::NOW + 3600, 'starts_at_off' => 120, 'ends_at' => self::NOW + 7200, 'ends_at_off' => 120];
		$handover = ['odo' => 52000, 'at_off' => 120];

		match ($action) {
			'change' => $service->change(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN, $span),
			'cancel' => $service->cancel(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN),
			'check out' => $service->checkOut(self::OWNER, self::VEHICLE, self::ROW, $handover),
			'check in' => $service->checkIn(self::OWNER, self::VEHICLE, self::ROW, $handover),
		};

		$this->assertSame($expected, $this->transaction());
	}

	/** @return iterable<string, array{string, string, list<string>}> */
	public static function bookingChanges(): iterable {
		yield 'change' => ['change', Booking::BOOKED, ['begin', 'hold', 'find', 'may', 'overlapping', 'update', 'affected', 'commit']];
		yield 'cancel' => ['cancel', Booking::BOOKED, ['begin', 'hold', 'find', 'update', 'commit']];
		yield 'check out' => ['check out', Booking::BOOKED, ['begin', 'hold', 'find', 'may', 'out', 'update', 'commit']];
		yield 'check in' => ['check in', Booking::OUT, ['begin', 'hold', 'find', 'update', 'commit']];
	}

	/**
	 * A move or a check-out asks the booker's `log` under the hold, as an approval does: a lapse()
	 * that committed before it would otherwise see its cancel undone by a booking that stands again.
	 *
	 * @dataProvider standingAgain
	 */
	public function testAMoveOrACheckOutAsksAfterTheBookerUnderTheHold(string $action): void {
		$service = $this->pool($this->booking(Booking::BOOKED), true, false);

		try {
			match ($action) {
				'change' => $service->change(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN, ['starts_at' => self::NOW + 3600, 'starts_at_off' => 120, 'ends_at' => self::NOW + 7200, 'ends_at_off' => 120]),
				'check out' => $service->checkOut(self::OWNER, self::VEHICLE, self::ROW, ['odo' => 52000, 'at_off' => 120]),
			};
			$this->fail($action . ' of a booking whose booker may not book');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('the booker may no longer book this vehicle, so the booking is only cancelled', $e->getMessage());
		}

		$this->assertSame(['begin', 'hold', 'find', 'may', 'rollback'], $this->calls);
	}

	/** @return iterable<string, array{string}> */
	public static function standingAgain(): iterable {
		yield 'change' => ['change'];
		yield 'check out' => ['check out'];
	}

	/**
	 * A write that carries a counter compares the units its sheet showed with the vehicle's as read
	 * under the hold, not with the copy read before it: a unit change can commit in between.
	 *
	 * @dataProvider measuredWrites
	 */
	public function testAUnitChangedBeforeTheHoldRefusesTheWrite(string $kind, string $action): void {
		$this->heldOdoUnit = 'mi';

		try {
			$this->measured($kind, $action, ['units' => ['odo_unit' => 'km']]);
			$this->fail('written in a unit the vehicle no longer has');
		} catch (UnitsChangedException) {
		}

		$begin = array_search('begin', $this->calls, true);
		$this->assertIsInt($begin);
		$this->assertSame(['begin', 'hold'], array_slice($this->calls, $begin, 2));
		$this->assertSame([], array_intersect(['insert', 'update', 'reading'], $this->calls), 'nothing written');
		if ($action !== 'record') {
			// A row that is gone or not the user's answers 404 or 403, not 412.
			$this->assertContains($kind === 'booking' ? 'find' : 'change', $this->calls, 'the gate before the units');
		}
		$this->assertContains('rollback', $this->calls);
	}

	/** @dataProvider measuredWrites */
	public function testTheUnitsTheVehicleHasUnderTheHoldAreTaken(string $kind, string $action): void {
		$this->heldOdoUnit = 'mi';

		$this->measured($kind, $action, ['units' => ['odo_unit' => 'mi']]);

		$this->assertContains($action === 'record' ? 'insert' : 'update', $this->calls);
		$this->assertContains('commit', $this->calls);
	}

	/** @param array<string, mixed> $shown */
	private function measured(string $kind, string $action, array $shown): void {
		if ($kind === 'booking') {
			$this->calls = [];
			$handover = ['odo' => 52000, 'at_off' => 120] + $shown;
			$action === 'check out'
				? $this->pool($this->booking(Booking::BOOKED))->checkOut(self::OWNER, self::VEHICLE, self::ROW, $handover)
				: $this->pool($this->booking(Booking::OUT))->checkIn(self::OWNER, self::VEHICLE, self::ROW, $handover);

			return;
		}
		$this->entry($kind, $action, self::BODIES[$kind] + ['odo' => 52000] + $shown);
	}

	/** @return iterable<string, array{string, string}> */
	public static function measuredWrites(): iterable {
		foreach (['energy', 'maintenance'] as $kind) {
			foreach (['record', 'update'] as $action) {
				yield "$kind $action" => [$kind, $action];
			}
		}
		yield 'check out' => ['booking', 'check out'];
		yield 'check in' => ['booking', 'check in'];
	}

	private function papers(Document $found): DocumentService {
		$documents = $this->rows(DocumentMapper::class, $found);
		$documents->method('findByVehicle')->willReturnCallback($this->noted('papers', []));
		$access = $this->createMock(VehicleAccess::class);
		$access->method('mayChange')->willReturn(true);

		return new DocumentService(
			$documents,
			$this->gate,
			$this->vehicles,
			$this->createMock(EnergyMapper::class),
			$this->createMock(MaintenanceMapper::class),
			$this->createMock(ExpenseMapper::class),
			$this->createMock(BookingMapper::class),
			$access,
			$this->createMock(OwnFiles::class),
			$this->db,
			new CostsShown($access),
		);
	}

	private function paper(?int $deletedAt): Document {
		$paper = $this->row(new Document());
		$paper->setFileId(1);
		$paper->setKind('receipt');
		$paper->setDeletedAt($deletedAt);

		return $paper;
	}

	/**
	 * A paper is put on, taken off or brought back under the hold, after the list it joins is read
	 * there: one file attached twice at once is one paper.
	 *
	 * @param list<string> $expected
	 * @dataProvider paperWrites
	 */
	public function testAPaperIsWrittenUnderTheHold(string $action, array $expected): void {
		match ($action) {
			'attach' => $this->papers($this->paper(null))->attach(self::OWNER, self::VEHICLE, ['file_id' => 1, 'kind' => 'receipt', 'client_uuid' => self::CLIENT_UUID]),
			'detach' => $this->papers($this->paper(null))->detach(self::OWNER, self::VEHICLE, self::ROW),
			'restore' => $this->papers($this->paper(self::TOKEN))->restore(self::OWNER, self::VEHICLE, self::ROW),
		};

		$this->assertSame($expected, $this->transaction());
	}

	/** @return iterable<string, array{string, list<string>}> */
	public static function paperWrites(): iterable {
		yield 'attach' => ['attach', ['begin', 'hold', 'client uuid', 'papers', 'insert', 'commit']];
		yield 'detach' => ['detach', ['begin', 'hold', 'find', 'delete', 'commit']];
		yield 'restore' => ['restore', ['begin', 'hold', 'find', 'papers', 'restore', 'commit']];
	}

	private function reminder(): Reminder {
		$reminder = $this->row(new Reminder());
		$reminder->setTitle('Tyres');
		$reminder->setMode(Reminder::DATE);
		$reminder->setDueDate(new \DateTime('2030-01-01'));
		$reminder->setState(Reminder::PLANNED);
		$reminder->setOccurrence(1);

		return $reminder;
	}

	/**
	 * Every write of a reminder finds it under the hold: a snooze or a dismiss racing a record that
	 * closes the reminder sees what the record left.
	 *
	 * @param list<string> $expected
	 * @dataProvider reminderWrites
	 */
	public function testAReminderIsWrittenUnderTheHold(string $action, array $expected): void {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('now')->willReturn(new \DateTimeImmutable('@' . self::NOW));
		$service = new ReminderService(
			$this->rows(ReminderMapper::class, $this->reminder()),
			$this->createMock(VehicleService::class),
			$this->gate,
			$this->vehicles,
			$this->createMock(IServiceTemplates::class),
			$this->createMock(Jurisdictions::class),
			$this->createMock(OdoReadingMapper::class),
			$time,
			$this->db,
			$this->createMock(NotificationService::class),
			$this->createMock(UserZone::class),
			$this->createMock(Publisher::class),
		);
		$fields = ['title' => 'Tyres', 'mode' => Reminder::DATE, 'due_date' => '2030-01-01'];

		match ($action) {
			'create' => $service->create(self::OWNER, self::VEHICLE, $fields + ['client_uuid' => self::CLIENT_UUID]),
			'update' => $service->update(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN, $fields),
			'delete' => $service->delete(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN),
			'restore' => $service->restore(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN),
			'snooze' => $service->snooze(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN, '2030-01-01'),
			'dismiss' => $service->dismiss(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN),
		};

		$this->assertSame($expected, $this->transaction());
	}

	/** @return iterable<string, array{string, list<string>}> */
	public static function reminderWrites(): iterable {
		yield 'create' => ['create', ['begin', 'hold', 'client uuid', 'insert', 'commit']];
		yield 'update' => ['update', ['begin', 'hold', 'find', 'update', 'commit']];
		yield 'delete' => ['delete', ['begin', 'hold', 'find', 'delete', 'commit']];
		yield 'restore' => ['restore', ['begin', 'hold', 'find', 'restore', 'commit']];
		yield 'snooze' => ['snooze', ['begin', 'hold', 'find', 'update', 'commit']];
		yield 'dismiss' => ['dismiss', ['begin', 'hold', 'find', 'update', 'commit']];
	}

	/**
	 * Both recipient lists are read and written under the hold, and an account is asked after
	 * there: asked before, an erasure could finish in between and the row would wait for whoever
	 * takes the name next. Whether the caller may add the account is asked there too: asked before,
	 * a revoke could commit in between, prune nobody, and leave on the list an account it shut
	 * out.
	 *
	 * @param list<string> $expected
	 * @dataProvider recipientWrites
	 */
	public function testARecipientIsWrittenUnderTheHold(string $action, array $expected): void {
		$listed = new ReminderRecipient();
		$listed->setVehicleId(7);
		$listed->setUserId('bob');
		$listed->setCreatedBy(self::OWNER);
		$recipients = $this->createMock(ReminderRecipientMapper::class);
		$recipients->method('findVehicleIds')->willReturn([7]);
		// The repair step finds bob to drop; add() must not find bob listed already.
		$recipients->method('findByVehicle')->willReturnCallback($this->noted('recipients', $action === 'drop strangers' ? [$listed] : []));
		$recipients->method('insert')->willReturnCallback($this->noted('insert', self::inserted()));
		$recipients->method('deleteByUser')->willReturnCallback($this->noted('delete'));
		$bookingRecipients = $this->createMock(BookingRecipientMapper::class);
		$bookingRecipients->method('findByVehicle')->willReturnCallback($this->noted('recipients', []));
		$bookingRecipients->method('insert')->willReturnCallback($this->noted('insert', self::inserted()));
		$bookingRecipients->method('deleteOne')->willReturnCallback($this->noted('delete'));
		$users = $this->createMock(IUserManager::class);
		$users->method('userExists')->willReturn(true);
		$names = $this->createMock(Names::class);
		$names->method('spelled')->willReturnArgument(1);
		$names->method('existsNow')->willReturnCallback($this->noted('exists', true));
		$sharable = $this->createMock(Sharable::class);
		$sharable->method('reaches')->willReturnCallback($this->noted('admits', $action !== 'drop strangers'));
		$this->vehicles->method('findAnyById')->willReturnCallback($this->noted('vehicle', $this->vehicle));
		$service = new RecipientService(
			$recipients,
			$bookingRecipients,
			$this->gate,
			$this->vehicles,
			$users,
			$this->createMock(IGroupManager::class),
			$names,
			$sharable,
			$this->createMock(VehicleAccess::class),
			$this->createMock(NotificationService::class),
			$this->db,
		);

		match ($action) {
			'add' => $service->add(self::OWNER, self::VEHICLE, 'bob'),
			'remove' => $service->remove(self::OWNER, self::VEHICLE, 'bob'),
			'add booking' => $service->addBooking(self::OWNER, self::VEHICLE, 'bob', Access::USER),
			'remove booking' => $service->removeBooking(self::OWNER, self::VEHICLE, Access::USER, 'bob'),
			'drop strangers' => $service->dropStrangers(),
		};

		$this->assertSame($expected, $this->transaction());
	}

	/** @return iterable<string, array{string, list<string>}> */
	public static function recipientWrites(): iterable {
		yield 'add' => ['add', ['begin', 'hold', 'admits', 'recipients', 'exists', 'insert', 'commit']];
		yield 'remove' => ['remove', ['begin', 'hold', 'recipients', 'delete', 'commit']];
		yield 'add booking' => ['add booking', ['begin', 'hold', 'recipients', 'admits', 'exists', 'vehicle', 'insert', 'commit']];
		yield 'remove booking' => ['remove booking', ['begin', 'hold', 'recipients', 'delete', 'commit']];
		yield 'drop strangers' => ['drop strangers', ['begin', 'hold', 'vehicle', 'recipients', 'admits', 'admits', 'delete', 'commit']];
	}

	/**
	 * A budget is written under the hold, after the year it claims and the currency it is in are
	 * read there: two creates of one year at once are one budget. A retry's uuid is looked for
	 * first, since its own budget holds the year.
	 *
	 * @param list<string> $expected
	 * @dataProvider budgetWrites
	 */
	public function testABudgetIsWrittenUnderTheHold(string $action, array $expected): void {
		$budget = $this->row(new Budget());
		$budget->setYear(2026);
		$budget->setAmount(100000);
		$budget->setNet(true);
		$budget->setWarned(0);
		$budgets = $this->rows(BudgetMapper::class, $budget);
		$budgets->method('findYear')->willReturnCallback($this->noted('year'));
		$this->vehicle->setCurrency('EUR');
		$this->vehicles->method('findByUuid')->willReturnCallback($this->noted('vehicle', $this->vehicle));
		$service = new BudgetService($budgets, $this->gate, $this->vehicles, $this->db, $this->createMock(BudgetWarnings::class));
		$fields = ['year' => 2026, 'amount' => 100000, 'net' => true];

		match ($action) {
			'create' => $service->create(self::OWNER, self::VEHICLE, $fields + ['client_uuid' => self::CLIENT_UUID]),
			'update' => $service->update(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN, $fields),
			'delete' => $service->delete(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN),
		};

		$this->assertSame($expected, $this->transaction());
	}

	/** @return iterable<string, array{string, list<string>}> */
	public static function budgetWrites(): iterable {
		yield 'create' => ['create', ['begin', 'hold', 'client uuid', 'vehicle', 'year', 'insert', 'commit']];
		yield 'update' => ['update', ['begin', 'hold', 'find', 'update', 'commit']];
		yield 'delete' => ['delete', ['begin', 'hold', 'find', 'delete', 'commit']];
	}

	/**
	 * An outage is written under the hold, after the vehicle, its open outage and the span are read
	 * there: two at once are one open outage and a conflict. A retry's uuid is looked for first,
	 * since its own outage is the open one. Whom it tells is read under the hold too, and told after
	 * the commit, as is the Activity Row of a change of the present Status.
	 *
	 * @param list<string> $expected
	 * @dataProvider outageWrites
	 */
	public function testAnOutageIsWrittenUnderTheHold(string $action, array $expected): void {
		$outage = $this->row(new Outage());
		$outage->setStatus(Outage::DEFECTIVE);
		$outage->setStartedAt(self::NOW - 3600);
		$outages = $this->rows(OutageMapper::class, $outage);
		$outages->method('findOpenAmong')->willReturnCallback($this->noted('open', $action === 'switch' ? [7 => $outage] : []));
		$outages->method('findOverlapping')->willReturnCallback($this->noted('span'));
		$this->vehicles->method('findByUuid')->willReturnCallback($this->noted('vehicle', $this->vehicle));
		$notices = $this->createMock(OutageNotices::class);
		$notices->method('choose')->willReturnCallback($this->noted('bookers', []));
		$notices->method('tell')->willReturnCallback($this->noted('tell'));
		$publisher = $this->createMock(Publisher::class);
		$publisher->method('publish')->willReturnCallback($this->noted('row'));
		$service = new OutageService($outages, $this->gate, $this->vehicles, $this->clock(), $this->db, $this->createMock(UserZone::class), $notices, $publisher);
		$fields = ['status' => Outage::WORKSHOP, 'started_at_off' => 120, 'client_uuid' => self::CLIENT_UUID];

		match ($action) {
			'set' => $service->set(self::OWNER, self::VEHICLE, $fields),
			'switch' => $service->set(self::OWNER, self::VEHICLE, $fields + ['replaces' => self::ROW, 'updated_at' => self::TOKEN]),
			'update' => $service->update(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN, ['started_at' => self::NOW - 60, 'started_at_off' => 120]),
			'end' => $service->end(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN, ['ended_at_off' => 120]),
			'delete' => $service->delete(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN),
			'restore' => $service->restore(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN),
		};

		$this->assertSame($expected, array_slice($this->calls, -count($expected)));
	}

	/** @return iterable<string, array{string, list<string>}> */
	public static function outageWrites(): iterable {
		yield 'set' => ['set', ['begin', 'hold', 'client uuid', 'vehicle', 'open', 'span', 'bookers', 'insert', 'commit', 'tell', 'row']];
		yield 'switch' => ['switch', ['begin', 'hold', 'client uuid', 'vehicle', 'open', 'span', 'update', 'bookers', 'insert', 'commit', 'tell', 'row']];
		yield 'update' => ['update', ['begin', 'hold', 'find', 'span', 'bookers', 'update', 'commit', 'tell']];
		yield 'end' => ['end', ['begin', 'hold', 'find', 'update', 'commit', 'row']];
		yield 'delete' => ['delete', ['begin', 'hold', 'find', 'delete', 'commit', 'row']];
		yield 'restore' => ['restore', ['begin', 'hold', 'find', 'restore', 'vehicle', 'span', 'commit']];
	}

	/**
	 * A cost centre hangs off its owner, not a vehicle. A code or name is claimed under the owner's
	 * hold, so two records of one name cannot both find it free, and a retry's uuid is looked for
	 * before its own record's name is; a delete holds the record itself
	 * and reads it again before it asks whether a row names it, as a row that names it holds it
	 * (CostCentreLinks), and a delete sent twice at once finds the first one's (docs/api.md#retried-deletes). An
	 * edit reads the record first, to know whose list to hold; its token guards that read.
	 *
	 * @param list<string> $expected
	 * @dataProvider centreWrites
	 */
	public function testACostCentreIsWrittenUnderItsHold(string $action, array $expected): void {
		$centre = self::centre(31, self::OWNER, null);
		$centre->setUuid(self::ROW);
		$centre->setUpdatedAt(self::TOKEN);
		$centres = $this->rows(CostCentreMapper::class, $centre);
		$centres->method('findByUuid')->willReturnCallback($this->noted('find', $centre));
		$centres->method('findBy')->willReturnCallback($this->noted('taken'));
		$centres->method('hold')->willReturnCallback($this->noted('hold centre'));
		$centres->method('isNamed')->willReturnCallback($this->noted('named', false));
		$this->vehicles->method('holdOwner')->willReturnCallback($this->noted('hold owner'));
		$service = new CostCentreService($centres, $this->vehicles, $this->createMock(VehicleService::class), $this->db);
		$fields = ['code' => '4711', 'name' => 'Vertrieb'];

		match ($action) {
			'create' => $service->create(self::OWNER, $fields + ['client_uuid' => self::CLIENT_UUID]),
			'update' => $service->update(self::OWNER, self::ROW, self::TOKEN, $fields),
			'delete' => $service->delete(self::OWNER, self::ROW, self::TOKEN),
		};

		$this->assertSame($expected, $this->transaction());
	}

	/** @return iterable<string, array{string, list<string>}> */
	public static function centreWrites(): iterable {
		yield 'create' => ['create', ['begin', 'hold owner', 'client uuid', 'taken', 'taken', 'insert', 'commit']];
		yield 'update' => ['update', ['begin', 'find', 'hold owner', 'taken', 'taken', 'update', 'commit']];
		yield 'delete' => ['delete', ['begin', 'find', 'hold centre', 'find', 'named', 'delete', 'commit']];
	}

	/**
	 * A new grant asks whether its grantee still exists under the hold, after the grant committed
	 * (GrantService::took()): asked before, an erasure could finish in between and the grant would
	 * wait for whoever takes the name next.
	 *
	 * @dataProvider grantees
	 */
	public function testANewGrantAsksAfterItsGranteeUnderTheHold(bool $exists, array $expected): void {
		try {
			$this->granting(self::OWNER, $exists)->grant(self::OWNER, self::VEHICLE, ['grantee' => 'bob', 'grantee_type' => Access::USER, 'role' => 'driver']);
		} catch (\InvalidArgumentException) {
			// The vanished grantee's refusal, once the row is gone again.
		}

		$this->assertSame(['begin', 'hold', 'owner', 'grants', 'insert', 'commit'], $this->transaction(1));
		$this->assertSame($expected, $this->transaction(2));
	}

	/**
	 * The access check read the owner before the hold. A transfer to the grantee that commits in
	 * between would leave the new owner holding a grant, which becomes real access once the
	 * vehicle moves on; a grant before the transfer would have been spent by it.
	 */
	public function testAGrantOnAVehicleTransferredBeforeTheHoldIsRefused(): void {
		try {
			$this->granting('bob', true)->grant(self::OWNER, self::VEHICLE, ['grantee' => 'bob', 'grantee_type' => Access::USER, 'role' => 'driver']);
			$this->fail('granted on a vehicle the caller no longer owns');
		} catch (AccessDeniedException) {
		}

		$this->assertSame(['begin', 'hold', 'owner', 'rollback'], $this->calls);
	}

	/**
	 * A grant that takes `log` cancels its grantee's bookings in its own transaction, under the hold
	 * (BookingService::lapse()), and tells them only after the commit: a notification out before a
	 * rollback would go out again.
	 */
	public function testARevokeCancelsBookingsUnderTheHoldAndTellsAfterTheCommit(): void {
		$pool = $this->createMock(BookingService::class);
		$pool->method('lapse')->willReturnCallback($this->noted('lapse', []));
		$pool->method('tellLapsed')->willReturnCallback($this->noted('tell'));

		$this->granting(self::OWNER, true, $pool)->revoke(self::OWNER, self::VEHICLE, self::ROW);

		$this->assertSame(['begin', 'hold', 'grant', 'recipients', 'delete', 'lapse', 'commit', 'tell', 'grants'], $this->calls);
	}

	/** A GrantService whose vehicle is owned by `$owner` under the hold, and whose grantee bob exists or not. */
	private function granting(string $owner, bool $exists, ?BookingService $pool = null): GrantService {
		$driver = new Access();
		$driver->setId(13);
		$driver->setUuid(self::ROW);
		$driver->setVehicleId(7);
		$driver->setGrantee('bob');
		$driver->setGranteeType(Access::USER);
		$driver->setRole('driver');
		$driver->setUpdatedAt(self::TOKEN);
		$grants = $this->createMock(AccessMapper::class);
		$grants->method('findOnVehicle')->willReturnCallback($this->noted('grant', $driver));
		$grants->method('findAnyOnVehicle')->willReturnCallback($this->noted('grant', $driver));
		$grants->method('softDelete')->willReturnCallback($this->noted('delete', $driver));
		$grants->method('findAnyByUuid')->willThrowException(new DoesNotExistException('none'));
		$grants->method('findByVehicle')->willReturnCallback($this->noted('grants', []));
		$grants->method('insert')->willReturnCallback($this->noted('insert', self::inserted()));
		$grants->method('discard')->willReturnCallback($this->noted('discard'));
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('bob');
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($user);
		$users->method('userExists')->willReturn(true);
		$names = $this->createMock(Names::class);
		$names->method('spelled')->willReturnArgument(1);
		$names->method('existsNow')->willReturnCallback($this->noted('exists', $exists));
		$sharable = $this->createMock(Sharable::class);
		$sharable->method('reaches')->willReturn(true);
		$this->vehicles->method('findAnyById')->willReturnCallback($this->noted('vehicle', $this->vehicle));
		$this->vehicles->method('ownerOf')->willReturnCallback($this->noted('owner', $owner));
		$recipients = $this->createMock(ReminderRecipientMapper::class);
		$recipients->method('findByVehicle')->willReturnCallback($this->noted('recipients', []));

		return new GrantService(
			$grants,
			$this->gate,
			$this->createMock(VehicleAccess::class),
			$this->vehicles,
			$recipients,
			$this->createMock(BookingRecipientMapper::class),
			$users,
			$this->createMock(IGroupManager::class),
			$names,
			$sharable,
			$this->createMock(GrantNotices::class),
			$this->createMock(NotificationService::class),
			$this->createMock(BookingNotices::class),
			$this->db,
			$this->createMock(Pending::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(SyncEpoch::class),
			$pool ?? $this->createMock(BookingService::class),
			$this->createMock(Publisher::class),
		);
	}

	/** @return iterable<string, array{bool, list<string>}> */
	public static function grantees(): iterable {
		yield 'still there' => [true, ['begin', 'hold', 'exists', 'commit']];
		yield 'deleted meanwhile' => [false, ['begin', 'hold', 'exists', 'vehicle', 'recipients', 'discard', 'commit']];
	}

	/**
	 * A merge or a delete of a partner holds every vehicle whose trips it may move before it moves
	 * one: the owner's, and any other whose trips link the record. A vehicle that comes to either
	 * while the holds are taken - a transfer in, a vehicle the owner adds, a trip that comes to link
	 * the record - is held too.
	 *
	 * @dataProvider partnerWrites
	 */
	public function testAPartnerMergeOrDeleteHoldsAVehicleThatCameWhileItTookTheHolds(string $action, string $came): void {
		$late = new Vehicle();
		$late->setId(9);
		$moved = new Trip();
		$moved->setId(21);
		$moved->setVehicleId(9);
		$owned = 0;
		$linking = 0;
		$vehicles = $this->createMock(VehicleMapper::class);
		$vehicles->method('hold')->willReturnCallback(function (int $id): void {
			$this->calls[] = 'hold ' . $id;
		});
		$vehicles->method('findAnyOwnedBy')->willReturnCallback(function () use (&$owned, $came, $late): array {
			return $came === 'owned' && $owned++ > 0 ? [$this->vehicle, $late] : [$this->vehicle];
		});
		$vehicles->method('findAnyById')->willReturn($late);
		$trips = $this->createMock(TripMapper::class);
		$trips->method('findAnyLinking')->willReturnCallback(function () use (&$linking, $came, $moved): array {
			return $came === 'linking' && $linking++ > 0 ? [$moved] : [];
		});
		$partners = $this->createMock(PartnerMapper::class);
		$stored = static function (string $uuid): Partner {
			$partner = new Partner();
			$partner->setId($uuid === self::ROW ? 11 : 12);
			$partner->setUuid($uuid);
			$partner->setUserId(self::OWNER);
			$partner->setUpdatedAt(self::TOKEN);

			return $partner;
		};
		$partners->method('findByUuid')->willReturnCallback($stored);
		$partners->method('findAnyByUuid')->willReturnCallback($stored);
		$partners->method('softDelete')->willReturnCallback($this->noted('erase', static fn (Partner $partner): Partner => $partner));
		$tripService = $this->createMock(TripService::class);
		$tripService->method('relink')->willReturnCallback($this->noted('relink'));
		$service = new PartnerService($partners, $trips, $vehicles, $this->createMock(VehicleService::class), $tripService, $this->db, $this->createMock(LoggerInterface::class), $this->createMock(UnitDefaults::class), $this->createMock(LogbookPeriods::class));

		match ($action) {
			'merge' => $service->merge(self::OWNER, self::ROW, self::TOKEN, self::CLIENT_UUID),
			'delete' => $service->delete(self::OWNER, self::ROW, self::TOKEN),
		};

		$holds = array_values(array_filter($this->calls, static fn (string $call): bool => str_starts_with($call, 'hold ')));
		$this->assertSame(['hold 7', 'hold 9'], $holds);
		$writes = array_keys(array_filter($this->calls, static fn (string $call): bool => in_array($call, ['relink', 'erase'], true)));
		$this->assertNotSame([], $writes);
		$this->assertLessThan($writes[0], array_search('hold 9', $this->calls, true), 'a write before the late vehicle was held');
	}

	/**
	 * A transfer that takes a cost centre of the new owner's list for the vehicle's entries holds it
	 * first and reads it again, as an entry write does (CostCentreLinks): a delete of it at the same
	 * time either waits and then finds it named, or has deleted it, and the transfer looks on: for
	 * a record of the name, else it copies the record afresh.
	 *
	 * @param list<string> $expected
	 * @dataProvider reusedCentres
	 */
	public function testATransferHoldsTheCostCentreItReuses(bool $deleted, bool $named, array $expected): void {
		$theirs = self::centre(31, 'alice', null);
		$found = self::centre(41, 'bob', null);
		$byName = $named ? self::centre(50, 'bob', null) : null;
		$trip = new Trip();
		$trip->setId(21);
		$trip->setVehicleId(7);
		$trip->setCostCentreId(31);
		$names = $this->createMock(Names::class);
		$names->method('spelled')->willReturn('bob');
		$this->vehicles->method('findByUuid')->willReturn($this->vehicle);
		$this->vehicles->method('updateChecked')->willReturnArgument(0);
		$trips = $this->createMock(TripMapper::class);
		$trips->method('findAnyLinkingOn')->willReturnCallback(static fn (int $id, string $column = 'partner_id'): array => $column === 'cost_centre_id' ? [$trip] : []);
		$centres = $this->createMock(CostCentreMapper::class);
		$centres->method('namedOn')->willReturn([]);
		$centres->method('findBy')->willReturnCallback(static fn (string $userId, string $column, string $value): ?CostCentre => $column === 'code' ? $found : $byName);
		$centres->method('findAnyOf')->willReturnCallback($this->noted('read centre', static fn (array $ids): array => match ($ids) {
			[31] => [31 => $theirs],
			[41] => [41 => self::centre(41, 'bob', $deleted ? self::NOW : null)],
			[50] => [50 => $byName],
		}));
		$centres->method('hold')->willReturnCallback(function (int $id): void {
			$this->calls[] = 'hold centre ' . $id;
		});
		$centres->method('insert')->willReturnCallback($this->noted('insert centre', static function (CostCentre $copy): CostCentre {
			$copy->setId(42);

			return $copy;
		}));
		$tripService = $this->createMock(TripService::class);
		$tripService->method('relinkCostCentre')->willReturnCallback(function (string $by, Vehicle $vehicle, Trip $trip, CostCentre $to): void {
			$this->calls[] = 'relink to ' . $to->getId();
		});
		$names->method('existsNow')->willReturn(true);
		$service = new TransferService(
			$this->vehicles,
			$this->createMock(AccessMapper::class),
			$this->createMock(ReminderRecipientMapper::class),
			$this->createMock(AuditMapper::class),
			$trips,
			$this->createMock(PartnerMapper::class),
			$centres,
			$tripService,
			$this->createMock(GrantNotices::class),
			$this->createMock(BookingNotices::class),
			$this->createMock(VehicleAccess::class),
			$this->createMock(SyncEpoch::class),
			$names,
			$this->db,
			$this->createMock(BookingService::class),
		);

		$service->transfer(self::VEHICLE, 'bob');

		$this->assertSame($expected, array_values(array_filter($this->calls, static fn (string $call): bool => str_contains($call, 'centre') || str_starts_with($call, 'relink'))));
	}

	/**
	 * A transfer asks whether the new owner still exists under the hold: an erasure that committed
	 * after Names::spelled() found the account would leave the vehicle to a raw uid that a new
	 * account could take (docs/adr/0008-erasing-a-driver-pseudonymises.md).
	 */
	public function testATransferAsksAfterTheNewOwnerUnderTheHold(): void {
		$names = $this->createMock(Names::class);
		$names->method('spelled')->willReturn('bob');
		$this->vehicles->method('findByUuid')->willReturn($this->vehicle);
		$this->vehicles->method('holdBeside')->willReturnCallback($this->noted('hold'));
		$names->method('existsNow')->willReturnCallback($this->noted('exists', false));
		$service = new TransferService(
			$this->vehicles,
			$this->createMock(AccessMapper::class),
			$this->createMock(ReminderRecipientMapper::class),
			$this->createMock(AuditMapper::class),
			$this->createMock(TripMapper::class),
			$this->createMock(PartnerMapper::class),
			$this->createMock(CostCentreMapper::class),
			$this->createMock(TripService::class),
			$this->createMock(GrantNotices::class),
			$this->createMock(BookingNotices::class),
			$this->createMock(VehicleAccess::class),
			$this->createMock(SyncEpoch::class),
			$names,
			$this->db,
			$this->createMock(BookingService::class),
		);

		try {
			$service->transfer(self::VEHICLE, 'bob');
			$this->fail('transferred to an account that is gone');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('No such user: bob', $e->getMessage());
		}

		$this->assertSame(['begin', 'hold', 'exists', 'rollback'], $this->calls);
	}

	/**
	 * An erasure holds every vehicle the account has a grant or a booking on, in id order, beside
	 * those it owns and whose lists it is on: a booking made for it that asked userExists() before
	 * the account went then commits first, and is renamed and cancelled here, not left under the
	 * raw uid.
	 */
	public function testAnErasureHoldsEveryVehicleItsAccountMayBookOrBooked(): void {
		$vehicles = $this->createMock(VehicleMapper::class);
		$vehicles->method('findAnyOwnedBy')->willReturn([]);
		$vehicles->method('hold')->willReturnCallback(function (int $id): void {
			$this->calls[] = 'hold ' . $id;
		});
		$recipients = $this->createMock(ReminderRecipientMapper::class);
		$recipients->method('findVehicleIds')->willReturn([4]);
		$grants = $this->createMock(AccessMapper::class);
		$grants->method('findVehicleIdsOf')->willReturn([3, 4]);
		$bookings = $this->createMock(BookingMapper::class);
		$bookings->method('findVehicleIdsOf')->willReturn([5]);
		$tables = $this->createMock(AccountTables::class);
		$tables->method('all')->willReturn([]);
		$service = new ErasureService(
			$this->db,
			$this->createMock(ISecureRandom::class),
			$recipients,
			$this->createMock(BookingRecipientMapper::class),
			$this->createMock(PartnerMapper::class),
			$this->createMock(CostCentreMapper::class),
			$vehicles,
			$tables,
			$this->createMock(SyncEpoch::class),
			$this->createMock(IUserManager::class),
			$this->createMock(GrantService::class),
			$this->createMock(VehicleService::class),
			$this->createMock(GrantNotices::class),
			$this->pending(),
			$this->createMock(LoggerInterface::class),
			$grants,
			$bookings,
			$this->createMock(BookingService::class),
			$this->createMock(IJobList::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(Names::class),
			$this->createMock(ActivityErasure::class),
		);

		$service->erase('bob');

		$this->assertSame(['begin', 'hold 3', 'hold 4', 'hold 5', 'commit'], $this->calls);
	}

	/**
	 * lapse() asks who may book of the vehicle as it stands under the hold, not of the copy its
	 * caller read before: a transfer that committed in between made somebody else the owner, who
	 * books by owning and holds no grant.
	 */
	public function testALapseAsksOfTheVehicleAsItStandsUnderTheHold(): void {
		$moved = new Vehicle();
		$moved->setId(7);
		$moved->setUserId('bob');
		$this->vehicles->method('findAnyById')->willReturn($moved);
		$booking = $this->booking(Booking::BOOKED);
		$booking->setUserId('bob');
		$bookings = $this->createMock(BookingMapper::class);
		$bookings->method('findSpanning')->willReturn([$booking]);
		$bookings->method('updateChecked')->willReturnCallback($this->noted('cancel', static fn ($row) => $row));
		$access = $this->createMock(VehicleAccess::class);
		$access->method('may')->willReturnCallback(static fn (string $uid, string $operation, Vehicle $vehicle): bool => $vehicle->getUserId() === $uid);
		$service = new BookingService(
			$bookings,
			$this->createMock(TripMapper::class),
			$this->gate,
			$this->vehicles,
			$access,
			$this->createMock(IUserManager::class),
			$this->createMock(Names::class),
			$this->createMock(BookingNotices::class),
			$this->clock(),
			$this->createMock(UserZone::class),
			$this->db,
			$this->createMock(LoggerInterface::class),
			$this->createMock(CostCentreLinks::class),
			$this->createMock(Publisher::class),
			$this->createMock(OutageNotices::class),
		);

		$this->assertSame([], $service->lapse($this->vehicle));
		$this->assertNotContains('cancel', $this->calls);
	}

	/**
	 * An erasure cancels the account's bookings on every vehicle it holds and does not close, one
	 * it owned until a transfer just before the hold included: there it may have booked through a
	 * group.
	 */
	public function testAnErasureCancelsOnAVehicleItGaveAwayBeforeTheHold(): void {
		$given = new Vehicle();
		$given->setId(7);
		$given->setUserId('carol');
		$vehicles = $this->createMock(VehicleMapper::class);
		$vehicles->method('findAnyOwnedBy')->willReturn([$given]);
		$vehicles->method('findAnyById')->willReturn($given);
		$table = $this->createMock(BookingMapper::class);
		$table->method('names')->willReturn(true);
		$table->method('pseudonymise')->willReturn(1);
		$tables = $this->createMock(AccountTables::class);
		$tables->method('all')->willReturn([$table]);
		$pool = $this->createMock(BookingService::class);
		$pool->method('lapse')->willReturnCallback(function (Vehicle $vehicle): array {
			$this->calls[] = 'lapse ' . $vehicle->getId();

			return [];
		});
		$service = new ErasureService(
			$this->db,
			$this->createMock(ISecureRandom::class),
			$this->createMock(ReminderRecipientMapper::class),
			$this->createMock(BookingRecipientMapper::class),
			$this->createMock(PartnerMapper::class),
			$this->createMock(CostCentreMapper::class),
			$vehicles,
			$tables,
			$this->createMock(SyncEpoch::class),
			$this->createMock(IUserManager::class),
			$this->createMock(GrantService::class),
			$this->createMock(VehicleService::class),
			$this->createMock(GrantNotices::class),
			$this->pending(),
			$this->createMock(LoggerInterface::class),
			$this->createMock(AccessMapper::class),
			$this->createMock(BookingMapper::class),
			$pool,
			$this->createMock(IJobList::class),
			$this->createMock(ITimeFactory::class),
			$this->createMock(Names::class),
			$this->createMock(ActivityErasure::class),
		);

		$service->erase('bob');

		$this->assertContains('lapse 7', $this->calls);
	}

	/** An erasure's marks, which these cases leave unread. */
	private function pending(): Pending {
		$pending = $this->createMock(Pending::class);
		$pending->method('beginErasure')->willReturn(['mark', ErasureService::PREFIX . 'k3x9']);

		return $pending;
	}

	/** @return iterable<string, array{bool, bool, list<string>}> */
	public static function reusedCentres(): iterable {
		yield 'still there' => [false, false, ['read centre', 'hold centre 41', 'read centre', 'relink to 41']];
		yield 'deleted meanwhile' => [true, false, ['read centre', 'hold centre 41', 'read centre', 'insert centre', 'relink to 42']];
		yield 'deleted meanwhile, another of the name' => [true, true, ['read centre', 'hold centre 41', 'read centre', 'hold centre 50', 'read centre', 'relink to 50']];
	}

	private static function centre(int $id, string $userId, ?int $deletedAt): CostCentre {
		$centre = new CostCentre();
		$centre->setId($id);
		$centre->setUserId($userId);
		$centre->setCode('4711');
		$centre->setName('Vertrieb');
		$centre->setArchived(false);
		$centre->setDeletedAt($deletedAt);

		return $centre;
	}

	/** @return iterable<string, array{string, string}> */
	public static function partnerWrites(): iterable {
		foreach (['merge', 'delete'] as $action) {
			yield "$action, a vehicle the owner gained" => [$action, 'owned'];
			yield "$action, a vehicle whose trip came to link the record" => [$action, 'linking'];
		}
	}

	/**
	 * A partner's delete sent again while the first is still on its way reads the record live.
	 * Under the holds it finds the first one's, and answers that (docs/api.md#retried-deletes).
	 */
	public function testAPartnerDeleteSentTwiceAtOnceAnswersTheFirstUnderTheHolds(): void {
		$vehicles = $this->createMock(VehicleMapper::class);
		$vehicles->method('hold')->willReturnCallback($this->noted('hold'));
		$vehicles->method('findAnyOwnedBy')->willReturn([$this->vehicle]);
		$trips = $this->createMock(TripMapper::class);
		$trips->method('findAnyLinking')->willReturn([]);
		$reads = 0;
		$partners = $this->createMock(PartnerMapper::class);
		$partners->method('findAnyByUuid')->willReturnCallback(function () use (&$reads): Partner {
			$this->calls[] = 'find';
			$partner = new Partner();
			$partner->setId(11);
			$partner->setUuid(self::ROW);
			$partner->setUserId(self::OWNER);
			$partner->setUpdatedAt($reads++ === 0 ? self::TOKEN : self::NOW);
			$partner->setDeletedAt($reads === 1 ? null : self::NOW);

			return $partner;
		});
		$partners->expects($this->never())->method('softDelete');
		$service = new PartnerService($partners, $trips, $vehicles, $this->createMock(VehicleService::class), $this->createMock(TripService::class), $this->db, $this->createMock(LoggerInterface::class), $this->createMock(UnitDefaults::class), $this->createMock(LogbookPeriods::class));

		$this->assertSame(['uuid' => self::ROW, 'deleted_at' => self::NOW], $service->delete(self::OWNER, self::ROW, self::TOKEN));
		$this->assertSame(['begin', 'find', 'hold', 'find', 'commit'], $this->transaction());
	}
}
