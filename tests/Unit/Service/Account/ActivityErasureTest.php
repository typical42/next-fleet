<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Account;

use OCA\NextFleet\Activity\Erasure;
use OCA\NextFleet\BackgroundJob\ActivityErasureJob;
use OCA\NextFleet\Service\Account\ActivityErasure;
use OCA\NextFleet\Service\Account\Pending;
use OCP\BackgroundJob\IJobList;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * An erasure's part in the Activity tables, as a job works it: in batches up to the row ids the
 * pass found, with a cursor kept in the mark. tests/Integration/ErasureActivityTest.php proves
 * what the batches write.
 */
class ActivityErasureTest extends TestCase {
	private const PSEUDONYM = 'erased:k3x9';

	/** @var list<string> */
	private array $calls = [];

	/** The deletion asks only how far each table reaches, and leaves the rest to a job. */
	public function testAPassLeavesTheRowsUpToNowToAJob(): void {
		$rows = $this->createMock(Erasure::class);
		$rows->method('bounds')->willReturn(['activity' => 900, 'activity_mq' => 40]);
		$rows->expects($this->never())->method('batch');
		$pending = $this->createMock(Pending::class);
		$pending->expects($this->once())->method('beginActivity')->with('eve', self::PSEUDONYM, ['activity' => 900, 'activity_mq' => 40]);
		$jobs = $this->createMock(IJobList::class);
		$jobs->expects($this->once())->method('add')->with(ActivityErasureJob::class, ['uid' => 'eve']);

		(new ActivityErasure($rows, $pending, $jobs, $this->createMock(LoggerInterface::class)))->leave('eve', self::PSEUDONYM);
	}

	/** Where the Activity app was never installed, or holds no row, there is nothing to leave. */
	public function testWithNoRowsNothingIsLeft(): void {
		$rows = $this->createMock(Erasure::class);
		$rows->method('bounds')->willReturn(['activity' => 0]);
		$pending = $this->createMock(Pending::class);
		$pending->expects($this->never())->method('beginActivity');
		$jobs = $this->createMock(IJobList::class);
		$jobs->expects($this->never())->method('add');

		(new ActivityErasure($rows, $pending, $jobs, $this->createMock(LoggerInterface::class)))->leave('eve', self::PSEUDONYM);
	}

	/** Each batch moves the cursor in the mark, up to the bound; the mark ends when both tables reach it. */
	public function testTheBatchesRunUpToTheBoundAndKeepTheCursor(): void {
		$rows = $this->rows([500 => 1200, 1200 => 1500, 0 => 30]);
		$pending = $this->pending([self::mark('m1', ['activity' => 1500, 'activity_mq' => 30], ['activity' => 500])]);

		$this->service($rows, $pending)->run('eve');

		$this->assertSame([
			'batch activity eve erased:k3x9 500 1500',
			'advance m1 activity 1200',
			'batch activity eve erased:k3x9 1200 1500',
			'advance m1 activity 1500',
			'batch activity_mq eve erased:k3x9 0 30',
			'advance m1 activity_mq 30',
			'end m1',
		], $this->calls);
	}

	/** A run that was killed resumes where its cursor stands; a table already at its bound is not read again. */
	public function testAKilledRunResumesFromItsCursor(): void {
		$rows = $this->rows([700 => 900]);
		$pending = $this->pending([self::mark('m1', ['activity' => 900, 'activity_mq' => 30], ['activity' => 700, 'activity_mq' => 30])]);

		$this->service($rows, $pending)->run('eve');

		$this->assertSame(['batch activity eve erased:k3x9 700 900', 'advance m1 activity 900', 'end m1'], $this->calls);
	}

	/**
	 * The marks of a uid run in the order their bounds were taken, and the first that fails stops
	 * the rest: a later pass's pseudonym must not take the rows of an earlier one.
	 */
	public function testAFailingMarkHoldsTheLaterOnesBack(): void {
		$rows = $this->createMock(Erasure::class);
		$failure = new \RuntimeException('the activity table is locked');
		$rows->method('batch')->willThrowException($failure);
		$pending = $this->pending([self::mark('m1', ['activity' => 900]), self::mark('m2', ['activity' => 950])]);
		$pending->method('failed')->willReturnCallback(function (string $key): int {
			$this->calls[] = 'failed ' . $key;

			return 1;
		});

		try {
			$this->service($rows, $pending)->run('eve');
			$this->fail('the failure was swallowed');
		} catch (\RuntimeException $e) {
			$this->assertSame($failure, $e);
		}

		$this->assertSame(['failed m1'], $this->calls);
	}

