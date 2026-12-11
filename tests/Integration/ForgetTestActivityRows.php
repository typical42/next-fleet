<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\AppInfo\Application;
use OCP\IDBConnection;
use PHPUnit\Event\TestSuite\Finished;
use PHPUnit\Event\TestSuite\FinishedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Many suites grant to test uids that never get an account, and each of their writes publishes an
 * Activity Row to each. No deletion of an account ever takes those rows away, so after each test
 * class this does: every NextFleet row a test uid holds, in the stream and in the mail queue.
 */
final class ForgetTestActivityRows implements Extension {
	/** Every suite's uids begin so; no other account on a dev server does. */
	private const TESTERS = 'nextfleet-test-';

	public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void {
		$facade->registerSubscriber(new class implements FinishedSubscriber {
			public function notify(Finished $event): void {
				if ($event->testSuite()->isForTestClass()) {
					ForgetTestActivityRows::forget();
				}
			}
		});
	}

	public static function forget(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		foreach (['activity' => ['app', 'affecteduser'], 'activity_mq' => ['amq_appid', 'amq_affecteduser']] as $table => [$app, $reader]) {
			// Without the Activity app there is nothing to forget.
			if (!$db->tableExists($table)) {
				continue;
			}
			$qb = $db->getQueryBuilder();
			$qb->delete($table)
				->where($qb->expr()->eq($app, $qb->createNamedParameter(Application::APP_ID)))
				->andWhere($qb->expr()->like($reader, $qb->createNamedParameter($db->escapeLikeParameter(self::TESTERS) . '%')));
			$qb->executeStatement();
		}
	}
}
