<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Db;

use OCA\NextFleet\Db\ReminderRecipient;
use OCA\NextFleet\Db\ReminderRecipientMapper;
use OCA\NextFleet\Exception\StaleUpdateException;
use OCA\NextFleet\Tests\Unit\Db\Fixture\Thing;
use OCA\NextFleet\Tests\Unit\Db\Fixture\ThingMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\TestCase;

/**
 * The mapper is exercised against a recording query builder rather than a database: what it
 * writes, what it demands of the row it writes to, and what it does when the row refuses.
 */
class BaseMapperTest extends TestCase {
	private const NOW = 1750000000;
	/** RFC 4122, version 4. */
	private const UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

	/** Column => the placeholder the mapper bound to it. */
	private array $written = [];
	/** Placeholder => the value behind it. */
	private array $bound = [];
	/** The WHERE predicates, in the order they were added. */
	private array $predicates = [];
	/** The ORDER BY columns. */
	private array $order = [];
	/** What the database reports back from the statement. */
	private int $affectedRows = 1;
	/** What a query finds. */
	private array $rows = [];
	/** SQL the mapper ran on the connection itself. */
	private array $queries = [];
	/** What an Oracle sequence hands out next. */
	private const NEXTVAL = 42;

	/** The row as the database would see it: each written column with its bound value. */
	private function row(): array {
		return array_map(fn (string $placeholder) => $this->bound[$placeholder], $this->written);
	}

	/** The WHERE predicates with bound values substituted: the row the statement demands. */
	private function conditions(): array {
		$values = array_map(static fn ($value) => (string)$value, $this->bound);

		return array_map(static fn (string $predicate) => strtr($predicate, $values), $this->predicates);
	}

	/** An entity as a find() would hand it over: clean, with the row's own updated_at. */
	private function stored(int $updatedAt): Thing {
		return Thing::fromRow([
			'id' => 7,
			'uuid' => '0195e2f1-0000-4000-8000-000000000001',
			'label' => 'a trailer',
			'created_at' => $updatedAt,
			'updated_at' => $updatedAt,
		]);
	}

	/** The same entity after a soft delete: stamped, and carrying the token the delete left. */
	private function deleted(int $updatedAt): Thing {
		$thing = $this->stored($updatedAt);
		$thing->setDeletedAt($updatedAt);
		$thing->resetUpdatedFields();

		return $thing;
	}

	private function mapper(int $now = self::NOW, string $hex = 'ffffffffffffffffffffffffffffffff', string $provider = IDBConnection::PLATFORM_MYSQL): ThingMapper {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn($now);

		$random = $this->createMock(ISecureRandom::class);
		$random->method('generate')->willReturn($hex);

		return new ThingMapper($this->connection($provider), $time, $random);
	}

	/** A real table whose name is long, against the same recording connection. */
	private function recipientMapper(string $provider): ReminderRecipientMapper {
		$random = $this->createMock(ISecureRandom::class);
		$random->method('generate')->willReturn('ffffffffffffffffffffffffffffffff');

		return new ReminderRecipientMapper($this->connection($provider), $this->createMock(ITimeFactory::class), $random);
	}

	private function connection(string $provider): IDBConnection {
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturn($this->queryBuilder());
		$db->method('getDatabaseProvider')->willReturn($provider);
		$db->method('executeQuery')->willReturnCallback(function (string $sql) {
			// Core swaps the prefix into the statement, literals too.
			$sql = str_replace('*PREFIX*', 'oc_', $sql);
			$this->queries[] = $sql;
			$result = $this->createMock(IResult::class);
			$result->method('fetchOne')->willReturn($sql === "SELECT 'oc_' FROM DUAL" ? 'oc_' : self::NEXTVAL);
			return $result;
		});

		return $db;
	}

