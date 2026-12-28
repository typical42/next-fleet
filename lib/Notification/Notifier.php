<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Notification;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\BudgetMapper;
use OCA\NextFleet\Db\Outage;
use OCA\NextFleet\Db\OutageMapper;
use OCA\NextFleet\Db\Reminder;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Db\ReminderRecipient;
use OCA\NextFleet\Db\ReminderRecipientMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Reminders\BookingNotices;
use OCA\NextFleet\Service\Reminders\BudgetWarnings;
use OCA\NextFleet\Service\Reminders\GrantNotices;
use OCA\NextFleet\Service\Reminders\LookalikeNotices;
use OCA\NextFleet\Service\Reminders\OutageNotices;
use OCA\NextFleet\Service\Reminders\UserZone;
use OCA\NextFleet\Service\Support\Catalogues;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Turns what the reminder job, a budget's warning, a grant, a booking or a status stored into words, in the
 * recipient's language, when the list is read (docs/architecture.md#reminder-engine). Each stores
 * parameters only, so a language changed later is the one shown.
 *
 * @psalm-type ReminderNotice = array{vehicle: string, plate: string, template_key: ?string, title: ?string, due_date: ?string, due_odo: ?int, occurrence?: int}
 * @psalm-type BudgetNotice = array{vehicle: string, plate: string, year: int, share: int}
 */
class Notifier implements INotifier {
	/** The most characters of free text a notice carries (shortened()). */
	private const LONGEST = 200;

	/**
	 * What prepare() read, for the next notice: Nextcloud prepares a list of many notices of one
	 * vehicle one at a time. Kept for the notifier's life - a request, or one cron run, in which a
	 * notice prepared after a change made in that same run reads it as it was.
	 *
	 * @var array<string, ?Vehicle> by uuid, null for none
	 */
	private array $found = [];
	/** @var array<string, bool> by uid and vehicle id */
	private array $sees = [];
	/** @var array<string, bool> whether the reader sees the costs, by uid and vehicle id */
	private array $costs = [];
	/** @var array<int, list<string>> the uids on each vehicle's list, by vehicle id */
	private array $listed = [];
	/** @var array<int, array<int, Reminder>> each vehicle's live reminders by id, by vehicle id */
	private array $reminded = [];
	/** @var array<string, ?Access> by uuid, null for none */
	private array $granted = [];

	public function __construct(
		private Catalogues $catalogues,
		private IURLGenerator $urls,
		private VehicleMapper $vehicles,
		private VehicleAccess $access,
		private AccessMapper $grants,
		private IUserManager $users,
		private BookingMapper $bookings,
		private ReminderRecipientMapper $recipients,
		private ReminderMapper $reminders,
		private BudgetMapper $budgets,
		private OutageMapper $outages,
		private ITimeFactory $time,
		private UserZone $zones,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		// A product name, the same in every language.
		return 'NextFleet';
	}

