<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Activity;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\BaseEntity;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\Energy;
use OCA\NextFleet\Db\EnergyMapper;
use OCA\NextFleet\Db\Expense;
use OCA\NextFleet\Db\ExpenseMapper;
use OCA\NextFleet\Db\MaintenanceMapper;
use OCA\NextFleet\Db\OdoReadingMapper;
use OCA\NextFleet\Db\OutageMapper;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Db\TripMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Notification\Notifier;
use OCA\NextFleet\Notification\ReminderWords;
use OCA\NextFleet\Notification\VehicleWords;
use OCA\NextFleet\Service\Account\ErasureService;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Support\Catalogues;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\Activity\IManager;
use OCP\Activity\IProvider;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;

/**
 * Turns an Activity Row into words when the Activity app reads it: in the stream, its API, a mail
 * or a push. Every read asks again whether the reader still sees the vehicle and what the row
 * tells, so a row is skipped (UnknownActivityException) once they lost it, and names everyone as
 * they are called now (docs/adr/0015-an-activity-row-holds-ids.md).
 *
 * @psalm-type Rich = array{type: string, id: string, name: string, link?: string}
 */
class Provider implements IProvider {
	/**
	 * Seconds a lookup serves one reader. The server keeps one provider per process, and a background
	 * worker lives for hours: a revoke, a removal from a group, a costs switch or a trash must show in
	 * its next mail. So the reader's groups come past Nextcloud's own cache too (groupIdsNow()).
	 */
	private const FRESH = 60;

	/** Whom the lookups below serve, and since when. */
	private ?string $reader = null;
	private int $since = 0;
	/** @var array<int, ?Vehicle> each vehicle by id, null for none: a stream reads many rows of one vehicle */
	private array $vehicles = [];
	/** @var array<int, list<string>> what the reader may do, by vehicle id */
	private array $may = [];
	/** @var array<string, ?BaseEntity> each record by kind, vehicle and uuid, null for none: a booking has several rows */
	private array $records = [];
	/** @var ?list<string> the reader's groups, asked once for all vehicles */
	private ?array $groupIds = null;
	/** @var array<string, string> each icon's URL, by image */
	private array $icons = [];

	public function __construct(
		private Catalogues $catalogues,
		private IURLGenerator $urls,
		private VehicleMapper $vehicleRows,
		private VehicleAccess $access,
		private IUserManager $users,
		private IGroupManager $groups,
		private BookingMapper $bookings,
		private ReminderMapper $reminders,
		private TripMapper $trips,
		private EnergyMapper $energy,
		private MaintenanceMapper $maintenance,
		private ExpenseMapper $expenses,
		private OdoReadingMapper $readings,
		private OutageMapper $outages,
		private IManager $activity,
		private ITimeFactory $time,
	) {
	}

	/**
	 * @param string $language
	 * @throws UnknownActivityException if the row is not NextFleet's, or not one to show the reader
	 */
	public function parse($language, IEvent $event, ?IEvent $previousEvent = null): IEvent {
		if ($event->getApp() !== Application::APP_ID || $event->getObjectType() !== Publisher::OBJECT) {
			throw new UnknownActivityException();
		}
		$reader = $event->getAffectedUser();
		$this->serve($reader);
		$vehicle = $this->seen($reader, $event->getObjectId());
		$l = $this->catalogues->ofLanguage((string)$language, $reader);
		$p = $event->getSubjectParameters();
		// A mail's event has no author, so the row names its actor in `actor`. A change the system
		// made names none, and its author is empty too.
		$actor = is_string($p['actor'] ?? null) ? $p['actor'] : $event->getAuthor();
		$subject = $event->getSubject();

		[$template, $values] = match ($subject) {
			Publisher::BOOKED, Publisher::REQUESTED, Publisher::MOVED, Publisher::CANCELLED, Publisher::APPROVED, Publisher::ASKED, Publisher::DECLINED,
			Publisher::UNANSWERED, Publisher::LAPSED, Publisher::TAKEN, Publisher::TAKEN_NOW, Publisher::RETURNED => $this->booking($l, $vehicle, $subject, $p, $actor),
			Publisher::ENTRY => $this->entry($l, $reader, $vehicle, $p),
			Publisher::IMPORTED => $this->imported($l, $reader, $actor, $vehicle, $p),
			Publisher::SNOOZED, Publisher::DISMISSED => $this->reminder($l, $vehicle, $subject, $p),
			Publisher::GIVEN, Publisher::CHANGED, Publisher::REVOKED, Publisher::LEFT => $this->access($l, $subject, $p),
			Publisher::WORKSHOP, Publisher::DEFECTIVE, Publisher::READY => $this->status($l, $vehicle, $subject, $p),
			default => throw new UnknownActivityException(),
		};
		$link = $this->urls->linkToRouteAbsolute('nextfleet.page.index', ['vehicle' => $vehicle->getUuid()]);
		$values += [
			'actor' => $this->person($actor),
			// The uuid, as everywhere else the app shows one; the row's object id is the int id (docs/security.md).
			'vehicle' => ['type' => 'highlight', 'id' => $vehicle->getUuid(), 'name' => VehicleWords::name($l, $vehicle), 'link' => $link],
		];
		[$rich, $parameters, $parsed] = self::words($template, $values);

		return $event->setRichSubject($rich, $parameters)
			->setParsedSubject($parsed)
			->setLink($link)
			->setIcon($this->icon());
	}

