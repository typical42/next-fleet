<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\BackgroundJob\ErasureAgainJob;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\IUserManager;

/**
 * Accounts made once per class: a first login copies the skeleton into the home, which is slow,
 * and an account made again under the same uid is where an orphaned home folder fails every
 * later run on "files already exist for this user".
 */
trait Accounts {
	/**
	 * Each account gone, and any home folder that outlived its account in a crashed run. The
	 * erasure's late pass is taken off the job list: the dev stack's cron would run it during a
	 * later run that has rows under the uid.
	 *
	 * @param list<string> $uids
	 */
	private static function deleteAccounts(array $uids): void {
		$users = \OCP\Server::get(IUserManager::class);
		$jobs = \OCP\Server::get(IJobList::class);
		$data = \OCP\Server::get(IConfig::class)->getSystemValueString('datadirectory', (getenv('NEXTCLOUD_ROOT') ?: '/var/www/html') . '/data');
		foreach ($uids as $uid) {
			// The home of '' is the data directory itself.
			if ($uid === '') {
				throw new \LogicException('no uid to delete');
			}
			$users->get($uid)?->delete();
			$jobs->remove(ErasureAgainJob::class, ['uid' => $uid]);
			$home = $data . '/' . $uid;
			if (is_dir($home)) {
				self::removeTree($home);
			}
		}
	}

	/**
	 * Runs occ in a process of its own, as another request would: the users and groups this
	 * process has cached do not see what it did.
	 *
	 * @param array<string, string> $env what the command reads from its environment
	 */
	private static function inAnotherProcess(array $env, string ...$args): void {
		$occ = (getenv('NEXTCLOUD_ROOT') ?: '/var/www/html') . '/occ';
		$process = proc_open([PHP_BINARY, $occ, '--no-interaction', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + getenv());
		if (!is_resource($process)) {
			throw new \RuntimeException('occ did not start');
		}
		$output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
		if (proc_close($process) !== 0) {
			throw new \RuntimeException('occ ' . implode(' ', $args) . ' failed: ' . $output);
		}
	}

	private static function removeTree(string $dir): void {
		$entries = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($entries as $entry) {
			/** @var \SplFileInfo $entry */
			$entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
		}
		rmdir($dir);
	}
}
