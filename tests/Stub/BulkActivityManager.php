<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Stub;

use OCP\Activity\IEvent;
use OCP\Activity\IManager;
use OCP\Activity\ISetting;

/**
 * The activity manager of Nextcloud 32 and later. The OCP the suite builds against is 31's, which
 * has no bulkPublish(), so a test of the newer path mocks this.
 */
interface BulkActivityManager extends IManager {
	/** @param list<string> $affectedUserIds */
	public function bulkPublish(IEvent $event, array $affectedUserIds, ISetting $setting): void;
}
