<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\Db\Energy;
use OCA\NextFleet\Db\EnergyMapper;
use OCA\NextFleet\Service\Entries\EnergyService;
use OCA\NextFleet\Service\Entries\OdometerService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Support\Field;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * A value written is the value read, in every unit (ADR 0014): no write path scales or bounds a
 * number by the unit it is in. Random values over each field's whole range, its limits included.
 *
 * It writes to the instance it runs against (docs/development.md#testing).
 */
class ValueAsWrittenTest extends TestCase {
	/** Not a Nextcloud account: `user_id` is a string column with no key on it. */
	private const OWNER = 'nextfleet-test-as-written';
	private const TIMES = 25;

	protected function setUp(): void {
		$this->forget();
	}

	protected function tearDown(): void {
		$this->forget();
	}

	private function forget(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		foreach (['fleet_audit' => 'created_by', 'fleet_odo_readings' => 'created_by', 'fleet_energy' => 'created_by', 'fleet_vehicles' => 'user_id'] as $table => $column) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter(self::OWNER)));
			$qb->executeStatement();
		}
	}

	/** @return list<int> the field's limits and random values between them, the same on every run */
	private static function values(int $max, int $seed): array {
		mt_srand($seed);
		$values = [0, $max];
		for ($i = 0; $i < self::TIMES; $i++) {
			$values[] = mt_rand(0, $max);
		}

		return $values;
	}

	/** @dataProvider counterUnits */
	public function testACounterReadsAsWrittenInEveryUnit(string $unit): void {
		$uuid = \OCP\Server::get(VehicleService::class)->create(self::OWNER, ['plate' => 'B-AW 1', 'odo_unit' => $unit])->getUuid();
		$odometer = \OCP\Server::get(OdometerService::class);
		$written = [];
		foreach (self::values(Field::COUNTER, crc32($unit)) as $i => $value) {
			$written[$odometer->record(self::OWNER, $uuid, ['read_at' => 1750000000 + $i * 3600, 'read_at_off' => 0, 'value' => $value])->getUuid()] = $value;
		}

		$read = [];
		foreach ($odometer->list(self::OWNER, $uuid) as $reading) {
			$read[$reading->getUuid()] = $reading->getValue();
		}
		ksort($written);
		ksort($read);
		$this->assertSame($written, $read);
	}

	/** @return array<string, array{string}> */
	public static function counterUnits(): array {
		return array_combine(VehicleService::ODO_UNITS, array_map(static fn (string $unit): array => [$unit], VehicleService::ODO_UNITS));
	}

	/**
	 * The amount, the price per unit and the total of a fill-up.
	 *
	 * @dataProvider fuelUnits
	 */
	public function testAFillUpReadsAsWrittenInEveryUnit(string $column, string $unit, string $energy): void {
		$uuid = \OCP\Server::get(VehicleService::class)->create(self::OWNER, ['plate' => 'B-AW 2', $column => $unit, 'energy_types' => [$energy]])->getUuid();
		$fills = \OCP\Server::get(EnergyService::class);
		$rows = \OCP\Server::get(EnergyMapper::class);
		$amounts = self::values(Field::AMOUNT, crc32($unit));
		$prices = self::values(Field::MONEY, crc32($unit) + 1);
		$totals = self::values(Field::MONEY, crc32($unit) + 2);

		foreach ($amounts as $i => $amount) {
			$written = ['amount' => $amount, 'unit_price' => $prices[$i], 'total' => $totals[$i]];
			$uuidOfFill = $fills->record(self::OWNER, $uuid, ['filled_at' => 1750000000 + $i * 3600, 'filled_at_off' => 0, 'energy' => $energy] + $written)['uuid'];
			/** @var Energy $read */
			$read = $rows->findByUuid($uuidOfFill);
			$this->assertSame($written, ['amount' => $read->getAmount(), 'unit_price' => $read->getUnitPrice(), 'total' => $read->getTotal()], $unit);
		}
	}

	/** @return array<string, array{string, string, string}> */
	public static function fuelUnits(): array {
		return [
			'litres' => ['volume_unit', 'l', 'petrol'],
			'US gallons' => ['volume_unit', 'us_gal', 'petrol'],
			'UK gallons' => ['volume_unit', 'uk_gal', 'diesel'],
			'kilograms' => ['gas_unit', 'kg', 'cng'],
			'cubic metres' => ['gas_unit', 'm3', 'cng'],
			'gallons of gasoline equivalent' => ['gas_unit', 'gge', 'cng'],
		];
	}
}
