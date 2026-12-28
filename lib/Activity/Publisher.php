<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Activity;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\BackgroundJob\SystemRowJob;
use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Entries\AfterCommit;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCP\Activity\IManager;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use Psr\Log\LoggerInterface;

/**
 * Publishes an Activity Row to Nextcloud's Activity app: a copy for each person who sees the
 * vehicle, but not for the one who did it (docs/adr/0015-an-activity-row-holds-ids.md); an expense,
 * or an import that made one, only for those who may see its amount. A row holds ids and what the record
 * cannot tell later; Provider puts the names in when it is read.
 *
 * Every row also carries `actor`, the uid of who did it, unless the system did: a mail is built from
 * the Activity app's queue, which keeps no author. The parameters each subject takes:
 * - a booking's: `booking` (uuid), `starts_at`, `ends_at` and their `_off`, as at the event; a move
 *   also the span it had before, as `from_starts_at`, `from_ends_at` and their `_off` (span());
 * - ENTRY: `kind` (trip, energy, maintenance, expense, odometer) and `entry` (uuid);
 * - IMPORTED: `count`, and `entries`, a list of `{kind, uuid}` with each kind the import made; the
 *   row is shown while one of them lives;
 * - a reminder's: `reminder` (uuid);
 * - access: `grantee` (uid or group id), `grantee_type` (user or group) and `role`;
 * - a change of the Status: `outage` (uuid), for READY the one that ended; one
 *   that was deleted instead adds `deleted_at`, and the row is shown while that delete stands.
 */
class Publisher {
	/** Every row is about one vehicle: its id is the row's object. */
	public const OBJECT = 'nextfleet_vehicle';

	public const BOOKED = 'booking_made';
	/** Made, and waiting for an approver's answer. */
	public const REQUESTED = 'booking_requested';
	public const MOVED = 'booking_moved';
	public const CANCELLED = 'booking_cancelled';
	public const APPROVED = 'booking_approved';
	public const ASKED = 'booking_asked';
	public const DECLINED = 'booking_declined';
	/** Declined by nobody: still waiting at its end. */
	public const UNANSWERED = 'booking_unanswered';
	/** Cancelled by nobody: its booker lost `log`. */
	public const LAPSED = 'booking_lapsed';
	public const TAKEN = 'booking_taken';
	/** Take It Now: booked and taken in one step, so one row. */
	public const TAKEN_NOW = 'booking_taken_now';
	public const RETURNED = 'booking_returned';
	public const ENTRY = 'entry_created';
	public const IMPORTED = 'entries_imported';
	public const SNOOZED = 'reminder_snoozed';
	public const DISMISSED = 'reminder_dismissed';
	public const GIVEN = 'access_given';
	public const CHANGED = 'access_changed';
	public const REVOKED = 'access_revoked';
	public const LEFT = 'access_left';
	public const WORKSHOP = 'status_workshop';
	public const DEFECTIVE = 'status_defective';
	public const READY = 'status_ready';

	/** @var array<string, string> each subject's type */
	private const TYPES = [
		self::BOOKED => BookingSetting::TYPE,
		self::REQUESTED => BookingSetting::TYPE,
		self::MOVED => BookingSetting::TYPE,
		self::CANCELLED => BookingSetting::TYPE,
		self::APPROVED => BookingSetting::TYPE,
		self::ASKED => BookingSetting::TYPE,
		self::DECLINED => BookingSetting::TYPE,
		self::UNANSWERED => BookingSetting::TYPE,
		self::LAPSED => BookingSetting::TYPE,
		self::TAKEN => BookingSetting::TYPE,
		self::TAKEN_NOW => BookingSetting::TYPE,
		self::RETURNED => BookingSetting::TYPE,
		self::ENTRY => EntrySetting::TYPE,
		self::IMPORTED => EntrySetting::TYPE,
		self::SNOOZED => ReminderSetting::TYPE,
		self::DISMISSED => ReminderSetting::TYPE,
		self::GIVEN => AccessSetting::TYPE,
		self::CHANGED => AccessSetting::TYPE,
		self::REVOKED => AccessSetting::TYPE,
		self::LEFT => AccessSetting::TYPE,
		self::WORKSHOP => StatusSetting::TYPE,
		self::DEFECTIVE => StatusSetting::TYPE,
		self::READY => StatusSetting::TYPE,
	];

	/** Nextcloud 31 refuses a job whose argument, as JSON, is longer. */
	private const ARGUMENT = 4000;

	/** @var array<string, Setting> by type */
	private array $settings;

	public function __construct(
		private IManager $activity,
		private IAppManager $apps,
		private VehicleAccess $access,
		private AfterCommit $after,
		private IJobList $jobs,
		private ITimeFactory $time,
		private LoggerInterface $logger,
		BookingSetting $bookings,
		EntrySetting $entries,
		ReminderSetting $reminders,
		AccessSetting $grants,
		StatusSetting $status,
	) {
		foreach ([$bookings, $entries, $reminders, $grants, $status] as $setting) {
			$this->settings[$setting->getIdentifier()] = $setting;
		}
	}

