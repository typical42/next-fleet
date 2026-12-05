<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Db;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Security\ISecureRandom;

/**
 * @template-extends BaseMapper<Energy>
 */
class EnergyMapper extends BaseMapper {
	public function __construct(IDBConnection $db, ITimeFactory $time, ISecureRandom $random) {
		parent::__construct($db, $time, $random, 'fleet_energy', Energy::class);
	}

	/**
	 * One vehicle's fill-ups that name a station, the latest first - the history the sheet's
	 * station field completes from (docs/ui.md). Bounded: suggestions come from the recent past.
	 *
	 * @return list<Energy>
	 * @throws \OCP\DB\Exception
	 */
	public function findLatestAtStations(int $vehicleId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->tableName)
			->where($qb->expr()->eq('vehicle_id', $qb->createNamedParameter($vehicleId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('deleted_at'))
			->andWhere($qb->expr()->isNotNull('station'))
			->orderBy('filled_at', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults($limit);

		return $this->findEntities($qb);
	}

	/**
	 * Whether one vehicle has a fill-up of a liquid (Energy::LIQUIDS), deleted ones included.
	 *
	 * @throws \OCP\DB\Exception
	 */
	public function hasLiquid(int $vehicleId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->tableName)
			->where($qb->expr()->eq('vehicle_id', $qb->createNamedParameter($vehicleId, IQueryBuilder::PARAM_INT)))
			->andWhere(InList::in($qb, 'energy', Energy::LIQUIDS, IQueryBuilder::PARAM_STR_ARRAY))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		try {
			return $result->fetchOne() !== false;
		} finally {
			$result->closeCursor();
		}
	}

	/**
	 * Whether one vehicle has a fill-up of CNG, deleted ones included.
	 *
	 * @throws \OCP\DB\Exception
	 */
	public function hasGas(int $vehicleId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->tableName)
			->where($qb->expr()->eq('vehicle_id', $qb->createNamedParameter($vehicleId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('energy', $qb->createNamedParameter(Energy::GAS)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		try {
			return $result->fetchOne() !== false;
		} finally {
			$result->closeCursor();
		}
	}

	/** @throws \OCP\DB\Exception */
	public function hasCounted(int $vehicleId): bool {
		return $this->anySet($vehicleId, ['odo']);
	}

	/**
	 * hasLiquid(), hasGas() and hasCounted() for many vehicles: one query each.
	 *
	 * @param list<int> $vehicleIds
	 * @return array{liquid: array<int, true>, gas: array<int, true>, counted: array<int, true>}
	 * @throws \OCP\DB\Exception
	 */
	public function measuredAmong(array $vehicleIds): array {
		return [
			'liquid' => $this->vehiclesWhere($vehicleIds, static fn (IQueryBuilder $qb) => InList::in($qb, 'energy', Energy::LIQUIDS, IQueryBuilder::PARAM_STR_ARRAY)),
			'gas' => $this->vehiclesWhere($vehicleIds, static fn (IQueryBuilder $qb) => $qb->expr()->eq('energy', $qb->createNamedParameter(Energy::GAS))),
			'counted' => $this->anySetAmong($vehicleIds, ['odo']),
		];
	}

	/** @throws \OCP\DB\Exception */
	public function hasMoney(int $vehicleId): bool {
		return $this->anySet($vehicleId, ['unit_price', 'total']);
	}

	/**
	 * Every live fill-up of one vehicle, oldest first - the order a full-to-full segment is read in
	 * (docs/architecture.md#numbers-consumption-cost-emissions). Not bounded: the first fill-up
	 * decides whether the second one closes a segment.
	 *
	 * @return list<Energy>
	 * @throws \OCP\DB\Exception
	 */
	public function findAllForVehicle(int $vehicleId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->tableName)
			->where($qb->expr()->eq('vehicle_id', $qb->createNamedParameter($vehicleId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('deleted_at'))
			->orderBy('filled_at', 'ASC')
			->addOrderBy('id', 'ASC');

		return $this->findEntities($qb);
	}

	/**
	 * @return list<Energy>
	 * @throws \OCP\DB\Exception
	 */
	public function findBetween(int $vehicleId, int $from, int $to): array {
		return $this->findEntities($this->between('filled_at', $vehicleId, $from, $to));
	}

	/**
	 * @param list<int> $vehicleIds
	 * @throws \OCP\DB\Exception
	 */
	public function firstAmong(array $vehicleIds): ?int {
		return $this->earliest('filled_at', $vehicleIds);
	}

	/**
	 * One page of the timeline's fill-ups, newest first (docs/architecture.md#the-timeline).
	 *
	 * @return list<Energy>
	 * @throws \OCP\DB\Exception
	 */
	public function findBefore(int $vehicleId, int $at, int $id, int $limit): array {
		return $this->findEntities($this->pageBefore('filled_at', $vehicleId, $at, $id, $limit));
	}
}