	private function queryBuilder(): IQueryBuilder {
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturnCallback(fn ($x, $y) => "$x = $y");
		$expr->method('isNull')->willReturnCallback(fn ($x) => "$x IS NULL");
		$expr->method('isNotNull')->willReturnCallback(fn ($x) => "$x IS NOT NULL");

		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('expr')->willReturn($expr);
		foreach (['insert', 'update', 'select', 'from'] as $method) {
			$qb->method($method)->willReturnSelf();
		}
		// A soft delete that reached DELETE would pass every other assertion here.
		$qb->expects($this->never())->method('delete');
		$qb->method('createNamedParameter')->willReturnCallback(function ($value) {
			$placeholder = ':p' . count($this->bound);
			$this->bound[$placeholder] = $value;
			return $placeholder;
		});
		$qb->method('setValue')->willReturnCallback(function (string $column, $placeholder) use ($qb) {
			$this->written[$column] = $placeholder;
			return $qb;
		});
		$qb->method('set')->willReturnCallback(function (string $column, $placeholder) use ($qb) {
			$this->written[$column] = $placeholder;
			return $qb;
		});
		foreach (['where', 'andWhere'] as $method) {
			$qb->method($method)->willReturnCallback(function (...$predicates) use ($qb) {
				array_push($this->predicates, ...$predicates);
				return $qb;
			});
		}
		$qb->method('orderBy')->willReturnCallback(function (string $column) use ($qb) {
			$this->order[] = $column;
			return $qb;
		});
		$qb->method('executeStatement')->willReturnCallback(fn () => $this->affectedRows);

		$rows = $this->rows;
		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturnCallback(static function () use (&$rows) {
			return array_shift($rows) ?? false;
		});
		$qb->method('executeQuery')->willReturn($result);

		return $qb;
	}

	/**
	 * A row gets an identity and the server's own dating. A created_at that arrived with the
	 * entity does not survive: the timestamp is the server's, never the client's.
	 */
	public function testInsertStampsIdentityAndTheServersClock(): void {
		$thing = new Thing();
		$thing->setLabel('a trailer');
		$thing->setCreatedBy('alice');
		$thing->setCreatedAt(1);

		$this->mapper()->insert($thing);

		$this->assertMatchesRegularExpression(self::UUID_V4, $thing->getUuid());
		$this->assertSame(self::NOW, $thing->getCreatedAt());
		$this->assertSame(self::NOW, $thing->getUpdatedAt());
		$this->assertSame([
			'label' => 'a trailer',
			'created_by' => 'alice',
			'created_at' => self::NOW,
			'uuid' => $thing->getUuid(),
			'updated_at' => self::NOW,
			'deleted_at' => null,
		], $this->row());
	}

	/**
	 * An identity the row already carries is kept: an import brings its own, and offline sync
	 * will. Whether a request may carry one is the controller's business.
	 */
	public function testInsertKeepsAnIdentityThatCameWithTheRow(): void {
		$thing = new Thing();
		$thing->setCreatedBy('alice');
		$thing->setUuid('0195e2f1-0000-4000-8000-000000000001');

		$this->mapper()->insert($thing);

		$this->assertSame('0195e2f1-0000-4000-8000-000000000001', $thing->getUuid());
	}

	/**
	 * QBMapper leaves out a column whose setter got the property's starting value, and a NOT NULL
	 * column without a database default then refuses the row. That is the ordinary case:
	 * `read_at_off` is 0 for a reading in UTC, `value` 0 on a counter nobody has driven yet.
	 *
	 * `id` stays out: an explicit NULL auto-increments on MariaDB but is refused on PostgreSQL.
	 */
	public function testInsertWritesEveryColumnAndNotTheIdentity(): void {
		$thing = new Thing();
		$thing->setCreatedBy('alice');

		$this->mapper()->insert($thing);

		$this->assertSame('', $this->row()['label'] ?? null, 'a column left at its default was dropped');
		$this->assertArrayHasKey('deleted_at', $this->row());
		$this->assertArrayNotHasKey('id', $this->row());
	}

