<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\BackgroundJob;

use OCA\NextFleet\Service\Account\ErasureService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/**
 * An erasure's late pass (ErasureService::again()), queued by the erasure to run once the writes
 * in flight as the account went are over. A pass cut short stays pending, and PendingJob
 * finishes it like any erasure.
 */
class ErasureAgainJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private ErasureService $erasure,
	) {
		parent::__construct($time);
	}

	/**
	 * @param mixed $argument `uid`: the account that was deleted
	 */
	protected function run($argument): void {
		/** @var array{uid: string} $argument */
		$this->erasure->again($argument['uid']);
	}
}
