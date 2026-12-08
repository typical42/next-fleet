<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\Db\MaintenanceMapper;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Repair\InspectionMonthEnds;
use OCA\NextFleet\Service\Entries\MaintenanceService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Reminders\ReminderService;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;

/**
 * An HU/AU is due at the end of the month the interval reaches (docs/architecture.md, rule 4).
 * Before 1.1.0 a close counted it to the day of the work; the upgrade moves each due a close
 * counted to its month's end.
 *
 * It writes to the instance it runs against (docs/development.md#testing).
 */
class InspectionMonthEndsTest extends TestCase {
	use Installed;

	/** Not a Nextcloud account: `user_id` and `created_by` are string columns with no key on them. */
	private const OWNER = 'nextfleet-test-alice';

	private MaintenanceService $maintenance;
	private ReminderService $reminders;
	private string $vehicle;

	protected function setUp(): void {
		$this->maintenance = \OCP\Server::get(MaintenanceService::class);
		$this->reminders = \OCP\Server::get(ReminderService::class);
		$this->forgetTestRows();
		$this->vehicle = \OCP\Server::get(VehicleService::class)->create(self::OWNER, ['plate' => 'B-XY 123', 'jurisdiction' => 'de'])->getUuid();
	}

	protected function tearDown(): void {
		$this->forgetTestRows();
	}

