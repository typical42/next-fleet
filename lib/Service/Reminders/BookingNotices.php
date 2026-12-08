<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Reminders;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\BookingRecipientMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Notification\VehicleWords;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Notification\IManager;
use Psr\Log\LoggerInterface;

/**
 * The notices of bookings (docs/architecture.md#booking-notices): the one a booker gets when
 * somebody else cancels their booking, those the vehicle's list hears of the events the owner
 * ticked, and a request's to its approvers and their answer's to the booker. Apart from
 * BookingService because deleting a vehicle takes its notices back too, and VehicleService needs
 * only that of bookings.
 */
class BookingNotices {
	/** The booker's cancel notice's object: the booking, so whatever undoes the cancel finds what it sent. */
	public const OBJECT = 'booking';
	/** A list notice's object: the booking too, under its own type so the two never mix. */
	public const EVENT = 'booking_event';
	/**
	 * A request to the approvers, or an answer to the booker: the booking again, the subject
	 * where its approval stood when it was sent (Booking::REQUESTED and the answers).
	 */
	public const APPROVAL = 'booking_approval';
	/** A booking an approver made for somebody else (Booking::madeByAnother()), under its own type. */
	public const MADE_FOR = 'booking_for';
	/** MADE_FOR's subject to the booker it was made for, who confirms it from the notice. */
	public const BOOKED_FOR = 'booked_for';
	/** MADE_FOR's subject to whoever made it, once the booker cancelled it. */
	public const CANCELLED_BY_BOOKER = 'cancelled_by_booker';
	/** OBJECT's subject when the booking ended with the booker's right to book (tellLapsed()). */
	public const LAPSED = 'lapsed';