	/** The app's icon, a PNG for a mail: mail clients show no SVG. Finding an image asks the disk. */
	private function icon(): string {
		$image = $this->activity->getRequirePNG() ? 'app-dark.png' : 'app-dark.svg';

		return $this->icons[$image] ??= $this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, $image));
	}

	/** Drops what was looked up for another reader, or too long ago. */
	private function serve(string $reader): void {
		$now = $this->time->getTime();
		if ($reader === $this->reader && $now - $this->since < self::FRESH) {
			return;
		}
		$this->reader = $reader;
		$this->since = $now;
		$this->vehicles = [];
		$this->may = [];
		$this->records = [];
		$this->groupIds = null;
	}

	/**
	 * The vehicle, while it is out of the trash and the reader may see it.
	 *
	 * @param int|string $vehicleId the object id: from NC 33 OCP lets the Activity app hand it as a string
	 * @throws UnknownActivityException
	 */
	private function seen(string $reader, int|string $vehicleId): Vehicle {
		$vehicleId = (int)$vehicleId;
		if (!array_key_exists($vehicleId, $this->vehicles)) {
			try {
				$found = $this->vehicleRows->findAnyById($vehicleId);
				$this->vehicles[$vehicleId] = $found->getDeletedAt() === null ? $found : null;
			} catch (DoesNotExistException|MultipleObjectsReturnedException) {
				$this->vehicles[$vehicleId] = null;
			}
		}
		$vehicle = $this->vehicles[$vehicleId] ?? throw new UnknownActivityException();
		$may = $this->may[$vehicleId] ??= $this->access->operationsNow($reader, $vehicle, $this->groupIds ??= $this->access->groupIdsNow($reader));
		if (!in_array(VehicleAccess::VIEW, $may, true)) {
			throw new UnknownActivityException();
		}
		// What mayCost() reads; the lookups serve one reader, so the cached vehicle carries theirs.
		$vehicle->setMay($may);

		return $vehicle;
	}

	/**
	 * The span is the one stored with the row, the booker the one the booking names now. Take It Now
	 * reads as a booking until its own take: the check-out can be refused, or done by another or later,
	 * which then has a row of its own.
	 *
	 * @param array<array-key, mixed> $p
	 * @return array{string, array<string, string|Rich>}
	 * @throws UnknownActivityException if the booking is gone
	 */
	private function booking(IL10N $l, Vehicle $vehicle, string $subject, array $p, string $actor): array {
		$booking = $this->found($this->bookings, $vehicle, $p['booking'] ?? null) ?? throw new UnknownActivityException();
		/** @var array<string, mixed> $p */
		$at = Notifier::at($l, $p);
		// The owner or a manager acts on a driver's booking too; the booker's own act names them once.
		$own = $actor === $booking->getUserId();
		$values = [
			'booker' => $this->person($booking->getUserId()),
			'start' => $at('starts_at'),
			'end' => $at('ends_at'),
		];
		if ($subject === Publisher::MOVED) {
			$values += ['old_start' => $at('from_starts_at'), 'old_end' => $at('from_ends_at')];
		}

		return [match ($subject) {
			Publisher::BOOKED => $own
				? $l->t('{actor} booked {vehicle} from {start} to {end}')
				: $l->t('{actor} booked {vehicle} for {booker} from {start} to {end}'),
			Publisher::TAKEN_NOW => BookingService::tookAtOnce($booking)
				? $l->t('{actor} took {vehicle} now, until {end}')
				: $l->t('{actor} booked {vehicle} from {start} to {end}'),
			Publisher::REQUESTED => $l->t('{actor} asked to book {vehicle} from {start} to {end}'),
			Publisher::MOVED => $own
				? $l->t('{actor} moved their booking of {vehicle} from {old_start} – {old_end} to {start} – {end}')
				: $l->t('{actor} moved the booking of {vehicle} by {booker} from {old_start} – {old_end} to {start} – {end}'),
			Publisher::CANCELLED => $own
				? $l->t('{actor} cancelled their booking of {vehicle} from {start}')
				: $l->t('{actor} cancelled the booking of {vehicle} by {booker} from {start}'),
			Publisher::APPROVED => $l->t('{actor} approved the booking of {vehicle} by {booker} from {start}'),
			Publisher::ASKED => $l->t('{actor} asked {booker} about the booking of {vehicle} from {start}'),
			Publisher::DECLINED => $l->t('{actor} declined the booking of {vehicle} by {booker} from {start}'),
			Publisher::UNANSWERED => $l->t('The booking of {vehicle} by {booker} from {start} was declined, as nobody answered it before its end'),
			Publisher::LAPSED => $l->t('The booking of {vehicle} by {booker} from {start} was cancelled, as {booker} could no longer book this vehicle'),
			Publisher::TAKEN => $own ? $l->t('{actor} took {vehicle}') : $l->t('{actor} handed {vehicle} over to {booker}'),
			default => $own ? $l->t('{actor} returned {vehicle}') : $l->t('{actor} took {vehicle} back from {booker}'),
		}, $values];
	}

	/**
	 * Shown while the entry lives. An expense is nothing but its amount, so one entered by another
	 * is no row for a reader kept from the costs (CostsShown).
	 *
	 * @param array<array-key, mixed> $p
	 * @return array{string, array<string, string|Rich>}
	 * @throws UnknownActivityException if the entry is deleted or voided, or its amount is kept from the reader
	 */
	private function entry(IL10N $l, string $reader, Vehicle $vehicle, array $p): array {
		$kind = $p['kind'] ?? null;
		$entry = $this->entryOf($vehicle, $kind, $p['entry'] ?? null) ?? throw new UnknownActivityException();
		if ($entry instanceof Expense && !$this->access->mayCost($reader, $vehicle, $entry->getCreatedBy())) {
			throw new UnknownActivityException();
		}

		return [match ($kind) {
			'trip' => $l->t('{actor} logged a trip with {vehicle}'),
			'energy' => $entry instanceof Energy && $entry->getEnergy() === 'electric'
				? $l->t('{actor} logged a charge of {vehicle}')
				: $l->t('{actor} logged a fill-up of {vehicle}'),
			'maintenance' => $l->t('{actor} logged a maintenance record for {vehicle}'),
			'expense' => $l->t('{actor} logged an expense for {vehicle}'),
			default => $l->t('{actor} logged an odometer reading for {vehicle}'),
		}, []];
	}

	/**
	 * Shown while one of the entries it names lives: an undo takes them all. It names each kind it
	 * made, and its count takes in the expenses, so one with expenses entered by another is no row
	 * for a reader kept from the costs, as such an expense is not.
	 *
	 * @param array<array-key, mixed> $p
	 * @return array{string, array<string, string|Rich>}
	 * @throws UnknownActivityException if the import was undone, or it made expenses kept from the reader
	 */
	private function imported(IL10N $l, string $reader, string $actor, Vehicle $vehicle, array $p): array {
		$live = false;
		$expenses = false;
		foreach (is_array($p['entries'] ?? null) ? $p['entries'] : [] as $one) {
			$kind = is_array($one) ? $one['kind'] ?? null : null;
			$expenses = $expenses || $kind === 'expense';
			$live = $live || (is_array($one) && $this->entryOf($vehicle, $kind, $one['uuid'] ?? null) !== null);
		}
		if (!$live || ($expenses && !$this->access->mayCost($reader, $vehicle, $actor))) {
			throw new UnknownActivityException();
		}
		$count = is_int($p['count'] ?? null) ? $p['count'] : 0;

		return [$count === 1
			? $l->t('{actor} imported one entry into {vehicle}')
			: $l->t('{actor} imported {count} entries into {vehicle}'), ['count' => (string)$count]];
	}

	/**
	 * @param array<array-key, mixed> $p
	 * @return array{string, array<string, string|Rich>}
	 * @throws UnknownActivityException if the reminder is gone
	 */
	private function reminder(IL10N $l, Vehicle $vehicle, string $subject, array $p): array {
		$reminder = $this->found($this->reminders, $vehicle, $p['reminder'] ?? null) ?? throw new UnknownActivityException();
		$title = ReminderWords::title($l, ['title' => $reminder->getTitle(), 'template_key' => $reminder->getTemplateKey()]);
		$values = ['reminder' => ['type' => 'highlight', 'id' => (string)$p['reminder'], 'name' => $title]];

		return [$subject === Publisher::SNOOZED
			? $l->t('{actor} snoozed the reminder {reminder} of {vehicle}')
			: $l->t('{actor} skipped the reminder {reminder} of {vehicle} this time'), $values];
	}

	/**
	 * The grantee and role as they were given: a grant changed or revoked since has rows of its own.
	 * One sentence per role, since a language may bend the rest around it.
	 *
	 * @param array<array-key, mixed> $p
	 * @return array{string, array<string, string|Rich>}
	 * @throws UnknownActivityException for a role this app does not give
	 */
	private function access(IL10N $l, string $subject, array $p): array {
		$grantee = (string)($p['grantee'] ?? '');
		$group = ($p['grantee_type'] ?? null) === Access::GROUP;
		$values = ['grantee' => $group ? $this->group($grantee) : $this->person($grantee)];
		$role = $p['role'] ?? null;

		return [match ($subject) {
			Publisher::GIVEN => match ([$group, $role]) {
				[false, 'manager'] => $l->t('{actor} gave {grantee} access to {vehicle} as a manager'),
				[false, 'driver'] => $l->t('{actor} gave {grantee} access to {vehicle} as a driver'),
				[false, 'viewer'] => $l->t('{actor} gave {grantee} access to {vehicle} as a viewer'),
				[true, 'manager'] => $l->t('{actor} gave the group {grantee} access to {vehicle} as a manager'),
				[true, 'driver'] => $l->t('{actor} gave the group {grantee} access to {vehicle} as a driver'),
				[true, 'viewer'] => $l->t('{actor} gave the group {grantee} access to {vehicle} as a viewer'),
				default => throw new UnknownActivityException(),
			},
			Publisher::CHANGED => match ([$group, $role]) {
				[false, 'manager'] => $l->t('{actor} made {grantee} a manager of {vehicle}'),
				[false, 'driver'] => $l->t('{actor} made {grantee} a driver of {vehicle}'),
				[false, 'viewer'] => $l->t('{actor} made {grantee} a viewer of {vehicle}'),
				[true, 'manager'] => $l->t('{actor} made the group {grantee} a manager of {vehicle}'),
				[true, 'driver'] => $l->t('{actor} made the group {grantee} a driver of {vehicle}'),
				[true, 'viewer'] => $l->t('{actor} made the group {grantee} a viewer of {vehicle}'),
				default => throw new UnknownActivityException(),
			},
			Publisher::REVOKED => $group
				? $l->t('{actor} removed the access of the group {grantee} to {vehicle}')
				: $l->t('{actor} removed the access of {grantee} to {vehicle}'),
			default => $l->t('{actor} gave up access to {vehicle}'),
		}, $values];
	}

	/**
	 * The Status as it was set. The note stays in the app: it may name a person, and a mail once sent
	 * is beyond a correction.
	 *
	 * @param array<array-key, mixed> $p
	 * @return array{string, array<string, string|Rich>}
	 * @throws UnknownActivityException if the outage is deleted, or no longer by the delete that made the vehicle Ready
	 */
	private function status(IL10N $l, Vehicle $vehicle, string $subject, array $p): array {
		$shown = isset($p['deleted_at'])
			? $this->deletedAt($vehicle, $p['outage'] ?? null) === $p['deleted_at']
			: $this->found($this->outages, $vehicle, $p['outage'] ?? null) !== null;
		if (!$shown) {
			throw new UnknownActivityException();
		}

		return [match ($subject) {
			Publisher::WORKSHOP => $l->t('{actor} set {vehicle} to In the workshop'),
			Publisher::DEFECTIVE => $l->t('{actor} set {vehicle} to Defective'),
			default => $l->t('{actor} set {vehicle} back to Ready'),
		}, []];
	}

	/** When the outage was deleted, or null if it stands or is gone. */
	private function deletedAt(Vehicle $vehicle, mixed $uuid): ?int {
		try {
			return $this->outages->findAnyOnVehicle((int)$vehicle->getId(), (string)$uuid)->getDeletedAt();
		} catch (DoesNotExistException|MultipleObjectsReturnedException) {
			return null;
		}
	}

	/**
	 * A live row of an Entry kind on the vehicle, or null.
	 */
	private function entryOf(Vehicle $vehicle, mixed $kind, mixed $uuid): ?BaseEntity {
		return match ($kind) {
			'trip' => $this->found($this->trips, $vehicle, $uuid),
			'energy' => $this->found($this->energy, $vehicle, $uuid),
			'maintenance' => $this->found($this->maintenance, $vehicle, $uuid),
			'expense' => $this->found($this->expenses, $vehicle, $uuid),
			'odometer' => $this->found($this->readings, $vehicle, $uuid),
			default => null,
		};
	}

	/**
	 * The live row the uuid names on the vehicle, or null: soft-deleted, voided and gone alike.
	 *
	 * @template T of BaseEntity
	 * @param \OCA\NextFleet\Db\BaseMapper<T> $rows
	 * @return ?T
	 */
	private function found(\OCA\NextFleet\Db\BaseMapper $rows, Vehicle $vehicle, mixed $uuid): ?BaseEntity {
		if (!is_string($uuid) || $uuid === '') {
			return null;
		}
		$key = $rows::class . "\0" . (int)$vehicle->getId() . "\0" . $uuid;
		if (!array_key_exists($key, $this->records)) {
			try {
				$this->records[$key] = $rows->findOnVehicle((int)$vehicle->getId(), $uuid);
			} catch (DoesNotExistException|MultipleObjectsReturnedException) {
				$this->records[$key] = null;
			}
		}
		/** @var ?T */
		return $this->records[$key];
	}

	/**
	 * A person as a user bubble. One with no account - an erased one's pseudonym, or a uid whose
	 * erasure is still to come - reads as the uid the row carries, with no bubble: none opens a
	 * profile that is not there.
	 *
	 * @return Rich
	 */
	private function person(string $uid): array {
		$name = $uid === '' || ErasureService::isPseudonym($uid) ? null : $this->users->getDisplayName($uid);

		return $name === null ? self::text($uid) : ['type' => 'user', 'id' => $uid, 'name' => $name];
	}

	/** @return Rich a deleted group as the id the row carries */
	private function group(string $gid): array {
		$group = $this->groups->get($gid);

		return $group === null ? self::text($gid) : ['type' => 'user-group', 'id' => $group->getGID(), 'name' => $group->getDisplayName()];
	}

	/**
	 * A value from outside the app as a parameter, never in the template: the Activity mail takes the
	 * template as HTML and escapes only the parameters.
	 *
	 * @return Rich
	 */
	private static function text(string $value): array {
		return ['type' => 'highlight', 'id' => $value, 'name' => $value];
	}

	/**
	 * The rich subject with the app's own text written in - dates and counts it formatted - its
	 * parameters, and the parsed subject.
	 *
	 * @param array<string, string|Rich> $values
	 * @return array{string, array<string, Rich>, string}
	 */
	private static function words(string $template, array $values): array {
		$plain = [];
		$rich = [];
		foreach ($values as $key => $value) {
			if (is_string($value)) {
				$plain['{' . $key . '}'] = $value;
			} elseif (str_contains($template, '{' . $key . '}')) {
				$rich[$key] = $value;
			}
		}
		$template = strtr($template, $plain);
		$names = [];
		foreach ($rich as $key => $value) {
			$names['{' . $key . '}'] = $value['name'];
		}

		return [$template, $rich, strtr($template, $names)];
	}
}
