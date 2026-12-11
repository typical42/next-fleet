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
 * @template-extends BaseMapper<Audit>
 */
class AuditMapper extends BaseMapper {
	public function __construct(IDBConnection $db, ITimeFactory $time, ISecureRandom $random) {
		parent::__construct($db, $time, $random, 'fleet_audit', Audit::class);
	}

	/**
	 * The trail is append-only (docs/architecture.md#logbook-mode), so the three writes the base
	 * mapper offers every other table are shut here. A row that can be corrected afterwards
	 * records nothing an auditor can use.
	 *
	 * @param Audit $entity
	 * @return Audit
	 */
	public function updateChecked(BaseEntity $entity, int $expectedUpdatedAt): BaseEntity {
		throw new \BadMethodCallException(static::class . '::updateChecked() would edit the audit trail');
	}

	/**
	 * @param Audit $entity
	 * @return Audit
	 */
	public function softDelete(BaseEntity $entity, int $expectedUpdatedAt): BaseEntity {
		throw new \BadMethodCallException(static::class . '::softDelete() would hide an audit row');
	}

	/**
	 * @param Audit $entity
	 * @return Audit
	 */
	public function restoreChecked(BaseEntity $entity, int $expectedUpdatedAt): BaseEntity {
		throw new \BadMethodCallException(static::class . '::restoreChecked() undoes a delete nothing may do');
	}

	/**
	 * A transfer's diff names the owners it moved the vehicle between, so the uid goes there
	 * too. Rewriting a row of an append-only trail is what an erasure is; nothing else does it.
	 */
	public function pseudonymise(#[\SensitiveParameter] string $uid, #[\SensitiveParameter] string $pseudonym): int {
		$changed = parent::pseudonymise($uid, $pseudonym);

		$transfers = $this->transfersNaming($uid);
		foreach ($transfers as $row) {
			$diff = $row->getDiffJson();
			/** @var list<mixed> $owners transfersNaming() saw the list */
			$owners = $diff['fields']['user_id'];
			$diff['fields']['user_id'] = array_map(static fn (mixed $owner): mixed => $owner === $uid ? $pseudonym : $owner, $owners);
			$update = $this->db->getQueryBuilder();
			$update->update($this->tableName)
				->set('diff_json', $update->createNamedParameter($diff, IQueryBuilder::PARAM_JSON))
				->where($update->expr()->eq('id', $update->createNamedParameter((int)$row->getId(), IQueryBuilder::PARAM_INT)));
			$update->executeStatement();
		}

		return $changed + count($transfers);
	}

	/**
	 * A transfer that moved a vehicle to or from the account as well: its diff names the owners
	 * it moved the vehicle between. That reads every transfer row, which an admin writes rarely.
	 */
	public function names(#[\SensitiveParameter] string $uid): bool {
		return parent::names($uid) || $this->transfersNaming($uid) !== [];
	}

	/**
	 * A transfer that moved a vehicle to or from the account as well: its diff names the owners
	 * it moved the vehicle between.
	 *
	 * @return list<Audit>
	 */
	public function findNaming(string $uid): array {
		$rows = [...parent::findNaming($uid), ...$this->transfersNaming($uid)];
		usort($rows, static fn (Audit $a, Audit $b): int => $a->getId() <=> $b->getId());

		return $rows;
	}

	/**
	 * @return list<Audit>
	 */
	private function transfersNaming(string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->tableName)
			->where($qb->expr()->eq('entity', $qb->createNamedParameter(Audit::VEHICLE)))
			->andWhere($qb->expr()->eq('created_by', $qb->createNamedParameter(Audit::TRANSFERRED_BY)));