	public function __construct(
		private BookingMapper $bookings,
		private BookingRecipientMapper $recipients,
		private Names $names,
		private VehicleAccess $access,
		private IManager $notifications,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Tells the booker which booking was cancelled, not by whom: the store is out of an erasure's
	 * reach. Parameters only: the notifier words it when the list is read
	 * (lib/Notification/Notifier.php).
	 */
	public function tellCancelled(Vehicle $vehicle, Booking $booking): void {
		$notification = $this->notifications->createNotification();
		$notification->setApp(Application::APP_ID)
			->setUser($booking->getUserId())
			->setDateTime(\DateTime::createFromImmutable($this->time->now()))
			->setObject(self::OBJECT, $booking->getUuid())
			->setSubject(self::OBJECT, ['vehicle' => $vehicle->getUuid()]);
		$this->notifications->notify($notification);
	}

	/**
	 * Tells the booker that their booking was cancelled because they may no longer book the
	 * vehicle (BookingService::lapse()). They may no longer see it either, so the notice keeps the
	 * name the vehicle has now: one worded from the vehicle when read would tell a former driver
	 * every later plate. For after the commit; a failure is logged, not thrown.
	 */
	public function tellLapsed(Vehicle $vehicle, Booking $booking): void {
		try {
			$notification = $this->notifications->createNotification();
			$notification->setApp(Application::APP_ID)
				->setUser($booking->getUserId())
				->setDateTime(\DateTime::createFromImmutable($this->time->now()))
				->setObject(self::OBJECT, $booking->getUuid())
				->setSubject(self::LAPSED, ['vehicle' => $vehicle->getUuid(), 'name' => VehicleWords::nameOr($vehicle, '')]);
			$this->notifications->notify($notification);
		} catch (\Throwable $e) {
			$this->logger->error('A notice of a booking that ended with its booker\'s access to vehicle ' . $vehicle->getUuid() . ' was not sent', ['exception' => $e]);
		}
	}

	/**
	 * Tells the vehicle's list of one event: each row that hears it, a group by its members, each
	 * account once; an empty list is the owner, hearing the vehicle's events. Never the one who
	 * acted, nor, of a cancel, the booker, whom tellCancelled() tells. Only whoever sees the
	 * vehicle: being on the list grants nothing. For after the commit; a send that fails is logged,
	 * and the rest still go.
	 *
	 * The booking's span, or its handover back, rides along as it stands now, so a later change
	 * does not rewrite the notice; the booker is named when it is read, so the store
	 * holds no name an erasure cannot reach.
	 *
	 * @param value-of<Vehicle::NOTICES> $event
	 * @param list<string> $told who heard of it in a notice of their own already
	 */
	public function tell(Vehicle $vehicle, Booking $booking, string $event, string $actor, array $told = []): void {
		// The booking stands already: a failed lookup must not answer its write with an error.
		try {
			$listeners = $this->listeners($vehicle, $event);
		} catch (\Throwable $e) {
			$this->logger->error('The booking notices of vehicle ' . $vehicle->getUuid() . ' were not sent', ['exception' => $e]);

			return;
		}
		$parameters = ['vehicle' => $vehicle->getUuid()] + ($event === Vehicle::NOTICE_RETURNED
			? ['odo' => $booking->getInOdo(), 'level' => $booking->getInLevel(), 'odo_unit' => $vehicle->getOdoUnit()]
			: self::span($booking));
		$skipped = [$actor, ...$told];
		if ($event === Vehicle::NOTICE_CANCELLED) {
			$skipped[] = $booking->getUserId();
		}
		foreach ($listeners as $uid) {
			if (in_array($uid, $skipped, true)) {
				continue;
			}
			try {
				if (!$this->access->may($uid, VehicleAccess::VIEW, $vehicle)) {
					continue;
				}
				$notification = $this->notifications->createNotification();
				$notification->setApp(Application::APP_ID)
					->setUser($uid)
					->setDateTime(\DateTime::createFromImmutable($this->time->now()))
					->setObject(self::EVENT, $booking->getUuid())
					->setSubject($event, $parameters);
				$this->notifications->notify($notification);
			} catch (\Throwable $e) {
				$this->logger->error('A booking notice of vehicle ' . $vehicle->getUuid() . ' was not sent', ['exception' => $e]);
			}
		}
	}

	/**
	 * Tells the list where a booking stands once nothing waits for an answer (Booking::heard()):
	 * booked, or changed if the list heard of it before; cancelled, if it heard of it at all. A
	 * request is no news to the list, nor is its end.
	 *
	 * @param bool $heard whether the list had heard of it before this write
	 * @param list<string> $told as tell() takes it
	 */
	public function tellSettled(Vehicle $vehicle, Booking $booking, bool $heard, string $actor, array $told = []): void {
		if ($booking->getState() === Booking::BOOKED && !$booking->waits()) {
			$this->tell($vehicle, $booking, $heard ? Vehicle::NOTICE_CHANGED : Vehicle::NOTICE_BOOKED, $actor, $told);
		} elseif ($booking->getState() === Booking::CANCELLED && $heard) {
			$this->tell($vehicle, $booking, Vehicle::NOTICE_CANCELLED, $actor, $told);
		}
	}

	/**
	 * Tells the booker of a booking an approver made for them, who confirms it from the notice
	 * (Notifier). The list is told apart, without them. For after the commit; a failure is
	 * logged, not thrown.
	 *
	 * @return list<string> who was told: tell()'s `$told`
	 */
	public function tellBookedFor(Vehicle $vehicle, Booking $booking): array {
		return $this->tellMadeFor($booking->getUserId(), $vehicle, $booking, self::BOOKED_FOR);
	}

	/**
	 * Tells whoever made a booking for its booker that the booker cancelled it. The list is told
	 * apart, without them. For after the commit; a failure is logged, not thrown.
	 *
	 * @return list<string> who was told: tellSettled()'s `$told`
	 */
	public function tellCancelledByBooker(Vehicle $vehicle, Booking $booking): array {
		return $this->tellMadeFor($booking->getCreatedBy(), $vehicle, $booking, self::CANCELLED_BY_BOOKER);
	}

	/**
	 * Nobody without an account is told, erased or deleted and not renamed yet: the erasure does
	 * not reach the notification store, so a notice under the name would outlive it.
	 *
	 * @return list<string>
	 */
	private function tellMadeFor(string $uid, Vehicle $vehicle, Booking $booking, string $subject): array {
		try {
			if ($this->names->spelled(Access::USER, $uid) === null) {
				return [];
			}
			$notification = $this->notifications->createNotification();
			$notification->setApp(Application::APP_ID)
				->setUser($uid)
				->setDateTime(\DateTime::createFromImmutable($this->time->now()))
				->setObject(self::MADE_FOR, $booking->getUuid())
				->setSubject($subject, ['vehicle' => $vehicle->getUuid()] + self::span($booking));
			$this->notifications->notify($notification);
		} catch (\Throwable $e) {
			$this->logger->error('A notice of a booking made for a driver of vehicle ' . $vehicle->getUuid() . ' was not sent', ['exception' => $e]);

			// Nobody was told, so the list does not leave them out.
			return [];
		}

		return [$uid];
	}

	/**
	 * Asks whoever answers bookings of the vehicle - the owner and the managers, whatever the
	 * list says - to answer one. Never the booker. What was sent of the booking's approval
	 * before goes: it asked about a span, or answered one, that is no longer the booking's. For
	 * after the commit; a failure is logged, not thrown.
	 */
	public function tellRequested(Vehicle $vehicle, Booking $booking): void {
		try {
			$this->notifications->markProcessed($this->notifications->createNotification()
				->setApp(Application::APP_ID)
				->setObject(self::APPROVAL, $booking->getUuid()));
			// The approvers: `edit` is what VehicleAccess::mayApprove() asks for.
			foreach ($this->access->holders($vehicle, VehicleAccess::EDIT) as $uid) {
				if ($uid !== $booking->getUserId()) {
					$this->send($uid, $vehicle, $booking, Booking::REQUESTED);
				}
			}
		} catch (\Throwable $e) {
			$this->logger->error('A booking request of vehicle ' . $vehicle->getUuid() . ' was not sent', ['exception' => $e]);
		}
	}

	/**
	 * Asks accounts that just came to answer the vehicle's bookings - a new owner, a new manager -
	 * the requests that wait already: tellRequested() asked only who answered then. A question
	 * waits for its booker, not for them. Only those who answer now are asked. For after the
	 * commit; a failure is logged, not thrown.
	 *
	 * @param list<string> $uids
	 */
	public function tellWaiting(Vehicle $vehicle, array $uids): void {
		if ($uids === []) {
			return;
		}
		try {
			$requests = array_filter(
				$this->bookings->findWaiting((int)$vehicle->getId(), $this->time->getTime()),
				static fn (Booking $booking): bool => $booking->getApproval() === Booking::REQUESTED,
			);
			if ($requests === []) {
				return;
			}
			$approvers = array_values(array_filter($uids, fn (string $uid): bool => $this->access->may($uid, VehicleAccess::EDIT, $vehicle)));
			foreach ($requests as $booking) {
				foreach ($approvers as $uid) {
					if ($uid === $booking->getUserId()) {
						continue;
					}
					// A manager made a driver and a manager again may hold the request still.
					$this->notifications->markProcessed($this->notifications->createNotification()
						->setApp(Application::APP_ID)
						->setUser($uid)
						->setObject(self::APPROVAL, $booking->getUuid()));
					$this->send($uid, $vehicle, $booking, Booking::REQUESTED);
				}
			}
		} catch (\Throwable $e) {
			$this->logger->error('The waiting booking requests of vehicle ' . $vehicle->getUuid() . ' were not sent', ['exception' => $e]);
		}
	}

	/**
	 * Tells the booker the answer the booking just got, unless they gave it, in place of any
	 * earlier answer: a second question is the one to answer. Who answered is read off the
	 * booking when the notice is read, so the store holds no name an erasure cannot reach.
	 */
	public function tellAnswered(Vehicle $vehicle, Booking $booking, string $actor): void {
		if ($booking->getUserId() === $actor) {
			return;
		}
		try {
			$this->notifications->markProcessed($this->notifications->createNotification()
				->setApp(Application::APP_ID)
				->setUser($booking->getUserId())
				->setObject(self::APPROVAL, $booking->getUuid()));
			$this->send($booking->getUserId(), $vehicle, $booking, (string)$booking->getApproval());
		} catch (\Throwable $e) {
			$this->logger->error('A booking answer of vehicle ' . $vehicle->getUuid() . ' was not sent', ['exception' => $e]);
		}
	}

	/**
	 * Asks again what withdrawAll() took back and still waits for an answer: each request of the
	 * approvers, each question of its booker, each booking made for a booker who has not confirmed
	 * it. Nothing else would: a request has no next round, only its end. For a vehicle brought
	 * back, after the commit; a failure is logged, not thrown.
	 */
	public function tellRestored(Vehicle $vehicle): void {
		$now = $this->time->getTime();
		try {
			$waiting = $this->bookings->findWaiting((int)$vehicle->getId(), $now);
			$unseen = array_filter(
				$this->bookings->findSpanning((int)$vehicle->getId(), $now, null),
				static fn (Booking $booking): bool => $booking->getState() === Booking::BOOKED && $booking->madeByAnother() && $booking->getSeenAt() === null,
			);
		} catch (\Throwable $e) {
			$this->logger->error('The waiting bookings of vehicle ' . $vehicle->getUuid() . ' were not asked again', ['exception' => $e]);

			return;
		}
		foreach ($unseen as $booking) {
			$this->tellBookedFor($vehicle, $booking);
		}
		foreach ($waiting as $booking) {
			if ($booking->getApproval() === Booking::REQUESTED) {
				$this->tellRequested($vehicle, $booking);
				continue;
			}
			try {
				$this->send($booking->getUserId(), $vehicle, $booking, Booking::ASKED);
			} catch (\Throwable $e) {
				$this->logger->error('A booking question of vehicle ' . $vehicle->getUuid() . ' was not sent', ['exception' => $e]);
			}
		}
	}

	private function send(string $uid, Vehicle $vehicle, Booking $booking, string $approval): void {
		$notification = $this->notifications->createNotification();
		$notification->setApp(Application::APP_ID)
			->setUser($uid)
			->setDateTime(\DateTime::createFromImmutable($this->time->now()))
			->setObject(self::APPROVAL, $booking->getUuid())
			->setSubject($approval, ['vehicle' => $vehicle->getUuid()] + self::span($booking));
		$this->notifications->notify($notification);
	}

	/**
	 * The booking's span as it stands, for a notice to keep, and for the notifier to word.
	 *
	 * @return array{starts_at: int, starts_at_off: int, ends_at: int, ends_at_off: int}
	 */
	public static function span(Booking $booking): array {
		return [
			'starts_at' => $booking->getStartsAt(),
			'starts_at_off' => $booking->getStartsAtOff(),
			'ends_at' => $booking->getEndsAt(),
			'ends_at_off' => $booking->getEndsAtOff(),
		];
	}

	/**
	 * Every notice of the vehicle's bookings, read or not.
	 */
	public function withdrawAll(Vehicle $vehicle): void {
		foreach ($this->bookings->findSpanning((int)$vehicle->getId(), 0, null) as $booking) {
			$types = [self::EVENT, self::APPROVAL, self::MADE_FOR];
			if ($booking->getState() === Booking::CANCELLED) {
				$types[] = self::OBJECT;
			}
			foreach ($types as $type) {
				$notification = $this->notifications->createNotification();
				$notification->setApp(Application::APP_ID)->setObject($type, $booking->getUuid());
				$this->notifications->markProcessed($notification);
			}
		}
	}

	/**
	 * The accounts on the list that hear the event, each once, a group's members in its place;
	 * the owner for an empty one. A group deleted since names nobody.
	 *
	 * @return list<string>
	 */
	private function listeners(Vehicle $vehicle, string $event): array {
		$rows = $this->recipients->findByVehicle((int)$vehicle->getId());
		if ($rows === []) {
			return in_array($event, $vehicle->bookingNotices(), true) ? [$vehicle->getUserId()] : [];
		}
		$uids = [];
		foreach ($rows as $row) {
			if (!in_array($event, $row->events($vehicle), true)) {
				continue;
			}
			$groupId = $row->getGroupId();
			if ($groupId === null) {
				$uids[] = (string)$row->getUserId();
				continue;
			}
			array_push($uids, ...$this->names->members($groupId));
		}

		return array_values(array_unique($uids));
	}
}
