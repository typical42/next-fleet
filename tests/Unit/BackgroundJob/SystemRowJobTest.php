<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\BackgroundJob;

use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\BackgroundJob\SystemRowJob;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The job hands the rows a write queued to the publisher, for the vehicle they are about.
 */
class SystemRowJobTest extends TestCase {
	/** @var list<array{int, list<mixed>}> each publish: the vehicle's id and the rows */
	private array $published = [];

	public function testTheRowsArePublishedForTheirVehicle(): void {
		$rows = [[Publisher::LAPSED, ['booking' => 'b-1']], [Publisher::LAPSED, ['booking' => 'b-2']]];

		$this->runJob(['vehicle' => 5, 'rows' => $rows]);

		$this->assertSame([[5, $rows]], $this->published);
	}

	/** @return array<string, array{\Throwable}> */
	public static function vehiclesNotFound(): array {
		return [
			'gone for good' => [new DoesNotExistException('gone')],
			'more than one' => [new MultipleObjectsReturnedException('two')],
		];
	}

	#[DataProvider('vehiclesNotFound')]
	public function testAVehicleNotFoundGetsNoRow(\Throwable $notFound): void {
		$this->runJob(['vehicle' => 5, 'rows' => [[Publisher::LAPSED, ['booking' => 'b-1']]]], $notFound);

		$this->assertSame([], $this->published);
	}

	/** Only Publisher queues the job; any other argument is no row of its making. */
	public function testAnArgumentPublisherDidNotWriteIsNoRow(): void {
		$this->runJob(['vehicle' => 5, 'subject' => Publisher::LAPSED, 'parameters' => ['booking' => 'b-1'], 'at' => 1_900_000_000]);

		$this->assertSame([], $this->published);
	}

	/** run() alone: start() asks the server for its logger. */
	private function runJob(mixed $argument, ?\Throwable $notFound = null): void {
		$vehicles = $this->createMock(VehicleMapper::class);
		$vehicles->method('findAnyById')->willReturnCallback(static function (int $id) use ($notFound): Vehicle {
			if ($notFound !== null) {
				throw $notFound;
			}
			$vehicle = new Vehicle();
			$vehicle->setId($id);

			return $vehicle;
		});
		$publisher = $this->createMock(Publisher::class);
		$publisher->method('publishQueued')->willReturnCallback(function (Vehicle $vehicle, array $rows): void {
			$this->published[] = [(int)$vehicle->getId(), $rows];
		});
		$job = new SystemRowJob($this->createMock(ITimeFactory::class), $vehicles, $publisher);

		(new \ReflectionMethod($job, 'run'))->invoke($job, $argument);
	}
}
