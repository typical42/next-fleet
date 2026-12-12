<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Activity;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Db\Access;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;

/**
 * An erasure's part in the Activity app's tables (docs/adr/0015-an-activity-row-holds-ids.md):
 * the Activity app keeps the rows an account wrote when it goes, so NextFleet's would name the
 * erased uid for a year. Only NextFleet's rows are touched, and only up to the highest row id
 * when the pass ran: a row above it is no row of the erased person, but may be one of an account
 * made again under the uid. Nothing indexes the author or the parameters, so the rows are read
 * in batches by their id, and each batch commits on its own (Service\Account\ActivityErasure).
 */
class Erasure {
	use TTransactional;

	/** Rows read and written per batch: a short transaction, and little memory. */
	public const BATCH = 500;

	/**
	 * Each table's columns: the app, the reader, the author (the mail queue keeps none), the
	 * type, the parameters, and the row's id.
	 *
	 * @var array<string, array{string, string, ?string, string, string, string}>
	 */
	private const TABLES = [
		'activity' => ['app', 'affecteduser', 'user', 'type', 'subjectparams', 'activity_id'],
		'activity_mq' => ['amq_appid', 'amq_affecteduser', null, 'amq_type', 'amq_subjectparams', 'mail_id'],
	];

	public function __construct(
		private IDBConnection $db,
	) {
	}

	/**
	 * How far each table reaches now: an index lookup, so a deletion request can afford it.
	 *
	 * @return array<string, int> the highest row id of each table that exists, 0 where empty
	 */
	public function bounds(): array {
		$bounds = [];
		foreach (self::TABLES as $table => [, , , , , $id]) {
			if (!$this->db->tableExists($table)) {
				continue;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->select($qb->func()->max($id))->from($table);
			$result = $qb->executeQuery();
			$bounds[$table] = (int)$result->fetchOne();
			$result->closeCursor();
		}

		return $bounds;
	}

	/**
	 * One batch of the rows after `$after` up to `$bound`, in id order. A copy the account held
	 * as reader goes: the Activity app deletes it itself, unless it was off when the account went.
	 * Where the uid is the author, in the column and in the parameters, or an access row's
	 * grantee, the pseudonym takes its place, in one write per row.
	 *
	 * SQL reads only those rows: the account's copies, its own rows by the actor in the text or
	 * by the author column, and the access rows whose text holds the uid as grantee. Every row
	 * holds roles, kinds and keys as values, so the uid alone would match all rows for a uid such
	 * as `trip`. The match is on the decoded value, so a uid that merely contains the erased one,
	 * or a group of that name, stays.
	 *
	 * @return int the cursor for the next batch: `$bound` once no row is left
	 */
	public function batch(string $table, #[\SensitiveParameter] string $uid, #[\SensitiveParameter] string $pseudonym, int $after, int $bound): int {
		// A table the Activity app took with it holds nothing to rename.
		if (!$this->db->tableExists($table)) {
			return $bound;
		}
		[$app, $reader, $author, $type, $parameters, $id] = self::TABLES[$table];
		$qb = $this->db->getQueryBuilder();
		// As the Activity app encodes the parameters: no space after a key.
		$value = $this->db->escapeLikeParameter((string)json_encode($uid));
		$qb->select(...array_values(array_filter([$id, $reader, $author, $parameters])))
			->from($table)
			->where($qb->expr()->eq($app, $qb->createNamedParameter(Application::APP_ID)))
			->andWhere($qb->expr()->eq('object_type', $qb->createNamedParameter(Publisher::OBJECT)))
			->andWhere($qb->expr()->gt($id, $qb->createNamedParameter($after, $qb::PARAM_INT)))
			->andWhere($qb->expr()->lte($id, $qb->createNamedParameter($bound, $qb::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->eq($reader, $qb->createNamedParameter($uid)),
				$qb->expr()->like($parameters, $qb->createNamedParameter('%"actor":' . $value . '%')),
				$qb->expr()->andX(
					$qb->expr()->eq($type, $qb->createNamedParameter(AccessSetting::TYPE)),
					$qb->expr()->like($parameters, $qb->createNamedParameter('%"grantee":' . $value . '%')),
				),
				// The column too, for a row with no actor among its parameters.
				...($author === null ? [] : [$qb->expr()->eq($author, $qb->createNamedParameter($uid))]),
			))
			->orderBy($id)
			->setMaxResults(self::BATCH);
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		$this->atomic(function () use ($rows, $table, $reader, $author, $parameters, $id, $uid, $pseudonym): void {
			foreach ($rows as $row) {
				$rowId = (int)$row[$id];
				if ($row[$reader] === $uid) {
					$qb = $this->db->getQueryBuilder();
					$qb->delete($table)->where($qb->expr()->eq($id, $qb->createNamedParameter($rowId, $qb::PARAM_INT)));
					$qb->executeStatement();
					continue;
				}
				$qb = $this->db->getQueryBuilder();
				$qb->update($table)->where($qb->expr()->eq($id, $qb->createNamedParameter($rowId, $qb::PARAM_INT)));
				$changed = false;
				if ($author !== null && $row[$author] === $uid) {
					$qb->set($author, $qb->createNamedParameter($pseudonym));
					$changed = true;
				}
				$values = json_decode((string)$row[$parameters], true);
				if (is_array($values)) {
					$renamed = $values;
					if (($values['actor'] ?? null) === $uid) {
						$renamed['actor'] = $pseudonym;
					}
					if (($values['grantee'] ?? null) === $uid && ($values['grantee_type'] ?? null) === Access::USER) {
						$renamed['grantee'] = $pseudonym;
					}
					if ($renamed !== $values) {
						// Encoded as the Activity app encodes it.
						$qb->set($parameters, $qb->createNamedParameter((string)json_encode($renamed)));
						$changed = true;
					}
				}
				if ($changed) {
					$qb->executeStatement();
				}
			}
		}, $this->db);

		return count($rows) < self::BATCH ? $bound : (int)$rows[count($rows) - 1][$id];
	}
}