	/**
	 * Doctrine names an Oracle table's id sequence after the table, cut to 30 characters; core's
	 * lastInsertId() asks for the uncut name, which does not exist.
	 */
	public function testOnOracleATableWithACutSequenceNameTakesItsIdFromThatSequence(): void {
		$recipient = new ReminderRecipient();
		$recipient->setVehicleId(1);
		$recipient->setUserId('alice');
		$recipient->setCreatedBy('alice');

		$this->recipientMapper(IDBConnection::PLATFORM_ORACLE)->insert($recipient);

		$this->assertSame('SELECT "oc_fleet_reminder_recipien_SEQ".NEXTVAL FROM DUAL', end($this->queries));
		$this->assertSame(self::NEXTVAL, $this->row()['id'] ?? null);
		$this->assertSame(self::NEXTVAL, $recipient->getId());
	}

	/** Where the name fits, and on the other databases, the database picks the id. */
	public function testElsewhereTheDatabasePicksTheId(): void {
		$recipient = new ReminderRecipient();
		$recipient->setVehicleId(1);
		$recipient->setUserId('alice');
		$recipient->setCreatedBy('alice');
		$this->recipientMapper(IDBConnection::PLATFORM_POSTGRES)->insert($recipient);
		$thing = new Thing();
		$thing->setCreatedBy('alice');
		$this->mapper(provider: IDBConnection::PLATFORM_ORACLE)->insert($thing);

		$this->assertSame([], preg_grep('/NEXTVAL/', $this->queries));
		$this->assertArrayNotHasKey('id', $this->row());
	}

	/**
	 * created_by is the one common column the mapper cannot invent - it has no session, and a
	 * row written without it loses the provenance an audit and an erasure both go looking for.
	 */
	public function testInsertDemandsProvenance(): void {
		$thing = new Thing();
		$thing->setLabel('a trailer');

		$this->expectException(\InvalidArgumentException::class);

		$this->mapper()->insert($thing);
	}

	/**
	 * The update is the concurrency check: one statement that writes the changed columns and
	 * a fresh token, and only to the row the client read.
	 */
	public function testUpdateWritesToTheRowTheClientRead(): void {
		$thing = $this->stored(self::NOW - 60);
		$thing->setLabel('a tractor');

		$this->mapper()->updateChecked($thing, self::NOW - 60);

		$this->assertSame(['label' => 'a tractor', 'updated_at' => self::NOW], $this->row());
		$this->assertSame([
			'id = 7',
			'updated_at = ' . (self::NOW - 60),
			'deleted_at IS NULL',
		], $this->conditions());
		$this->assertSame(self::NOW, $thing->getUpdatedAt());
	}

	/**
	 * Nothing matched, so the row has moved on since the client read it - the other tab wins
	 * and this write is refused rather than silently overwriting it.
	 */
	public function testUpdateRefusesAWriteTheRowNoLongerMatches(): void {
		$this->affectedRows = 0;
		$this->rows = [['deleted_at' => null]];
		$thing = $this->stored(self::NOW - 60);
		$thing->setLabel('a tractor');

		$this->expectException(StaleUpdateException::class);

		$this->mapper()->updateChecked($thing, self::NOW - 3600);
	}

	/**
	 * Nothing matched because the row was deleted, or purged, after the client read it: it is
	 * gone, as an edit read after the delete would hear, not changed.
	 *
	 * @dataProvider goneRows
	 */
	public function testUpdateOfARowGoneSinceItWasReadIsNoSuchRow(array $rows): void {
		$this->affectedRows = 0;
		$this->rows = $rows;
		$thing = $this->stored(self::NOW - 60);
		$thing->setLabel('a tractor');

		$this->expectException(DoesNotExistException::class);

		$this->mapper()->updateChecked($thing, self::NOW - 60);
	}

	/** @return array<string, array{list<array<string, mixed>>}> */
	public static function goneRows(): array {
		return ['deleted' => [[['deleted_at' => self::NOW - 30]]], 'purged' => [[]]];
	}

