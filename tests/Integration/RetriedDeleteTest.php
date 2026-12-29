<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Controller;
use OCA\NextFleet\Controller\Ocs;
use OCA\NextFleet\Db\Audit;
use OCA\NextFleet\Db\AuditMapper;
use OCA\NextFleet\Service\Entries\EnergyService;
use OCA\NextFleet\Service\Entries\ExpenseService;
use OCA\NextFleet\Service\Entries\MaintenanceService;
use OCA\NextFleet\Service\Entries\OdometerService;
use OCA\NextFleet\Service\Entries\OutageService;
use OCA\NextFleet\Service\Entries\TripService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Pool\BudgetService;
use OCA\NextFleet\Service\Pool\CostCentreService;
use OCA\NextFleet\Service\Pool\PartnerService;
use OCA\NextFleet\Service\Reminders\ReminderService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * A delete sent again after its answer was lost is answered as the first one was: 200, with the
 * row as the delete left it, so its token still takes the undo (docs/api.md#retried-deletes).
 * Papers and grants need real accounts and files, so DocumentTest and GrantTest hold theirs.
 *
 * It writes to the instance it runs against (docs/development.md#testing).
 */
class RetriedDeleteTest extends TestCase {
	/** Not Nextcloud accounts: `user_id` is a string column with no key on it. */
	private const OWNER = 'nextfleet-test-alice';
	private const STRANGER = 'nextfleet-test-bob';
	private const TABLES = ['fleet_vehicles' => 'user_id', 'fleet_odo_readings' => 'created_by', 'fleet_trips' => 'created_by', 'fleet_audit' => 'created_by',
		'fleet_energy' => 'created_by', 'fleet_maintenance' => 'created_by', 'fleet_expenses' => 'created_by', 'fleet_reminders' => 'created_by',
		'fleet_reminder_recipients' => 'created_by', 'fleet_bookings' => 'created_by', 'fleet_budgets' => 'created_by', 'fleet_outages' => 'created_by',
		'fleet_cost_centres' => 'user_id', 'fleet_partners' => 'user_id'];

	private string $vehicle;

	protected function setUp(): void {
		$this->forgetTestRows();
		$this->vehicle = $this->service(VehicleService::class)->create(self::OWNER, ['plate' => 'B-XY 123', 'currency' => 'EUR'])->getUuid();
	}

	protected function tearDown(): void {
		$this->forgetTestRows();
	}

	/** The rows this suite invents, gone for real - a soft delete would outlive the run. */
	private function forgetTestRows(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		foreach (self::TABLES as $table => $column) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter([self::OWNER, self::STRANGER], IQueryBuilder::PARAM_STR_ARRAY)));
			$qb->executeStatement();
		}
	}

	/**
	 * @template T of object
	 * @param class-string<T> $class
	 * @return T
	 */
	private function service(string $class): object {
		return \OCP\Server::get($class);
	}

	/**
	 * A controller of either door as its route reaches it.
	 *
	 * @template T of object
	 * @param class-string<T> $class
	 * @param class-string $service
	 * @param array<string, mixed> $params
	 * @return T
	 */
	private function door(string $class, string $service, array $params, string $userId = self::OWNER): object {
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn($params);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($userId);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return new $class(Application::APP_ID, $request, $this->service($service), $session);
	}

	/** @return array<array-key, mixed> the body as a client decodes it */
	private static function body(DataResponse $response): array {
		return json_decode((string)json_encode($response->getData()), true);
	}

	/**
	 * Per door, a fresh row, deleted twice on the token it was read with: both answers 200, the
	 * second the first's body.
	 *
	 * @param list<class-string> $doors the internal controller and its OCS twin
	 * @param class-string $service
	 * @param \Closure(): array{string, int} $create a new row's uuid and token
	 * @param \Closure(object, string): DataResponse $delete
	 * @return list<array<array-key, mixed>> per door, the first answer's body
	 */
	private function twice(array $doors, string $service, \Closure $create, \Closure $delete): array {
		$bodies = [];
		foreach ($doors as $class) {
			[$uuid, $token] = $create();
			$first = $delete($this->door($class, $service, ['updated_at' => $token]), $uuid);
			$again = $delete($this->door($class, $service, ['updated_at' => $token]), $uuid);

			$this->assertSame(Http::STATUS_OK, $first->getStatus(), $class);
			$this->assertSame(Http::STATUS_OK, $again->getStatus(), $class);
			$this->assertSame(self::body($first), self::body($again), $class);
			$bodies[] = self::body($first);
		}

		return $bodies;
	}

	public function testAFillUpDeletedAgainAnswersItsDelete(): void {
		$odo = 1000;
		$this->twice(
			[Controller\EnergyController::class, Ocs\EnergyController::class],
			EnergyService::class,
			function () use (&$odo): array {
				$row = $this->service(EnergyService::class)->record(self::OWNER, $this->vehicle, ['filled_at' => 1750000000 + $odo, 'filled_at_off' => 120, 'energy' => 'diesel', 'amount' => 42000, 'odo' => $odo += 100]);

				return [$row['uuid'], $row['updated_at']];
			},
			fn (object $door, string $uuid): DataResponse => $door->delete($this->vehicle, $uuid),
		);
	}

	/** Under Logbook Mode a void is a row in the trail; its retry adds none. */
	public function testATripVoidedAgainAnswersItsVoidAndTrailsOnce(): void {
		$vehicles = $this->service(VehicleService::class);
		$vehicles->update(self::OWNER, $this->vehicle, $vehicles->find(self::OWNER, $this->vehicle)->getUpdatedAt(), ['logbook_mode' => true]);
		$odo = 1000;
		$trips = [];
		$this->twice(
			[Controller\TripController::class, Ocs\TripController::class],
			TripService::class,
			function () use (&$odo, &$trips): array {
				$trip = $this->service(TripService::class)->record(self::OWNER, $this->vehicle, ['started_at' => 1750000000 + 10 * $odo, 'started_at_off' => 120, 'ended_at' => 1750000000 + 10 * $odo + 600, 'ended_at_off' => 120, 'start_odo' => $odo, 'end_odo' => $odo += 100, 'category' => 'private']);
				$trips[] = $trip;

				return [$trip->getUuid(), $trip->getUpdatedAt()];
			},
			fn (object $door, string $uuid): DataResponse => $door->delete($this->vehicle, $uuid),
		);

		foreach ($trips as $trip) {
			$trail = \OCP\Server::get(AuditMapper::class)->findForEntity(Audit::TRIP, (int)$trip->getId());
			$this->assertSame(['created', 'voided'], array_map(static fn (Audit $row): mixed => $row->getDiffJson()['change'], $trail));
		}
	}

	public function testAMaintenanceRecordDeletedAgainAnswersItsDelete(): void {
		$this->twice(
			[Controller\MaintenanceController::class, Ocs\MaintenanceController::class],
			MaintenanceService::class,
			function (): array {
				$row = $this->service(MaintenanceService::class)->record(self::OWNER, $this->vehicle, ['done_at' => 1750000000, 'done_at_off' => 120, 'title' => 'Oil change']);

				return [$row['uuid'], $row['updated_at']];
			},
			fn (object $door, string $uuid): DataResponse => $door->delete($this->vehicle, $uuid),
		);
	}

	public function testAnOdometerEntryDeletedAgainAnswersItsDelete(): void {
		$value = 1000;
		$this->twice(
			[Controller\OdometerController::class, Ocs\OdometerController::class],
			OdometerService::class,
			function () use (&$value): array {
				$row = $this->service(OdometerService::class)->record(self::OWNER, $this->vehicle, ['read_at' => 1750000000 + $value, 'read_at_off' => 120, 'value' => $value += 100]);

				return [$row->getUuid(), $row->getUpdatedAt()];
			},
			fn (object $door, string $uuid): DataResponse => $door->delete($this->vehicle, $uuid),
		);
	}

	public function testAnExpenseDeletedAgainAnswersItsDelete(): void {
		$this->twice(
			[Controller\ExpenseController::class, Ocs\ExpenseController::class],
			ExpenseService::class,
			function (): array {
				$row = $this->service(ExpenseService::class)->record(self::OWNER, $this->vehicle, ['spent_at' => 1750000000, 'spent_at_off' => 120, 'amount' => 64000]);

				return [$row['uuid'], $row['updated_at']];
			},
			fn (object $door, string $uuid): DataResponse => $door->delete($this->vehicle, $uuid),
		);
	}

	public function testAReminderDeletedAgainAnswersItsDelete(): void {
		$this->twice(
			[Controller\ReminderController::class, Ocs\ReminderController::class],
			ReminderService::class,
			function (): array {
				$row = $this->service(ReminderService::class)->create(self::OWNER, $this->vehicle, ['template_key' => 'oil_change', 'due_date' => '2027-03-31', 'due_odo' => 135000]);

				return [$row['uuid'], $row['updated_at']];
			},
			fn (object $door, string $uuid): DataResponse => $door->delete($this->vehicle, $uuid),
		);
	}

	public function testABudgetDeletedAgainAnswersItsDelete(): void {
		$year = 2030;
		$this->twice(
			[Controller\BudgetController::class, Ocs\BudgetController::class],
			BudgetService::class,
			function () use (&$year): array {
				$row = $this->service(BudgetService::class)->create(self::OWNER, $this->vehicle, ['year' => ++$year, 'amount' => 500000, 'net' => true]);

				return [$row['uuid'], $row['updated_at']];
			},
			fn (object $door, string $uuid): DataResponse => $door->delete($this->vehicle, $uuid),
		);
	}

	public function testAnOutageDeletedAgainAnswersItsDelete(): void {
		$this->twice(
			[Controller\OutageController::class, Ocs\OutageController::class],
			OutageService::class,
			function (): array {
				$row = $this->service(OutageService::class)->set(self::OWNER, $this->vehicle, ['status' => 'defective', 'started_at_off' => 120]);

				return [$row['uuid'], $row['updated_at']];
			},
			fn (object $door, string $uuid): DataResponse => $door->delete($this->vehicle, $uuid),
		);
	}

	public function testACostCentreDeletedAgainAnswersItsDelete(): void {
		$n = 0;
		$this->twice(
			[Controller\CostCentreController::class, Ocs\CostCentreController::class],
			CostCentreService::class,
			function () use (&$n): array {
				$row = $this->service(CostCentreService::class)->create(self::OWNER, ['code' => null, 'name' => 'Sales ' . ++$n]);

				return [$row['uuid'], $row['updated_at']];
			},
			static fn (object $door, string $uuid): DataResponse => $door->delete($uuid),
		);
	}

	public function testAPartnerDeletedAgainAnswersItsDelete(): void {
		$odo = 1000;
		$this->twice(
			[Controller\PartnerController::class, Ocs\PartnerController::class],
			PartnerService::class,
			function () use (&$odo): array {
				$trip = $this->service(TripService::class)->record(self::OWNER, $this->vehicle, ['started_at' => 1750000000 + 10 * $odo, 'started_at_off' => 120, 'ended_at' => 1750000000 + 10 * $odo + 600, 'ended_at_off' => 120, 'start_odo' => $odo, 'end_odo' => $odo += 100, 'category' => 'business', 'partner' => 'ACME ' . $odo]);
				$row = $this->service(PartnerService::class)->show(self::OWNER, (string)$trip->getPartnerUuid());

				return [$row['uuid'], $row['updated_at']];
			},
			static fn (object $door, string $uuid): DataResponse => $door->delete($uuid),
		);
	}

	/** The undo of a vehicle's delete needs the token the delete answered, and its retry gives it. */
	public function testAVehicleDeletedAgainAnswersItsDelete(): void {
		$n = 0;
		$this->twice(
			[Controller\VehicleController::class, Ocs\VehicleController::class],
			VehicleService::class,
			function () use (&$n): array {
				$row = $this->service(VehicleService::class)->create(self::OWNER, ['plate' => 'B-XY ' . ++$n]);

				return [$row->getUuid(), $row->getUpdatedAt()];
			},
			static fn (object $door, string $uuid): DataResponse => $door->delete($uuid),
		);
	}

	/** A deleted row is answered only to whom the gate let delete it: to anybody else as before. */
	public function testARetryByAnotherIsRefusedAsTheDeleteWouldBe(): void {
		$vehicle = $this->service(VehicleService::class)->find(self::OWNER, $this->vehicle);
		$this->service(VehicleService::class)->delete(self::OWNER, $this->vehicle, $vehicle->getUpdatedAt());
		$centre = $this->service(CostCentreService::class)->create(self::OWNER, ['code' => null, 'name' => 'Sales']);
		$this->service(CostCentreService::class)->delete(self::OWNER, $centre['uuid'], $centre['updated_at']);

		$vehicleAgain = $this->door(Controller\VehicleController::class, VehicleService::class, ['updated_at' => $vehicle->getUpdatedAt()], self::STRANGER)->delete($this->vehicle);
		$centreAgain = $this->door(Controller\CostCentreController::class, CostCentreService::class, ['updated_at' => $centre['updated_at']], self::STRANGER)->delete($centre['uuid']);

		$this->assertSame(Http::STATUS_FORBIDDEN, $vehicleAgain->getStatus());
		$this->assertSame(Http::STATUS_FORBIDDEN, $centreAgain->getStatus());
	}
}
