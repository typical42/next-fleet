<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\BackgroundJob;

use OCA\NextFleet\Service\Account\ActivityErasure;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\IAppConfig;

/**
 * Renames an erased account in the Activity rows a pass left (ActivityErasure::run()). Nextcloud
 * takes a queued job off the list before it runs it: a run that fails stays marked, and
 * PendingJob retries it within the hour.
 */
class ActivityErasureJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private ActivityErasure $activity,
		private IAppConfig $config,
	) {
		parent::__construct($time);
	}

	/**
	 * @param mixed $argument `uid`: the account that was deleted
	 */
	protected function run(#[\SensitiveParameter] $argument): void {
		// A job worker runs many jobs in one process: its marks may be hours old.
		$this->config->clearCache();
		/** @var array{uid: string} $argument */
		$this->activity->run($argument['uid']);
	}
}
