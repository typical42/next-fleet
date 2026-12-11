<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Listener;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Service\Account\ErasureService;
use OCA\NextFleet\Service\Account\Pending;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

/**
 * After the account is gone rather than before: a deletion a backend refuses must leave the rows
 * as they were.
 *
 * @template-implements IEventListener<UserDeletedEvent>
 */
class UserDeletedListener implements IEventListener {
	public function __construct(
		private ErasureService $erasure,
		private Pending $pending,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * A failure is logged, not thrown: the account is gone already, and a throw would skip core's
	 * own clean-up and every listener after this one. Once its mark is stored, which comes first,
	 * the erasure stays pending for PendingJob; `occ nextfleet:pending` lists it. A failure before
	 * that leaves nothing to retry, so the line says which of the two happened.
	 */
	public function handle(Event $event): void {
		if (!$event instanceof UserDeletedEvent) {
			return;
		}

		$uid = $event->getUser()->getUID();
		try {
			$this->erasure->erase($uid);
		} catch (\Throwable $e) {
			$context = ['app' => Application::APP_ID, 'account' => $uid, 'exception' => $e];
			try {
				$marked = $this->pending->marks(Pending::ERASURE, $uid);
			} catch (\Throwable) {
				$this->logger->critical('An account\'s erasure failed, and whether it was marked pending is unknown: occ nextfleet:pending lists it if it was', $context);

				return;
			}
			if ($marked) {
				$this->logger->error('An account\'s erasure failed and stays pending: the hourly job retries it, or run occ nextfleet:pending --finish', $context);
			} else {
				$this->logger->critical('An account\'s erasure failed and was not marked pending, so nothing retries it: the account\'s name stays on NextFleet\'s rows', $context);
			}
		}
	}
}
