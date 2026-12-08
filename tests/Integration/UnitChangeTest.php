<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\Command\UnitsCommand;
use OCA\NextFleet\Db\Audit;
use OCA\NextFleet\Db\AuditMapper;
use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Db\Reminder;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Db\ReminderReceipt;
use OCA\NextFleet\Db\ReminderReceiptMapper;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\TripMapper;
use OCA\NextFleet\Exception\AccessDeniedException;
use OCA\NextFleet\Exception\RefusedException;
use OCA\NextFleet\Exception\StaleUpdateException;
use OCA\NextFleet\Exception\UndoEndedException;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\EnergyService;
use OCA\NextFleet\Service\Entries\ExpenseService;
use OCA\NextFleet\Service\Entries\MaintenanceService;
use OCA\NextFleet\Service\Entries\OdometerService;
use OCA\NextFleet\Service\Entries\TripService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Figures\LogbookExport;
use OCA\NextFleet\Service\Figures\MileageClaimExport;
use OCA\NextFleet\Service\Reminders\ReminderEngine;
use OCA\NextFleet\Service\Reminders\ReminderService;
use OCA\NextFleet\Service\Units\UnitChange;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The unit change against the real database (docs/architecture.md#the-unit-change): a relabel
 * leaves every number, a conversion and its undo give each one back, and a kept logbook is only
 * relabelled.
 *
 * It writes to the instance it runs against (docs/development.md#testing).
 */
class UnitChangeTest extends TestCase {
	/** Not a Nextcloud account: `user_id` is a string column with no key on it. */
	private const OWNER = 'nextfleet-test-units-alice';
	private const STRANGER = 'nextfleet-test-units-bob';

	/** Every column that holds a value in a unit, by table, and a Reading's flag, which a conversion settles again. */
	private const MEASURED = [
		'fleet_odo_readings' => ['value', 'flagged'],
		'fleet_trips' => ['start_odo', 'end_odo', 'distance'],
		'fleet_energy' => ['odo', 'amount', 'unit_price', 'total'],
		'fleet_maintenance' => ['odo', 'closed_due_odo', 'next_due_odo'],
		'fleet_reminders' => ['due_odo', 'lead_odo', 'recur_odo'],
		'fleet_bookings' => ['out_odo', 'in_odo'],
	];

	private UnitChange $units;
	private VehicleService $vehicles;
	private TripService $trips;
	private IDBConnection $db;
	private int $now;

	protected function setUp(): void {
		$this->units = \OCP\Server::get(UnitChange::class);
		$this->vehicles = \OCP\Server::get(VehicleService::class);
		$this->trips = \OCP\Server::get(TripService::class);
		$this->db = \OCP\Server::get(IDBConnection::class);
		$this->now = \OCP\Server::get(ITimeFactory::class)->getTime();
		$this->forgetTestRows();
	}

	protected function tearDown(): void {
		$this->forgetTestRows();
	}

	/** The rows this suite invents, gone for real - a soft delete would outlive the run. */
	private function forgetTestRows(): void {
		// The command writes as `occ:units`, so its rows are found by the vehicle, not the author.
		$vehicles = $this->db->getQueryBuilder();
		$vehicles->select('id')->from('fleet_vehicles')
			->where($vehicles->expr()->in('user_id', $vehicles->createNamedParameter([self::OWNER, self::STRANGER], $vehicles::PARAM_STR_ARRAY)));
		$audit = \OCP\Server::get(AuditMapper::class);
		foreach ($vehicles->executeQuery()->fetchAll() as $row) {
			$ids = array_map(static fn (Audit $row): int => (int)$row->getId(), $audit->findForVehicle((int)$row['id']));
			// Oracle takes at most 1000 values in one IN.
			foreach (array_chunk($ids, 1000) as $chunk) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete('fleet_audit')->where($qb->expr()->in('id', $qb->createNamedParameter($chunk, $qb::PARAM_INT_ARRAY)));
				$qb->executeStatement();
			}
		}
		$tables = ['fleet_audit' => 'created_by', 'fleet_trips' => 'created_by', 'fleet_odo_readings' => 'created_by', 'fleet_energy' => 'created_by', 'fleet_expenses' => 'created_by', 'fleet_maintenance' => 'created_by', 'fleet_reminders' => 'created_by', 'fleet_reminder_receipts' => 'created_by', 'fleet_bookings' => 'created_by', 'fleet_partners' => 'user_id', 'fleet_vehicles' => 'user_id'];
		foreach ($tables as $table => $column) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter([self::OWNER, self::STRANGER], $qb::PARAM_STR_ARRAY)));
			$qb->executeStatement();
		}
	}

	/** @param array<string, mixed> $fields */
	private function vehicle(array $fields = []): string {
		return $this->vehicles->create(self::OWNER, $fields + ['plate' => 'B-UC 1', 'odo_unit' => 'km', 'volume_unit' => 'l', 'energy_types' => ['petrol']])->getUuid();
	}

	/** @param array<string, mixed> $fields */
	private function trip(string $uuid, int $day, array $fields): Trip {
		return $this->trips->record(self::OWNER, $uuid, $this->journey($day, $fields));
	}

	/**
	 * A whole trip, as record() and update() take it.
	 *
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private function journey(int $day, array $fields): array {
		$at = $this->now - (3000 - $day) * 86400;

		return $fields + [
			'started_at' => $at,
			'started_at_off' => 60,
			'ended_at' => $at + 3600,
			'ended_at_off' => 60,
			'category' => Trip::PRIVATE,
		];
	}

	private function token(string $uuid): int {
		return $this->vehicles->find(self::OWNER, $uuid)->getUpdatedAt();
	}

	/**
	 * Every measured value of the vehicle's rows, deleted ones too, by table and uuid.
	 *
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	private function values(string $uuid): array {
		$vehicleId = $this->vehicles->find(self::OWNER, $uuid)->getId();
		$values = [];
		foreach (self::MEASURED as $table => $columns) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('uuid', ...$columns)->from($table)
				->where($qb->expr()->eq('vehicle_id', $qb->createNamedParameter($vehicleId, $qb::PARAM_INT)))
				->orderBy('id');
			foreach ($qb->executeQuery()->fetchAll() as $row) {
				$values[$table][(string)$row['uuid']] = array_map(static fn (mixed $value): ?int => $value === null ? null : (int)$value, array_diff_key($row, ['uuid' => true]));
			}
		}

		return $values;
	}

	/** @return array<string, array<string, int>> each row's token, by table and uuid */
	private function tokens(string $uuid): array {
		$vehicleId = $this->vehicles->find(self::OWNER, $uuid)->getId();
		$tokens = [];
		foreach (array_keys(self::MEASURED) as $table) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('uuid', 'updated_at')->from($table)
				->where($qb->expr()->eq('vehicle_id', $qb->createNamedParameter($vehicleId, $qb::PARAM_INT)));
			foreach ($qb->executeQuery()->fetchAll() as $row) {
				$tokens[$table][(string)$row['uuid']] = (int)$row['updated_at'];
			}
		}

		return $tokens;
	}

	/** @return list<Audit> */
	private function trail(string $uuid): array {
		return \OCP\Server::get(AuditMapper::class)->findForVehicle((int)$this->vehicles->find(self::OWNER, $uuid)->getId());
	}

	public function testAThousandTripsRelabelWithNoValueChanged(): void {
		$uuid = $this->vehicle();
		$counter = 10000;
		for ($day = 0; $day < 1000; $day++) {
			$this->trip($uuid, $day, ['start_odo' => $counter, 'end_odo' => $counter + 37]);
			$counter += 37;
		}
		$values = $this->values($uuid);
		$tokens = $this->tokens($uuid);

		['vehicle' => $vehicle] = $this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi']);

		$this->assertSame('mi', $vehicle->getOdoUnit());
		$this->assertSame(47000, $vehicle->getOdoValue());
		$this->assertSame($values, $this->values($uuid));
		$this->assertSame($tokens, $this->tokens($uuid), 'a relabel moves no row');
		$trail = $this->trail($uuid);
		$this->assertCount(1, $trail);
		$this->assertSame(['odo_unit' => ['km', 'mi']], $trail[0]->getDiffJson()['fields']);
		$this->assertSame([], $trail[0]->getDiffJson()['converted']);
	}

	/**
	 * Readings, trips, a fill-up's counter, amount and price, the tank, a service's counter and a
	 * reminder's point and interval, one deleted fill-up among them: each changes once, and the
	 * undo gives each back. A total in cents never changes.
	 */
	public function testAConversionAndItsUndoGiveBackEveryOriginalValue(): void {
		$uuid = $this->vehicle(['tank_ml' => 50000]);
		$this->trip($uuid, 0, ['start_odo' => 1000, 'end_odo' => 1161]);
		$this->trip($uuid, 1, ['distance' => 40]);
		$energy = \OCP\Server::get(EnergyService::class);
		$fill = $energy->record(self::OWNER, $uuid, ['filled_at' => $this->now - 2990 * 86400, 'filled_at_off' => 60, 'energy' => 'petrol', 'amount' => 40000, 'unit_price' => 1799, 'odo' => 1250, 'full_tank' => true]);
		$gone = $energy->record(self::OWNER, $uuid, ['filled_at' => $this->now - 2989 * 86400, 'filled_at_off' => 60, 'energy' => 'petrol', 'amount' => 30000, 'total' => 5400]);
		$energy->delete(self::OWNER, $uuid, $gone['uuid'], $gone['updated_at']);
		\OCP\Server::get(MaintenanceService::class)->record(self::OWNER, $uuid, ['done_at' => $this->now - 2988 * 86400, 'done_at_off' => 60, 'title' => 'Service', 'odo' => 1300]);
		\OCP\Server::get(ReminderService::class)->create(self::OWNER, $uuid, ['title' => 'Oil', 'mode' => 'odo', 'due_odo' => 16000, 'recur_odo' => 15000]);
		$before = $this->values($uuid);

		$preview = $this->units->preview(self::OWNER, $uuid, ['odo_unit' => 'mi', 'volume_unit' => 'us_gal', 'convert' => 'odo_unit,volume_unit']);
		['vehicle' => $vehicle] = $this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi', 'volume_unit' => 'us_gal', 'convert' => ['odo_unit', 'volume_unit']]);
		$after = $this->values($uuid);

		$this->assertSame(['before' => 1300, 'after' => 808], $preview['reading']);
		$this->assertSame(['odo' => 777, 'amount' => 10567, 'unit_price' => 6810], $preview['fill_up']['after']);
		$this->assertSame(['before' => 50000, 'after' => 13209], $preview['tank_ml']);
		$this->assertSame(['mi', 'us_gal', 13209, 808], [$vehicle->getOdoUnit(), $vehicle->getVolumeUnit(), $vehicle->getTankMl(), $vehicle->getOdoValue()]);
		$trips = array_values($after['fleet_trips']);
		$this->assertSame(['start_odo' => 621, 'end_odo' => 721, 'distance' => null], $trips[0], 'its counters give its distance');
		$this->assertSame(25, $trips[1]['distance'], 'alone');
		$fills = array_values($after['fleet_energy']);
		$this->assertSame(['odo' => 777, 'amount' => 10567, 'unit_price' => 6810, 'total' => $before['fleet_energy'][$fill['uuid']]['total']], $fills[0]);
		$this->assertSame([7925, 5400], [$fills[1]['amount'], $fills[1]['total']], 'the deleted fill-up too');
		$reminder = array_values($after['fleet_reminders'])[0];
		$this->assertSame([9942, 9321], [$reminder['due_odo'], $reminder['recur_odo']]);
		$this->assertSame($preview['values'], $this->changed($before, $after) + 1, 'the tank is the one value outside the rows');

		$undone = $this->units->undo(self::OWNER, $uuid, $vehicle->getUpdatedAt());

		$this->assertSame(['km', 'l', 50000, 1300], [$undone->getOdoUnit(), $undone->getVolumeUnit(), $undone->getTankMl(), $undone->getOdoValue()]);
		$this->assertSame($before, $this->values($uuid));
		$changes = array_values(array_filter($this->trail($uuid), static fn (Audit $row): bool => $row->getEntity() === Audit::VEHICLE));
		$this->assertCount(2, $changes);
		$this->assertSame($changes[0]->getId(), $changes[1]->getDiffJson()['undoes']);
	}

	/**
	 * A handover's counters, the dues a service closed and set, and a reminder's lead are in the
	 * counter unit too, so they convert and come back. Engine hours beside the counter are no
	 * distance and stay as read.
	 */
	public function testHandoversDuesAndLeadsConvertAndComeBackWhileHoursStay(): void {
		$uuid = $this->vehicle(['second_unit' => 'h']);
		\OCP\Server::get(OdometerService::class)->record(self::OWNER, $uuid, ['read_at' => $this->now - 2 * 86400, 'read_at_off' => 60, 'value' => 812, 'counter' => OdoReading::SECOND]);
		$bookings = \OCP\Server::get(BookingService::class);
		$start = $this->now - $this->now % 60;
		$booking = $bookings->book(self::OWNER, $uuid, ['starts_at' => $start, 'starts_at_off' => 60, 'ends_at' => $start + 3600, 'ends_at_off' => 60]);
		$bookings->checkOut(self::OWNER, $uuid, $booking['uuid'], ['odo' => 52140, 'at_off' => 60]);
		$bookings->checkIn(self::OWNER, $uuid, $booking['uuid'], ['odo' => 52215, 'at_off' => 60]);
		$reminder = \OCP\Server::get(ReminderService::class)->create(self::OWNER, $uuid, ['title' => 'Oil', 'mode' => 'odo', 'due_odo' => 60000, 'lead_odo' => 1000, 'recur_odo' => 15000]);
		\OCP\Server::get(MaintenanceService::class)->record(self::OWNER, $uuid, ['done_at' => $this->now - 86400, 'done_at_off' => 60, 'title' => 'Oil change', 'odo' => 52300, 'closes' => $reminder['uuid']]);
		$hours = $this->hours($uuid);
		$before = $this->values($uuid);
		$this->assertSame(['out_odo' => 52140, 'in_odo' => 52215], array_values($before['fleet_bookings'])[0]);
		$this->assertSame(['odo' => 52300, 'closed_due_odo' => 60000, 'next_due_odo' => 67300], array_values($before['fleet_maintenance'])[0]);

		$preview = $this->units->preview(self::OWNER, $uuid, ['odo_unit' => 'mi', 'convert' => 'odo_unit']);
		['vehicle' => $vehicle] = $this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi', 'convert' => ['odo_unit']]);
		$after = $this->values($uuid);

		$this->assertSame(['out_odo' => 32398, 'in_odo' => 32445], array_values($after['fleet_bookings'])[0]);
		$this->assertSame(['odo' => 32498, 'closed_due_odo' => 37282, 'next_due_odo' => 41818], array_values($after['fleet_maintenance'])[0]);
		$this->assertSame(['due_odo' => 41818, 'lead_odo' => 621, 'recur_odo' => 9321], array_values($after['fleet_reminders'])[0]);
		$this->assertSame($hours, $this->hours($uuid), 'converted');
		$this->assertSame($preview['values'], $this->changed($before, $after));

		$this->units->undo(self::OWNER, $uuid, $vehicle->getUpdatedAt());

		$this->assertSame($before, $this->values($uuid));
		$this->assertSame($hours, $this->hours($uuid), 'undone');
	}

	/**
	 * The vehicle's Readings of the hour counter, by uuid.
	 *
	 * @return array<string, int>
	 */
	private function hours(string $uuid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('uuid', 'value')->from('fleet_odo_readings')
			->where($qb->expr()->eq('vehicle_id', $qb->createNamedParameter($this->vehicles->find(self::OWNER, $uuid)->getId(), $qb::PARAM_INT)))
			->andWhere($qb->expr()->eq('counter', $qb->createNamedParameter(OdoReading::SECOND)));
		$hours = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$hours[(string)$row['uuid']] = (int)$row['value'];
		}
		$this->assertNotSame([], $hours);

		return $hours;
	}

	/**
	 * A receipt names the due it was sent for, and a due that moved is sent again. A converted due
	 * did not move, so a mail's receipt moves with it, there and back. The app notice for the old
	 * number is dropped, so its receipt stays and the notice goes again.
	 */
	public function testAMailAlreadySentIsNotSentAgainAfterAConversionOrItsUndo(): void {
		$uuid = $this->vehicle();
		$created = \OCP\Server::get(ReminderService::class)->create(self::OWNER, $uuid, ['title' => 'Oil', 'mode' => 'odo', 'due_odo' => 16000]);
		$reminders = \OCP\Server::get(ReminderMapper::class);
		$receipts = \OCP\Server::get(ReminderReceiptMapper::class);
		$sent = fn (string $channel): ?ReminderReceipt => $receipts->claim($reminders->findAnyByUuid($created['uuid']), ReminderEngine::ODO_DUE, $channel, self::OWNER, $this->now);
		$this->assertNotNull($sent(ReminderReceipt::MAIL), 'the first mail sends');
		$this->assertNotNull($sent(ReminderReceipt::APP), 'the first notice sends');

		['vehicle' => $vehicle] = $this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi', 'convert' => ['odo_unit']]);
		$this->assertNull($sent(ReminderReceipt::MAIL), 'converted');
		$this->assertNotNull($sent(ReminderReceipt::APP), 'converted');

		$this->units->undo(self::OWNER, $uuid, $vehicle->getUpdatedAt());
		$this->assertNull($sent(ReminderReceipt::MAIL), 'undone');
		$this->assertNotNull($sent(ReminderReceipt::APP), 'undone');
	}

	/** The undo writes back the tank as the change found it: a tank typed since would be lost. */
	public function testATankEditedSinceEndsTheUndo(): void {
		$uuid = $this->vehicle(['tank_ml' => 50000]);
		$this->units->change(self::OWNER, $uuid, $this->token($uuid), ['volume_unit' => 'us_gal', 'convert' => ['volume_unit']]);
		$this->vehicles->update(self::OWNER, $uuid, $this->token($uuid), ['tank_ml' => 15000]);

		$this->assertEnded(UndoEndedException::VEHICLE, fn () => $this->units->undo(self::OWNER, $uuid, $this->token($uuid)));
		$this->assertSame(15000, $this->vehicles->find(self::OWNER, $uuid)->getTankMl());
	}

	/**
	 * A tank typed after a change that left it alone is in the new unit too. The undo would give it
	 * the old unit's meaning.
	 *
	 * @dataProvider tankLeftAlone
	 */
	public function testATankTypedSinceAChangeThatLeftItAloneEndsTheUndo(?int $tank, array $convert): void {
		$uuid = $this->vehicle(['tank_ml' => $tank]);
		$this->units->change(self::OWNER, $uuid, $this->token($uuid), ['volume_unit' => 'us_gal', 'convert' => $convert]);
		$change = array_values(array_filter(
			\OCP\Server::get(AuditMapper::class)->findForEntity(Audit::VEHICLE, (int)$this->vehicles->find(self::OWNER, $uuid)->getId()),
			static fn (Audit $row): bool => ($row->getDiffJson()['change'] ?? null) === UnitChange::CHANGE,
		))[0];
		$this->assertArrayNotHasKey('tank_ml', $change->getDiffJson()['fields'], 'the trail lists only what changed');
		$this->vehicles->update(self::OWNER, $uuid, $this->token($uuid), ['tank_ml' => 15000]);

		$this->assertRefused('not_undoable', fn () => $this->units->undo(self::OWNER, $uuid, $this->token($uuid)));
		$this->assertSame(['us_gal', 15000], [$this->vehicles->find(self::OWNER, $uuid)->getVolumeUnit(), $this->vehicles->find(self::OWNER, $uuid)->getTankMl()]);
	}

	/** @return array<string, array{?int, list<string>}> */
	public static function tankLeftAlone(): array {
		return [
			'a relabel' => [50000, []],
			'a conversion with no tank' => [null, ['volume_unit']],
		];
	}

	/** Converting back is a conversion too, which a logbook switched on since keeps out. */
	public function testLogbookModeSwitchedOnSinceKeepsTheConversionFromBeingUndone(): void {
		$uuid = $this->vehicle(['jurisdiction' => 'de']);
		$this->trip($uuid, 0, ['start_odo' => 1000, 'end_odo' => 1161]);
		$this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi', 'convert' => ['odo_unit']]);
		$this->vehicles->update(self::OWNER, $uuid, $this->token($uuid), ['logbook_mode' => true]);

		$this->assertRefused('logbook_kept', fn () => $this->units->undo(self::OWNER, $uuid, $this->token($uuid)));
		$this->assertSame('mi', $this->vehicles->find(self::OWNER, $uuid)->getOdoUnit());
	}

	/**
	 * A counter typed since into a row the change did not convert is in the new unit, whenever in
	 * the change's second it was written: the undo would give it the old unit's meaning.
	 */
	public function testACounterTypedSinceIntoARowTheChangeLeftAloneEndsTheUndo(): void {
		$uuid = $this->vehicle();
		$reminders = \OCP\Server::get(ReminderService::class);
		$created = $reminders->create(self::OWNER, $uuid, ['title' => 'Insurance', 'mode' => 'date', 'due_date' => '2031-05-31']);
		['vehicle' => $vehicle] = $this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi', 'convert' => ['odo_unit']]);
		$reminders->update(self::OWNER, $uuid, $created['uuid'], $created['updated_at'], ['title' => 'Insurance', 'mode' => 'either', 'due_date' => '2031-05-31', 'due_odo' => 9000]);

		$this->assertEnded(UndoEndedException::EDIT, fn () => $this->units->undo(self::OWNER, $uuid, $vehicle->getUpdatedAt()));
	}

	public function testAConvertedCounterEditedSinceEndsTheUndo(): void {
		$uuid = $this->vehicle();
		$trip = $this->trip($uuid, 0, ['start_odo' => 1000, 'end_odo' => 1161]);
		['vehicle' => $vehicle] = $this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi', 'convert' => ['odo_unit']]);
		$this->trips->update(self::OWNER, $uuid, $trip->getUuid(), $this->tokens($uuid)['fleet_trips'][$trip->getUuid()], $this->journey(0, ['start_odo' => 621, 'end_odo' => 730]));

		$this->assertEnded(UndoEndedException::EDIT, fn () => $this->units->undo(self::OWNER, $uuid, $vehicle->getUpdatedAt()));
		$this->assertSame('mi', $this->vehicles->find(self::OWNER, $uuid)->getOdoUnit());
	}

	/**
	 * The sweep writes a reminder's state, and the driver corrects a trip's purpose: no value in a
	 * unit changed, so the undo stays. It writes back only the numbers it converted.
	 */
	public function testAWriteThatChangesNoValueInAUnitLeavesTheUndoOpen(): void {
		$uuid = $this->vehicle();
		$trip = $this->trip($uuid, 0, ['start_odo' => 1000, 'end_odo' => 1161, 'purpose' => 'Visit']);
		$created = \OCP\Server::get(ReminderService::class)->create(self::OWNER, $uuid, ['title' => 'Oil', 'mode' => 'odo', 'due_odo' => 16000]);
		['vehicle' => $vehicle] = $this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi', 'convert' => ['odo_unit']]);
		$reminders = \OCP\Server::get(ReminderMapper::class);
		$reminder = $reminders->findAnyByUuid($created['uuid']);
		// As NotificationService::sweepVehicle() writes it.
		$reminder->setState(Reminder::WARNED);
		$reminders->updateChecked($reminder, $reminder->getUpdatedAt());
		$this->trips->update(self::OWNER, $uuid, $trip->getUuid(), $this->tokens($uuid)['fleet_trips'][$trip->getUuid()], $this->journey(0, ['start_odo' => 621, 'end_odo' => 721, 'purpose' => 'Customer']));
		\OCP\Server::get(ExpenseService::class)->record(self::OWNER, $uuid, ['spent_at' => $this->now - 86400, 'spent_at_off' => 60, 'category' => 'parking', 'amount' => 500]);

		$undone = $this->units->undo(self::OWNER, $uuid, $vehicle->getUpdatedAt());

		$this->assertSame('km', $undone->getOdoUnit());
		$back = \OCP\Server::get(TripMapper::class)->findByUuid($trip->getUuid());
		$this->assertSame([1000, 1161, 'Customer'], [$back->getStartOdo(), $back->getEndOdo(), $back->getPurpose()]);
		$this->assertSame([16000, Reminder::WARNED], [$reminders->findAnyByUuid($created['uuid'])->getDueOdo(), $reminders->findAnyByUuid($created['uuid'])->getState()]);
	}

	/** A new fill-up holds a volume in the new unit; the undo would give it the old one's meaning. */
	public function testANewFillUpEndsTheUndoAndSaysSo(): void {
		$uuid = $this->vehicle();
		$energy = \OCP\Server::get(EnergyService::class);
		$fill = ['filled_at' => $this->now - 2 * 86400, 'filled_at_off' => 60, 'energy' => 'petrol', 'amount' => 40000, 'total' => 7000];
		$energy->record(self::OWNER, $uuid, $fill);
		['vehicle' => $vehicle] = $this->units->change(self::OWNER, $uuid, $this->token($uuid), ['volume_unit' => 'us_gal', 'convert' => ['volume_unit']]);
		$energy->record(self::OWNER, $uuid, ['filled_at' => $this->now - 86400, 'amount' => 10000] + $fill);

		$this->assertEnded(UndoEndedException::ENTRY, fn () => $this->units->undo(self::OWNER, $uuid, $vehicle->getUpdatedAt()));
		$this->assertSame('us_gal', $this->vehicles->find(self::OWNER, $uuid)->getVolumeUnit());
	}

	/**
	 * The undo names the change it takes back. A change made since, on a phone or by an admin, is
	 * not taken back in its place, though the vehicle's token was read again.
	 */
	public function testAnUndoNamingItsChangeLeavesANewerChangeAlone(): void {
		$uuid = $this->vehicle();
		$this->trip($uuid, 0, ['start_odo' => 1000, 'end_odo' => 1161]);
		['change' => $counter] = $this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi', 'convert' => ['odo_unit']]);
		['change' => $volume] = $this->units->change(self::OWNER, $uuid, $this->token($uuid), ['volume_unit' => 'us_gal']);

		$this->assertEnded(UndoEndedException::VEHICLE, fn () => $this->units->undo(self::OWNER, $uuid, $this->token($uuid), $counter));
		$this->assertSame(['mi', 'us_gal'], [$this->vehicles->find(self::OWNER, $uuid)->getOdoUnit(), $this->vehicles->find(self::OWNER, $uuid)->getVolumeUnit()]);

		$undone = $this->units->undo(self::OWNER, $uuid, $this->token($uuid), $volume);

		$this->assertSame(['mi', 'l'], [$undone->getOdoUnit(), $undone->getVolumeUnit()]);
	}

	/**
	 * An undo whose answer was lost is retried. Its change is undone already, so the retry answers
	 * the vehicle as it stands and writes nothing, rather than saying the undo ended.
	 */
	public function testARetriedUndoOfAnUndoneChangeAnswersTheVehicleAsItStands(): void {
		$uuid = $this->vehicle();
		$this->trip($uuid, 0, ['start_odo' => 1000, 'end_odo' => 1161]);
		['change' => $change] = $this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi', 'convert' => ['odo_unit']]);
		$this->units->undo(self::OWNER, $uuid, $this->token($uuid), $change);
		$values = $this->values($uuid);
		$trail = count($this->trail($uuid));

		$again = $this->units->undo(self::OWNER, $uuid, $this->token($uuid), $change);

		$this->assertSame('km', $again->getOdoUnit());
		$this->assertSame([$values, $trail], [$this->values($uuid), count($this->trail($uuid))]);
		$this->assertRefused('not_undoable', fn () => $this->units->undo(self::OWNER, $uuid, $this->token($uuid)));
	}

	/**
	 * The read and the list name the newest unit change, so a client whose change lost its answer
	 * finds the id its undo names. An edit of the vehicle is no unit change; after an undo there is
	 * none to name, since the newest is no change the client sent.
	 */
	public function testTheVehicleReadNamesItsNewestUnitChange(): void {
		$uuid = $this->vehicle();
		$other = $this->vehicle(['plate' => 'B-UC 2']);
		$this->assertNull($this->vehicles->find(self::OWNER, $uuid)->jsonSerialize()['unit_change']);

		['vehicle' => $changed, 'change' => $change] = $this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi']);
		$this->vehicles->update(self::OWNER, $uuid, $this->token($uuid), ['plate' => 'B-UC 3']);

		$this->assertSame($change, $changed->jsonSerialize()['unit_change']);
		$this->assertSame($change, $this->vehicles->find(self::OWNER, $uuid)->jsonSerialize()['unit_change']);
		$listed = array_column(array_map(static fn ($one): array => $one->jsonSerialize(), $this->vehicles->list(self::OWNER)), 'unit_change', 'uuid');
		$this->assertSame([$uuid => $change, $other => null], $listed);

		$undone = $this->units->undo(self::OWNER, $uuid, $this->token($uuid), $change);

		$this->assertNull($undone->jsonSerialize()['unit_change']);
	}

	/**
	 * A delete changes no value. The undo converts the deleted trip back with the others and keeps
	 * its token, so the delete's own undo still brings it back, in the old unit.
	 */
	public function testATripDeletedSinceComesBackAfterTheUndo(): void {
		$uuid = $this->vehicle();
		$trip = $this->trip($uuid, 0, ['start_odo' => 1000, 'end_odo' => 1161]);
		['vehicle' => $vehicle] = $this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi', 'convert' => ['odo_unit']]);
		$deleted = $this->trips->delete(self::OWNER, $uuid, $trip->getUuid(), $this->tokens($uuid)['fleet_trips'][$trip->getUuid()]);

		$this->units->undo(self::OWNER, $uuid, $vehicle->getUpdatedAt());
		$back = $this->trips->restore(self::OWNER, $uuid, $trip->getUuid(), $deleted->getUpdatedAt());

		$this->assertSame([1000, 1161], [$back->getStartOdo(), $back->getEndOdo()]);
	}

	/**
	 * `occ nextfleet:units` converts each unit `--convert` names, previews it with `--dry-run`
	 * and writes nothing then, signs the change as `occ:units`, and takes it back with `--undo`.
	 */
	public function testTheAdminsCommandPreviewsConvertsAndUndoes(): void {
		$uuid = $this->vehicle();
		$this->trip($uuid, 0, ['start_odo' => 1000, 'end_odo' => 1161]);
		\OCP\Server::get(EnergyService::class)->record(self::OWNER, $uuid, ['filled_at' => $this->now - 2990 * 86400, 'filled_at_off' => 60, 'energy' => 'petrol', 'amount' => 40000, 'total' => 7000]);
		$before = $this->values($uuid);
		$command = new CommandTester(\OCP\Server::get(UnitsCommand::class));
		$args = ['vehicle' => $uuid, '--odo-unit' => 'mi', '--volume-unit' => 'us_gal', '--convert' => 'odo_unit,volume_unit', '--output' => 'json'];

		$this->assertSame(0, $command->execute($args + ['--dry-run' => true]), $command->getDisplay());
		$rows = array_column(json_decode($command->getDisplay(), true), null, 'what');
		$this->assertSame(['what' => 'odo_unit (converted)', 'before' => 'km', 'after' => 'mi'], $rows['odo_unit (converted)']);
		$this->assertSame(['what' => 'volume_unit (converted)', 'before' => 'l', 'after' => 'us_gal'], $rows['volume_unit (converted)']);
		$this->assertSame(['what' => 'newest reading', 'before' => '1161', 'after' => '721'], $rows['newest reading']);
		$this->assertSame(['km', 'l', $before], [$this->vehicles->find(self::OWNER, $uuid)->getOdoUnit(), $this->vehicles->find(self::OWNER, $uuid)->getVolumeUnit(), $this->values($uuid)]);

		$this->assertSame(0, $command->execute($args), $command->getDisplay());
		$this->assertSame(['mi', 'us_gal'], [$this->vehicles->find(self::OWNER, $uuid)->getOdoUnit(), $this->vehicles->find(self::OWNER, $uuid)->getVolumeUnit()]);
		$after = $this->values($uuid);
		$this->assertSame(['start_odo' => 621, 'end_odo' => 721, 'distance' => null], array_values($after['fleet_trips'])[0]);
		$this->assertSame(10567, array_values($after['fleet_energy'])[0]['amount']);
		$changes = array_values(array_filter($this->trail($uuid), static fn (Audit $row): bool => $row->getEntity() === Audit::VEHICLE));
		$this->assertSame(Audit::UNITS_BY, end($changes)->getCreatedBy());

		$this->assertSame(0, $command->execute(['vehicle' => $uuid, '--undo' => true]), $command->getDisplay());
		$this->assertStringContainsString('The newest unit change is undone.', $command->getDisplay());
		$this->assertSame(['km', 'l', $before], [$this->vehicles->find(self::OWNER, $uuid)->getOdoUnit(), $this->vehicles->find(self::OWNER, $uuid)->getVolumeUnit(), $this->values($uuid)]);
	}

	private function assertEnded(string $ended, \Closure $call): void {
		try {
			$call();
			$this->fail('not refused: ' . $ended);
		} catch (UndoEndedException $e) {
			$this->assertSame(['not_undoable', $ended], [$e->reason, $e->ended]);
		}
	}

	private function assertRefused(string $reason, \Closure $call): void {
		try {
			$call();
			$this->fail('not refused: ' . $reason);
		} catch (RefusedException $e) {
			$this->assertSame($reason, $e->reason);
		}
	}

	/** @param array<string, array<string, array<string, mixed>>> $before */
	private function changed(array $before, array $after): int {
		$changed = 0;
		foreach ($before as $table => $rows) {
			foreach ($rows as $uuid => $row) {
				$changed += count(array_diff_assoc(array_map('strval', $after[$table][$uuid]), array_map('strval', $row)));
			}
		}

		return $changed;
	}

	/**
	 * Rule 6 counted the trip's Reading off the one before, and each converts alone: 1 km is 1 mi
	 * rounded, but the two Readings land on the same mile.
	 */
	public function testATripWithOnlyADistanceIsListedInThePreview(): void {
		$uuid = $this->vehicle();
		$this->trip($uuid, 0, ['start_odo' => 1000, 'end_odo' => 1002]);
		$lone = $this->trip($uuid, 1, ['distance' => 1]);

		$preview = $this->units->preview(self::OWNER, $uuid, ['odo_unit' => 'mi', 'convert' => 'odo_unit']);

		$this->assertSame([[
			'uuid' => $lone->getUuid(),
			'started_at' => $lone->getStartedAt(),
			'started_at_off' => 60,
			'distance' => 1,
			'counted' => 0,
		]], $preview['unfit']);
	}

	public function testOnlyTheOwnerChangesUnits(): void {
		$uuid = $this->vehicle();

		$this->expectException(AccessDeniedException::class);
		$this->units->change(self::STRANGER, $uuid, $this->token($uuid), ['odo_unit' => 'mi']);
	}

	/**
	 * A transfer can commit between the access check and the hold, and its token is no secret:
	 * the owner is read again under the hold.
	 *
	 * @dataProvider sides
	 */
	public function testAVehicleTransferredBeforeTheHoldIsNotChanged(string $side): void {
		$uuid = $this->vehicle();
		$this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi']);
		$read = $this->vehicles->find(self::OWNER, $uuid);
		$qb = $this->db->getQueryBuilder();
		$qb->update('fleet_vehicles')
			->set('user_id', $qb->createNamedParameter(self::STRANGER))
			->where($qb->expr()->eq('uuid', $qb->createNamedParameter($uuid)))
			->executeStatement();

		try {
			$side === 'change'
				? $this->units->changeOf($read, self::OWNER, $read->getUpdatedAt(), ['odo_unit' => 'km'], self::OWNER)
				: $this->units->undoOf($read, self::OWNER, $read->getUpdatedAt(), self::OWNER);
			$this->fail('changed a vehicle the caller no longer owns');
		} catch (AccessDeniedException) {
		}
		$this->assertSame('mi', $this->vehicles->find(self::STRANGER, $uuid)->getOdoUnit());
	}

	/**
	 * A unit change can commit between the access check and the hold. The change or the undo then
	 * holds a vehicle that changed since the client read it: a 412 to read again. The undo must
	 * not answer "not undoable", which would name a change the client never saw.
	 *
	 * @dataProvider sides
	 */
	public function testAUnitChangeBeforeTheHoldIsA412(string $side): void {
		$uuid = $this->vehicle();
		$this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi']);
		$read = $this->vehicles->find(self::OWNER, $uuid);
		$this->units->change(self::OWNER, $uuid, $this->token($uuid), ['volume_unit' => 'us_gal']);

		try {
			$side === 'change'
				? $this->units->changeOf($read, self::OWNER, $read->getUpdatedAt(), ['volume_unit' => 'uk_gal'], self::OWNER)
				: $this->units->undoOf($read, self::OWNER, $read->getUpdatedAt(), self::OWNER);
			$this->fail('wrote on a vehicle read before another unit change');
		} catch (StaleUpdateException) {
		}
		$vehicle = $this->vehicles->find(self::OWNER, $uuid);
		$this->assertSame(['mi', 'us_gal'], [$vehicle->getOdoUnit(), $vehicle->getVolumeUnit()]);
	}

	/**
	 * A vehicle moved to the trash between the access check and the hold is gone, as on every
	 * route: a 412 would tell the owner that somebody wrote to it, and the re-read finds nothing.
	 *
	 * @dataProvider sides
	 */
	public function testAVehicleTrashedBeforeTheHoldIsGone(string $side): void {
		$uuid = $this->vehicle();
		$this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi']);
		$read = $this->vehicles->find(self::OWNER, $uuid);
		$this->vehicles->delete(self::OWNER, $uuid, $read->getUpdatedAt());

		$this->expectException(DoesNotExistException::class);
		$side === 'change'
			? $this->units->changeOf($read, self::OWNER, $read->getUpdatedAt(), ['volume_unit' => 'us_gal'], self::OWNER)
			: $this->units->undoOf($read, self::OWNER, $read->getUpdatedAt(), self::OWNER);
	}

	/**
	 * A conversion read Logbook Mode on, and the owner switched it off before the hold: the copy
	 * read before would refuse with `logbook_kept`, a state the vehicle no longer has.
	 */
	public function testLogbookModeSwitchedOffBeforeTheHoldIsA412(): void {
		$uuid = $this->vehicle(['jurisdiction' => 'de']);
		$this->vehicles->update(self::OWNER, $uuid, $this->token($uuid), ['logbook_mode' => true]);
		$read = $this->vehicles->find(self::OWNER, $uuid);
		$this->vehicles->update(self::OWNER, $uuid, $this->token($uuid), ['logbook_mode' => false]);

		$this->expectException(StaleUpdateException::class);
		$this->units->changeOf($read, self::OWNER, $read->getUpdatedAt(), ['volume_unit' => 'us_gal', 'convert' => ['volume_unit']], self::OWNER);
	}

	/** @return array<string, array{string}> */
	public static function sides(): array {
		return ['the change' => ['change'], 'the undo' => ['undo']];
	}

	/**
	 * A written logbook is not converted. The relabel prints its dated line, and the trip it
	 * leaves alone shows no late change.
	 */
	public function testUnderLogbookModeOnlyTheRelabelIsTakenAndThePrintSaysSo(): void {
		$uuid = $this->vehicle(['jurisdiction' => 'de']);
		$this->vehicles->update(self::OWNER, $uuid, $this->token($uuid), ['logbook_mode' => true]);
		$trip = $this->trip($uuid, 2990, ['start_odo' => 1000, 'end_odo' => 1075, 'to_label' => 'Hamburg', 'purpose' => 'Visit', 'partner' => 'Muster GmbH', 'category' => Trip::BUSINESS]);

		try {
			$this->units->preview(self::OWNER, $uuid, ['odo_unit' => 'mi', 'convert' => 'odo_unit']);
			$this->fail('a kept logbook was offered a conversion');
		} catch (RefusedException $e) {
			$this->assertSame('logbook_kept', $e->reason);
		}
		$this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi']);

		$logbook = \OCP\Server::get(LogbookExport::class);
		$changed = (string)$logbook->year(self::OWNER, $uuid, (int)$this->localYear($this->now));
		$this->assertStringContainsString('Einheiten geändert von km auf mi. Die Zahlen blieben, wie sie abgelesen wurden.', $changed);
		// In early January the trip set off in the year before the relabel.
		$html = (string)$logbook->year(self::OWNER, $uuid, self::yearOf($trip));
		$this->assertStringContainsString('Hamburg', $html, 'the trip is on the page');
		$this->assertStringNotContainsString('Geändert am', $html);
		$this->assertStringContainsString('Meilenstand Beginn', $html);
	}

	/** A trip written while the logbook was kept stays as written after Logbook Mode is off. */
	public function testALogbookKeptOnceKeepsItsTripsFromAConversion(): void {
		$uuid = $this->vehicle(['jurisdiction' => 'de']);
		$this->vehicles->update(self::OWNER, $uuid, $this->token($uuid), ['logbook_mode' => true]);
		// A month back, so the trip below sets off while the logbook is kept.
		$qb = $this->db->getQueryBuilder();
		$qb->update('fleet_audit')
			->set('created_at', $qb->createNamedParameter($this->now - 30 * 86400, $qb::PARAM_INT))
			->where($qb->expr()->eq('entity', $qb->createNamedParameter(Audit::VEHICLE)))
			->andWhere($qb->expr()->eq('entity_id', $qb->createNamedParameter($this->vehicles->find(self::OWNER, $uuid)->getId(), $qb::PARAM_INT)))
			->executeStatement();
		$this->trip($uuid, 2990, ['start_odo' => 1000, 'end_odo' => 1075, 'to_label' => 'Hamburg', 'purpose' => 'Visit', 'partner' => 'Muster GmbH', 'category' => Trip::BUSINESS]);
		$this->vehicles->update(self::OWNER, $uuid, $this->token($uuid), ['logbook_mode' => false]);
		$values = $this->values($uuid);

		$this->assertRefused('logbook_kept', fn () => $this->units->preview(self::OWNER, $uuid, ['odo_unit' => 'mi', 'convert' => 'odo_unit']));
		$this->assertRefused('logbook_kept', fn () => $this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi', 'convert' => ['odo_unit']]));
		$this->assertSame(['km', $values], [$this->vehicles->find(self::OWNER, $uuid)->getOdoUnit(), $this->values($uuid)]);

		$this->assertSame('mi', $this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi'])['vehicle']->getOdoUnit());
		$this->assertSame($values, $this->values($uuid));
	}

	/**
	 * A conversion reaches back into every year whose trips it converted, so each of those years
	 * dates it and says the numbers before it were not read, on the Fahrtenbuch and on the claim.
	 */
	public function testThePapersOfAYearBeforeAConversionNameIt(): void {
		$uuid = $this->vehicle(['jurisdiction' => 'de']);
		$year = (int)gmdate('Y', $this->now) - 1;
		$this->businessTrip($uuid, $year);

		$this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi', 'convert' => 'odo_unit']);

		$on = $this->localDate(\OCP\Server::get(ITimeFactory::class)->getTime());
		foreach ($this->papers($uuid, $year) as $paper => $html) {
			$this->assertStringContainsString('Einheiten geändert von km auf mi. Jeder Zählerstand wurde umgerechnet.', $html, $paper);
			$this->assertMatchesRegularExpression('/Die bis zum ' . preg_quote($on, '/') . ', \d\d:\d\d UTC\S+ erfassten Zählerstände und Strecken wurden dann von Kilometern in Meilen umgerechnet; sie sind nicht abgelesen\./u', $html, $paper);
			$this->assertStringNotContainsString('wie abgelesen', $html, $paper);
		}
	}

	/** A counter that always counted miles was read in miles, and its papers say so. */
	public function testThePapersOfAVehicleNeverConvertedSayTheMilesAreAsRead(): void {
		$uuid = $this->vehicle(['jurisdiction' => 'de', 'odo_unit' => 'mi']);
		$year = (int)gmdate('Y', $this->now) - 1;
		$this->businessTrip($uuid, $year);

		foreach ($this->papers($uuid, $year) as $paper => $html) {
			$this->assertStringContainsString('Zählerstände und Strecken stehen in Meilen, wie abgelesen.', $html, $paper);
			$this->assertStringNotContainsString('Einheiten', $html, $paper);
		}
	}

	/** An undone conversion gave every number back as read: a year it reached back into says nothing of it. */
	public function testAnUndoneConversionLeavesTheYearBeforeAsRead(): void {
		$uuid = $this->vehicle(['jurisdiction' => 'de', 'odo_unit' => 'mi']);
		$year = (int)gmdate('Y', $this->now) - 1;
		$this->businessTrip($uuid, $year);

		$this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'km', 'convert' => 'odo_unit']);
		$this->units->undo(self::OWNER, $uuid, $this->token($uuid));

		foreach ($this->papers($uuid, $year) as $paper => $html) {
			$this->assertStringContainsString('Zählerstände und Strecken stehen in Meilen, wie abgelesen.', $html, $paper);
			$this->assertStringNotContainsString('Einheiten', $html, $paper);
		}
	}

	/** A conversion dated in the year but before every trip on the page converted none of them. */
	public function testTripsEnteredAfterAConversionAreAsRead(): void {
		$uuid = $this->vehicle(['jurisdiction' => 'de']);
		$this->units->change(self::OWNER, $uuid, $this->token($uuid), ['odo_unit' => 'mi', 'convert' => 'odo_unit']);
		// A minute back, so the trip below is entered after it and not in the same second.
		$qb = $this->db->getQueryBuilder();
		$qb->update('fleet_audit')
			->set('created_at', $qb->createNamedParameter($this->now - 60, $qb::PARAM_INT))
			->where($qb->expr()->eq('entity', $qb->createNamedParameter(Audit::VEHICLE)))
			->andWhere($qb->expr()->eq('entity_id', $qb->createNamedParameter($this->vehicles->find(self::OWNER, $uuid)->getId(), $qb::PARAM_INT)))
			->executeStatement();
		// Set off in the minute of the conversion, so both fall in one year, also on 1 January.
		$trip = $this->trips->record(self::OWNER, $uuid, [
			'started_at' => $this->now - 60, 'started_at_off' => 0, 'ended_at' => $this->now, 'ended_at_off' => 0,
			'start_odo' => 1000, 'end_odo' => 1075, 'to_label' => 'Hamburg', 'purpose' => 'Visit', 'partner' => 'Muster GmbH', 'category' => Trip::BUSINESS,
		]);

		$html = (string)\OCP\Server::get(LogbookExport::class)->year(self::OWNER, $uuid, self::yearOf($trip));
		$this->assertStringContainsString('Einheiten geändert von km auf mi. Jeder Zählerstand wurde umgerechnet.', $html);
		$this->assertStringContainsString('Zählerstände und Strecken stehen in Meilen, wie abgelesen.', $html);
		$this->assertStringNotContainsString('nicht abgelesen', $html);
	}

	/** A business trip the German papers take as complete, in the middle of `$year`. */
	private function businessTrip(string $uuid, int $year): void {
		$at = gmmktime(8, 0, 0, 6, 15, $year);
		$this->trips->record(self::OWNER, $uuid, [
			'started_at' => $at,
			'started_at_off' => 120,
			'ended_at' => $at + 3600,
			'ended_at_off' => 120,
			'start_odo' => 1000,
			'end_odo' => 1075,
			'to_label' => 'Hamburg',
			'purpose' => 'Visit',
			'partner' => 'Muster GmbH',
			'category' => Trip::BUSINESS,
		]);
	}

	/** @return array<string, string> the vehicle's Fahrtenbuch and mileage claim of `$year` */
	private function papers(string $uuid, int $year): array {
		return [
			'Fahrtenbuch' => (string)\OCP\Server::get(LogbookExport::class)->year(self::OWNER, $uuid, $year),
			'claim' => (string)\OCP\Server::get(MileageClaimExport::class)->year(self::OWNER, $uuid, $year),
		];
	}

	/** The day of a server instant as the papers date it, in the reader's zone. */
	private function localDate(int $instant): string {
		return $this->local($instant)->format('d.m.Y');
	}

	/** The year of a server instant as the papers date a unit change, in the reader's zone. */
	private function localYear(int $instant): string {
		return $this->local($instant)->format('Y');
	}

	/** The year whose page lists the trip: the one it set off in, at its own offset (LocalYear::holds()). */
	private static function yearOf(Trip $trip): int {
		return (int)gmdate('Y', $trip->getStartedAt() + $trip->getStartedAtOff() * 60);
	}

	private function local(int $instant): \DateTimeImmutable {
		return (new \DateTimeImmutable('@' . $instant))->setTimezone(\OCP\Server::get(IDateTimeZone::class)->getTimeZone());
	}
}
