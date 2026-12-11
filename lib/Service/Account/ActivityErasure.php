<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Account;

use OCA\NextFleet\Activity\Erasure;
use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\BackgroundJob\ActivityErasureJob;
use OCP\BackgroundJob\IJobList;
use Psr\Log\LoggerInterface;

/**
 * An erasure's part in the Activity app's tables, out of the deletion request: those tables are
 * large and nothing indexes the uid there, so renaming a busy driver's rows takes longer than a
 * request may. A pass notes how far the tables reach and its pseudonym (Pending::beginActivity());
 * a job renames the rows up to there in batches, and keeps its cursor in the mark, so a run cut
 * short resumes where it stood.
 */
class ActivityErasure {
	/**
	 * Hourly retries before the hourly job gives up on a mark: a day. The admin's log says once
	 * how to run it by hand.
	 */
	public const TRIES = 24;

	public function __construct(
		private Erasure $rows,
		private Pending $pending,
		private IJobList $jobs,
		private LoggerInterface $logger,
	) {
	}

	/** After a pass renamed NextFleet's rows: what the Activity tables hold up to now is the account's to rename. */
	public function leave(#[\SensitiveParameter] string $uid, #[\SensitiveParameter] string $pseudonym): void {
		$bounds = $this->rows->bounds();
		if (array_filter($bounds) === []) {
			return;
		}
		$this->pending->beginActivity($uid, $pseudonym, $bounds);
		$this->jobs->add(ActivityErasureJob::class, ['uid' => $uid]);
	}

	/**
	 * Works the uid's marks, the earliest bound first. The first that fails, or that has failed
	 * `$tries` times already, holds the later ones back: a later pass would otherwise rename an
	 * earlier pass's rows under its own pseudonym. The queued job runs only marks that never
	 * failed, so a failed one is retried by the hourly job alone.
	 *
	 * @param int $tries the failures after which a mark waits
	 */
	public function run(#[\SensitiveParameter] string $uid, int $tries = 1): void {
		foreach ($this->pending->activity($uid) as $mark) {
			if ($mark['failures'] >= $tries) {
				return;
			}
			try {
				foreach ($mark['bound'] as $table => $bound) {
					$cursor = $mark['cursor'][$table] ?? 0;
					while ($cursor < $bound) {
						$cursor = $this->rows->batch($table, $uid, $mark['pseudonym'], $cursor, $bound);
						$this->pending->advance($mark['key'], $table, $cursor);
					}
				}
			} catch (\Throwable $e) {
				if ($this->pending->failed($mark['key']) === self::TRIES) {
					$this->logger->critical('An erasure\'s Activity rows failed ' . self::TRIES . ' times and are no longer retried; occ nextfleet:pending --finish runs them', ['app' => Application::APP_ID, 'account' => $uid]);
				}
				throw $e;
			}
			$this->pending->end($mark['key']);
		}
	}

	/**
	 * Runs every uid's marks (PendingJob, `occ nextfleet:pending --finish`).
	 *
	 * @param int $tries the failures after which a mark waits: TRIES for the hourly job, more by hand
	 * @return list<array{id: string, error: \Throwable}> the uids whose marks failed again
	 */
	public function finish(int $tries = self::TRIES): array {
		$failed = [];
		foreach (array_unique(array_column($this->pending->activity(), 'id')) as $uid) {
			try {
				$this->run($uid, $tries);
			} catch (\Throwable $e) {
				$this->logger->error('An erasure\'s Activity rows failed again', ['app' => Application::APP_ID, 'account' => $uid, 'exception' => $e]);
				$failed[] = ['id' => $uid, 'error' => $e];
			}
		}

		return $failed;
	}
}
