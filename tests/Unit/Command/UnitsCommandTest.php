<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Command;

use OCA\NextFleet\Command\UnitsCommand;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Service\Units\UnitChange;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * What the command decides before the service sees a request. What the change writes is
 * Integration\UnitChangeTest's.
 */
class UnitsCommandTest extends TestCase {
	/** An undo has no preview: a dry run that undid would change what the admin only meant to see. */
	public function testAnUndoIsNotTakenAsADryRun(): void {
		$vehicle = new Vehicle();
		$vehicle->setUuid('v-1');
		$vehicle->setUpdatedAt(7);
		$mapper = $this->createMock(VehicleMapper::class);
		$mapper->method('findAnyByUuid')->willReturn($vehicle);
		$units = $this->createMock(UnitChange::class);
		$units->expects($this->never())->method('undoOf');
		$command = new CommandTester(new UnitsCommand($mapper, $units));

		$this->assertSame(Command::INVALID, $command->execute(['vehicle' => 'v-1', '--undo' => true, '--dry-run' => true], ['capture_stderr_separately' => true]));
		$this->assertStringContainsString('--undo has no dry run', $command->getErrorOutput());
	}

	/**
	 * The undo takes back what the newest change did, nothing else: a unit given with it would be
	 * dropped without a word.
	 *
	 * @dataProvider unitOptions
	 */
	public function testAnUndoTakesNoUnitToChange(string $option, string $value): void {
		$vehicle = new Vehicle();
		$vehicle->setUuid('v-1');
		$vehicle->setUpdatedAt(7);
		$mapper = $this->createMock(VehicleMapper::class);
		$mapper->method('findAnyByUuid')->willReturn($vehicle);
		$units = $this->createMock(UnitChange::class);
		$units->expects($this->never())->method('undoOf');
		$command = new CommandTester(new UnitsCommand($mapper, $units));

		$this->assertSame(Command::INVALID, $command->execute(['vehicle' => 'v-1', '--undo' => true, $option => $value], ['capture_stderr_separately' => true]));
		$this->assertStringContainsString('--undo takes no ' . $option, $command->getErrorOutput());
	}

	/** @return array<string, array{string, string}> */
	public static function unitOptions(): array {
		return [
			'counter' => ['--odo-unit', 'mi'],
			'volume' => ['--volume-unit', 'us_gal'],
			'gas' => ['--gas-unit', 'gge'],
			'convert' => ['--convert', 'odo_unit'],
		];
	}

	/** An entry saved between the preview and the change is converted too, and counted. */
	public function testTheChangePrintsHowManyValuesItWrote(): void {
		$vehicle = new Vehicle();
		$vehicle->setUuid('v-1');
		$vehicle->setUpdatedAt(7);
		$mapper = $this->createMock(VehicleMapper::class);
		$mapper->method('findAnyByUuid')->willReturn($vehicle);
		$units = $this->createMock(UnitChange::class);
		$units->method('previewOf')->willReturn(['units' => ['odo_unit' => ['from' => 'km', 'to' => 'mi', 'convert' => true]], 'reading' => null, 'fill_up' => null, 'tank_ml' => null, 'values' => 120, 'unfit' => []]);
		$units->method('changeOf')->willReturn(['values' => 123, 'change' => 41]);
		$command = new CommandTester(new UnitsCommand($mapper, $units));

		$this->assertSame(Command::SUCCESS, $command->execute(['vehicle' => 'v-1', '--odo-unit' => 'mi', '--convert' => 'odo_unit', '--output' => 'json']));
		$rows = json_decode($command->getDisplay(), true);
		$this->assertSame(['what' => 'values changed', 'before' => '', 'after' => '123'], $rows[array_key_last($rows)]);
	}

	/** A vehicle in the trash takes no write; restored, it takes the change as any other. */
	public function testAVehicleInTheTrashIsRestoredFirst(): void {
		$vehicle = new Vehicle();
		$vehicle->setUuid('v-1');
		$vehicle->setUpdatedAt(7);
		$vehicle->setDeletedAt(9);
		$mapper = $this->createMock(VehicleMapper::class);
		$mapper->method('findAnyByUuid')->willReturn($vehicle);
		$units = $this->createMock(UnitChange::class);
		$units->expects($this->never())->method('changeOf');
		$command = new CommandTester(new UnitsCommand($mapper, $units));

		$this->assertSame(Command::INVALID, $command->execute(['vehicle' => 'v-1', '--odo-unit' => 'mi'], ['capture_stderr_separately' => true]));
		$this->assertStringContainsString('nextfleet:restore', $command->getErrorOutput());
	}
}