		return array_values(array_filter($this->findEntities($qb), static function (Audit $row) use ($uid): bool {
			$owners = $row->getDiffJson()['fields']['user_id'] ?? null;

			return is_array($owners) && in_array($uid, $owners, true);
		}));
	}

	/**
	 * The trail of one row, oldest first. `id` alone orders it: the rows are only ever inserted,
	 * so the key is the order they were written in, and two changes in the same second still
	 * come back the way they happened.
	 *
	 * `deleted_at` is not filtered: nothing may set it, and the column is there only because every
	 * table has it.
	 *
	 * @return list<Audit>
	 */
	public function findForEntity(string $entity, int $entityId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->tableName)
			->where($qb->expr()->eq('entity', $qb->createNamedParameter($entity)))
			->andWhere($qb->expr()->eq('entity_id', $qb->createNamedParameter($entityId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');

		return $this->findEntities($qb);
	}

	/**
	 * One vehicle's whole trail, its own rows and those of its trips and other rows, oldest first
	 * by findForEntity()'s rule (`occ nextfleet:audit`). No row is hard-deleted, so the joins find
	 * every one; a voided trip's rows are in it.
	 *
	 * @param int $since only rows written at or after this instant
	 * @return list<Audit>
	 */
	public function findForVehicle(int $vehicleId, int $since = 0): array {
		// One query per table, not one OR across joins: each has its index, the OR would scan.
		$own = $this->db->getQueryBuilder();
		$own->select('*')
			->from($this->tableName)
			->where($own->expr()->eq('entity', $own->createNamedParameter(Audit::VEHICLE)))
			->andWhere($own->expr()->eq('entity_id', $own->createNamedParameter($vehicleId, IQueryBuilder::PARAM_INT)))
			->andWhere($own->expr()->gte('created_at', $own->createNamedParameter($since, IQueryBuilder::PARAM_INT)));
		$rows = $this->findEntities($own);

		foreach (MeasuredRows::TABLES as $table => $entity) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('a.*')
				->from($table, 't')
				->innerJoin('t', $this->tableName, 'a', $qb->expr()->andX(
					$qb->expr()->eq('a.entity', $qb->createNamedParameter($entity)),
					$qb->expr()->eq('a.entity_id', 't.id'),
				))
				->where($qb->expr()->eq('t.vehicle_id', $qb->createNamedParameter($vehicleId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->gte('a.created_at', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)));
			array_push($rows, ...$this->findEntities($qb));
		}

		usort($rows, static fn (Audit $a, Audit $b): int => $a->getId() <=> $b->getId());

		return $rows;
	}

	/**
	 * The vehicle a row is on, and who wrote the row it is about (null for a vehicle). Only a
	 * vehicle's own row keys it by the vehicle; every other kind keys the row it is about, as
	 * findForVehicle() joins it. Null for a row of a kind no table holds, or one whose row is gone.
	 *
	 * @return array{vehicle_id: int, created_by: ?string}|null
	 */
	public function aboutOf(Audit $row): ?array {
		if ($row->getEntity() === Audit::VEHICLE) {
			return ['vehicle_id' => $row->getEntityId(), 'created_by' => null];
		}
		$table = array_search($row->getEntity(), MeasuredRows::TABLES, true);
		if ($table === false) {
			return null;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('vehicle_id', 'created_by')
			->from($table)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($row->getEntityId(), IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		/** @var array{vehicle_id: int|string, created_by: ?string}|false $about */
		$about = $result->fetch();
		$result->closeCursor();

		return $about === false ? null : ['vehicle_id' => (int)$about['vehicle_id'], 'created_by' => $about['created_by']];
	}

	/**
	 * Up to `$limit` rows one author wrote after the row `$id`, on anything but a vehicle, oldest
	 * first. A unit change writes its vehicle's row first and each converted row's after it, in one
	 * transaction, so its undo finds them in the first pages here (Service\Units\UnitChange).
	 *
	 * @return list<Audit>
	 */
	public function findAfter(int $id, string $createdBy, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->tableName)
			->where($qb->expr()->gt('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('created_by', $qb->createNamedParameter($createdBy)))
			->andWhere($qb->expr()->neq('entity', $qb->createNamedParameter(Audit::VEHICLE)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);

		return $this->findEntities($qb);
	}

	/**
	 * Each vehicle's newest unit change, an undo included: its vehicle's row of the change
	 * (Service\Units\UnitChange), by vehicle id. A vehicle never changed is left out.
	 *
	 * Every row of the vehicles' own is read, with only the columns that decide: they are few (an
	 * edit of a fact, a logbook switch, a transfer, a unit change), and PostgreSQL stores
	 * `diff_json` as `json`, which takes no LIKE.
	 *
	 * @param list<int> $vehicleIds
	 * @return array<int, Audit>
	 */
	public function lastUnitChanges(array $vehicleIds): array {
		$last = [];
		foreach (InList::chunks($vehicleIds) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'entity_id', 'diff_json', 'created_by')
				->from($this->tableName)
				->where($qb->expr()->eq('entity', $qb->createNamedParameter(Audit::VEHICLE)))
				->andWhere(InList::in($qb, 'entity_id', $chunk, IQueryBuilder::PARAM_INT_ARRAY));
			foreach ($this->findEntities($qb) as $row) {
				$vehicleId = $row->getEntityId();
				$known = $last[$vehicleId] ?? null;
				if (($row->getDiffJson()['change'] ?? null) === Audit::UNIT_CHANGE && ($known === null || (int)$row->getId() > (int)$known->getId())) {
					$last[$vehicleId] = $row;
				}
			}
		}

		return $last;
	}

	/**
	 * The trails of many rows of one table, each oldest first, so a year's export asks once per
	 * InList chunk of trips rather than once per trip.
	 *
	 * @param list<int> $entityIds
	 * @return list<Audit>
	 */
	public function findForEntities(string $entity, array $entityIds): array {
		$rows = [];
		foreach (InList::chunks($entityIds) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->tableName)
				->where($qb->expr()->eq('entity', $qb->createNamedParameter($entity)))
				->andWhere(InList::in($qb, 'entity_id', $chunk, IQueryBuilder::PARAM_INT_ARRAY))
				->orderBy('id', 'ASC');
			array_push($rows, ...$this->findEntities($qb));
		}

		return $rows;
	}
}
