<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\AppInfo\Application;
use OCP\IAppConfig;
use OCP\IDBConnection;

/** For a repair step that runs only on the upgrade from some versions. */
trait Installed {
	/** Runs `$test` as the upgrade from `$version` would, then puts back the version the instance had. */
	private function asInstalled(string $version, \Closure $test): void {
		$before = \OCP\Server::get(IAppConfig::class)->getValueString(Application::APP_ID, 'installed_version');
		$this->writeInstalledVersion($version);
		try {
			$test();
		} finally {
			$this->writeInstalledVersion($before);
		}
	}

	/**
	 * Written to the row, not through IAppConfig: its typed setters retype the key core stores
	 * untyped, and core's own write in the next `occ upgrade` then throws a type conflict.
	 */
	private function writeInstalledVersion(string $version): void {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('appconfig')
			->set('configvalue', $qb->createNamedParameter($version))
			->where($qb->expr()->eq('appid', $qb->createNamedParameter(Application::APP_ID)))
			->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter('installed_version')))
			->executeStatement();
		\OCP\Server::get(IAppConfig::class)->clearCache();
	}
}
