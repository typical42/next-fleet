<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\BackgroundJob;

use OCA\NextFleet\BackgroundJob\ActivityErasureJob;
use OCA\NextFleet\BackgroundJob\ErasureAgainJob;
use OCA\NextFleet\Service\Account\ActivityErasure;
use OCA\NextFleet\Service\Account\ErasureService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/**
 * A job worker lives for hours, and its app config is what it read first: the erasure's jobs read
 * the pending marks afresh, or a late pass misses the pseudonym of a pass that failed meanwhile.
 */
class ErasureJobsTest extends TestCase {
	/** @var list<string> */
	private array $calls = [];

	public function testTheLatePassReadsTheMarksAfresh(): void {
		$erasure = $this->createMock(ErasureService::class);
		$erasure->method('again')->willReturnCallback(function (string $uid): void {
			$this->calls[] = 'again ' . $uid;
		});

		$this->runJob(new ErasureAgainJob($this->createMock(ITimeFactory::class), $erasure, $this->config()));

		$this->assertSame(['clear', 'again eve'], $this->calls);
	}

	public function testTheActivityPartReadsTheMarksAfresh(): void {
		$activity = $this->createMock(ActivityErasure::class);
		$activity->method('run')->willReturnCallback(function (string $uid): void {
			$this->calls[] = 'run ' . $uid;
		});

		$this->runJob(new ActivityErasureJob($this->createMock(ITimeFactory::class), $activity, $this->config()));

		$this->assertSame(['clear', 'run eve'], $this->calls);
	}

	private function config(): IAppConfig {
		$config = $this->createMock(IAppConfig::class);
		$config->method('clearCache')->willReturnCallback(function (): void {
			$this->calls[] = 'clear';
		});

		return $config;
	}

	/** run() alone: start() asks the server for its logger. */
	private function runJob(object $job): void {
		(new \ReflectionMethod($job, 'run'))->invoke($job, ['uid' => 'eve']);
	}
}
