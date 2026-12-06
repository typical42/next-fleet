<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Controller\Ocs;

use OCA\NextFleet\Controller\Ocs;
use OCA\NextFleet\Service\Entries\EnergyService;
use OCA\NextFleet\Service\Entries\ExpenseService;
use OCA\NextFleet\Service\Entries\MaintenanceService;
use OCA\NextFleet\Service\Entries\TripService;
use OCA\NextFleet\Service\Entries\VehicleService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The OCS twin hands the whole request to its service, so a field it does not name still works.
 * But openapi.json is read off its parameters, and a field missing there is one no v1 client is
 * promised (docs/api.md#the-document).
 */
class TwinParametersTest extends TestCase {
	/** @return array<string, array{class-string, class-string}> */
	public static function writes(): array {
		return [
			'vehicle' => [VehicleService::class, Ocs\VehicleController::class],
			'fill-up' => [EnergyService::class, Ocs\EnergyController::class],
			'expense' => [ExpenseService::class, Ocs\ExpenseController::class],
			'record' => [MaintenanceService::class, Ocs\MaintenanceController::class],
			'trip' => [TripService::class, Ocs\TripController::class],
		];
	}

	/**
	 * @param class-string $service
	 * @param class-string $controller
	 */
	#[DataProvider('writes')]
	public function testEveryFieldAWriteTakesIsAParameterOfTheTwin(string $service, string $controller): void {
		/** @var array<string, mixed> $writable */
		$writable = (new \ReflectionClass($service))->getConstant('WRITABLE');
		foreach (['create', 'update'] as $method) {
			$parameters = array_map(
				static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
				(new \ReflectionMethod($controller, $method))->getParameters(),
			);
			foreach (array_keys($writable) as $field) {
				$this->assertContains($field, $parameters, $controller . '::' . $method);
			}
		}
	}

	/** @return array<string, array{class-string, string}> */
	public static function measuredWrites(): array {
		$writes = [];
		foreach (['Odometer', 'Trip', 'Energy', 'Maintenance', 'Reminder'] as $kind) {
			foreach (['create', 'update'] as $method) {
				$writes["$kind $method"] = ['OCA\\NextFleet\\Controller\\Ocs\\' . $kind . 'Controller', $method];
			}
		}
		$writes['check-out'] = [Ocs\BookingController::class, 'checkOut'];
		$writes['check-in'] = [Ocs\BookingController::class, 'checkIn'];

		return $writes;
	}

	/**
	 * Every write that carries a counter, volume or gas value takes the units its sheet showed
	 * (docs/api.md#units-the-sheet-showed), and says it can be refused for them.
	 *
	 * @param class-string $controller
	 */
	#[DataProvider('measuredWrites')]
	public function testEveryWriteOfAMeasuredValueTakesTheUnitsTheSheetShowed(string $controller, string $method): void {
		$reflected = new \ReflectionMethod($controller, $method);
		$parameters = array_map(static fn (\ReflectionParameter $parameter): string => $parameter->getName(), $reflected->getParameters());

		$this->assertContains('units', $parameters);
		$this->assertStringContainsString('@param array{odo_unit?: string, volume_unit?: string, gas_unit?: string}|null $units', (string)$reflected->getDocComment());
		$this->assertStringContainsString('units_changed', (string)$reflected->getDocComment());
	}
}
