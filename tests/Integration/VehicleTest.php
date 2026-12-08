<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Controller\VehicleController;
use OCA\NextFleet\Db\Audit;
use OCA\NextFleet\Db\AuditMapper;
use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Db\Reminder;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Exception\CurrencyInUseException;
use OCA\NextFleet\Exception\StaleUpdateException;
use OCA\NextFleet\Exception\UnitInUseException;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\EnergyService;
use OCA\NextFleet\Service\Entries\ExpenseService;
use OCA\NextFleet\Service\Entries\MaintenanceService;
use OCA\NextFleet\Service\Entries\OdometerService;
use OCA\NextFleet\Service\Entries\TripService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Reminders\ReminderService;
use OCA\NextFleet\Service\Units\MoneyRows;
use OCA\NextFleet\Service\Units\UnitRows;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * A vehicle against the real database: what the columns give back, what the concurrency check
 * does when a second tab got there first, and what a soft delete leaves behind.
 *
 * It writes to the instance it runs against (docs/development.md#testing).
 */
class VehicleTest extends TestCase {
	use CountsQueries;

	/** Not a Nextcloud account: `user_id` is a string column with no key on it. */
	private const OWNER = 'nextfleet-test-alice';
	private const STRANGER = 'nextfleet-test-bob';

	private VehicleService $service;
	private AuditMapper $audit;
	private VehicleMapper $mapper;

	protected function setUp(): void {
		$this->service = \OCP\Server::get(VehicleService::class);
		$this->audit = \OCP\Server::get(AuditMapper::class);
		$this->mapper = \OCP\Server::get(VehicleMapper::class);
		$this->forgetTestVehicles();
	}

	protected function tearDown(): void {
		$this->forgetTestVehicles();
	}

	/** The rows this suite invents, gone for real - a soft delete would outlive the run. */
	private function forgetTestVehicles(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		$people = [self::OWNER, self::STRANGER];
		foreach (['fleet_vehicles' => 'user_id', 'fleet_audit' => 'created_by', 'fleet_expenses' => 'created_by', 'fleet_energy' => 'created_by', 'fleet_maintenance' => 'created_by', 'fleet_odo_readings' => 'created_by', 'fleet_reminders' => 'created_by', 'fleet_bookings' => 'created_by', 'fleet_trips' => 'created_by'] as $table => $column) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)
				->where($qb->expr()->in($column, $qb->createNamedParameter($people, $qb::PARAM_STR_ARRAY)));
			$qb->executeStatement();
		}
	}

	/**
	 * Every kind of column the table has, written and read back: a JSON set, a calendar day, a
	 * boolean nobody touched, integers, and the identity the server chose.
	 */
	public function testAVehicleComesBackAsItWasWritten(): void {
		$written = $this->service->create(self::OWNER, [
			'plate' => 'B-XY 123',
			'manufacturer' => 'Volkswagen',
			'model' => 'Caddy',
			'vehicle_type' => 'van',
			'engine' => 'hybrid',
			'energy_types' => ['petrol', 'electric'],
			'tank_ml' => '55000',
			'battery_wh' => '13600',
			'first_reg' => '2019-03-07',
			'purchase_price' => '1850000',
			'currency' => 'EUR',
			'odo_unit' => 'km',
			'notes' => "two rows of seats\nand a dent",
		]);

		$read = $this->service->find(self::OWNER, $written->getUuid());

		$this->assertMatchesRegularExpression(
			'/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
			$read->getUuid(),
		);
		$this->assertSame(self::OWNER, $read->getUserId());
		$this->assertSame(self::OWNER, $read->getCreatedBy());
		$this->assertSame('B-XY 123', $read->getPlate());
		$this->assertSame('van', $read->getVehicleType());
		$this->assertSame(['petrol', 'electric'], $read->getEnergyTypes());
		$this->assertSame(55000, $read->getTankMl());
		$this->assertSame(1850000, $read->getPurchasePrice());
		$this->assertSame('2019-03-07', $read->getFirstReg()?->format('Y-m-d'));
		$this->assertSame("two rows of seats\nand a dent", $read->getNotes());
		// Nobody set it, and the column's default is what a flag nobody touched means.
		$this->assertFalse((bool)$read->getLogbookMode());
		$this->assertNull($read->getOdoValue());
		$this->assertSame($read->getCreatedAt(), $read->getUpdatedAt());
	}

	/**
	 * The edit sheet's payload, as it sends it: every writable column at once, the numbers as the
	 * strings a text field holds, and an emptied field as the empty string. It is the only write
	 * that reaches `lifecycle`, `disposed_at` and the vehicle's country, so this is where those
	 * three are proved against the real columns.
	 */
	public function testTheEditSheetsPayloadReachesEveryColumn(): void {
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 123', 'jurisdiction' => 'de']);

		$this->service->update(self::OWNER, $vehicle->getUuid(), $vehicle->getUpdatedAt(), [
			'plate' => 'B-XY 999',
			'manufacturer' => 'Volkswagen',
			'model' => 'Caddy',
			'vehicle_type' => 'van',
			'engine' => 'hybrid',
			'energy_types' => ['petrol', 'electric'],
			'tank_ml' => '55000',
			'battery_wh' => '13600',
			'first_reg' => '2019-03-07',
			'disposed_at' => '2025-06-30',
			'vin' => 'WVWZZZ1KZAW000001',
			'odo_unit' => 'h',
			'purchase_price' => '1850000',
			'residual_est' => '400000',
			// Emptied on screen, so it travels empty and the column is cleared - a diff would
			// leave the euros of the country this vehicle has just left.
			'currency' => '',
			'jurisdiction' => 'generic',
			'lifecycle' => 'disposed',
			'retention_months' => '120',
			'color' => 'blue',
			'notes' => "two rows of seats\nand a dent",
		]);

		$read = $this->service->find(self::OWNER, $vehicle->getUuid());
		$this->assertSame('B-XY 999', $read->getPlate());
		$this->assertSame('van', $read->getVehicleType());
		$this->assertSame(['petrol', 'electric'], $read->getEnergyTypes());
		$this->assertSame(13600, $read->getBatteryWh());
		$this->assertSame('2019-03-07', $read->getFirstReg()?->format('Y-m-d'));
		$this->assertSame('h', $read->getOdoUnit());
		$this->assertSame(400000, $read->getResidualEst());
		$this->assertNull($read->getCurrency());
		$this->assertSame('generic', $read->getJurisdiction());
		$this->assertSame('disposed', $read->getLifecycle());
		$this->assertSame('2025-06-30', $read->getDisposedAt()?->format('Y-m-d'));
		$this->assertSame("two rows of seats\nand a dent", $read->getNotes());
	}

	/**
	 * Back in service, and the day it was sold on goes with the lifecycle it belonged to: the
	 * sheet sends the disposal day empty, and empty clears the column rather than being ignored.
	 */
	public function testAVehicleBackInServiceLosesItsDisposalDay(): void {
		$vehicle = $this->service->create(self::OWNER, ['lifecycle' => 'disposed', 'disposed_at' => '2025-06-30']);
		$this->assertSame('2025-06-30', $vehicle->getDisposedAt()?->format('Y-m-d'), 'nothing to clear');

		$this->service->update(self::OWNER, $vehicle->getUuid(), $vehicle->getUpdatedAt(), [
			'lifecycle' => 'active',
			'disposed_at' => '',
		]);

		$read = $this->service->find(self::OWNER, $vehicle->getUuid());
		$this->assertSame('active', $read->getLifecycle());
		$this->assertNull($read->getDisposedAt());
	}

	/**
	 * The mode switched on and off again, as the trail kept it. Only the instance says that the
	 * two rows committed alongside the writes they describe, that `Types::JSON` gave the nested
	 * pair back as it went in, and that the order they come back in is the order they happened.
	 */
	public function testEveryFlipOfTheModeIsInTheTrailOfTheVehicle(): void {
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 123']);
		$uuid = $vehicle->getUuid();

		$on = $this->service->update(self::OWNER, $uuid, $vehicle->getUpdatedAt(), ['logbook_mode' => true]);
		$this->assertTrue($this->service->find(self::OWNER, $uuid)->getLogbookMode());
		// A save that says nothing about the mode or a fact sits between the two flips, so what
		// comes back is the flips and the new plate, not the saves.
		$saved = $this->service->update(self::OWNER, $uuid, $on->getUpdatedAt(), ['color' => 'blau']);
		$saved = $this->service->update(self::OWNER, $uuid, $saved->getUpdatedAt(), ['plate' => 'B-ZZ 9']);
		$this->service->update(self::OWNER, $uuid, $saved->getUpdatedAt(), ['logbook_mode' => false]);

		$trail = $this->audit->findForEntity(Audit::VEHICLE, (int)$vehicle->getId());
		$this->assertSame(
			[
				['change' => 'switched', 'fields' => ['logbook_mode' => [false, true]]],
				['change' => 'edited', 'fields' => ['plate' => ['B-XY 123', 'B-ZZ 9']]],
				['change' => 'switched', 'fields' => ['logbook_mode' => [true, false]]],
			],
			array_map(static fn (Audit $row): array => $row->getDiffJson(), $trail),
		);
		$this->assertSame([self::OWNER, self::OWNER, self::OWNER], array_map(
			static fn (Audit $row): string => $row->getCreatedBy(),
			$trail,
		));
		$this->assertFalse($this->service->find(self::OWNER, $uuid)->getLogbookMode());
	}

	/**
	 * The currency changes freely until an amount is recorded in it, and then stays - a voided
	 * expense too, since an undo brings it back in the currency it was entered in. The refused save
	 * leaves the row and its trail as they were.
	 */
	public function testTheCurrencyStaysOnceAnAmountIsRecordedInIt(): void {
		$expenses = \OCP\Server::get(ExpenseService::class);
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 123', 'currency' => 'EUR']);
		$uuid = $vehicle->getUuid();
		$vehicle = $this->service->update(self::OWNER, $uuid, $vehicle->getUpdatedAt(), ['currency' => 'CHF']);
		$spent = $expenses->record(self::OWNER, $uuid, ['spent_at' => 1750000000, 'spent_at_off' => 120, 'amount' => 64000]);
		$expenses->delete(self::OWNER, $uuid, $spent['uuid'], $spent['updated_at']);

		try {
			$this->service->update(self::OWNER, $uuid, $vehicle->getUpdatedAt(), ['currency' => 'EUR']);
			$this->fail('the currency changed under a recorded amount');
		} catch (CurrencyInUseException) {
		}

		$this->assertSame('CHF', $this->service->find(self::OWNER, $uuid)->getCurrency());
		$this->assertSame(
			[['change' => 'edited', 'fields' => ['currency' => ['EUR', 'CHF']]]],
			array_map(static fn (Audit $row): array => $row->getDiffJson(), $this->audit->findForEntity(Audit::VEHICLE, (int)$vehicle->getId())),
		);
	}

	/** A priced fill-up and a costed record are amounts too; a record without a cost is not. */
	public function testAPricedFillUpOrACostedRecordKeepsTheCurrency(): void {
		$money = \OCP\Server::get(MoneyRows::class);
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 123', 'currency' => 'EUR', 'energy_types' => ['diesel']]);
		$id = (int)$vehicle->getId();

		\OCP\Server::get(MaintenanceService::class)->record(self::OWNER, $vehicle->getUuid(), ['done_at' => 1750000000, 'done_at_off' => 120, 'title' => 'Wash']);
		$this->assertFalse($money->exist($id));
		\OCP\Server::get(EnergyService::class)->record(self::OWNER, $vehicle->getUuid(), ['filled_at' => 1750000000, 'filled_at_off' => 120, 'energy' => 'diesel', 'amount' => 42000, 'total' => 7350, 'full_tank' => true]);
		$this->assertTrue($money->exist($id));

		$other = $this->service->create(self::OWNER, ['plate' => 'B-XY 124', 'currency' => 'EUR']);
		\OCP\Server::get(MaintenanceService::class)->record(self::OWNER, $other->getUuid(), ['done_at' => 1750000000, 'done_at_off' => 120, 'title' => 'Oil change', 'cost' => 18990]);
		$this->assertTrue($money->exist((int)$other->getId()));
	}

	/**
	 * A vehicle in miles keeps its Readings as read, and its counter unit once one is recorded.
	 * Only the main counter freezes it: hours beside the miles are a chain of their own.
	 */
	public function testAReadingInMilesKeepsItsValueAndTheUnit(): void {
		$units = \OCP\Server::get(UnitRows::class);
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 126', 'odo_unit' => 'mi', 'second_unit' => 'h']);
		$uuid = $vehicle->getUuid();
		$odometer = \OCP\Server::get(OdometerService::class);

		$odometer->record(self::OWNER, $uuid, ['read_at' => 1750000000, 'read_at_off' => 0, 'value' => 812, 'counter' => OdoReading::SECOND]);
		$this->assertFalse($units->counter((int)$vehicle->getId()));
		$odometer->record(self::OWNER, $uuid, ['read_at' => 1750000000, 'read_at_off' => 0, 'value' => 92013]);
		$this->assertTrue($units->counter((int)$vehicle->getId()));

		$read = $this->service->find(self::OWNER, $uuid);
		$this->assertSame(['mi', 92013], [$read->getOdoUnit(), $read->getOdoValue()]);
		try {
			$this->service->update(self::OWNER, $uuid, $read->getUpdatedAt(), ['odo_unit' => 'km']);
			$this->fail('the counter unit changed under a recorded Reading');
		} catch (UnitInUseException) {
		}
		$this->assertSame('mi', $this->service->find(self::OWNER, $uuid)->getOdoUnit());
	}

	/** A voided trip holds the unit too: an undo brings it back in the unit it was written in. */
	public function testAVoidedTripKeepsTheCounterUnit(): void {
		$units = \OCP\Server::get(UnitRows::class);
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 127', 'odo_unit' => 'mi']);
		$trips = \OCP\Server::get(TripService::class);

		$trip = $trips->record(self::OWNER, $vehicle->getUuid(), [
			'started_at' => 1750000000, 'started_at_off' => 0, 'ended_at' => 1750003600, 'ended_at_off' => 0,
			'category' => Trip::PRIVATE, 'start_odo' => 92013, 'end_odo' => 92064,
		]);
		$this->assertSame(51, $trip->travelled());
		$trips->delete(self::OWNER, $vehicle->getUuid(), $trip->getUuid(), $trip->getUpdatedAt());

		$this->assertTrue($units->counter((int)$vehicle->getId()));
	}

	/**
	 * A reminder's point is in the counter unit before any Reading is: changing the unit would
	 * silently give 15000 km the meaning 15000 mi.
	 */
	public function testAReminderByTheCounterKeepsTheCounterUnit(): void {
		$units = \OCP\Server::get(UnitRows::class);
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 130', 'odo_unit' => 'mi']);
		$reminders = \OCP\Server::get(ReminderService::class);

		$reminders->create(self::OWNER, $vehicle->getUuid(), ['title' => 'Tyres', 'mode' => Reminder::DATE, 'due_date' => '2031-05-31']);
		$this->assertFalse($units->counter((int)$vehicle->getId()));
		$reminders->create(self::OWNER, $vehicle->getUuid(), ['title' => 'Oil', 'mode' => Reminder::ODO, 'due_odo' => 10000, 'recur_odo' => 10000]);

		$this->assertTrue($units->counter((int)$vehicle->getId()));
		$read = $this->service->find(self::OWNER, $vehicle->getUuid());
		$this->expectException(UnitInUseException::class);
		$this->service->update(self::OWNER, $vehicle->getUuid(), $read->getUpdatedAt(), ['odo_unit' => 'km']);
	}

	/** A handover writes no Reading, only the booking's own counter. */
	public function testAHandoverKeepsTheCounterUnit(): void {
		$units = \OCP\Server::get(UnitRows::class);
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 131', 'odo_unit' => 'mi']);
		$bookings = \OCP\Server::get(BookingService::class);
		$now = time() - time() % 60;
		$booking = $bookings->book(self::OWNER, $vehicle->getUuid(), ['starts_at' => $now, 'starts_at_off' => 60, 'ends_at' => $now + 3600, 'ends_at_off' => 60]);
		$this->assertFalse($units->counter((int)$vehicle->getId()));

		$bookings->checkOut(self::OWNER, $vehicle->getUuid(), $booking['uuid'], ['odo' => 52140, 'at_off' => 60]);

		$this->assertTrue($units->counter((int)$vehicle->getId()));
	}

	/**
	 * A service's counter and dues and a fill-up's counter hold the unit too. Each of them comes
	 * with a Reading or a reminder that holds it already, so the value is set here on a row that
	 * holds no other: it is the one value on file.
	 *
	 * @dataProvider counterValuesOnAnEntry
	 */
	public function testACounterValueOnAServiceOrAFillUpKeepsTheCounterUnit(string $table, string $column): void {
		$units = \OCP\Server::get(UnitRows::class);
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 133', 'odo_unit' => 'mi']);
		$uuid = $vehicle->getUuid();
		$table === 'fleet_maintenance'
			? \OCP\Server::get(MaintenanceService::class)->record(self::OWNER, $uuid, ['done_at' => 1750000000, 'done_at_off' => 0, 'title' => 'Service'])
			: \OCP\Server::get(EnergyService::class)->record(self::OWNER, $uuid, ['filled_at' => 1750000000, 'filled_at_off' => 0, 'energy' => 'petrol', 'amount' => 10532]);
		$this->assertFalse($units->counter((int)$vehicle->getId()));
		$db = \OCP\Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->update($table)
			->set($column, $qb->createNamedParameter(15000, $qb::PARAM_INT))
			->where($qb->expr()->eq('vehicle_id', $qb->createNamedParameter($vehicle->getId(), $qb::PARAM_INT)))
			->executeStatement();

		$this->assertTrue($units->counter((int)$vehicle->getId()));
		$read = $this->service->find(self::OWNER, $uuid);
		$this->assertTrue($read->jsonSerialize()['units_frozen']['odo_unit']);
		$this->expectException(UnitInUseException::class);
		$this->service->update(self::OWNER, $uuid, $read->getUpdatedAt(), ['odo_unit' => 'km']);
	}

	/** @return array<string, array{string, string}> */
	public static function counterValuesOnAnEntry(): array {
		return [
			'a service\'s counter' => ['fleet_maintenance', 'odo'],
			'the due a service closed' => ['fleet_maintenance', 'closed_due_odo'],
			'the next due a service set' => ['fleet_maintenance', 'next_due_odo'],
			'a fill-up\'s counter' => ['fleet_energy', 'odo'],
		];
	}

	/**
	 * A charge is no liquid and leaves the volume unit free; a petrol fill-up holds it, deleted or
	 * not, and comes back as written.
	 */
	public function testALiquidFillUpKeepsItsValuesAndTheVolumeUnit(): void {
		$units = \OCP\Server::get(UnitRows::class);
		$energy = \OCP\Server::get(EnergyService::class);
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 128', 'volume_unit' => 'us_gal', 'energy_types' => ['petrol', 'electric']]);
		$uuid = $vehicle->getUuid();

		$energy->record(self::OWNER, $uuid, ['filled_at' => 1750000000, 'filled_at_off' => 0, 'energy' => 'electric', 'amount' => 30500]);
		$this->assertFalse($units->volume((int)$vehicle->getId()));
		$fill = $energy->record(self::OWNER, $uuid, ['filled_at' => 1750003600, 'filled_at_off' => 0, 'energy' => 'petrol', 'amount' => 10532, 'unit_price' => 3459, 'total' => 3643]);
		$this->assertSame([10532, 3459, 3643], [$fill['amount'], $fill['unit_price'], $fill['total']]);
		$energy->delete(self::OWNER, $uuid, $fill['uuid'], $fill['updated_at']);

		$this->assertTrue($units->volume((int)$vehicle->getId()));
		$read = $this->service->find(self::OWNER, $uuid);
		try {
			$this->service->update(self::OWNER, $uuid, $read->getUpdatedAt(), ['volume_unit' => 'l']);
			$this->fail('the volume unit changed under a recorded fill-up');
		} catch (UnitInUseException) {
		}
		$this->assertSame('us_gal', $this->service->find(self::OWNER, $uuid)->getVolumeUnit());
	}

	/**
	 * A petrol fill-up leaves the gas unit free; a CNG fill-up holds it, deleted or not, and comes
	 * back as written.
	 */
	public function testACngFillUpKeepsItsValuesAndTheGasUnit(): void {
		$units = \OCP\Server::get(UnitRows::class);
		$energy = \OCP\Server::get(EnergyService::class);
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 129', 'engine' => 'cng', 'gas_unit' => 'gge']);
		$uuid = $vehicle->getUuid();

		$energy->record(self::OWNER, $uuid, ['filled_at' => 1750000000, 'filled_at_off' => 0, 'energy' => 'petrol', 'amount' => 10532]);
		$this->assertFalse($units->gas((int)$vehicle->getId()));
		$fill = $energy->record(self::OWNER, $uuid, ['filled_at' => 1750003600, 'filled_at_off' => 0, 'energy' => 'cng', 'amount' => 8250, 'unit_price' => 2899, 'total' => 2392]);
		$this->assertSame([8250, 2899, 2392], [$fill['amount'], $fill['unit_price'], $fill['total']]);
		$energy->delete(self::OWNER, $uuid, $fill['uuid'], $fill['updated_at']);

		$this->assertTrue($units->gas((int)$vehicle->getId()));
		$read = $this->service->find(self::OWNER, $uuid);
		try {
			$this->service->update(self::OWNER, $uuid, $read->getUpdatedAt(), ['gas_unit' => 'kg']);
			$this->fail('the gas unit changed under a recorded fill-up');
		} catch (UnitInUseException) {
		}
		$this->assertSame('gge', $this->service->find(self::OWNER, $uuid)->getGasUnit());
	}

	/**
	 * Every answer that carries the vehicle says which units the edit refuses, deleted rows
	 * included, so the sheet shows those read-only. The tank holds the volume unit as a fill-up does.
	 */
	public function testEveryAnswerSaysWhichUnitsAreFrozen(): void {
		$tanked = $this->service->create(self::OWNER, ['plate' => 'B-XY 132', 'tank_ml' => 50000, 'engine' => 'cng']);
		$this->assertSame(['odo_unit' => false, 'volume_unit' => true, 'gas_unit' => false], $tanked->jsonSerialize()['units_frozen']);

		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 133', 'engine' => 'cng']);
		$uuid = $vehicle->getUuid();
		$this->assertSame(['odo_unit' => false, 'volume_unit' => false, 'gas_unit' => false], $vehicle->jsonSerialize()['units_frozen']);
		\OCP\Server::get(ReminderService::class)->create(self::OWNER, $uuid, ['title' => 'Oil', 'mode' => Reminder::ODO, 'due_odo' => 10000]);
		$energy = \OCP\Server::get(EnergyService::class);
		$fill = $energy->record(self::OWNER, $uuid, ['filled_at' => 1750000000, 'filled_at_off' => 0, 'energy' => 'cng', 'amount' => 8250]);
		$energy->delete(self::OWNER, $uuid, $fill['uuid'], $fill['updated_at']);
		$frozen = ['odo_unit' => true, 'volume_unit' => false, 'gas_unit' => true];

		$listed = array_column(array_map(static fn (Vehicle $one): array => $one->jsonSerialize(), $this->service->list(self::OWNER)), 'units_frozen', 'uuid');
		$this->assertSame([$tanked->getUuid() => $tanked->jsonSerialize()['units_frozen'], $uuid => $frozen], $listed);
		$read = $this->service->find(self::OWNER, $uuid);
		$this->assertSame($frozen, $read->jsonSerialize()['units_frozen']);
		$edited = $this->service->update(self::OWNER, $uuid, $read->getUpdatedAt(), ['color' => 'blue']);
		$this->assertSame($frozen, $edited->jsonSerialize()['units_frozen']);
		$deleted = $this->service->delete(self::OWNER, $uuid, $edited->getUpdatedAt());
		$this->assertSame($frozen, $deleted->jsonSerialize()['units_frozen']);
		$restored = $this->service->restore(self::OWNER, $uuid, (int)$deleted->getUpdatedAt());
		$this->assertSame($frozen, $restored->jsonSerialize()['units_frozen']);
	}

	/** The fleet reads the freezes of all its vehicles at once: four cost the queries one does. */
	public function testTheFreezesOfFourVehiclesCostTheQueriesOfOne(): void {
		$units = \OCP\Server::get(UnitRows::class);
		$odometer = \OCP\Server::get(OdometerService::class);
		$fleet = [];
		foreach (['B-XY 134', 'B-XY 135', 'B-XY 136', 'B-XY 137'] as $plate) {
			$vehicle = $this->service->create(self::OWNER, ['plate' => $plate]);
			$odometer->record(self::OWNER, $vehicle->getUuid(), ['read_at' => 1750000000, 'read_at_off' => 0, 'value' => 1000]);
			$fleet[] = $vehicle;
		}

		$once = self::queriesOf(fn () => $units->frozen([$fleet[0]]));
		$four = self::queriesOf(fn () => $units->frozen($fleet));

		$this->assertSame($once, $four);
		$this->assertSame(array_fill(0, 4, true), array_map(static fn (Vehicle $one): bool => $one->jsonSerialize()['units_frozen']['odo_unit'], $fleet));
	}

	/** The create sheet's four fields are enough for a first fill-up: the engine names the energy. */
	public function testAVehicleCreatedWithAnEngineTakesAFillUpAtOnce(): void {
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 125', 'engine' => 'lpg']);

		$this->assertSame(['petrol', 'lpg'], $this->service->find(self::OWNER, $vehicle->getUuid())->getEnergyTypes());
		$filled = \OCP\Server::get(EnergyService::class)->record(self::OWNER, $vehicle->getUuid(), ['filled_at' => 1750000000, 'filled_at_off' => 120, 'energy' => 'lpg', 'amount' => 30000, 'full_tank' => true]);
		$this->assertSame('lpg', $filled['energy']);
	}

	/**
	 * A refused write leaves no trail. The row and the audit row are one write, so the flip that
	 * lost the race did not happen and nothing may say it did.
	 */
	public function testAFlipThatLostTheRaceIsNotInTheTrail(): void {
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 123']);
		$stale = $vehicle->getUpdatedAt();
		$this->service->update(self::OWNER, $vehicle->getUuid(), $stale, ['color' => 'blau']);

		try {
			$this->service->update(self::OWNER, $vehicle->getUuid(), $stale, ['logbook_mode' => true]);
			$this->fail('the stale flip was written');
		} catch (StaleUpdateException) {
		}

		$this->assertSame([], $this->audit->findForEntity(Audit::VEHICLE, (int)$vehicle->getId()));
		// Cast, because a column nobody has written is null rather than false - which is the same
		// answer to "is this vehicle under the mode" (docs/architecture.md#data-model).
		$this->assertFalse((bool)$this->service->find(self::OWNER, $vehicle->getUuid())->getLogbookMode());
	}

	/**
	 * What a new vehicle counts and prices in is its country's answer, asked through the
	 * container that built this service (lib/Jurisdiction/Jurisdictions.php) - and the columns
	 * really take it: euros under Germany, no currency at all under the generic profile, where
	 * the vehicle states its own.
	 */
	public function testANewVehicleTakesItsUnitsAndCurrencyFromItsJurisdiction(): void {
		$german = $this->service->create(self::OWNER, ['jurisdiction' => 'de']);
		$generic = $this->service->create(self::OWNER, ['jurisdiction' => 'generic']);

		$readGerman = $this->service->find(self::OWNER, $german->getUuid());
		$readGeneric = $this->service->find(self::OWNER, $generic->getUuid());

		$this->assertSame('km', $readGerman->getOdoUnit());
		$this->assertSame('EUR', $readGerman->getCurrency());
		$this->assertSame('km', $readGeneric->getOdoUnit());
		$this->assertNull($readGeneric->getCurrency());
	}

	/**
	 * A country this release has never heard of is still written to the row, and the generic
	 * profile answers for it - so a vehicle whose jurisdiction left a later release opens
	 * instead of throwing.
	 */
	public function testAVehicleUnderAnUnknownJurisdictionIsStillWritten(): void {
		$written = $this->service->create(self::OWNER, ['jurisdiction' => 'zz']);

		$read = $this->service->find(self::OWNER, $written->getUuid());

		$this->assertSame('zz', $read->getJurisdiction());
		$this->assertSame('km', $read->getOdoUnit());
		$this->assertNull($read->getCurrency());
	}

	public function testTheListHoldsOneUsersVehicles(): void {
		$mine = $this->service->create(self::OWNER, ['plate' => 'B-XY 123']);
		$this->service->create(self::STRANGER, ['plate' => 'HH-ZZ 9']);

		$this->assertSame(
			[$mine->getUuid()],
			array_map(static fn (Vehicle $v): string => $v->getUuid(), $this->service->list(self::OWNER)),
		);
	}

	/**
	 * The second tab read the row before the first one saved it, so its write matches nothing
	 * and is refused rather than quietly winning (docs/architecture.md#concurrency).
	 */
	public function testAWriteThatLostTheRaceIsRefused(): void {
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 123']);
		$stale = $vehicle->getUpdatedAt();

		$fresh = $this->service->update(self::OWNER, $vehicle->getUuid(), $stale, ['plate' => 'B-ZZ 9']);
		$this->assertSame('B-ZZ 9', $this->service->find(self::OWNER, $vehicle->getUuid())->getPlate());
		$this->assertGreaterThan($stale, $fresh->getUpdatedAt());

		$this->expectException(StaleUpdateException::class);
		$this->service->update(self::OWNER, $vehicle->getUuid(), $stale, ['plate' => 'B-AA 1']);
	}

	/**
	 * The same race as above, through the controller a route reaches: the loser gets a 412 whose
	 * body names the conflict, and the winner's plate is still on the row.
	 */
	public function testAWriteThatLostTheRaceIsAPreconditionFailure(): void {
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 123']);
		$stale = $vehicle->getUpdatedAt();
		$this->service->update(self::OWNER, $vehicle->getUuid(), $stale, ['plate' => 'B-ZZ 9']);

		$response = $this->controller(self::OWNER, ['updated_at' => $stale, 'plate' => 'B-AA 1'])
			->update($vehicle->getUuid());

		$this->assertSame(Http::STATUS_PRECONDITION_FAILED, $response->getStatus());
		$this->assertTrue($response->getData()['conflict']);
		$this->assertSame('B-ZZ 9', $this->service->find(self::OWNER, $vehicle->getUuid())->getPlate());
	}

	/**
	 * The controller as a route reaches it: the real service, and a session that is whoever is
	 * asking.
	 *
	 * @param array<string, mixed> $params
	 */
	private function controller(string $userId, array $params): VehicleController {
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn($params);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($userId);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return new VehicleController(Application::APP_ID, $request, $this->service, $session);
	}

	/** A deleted vehicle is out of reach of a read, and the row is still there for the trash. */
	public function testADeletedVehicleIsOutOfReachButNotGone(): void {
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 123']);

		$deleted = $this->service->delete(self::OWNER, $vehicle->getUuid(), $vehicle->getUpdatedAt());

		$this->assertNotNull($deleted->getDeletedAt());
		$this->assertSame([], $this->service->list(self::OWNER));

		$this->expectException(DoesNotExistException::class);
		$this->service->find(self::OWNER, $vehicle->getUuid());
	}

	/**
	 * The undo toast, end to end: the token the delete answered with brings the row back, and the
	 * vehicle is in the overview again with nothing about it changed.
	 */
	public function testADeletedVehicleComesBackWithTheTokenTheDeleteAnsweredWith(): void {
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 123']);
		$deleted = $this->service->delete(self::OWNER, $vehicle->getUuid(), $vehicle->getUpdatedAt());

		$restored = $this->service->restore(self::OWNER, $vehicle->getUuid(), $deleted->getUpdatedAt());

		$this->assertNull($restored->getDeletedAt());
		$read = $this->service->find(self::OWNER, $vehicle->getUuid());
		$this->assertSame('B-XY 123', $read->getPlate());
		$this->assertNull($read->getDeletedAt());
		$this->assertSame(
			[$vehicle->getUuid()],
			array_map(static fn (Vehicle $v): string => $v->getUuid(), $this->service->list(self::OWNER)),
		);
	}

	/**
	 * A restore is a write: it answers a token of its own, and the one the delete answered is spent.
	 * An edit still holding it is the same 412 a stale update gets.
	 */
	public function testARestoreMovesTheTokenAndAnEditWithTheDeletesIsRefused(): void {
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 123']);
		$deleted = $this->service->delete(self::OWNER, $vehicle->getUuid(), $vehicle->getUpdatedAt());
		$spent = $deleted->getUpdatedAt();

		$restored = $this->service->restore(self::OWNER, $vehicle->getUuid(), $spent);

		$this->assertGreaterThan($spent, $restored->getUpdatedAt());
		$this->assertSame($restored->getUpdatedAt(), $this->service->find(self::OWNER, $vehicle->getUuid())->getUpdatedAt());
		$response = $this->controller(self::OWNER, ['updated_at' => $spent, 'plate' => 'B-XY 999'])->update($vehicle->getUuid());
		$this->assertSame(Http::STATUS_PRECONDITION_FAILED, $response->getStatus());
		$this->assertTrue($response->getData()['conflict']);
		$this->assertSame('B-XY 123', $this->service->find(self::OWNER, $vehicle->getUuid())->getPlate());
	}

	/**
	 * The token the vehicle carried before the delete is not the one the delete left behind, so an
	 * undo wearing it is refused - and through the controller that is the same 412 a stale update
	 * gets, named by the body rather than by the status.
	 */
	public function testARestoreCarryingAStaleTokenIsRefused(): void {
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 123']);
		$stale = $vehicle->getUpdatedAt();
		$this->service->delete(self::OWNER, $vehicle->getUuid(), $stale);

		$response = $this->controller(self::OWNER, ['updated_at' => $stale])->restore($vehicle->getUuid());

		$this->assertSame(Http::STATUS_PRECONDITION_FAILED, $response->getStatus());
		$this->assertTrue($response->getData()['conflict']);
		$this->expectException(DoesNotExistException::class);
		$this->service->find(self::OWNER, $vehicle->getUuid());
	}

	/**
	 * An edit that read the vehicle live while a delete committed before its write: what it writes
	 * to is gone, a 404 as for an edit read after the delete, not a 412 that says it changed.
	 */
	public function testAnEditWhoseVehicleWasTrashedBeforeItsWriteFindsNoSuchVehicle(): void {
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 123']);
		$read = $this->mapper->findByUuid($vehicle->getUuid());
		$this->service->delete(self::OWNER, $vehicle->getUuid(), $vehicle->getUpdatedAt());
		$read->setPlate('B-XY 999');

		$this->expectException(DoesNotExistException::class);
		$this->mapper->updateChecked($read, $vehicle->getUpdatedAt());
	}

	/**
	 * Undoing a delete nobody did is the same answer: the statement wants a stamped row, and a
	 * live one is not what the client read. Two tabs racing on one undo toast is the real case -
	 * the second one must not silently succeed.
	 */
	public function testRestoringAVehicleThatIsNotDeletedIsRefused(): void {
		$vehicle = $this->service->create(self::OWNER, ['plate' => 'B-XY 123']);

		$this->expectException(StaleUpdateException::class);
		$this->service->restore(self::OWNER, $vehicle->getUuid(), $vehicle->getUpdatedAt());
	}

	/**
	 * Nothing registers these classes (lib/AppInfo/Application.php), so the container has to
	 * build the whole chain from constructor types alone - and a route that cannot be built is
	 * a 500 no unit test sees.
	 */
	public function testTheControllerIsBuiltFromItsConstructorTypesAlone(): void {
		$this->assertInstanceOf(
			VehicleController::class,
			\OCP\Server::get(VehicleController::class),
		);
	}
}
