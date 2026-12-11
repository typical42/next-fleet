<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Account;

use OCA\NextFleet\BackgroundJob\ErasureAgainJob;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\AccountTables;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\BookingRecipientMapper;
use OCA\NextFleet\Db\CostCentreMapper;
use OCA\NextFleet\Db\PartnerMapper;
use OCA\NextFleet\Db\ReminderRecipientMapper;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Service\Account\ActivityErasure;
use OCA\NextFleet\Service\Account\ErasureService;
use OCA\NextFleet\Service\Account\GrantService;
use OCA\NextFleet\Service\Account\Pending;
use OCA\NextFleet\Service\Account\SyncEpoch;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Reminders\GrantNotices;
use OCA\NextFleet\Service\Reminders\Names;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * What a pass hands on to jobs: the late pass once per deletion, and the Activity part always.
 * tests/Integration/ErasureTest.php and ErasureActivityTest.php prove what a pass writes.
 */
class ErasureServiceTest extends TestCase {
	private const PSEUDONYM = 'erased:k3x9';

	/** @var list<string> */
	private array $calls = [];

	/** The deletion queues the late pass before its work, and leaves the Activity rows to a job after it. */
	public function testADeletionQueuesTheLatePassAndLeavesTheActivityRows(): void {
		$this->service()->erase('eve');

		$this->assertSame(['begin eve', 'late pass eve', 'leave eve ' . self::PSEUDONYM, 'end mark'], $this->calls);
	}

	/**
	 * The hourly finish of a pass a failure left pending queues no late pass: the deletion's
	 * own came, or still waits, and the finish renames what the writes in flight then left.
	 */
	public function testAFinishQueuesNoSecondLatePass(): void {
		$this->service()->erase('eve', 1_750_000_000);

		$this->assertNotContains('late pass eve', $this->calls);
		$this->assertContains('leave eve ' . self::PSEUDONYM, $this->calls);
	}

	private function service(): ErasureService {
		$pending = $this->createMock(Pending::class);
		$pending->method('beginErasure')->willReturnCallback(function (string $uid): array {
			$this->calls[] = 'begin ' . $uid;

			return ['mark', self::PSEUDONYM];
		});
		$pending->method('end')->willReturnCallback(function (string ...$marks): void {
			$this->calls[] = 'end ' . implode(' ', $marks);
		});
		$jobs = $this->createMock(IJobList::class);
		$jobs->method('scheduleAfter')->willReturnCallback(function (string $job, int $at, array $argument): void {
			$this->assertSame(ErasureAgainJob::class, $job);
			$this->calls[] = 'late pass ' . $argument['uid'];
		});
		$activity = $this->createMock(ActivityErasure::class);
		$activity->method('leave')->willReturnCallback(function (string $uid, string $pseudonym): void {
			$this->calls[] = "leave $uid $pseudonym";
		});
		$vehicles = $this->createMock(VehicleMapper::class);
		$vehicles->method('findAnyOwnedBy')->willReturn([]);
		$tables = $this->createMock(AccountTables::class);
		$tables->method('all')->willReturn([]);

		return new ErasureService(
			$this->createMock(IDBConnection::class),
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
			$pending,
			$this->createMock(LoggerInterface::class),
			$this->createMock(AccessMapper::class),
			$this->createMock(BookingMapper::class),
			$this->createMock(BookingService::class),
			$jobs,
			$this->createMock(ITimeFactory::class),
			$this->createMock(Names::class),
			$activity,
		);
	}
}
