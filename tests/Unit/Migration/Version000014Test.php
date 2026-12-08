<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Migration;

use OCA\NextFleet\Migration\Version000014Date20261204000000;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\ISchemaWrapper;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * Step 14 dates when the vehicles began to name their units. The unit hint asks only the owners
 * of vehicles created before it, so a run that moved the date would ask the wrong ones.
 */
class Version000014Test extends TestCase {
	/** @var array<string, int> the app's config, by key */
	private array $config = [];

	private function migrate(int $now): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('hasKey')->willReturnCallback(fn (string $app, string $key): bool => $app === 'nextfleet' && isset($this->config[$key]));
		$config->method('setValueInt')->willReturnCallback(function (string $app, string $key, int $value): bool {
			$this->assertSame('nextfleet', $app);
			$this->config[$key] = $value;

			return true;
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn($now);

		(new Version000014Date20261204000000($config, $time))
			->postSchemaChange($this->createMock(IOutput::class), fn (): ISchemaWrapper => $this->createMock(ISchemaWrapper::class), []);
	}

	public function testTheFirstRunStampsWhenTheUnitsBegan(): void {
		$this->migrate(1764892800);

		$this->assertSame(['units_since' => 1764892800], $this->config);
	}

	/** A re-install runs the step again; the vehicles it found the first time stay before it. */
	public function testARunAgainKeepsTheFirstStamp(): void {
		$this->migrate(1764892800);
		$this->migrate(1796428800);

		$this->assertSame(['units_since' => 1764892800], $this->config);
	}
}
