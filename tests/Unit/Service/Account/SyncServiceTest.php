<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Account;

use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\BaseEntity;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\BudgetMapper;
use OCA\NextFleet\Db\CostCentreMapper;
use OCA\NextFleet\Db\DocumentMapper;
use OCA\NextFleet\Db\Energy;
use OCA\NextFleet\Db\EnergyMapper;
use OCA\NextFleet\Db\Expense;
use OCA\NextFleet\Db\ExpenseMapper;
use OCA\NextFleet\Db\Maintenance;
use OCA\NextFleet\Db\MaintenanceMapper;
use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Db\OdoReadingMapper;
use OCA\NextFleet\Db\OutageMapper;
use OCA\NextFleet\Db\PartnerMapper;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\TripMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Account\GrantService;
use OCA\NextFleet\Service\Account\SyncService;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\CostsShown;
use OCA\NextFleet\Service\Entries\DocumentService;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Reminders\ReminderService;
use OCA\NextFleet\Tests\Stub\SpyLogger;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * What sync tells the log, and what a page costs to build. What a page holds is
 * tests/Integration/SyncTest's.
 */
class SyncServiceTest extends TestCase {
	/** How many rows the fake tables handed out, across every findChanged() call. */
	private int $built = 0;

	public function testEachPageIsOneInfoLineNamingWhoAndHowManyRows(): void {
		$logger = new SpyLogger();
		$expenses = $this->createMock(ExpenseMapper::class);
		$expenses->method('findChanged')->willReturn([
			Expense::fromRow(['id' => 1, 'uuid' => 'e-1', 'vehicle_id' => 7, 'updated_at' => 100, 'notes' => 'Parking at the Theater']),
			Expense::fromRow(['id' => 2, 'uuid' => 'e-2', 'vehicle_id' => 7, 'updated_at' => 100, 'deleted_at' => 90]),
		]);

		$this->service(['expenses' => $expenses], $logger)->sync('alice', '', 500);

		// A tombstone is a row handed out, too.
		$this->assertSame([[
			'level' => LogLevel::INFO,
			'message' => 'Sync',
			'context' => ['app' => 'nextfleet', 'user' => 'alice', 'vehicle' => 'all reachable', 'rows' => 2],
		]], $logger->lines);
	}

	/**
	 * The tables are read a few rows at a time and merged, not `limit` rows each: a page builds
	 * no more than twice its rows, whether one table holds every change or all share them.
	 */
	public function testAPageBuildsAtMostTwiceItsRows(): void {
		$crowded = $this->service(['expenses' => $this->table(Expense::class, ExpenseMapper::class, range(1, 1500))]);
		$page = $crowded->sync('alice', '', 500);
		$this->assertTrue($page['more']);
		$this->assertSame(range(1, 500), array_column($page['changes']['expenses'], 'updated_at'));
		$this->assertLessThanOrEqual(1000, $this->built);

		$this->built = 0;
		$shared = $this->service([
			'readings' => $this->table(OdoReading::class, OdoReadingMapper::class, range(1, 1500, 3)),
			'trips' => $this->table(Trip::class, TripMapper::class, range(2, 1500, 3)),
			'expenses' => $this->table(Expense::class, ExpenseMapper::class, range(3, 1500, 3)),
		]);
		$page = $shared->sync('alice', '', 500);
		$this->assertTrue($page['more']);
		$this->assertSame(range(1, 500), self::sorted($page['changes']));
		$this->assertLessThanOrEqual(1000, $this->built);
	}

	/**
	 * The service holds the bound itself, whichever door asks (docs/api.md#sync): 1 to 2 000 rows,
	 * the edges included.
	 */
	public function testAPageIsOneToTwoThousandRows(): void {
		$service = $this->service(['expenses' => $this->table(Expense::class, ExpenseMapper::class, range(1, 3))]);

		$this->assertCount(1, $service->sync('alice', '', 1)['changes']['expenses']);
		$this->assertCount(3, $service->sync('alice', '', 2000)['changes']['expenses']);
		foreach ([0, 2001] as $limit) {
			try {
				$service->sync('alice', '', $limit);
				$this->fail('a page of ' . $limit . ' rows was answered');
			} catch (\InvalidArgumentException $e) {
				$this->assertSame('limit is a whole number from 1 to 2000', $e->getMessage());
			}
		}
	}

	/**
	 * @param array<string, list<array{updated_at: int, ...}>> $changes
	 * @return list<int>
	 */
	private static function sorted(array $changes): array {
		$at = array_column(array_merge(...array_values($changes)), 'updated_at');
		sort($at);

		return $at;
	}

