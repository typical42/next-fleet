<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Reminders;

use OCA\NextFleet\Db\Access;
use OCP\Group\Backend\INamedBackend;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserBackend;
use OCP\IUserManager;

/**
 * Users and groups as the instance knows them, for every service. One place, because a row written
 * in one spelling and looked up in another is a delete that removes nothing.
 */
class Names {
	/** What Nextcloud's own backends call themselves (`getBackendName()`), users and groups alike. */
	private const OWN_BACKEND = 'Database';

	public function __construct(
		private IUserManager $users,
		private IGroupManager $groups,
		private IDBConnection $db,
	) {
	}

	/**
	 * Whether the user or group exists now: for a write under a hold that names it, and for an
	 * erasure that decides whether the uid is somebody's again. The managers answer from a cache
	 * each process keeps, in a long-lived job worker for good, so they miss what another process
	 * did since: a deletion, after which a "yes" writes a raw uid a new account takes, or a new
	 * account, whose rows a "no" would erase. So every backend is asked. Nextcloud's own caches
	 * per process as well, misses too, so its table is read; any other answers as it caches itself.
	 *
	 * @param Access::USER|Access::GROUP $type
	 */
	public function existsNow(string $type, #[\SensitiveParameter] string $name): bool {
		if ($type === Access::GROUP) {
			foreach ($this->groups->getBackends() as $backend) {
				$own = $backend instanceof INamedBackend && $backend->getBackendName() === self::OWN_BACKEND;
				if ($own ? $this->stored('groups', 'gid', $name) : $backend->groupExists($name)) {
					return true;
				}
			}

			return false;
		}
		foreach ($this->users->getBackends() as $backend) {
			$own = $backend instanceof IUserBackend && $backend->getBackendName() === self::OWN_BACKEND;
			// The column core's backend looks a uid up by, in any case.
			if ($own ? $this->stored('users', 'uid_lower', mb_strtolower($name)) : $backend->userExists($name)) {
				return true;
			}
		}

		return false;
	}

	private function stored(string $table, string $column, string $value): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select($column)
			->from($table)
			->where($qb->expr()->eq($column, $qb->createNamedParameter($value)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$found = $result->fetchOne();
		$result->closeCursor();

		return $found !== false;
	}

	/**
	 * The name as the instance spells it, or null if it has no such user or group. The backends
	 * find a name in any case; stored as sent, `Anna` beside `anna` would be one person twice.
	 *
	 * @param Access::USER|Access::GROUP $type
	 */
	public function spelled(string $type, string $name): ?string {
		return $type === Access::GROUP ? $this->groups->get($name)?->getGID() : $this->users->get($name)?->getUID();
	}

	/**
	 * A group's members as it has them now; a group deleted since has none.
	 *
	 * @return list<string>
	 */
	public function members(string $groupId): array {
		return array_values(array_map(static fn (IUser $user): string => $user->getUID(), $this->groups->get($groupId)?->getUsers() ?? []));
	}
}
