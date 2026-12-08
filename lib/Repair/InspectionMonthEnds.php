<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Repair;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Db\MaintenanceMapper;
use OCA\NextFleet\Db\Reminder;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Service\Reminders\NotificationService;
use OCA\NextFleet\Service\Reminders\ReminderCloses;
use OCA\NextFleet\Service\Reminders\ReminderEngine;
use OCA\NextFleet\Service\Reminders\ReminderService;
use OCP\AppFramework\Db\TTransactional;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Moves each inspection due a close counted before 1.1.0 to its month's end, as a close counts it
 * now (docs/architecture.md#reminder-engine, rule 4). Only on the upgrade from before 1.1.0.
 *
 * A day a close counted is one a record of the reminder stored as the due it set, or for a record
 * from before, which stored none, the day its work gives with the interval as it is now. Every
 * stored date of the reminder that is such a day moves: its due, and on each record, live or
 * deleted, the due it kept and the due it set. One day moves to one day wherever it is stored, so
 * what tells the closes apart (on top, the record above, an undo) still holds. Any other due stays:
 * it was typed, or a skip counted it, which leaves no record. A due typed on such a day moves too:
 * no row tells it from a counted one. A due a record from before counted stays once the interval
 * changed since: that record stored neither the due nor the interval it counted with.
 */
class InspectionMonthEnds implements IRepairStep {
	use TTransactional;

	public function __construct(
		private ReminderMapper $reminders,
		private MaintenanceMapper $records,
		private VehicleMapper $vehicles,
		private ReminderService $reminderService,
		private NotificationService $notifications,
		private IAppConfig $config,
		private IDBConnection $db,
	) {
	}

	public function getName(): string {
		return 'Move each HU/AU due date a maintenance record counted to the end of its month';
	}

	public function run(IOutput $output): void {
		$installed = $this->config->getValueString(Application::APP_ID, 'installed_version');
		// Empty on a first install, which has no reminder.
		if ($installed === '' || version_compare($installed, '1.1.0', '>=')) {
			return;
		}
		$moved = 0;
		foreach ($this->reminders->findVehicleIdsByTemplates(Jurisdictions::MONTH_END) as $vehicleId) {
			try {
				[$count, $told] = $this->atomicRetry(function () use ($vehicleId): array {
					$this->vehicles->hold($vehicleId);
					[$count, $told] = [0, []];
					foreach ($this->reminders->findAnyByTemplates($vehicleId, Jurisdictions::MONTH_END) as $reminder) {
						[$dates, $users] = $this->move($reminder);
						$count += $dates;
						$told[] = [$reminder, $users];
					}

					return [$count, $told];
				}, $this->db);
			} catch (\Throwable $e) {
				// A failed step fails the upgrade; one vehicle's reminders are not worth that.
				$output->warning('The HU/AU due dates of vehicle ' . $vehicleId . ' were not moved: ' . $e->getMessage());
				continue;
			}
			$moved += $count;
			try {
				foreach ($told as [$reminder, $users]) {
					foreach ($users as $user) {
						$this->notifications->withdraw($reminder, $user);
					}
				}
			} catch (\Throwable $e) {
				// The dates have committed; the notice left rings once more, for the old due.
				$output->warning('The HU/AU notices of vehicle ' . $vehicleId . ' were not withdrawn: ' . $e->getMessage());
			}
		}
		if ($moved > 0) {
			$output->info('Moved ' . $moved . ' HU/AU due dates to the end of their month');
		}
	}

	/**
	 * Moves each stored date of the reminder that a close counted to its month's end. The reminder
	 * is written as after a hand edit: its token moves and the points that moved ring again; a
	 * deleted one keeps its token, as a close leaves it (ReminderMapper::writeWhileDeleted()).
	 *
	 * @return array{int, list<string>} the dates moved, and the users whose notice to withdraw
	 */
	private function move(Reminder $reminder): array {
		$records = $this->records->findAnyClosing($reminder->getVehicleId(), (int)$reminder->getId());
		$ends = [];
		foreach ($records as $record) {
			$day = $record->getClosedOccurrence() === null
				? ReminderEngine::countedToTheDay($reminder, ReminderCloses::dayOf($record))
				: $record->getNextDueDate()?->format('Y-m-d');
			if ($day !== null) {
				$ends[$day] = ReminderEngine::monthEnd($day);
			}
		}
		$to = static fn (?string $day): ?string => $day === null ? null : $ends[$day] ?? $day;

		$count = 0;
		foreach ($records as $record) {
			$was = [$record->getClosedDueDate()?->format('Y-m-d'), $record->getNextDueDate()?->format('Y-m-d')];
			$is = array_map($to, $was);
			if ($is !== $was) {
				$count += count(array_diff_assoc($is, $was));
				// As plain days: the setter makes each a DateTime of the record's own.
				$record->setClosedDueDate($is[0]);
				$record->setNextDueDate($is[1]);
				$this->records->writeKept($record);
			}
		}

		$was = $reminder->getDueDate()?->format('Y-m-d');
		$due = $to($was);
		if ($due === $was) {
			return [$count, []];
		}
		$before = clone $reminder;
		$reminder->setDueDate(new \DateTime((string)$due));
		if (!ReminderEngine::over($reminder)) {
			$this->reminderService->reevaluate($reminder);
		}
		if ($reminder->getDeletedAt() !== null) {
			// Its delete withdrew every notice, but what was sent stays for its undo.
			$this->notifications->rearm($before, $reminder, standing: false);
			$this->reminders->writeWhileDeleted($reminder);

			return [$count + 1, []];
		}
		$this->reminders->updateChecked($reminder, $reminder->getUpdatedAt());

		// An occurrence that is over had its notice withdrawn then.
		return [$count + 1, $this->notifications->rearm($before, $reminder, standing: !ReminderEngine::over($reminder))];
	}
}