	/** The rows this suite invents, gone for real - a soft delete would outlive the run. */
	private function forgetTestRows(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		foreach (['fleet_vehicles' => 'user_id', 'fleet_access' => 'created_by', 'fleet_maintenance' => 'created_by', 'fleet_reminders' => 'created_by', 'fleet_reminder_receipts' => 'user_id'] as $table => $column) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter([self::OWNER], $qb::PARAM_STR_ARRAY)));
			$qb->executeStatement();
		}
	}

	/**
	 * Three closes as 1.0.0 left them: one from before the due was kept, two that kept it. The
	 * reminder's due and each due a record kept or set move to their month's end, so the stack still
	 * holds: each delete puts back the month's end, and the close from before is found on top at
	 * the due it now gives. Once: an upgrade from 1.1.0 on runs nothing, and a second run moves
	 * nothing more.
	 */
	public function testTheUpgradeMovesEachDueACloseCountedToItsMonthsEnd(): void {
		$huAu = $this->reminders->create(self::OWNER, $this->vehicle, ['template_key' => 'hu_au', 'due_date' => '2025-02-28']);
		$first = $this->close($huAu, '2025-02-10');
		$this->keptNothing($first['uuid']);
		$this->countedAsBefore($huAu['uuid'], null, '2027-02-10');
		$second = $this->close($huAu, '2027-02-14');
		$this->countedAsBefore($huAu['uuid'], $second['uuid'], '2029-02-14');
		$third = $this->close($huAu, '2029-02-10');
		$this->countedAsBefore($huAu['uuid'], $third['uuid'], '2031-02-10');
		$token = $this->reminder($huAu['uuid'])['updated_at'];
		$repair = \OCP\Server::get(InspectionMonthEnds::class);

		$this->asInstalled('1.1.0', fn () => $repair->run($this->createMock(IOutput::class)));
		$this->assertDue(['2031-02-10', 4], $huAu['uuid'], 'installed already: nothing runs');

		$output = $this->createMock(IOutput::class);
		// The step sweeps the whole instance, so the count may hold other suites' leftovers.
		$output->expects($this->once())->method('info')->with($this->matchesRegularExpression('/^Moved \d+ HU\/AU due dates to the end of their month$/'));
		$this->asInstalled('1.0.0', fn () => $repair->run($output));
		$moved = $this->reminder($huAu['uuid'])['updated_at'];
		$this->asInstalled('1.0.0', fn () => $repair->run($this->createMock(IOutput::class)));

		$this->assertDue(['2031-02-28', 4], $huAu['uuid']);
		$this->assertGreaterThan($token, $moved);
		$this->assertSame($moved, $this->reminder($huAu['uuid'])['updated_at'], 'a second run moves nothing');
		$this->assertSame(['2029-02-28', '2031-02-28'], $this->keptBy($third['uuid']));
		$this->assertSame(['2027-02-28', '2029-02-28'], $this->keptBy($second['uuid']));
		$this->assertSame([null, null], $this->keptBy($first['uuid']));

		$this->delete($third['uuid']);
		$this->assertDue(['2029-02-28', 3], $huAu['uuid']);
		$this->delete($second['uuid']);
		$this->assertDue(['2027-02-28', 2], $huAu['uuid']);
		$this->delete($first['uuid']);
		$this->assertDue(['2025-02-10', 1], $huAu['uuid']);
	}

	/**
	 * A record whose delete took its close back keeps the due it took back, and the due its close
	 * set: both move with the reminder, so its undo still closes the reminder, now at the month's
	 * end.
	 */
	public function testADeletedCloseStillClosesAgainAfterTheUpgrade(): void {
		$huAu = $this->reminders->create(self::OWNER, $this->vehicle, ['template_key' => 'hu_au', 'due_date' => '2025-02-28']);
		$first = $this->close($huAu, '2025-02-10');
		$this->countedAsBefore($huAu['uuid'], $first['uuid'], '2027-02-10');
		$second = $this->close($huAu, '2027-02-14');
		$this->countedAsBefore($huAu['uuid'], $second['uuid'], '2029-02-14');
		$deleted = $this->delete($second['uuid']);
		$this->assertDue(['2027-02-10', 2], $huAu['uuid']);

		$this->asInstalled('1.0.0', fn () => \OCP\Server::get(InspectionMonthEnds::class)->run($this->createMock(IOutput::class)));

		$this->assertDue(['2027-02-28', 2], $huAu['uuid']);
		$this->assertSame(['2025-02-28', '2027-02-28'], $this->keptBy($first['uuid']));
		$this->assertSame(['2027-02-28', '2029-02-28'], $this->keptBy($second['uuid']));
		$this->maintenance->restore(self::OWNER, $this->vehicle, $second['uuid'], $deleted['updated_at']);
		$this->assertDue(['2029-02-28', 3], $huAu['uuid']);
	}

	/**
	 * A due no close counted stays: one typed mid-month, as one a skip counted looks the same
	 * (ReminderService::dismiss() keeps no record). So does a due a close counted for any other
	 * template, which is due on the day.
	 */
	public function testTheUpgradeLeavesADueNoCloseCountedAndAnyOtherTemplate(): void {
		$typed = $this->reminders->create(self::OWNER, $this->vehicle, ['template_key' => 'hu_au', 'due_date' => '2027-06-15']);
		$brakes = $this->reminders->create(self::OWNER, $this->vehicle, ['template_key' => 'brake_fluid', 'due_date' => '2025-02-28']);
		$this->close($brakes, '2025-02-10');
		$tokens = [$this->reminder($typed['uuid'])['updated_at'], $this->reminder($brakes['uuid'])['updated_at']];

		$this->asInstalled('1.0.0', fn () => \OCP\Server::get(InspectionMonthEnds::class)->run($this->createMock(IOutput::class)));

		$this->assertDue(['2027-06-15', 1], $typed['uuid']);
		$this->assertDue(['2027-02-10', 2], $brakes['uuid']);
		$this->assertSame($tokens, [$this->reminder($typed['uuid'])['updated_at'], $this->reminder($brakes['uuid'])['updated_at']]);
	}

	/**
	 * @param array<string, mixed> $reminder
	 * @return array<string, mixed> the record's answer
	 */
	private function close(array $reminder, string $day): array {
		return $this->maintenance->record(self::OWNER, $this->vehicle, [
			'done_at' => self::on($day), 'done_at_off' => 0, 'title' => 'HU/AU', 'closes' => $reminder['uuid'],
		]);
	}

	/** @return array<string, mixed> the record's answer as the delete gave it */
	private function delete(string $recordUuid): array {
		$record = \OCP\Server::get(MaintenanceMapper::class)->findAnyByUuid($recordUuid);

		return $this->maintenance->delete(self::OWNER, $this->vehicle, $recordUuid, $record->getUpdatedAt());
	}

	/**
	 * The reminder's due, and the due the record's close set, as 1.0.0 counted them: on the day of
	 * the work. Null for a close from before, which kept nothing.
	 */
	private function countedAsBefore(string $reminderUuid, ?string $recordUuid, string $day): void {
		$db = \OCP\Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->update('fleet_reminders')
			->set('due_date', $qb->createNamedParameter(new \DateTime($day), Types::DATE))
			->where($qb->expr()->eq('uuid', $qb->createNamedParameter($reminderUuid)));
		$this->assertSame(1, $qb->executeStatement());
		if ($recordUuid === null) {
			return;
		}
		$qb = $db->getQueryBuilder();
		$qb->update('fleet_maintenance')
			->set('next_due_date', $qb->createNamedParameter(new \DateTime($day), Types::DATE))
			->where($qb->expr()->eq('uuid', $qb->createNamedParameter($recordUuid)));
		$this->assertSame(1, $qb->executeStatement());
	}

	/** The record as one from before the due was kept: it kept nothing and stored no due. */
	private function keptNothing(string $recordUuid): void {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('fleet_maintenance')
			->set('closed_due_date', $qb->createNamedParameter(null))
			->set('closed_due_odo', $qb->createNamedParameter(null))
			->set('closed_snoozed_until', $qb->createNamedParameter(null))
			->set('closed_occurrence', $qb->createNamedParameter(null))
			->set('next_due_date', $qb->createNamedParameter(null))
			->set('next_due_odo', $qb->createNamedParameter(null))
			->where($qb->expr()->eq('uuid', $qb->createNamedParameter($recordUuid)));
		$this->assertSame(1, $qb->executeStatement());
	}

	/** @return array{?string, ?string} the due the record kept, and the due its close set */
	private function keptBy(string $recordUuid): array {
		$record = \OCP\Server::get(MaintenanceMapper::class)->findAnyByUuid($recordUuid);

		return [$record->getClosedDueDate()?->format('Y-m-d'), $record->getNextDueDate()?->format('Y-m-d')];
	}

	/** @param array{string, int} $due the due date and the occurrence */
	private function assertDue(array $due, string $reminderUuid, string $message = ''): void {
		$reminder = $this->reminder($reminderUuid);
		$this->assertSame($due, [$reminder['due_date'], $reminder['occurrence']], $message);
	}

	/** @return array<string, mixed> the reminder in its wire form, live or deleted */
	private function reminder(string $reminderUuid): array {
		return \OCP\Server::get(ReminderMapper::class)->findAnyByUuid($reminderUuid)->jsonSerialize();
	}

	/** Mid-morning on that day, UTC. */
	private static function on(string $day): int {
		return (new \DateTimeImmutable($day . ' 10:00', new \DateTimeZone('UTC')))->getTimestamp();
	}
}
