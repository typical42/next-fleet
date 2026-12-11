<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\BackgroundJob\SystemRowJob;
use OCA\NextFleet\Db\Vehicle;
use OCP\App\IAppManager;
use OCP\BackgroundJob\IJobList;
use OCP\Http\Client\IClientService;
use OCP\IDBConnection;
use OCP\IUserSession;

/**
 * NextFleet's Activity Rows as the Activity app holds them, and as its OCS API reads them out.
 */
trait ActivityRows {
	/**
	 * Every copy of a NextFleet row the readers hold, whatever its parse says, in the order written.
	 *
	 * @param list<string> $readers
	 * @return list<array{reader: string, author: string, subject: string, parameters: array<string, mixed>}>
	 */
	private static function activityRows(array $readers): array {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('affecteduser', 'user', 'subject', 'subjectparams')
			->from('activity')
			->where($qb->expr()->eq('app', $qb->createNamedParameter(Application::APP_ID)))
			->andWhere($qb->expr()->in('affecteduser', $qb->createNamedParameter($readers, $qb::PARAM_STR_ARRAY)))
			->orderBy('activity_id');
		$result = $qb->executeQuery();
		$rows = [];
		while (($row = $result->fetch()) !== false) {
			$rows[] = [
				'reader' => (string)$row['affecteduser'],
				'author' => (string)$row['user'],
				'subject' => (string)$row['subject'],
				'parameters' => (array)json_decode((string)$row['subjectparams'], true),
			];
		}
		$result->closeCursor();

		return $rows;
	}

	/**
	 * The rows the readers hold, one per event: its subject, its author and who holds a copy. Copies
	 * of one event lie next to each other, so two equal events in a row would read as one.
	 *
	 * @param list<string> $readers
	 * @return list<array{string, string, list<string>}>
	 */
	private static function activityEvents(array $readers): array {
		$events = [];
		$last = null;
		foreach (self::activityRows($readers) as $row) {
			$key = $row['subject'] . "\0" . $row['author'] . "\0" . json_encode($row['parameters']);
			if ($key !== $last) {
				$events[] = [$row['subject'], $row['author'], []];
				$last = $key;
			}
			$events[count($events) - 1][2][] = $row['reader'];
		}

		return array_map(static function (array $event): array {
			sort($event[2]);

			return $event;
		}, $events);
	}

	/**
	 * Publishes the rows of the system's changes to the vehicles as cron does: with no user in the
	 * session. Other data's jobs stay for cron. Each job leaves the list before it runs, so the
	 * dev stack's cron cannot run it a second time.
	 */
	private static function runSystemRowJobs(Vehicle ...$vehicles): void {
		$ids = array_map(static fn (Vehicle $vehicle): int => (int)$vehicle->getId(), $vehicles);
		$session = \OCP\Server::get(IUserSession::class);
		$user = $session->getUser();
		$session->setUser(null);
		$jobs = \OCP\Server::get(IJobList::class);
		try {
			foreach ($jobs->getJobsIterator(SystemRowJob::class, null, 0) as $job) {
				$argument = $job->getArgument();
				if (!is_array($argument) || !in_array($argument['vehicle'] ?? null, $ids, true)) {
					continue;
				}
				$jobs->removeById($job->getId());
				$job->start($jobs);
			}
		} finally {
			$session->setUser($user);
		}
	}

	/**
	 * The copies of NextFleet rows the readers hold, in either table, gone, so a case reads only
	 * what it published.
	 *
	 * @param list<string> $readers
	 */
	private static function forgetActivityRows(array $readers): void {
		$db = \OCP\Server::get(IDBConnection::class);
		foreach (['activity' => ['app', 'affecteduser'], 'activity_mq' => ['amq_appid', 'amq_affecteduser']] as $table => [$app, $reader]) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)
				->where($qb->expr()->eq($app, $qb->createNamedParameter(Application::APP_ID)))
				->andWhere($qb->expr()->in($reader, $qb->createNamedParameter($readers, $qb::PARAM_STR_ARRAY)));
			$qb->executeStatement();
		}
	}

	/**
	 * Turns the Activity app on again, and waits until the web server serves its stream. For
	 * about a second after the enable, a web worker can still answer from the cached app list
	 * that had it off, with a 404.
	 */
	private static function activityOnAgain(string $uid, string $password): void {
		\OCP\Server::get(IAppManager::class)->enableApp('activity');
		$until = microtime(true) + 10;
		while (true) {
			try {
				self::activityStream($uid, $password);
				return;
			} catch (\Exception $e) {
				if ($e->getCode() !== 404 || microtime(true) > $until) {
					throw $e;
				}
				usleep(200_000);
			}
		}
	}

	/**
	 * The user's stream under the NextFleet filter, as the Activity app's OCS API answers it.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function activityStream(string $uid, string $password): array {
		$response = \OCP\Server::get(IClientService::class)->newClient()->get(
			Endpoints::server() . '/ocs/v2.php/apps/activity/api/v2/activity/' . Application::APP_ID . '?format=json',
			[
				'auth' => [$uid, $password],
				'headers' => ['OCS-APIRequest' => 'true'],
				'nextcloud' => ['allow_local_address' => true],
			],
		);
		// The API answers an empty stream with 304 and no body.
		if ($response->getStatusCode() === 304) {
			return [];
		}

		/** @var list<array<string, mixed>> */
		return json_decode((string)$response->getBody(), true)['ocs']['data'];
	}
}
