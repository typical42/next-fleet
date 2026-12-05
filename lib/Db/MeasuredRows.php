<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Db;

use OCA\NextFleet\Exception\StaleUpdateException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * The columns of a vehicle's rows that hold a value in one of its units, read and written as plain
 * numbers for the unit change (Service\UnitChange). Rows in any state: an undo of a delete brings a
 * row back in the unit it was written in, so a deleted row converts with the live ones.
 *
 * @psalm-type Measured = array{id: int, uuid: string, updated_at: int, deleted: bool, values: array<string, ?int>, row: array<string, mixed>}
 */
class MeasuredRows {
	/**
	 * Every table whose rows a vehicle gains as it is used, each with the word its audit rows carry
	 * (Audit::$entity).
	 */
	public const TABLES = [
		'fleet_odo_readings' => Audit::READING,
		'fleet_trips' => Audit::TRIP,
		'fleet_energy' => Audit::ENERGY,
		'fleet_maintenance' => Audit::MAINTENANCE,
		'fleet_expenses' => Audit::EXPENSE,
		'fleet_reminders' => Audit::REMINDER,
		'fleet_bookings' => Audit::BOOKING,
	];

	public function __construct(
		private IDBConnection $db,
		private ITimeFactory $time,
	) {
	}

	/**
	 * One vehicle's rows that hold at least one of `$columns`, by id.
	 *
	 * @param key-of<self::TABLES> $table
	 * @param non-empty-list<string> $columns
	 * @param array<string, non-empty-list<string>> $among a column the row's value must be one of
	 * @param list<string> $extra further columns the caller reads, which go into `row`
	 * @return list<Measured>
	 * @throws \OCP\DB\Exception
	 */
	public function find(string $table, int $vehicleId, array $columns, array $among = [], array $extra = []): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'uuid', 'updated_at', 'deleted_at', ...$columns, ...$extra)
			->from($table)
			->where($qb->expr()->eq('vehicle_id', $qb->createNamedParameter($vehicleId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(...array_map(static fn (string $column) => $qb->expr()->isNotNull($column), $columns)))
			->orderBy('id');
		foreach ($among as $column => $values) {
			$qb->andWhere(InList::in($qb, $column, $values, IQueryBuilder::PARAM_STR_ARRAY));
		}

		return $this->measured($qb, $columns);
	}

	/**
	 * One vehicle's Readings on its main counter, by id. The hour counter's are in hours whatever
	 * the main unit is, so they never convert.
	 *
	 * @param list<string> $extra as find() takes it
	 * @return list<Measured>
	 * @throws \OCP\DB\Exception
	 */
	public function findMainReadings(int $vehicleId, array $extra = []): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'uuid', 'updated_at', 'deleted_at', 'value', ...$extra)
			->from('fleet_odo_readings')
			->where($qb->expr()->eq('vehicle_id', $qb->createNamedParameter($vehicleId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('counter'),
				$qb->expr()->eq('counter', $qb->createNamedParameter(OdoReading::MAIN)),
			))
			->orderBy('id');

		return $this->measured($qb, ['value']);
	}

	/**
	 * @param non-empty-list<string> $columns
	 * @return list<Measured>
	 * @throws \OCP\DB\Exception
	 */
	private function measured(IQueryBuilder $qb, array $columns): array {
		$rows = [];
		$result = $qb->executeQuery();
		try {
			while (($row = $result->fetch()) !== false) {
				$values = [];
				foreach ($columns as $column) {
					$values[$column] = $row[$column] === null ? null : (int)$row[$column];
				}
				$rows[] = [
					'id' => (int)$row['id'],
					'uuid' => (string)$row['uuid'],
					'updated_at' => (int)$row['updated_at'],
					'deleted' => $row['deleted_at'] !== null,
					'values' => $values,
					'row' => $row,
				];
			}
		} finally {
			$result->closeCursor();
		}

		return $rows;
	}

	/**
	 * Writes the values to the row the caller read, checked against its token like every write
	 * (docs/architecture.md#concurrency). A live row's token moves, so a sync sends the new numbers.
	 * A deleted row keeps it: its undo must still match the token its delete answered with, and
	 * brings the new numbers back with a token of its own.
	 *
	 * @param key-of<self::TABLES> $table
	 * @param non-empty-array<string, ?int> $values
	 * @return int the token the row carries now
	 * @throws StaleUpdateException if the row is not as it was read
	 * @throws \OCP\DB\Exception
	 */
	public function rewrite(string $table, int $id, array $values, int $expectedUpdatedAt, bool $deleted): int {
		$token = $deleted ? $expectedUpdatedAt : max($this->time->getTime(), $expectedUpdatedAt + 1);
		$qb = $this->db->getQueryBuilder();
		$qb->update($table);
		foreach ($values as $column => $value) {
			$qb->set($column, $qb->createNamedParameter($value, $value === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT));
		}
		$qb->set('updated_at', $qb->createNamedParameter($token, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('updated_at', $qb->createNamedParameter($expectedUpdatedAt, IQueryBuilder::PARAM_INT)))
			->andWhere($deleted ? $qb->expr()->isNotNull('deleted_at') : $qb->expr()->isNull('deleted_at'));
		if ($qb->executeStatement() === 0) {
			throw new StaleUpdateException($table . ' row ' . $id . ' has changed since it was read');
		}

		return $token;
	}

	/**
	 * The token each of these rows carries now and whether it is deleted, by id.
	 *
	 * @param key-of<self::TABLES> $table
	 * @param list<int> $ids
	 * @return array<int, array{updated_at: int, deleted: bool}>
	 * @throws \OCP\DB\Exception
	 */
	public function states(string $table, array $ids): array {
		$states = [];
		foreach (InList::chunks($ids) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'updated_at', 'deleted_at')
				->from($table)
				->where(InList::in($qb, 'id', $chunk, IQueryBuilder::PARAM_INT_ARRAY));
			$result = $qb->executeQuery();
			while (($row = $result->fetch()) !== false) {
				$states[(int)$row['id']] = ['updated_at' => (int)$row['updated_at'], 'deleted' => $row['deleted_at'] !== null];
			}
			$result->closeCursor();
		}

		return $states;
	}

	/**
	 * The uuids of these rows of one vehicle, by id; a row of another vehicle is left out.
	 *
	 * @param key-of<self::TABLES> $table
	 * @param list<int> $ids
	 * @return array<int, string>
	 * @throws \OCP\DB\Exception
	 */
	public function uuids(string $table, int $vehicleId, array $ids): array {
		$uuids = [];
		foreach (InList::chunks($ids) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'uuid')
				->from($table)
				->where(InList::in($qb, 'id', $chunk, IQueryBuilder::PARAM_INT_ARRAY))
				->andWhere($qb->expr()->eq('vehicle_id', $qb->createNamedParameter($vehicleId, IQueryBuilder::PARAM_INT)));
			$result = $qb->executeQuery();
			while (($row = $result->fetch()) !== false) {
				$uuids[(int)$row['id']] = (string)$row['uuid'];
			}
			$result->closeCursor();
		}

		return $uuids;
	}

	/**
	 * The highest id in each of the vehicle's tables. A row past it was added after this was read.
	 *
	 * @return array<string, int>
	 * @throws \OCP\DB\Exception
	 */
	public function mark(int $vehicleId): array {
		$ids = [];
		foreach (array_keys(self::TABLES) as $table) {
			$qb = $this->db->getQueryBuilder();
			$qb->select($qb->func()->max('id'))
				->from($table)
				->where($qb->expr()->eq('vehicle_id', $qb->createNamedParameter($vehicleId, IQueryBuilder::PARAM_INT)));
			$result = $qb->executeQuery();
			$newest = $result->fetchOne();
			$result->closeCursor();
			$ids[$table] = $newest === null || $newest === false ? 0 : (int)$newest;
		}

		return $ids;
	}
}