	/**
	 * @throws UnknownNotificationException if it is not a reminder, a budget's warning, a grant, a booking, a status or a lookalike of this app
	 * @throws AlreadyProcessedException if its vehicle, its grant, its cancel or its account is gone, its reminder has moved on from where it rang, or the reader is off the list
	 */
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			throw new UnknownNotificationException();
		}
		$user = $notification->getUser();
		$l = $this->catalogues->ofLanguage($languageCode, $user);
		$icon = $this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'app-dark.svg'));
		// The one notice about an account rather than a vehicle (LookalikeNotices).
		if ($notification->getObjectType() === LookalikeNotices::OBJECT) {
			return $notification->setParsedSubject($this->lookalike($l, $notification->getObjectId()))->setIcon($icon);
		}
		/** @var ReminderNotice $p */
		$p = $notification->getSubjectParameters();
		if (!array_key_exists($p['vehicle'], $this->found)) {
			try {
				$this->found[$p['vehicle']] = $this->vehicles->findByUuid($p['vehicle']);
			} catch (DoesNotExistException) {
				$this->found[$p['vehicle']] = null;
			}
		}
		$vehicle = $this->found[$p['vehicle']] ?? throw new AlreadyProcessedException();

		$subject = match ($notification->getObjectType()) {
			GrantNotices::OBJECT => $this->granted($l, $user, $vehicle, $notification->getObjectId()),
			BookingNotices::OBJECT => $notification->getSubject() === BookingNotices::LAPSED
				? $this->lapsed($l, $vehicle, $notification->getObjectId(), $notification->getSubjectParameters())
				: $this->cancelled($l, $user, $vehicle, $notification->getObjectId()),
			BookingNotices::EVENT => $this->bookingEvent($l, $user, $vehicle, $notification->getObjectId(), $notification->getSubject(), $p),
			BookingNotices::APPROVAL => $this->approval($l, $user, $vehicle, $notification, $p),
			BookingNotices::MADE_FOR => $this->madeFor($l, $user, $vehicle, $notification, $p),
			OutageNotices::OBJECT => $this->outOfUse($l, $user, $vehicle, $notification->getSubjectParameters()),
			BudgetWarnings::OBJECT => $this->budgeted($l, $user, $vehicle, (int)$notification->getObjectId(), $notification->getSubjectParameters()),
			default => $this->reminded($l, $user, $vehicle, (int)$notification->getObjectId(), $notification->getSubject(), $p),
		};
		$notification->setParsedSubject($subject)->setIcon($icon);
		// Being on the list grants nothing: the vehicle's name and the title are told, the vehicle
		// opens only for someone who may see it.
		if ($this->sees($user, $vehicle)) {
			$notification->setLink($this->urls->linkToRouteAbsolute('nextfleet.page.index', ['vehicle' => $vehicle->getUuid()]));
		}

		return $notification;
	}

	/**
	 * Shown only while the reminder stands where it rang - same occurrence, same due date and km,
	 * still open - and the reader is on the vehicle's list. This catches a notice the sweep sent
	 * after the change that withdrew it (docs/architecture.md#reminder-engine).
	 *
	 * @param ReminderNotice $p
	 * @throws UnknownNotificationException for a point this app does not send
	 * @throws AlreadyProcessedException if the reminder is gone, over or moved, or the reader is off the list
	 */
	private function reminded(IL10N $l, string $user, Vehicle $vehicle, int $reminderId, string $point, array $p): string {
		$subject = $this->subject($l, $point, $p, $vehicle);
		$vehicleId = (int)$vehicle->getId();
		if (!isset($this->reminded[$vehicleId])) {
			$this->reminded[$vehicleId] = [];
			foreach ($this->reminders->findByVehicle($vehicleId) as $one) {
				$this->reminded[$vehicleId][(int)$one->getId()] = $one;
			}
		}
		$reminder = $this->reminded[$vehicleId][$reminderId] ?? null;
		if ($reminder === null || $reminder->getDeletedAt() !== null
			|| in_array($reminder->getState(), [Reminder::DONE, Reminder::DISMISSED, Reminder::SNOOZED], true)
			// A notice sent before 0.3.1 names no occurrence.
			|| (isset($p['occurrence']) && $p['occurrence'] !== $reminder->getOccurrence())
			|| $p['due_date'] !== $reminder->getDueDate()?->format('Y-m-d') || $p['due_odo'] !== $reminder->getDueOdo()) {
			throw new AlreadyProcessedException();
		}
		$this->listed[$vehicleId] ??= array_map(
			static fn (ReminderRecipient $recipient): string => $recipient->getUserId(),
			$this->recipients->findByVehicle($vehicleId),
		);
		if (in_array($user, $this->listed[$vehicleId], true)) {
			return $subject;
		}

		throw new AlreadyProcessedException();
	}

	/**
	 * Shown only while the budget still stands at the share it rang for - not deleted, not raised
	 * past it - and to a reader who still sees the vehicle's costs.
	 *
	 * @param array<array-key, mixed> $parameters BudgetNotice
	 * @throws AlreadyProcessedException if the budget is gone or rearmed, or its costs are kept from the reader
	 */
	private function budgeted(IL10N $l, string $user, Vehicle $vehicle, int $budgetId, array $parameters): string {
		/** @var BudgetNotice $p */
		$p = $parameters;
		try {
			$budget = $this->budgets->findAnyById($budgetId);
		} catch (DoesNotExistException) {
			throw new AlreadyProcessedException();
		}
		if ($budget->getDeletedAt() !== null || $budget->getVehicleId() !== (int)$vehicle->getId() || $budget->getWarned() < $p['share']
			|| !($this->costs[$user . "\0" . $vehicle->getId()] ??= $this->access->may($user, VehicleAccess::COSTS, $vehicle))) {
			throw new AlreadyProcessedException();
		}
		$name = $p['plate'] !== '' ? $p['plate'] : VehicleWords::name($l, $vehicle);

		return $l->t('%1$s: %2$s', [$name, BudgetWords::line($l, $p['year'], $p['share'])]);
	}

	private function sees(string $user, Vehicle $vehicle): bool {
		return $this->sees[$user . "\0" . $vehicle->getId()] ??= $this->access->may($user, VehicleAccess::VIEW, $vehicle);
	}

	/**
	 * Led by the plate it rang with, so a plated notice reads as it did then. One that rang
	 * without a plate names the vehicle as it stands now.
	 *
	 * @param ReminderNotice $p
	 * @throws UnknownNotificationException for a point this app does not send
	 */
	private function subject(IL10N $l, string $point, array $p, Vehicle $vehicle): string {
		try {
			$line = ReminderWords::line($l, $point, $p, $vehicle->getOdoUnit());
		} catch (\UnexpectedValueException) {
			throw new UnknownNotificationException();
		}
		$name = $p['plate'] !== '' ? $p['plate'] : VehicleWords::name($l, $vehicle);

		return $l->t('%1$s: %2$s', [$name, $line]);
	}

	/**
	 * An account the upgrade kept under an old pseudonym, named so the admin can look at it.
	 *
	 * @throws AlreadyProcessedException once the account is deleted: its rows are erased then
	 */
	private function lookalike(IL10N $l, string $account): string {
		if (!$this->users->userExists($account)) {
			throw new AlreadyProcessedException();
		}

		return $l->t('The account %s is named like an erased driver. If it was made to take their rows, delete it, which erases them; otherwise nothing is wrong.', [$account]);
	}

	/**
	 * Who gave which vehicle as what, as they stand now: a role changed since is the one named.
	 * One sentence per role, since a language may bend the rest around it.
	 *
	 * @throws AlreadyProcessedException if the grant is gone, or no longer reaches the reader
	 */
	private function granted(IL10N $l, string $user, Vehicle $vehicle, string $grantUuid): string {
		if (!array_key_exists($grantUuid, $this->granted)) {
			try {
				$this->granted[$grantUuid] = $this->grants->findOnVehicle((int)$vehicle->getId(), $grantUuid);
			} catch (DoesNotExistException) {
				$this->granted[$grantUuid] = null;
			}
		}
		$grant = $this->granted[$grantUuid] ?? throw new AlreadyProcessedException();
		// A group's grant stays when a member leaves the group, and their notice with it.
		if (!$this->sees($user, $vehicle)) {
			throw new AlreadyProcessedException();
		}
		$owner = $this->users->getDisplayName($vehicle->getUserId()) ?? $vehicle->getUserId();
		$name = VehicleWords::name($l, $vehicle);

		return match ($grant->getRole()) {
			'manager' => $l->t('%1$s gave you access to %2$s as a manager', [$owner, $name]),
			'driver' => $l->t('%1$s gave you access to %2$s as a driver', [$owner, $name]),
			default => $l->t('%1$s gave you access to %2$s as a viewer', [$owner, $name]),
		};
	}

	/**
	 * Which booking was cancelled, by its start where the booker planned it, and not by whom: a
	 * name in a notice is one an erasure cannot take back. A notice stored before 0.3.0 still
	 * carries `by`, and is not read for it. Shown only while the booking stays cancelled: one
	 * brought back is no longer news, and only while the booker may see the vehicle: the notice
	 * names it as it stands now, so a kept one would tell a former driver every later plate.
	 *
	 * @throws AlreadyProcessedException if the booking is gone or no longer cancelled, or the reader lost the vehicle
	 */
	private function cancelled(IL10N $l, string $user, Vehicle $vehicle, string $bookingUuid): string {
		if (!$this->sees($user, $vehicle)) {
			throw new AlreadyProcessedException();
		}
		try {
			$booking = $this->bookings->findOnVehicle((int)$vehicle->getId(), $bookingUuid);
		} catch (DoesNotExistException) {
			throw new AlreadyProcessedException();
		}
		if ($booking->getState() !== Booking::CANCELLED) {
			throw new AlreadyProcessedException();
		}
		$start = \DateTime::createFromImmutable(Jurisdictions::localTime($booking->getStartsAt(), $booking->getStartsAtOff()));

		return $l->t('Your booking of %1$s on %2$s at %3$s was cancelled', [
			VehicleWords::name($l, $vehicle),
			(string)$l->l('date', $start, ['width' => 'medium']),
			(string)$l->l('time', $start, ['width' => 'short']),
		]);
	}

	/**
	 * Which booking ended with the booker's right to book (BookingNotices::tellLapsed()), by the
	 * name the vehicle had then: the reader may no longer see it, so it is never named as it stands
	 * now. Shown only while the booking stays cancelled, as cancelled() is.
	 *
	 * @param array<array-key, mixed> $p
	 * @throws AlreadyProcessedException if the booking is gone or no longer cancelled
	 */
	private function lapsed(IL10N $l, Vehicle $vehicle, string $bookingUuid, array $p): string {
		try {
			$booking = $this->bookings->findOnVehicle((int)$vehicle->getId(), $bookingUuid);
		} catch (DoesNotExistException) {
			throw new AlreadyProcessedException();
		}
		if ($booking->getState() !== Booking::CANCELLED) {
			throw new AlreadyProcessedException();
		}
		$start = \DateTime::createFromImmutable(Jurisdictions::localTime($booking->getStartsAt(), $booking->getStartsAtOff()));
		$name = is_string($p['name'] ?? null) && $p['name'] !== '' ? $p['name'] : $l->t('Unnamed vehicle');

		return $l->t('Your booking of %1$s on %2$s at %3$s was cancelled, as you may no longer book this vehicle', [
			$name,
			(string)$l->l('date', $start, ['width' => 'medium']),
			(string)$l->l('time', $start, ['width' => 'short']),
		]);
	}

	/**
	 * One event of a booking, as the vehicle's list hears it (BookingNotices::tell()): the span or
	 * the handover as it was sent, the booker by the name the booking carries now - a pseudonym
	 * after an erasure. Shown only while the reader sees the vehicle: the notice
	 * names it as it stands now, so a kept one would tell a former driver every later plate.
	 *
	 * @param array<string, mixed> $p
	 * @throws UnknownNotificationException for an event this app does not send
	 * @throws AlreadyProcessedException if the booking is gone, or the reader lost the vehicle
	 */
	private function bookingEvent(IL10N $l, string $user, Vehicle $vehicle, string $bookingUuid, string $event, array $p): string {
		if (!$this->sees($user, $vehicle)) {
			throw new AlreadyProcessedException();
		}
		try {
			$booking = $this->bookings->findOnVehicle((int)$vehicle->getId(), $bookingUuid);
		} catch (DoesNotExistException) {
			throw new AlreadyProcessedException();
		}
		$booker = $this->users->getDisplayName($booking->getUserId()) ?? $booking->getUserId();
		$name = VehicleWords::name($l, $vehicle);
		$at = self::at($l, $p);
		// The unit it was sent in: a conversion since moved the booking's counter, not this notice.
		// So it also keeps its label after a relabel. One sent before notices named their unit
		// reads in the vehicle's current one, which is wrong after a conversion.
		$unit = is_string($p['odo_unit'] ?? null) ? $p['odo_unit'] : $vehicle->getOdoUnit();
		$odo = CounterWords::reading((string)($p['odo'] ?? ''), $unit);
		$level = $p['level'] ?? null;

		return match ($event) {
			Vehicle::NOTICE_BOOKED => $l->t('%1$s booked %2$s from %3$s to %4$s', [$booker, $name, $at('starts_at'), $at('ends_at')]),
			Vehicle::NOTICE_TAKEN => $l->t('%1$s took %2$s until %3$s', [$booker, $name, $at('ends_at')]),
			Vehicle::NOTICE_CHANGED => $l->t('The booking of %1$s by %2$s now runs from %3$s to %4$s', [$name, $booker, $at('starts_at'), $at('ends_at')]),
			Vehicle::NOTICE_CANCELLED => $l->t('The booking of %1$s by %2$s from %3$s was cancelled', [$name, $booker, $at('starts_at')]),
			// TRANSLATORS: %3$s is a counter reading with its unit, such as "52140 km", "52140 mi" or "812 h".
			Vehicle::NOTICE_RETURNED => $level === null
				? $l->t('%1$s returned %2$s at %3$s', [$booker, $name, $odo])
				// TRANSLATORS: %3$s is a counter reading with its unit, such as "52140 km"; %4$s%% a share, such as "75%".
				: $l->t('%1$s returned %2$s at %3$s, tank or battery at %4$s%%', [$booker, $name, $odo, (string)$level]),
			default => throw new UnknownNotificationException(),
		};
	}

	/**
	 * A request to an approver, or an answer to the booker (BookingNotices::tellRequested(),
	 * tellAnswered()), worded with the span it was sent with and the names the booking carries
	 * now. Shown only while the booking's approval is still the one sent, so an answer takes the
	 * request off every approver's list and a later answer the earlier one off the booker's; a
	 * request or a question only while the booking is not cancelled, and a request only while the
	 * reader may still answer it. A question carries the comment as its message, read off the
	 * booking like the names, and for the booker only, who may read it.
	 *
	 * @param array<string, mixed> $p
	 * @throws UnknownNotificationException for a subject this app does not send
	 * @throws AlreadyProcessedException if the booking is gone or answered since, or the reader lost the vehicle
	 */
	private function approval(IL10N $l, string $user, Vehicle $vehicle, INotification $notification, array $p): string {
		$subject = $notification->getSubject();
		if (!$this->sees($user, $vehicle)) {
			throw new AlreadyProcessedException();
		}
		try {
			$booking = $this->bookings->findOnVehicle((int)$vehicle->getId(), $notification->getObjectId());
		} catch (DoesNotExistException) {
			throw new AlreadyProcessedException();
		}
		// A cancel leaves the approval as it stood, so an open one also needs the booking live.
		$open = in_array($subject, Booking::OPEN, true);
		if ($booking->getApproval() !== $subject
			|| ($open && $booking->getState() !== Booking::BOOKED)
			|| ($subject === Booking::REQUESTED && !$this->access->may($user, VehicleAccess::EDIT, $vehicle))) {
			throw new AlreadyProcessedException();
		}
		$name = VehicleWords::name($l, $vehicle);
		$at = self::at($l, $p);
		$nameOf = fn (?string $uid): string => $uid === null ? '' : ($this->users->getDisplayName($uid) ?? $uid);
		$by = $nameOf($booking->getApprovalBy());
		$question = (string)$booking->getApprovalComment();
		if ($subject === Booking::ASKED && $question !== '' && $user === $booking->getUserId()) {
			$notification->setParsedMessage(self::shortened($question));
		}

		return match ($subject) {
			Booking::REQUESTED => $l->t('%1$s asks to book %2$s from %3$s to %4$s', [$nameOf($booking->getUserId()), $name, $at('starts_at'), $at('ends_at')]),
			Booking::APPROVED => $l->t('%1$s approved your booking of %2$s from %3$s', [$by, $name, $at('starts_at')]),
			Booking::ASKED => $l->t('%1$s has a question about your booking of %2$s from %3$s', [$by, $name, $at('starts_at')]),
			// Declined by nobody: BookingService::declineUnanswered() at its end.
			Booking::DECLINED => $booking->getApprovalBy() === null
				? $l->t('Your booking of %1$s from %2$s was not approved before its end, so it was declined', [$name, $at('starts_at')])
				: $l->t('%1$s declined your booking of %2$s from %3$s', [$by, $name, $at('starts_at')]),
			default => throw new UnknownNotificationException(),
		};
	}

	/**
	 * A booking an approver made for somebody else (BookingNotices::tellBookedFor() and
	 * tellCancelledByBooker()), with the names the booking carries now. The booker's notice holds
	 * the button that confirms it, and stands until they do or the booking is cancelled; the
	 * maker's stands while the booking stays cancelled. Each only while the reader sees the
	 * vehicle, since a kept one would tell a former driver every later plate.
	 *
	 * @param array<string, mixed> $p
	 * @throws UnknownNotificationException for a subject this app does not send
	 * @throws AlreadyProcessedException if the booking is gone, confirmed or no longer where it stood, or the reader lost the vehicle
	 */
	private function madeFor(IL10N $l, string $user, Vehicle $vehicle, INotification $notification, array $p): string {
		if (!$this->sees($user, $vehicle)) {
			throw new AlreadyProcessedException();
		}
		try {
			$booking = $this->bookings->findOnVehicle((int)$vehicle->getId(), $notification->getObjectId());
		} catch (DoesNotExistException) {
			throw new AlreadyProcessedException();
		}
		$cancelled = $booking->getState() === Booking::CANCELLED;
		$name = VehicleWords::name($l, $vehicle);
		$at = self::at($l, $p);
		$nameOf = fn (string $uid): string => $this->users->getDisplayName($uid) ?? $uid;

		switch ($notification->getSubject()) {
			case BookingNotices::BOOKED_FOR:
				if ($cancelled || $booking->getSeenAt() !== null) {
					throw new AlreadyProcessedException();
				}
				// What the button confirms is the booking as it stands, moved since or not.
				$at = self::at($l, BookingNotices::span($booking));
				$seen = $notification->createAction();
				$seen->setLabel('seen')
					// TRANSLATORS: a button on a notice: the driver confirms that they saw a booking made for them.
					->setParsedLabel($l->t('Seen'))
					->setLink($this->urls->linkToOCSRouteAbsolute('nextfleet.ocs\booking.seen', ['uuid' => $vehicle->getUuid(), 'booking' => $booking->getUuid()]), 'POST')
					->setPrimary(true);
				$notification->addParsedAction($seen);

				return $l->t('%1$s booked %2$s for you from %3$s to %4$s', [$nameOf($booking->getCreatedBy()), $name, $at('starts_at'), $at('ends_at')]);
			case BookingNotices::CANCELLED_BY_BOOKER:
				if (!$cancelled) {
					throw new AlreadyProcessedException();
				}

				return $l->t('%1$s cancelled the booking of %2$s from %3$s that you made for them', [$nameOf($booking->getUserId()), $name, $at('starts_at')]);
			default:
				throw new UnknownNotificationException();
		}
	}

	/**
	 * That the vehicle of a booking is out of use (OutageNotices), as its Status stands now: a
	 * switch or a moved day is read by whoever was told before it. It speaks for all the booker's
	 * bookings, so it names the first still affected. Where none is, it stays only while the one it
	 * was sent for stands where it stood: the day moved, and may move again without a new notice.
	 *
	 * @param array<array-key, mixed> $p
	 * @throws AlreadyProcessedException if the vehicle is ready, or out of use anew, no booking is left to name, or the reader lost the vehicle
	 */
	private function outOfUse(IL10N $l, string $user, Vehicle $vehicle, array $p): string {
		if (!$this->sees($user, $vehicle)) {
			throw new AlreadyProcessedException();
		}
		$vehicleId = (int)$vehicle->getId();
		$outage = $this->outages->findOpenAmong([$vehicleId])[$vehicleId] ?? throw new AlreadyProcessedException();
		$now = $this->time->getTime();
		$today = (new \DateTimeImmutable('@' . $now))->setTimezone($this->zones->of($user))->format('Y-m-d');
		try {
			$sent = $this->bookings->findOnVehicle($vehicleId, (string)($p['booking'] ?? ''));
		} catch (DoesNotExistException) {
			throw new AlreadyProcessedException();
		}
		// `told` goes along with a switch, so a notice it does not know is of an earlier outage.
		if (!in_array((int)$sent->getId(), $outage->getTold() ?? [], true)) {
			throw new AlreadyProcessedException();
		}
		$booking = null;
		foreach ($this->bookings->findSpanning($vehicleId, $now, null) as $one) {
			if ($one->getState() !== Booking::BOOKED || $one->getUserId() !== $user) {
				continue;
			}
			if ($outage->affects($one->getStartsAt(), $one->getStartsAtOff(), $today)) {
				$booking = $one;
				break;
			}
			if ($one->getId() === $sent->getId() && $one->getStartsAt() === ($p['starts_at'] ?? null)) {
				$booking = $one;
			}
		}
		if ($booking === null) {
			throw new AlreadyProcessedException();
		}
		$name = VehicleWords::name($l, $vehicle);
		$start = self::at($l, BookingNotices::span($booking))('starts_at');
		if ($outage->getStatus() === Outage::DEFECTIVE) {
			return $l->t('Your booking of %1$s from %2$s: the vehicle is defective', [$name, $start]);
		}
		$back = $outage->getExpectedBack();

		return $back === null
			? $l->t('Your booking of %1$s from %2$s: the vehicle is in the workshop', [$name, $start])
			: $l->t('Your booking of %1$s from %2$s: the vehicle is in the workshop, expected back on %3$s', [$name, $start, (string)$l->l('date', $back, ['width' => 'medium'])]);
	}

	/** A notice is a line, not a letter: the booking shows the whole text. */
	private static function shortened(string $text): string {
		return mb_strlen($text) > self::LONGEST ? mb_substr($text, 0, self::LONGEST - 1) . '…' : $text;
	}

	/**
	 * One end of the span a booking notice or an Activity Row was sent with, in the reader's words.
	 *
	 * @param array<string, mixed> $p
	 * @return \Closure(string): string by the parameter's key, such as `starts_at` or `ends_at`
	 */
	public static function at(IL10N $l, array $p): \Closure {
		return static fn (string $key): string => (string)$l->l(
			'datetime',
			\DateTime::createFromImmutable(Jurisdictions::localTime((int)($p[$key] ?? 0), (int)($p[$key . '_off'] ?? 0))),
			['width' => 'medium|short'],
		);
	}
}
