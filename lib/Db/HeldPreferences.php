<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Db;

use OCA\NextFleet\AppInfo\Application;
use OCP\AppFramework\Db\TTransactional;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * A preference of this app's that two requests may change at once, read and written in core's
 * table itself. IConfig keeps what it read for the rest of the process, skips a write equal to
 * that, and has no compare-and-set, so a read-change-write through it loses what another request
 * stored meanwhile (Service\Account\PreferencesService::grown()).
 */
class HeldPreferences {
	use TTransactional;

	public function __construct(
		private IDBConnection $db,
	) {
	}

	/**
	 * The stored values, by key, in one query. A key with none is missing.
	 *
	 * @param non-empty-list<string> $keys
	 * @return array<string, string>
	 */
	public function read(string $userId, array $keys): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('configkey', 'configvalue')
			->from('preferences')
			->where($qb->expr()->eq('userid', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('appid', $qb->createNamedParameter(Application::APP_ID)))
			->andWhere(InList::in($qb, 'configkey', $keys, IQueryBuilder::PARAM_STR_ARRAY));
		$result = $qb->executeQuery();
		$stored = [];
		while (is_array($row = $result->fetch())) {
			if (is_string($row['configvalue'])) {
				$stored[(string)$row['configkey']] = $row['configvalue'];
			}
		}
		$result->closeCursor();

		return $stored;
	}

	/**
	 * Writes what `$change` makes of the stored value, with the row held from the read to the
	 * commit, so a second change of the key waits and then reads this one's. `$change` may run
	 * again on a deadlock, and gets `''` where nothing was stored.
	 *
	 * @param callable(string): string $change
	 * @return string the value written
	 */
	public function change(string $userId, string $key, callable $change): string {
		// Retried on a deadlock (docs/architecture.md#concurrency): two first writes of the key
		// may meet on the insert.
		return $this->atomicRetry(function () use ($userId, $key, $change): string {
			$this->hold($userId, $key);
			$stored = $this->read($userId, [$key])[$key] ?? null;
			if ($stored === null) {
				// A row to hold: the first write's insert, or a wait for another's, after which
				// the read sees what that one stored.
				$this->db->insertIgnoreConflict('preferences', [
					'userid' => $userId,
					'appid' => Application::APP_ID,
					'configkey' => $key,
					'configvalue' => '',
				]);
				$this->hold($userId, $key);
				$stored = $this->read($userId, [$key])[$key] ?? '';
			}
			$value = $change($stored);
			$qb = $this->db->getQueryBuilder();
			$qb->update('preferences')
				->set('configvalue', $qb->createNamedParameter($value))
				->where($qb->expr()->eq('userid', $qb->createNamedParameter($userId)))
				->andWhere($qb->expr()->eq('appid', $qb->createNamedParameter(Application::APP_ID)))
				->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter($key)));
			$qb->executeStatement();

			return $value;
		}, $this->db);
	}

	/** A write that changes nothing, for the row lock it takes until the commit. */
	private function hold(string $userId, string $key): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('preferences')
			->set('configvalue', 'configvalue')
			->where($qb->expr()->eq('userid', $qb->createNamedParameter($userId)))
			->andWhere($qb->expr()->eq('appid', $qb->createNamedParameter(Application::APP_ID)))
			->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter($key)));
		$qb->executeStatement();
	}
}
