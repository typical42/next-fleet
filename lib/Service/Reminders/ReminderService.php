<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Reminders;

use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Db\OdoReadingMapper;
use OCA\NextFleet\Db\Reminder;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Jurisdiction\IServiceTemplates;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Jurisdiction\ReminderTemplate;
use OCA\NextFleet\Service\Entries\Once;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Support\Field;
use OCA\NextFleet\Service\Units\ShownUnits;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Everything a Reminder is written under (docs/architecture.md#reminder-engine). Its state is
 * the engine's to move; this is what the sheet sets.
 *
 * @psalm-import-type NextFleetReminder from \OCA\NextFleet\ResponseDefinitions
 * @psalm-import-type NextFleetListedReminder from \OCA\NextFleet\ResponseDefinitions
 * @psalm-import-type NextFleetFleetReminder from \OCA\NextFleet\ResponseDefinitions
 * @psalm-import-type NextFleetReminderTemplate from \OCA\NextFleet\ResponseDefinitions
 */
class ReminderService {
	use TTransactional;

	/** The numbers a reminder is set with, each under its bound (docs/security.md). */
	private const BOUNDS = ['due_odo' => Field::COUNTER, 'lead_odo' => Field::COUNTER, 'recur_months' => Field::MONTHS, 'recur_odo' => Field::COUNTER];
	/**
	 * The states a reminder is still open in, most urgent first. A snooze silences it, so it sinks
	 * below one merely planned.
	 */
	private const URGENCY = [Reminder::OVERDUE => 0, Reminder::DUE => 1, Reminder::WARNED => 2, Reminder::PLANNED => 3, Reminder::SNOOZED => 4];

	public function __construct(
		private ReminderMapper $reminders,
		private VehicleService $vehicleService,
		private VehicleGate $gate,
		private VehicleMapper $vehicles,
		private IServiceTemplates $services,
		private Jurisdictions $jurisdictions,
		private OdoReadingMapper $readings,
		private ITimeFactory $time,
		private IDBConnection $db,
		private NotificationService $notifications,
		private UserZone $zones,
		private Publisher $activity,
	) {
	}

	/**
	 * The state is evaluated at now rather than read from the row, and nothing is written
	 * (docs/architecture.md#reminder-engine).
	 *
	 * @return list<NextFleetListedReminder> the vehicle's live reminders, in their wire form, each
	 *                                       with its `estimate` (ReminderEngine::estimate())
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not see this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 */
	public function list(string $userId, string $vehicleUuid): array {
		return $this->listed($this->gate->reach($userId, VehicleAccess::VIEW, $vehicleUuid));
	}

	/**
	 * The overview's read: every vehicle the user may see, as `list()` answers each, and each row
	 * names its `vehicle`. A sold vehicle has left the overview, so its reminders are not read.
	 *
	 * @return list<NextFleetFleetReminder>
	 */
	public function fleet(string $userId): array {
		return array_map(
			static fn (array $one): array => ['vehicle' => $one['vehicle']->getUuid()] + $one['reminder'],
			$this->fleetBeside($userId),
		);
	}

	/**
	 * The dashboard's read: `fleet()`'s open reminders, most urgent first, each beside its vehicle.
	 * The overview sorts the same rows in the browser; this is that order (src/utils/reminders.js
	 * `openByUrgency`) for a reader with no browser code: by state, then by the sooner of the due
	 * date and the estimate, a reminder with neither last in its state.
	 *
	 * @return list<array{vehicle: Vehicle, reminder: NextFleetListedReminder}>
	 */
	public function due(string $userId): array {
		$open = array_values(array_filter(
			$this->fleetBeside($userId),
			static fn (array $one): bool => isset(self::URGENCY[$one['reminder']['state']]),
		));
		// A plain day sorts as a string; no day sorts after every day.
		$soonest = static fn (array $reminder): string => min(array_filter(
			[$reminder['due_date'], $reminder['estimate'], '9999-12-31'],
			is_string(...),
		));
		usort($open, static fn (array $a, array $b): int => self::URGENCY[$a['reminder']['state']] <=> self::URGENCY[$b['reminder']['state']]
			?: $soonest($a['reminder']) <=> $soonest($b['reminder']));

		return $open;
	}

	/**
	 * @return list<array{vehicle: Vehicle, reminder: NextFleetListedReminder}>
	 */
	private function fleetBeside(string $userId): array {
		$byId = [];
		foreach ($this->vehicleService->list($userId) as $vehicle) {
			if ($vehicle->getLifecycle() !== Vehicle::DISPOSED) {
				$byId[(int)$vehicle->getId()] = $vehicle;
			}
		}
		// Every vehicle's reminders and pace in one query each, however large the fleet.
		$reminders = $this->reminders->findByVehicles(array_keys($byId));
		$now = $this->time->now();
		$paces = $this->paces(array_merge(...array_values($reminders)), $now);

		$rows = [];
		foreach ($byId as $vehicleId => $vehicle) {
			foreach ($this->wiredAt($vehicle, $reminders[$vehicleId] ?? [], $paces[$vehicleId] ?? [], $now) as $row) {
				$rows[] = ['vehicle' => $vehicle, 'reminder' => $row];
			}
		}

		return $rows;
	}

	/**
	 * @return list<NextFleetListedReminder>
	 */
	private function listed(Vehicle $vehicle): array {
		return $this->wired($vehicle, $this->reminders->findByVehicle((int)$vehicle->getId()));
	}

	/**
	 * Reminders of one vehicle as the list answers them, in the order given; sync answers its
	 * reminders through this too.
	 *
	 * @param list<Reminder> $reminders
	 * @return list<NextFleetListedReminder>
	 */
	public function wired(Vehicle $vehicle, array $reminders): array {
		$now = $this->time->now();

		return $this->wiredAt($vehicle, $reminders, $this->paces($reminders, $now)[(int)$vehicle->getId()] ?? [], $now);
	}

	/**
	 * The main chains a pace is read off (ReminderEngine::estimate()), for the vehicles these
	 * reminders hang off - only the window, not the whole chain, and only where a reminder goes
	 * by km. `$now` is the one wiredAt() estimates at, so the window ends where it looks.
	 *
	 * @param list<Reminder> $reminders
	 * @return array<int, list<OdoReading>> by vehicle
	 */
	private function paces(array $reminders, \DateTimeImmutable $now): array {
		$ids = [];
		foreach ($reminders as $reminder) {
			if ($reminder->getMode() !== Reminder::DATE) {
				$ids[$reminder->getVehicleId()] = true;
			}
		}
		$at = $now->getTimestamp();

		return $this->readings->findMainWithin(array_keys($ids), $at - ReminderEngine::PACE_WINDOW, $at);
	}

	/**
	 * @param list<Reminder> $reminders
	 * @param list<OdoReading> $pace the vehicle's main chain over the pace window
	 * @return list<NextFleetListedReminder>
	 */
	private function wiredAt(Vehicle $vehicle, array $reminders, array $pace, \DateTimeImmutable $now): array {
		// The newest value, flagged or not, as the odometer caches it on every write.
		$odo = $vehicle->getOdoValue();

		return array_map(
			static fn (Reminder $reminder): array => [
				'state' => ReminderEngine::evaluate($reminder, $now, $odo)['state'],
				'estimate' => ReminderEngine::estimate($reminder, $pace, $now),
			] + $reminder->jsonSerialize(),
			$reminders,
		);
	}

	/**
	 * What the sheet may start a reminder from on this vehicle, with what each fills in.
	 *
	 * `first_due_months` is set on the inspection only: a new vehicle's first one may come later
	 * than its cadence, and the sticker question prefills from it.
	 *
	 * @return list<NextFleetReminderTemplate>
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not see this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 */
	public function templates(string $userId, string $vehicleUuid): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::VIEW, $vehicleUuid);
		$scheme = $this->jurisdictions->get($vehicle->getJurisdiction())->inspectionScheme();
		$inspection = $scheme?->template($vehicle->getVehicleType())->key;

		return array_map(static fn (ReminderTemplate $template): array => [
			'key' => $template->key,
			'mode' => $template->mode,
			'recur_months' => $template->recurMonths,
			'recur_odo' => $template->recurOdo,
			'lead_odo' => $template->leadOdo,
			'first_due_months' => $template->key === $inspection ? $scheme?->firstDueMonths($vehicle->getVehicleType()) : null,
		], $this->offered($vehicle));
	}

	/**
	 * Writes one reminder, from a template or under the user's own title. A template fills what
	 * the request left out; the due date or counter reading is always the request's.
	 *
	 * @param array<string, mixed> $fields
	 * @return NextFleetReminder the row as written, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not write this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \InvalidArgumentException if a field is not what its column holds
	 */
	public function create(string $userId, string $vehicleUuid, array $fields): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::EDIT, $vehicleUuid);
		$once = Once::of(
			$fields,
			$this->reminders,
			static fn (Reminder $row): bool => $row->getVehicleId() === (int)$vehicle->getId(),
			static fn (Reminder $row): array => $row->jsonSerialize(),
		);

		return $once->run(fn (): array => $this->insert($userId, $vehicle, $fields, $once));
	}

	/**
	 * What create() writes once it knows the request is no retry.
	 *
	 * @param array<string, mixed> $fields
	 * @param Once<Reminder> $once
	 * @return NextFleetReminder
	 * @throws \InvalidArgumentException
	 */
	private function insert(string $userId, Vehicle $vehicle, array $fields, Once $once): array {
		$reminder = new Reminder();
		$once->stamp($reminder);
		$reminder->setVehicleId((int)$vehicle->getId());
		$reminder->setCreatedBy($userId);
		$reminder->setState(Reminder::PLANNED);
		$reminder->setOccurrence(1);
		$key = Field::read('template_key', 'text', 32, $fields['template_key'] ?? null);

		// Retried on a deadlock (docs/architecture.md#concurrency).
		$written = $this->atomicRetry(function () use ($vehicle, $reminder, $once, $fields, $key): Reminder {
			$this->vehicles->holdUnits($vehicle);
			$once->check();
			ShownUnits::check($vehicle, $fields);
			// Under the hold: a template's interval is in the counter unit the vehicle has now.
			$template = is_string($key) ? $this->template($vehicle, $key) : null;
			$reminder->setTemplateKey($template?->key);
			$this->apply($reminder, $fields, $template);

			return $this->reminders->insert($reminder);
		}, $this->db);

		return $written->jsonSerialize();
	}

	/**
	 * Rewrites what the sheet sets. The template, the state and the occurrence stay: the first is
	 * what the reminder is, the others are the engine's. A template fills only at creation, so a
	 * field left out here is cleared.
	 *
	 * @param array<string, mixed> $fields
	 * @param int $expectedUpdatedAt the `updated_at` the client read
	 * @return NextFleetReminder the row as it now stands, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not write this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if the reminder has changed since
	 * @throws \InvalidArgumentException if a field is not what its column holds
	 */
	public function update(string $userId, string $vehicleUuid, string $reminderUuid, int $expectedUpdatedAt, array $fields): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::EDIT, $vehicleUuid);

		[$updated, $told] = $this->atomicRetry(function () use ($vehicle, $reminderUuid, $expectedUpdatedAt, $fields): array {
			$this->vehicles->holdUnits($vehicle);
			$reminder = $this->reminders->findOnVehicle((int)$vehicle->getId(), $reminderUuid);
			ShownUnits::check($vehicle, $fields);
			$was = clone $reminder;
			$this->apply($reminder, $fields, null);
			$updated = $this->reminders->updateChecked($reminder, $expectedUpdatedAt);

			return [$updated, $this->notifications->rearm($was, $updated)];
		}, $this->db);
		// After the commit, as the sweep sends: a rollback would leave the receipt and no notice.
		foreach ($told as $recipient) {
			$this->notifications->withdraw($updated, $recipient);
		}

		return $updated->jsonSerialize();
	}

	/**
	 * Ends the reminder, recurrence and all. Dismissing skips one occurrence; this is the explicit
	 * act rule 6 asks for, so it takes EDIT, not DELETE.
	 *
	 * @return NextFleetReminder the row as it was left, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not write this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if the reminder has changed since
	 */
	public function delete(string $userId, string $vehicleUuid, string $reminderUuid, int $expectedUpdatedAt): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::EDIT, $vehicleUuid);

		$deleted = $this->atomicRetry(function () use ($vehicle, $reminderUuid, $expectedUpdatedAt): Reminder {
			$this->vehicles->hold((int)$vehicle->getId());
			$reminder = $this->reminders->findAnyOnVehicle((int)$vehicle->getId(), $reminderUuid);

			return $reminder->getDeletedAt() !== null ? $reminder : $this->reminders->softDelete($reminder, $expectedUpdatedAt);
		}, $this->db);
		// The job reads live reminders only, so it would never take this one's back.
		$this->notifications->withdraw($deleted);

		return $deleted->jsonSerialize();
	}

	/**
	 * Undo, on the token the delete answered with (TripService::restore()).
	 *
	 * @return NextFleetReminder the row as it now stands, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not write this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if the reminder has changed since, or was never deleted
	 */
	public function restore(string $userId, string $vehicleUuid, string $reminderUuid, int $expectedUpdatedAt): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::EDIT, $vehicleUuid);

		return $this->atomicRetry(function () use ($vehicle, $reminderUuid, $expectedUpdatedAt): array {
			$this->vehicles->hold((int)$vehicle->getId());
			$reminder = $this->reminders->findAnyOnVehicle((int)$vehicle->getId(), $reminderUuid);

			return $this->reminders->restoreChecked($reminder, $expectedUpdatedAt)->jsonSerialize();
		}, $this->db);
	}

	/**
	 * Silences every channel until that day starts where the user is (snoozeOf()), when the
	 * reminder is back where it stands. The due date stays (rule 6).
	 *
	 * @param mixed $until a plain day, YYYY-MM-DD
	 * @param mixed $off the caller's UTC offset in minutes where that day starts; null from a client that sends none
	 * @return NextFleetReminder the row as it now stands, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not write this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if the reminder has changed since
	 * @throws \InvalidArgumentException if the day is not to come, the offset is none, or the
	 *                                   occurrence is over
	 */
	public function snooze(string $userId, string $vehicleUuid, string $reminderUuid, int $expectedUpdatedAt, mixed $until, mixed $off = null): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::EDIT, $vehicleUuid);
		$snooze = $this->snoozeOf($userId, Field::day('until', $until)->format('Y-m-d'), $off === null ? null : Field::offset('off', $off));
		if ($snooze->endsAt() <= $this->time->getTime()) {
			throw new \InvalidArgumentException('until is a day still to come');
		}

		$snoozed = $this->atomicRetry(function () use ($vehicle, $reminderUuid, $expectedUpdatedAt, $snooze): Reminder {
			$this->vehicles->hold((int)$vehicle->getId());
			$reminder = $this->findOpen((int)$vehicle->getId(), $reminderUuid);
			Snooze::put($snooze, $reminder);
			$reminder->setState(Reminder::SNOOZED);

			return $this->reminders->updateChecked($reminder, $expectedUpdatedAt);
		}, $this->db);
		$this->notifications->withdraw($snoozed);
		$this->activity->publish($vehicle, Publisher::SNOOZED, ['reminder' => $snoozed->getUuid()], $userId);

		return $snoozed->jsonSerialize();
	}

	/**
	 * Skips this occurrence. A recurring reminder moves on a recurrence from the planned due, not
	 * from today, since nothing was done; one that does not recur is left dismissed.
	 *
	 * @return NextFleetReminder the row as it now stands, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not write this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if the reminder has changed since
	 * @throws \InvalidArgumentException if the occurrence is already over
	 */
	public function dismiss(string $userId, string $vehicleUuid, string $reminderUuid, int $expectedUpdatedAt): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::EDIT, $vehicleUuid);

		$dismissed = $this->atomicRetry(function () use ($vehicle, $reminderUuid, $expectedUpdatedAt): Reminder {
			$vehicleId = (int)$vehicle->getId();
			$this->vehicles->hold($vehicleId);
			$reminder = $this->findOpen($vehicleId, $reminderUuid);

			if (ReminderEngine::advance($reminder, $reminder->getDueDate()?->format('Y-m-d'), $reminder->getDueOdo())) {
				$this->reevaluate($reminder);
			} else {
				Snooze::put(null, $reminder);
				$reminder->setState(Reminder::DISMISSED);
			}

			return $this->reminders->updateChecked($reminder, $expectedUpdatedAt);
		}, $this->db);
		$this->notifications->withdraw($dismissed);
		$this->activity->publish($vehicle, Publisher::DISMISSED, ['reminder' => $dismissed->getUuid()], $userId);

		return $dismissed->jsonSerialize();
	}

	/**
	 * Where a reminder stands now that its occurrence starts afresh: the old state must not carry
	 * over, so it is evaluated from planned, against the newest counter. A dismissal starts one, and
	 * so does a close (ReminderCloses).
	 */
	public function reevaluate(Reminder $reminder): void {
		$reminder->setState(Reminder::PLANNED);
		$odo = $this->readings->findNewestAtOrBefore($reminder->getVehicleId(), OdoReading::MAIN, $this->time->getTime())?->getValue();
		$reminder->setState(ReminderEngine::evaluate($reminder, $this->time->now(), $odo)['state']);
	}

	/**
	 * A reminder whose occurrence is still running (ReminderEngine::over()): one a snooze, a
	 * dismissal or a close may act on.
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \InvalidArgumentException
	 */
	public function findOpen(int $vehicleId, string $reminderUuid): Reminder {
		$reminder = $this->reminders->findOnVehicle($vehicleId, $reminderUuid);
		if (ReminderEngine::over($reminder)) {
			throw new \InvalidArgumentException('this occurrence is over');
		}

		return $reminder;
	}

	/**
	 * A snooze until a day the user picked in their own calendar, ending at its midnight where they
	 * are: in their Nextcloud zone, or at the offset their client sent, else in UTC, the server's
	 * day. With both, the later of the two midnights, unlike Take it now (BookingService::dayEnd()):
	 * away from their zone the sheet offers the browser's tomorrow, and a snooze to either day ends
	 * none in the past.
	 *
	 * @param string $until a plain day, YYYY-MM-DD
	 */
	private function snoozeOf(string $userId, string $until, ?int $off): Snooze {
		$zone = $this->zones->own($userId);
		$inZone = $zone === null ? null : Snooze::inZone($until, $zone);

		$sent = $off === null ? null : new Snooze($until, $off);

		return Snooze::later($inZone, $sent) ?? new Snooze($until);
	}

	/**
	 * The template a key names on this vehicle: a service interval, or the inspection its
	 * jurisdiction requires for its type.
	 *
	 * @throws \InvalidArgumentException if the vehicle offers no such template
	 */
	private function template(Vehicle $vehicle, string $key): ReminderTemplate {
		foreach ($this->offered($vehicle) as $template) {
			if ($template->key === $key) {
				return $template;
			}
		}

		throw new \InvalidArgumentException('template_key is not a template this vehicle offers');
	}

	/** @return list<ReminderTemplate> the service intervals, then the inspection where there is one, on the vehicle's counter */
	private function offered(Vehicle $vehicle): array {
		$offered = $this->services->all();
		$scheme = $this->jurisdictions->get($vehicle->getJurisdiction())->inspectionScheme();
		if ($scheme !== null) {
			$offered[] = $scheme->template($vehicle->getVehicleType());
		}

		return array_map(static fn (ReminderTemplate $template): ReminderTemplate => $template->on($vehicle->getOdoUnit()), $offered);
	}

	/**
	 * What the sheet sets, checked against the mode: a date reminder takes no counter and an
	 * odometer one no date, since a field the engine never reads is one the sheet shows wrong.
	 *
	 * @param array<string, mixed> $fields
	 * @param ?ReminderTemplate $defaults what fills a field the request left out
	 * @throws \InvalidArgumentException
	 */
	private function apply(Reminder $reminder, array $fields, ?ReminderTemplate $defaults): void {
		$title = Field::read('title', 'text', 255, $fields['title'] ?? null);
		if ($reminder->getTemplateKey() === null && $title === null) {
			throw new \InvalidArgumentException('title is a field every reminder without a template carries');
		}
		if ($reminder->getTemplateKey() !== null && $title !== null) {
			// A template's title translates; a stored one would not (CONTEXT.md, Reminder Template).
			throw new \InvalidArgumentException('title comes from the template');
		}
		$reminder->setTitle(is_string($title) ? $title : null);

		$mode = Field::read('mode', 'word', [Reminder::DATE, Reminder::ODO, Reminder::EITHER], $fields['mode'] ?? null) ?? $defaults?->mode;
		if (!is_string($mode)) {
			throw new \InvalidArgumentException('mode is a field every reminder carries');
		}
		$reminder->setMode($mode);
		$byDate = $mode !== Reminder::ODO;
		$byOdo = $mode !== Reminder::DATE;

		$dueDate = $fields['due_date'] ?? null;
		$dueDate = $dueDate === null || $dueDate === '' ? null : Field::day('due_date', $dueDate);
		$dueOdo = self::count('due_odo', $fields);
		// A field the request names, even empty, is one the user cleared; only an absent one is
		// the template's to fill.
		$filled = static fn (string $column, bool $read, ?int $default): ?int => array_key_exists($column, $fields) || !$read
			? self::count($column, $fields)
			: $default;
		$leadOdo = $filled('lead_odo', $byOdo, $defaults?->leadOdo);
		$recurMonths = $filled('recur_months', $byDate, $defaults?->recurMonths);
		$recurOdo = $filled('recur_odo', $byOdo, $defaults?->recurOdo);

		if ($byDate && $dueDate === null) {
			throw new \InvalidArgumentException('due_date is a field every reminder by date carries');
		}
		if ($byOdo && $dueOdo === null) {
			throw new \InvalidArgumentException('due_odo is a field every reminder by odometer carries');
		}
		if (!$byDate && ($dueDate !== null || $recurMonths !== null)) {
			throw new \InvalidArgumentException('due_date and recur_months are for a reminder by date');
		}
		if (!$byOdo && ($dueOdo !== null || $leadOdo !== null || $recurOdo !== null)) {
			throw new \InvalidArgumentException('due_odo, lead_odo and recur_odo are for a reminder by odometer');
		}
		if ($byDate && $byOdo && ($recurMonths === null) !== ($recurOdo === null)) {
			// The next occurrence would keep the old due on the other axis, and be due at once. And a
			// record closing it would keep a due where its close sets none (the null rule, ClosedDue).
			throw new \InvalidArgumentException('a reminder by either recurs by both or by neither');
		}
		if ($recurMonths === 0 || $recurOdo === 0) {
			// It would fall due again the moment it was done.
			throw new \InvalidArgumentException('a recurrence is more than zero');
		}

		$reminder->setDueDate($dueDate);
		$reminder->setDueOdo($dueOdo);
		$reminder->setLeadOdo($leadOdo);
		$reminder->setRecurMonths($recurMonths);
		$reminder->setRecurOdo($recurOdo);

		// An unanswered point is the column's default, as the entity reads it.
		$fresh = new Reminder();
		$reminder->setWarnMonthBefore(self::flag('warn_month_before', $fields) ?? $fresh->getWarnMonthBefore());
		$reminder->setWarnMonthStart(self::flag('warn_month_start', $fields) ?? $fresh->getWarnMonthStart());
		$reminder->setWarnDueDate(self::flag('warn_due_date', $fields) ?? $fresh->getWarnDueDate());
	}

	/**
	 * @param key-of<self::BOUNDS> $column
	 * @param array<string, mixed> $fields
	 * @throws \InvalidArgumentException
	 */
	private static function count(string $column, array $fields): ?int {
		$value = Field::read($column, 'count', self::BOUNDS[$column], $fields[$column] ?? null);

		return is_int($value) ? $value : null;
	}

	/**
	 * @param array<string, mixed> $fields
	 * @throws \InvalidArgumentException
	 */
	private static function flag(string $column, array $fields): ?bool {
		$value = Field::read($column, 'flag', null, $fields[$column] ?? null);

		return is_bool($value) ? $value : null;
	}
}
