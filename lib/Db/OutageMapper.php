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
 * @template-extends BaseMapper<Outage>
 */
class OutageMapper extends BaseMapper {
	public function __construct(IDBConnection $db, ITimeFactory $time, ISecureRandom $random) {
		parent::__construct($db, $time, $random, 'fleet_outages', Outage::class);
	}

	/** Who ended it as well as who set it. */
	protected function accountColumns(): array {
		return ['created_by', 'ended_by'];
	}

	/**
	 * One vehicle's live outages, the newest first.
	 *
	 * @return list<Outage>
	 */
	public function findOf(int $vehicleId): array {
		return $this->findEntities($this->live([$vehicleId]));
	}

	/**
	 * The open outage of each of these vehicles, in one query; a vehicle without one is left out.
	 *
	 * @param list<int> $vehicleIds
	 * @return array<int, Outage> by vehicle id
	 */
	public function findOpenAmong(array $vehicleIds): array {
		if ($vehicleIds === []) {
			return [];
		}
		$qb = $this->live($vehicleIds);
		$qb->andWhere($qb->expr()->isNull('ended_at'));

		$open = [];
		foreach ($this->findEntities($qb) as $outage) {
			$open[$outage->getVehicleId()] = $outage;
		}

		return $open;
	}

	/**
	 * A live outage of the vehicle that covers part of `[from, to)`, open-ended without a `to`. Two
	 * that share a moment, end to start, do not overlap. The caller holds the vehicle, or two writes
	 * at once could both find the span free.
	 *
	 * @param int|null $exceptId the outage being changed, which cannot collide with itself
	 */
	public function findOverlapping(int $vehicleId, int $from, ?int $to, ?int $exceptId = null): ?Outage {
		$qb = $this->live([$vehicleId]);
		$expr = $qb->expr();
		$qb->andWhere($expr->orX(
			$expr->isNull('ended_at'),
			$expr->gt('ended_at', $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)),
		));
		if ($to !== null) {
			$qb->andWhere($expr->lt('started_at', $qb->createNamedParameter($to, IQueryBuilder::PARAM_INT)));
		}
		if ($exceptId !== null) {
			$qb->andWhere($expr->neq('id', $qb->createNamedParameter($exceptId, IQueryBuilder::PARAM_INT)));
		}
		$qb->setMaxResults(1);

		return $this->findEntities($qb)[0] ?? null;
	}

	/**
	 * Stores whom it told, alone. `updated_at` stays: `told` is no field a client edits, so a sheet
	 * open on the outage still saves. The caller holds the vehicle.
	 */
	public function keepTold(Outage $outage): void {
		$this->writeOnly($outage, ['told'])->executeStatement();
	}

	/** @param non-empty-list<int> $vehicleIds */
	private function live(array $vehicleIds): IQueryBuilder {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->tableName)
			->where(InList::in($qb, 'vehicle_id', $vehicleIds, IQueryBuilder::PARAM_INT_ARRAY))
			->andWhere($qb->expr()->isNull('deleted_at'))
			->orderBy('started_at', 'DESC')
			->addOrderBy('id', 'DESC');

		return $qb;
	}
}
