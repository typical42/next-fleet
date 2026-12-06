<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Exception\AlreadyCreatedException;
use OCA\NextFleet\Exception\UnitsChangedException;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\EnergyService;
use OCA\NextFleet\Service\Entries\MaintenanceService;
use OCA\NextFleet\Service\Entries\OdometerService;
use OCA\NextFleet\Service\Entries\TripService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Reminders\ReminderService;
use OCA\NextFleet\Service\Units\UnitChange;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * A form left open across a unit change (docs/api.md#units-the-sheet-showed): the owner converts
 * the vehicle from km and litres to miles and US gallons between the driver's read and save. Each
 * write that states the units its form showed is refused and writes nothing; one that states none
 * is taken as before.
 *
 * It writes to the instance it runs against (docs/development.md#testing).
 */
class ShownUnitsTest extends TestCase {
	/** Not a Nextcloud account: `user_id` is a string column with no key on it. */
	private const OWNER = 'nextfleet-test-shown-alice';
	private const SHOWN = ['units' => ['odo_unit' => 'km', 'volume_unit' => 'l']];
	private const CLIENT_UUID = '0195e2f1-5e00-4000-8000-000000000001';

	/** Every column that holds a value in a unit, by table. */
	private const MEASURED = [
		'fleet_odo_readings' => ['value'],
		'fleet_trips' => ['start_odo', 'end_odo', 'distance'],
		'fleet_energy' => ['odo', 'amount', 'unit_price'],
		'fleet_maintenance' => ['odo'],
		'fleet_reminders' => ['due_odo', 'recur_odo'],
		'fleet_bookings' => ['out_odo', 'in_odo'],
	];

	private IDBConnection $db;
	private int $day;

	protected function setUp(): void {
		$this->db = Server::get(IDBConnection::class);
		$this->day = time() - 30 * 86400;
		$this->forgetTestRows();
	}

	protected function tearDown(): void {
		$this->forgetTestRows();
	}

	/** The rows this suite invents, gone for real - a soft delete would outlive the run. */
	private function forgetTestRows(): void {
		$tables = ['fleet_audit' => 'created_by', 'fleet_trips' => 'created_by', 'fleet_odo_readings' => 'created_by', 'fleet_energy' => 'created_by', 'fleet_maintenance' => 'created_by', 'fleet_reminders' => 'created_by', 'fleet_bookings' => 'created_by', 'fleet_vehicles' => 'user_id'];
		foreach ($tables as $table => $column) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter(self::OWNER)));
			$qb->executeStatement();
		}
	}

	/**
	 * A vehicle in km and litres with one row of each kind, a booking `$state`, converted to miles
	 * and US gallons.
	 *
	 * @return array{string, array<string, string>} its uuid, and each row's uuid by kind
	 */
	private function converted(string $state): array {
		$vehicles = Server::get(VehicleService::class);
		$uuid = $vehicles->create(self::OWNER, ['plate' => 'B-SU 1', 'odo_unit' => 'km', 'volume_unit' => 'l', 'energy_types' => ['petrol']])->getUuid();
		$rows = [
			'reading' => Server::get(OdometerService::class)->record(self::OWNER, $uuid, ['read_at' => $this->day, 'read_at_off' => 60, 'value' => 900])->getUuid(),
			'trip' => Server::get(TripService::class)->record(self::OWNER, $uuid, $this->trip(1, 1000, 1161))->getUuid(),
			'energy' => Server::get(EnergyService::class)->record(self::OWNER, $uuid, $this->fillUp(2, 1250))['uuid'],
			'maintenance' => Server::get(MaintenanceService::class)->record(self::OWNER, $uuid, $this->service(3, 1300))['uuid'],
			'reminder' => Server::get(ReminderService::class)->create(self::OWNER, $uuid, ['title' => 'Oil', 'mode' => 'odo', 'due_odo' => 16000])['uuid'],
		];
		$bookings = Server::get(BookingService::class);
		$now = time() - time() % 60;
		$rows['booking'] = $bookings->book(self::OWNER, $uuid, ['starts_at' => $now, 'starts_at_off' => 60, 'ends_at' => $now + 3600, 'ends_at_off' => 60])['uuid'];
		if ($state === 'out') {
			$bookings->checkOut(self::OWNER, $uuid, $rows['booking'], ['odo' => 1400, 'at_off' => 60]);
		}
		Server::get(UnitChange::class)->change(self::OWNER, $uuid, $vehicles->find(self::OWNER, $uuid)->getUpdatedAt(), [
			'odo_unit' => 'mi', 'volume_unit' => 'us_gal', 'convert' => ['odo_unit', 'volume_unit'],
		]);

		return [$uuid, $rows];
	}

	/** @return array<string, mixed> */
	private function trip(int $day, int $start, int $end): array {
		$at = $this->day + $day * 86400;

		return ['started_at' => $at, 'started_at_off' => 60, 'ended_at' => $at + 3600, 'ended_at_off' => 60, 'start_odo' => $start, 'end_odo' => $end, 'category' => Trip::PRIVATE];
	}

	/** @return array<string, mixed> */
	private function fillUp(int $day, int $odo): array {
		return ['filled_at' => $this->day + $day * 86400, 'filled_at_off' => 60, 'energy' => 'petrol', 'amount' => 40000, 'odo' => $odo, 'full_tank' => true];
	}

	/** @return array<string, mixed> */
	private function service(int $day, int $odo): array {
		return ['done_at' => $this->day + $day * 86400, 'done_at_off' => 60, 'title' => 'Service', 'odo' => $odo];
	}

	/** The row's token as it stands: the form's own is current, so only the units decide. */
	private function token(string $table, string $uuid): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('updated_at')->from($table)->where($qb->expr()->eq('uuid', $qb->createNamedParameter($uuid)));

		return (int)$qb->executeQuery()->fetchOne();
	}

	/**
	 * Every measured value of the vehicle's rows, by table and uuid, and how many rows there are.
	 *
	 * @return array<string, array<string, array<string, ?int>>>
	 */
	private function values(string $uuid): array {
		$vehicleId = Server::get(VehicleService::class)->find(self::OWNER, $uuid)->getId();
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

	/**
	 * Calls one write the way a form left open sends it: in the units it showed, and with the
	 * token of the row as it stands.
	 *
	 * @param array<string, string> $rows
	 * @param array<string, mixed> $shown
	 */
	private function write(string $path, string $uuid, array $rows, array $shown): mixed {
		return match ($path) {
			'a new Reading' => Server::get(OdometerService::class)->record(self::OWNER, $uuid, ['read_at' => $this->day + 10 * 86400, 'read_at_off' => 60, 'value' => 2000] + $shown),
			'a Reading corrected' => Server::get(OdometerService::class)->update(self::OWNER, $uuid, $rows['reading'], $this->token('fleet_odo_readings', $rows['reading']), ['read_at' => $this->day, 'read_at_off' => 60, 'value' => 950] + $shown),
			'a new trip' => Server::get(TripService::class)->record(self::OWNER, $uuid, $this->trip(10, 2000, 2100) + $shown),
			'a trip edited' => Server::get(TripService::class)->update(self::OWNER, $uuid, $rows['trip'], $this->token('fleet_trips', $rows['trip']), $this->trip(1, 1000, 1170) + $shown),
			'a new fill-up' => Server::get(EnergyService::class)->record(self::OWNER, $uuid, $this->fillUp(10, 2000) + $shown),
			'a fill-up edited' => Server::get(EnergyService::class)->update(self::OWNER, $uuid, $rows['energy'], $this->token('fleet_energy', $rows['energy']), $this->fillUp(2, 1260) + $shown),
			'a new record' => Server::get(MaintenanceService::class)->record(self::OWNER, $uuid, $this->service(10, 2000) + $shown),
			'a record edited' => Server::get(MaintenanceService::class)->update(self::OWNER, $uuid, $rows['maintenance'], $this->token('fleet_maintenance', $rows['maintenance']), $this->service(3, 1310) + $shown),
			'a new reminder' => Server::get(ReminderService::class)->create(self::OWNER, $uuid, ['title' => 'Tyres', 'mode' => 'odo', 'due_odo' => 30000] + $shown),
			'a reminder edited' => Server::get(ReminderService::class)->update(self::OWNER, $uuid, $rows['reminder'], $this->token('fleet_reminders', $rows['reminder']), ['title' => 'Oil', 'mode' => 'odo', 'due_odo' => 17000] + $shown),
			'a check-out' => Server::get(BookingService::class)->checkOut(self::OWNER, $uuid, $rows['booking'], ['odo' => 1500, 'at_off' => 60] + $shown),
			'a check-in' => Server::get(BookingService::class)->checkIn(self::OWNER, $uuid, $rows['booking'], ['odo' => 1500, 'at_off' => 60] + $shown),
		};
	}

	/** @return iterable<string, array{string}> */
	public static function paths(): iterable {
		foreach (['a new Reading', 'a Reading corrected', 'a new trip', 'a trip edited', 'a new fill-up', 'a fill-up edited', 'a new record', 'a record edited', 'a new reminder', 'a reminder edited', 'a check-out', 'a check-in'] as $path) {
			yield $path => [$path];
		}
	}

	/** @dataProvider paths */
	public function testAFormLeftOpenAcrossAConversionIsRefusedAndWritesNothing(string $path): void {
		[$uuid, $rows] = $this->converted($path === 'a check-in' ? 'out' : 'booked');
		$before = $this->values($uuid);

		try {
			$this->write($path, $uuid, $rows, self::SHOWN);
			$this->fail($path . ' was written in km on a vehicle in mi');
		} catch (UnitsChangedException $e) {
			$this->assertSame('units_changed', $e->reason);
		}

		$this->assertSame($before, $this->values($uuid));
	}

	/** @dataProvider paths */
	public function testAFormThatStatesTheUnitsTheVehicleHasNowIsTaken(string $path): void {
		[$uuid, $rows] = $this->converted($path === 'a check-in' ? 'out' : 'booked');
		$before = $this->values($uuid);

		$this->write($path, $uuid, $rows, ['units' => ['odo_unit' => 'mi', 'volume_unit' => 'us_gal']]);

		$this->assertNotSame($before, $this->values($uuid));
	}

	/** API v1 only grows: a client that never sends `units` is checked as before. */
	public function testAWriteWithoutUnitsIsTakenAsBefore(): void {
		[$uuid, $rows] = $this->converted('out');

		$in = $this->write('a check-in', $uuid, $rows, []);

		$this->assertSame(1500, $in['in_odo']);
	}

	/** The first try never landed, so the retry is a create like any other, and refused. */
	public function testARetryOfACreateThatNeverLandedIsRefused(): void {
		[$uuid] = $this->converted('booked');
		$before = $this->values($uuid);

		$this->expectException(UnitsChangedException::class);
		try {
			Server::get(EnergyService::class)->record(self::OWNER, $uuid, $this->fillUp(10, 2000) + self::SHOWN + ['client_uuid' => self::CLIENT_UUID]);
		} finally {
			$this->assertSame($before, $this->values($uuid));
		}
	}

	/** The first try landed before the conversion: the retry writes nothing and answers that row, converted. */
	public function testARetryOfACreateThatLandedAnswersItsRowAsItNowStands(): void {
		$vehicles = Server::get(VehicleService::class);
		$uuid = $vehicles->create(self::OWNER, ['plate' => 'B-SU 2', 'odo_unit' => 'km', 'volume_unit' => 'l', 'energy_types' => ['petrol']])->getUuid();
		$energy = Server::get(EnergyService::class);
		$first = $this->fillUp(2, 1609) + self::SHOWN + ['client_uuid' => self::CLIENT_UUID];
		$energy->record(self::OWNER, $uuid, $first);
		Server::get(UnitChange::class)->change(self::OWNER, $uuid, $vehicles->find(self::OWNER, $uuid)->getUpdatedAt(), ['odo_unit' => 'mi', 'convert' => ['odo_unit']]);

		try {
			$energy->record(self::OWNER, $uuid, $first);
			$this->fail('the retry wrote again');
		} catch (AlreadyCreatedException $e) {
			$this->assertSame(1000, $e->answer['odo']);
		}
	}
}