	/**
	 * A delete keeps the 412 when another deleted the row first: the client reads it again and
	 * finds it deleted, as a retried delete does (docs/api.md#retried-deletes).
	 */
	public function testASoftDeleteOfARowDeletedSinceIsStale(): void {
		$this->affectedRows = 0;
		$this->rows = [['deleted_at' => self::NOW - 30]];

		$this->expectException(StaleUpdateException::class);

		$this->mapper()->softDelete($this->stored(self::NOW - 60), self::NOW - 60);
	}

	/**
	 * Two writes inside one second must not leave the same token behind, or the second one
	 * passes the check of a tab that read between them.
	 */
	public function testUpdateAlwaysMovesTheToken(): void {
		$thing = $this->stored(self::NOW);
		$thing->setLabel('a tractor');

		$this->mapper()->updateChecked($thing, self::NOW);

		$this->assertSame(self::NOW + 1, $thing->getUpdatedAt());
	}

	/**
	 * The statement carries the token even when the caller changed nothing and the bump lands
	 * on the value the entity already holds. An UPDATE with an empty SET is a 500 where the
	 * client was owed a 412.
	 */
	public function testUpdateAlwaysWritesTheToken(): void {
		$thing = $this->stored(self::NOW);

		$this->mapper()->updateChecked($thing, self::NOW - 1);

		$this->assertSame(['updated_at' => self::NOW], $this->row());
	}

	/**
	 * An update moves neither the uuid nor created_at/created_by, whatever the entity carries.
	 */
	public function testUpdateLeavesIdentityAndProvenanceAlone(): void {
		$thing = $this->stored(self::NOW - 60);
		$thing->setLabel('a tractor');
		$thing->setUuid('0195e2f1-0000-4000-8000-00000000dead');
		$thing->setCreatedAt(1);
		$thing->setCreatedBy('mallory');

		$this->mapper()->updateChecked($thing, self::NOW - 60);

		$this->assertSame(['label' => 'a tractor', 'updated_at' => self::NOW], $this->row());
	}

	/**
	 * Deleting stamps the row instead of removing it, so a trash and a GDPR erasure have
	 * something to work on - and it takes the same token as any other write.
	 */
	public function testSoftDeleteStampsTheRowAndTakesTheToken(): void {
		$thing = $this->stored(self::NOW - 60);

		$this->mapper()->softDelete($thing, self::NOW - 60);

		$this->assertSame(['deleted_at' => self::NOW, 'updated_at' => self::NOW], $this->row());
		$this->assertSame([
			'id = 7',
			'updated_at = ' . (self::NOW - 60),
			'deleted_at IS NULL',
		], $this->conditions());
	}

	/**
	 * QBMapper's own update writes on `id` alone and never moves the token, and its delete
	 * removes the row - either one silently undoes what this class is for, so both are shut.
	 *
	 * @dataProvider unguardedWrites
	 */
	public function testTheUnguardedInheritedWritesAreRefused(string $method): void {
		$this->expectException(\BadMethodCallException::class);

		$this->mapper()->$method($this->stored(self::NOW - 60));
	}

	public static function unguardedWrites(): array {
		return [['update'], ['delete'], ['insertOrUpdate']];
	}

	/**
	 * Undo is the stamp taken off again, and it demands a row that is actually stamped: a restore
	 * that matched a live row would be an undo of a delete nobody did.
	 */
	public function testRestoreClearsTheStampOnTheRowTheClientRead(): void {
		$thing = $this->deleted(self::NOW - 60);

		$restored = $this->mapper()->restoreChecked($thing, self::NOW - 60);

		$this->assertSame(['deleted_at' => null, 'updated_at' => self::NOW], $this->row());
		$this->assertSame([
			'id = 7',
			'updated_at = ' . (self::NOW - 60),
			'deleted_at IS NOT NULL',
		], $this->conditions());
		$this->assertNull($restored->getDeletedAt());
		$this->assertSame(self::NOW, $restored->getUpdatedAt());
	}

