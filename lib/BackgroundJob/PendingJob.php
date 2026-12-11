<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\BackgroundJob;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Service\Account\ActivityErasure;
use OCA\NextFleet\Service\Account\ErasureService;
use OCA\NextFleet\Service\Account\GrantService;
use OCA\NextFleet\Service\Entries\BookingService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

/**
 * Hourly: finishes what a failure left pending (Service\Account\Pending), and declines the booking
 * requests whose end came unanswered. Its own job, so a sweep that fails cannot hold an erasure
 * up, nor the other way round.
 */
class PendingJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private ErasureService $erasure,
		private GrantService $grants,
		private BookingService $bookings,
		private IAppConfig $config,
		private LoggerInterface $logger,
		private ActivityErasure $activity,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
	}

	/** @param mixed $argument */
	protected function run($argument): void {
		// cron.php runs many jobs in one process: what it read earlier may since have been finished.
		$this->config->clearCache();
		// The Activity rows after the erasures: a pass finished here leaves its own to rename.
		foreach ([$this->erasure->finish(...), $this->activity->finish(...), $this->grants->finish(...), $this->bookings->declineUnanswered(...)] as $finish) {
			try {
				$finish();
			} catch (\Throwable $e) {
				$this->logger->error('Pending work was not finished', ['app' => Application::APP_ID, 'exception' => $e]);
			}
		}
	}
}
