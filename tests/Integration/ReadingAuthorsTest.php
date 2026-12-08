<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\EnergyMapper;
use OCA\NextFleet\Db\MaintenanceMapper;
use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Repair\ReadingAuthors;
use OCA\NextFleet\Service\Entries\EnergyService;
use OCA\NextFleet\Service\Entries\MaintenanceService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * The Reading of a fill-up or a maintenance record is its author's (docs/architecture.md, rule 5).
 * Before 1.1.0 an edit that added or changed the counter wrote it under the editor; the upgrade
 * gives it back.
 *
 * It writes to the instance it runs against (docs/development.md#testing).
 */
class ReadingAuthorsTest extends TestCase {
	use Installed;

	/** Not Nextcloud accounts: `user_id` and `created_by` are string columns with no key on them. */
	private const OWNER = 'nextfleet-test-alice';
	private const DRIVER = 'nextfleet-test-carol';
	private const PSEUDONYM = 'erased:nextfleettestcarol00';

	private EnergyService $energy;
	private MaintenanceService $maintenance;

	protected function setUp(): void {
		$this->energy = \OCP\Server::get(EnergyService::class);
		$this->maintenance = \OCP\Server::get(MaintenanceService::class);
		$this->forgetTestRows();
	}

	protected function tearDown(): void {
		$this->forgetTestRows();
	}

	/** The rows this suite invents, gone for real - a soft delete would outlive the run. */
	private function forgetTestRows(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		foreach (['fleet_vehicles' => 'user_id', 'fleet_access' => 'created_by', 'fleet_odo_readings' => 'created_by', 'fleet_energy' => 'created_by', 'fleet_maintenance' => 'created_by'] as $table => $column) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter([self::OWNER, self::DRIVER, self::PSEUDONYM], $qb::PARAM_STR_ARRAY)));
			$qb->executeStatement();
		}
	}

	/**
	 * The upgrade from before 1.1.0 gives each such Reading back, a deleted one too, so its undo
	 * brings it back as the author's; the token moves, so a sync hands the new author out. The
	 * owner's Reading on the owner's own fill-up stays as it is. Once: an upgrade from 1.1.0 on runs
	 * nothing, and a second run finds nothing left.
	 */
	public function testTheUpgradeGivesAReadingAnEditWroteBackToTheEntrysAuthor(): void {
		$uuid = $this->vehicleWithDriver();
		$fillUp = $this->energy->record(self::DRIVER, $uuid, $this->fillUp(['odo' => 120450]));
		$record = $this->maintenance->record(self::DRIVER, $uuid, $this->work(['odo' => 120500]));
		$deleted = $this->maintenance->record(self::DRIVER, $uuid, $this->work(['done_at' => 1750100000, 'odo' => 120600]));
		$this->maintenance->delete(self::OWNER, $uuid, $deleted['uuid'], $deleted['updated_at']);
		$own = $this->energy->record(self::OWNER, $uuid, $this->fillUp(['filled_at' => 1750200000, 'odo' => 120700]));
		$entries = [
			'fill-up' => [OdoReading::ENERGY, $this->energyId($fillUp['uuid'])],
			'record' => [OdoReading::MAINTENANCE, $this->maintenanceId($record['uuid'])],
			'deleted' => [OdoReading::MAINTENANCE, $this->maintenanceId($deleted['uuid'])],
			'own' => [OdoReading::ENERGY, $this->energyId($own['uuid'])],
		];
		foreach (['fill-up', 'record', 'deleted'] as $name) {
			$this->writtenAsBefore(self::OWNER, ...$entries[$name]);
		}
		$before = array_map(fn (array $entry): array => $this->readingOf(...$entry), $entries);
		$repair = \OCP\Server::get(ReadingAuthors::class);

		$this->asInstalled('1.1.0', fn () => $repair->run($this->createMock(IOutput::class)));
		$this->assertSame($before, array_map(fn (array $entry): array => $this->readingOf(...$entry), $entries), 'installed already: nothing runs');

		$output = $this->createMock(IOutput::class);
		// The step sweeps the whole instance, so the count may hold other suites' leftovers.
		$output->expects($this->once())->method('info')->with($this->matchesRegularExpression('/^Gave \d+ counter readings back to the author of their entry$/'));
		$this->asInstalled('1.0.0', fn () => $repair->run($output));
		$again = $this->createMock(IOutput::class);
		$again->expects($this->never())->method('info');
		$this->asInstalled('1.0.0', fn () => $repair->run($again));

		$after = array_map(fn (array $entry): array => $this->readingOf(...$entry), $entries);
		$this->assertSame(['fill-up' => self::DRIVER, 'record' => self::DRIVER, 'deleted' => self::DRIVER, 'own' => self::OWNER], array_map(static fn (array $reading): string => $reading['created_by'], $after));
		foreach (['fill-up', 'record', 'deleted'] as $name) {
			$this->assertGreaterThan($before[$name]['updated_at'], $after[$name]['updated_at'], $name);
		}
		$this->assertSame($before['own'], $after['own']);
	}

	/** Where the author is erased the Reading is the writer's (rule 5), so it stays with the editor. */
	public function testTheUpgradeLeavesAReadingOnAnErasedAuthorsEntryWithTheEditor(): void {
		$uuid = $this->vehicleWithDriver();
		$fillUp = $this->energy->record(self::DRIVER, $uuid, $this->fillUp(['odo' => 120450]));
		$entry = [OdoReading::ENERGY, $this->energyId($fillUp['uuid'])];
		$this->writtenAsBefore(self::OWNER, ...$entry);
		\OCP\Server::get(EnergyMapper::class)->pseudonymise(self::DRIVER, self::PSEUDONYM);
		$before = $this->readingOf(...$entry);

		$this->asInstalled('1.0.0', fn () => \OCP\Server::get(ReadingAuthors::class)->run($this->createMock(IOutput::class)));

		$this->assertSame(self::OWNER, $before['created_by']);
		$this->assertSame($before, $this->readingOf(...$entry));
	}

	/** A vehicle of the owner's that the driver may log on. */
	private function vehicleWithDriver(): string {
		$vehicle = \OCP\Server::get(VehicleService::class)->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel']]);
		$grant = new Access();
		$grant->setVehicleId((int)$vehicle->getId());
		$grant->setGrantee(self::DRIVER);
		$grant->setGranteeType(Access::USER);
		$grant->setRole('driver');
		$grant->setCreatedBy(self::OWNER);
		\OCP\Server::get(AccessMapper::class)->insert($grant);

		return $vehicle->getUuid();
	}

	/** The Reading as 1.0.0 wrote it when `$editor` added the entry's counter (OdometerService::followEntry()). */
	private function writtenAsBefore(string $editor, string $sourceType, int $sourceId): void {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('fleet_odo_readings')
			->set('created_by', $qb->createNamedParameter($editor))
			->where($qb->expr()->eq('source_type', $qb->createNamedParameter($sourceType)))
			->andWhere($qb->expr()->eq('source_id', $qb->createNamedParameter($sourceId, $qb::PARAM_INT)))
			->executeStatement();
	}

	/** @return array{created_by: string, updated_at: int} the entry's one Reading, live or deleted */
	private function readingOf(string $sourceType, int $sourceId): array {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$result = $qb->select('created_by', 'updated_at')->from('fleet_odo_readings')
			->where($qb->expr()->eq('source_type', $qb->createNamedParameter($sourceType)))
			->andWhere($qb->expr()->eq('source_id', $qb->createNamedParameter($sourceId, $qb::PARAM_INT)))
			->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();
		$this->assertCount(1, $rows);

		return ['created_by' => (string)$rows[0]['created_by'], 'updated_at' => (int)$rows[0]['updated_at']];
	}

	private function energyId(string $uuid): int {
		return (int)\OCP\Server::get(EnergyMapper::class)->findAnyByUuid($uuid)->getId();
	}

	private function maintenanceId(string $uuid): int {
		return (int)\OCP\Server::get(MaintenanceMapper::class)->findAnyByUuid($uuid)->getId();
	}

	/**
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private function fillUp(array $fields = []): array {
		return $fields + ['filled_at' => 1750000000, 'filled_at_off' => 120, 'energy' => 'diesel', 'amount' => 42000, 'total' => 7350, 'full_tank' => true];
	}

	/**
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private function work(array $fields = []): array {
		return $fields + ['done_at' => 1750000000, 'done_at_off' => 120, 'title' => 'Oil change', 'cost' => 18990];
	}
}