	/**
	 * After the last try the hourly retry leaves the mark alone, and the log says once how to run it
	 * by hand. The command runs it still.
	 */
	public function testAfterTheLastTryOnlyTheCommandRunsIt(): void {
		$rows = $this->createMock(Erasure::class);
		$rows->method('batch')->willThrowException(new \RuntimeException('the activity table is locked'));
		$pending = $this->pending([self::mark('m1', ['activity' => 900], [], ActivityErasure::TRIES - 1)]);
		$pending->method('failed')->willReturn(ActivityErasure::TRIES);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('critical')->with($this->stringContains('occ nextfleet:pending --finish'));

		$this->assertCount(1, $this->service($rows, $pending, $logger)->finish());

		$stopped = $this->createMock(Erasure::class);
		$stopped->expects($this->never())->method('batch');
		$pending = $this->pending([self::mark('m1', ['activity' => 900], [], ActivityErasure::TRIES)]);
		$quiet = $this->createMock(LoggerInterface::class);
		$quiet->expects($this->never())->method('critical');
		$this->assertSame([], $this->service($stopped, $pending, $quiet)->finish());

		$byHand = $this->rows([0 => 900]);
		$this->calls = [];
		$this->service($byHand, $this->pending([self::mark('m1', ['activity' => 900], [], ActivityErasure::TRIES)]))->finish(PHP_INT_MAX);
		$this->assertContains('end m1', $this->calls);
	}

	/**
	 * The job queued after a pass leaves a mark that failed to the hourly job, which retries it
	 * once an hour; the mark holds the later ones back meanwhile.
	 */
	public function testTheQueuedRunLeavesAFailedMarkToTheHourlyRetry(): void {
		$rows = $this->createMock(Erasure::class);
		$rows->expects($this->never())->method('batch');
		$pending = $this->pending([self::mark('m1', ['activity' => 900], [], 1), self::mark('m2', ['activity' => 950])]);

		$this->service($rows, $pending)->run('eve');

		$this->assertSame([], $this->calls);
	}

	/** One uid's failure holds no other uid's erasure up. */
	public function testFinishRunsEveryUidAndReportsTheFailures(): void {
		$rows = $this->createMock(Erasure::class);
		$rows->method('batch')->willReturnCallback(function (string $table, string $uid, string $pseudonym, int $after, int $bound): int {
			if ($uid === 'dora') {
				throw new \RuntimeException('deadlock');
			}
			$this->calls[] = 'batch ' . $uid;

			return $bound;
		});
		$pending = $this->pending([self::mark('m1', ['activity' => 9], [], 0, 'dora'), self::mark('m2', ['activity' => 9])]);

		$failed = $this->service($rows, $pending)->finish();

		$this->assertSame(['dora'], array_column($failed, 'id'));
		$this->assertContains('batch eve', $this->calls);
	}

	/**
	 * @param array<int, int> $next the cursor each batch answers, by the cursor it starts from
	 */
	private function rows(array $next): Erasure {
		$rows = $this->createMock(Erasure::class);
		$rows->method('batch')->willReturnCallback(function (string $table, string $uid, string $pseudonym, int $after, int $bound) use ($next): int {
			$this->calls[] = "batch $table $uid $pseudonym $after $bound";

			return $next[$after];
		});

		return $rows;
	}

	/**
	 * @param list<array{key: string, id: string, pseudonym: string, bound: array<string, int>, cursor: array<string, int>, failures: int}> $marks
	 */
	private function pending(array $marks): Pending&MockObject {
		$pending = $this->createMock(Pending::class);
		$pending->method('activity')->willReturnCallback(static fn (?string $uid = null): array => array_values(array_filter($marks, static fn (array $mark): bool => $uid === null || $mark['id'] === $uid)));
		$pending->method('advance')->willReturnCallback(function (string $key, string $table, int $cursor): void {
			$this->calls[] = "advance $key $table $cursor";
		});
		$pending->method('end')->willReturnCallback(function (string ...$keys): void {
			$this->calls[] = 'end ' . implode(' ', $keys);
		});

		return $pending;
	}

	/**
	 * @param array<string, int> $bound
	 * @param array<string, int> $cursor
	 * @return array{key: string, id: string, pseudonym: string, bound: array<string, int>, cursor: array<string, int>, failures: int}
	 */
	private static function mark(string $key, array $bound, array $cursor = [], int $failures = 0, string $uid = 'eve'): array {
		return ['key' => $key, 'id' => $uid, 'pseudonym' => self::PSEUDONYM, 'bound' => $bound, 'cursor' => $cursor, 'failures' => $failures];
	}

	private function service(Erasure $rows, Pending $pending, ?LoggerInterface $logger = null): ActivityErasure {
		return new ActivityErasure($rows, $pending, $this->createMock(IJobList::class), $logger ?? $this->createMock(LoggerInterface::class));
	}
}
