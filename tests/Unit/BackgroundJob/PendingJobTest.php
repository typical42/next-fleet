<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\BackgroundJob;

use OCA\NextFleet\BackgroundJob\PendingJob;
use OCA\NextFleet\Service\Account\ActivityErasure;
use OCA\NextFleet\Service\Account\ErasureService;
use OCA\NextFleet\Service\Account\GrantService;
use OCA\NextFleet\Service\Entries\BookingService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PendingJobTest extends TestCase {
	/** An erasure that fails again holds no revoke up, nor a request's end, and the admin's log says so. */
	public function testAFinishThatFailsLeavesTheOtherToRunAndIsLogged(): void {
		$erasure = $this->createMock(ErasureService::class);
		$failure = new \RuntimeException('deadlock');
		$erasure->method('finish')->willThrowException($failure);
		$grants = $this->createMock(GrantService::class);
		$grants->expects($this->once())->method('finish');
		$bookings = $this->createMock(BookingService::class);
		$bookings->expects($this->once())->method('declineUnanswered');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with('Pending work was not finished', ['app' => 'nextfleet', 'exception' => $failure]);

		$job = new PendingJob($this->createMock(ITimeFactory::class), $erasure, $grants, $bookings, $this->createMock(IAppConfig::class), $logger, $this->createMock(ActivityErasure::class));
		// run() alone: start() asks the server for its logger.
		(new \ReflectionMethod($job, 'run'))->invoke($job, null);
	}
}
