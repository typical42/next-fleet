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
 * @template-extends BaseMapper<Reminder>
 */
class ReminderMapper extends BaseMapper {
	/** What a maintenance record's close or its take-back moves on a reminder. */
	public const COURSE = ['dueDate', 'dueOdo', 'occurrence', 'snoozedUntil', 'snoozedOff', 'state'];
	/** The columns that hold a value on the counter. */
	private const COUNTED = ['due_odo', 'lead_odo', 'recur_odo'];

	public function __construct(IDBConnection $db, ITimeFactory $time, ISecureRandom $random) {
		parent::__construct($db, $time, $random, 'fleet_reminders', Reminder::class);
	}

	public function hasCounted(int $vehicleId): bool {
		return $this->anySet($vehicleId, self::COUNTED);
	}

	/**
	 * hasCounted() for many vehicles in one query.
	 *
	 * @param list<int> $vehicleIds
	 * @return array<int, true>
	 */
	public function countedAmong(array $vehicleIds): array {
		return $this->anySetAmong($vehicleIds, self::COUNTED);
	}

	/**
	 * findByVehicle() for many vehicles in one query, by vehicle.
	 *
	 * @param list<int> $vehicleIds
	 * @return array<int, list<Reminder>> a vehicle without a live reminder is missing
	 */
	public function findByVehicles(array $vehicleIds): array {
		if ($vehicleIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->tableName)
			->where(InList::in($qb, 'vehicle_id', $vehicleIds, IQueryBuilder::PARAM_INT_ARRAY))
			->andWhere($qb->expr()->isNull('deleted_at'))
			->orderBy('id');

		$byVehicle = [];
		foreach ($this->findEntities($qb) as $reminder) {
			$byVehicle[$reminder->getVehicleId()][] = $reminder;
		}

		return $byVehicle;
	}

	/**
	 * The vehicles with a reminder from one of these templates, live or deleted (InspectionMonthEnds).
	 *
	 * @param non-empty-list<string> $templateKeys
	 * @return list<int>
	 */
	public function findVehicleIdsByTemplates(array $templateKeys): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('vehicle_id')
			->from($this->tableName)
			->where(InList::in($qb, 'template_key', $templateKeys, IQueryBuilder::PARAM_STR_ARRAY))
			->orderBy('vehicle_id');
		$result = $qb->executeQuery();
		$ids = array_map('intval', $result->fetchAll(\PDO::FETCH_COLUMN));
		$result->closeCursor();

		return $ids;
	}

	/**
	 * One vehicle's reminders from one of these templates, live or deleted.
	 *
	 * @param non-empty-list<string> $templateKeys
	 * @return list<Reminder>
	 */
	public function findAnyByTemplates(int $vehicleId, array $templateKeys): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->tableName)
			->where($qb->expr()->eq('vehicle_id', $qb->createNamedParameter($vehicleId, IQueryBuilder::PARAM_INT)))
			->andWhere(InList::in($qb, 'template_key', $templateKeys, IQueryBuilder::PARAM_STR_ARRAY))
			->orderBy('id');

		return $this->findEntities($qb);
	}

	/**
	 * Writes where a maintenance record's close leaves a deleted reminder (COURSE), and nothing
	 * else. The token stays, so the reminder's undo still matches the token its delete gave. A
	 * sync client sees the change once that undo moves the token. Until then the row is deleted
	 * for it anyway.
	 */
	public function writeWhileDeleted(Reminder $reminder): void {
		$qb = $this->writeOnly($reminder, self::COURSE);
		$qb->andWhere($qb->expr()->isNotNull('deleted_at'));
		$qb->executeStatement();
	}

	/**
	 * Writes the same as writeWhileDeleted() on a live reminder, the token kept: an undo that
	 * replays later deletes closes and reopens it on the way (ReminderCloses::replay()). The
	 * replay moves the token once at the end if the reminder ended elsewhere, so a sheet open on
	 * it is refused only for a change it can see.
	 */
	public function writeOnTheWay(Reminder $reminder): void {
		$qb = $this->writeOnly($reminder, self::COURSE);
		$qb->andWhere($qb->expr()->isNull('deleted_at'));
		$qb->executeStatement();
	}
}