	/**
	 * Publishes once the write commits, to those who see the vehicle then: a revoke's grantee is
	 * no longer among them. A failure is logged and swallowed, as the write has committed; on
	 * Nextcloud 31 a failed copy costs only its own reader. With the Activity app off, nothing
	 * happens.
	 *
	 * A change the system made goes through publishBySystem().
	 *
	 * @param array<string, mixed> $parameters the subject's, as this class's docblock lists them
	 * @param ?string $actor who did it; null for a change the system made
	 * @throws \InvalidArgumentException for a subject this class does not know
	 */
	public function publish(Vehicle $vehicle, string $subject, array $parameters, ?string $actor): void {
		if ($actor === null) {
			$this->publishBySystem($vehicle, [[$subject, $parameters]]);

			return;
		}
		$setting = $this->setting($subject);
		$this->later($subject, function () use ($vehicle, $subject, $parameters, $actor, $setting): void {
			$this->send($vehicle, $subject, $parameters, $actor, $setting, $this->access->viewers($vehicle));
		});
	}

	/**
	 * Leaves the rows of changes the system made to one vehicle in one write to SystemRowJob, once
	 * the write commits. Nextcloud makes the session user the author of a row that has none, and a
	 * job runs with no session. In AJAX and webcron mode a request runs one job, so the rows of a
	 * write share one, split only where Nextcloud 31 would refuse its argument. Their readers are
	 * those who see the vehicle when the job runs, and they are stamped then too: the stream pages
	 * by row id, so a row dated back could fall between two pages.
	 *
	 * @param list<array{string, array<string, mixed>}> $rows each one's subject and parameters
	 * @throws \InvalidArgumentException for a subject this class does not know
	 */
	public function publishBySystem(Vehicle $vehicle, array $rows): void {
		if ($rows === []) {
			return;
		}
		foreach ($rows as [$subject]) {
			$this->setting($subject);
		}
		$this->later($rows[0][0], function () use ($vehicle, $rows): void {
			foreach (self::jobArguments((int)$vehicle->getId(), $rows) as $argument) {
				try {
					$this->jobs->add(SystemRowJob::class, $argument);
				} catch (\Throwable $e) {
					$this->logger->error('Activity rows were not queued', ['app' => Application::APP_ID, 'subject' => $argument['rows'][0][0], 'exception' => $e]);
				}
			}
		});
	}

	/**
	 * Publishes the rows SystemRowJob carries, now, to those who see the vehicle now, looked up once
	 * for them all. Only the job calls it; a row that fails is logged and costs the others nothing.
	 * The job may run in a worker that has lived for hours, so the groups are read past Nextcloud's
	 * cache (viewersNow()); publish() runs in a request, a new process.
	 *
	 * @param list<array{string, array<string, mixed>}> $rows
	 */
	public function publishQueued(Vehicle $vehicle, array $rows): void {
		try {
			if (!$this->on()) {
				return;
			}
			$viewers = $this->access->viewersNow($vehicle);
		} catch (\Throwable $e) {
			$this->logger->error('An activity row was not published', ['app' => Application::APP_ID, 'exception' => $e]);

			return;
		}
		foreach ($rows as [$subject, $parameters]) {
			try {
				$this->send($vehicle, $subject, $parameters, null, $this->setting($subject), $viewers);
			} catch (\Throwable $e) {
				$this->logger->error('An activity row was not published', ['app' => Application::APP_ID, 'subject' => $subject, 'exception' => $e]);
			}
		}
	}

	/**
	 * The span a booking row keeps, as the booking stands now: `from_` names the span a move left.
	 *
	 * @return array<string, int>
	 */
	public static function span(Booking $booking, string $prefix = ''): array {
		return [
			$prefix . 'starts_at' => $booking->getStartsAt(),
			$prefix . 'starts_at_off' => $booking->getStartsAtOff(),
			$prefix . 'ends_at' => $booking->getEndsAt(),
			$prefix . 'ends_at_off' => $booking->getEndsAtOff(),
		];
	}

	/**
	 * Splits the rows into job arguments Nextcloud 31 takes, in order. A row is far below the limit.
	 *
	 * @param list<array{string, array<string, mixed>}> $rows
	 * @return list<array{vehicle: int, rows: non-empty-list<array{string, array<string, mixed>}>}>
	 */
	private static function jobArguments(int $vehicleId, array $rows): array {
		// json_encode() of the argument is its frame around the rows' own JSON, joined by commas.
		$frame = strlen((string)json_encode(['vehicle' => $vehicleId, 'rows' => []]));
		$arguments = [];
		$chunk = [];
		$length = $frame;
		foreach ($rows as $row) {
			$size = strlen((string)json_encode($row)) + ($chunk === [] ? 0 : 1);
			if ($chunk !== [] && $length + $size > self::ARGUMENT) {
				$arguments[] = ['vehicle' => $vehicleId, 'rows' => $chunk];
				$chunk = [];
				$length = $frame;
				$size--;
			}
			$chunk[] = $row;
			$length += $size;
		}
		$arguments[] = ['vehicle' => $vehicleId, 'rows' => $chunk];

		return $arguments;
	}

