<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Activity;

use OCA\NextFleet\Activity\Erasure;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;

/**
 * The erasure's part in the Activity app's tables; tests/Integration/ErasureActivityTest.php
 * proves what it writes.
 */
class ErasureTest extends TestCase {
	/** An instance that never had the Activity app installed has no tables to sweep. */
	public function testWithoutTheActivityTablesNothingIsAsked(): void {
		$db = $this->createMock(IDBConnection::class);
		$asked = [];
		$db->method('tableExists')->willReturnCallback(static function (string $table) use (&$asked): bool {
			$asked[] = $table;

			return false;
		});
		$db->expects($this->never())->method('getQueryBuilder');

		$erasure = new Erasure($db);

		$this->assertSame([], $erasure->bounds());
		$this->assertSame(900, $erasure->batch('activity', 'dora', 'erased:k3x9', 0, 900));
		$this->assertSame(['activity', 'activity_mq', 'activity'], $asked);
	}

	/**
	 * A full batch reads the rows after the cursor up to the bound, and answers the last id it read;
	 * a short one is the last, and answers the bound. Each batch commits on its own.
	 */
	public function testABatchReadsBetweenTheCursorAndTheBound(): void {
		[$db, $asked] = $this->database(range(501, 1000));
		$this->assertSame(1000, (new Erasure($db))->batch('activity', 'dora', 'erased:k3x9', 500, 5000));
		$this->assertContains('activity_id > 500', $asked->conditions);
		$this->assertContains('activity_id <= 5000', $asked->conditions);
		$this->assertSame([Erasure::BATCH], $asked->limits);
		$this->assertSame(['begin', 'commit'], $asked->transaction);

		[$db] = $this->database([1001, 1002, 1003]);
		$this->assertSame(5000, (new Erasure($db))->batch('activity', 'dora', 'erased:k3x9', 1000, 5000));
	}

	/**
	 * A database whose query builder answers the rows given, none of which names the account, and
	 * notes what the batch asked.
	 *
	 * @param list<int> $ids
	 * @return array{IDBConnection, \stdClass}
	 */
	private function database(array $ids): array {
		$asked = new \stdClass();
		$asked->conditions = [];
		$asked->limits = [];
		$asked->transaction = [];
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('gt')->willReturnCallback(static function (string $column, string $value) use ($asked): string {
			return $asked->conditions[] = "$column > $value";
		});
		$expr->method('lte')->willReturnCallback(static function (string $column, string $value) use ($asked): string {
			return $asked->conditions[] = "$column <= $value";
		});
		$result = $this->createMock(IResult::class);
		$result->method('fetchAll')->willReturn(array_map(static fn (int $id): array => ['activity_id' => $id, 'affecteduser' => 'anna', 'user' => 'anna', 'subjectparams' => '{"actor":"anna"}'], $ids));
		$qb = $this->createMock(IQueryBuilder::class);
		foreach (['select', 'from', 'where', 'andWhere', 'orderBy', 'update', 'delete', 'set'] as $method) {
			$qb->method($method)->willReturnSelf();
		}
		$qb->method('setMaxResults')->willReturnCallback(static function (int $limit) use ($asked, $qb): IQueryBuilder {
			$asked->limits[] = $limit;

			return $qb;
		});
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturnCallback(static fn (mixed $value): string => (string)(is_scalar($value) ? $value : ''));
		$qb->method('executeQuery')->willReturn($result);
		$qb->expects($this->never())->method('executeStatement');
		$db = $this->createMock(IDBConnection::class);
		$db->method('tableExists')->willReturn(true);
		$db->method('getQueryBuilder')->willReturn($qb);
		$db->method('escapeLikeParameter')->willReturnArgument(0);
		$db->method('beginTransaction')->willReturnCallback(static function () use ($asked): void {
			$asked->transaction[] = 'begin';
		});
		$db->method('commit')->willReturnCallback(static function () use ($asked): void {
			$asked->transaction[] = 'commit';
		});

		return [$db, $asked];
	}

	/**
	 * Nextcloud logs a failure with the arguments of each call that led to it, and the log
	 * outlives the pending mark: neither the uid nor its pseudonym may stand in it.
	 */
	#[RequiresPhp('>= 8.2')]
	public function testAFailureCarriesNeitherTheUidNorThePseudonym(): void {
		$ignored = ini_set('zend.exception_ignore_args', '0');
		$db = $this->createMock(IDBConnection::class);
		$db->method('tableExists')->willReturn(true);
		// Thrown inside the call, so the trace runs through batch().
		$db->method('getQueryBuilder')->willReturnCallback(static fn () => throw new \RuntimeException('the activity table is locked'));

		try {
			(new Erasure($db))->batch('activity', 'dora', 'erased:k3x9', 0, 900);
			$this->fail('the failure was swallowed');
		} catch (\RuntimeException $e) {
			$arguments = [];
			foreach ($e->getTrace() as $frame) {
				array_push($arguments, ...($frame['args'] ?? []));
			}
		} finally {
			ini_set('zend.exception_ignore_args', (string)$ignored);
		}

		$this->assertContains('activity', $arguments, 'the trace holds no arguments at all');
		$this->assertNotContains('dora', $arguments);
		$this->assertNotContains('erased:k3x9', $arguments);
	}
}