	/**
	 * A restore is a change like any other: a client that asks what changed since its last look
	 * finds it by `updated_at`, and an edit still holding the delete's token is refused.
	 */
	public function testRestoreMovesTheTokenEvenInTheDeletesSecond(): void {
		$thing = $this->deleted(self::NOW);

		$this->mapper()->restoreChecked($thing, self::NOW);

		$this->assertSame(self::NOW + 1, $this->row()['updated_at']);
		$this->assertSame(self::NOW + 1, $thing->getUpdatedAt());
	}

	/**
	 * Nothing matched: either the row moved on since the delete, or it was never deleted. Both
	 * are the same answer to the client - what you read is not what is there.
	 */
	public function testRestoreRefusesATokenTheRowNoLongerMatches(): void {
		$this->affectedRows = 0;

		$this->expectException(StaleUpdateException::class);

		$this->mapper()->restoreChecked($this->deleted(self::NOW - 60), self::NOW - 3600);
	}

	/** @return array<string, array{string}> */
	public static function checkedWrites(): array {
		return ['an update' => ['updateChecked'], 'a restore' => ['restoreChecked']];
	}

	/**
	 * A row never inserted has no id to name in the WHERE: a caller's bug, refused before any SQL.
	 *
	 * @dataProvider checkedWrites
	 */
	public function testACheckedWriteOfARowNeverInsertedIsRefused(string $method): void {
		$this->expectException(\InvalidArgumentException::class);

		try {
			$this->mapper()->$method(new Thing(), self::NOW);
		} finally {
			$this->assertSame([], $this->predicates);
		}
	}

	/** An empty IN () is no SQL on any of the databases. */
	public function testFindingNoUuidsAsksNothing(): void {
		$this->assertSame([], $this->mapper()->findAnyByUuids([]));
		$this->assertSame([], $this->predicates);
	}

	public function testFindByUuidPassesOverDeletedRows(): void {
		$this->rows = [[
			'id' => 7,
			'uuid' => '0195e2f1-0000-4000-8000-000000000001',
			'label' => 'a trailer',
		]];

		$thing = $this->mapper()->findByUuid('0195e2f1-0000-4000-8000-000000000001');

		$this->assertSame('a trailer', $thing->getLabel());
		$this->assertSame([
			'uuid = 0195e2f1-0000-4000-8000-000000000001',
			'deleted_at IS NULL',
		], $this->conditions());
	}

	/**
	 * A restore needs the row findByUuid() passes over, and a live one too: undoing a delete
	 * somebody already undid must say there is nothing to undo, not answer 404.
	 */
	public function testFindAnyByUuidReachesADeletedRow(): void {
		$this->rows = [[
			'id' => 7,
			'uuid' => '0195e2f1-0000-4000-8000-000000000001',
			'label' => 'a trailer',
			'deleted_at' => self::NOW,
		]];

		$thing = $this->mapper()->findAnyByUuid('0195e2f1-0000-4000-8000-000000000001');

		$this->assertSame(self::NOW, $thing->getDeletedAt());
		$this->assertSame(['uuid = 0195e2f1-0000-4000-8000-000000000001'], $this->conditions());
	}

	/** A job or an erasure starts from an id the row's own writes never hand out. */
	public function testFindAnyByIdReachesADeletedRow(): void {
		$this->rows = [['id' => 7, 'uuid' => '0195e2f1-0000-4000-8000-000000000001', 'deleted_at' => self::NOW]];

		$thing = $this->mapper()->findAnyById(7);

		$this->assertSame(self::NOW, $thing->getDeletedAt());
		$this->assertSame(['id = 7'], $this->conditions());
	}

	public function testFindByVehicleListsItsLiveRowsInTheOrderTheyCame(): void {
		$this->rows = [['id' => 3, 'label' => 'first'], ['id' => 9, 'label' => 'second']];

		$things = $this->mapper()->findByVehicle(7);

		$this->assertSame(['first', 'second'], array_map(static fn (Thing $thing): string => $thing->getLabel(), $things));
		$this->assertSame(['vehicle_id = 7', 'deleted_at IS NULL'], $this->conditions());
		$this->assertSame(['id'], $this->order);
	}
}