	/** @throws \InvalidArgumentException for a subject this class does not know */
	private function setting(string $subject): Setting {
		return $this->settings[self::TYPES[$subject] ?? ''] ?? throw new \InvalidArgumentException('No activity subject ' . $subject);
	}

	/**
	 * Runs the work once the write commits, if the Activity app is on. A failure is logged and
	 * swallowed, as the write has committed.
	 *
	 * @param \Closure(): void $work
	 */
	private function later(string $subject, \Closure $work): void {
		try {
			$this->after->defer(function () use ($subject, $work): void {
				try {
					if ($this->on()) {
						$work();
					}
				} catch (\Throwable $e) {
					$this->logger->error('An activity row was not published', ['app' => Application::APP_ID, 'subject' => $subject, 'exception' => $e]);
				}
			});
		} catch (\LogicException $e) {
			// The caller's bug, for the log: the row is lost, the write must not be.
			$this->logger->error('An activity row was published inside a transaction that is not an AfterCommit run', ['app' => Application::APP_ID, 'subject' => $subject, 'exception' => $e]);
		}
	}

	/**
	 * Whether the Activity app is on. Off, Nextcloud drops the row: expanding each group for it, or
	 * queueing a job, would be waste.
	 */
	private function on(): bool {
		return method_exists($this->apps, 'isEnabledForAnyone') ? $this->apps->isEnabledForAnyone('activity') : $this->apps->isInstalled('activity');
	}

	/**
	 * @param array<string, mixed> $parameters
	 * @param array<array-key, list<string>> $viewers who sees the vehicle, and what each may
	 */
	private function send(Vehicle $vehicle, string $subject, array $parameters, ?string $actor, Setting $setting, array $viewers): void {
		$readers = $this->readers($vehicle, $viewers, $actor, self::costs($subject, $parameters));
		if ($readers === []) {
			return;
		}
		$event = $this->activity->generateEvent();
		$event->setApp(Application::APP_ID)
			->setType($setting->getIdentifier())
			->setAuthor($actor ?? '')
			->setTimestamp($this->time->getTime())
			->setSubject($subject, $actor === null ? $parameters : ['actor' => $actor] + $parameters)
			->setObject(self::OBJECT, (int)$vehicle->getId(), $vehicle->getUuid());
		// Nextcloud 32 writes all copies in one go; 31 has only the one at a time.
		if (method_exists($this->activity, 'bulkPublish')) {
			$this->activity->bulkPublish($event, $readers, $setting);

			return;
		}
		$failed = [];
		$first = null;
		foreach ($readers as $reader) {
			try {
				$this->activity->publish($event->setAffectedUser($reader));
			} catch (\Throwable $e) {
				$failed[] = $reader;
				$first ??= $e;
			}
		}
		// One line: a broken table fails every reader alike.
		if ($first !== null) {
			$this->logger->error('An activity row was not published', ['app' => Application::APP_ID, 'subject' => $subject, 'readers' => $failed, 'exception' => $first]);
		}
	}

	/**
	 * Who sees the vehicle, but the actor. A row about an amount goes only to those who may see it, as
	 * Provider decides it: a copy it would skip still queues a mail, which then lists nothing.
	 *
	 * @param array<array-key, list<string>> $viewers
	 * @return list<string>
	 */
	private function readers(Vehicle $vehicle, array $viewers, ?string $actor, bool $costs): array {
		$asked = clone $vehicle;
		$readers = [];
		foreach ($viewers as $reader => $may) {
			$reader = (string)$reader;
			if ($reader === $actor) {
				continue;
			}
			// mayCost() reads what the reader may off the vehicle; the caller's copy carries the actor's.
			$asked->setMay($may);
			if ($costs && !$this->access->mayCost($reader, $asked, $actor)) {
				continue;
			}
			$readers[] = $reader;
		}

		return $readers;
	}

	/**
	 * Whether the row is about an amount: an expense is nothing but its amount, and an import's
	 * count takes in the expenses it made.
	 *
	 * @param array<string, mixed> $parameters
	 */
	private static function costs(string $subject, array $parameters): bool {
		return match ($subject) {
			self::ENTRY => ($parameters['kind'] ?? null) === 'expense',
			self::IMPORTED => in_array('expense', array_column(is_array($parameters['entries'] ?? null) ? $parameters['entries'] : [], 'kind'), true),
			default => false,
		};
	}
}