	/**
	 * A table whose rows changed at the given instants, each row's id its instant, answering
	 * findChanged() as the real one does: past the cursor, oldest first, `limit` at most.
	 *
	 * @template M of object
	 * @param class-string<BaseEntity> $entity
	 * @param class-string<M> $mapper
	 * @param list<int> $instants
	 * @return M&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function table(string $entity, string $mapper, array $instants): object {
		$rows = array_map(static fn (int $at): array => ['id' => $at, 'uuid' => 'r-' . $at, 'vehicle_id' => 7, 'updated_at' => $at], $instants);
		$mock = $this->createMock($mapper);
		$mock->method('findChanged')->willReturnCallback(function (array $whole, array $held, int $since, int $afterAt, ?int $afterId, int $limit) use ($entity, $rows): array {
			$past = array_filter($rows, static fn (array $row): bool => $row['updated_at'] > $afterAt
				|| ($afterId !== null && $row['updated_at'] === $afterAt && $row['id'] > $afterId));
			$page = array_map(static fn (array $row): BaseEntity => $entity::fromRow($row), array_slice(array_values($past), 0, $limit));
			$this->built += count($page);

			return $page;
		});

		return $mock;
	}

	/**
	 * A driver the costs are kept from syncs the vehicle without them, as the timeline shows it:
	 * no amount on a fill-up or record somebody else entered, no expense of somebody else's. The
	 * cursor still moves past what was left out, and the log counts what was handed out.
	 */
	public function testADriverSyncsNoAmountOthersEnteredWhileTheCostsAreKeptFromThem(): void {
		$logger = new SpyLogger();
		$expenses = $this->createMock(ExpenseMapper::class);
		$expenses->method('findChanged')->willReturn([
			Expense::fromRow(['id' => 1, 'uuid' => 'e-1', 'vehicle_id' => 7, 'updated_at' => 100, 'amount' => 500, 'created_by' => 'alice']),
			Expense::fromRow(['id' => 2, 'uuid' => 'e-2', 'vehicle_id' => 7, 'updated_at' => 101, 'amount' => 700, 'created_by' => 'carol']),
		]);
		$energy = $this->createMock(EnergyMapper::class);
		$energy->method('findChanged')->willReturn([
			Energy::fromRow(['id' => 1, 'uuid' => 'f-1', 'vehicle_id' => 7, 'updated_at' => 102, 'amount' => 42000, 'unit_price' => 1799, 'total' => 7556, 'created_by' => 'alice']),
		]);
		$maintenance = $this->createMock(MaintenanceMapper::class);
		$maintenance->method('findChanged')->willReturn([
			Maintenance::fromRow(['id' => 1, 'uuid' => 'm-1', 'vehicle_id' => 7, 'updated_at' => 103, 'title' => 'Brakes', 'cost' => 42000, 'created_by' => 'alice']),
		]);

		$page = $this->service(['expenses' => $expenses, 'energy' => $energy, 'maintenance' => $maintenance], $logger, ['view', 'log'])->sync('carol', '', 500);

		$this->assertSame(['e-2'], array_column($page['changes']['expenses'], 'uuid'));
		$this->assertSame(700, $page['changes']['expenses'][0]['row']['amount']);
		$this->assertSame([42000, null, null], [$page['changes']['energy'][0]['row']['amount'], $page['changes']['energy'][0]['row']['unit_price'], $page['changes']['energy'][0]['row']['total']]);
		$this->assertSame(['Brakes', null], [$page['changes']['maintenance'][0]['row']['title'], $page['changes']['maintenance'][0]['row']['cost']]);
		$this->assertSame(3, $logger->lines[0]['context']['rows']);
		$this->assertFalse($page['more']);
	}

	/**
	 * @param array<string, object> $tables mocks by SyncCursor::TABLES; the rest are empty
	 * @param list<string> $may what the list leaves on the vehicle
	 */
	private function service(array $tables, ?LoggerInterface $logger = null, array $may = ['view', 'log', 'edit', 'delete', 'own', 'costs']): SyncService {
		$vehicle = Vehicle::fromRow(['id' => 7, 'uuid' => '0195e2f1-0000-4000-8000-000000000001', 'user_id' => 'alice', 'plate' => 'B-XY 123']);
		$vehicle->setMay($may);
		$fleet = $this->createMock(VehicleService::class);
		$fleet->method('list')->willReturn([$vehicle]);

		return new SyncService(
			$fleet,
			$tables['readings'] ?? $this->createMock(OdoReadingMapper::class),
			$tables['trips'] ?? $this->createMock(TripMapper::class),
			$tables['energy'] ?? $this->createMock(EnergyMapper::class),
			$tables['maintenance'] ?? $this->createMock(MaintenanceMapper::class),
			$tables['expenses'] ?? $this->createMock(ExpenseMapper::class),
			$this->createMock(ReminderMapper::class),
			$this->createMock(DocumentMapper::class),
			$this->createMock(BookingMapper::class),
			$this->createMock(AccessMapper::class),
			$this->createMock(ReminderService::class),
			$this->createMock(DocumentService::class),
			$this->createMock(BookingService::class),
			$this->createMock(GrantService::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(ITimeFactory::class),
			$logger ?? new SpyLogger(),
			new CostsShown(new VehicleAccess($this->createMock(AccessMapper::class), $this->createMock(IUserManager::class), $this->createMock(IGroupManager::class))),
			$this->createMock(PartnerMapper::class),
			$this->createMock(CostCentreMapper::class),
			$tables['budgets'] ?? $this->createMock(BudgetMapper::class),
			$tables['outages'] ?? $this->createMock(OutageMapper::class),
		);
	}
}
