<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\BackgroundJob;

use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/**
 * Publishes the Activity Rows of changes the system made to one vehicle, so no session user
 * becomes their author (Publisher::publishBySystem()). A trashed vehicle still gets them, as
 * Provider shows them after a restore; a vehicle gone for good gets none.
 */
class SystemRowJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private VehicleMapper $vehicles,
		private Publisher $publisher,
	) {
		parent::__construct($time);
	}

	/**
	 * @param mixed $argument `vehicle` (id) and `rows`, each a subject and its parameters, as Publisher queued them
	 */
	protected function run($argument): void {
		if (!is_array($argument) || !is_int($argument['vehicle'] ?? null) || !is_array($argument['rows'] ?? null)) {
			return;
		}
		try {
			$vehicle = $this->vehicles->findAnyById($argument['vehicle']);
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return;
		}
		/** @var Vehicle $vehicle */
		/** @var list<array{string, array<string, mixed>}> $rows */
		$rows = $argument['rows'];
		$this->publisher->publishQueued($vehicle, $rows);
	}
}
