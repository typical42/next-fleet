<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service;

use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\AuditMapper;
use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\BookingRecipientMapper;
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
use OCA\NextFleet\Db\Partner;
use OCA\NextFleet\Db\PartnerMapper;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Db\ReminderRecipientMapper;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\TripMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Exception\UnitsChangedException;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Service\AfterCommit;
use OCA\NextFleet\Service\BookingNotices;
use OCA\NextFleet\Service\BookingService;
use OCA\NextFleet\Service\CostCentreLinks;
use OCA\NextFleet\Service\CostsShown;
use OCA\NextFleet\Service\DocumentService;
use OCA\NextFleet\Service\EnergyService;
use OCA\NextFleet\Service\ExpenseService;
use OCA\NextFleet\Service\GrantNotices;
use OCA\NextFleet\Service\GrantService;
use OCA\NextFleet\Service\MaintenanceService;
use OCA\NextFleet\Service\Names;
use OCA\NextFleet\Service\NotificationService;
use OCA\NextFleet\Service\OdometerService;
use OCA\NextFleet\Service\OwnFiles;
use OCA\NextFleet\Service\PartnerService;
use OCA\NextFleet\Service\Pending;
use OCA\NextFleet\Service\ReminderService;
use OCA\NextFleet\Service\Sharable;
use OCA\NextFleet\Service\SyncEpoch;
use OCA\NextFleet\Service\TransferService;
use OCA\NextFleet\Service\TripService;
use OCA\NextFleet\Service\UnitDefaults;
use OCA\NextFleet\Service\UserZone;
use OCA\NextFleet\Service\VehicleAccess;
use OCA\NextFleet\Service\VehicleService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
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
	private VehicleService&MockObject $fleet;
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

		$this->fleet = $this->createMock(VehicleService::class);
		$this->fleet->method('reach')->willReturn($this->vehicle);
		$this->fleet->method('change')->willReturnCallback($this->noted('change'));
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
	 * @template E of Energy|Expense|Maintenance|Booking|Document
	 * @param E $row
	 * @return E
	 */
	private function row(Energy|Expense|Maintenance|Booking|Document $row): Energy|Expense|Maintenance|Booking|Document {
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
		$mapper->method('findAnyByUuid')->willReturnCallback($this->noted('client uuid', static fn () => throw new DoesNotExistException('none')));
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
			'energy' => new EnergyService($this->rows(EnergyMapper::class, $this->row(new Energy())), $this->odometer, $this->fleet, $this->vehicles, $this->createMock(Jurisdictions::class), $this->db, $this->createMock(CostsShown::class), $this->createMock(CostCentreLinks::class)),
			'expense' => new ExpenseService($this->rows(ExpenseMapper::class, $this->row(new Expense())), $this->fleet, $this->vehicles, $this->createMock(Jurisdictions::class), $this->db, $this->shownExpenses(), $this->createMock(CostCentreLinks::class)),
			'maintenance' => $this->workshop(),
		};
		match ($action) {
			'record' => $service->record(self::OWNER, self::VEHICLE, $fields + ['client_uuid' => self::CLIENT_UUID]),
			'update' => $service->update(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN, $fields),
			'delete' => $service->delete(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN),
			'restore' => $service->restore(self::OWNER, self::VEHICLE, self::ROW, self::TOKEN),
		};
	}

	/** The real rule, read off the owner's `may`: every expense is there for them. */
	private function shownExpenses(): CostsShown {
		return new CostsShown(new VehicleAccess($this->createMock(AccessMapper::class), $this->createMock(IUserManager::class), $this->createMock(IGroupManager::class)));
	}

	private function workshop(): MaintenanceService {
		$record = $this->row(new Maintenance());
		$record->setTitle('Oil change');
		$reminders = $this->createMock(ReminderService::class);
		$reminders->method('closable')->willReturnCallback($this->noted('reminder'));
		$reminderRows = $this->createMock(ReminderMapper::class);
		$reminderRows->method('findAnyByIds')->willReturnCallback($this->noted('reminder', []));

		return new MaintenanceService(
			$this->rows(MaintenanceMapper::class, $record),
			$this->odometer,
			$this->fleet,
			$this->vehicles,
			$this->createMock(Jurisdictions::class),
			$reminders,
			$reminderRows,
			new AfterCommit($this->db, $this->createMock(LoggerInterface::class)),
			$this->createMock(CostsShown::class),
			$this->createMock(CostCentreLinks::class),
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

	private function pool(Booking $found): BookingService {
		$bookings = $this->rows(BookingMapper::class, $found);
		$bookings->method('findLiveOverlapping')->willReturnCallback($this->noted('overlapping', []));
		$bookings->method('findOut')->willReturnCallback($this->noted('out'));
		$access = $this->createMock(VehicleAccess::class);
		$access->method('mayBooking')->willReturn(true);

		return new BookingService(
			$bookings,
			$this->createMock(TripMapper::class),
			$this->fleet,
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

		$this->assertSame(['begin', 'hold', 'client uuid', 'overlapping', 'insert', 'commit'], $this->transaction());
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
		yield 'change' => ['change', Booking::BOOKED, ['begin', 'hold', 'find', 'overlapping', 'update', 'commit']];
		yield 'cancel' => ['cancel', Booking::BOOKED, ['begin', 'hold', 'find', 'update', 'commit']];
		yield 'check out' => ['check out', Booking::BOOKED, ['begin', 'hold', 'find', 'out', 'update', 'commit']];
		yield 'check in' => ['check in', Booking::OUT, ['begin', 'hold', 'find', 'update', 'commit']];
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
			$this->fleet,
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

	/**
	 * A new grant asks whether its grantee still exists under the hold, after the grant committed
	 * (GrantService::took()): asked before, an erasure could finish in between and the grant would
	 * wait for whoever takes the name next.
	 *
	 * @dataProvider grantees
	 */
	public function testANewGrantAsksAfterItsGranteeUnderTheHold(bool $exists, array $expected): void {
		$grants = $this->createMock(AccessMapper::class);
		$grants->method('findAnyByUuid')->willThrowException(new DoesNotExistException('none'));
		$grants->method('findByVehicle')->willReturnCallback($this->noted('grants', []));
		$grants->method('insert')->willReturnCallback($this->noted('insert', self::inserted()));
		$grants->method('discard')->willReturnCallback($this->noted('discard'));
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('bob');
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($user);
		$users->method('userExists')->willReturnCallback($this->noted('exists', $exists));
		$sharable = $this->createMock(Sharable::class);
		$sharable->method('reaches')->willReturn(true);
		$this->vehicles->method('findAnyById')->willReturnCallback($this->noted('vehicle', $this->vehicle));
		$recipients = $this->createMock(ReminderRecipientMapper::class);
		$recipients->method('findByVehicle')->willReturnCallback($this->noted('recipients', []));
		$service = new GrantService(
			$grants,
			$this->fleet,
			$this->createMock(VehicleAccess::class),
			$this->vehicles,
			$recipients,
			$this->createMock(BookingRecipientMapper::class),
			$users,
			$this->createMock(IGroupManager::class),
			new Names($users, $this->createMock(IGroupManager::class)),
			$sharable,
			$this->createMock(GrantNotices::class),
			$this->createMock(NotificationService::class),
			$this->createMock(BookingNotices::class),
			$this->db,
			$this->createMock(Pending::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(SyncEpoch::class),
		);

		try {
			$service->grant(self::OWNER, self::VEHICLE, ['grantee' => 'bob', 'grantee_type' => Access::USER, 'role' => 'driver']);
		} catch (\InvalidArgumentException) {
			// The vanished grantee's refusal, once the row is gone again.
		}

		$this->assertSame(['begin', 'hold', 'grants', 'insert', 'commit'], $this->transaction(1));
		$this->assertSame($expected, $this->transaction(2));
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
		$partners->method('findByUuid')->willReturnCallback(static function (string $uuid): Partner {
			$partner = new Partner();
			$partner->setId($uuid === self::ROW ? 11 : 12);
			$partner->setUuid($uuid);
			$partner->setUserId(self::OWNER);
			$partner->setUpdatedAt(self::TOKEN);

			return $partner;
		});
		$partners->method('softDelete')->willReturnCallback($this->noted('erase', static fn (Partner $partner): Partner => $partner));
		$tripService = $this->createMock(TripService::class);
		$tripService->method('relink')->willReturnCallback($this->noted('relink'));
		$service = new PartnerService($partners, $trips, $vehicles, $this->fleet, $tripService, $this->db, $this->createMock(LoggerInterface::class), $this->createMock(UnitDefaults::class));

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
			$this->createMock(IUserManager::class),
			$names,
			$this->db,
		);

		$service->transfer(self::VEHICLE, 'bob');

		$this->assertSame($expected, array_values(array_filter($this->calls, static fn (string $call): bool => str_contains($call, 'centre') || str_starts_with($call, 'relink'))));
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
}
