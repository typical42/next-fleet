<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Entries;

use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\TripMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Exception\AccessDeniedException;
use OCA\NextFleet\Exception\BookingConflictException;
use OCA\NextFleet\Exception\StaleUpdateException;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Service\Pool\CostCentreLinks;
use OCA\NextFleet\Service\Reminders\BookingNotices;
use OCA\NextFleet\Service\Reminders\Names;
use OCA\NextFleet\Service\Reminders\OutageNotices;
use OCA\NextFleet\Service\Reminders\UserZone;
use OCA\NextFleet\Service\Support\Field;
use OCA\NextFleet\Service\Units\ShownUnits;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Everything a Booking is written under (CONTEXT.md, Pool). A booking is a plan, not an Entry, so
 * none of the Entry rules apply: no Reading, no audit row, no timeline.
 *
 * @psalm-import-type NextFleetBooking from \OCA\NextFleet\ResponseDefinitions
 * @psalm-import-type NextFleetRecipient from \OCA\NextFleet\ResponseDefinitions
 */
class BookingService {
	use TTransactional;

	/** How far back the list reaches when the client names no start: the last week's. */
	private const LOOKBACK = 7 * 86400;
	/** The bounds of a new span, and how far behind now a start may lie (apply()). */
	private const LONGEST = 90 * 86400;
	private const AHEAD = 365 * 86400;
	private const START_SLACK = 5 * 60;
	/** A handover counter below the vehicle's when it was taken, or a check-in below the check-out. */
	public const ODO_BELOW = 'odo_below';
	/** Checked in after the booking's end. */
	public const LATE = 'late';
	/** What an approver may answer (answer()). */
	public const ANSWERS = [Booking::APPROVED, Booking::ASKED, Booking::DECLINED];

	public function __construct(
		private BookingMapper $bookings,
		private TripMapper $trips,
		private VehicleGate $gate,
		private VehicleMapper $vehicles,
		private VehicleAccess $access,
		private IUserManager $users,
		private Names $names,
		private BookingNotices $notices,
		private ITimeFactory $time,
		private UserZone $zones,
		private IDBConnection $db,
		private LoggerInterface $logger,
		private CostCentreLinks $costCentres,
		private Publisher $activity,
		private OutageNotices $outages,
	) {
	}

	/**
	 * The vehicle's bookings that reach past `from` (a week ago unless named) and start before
	 * `to` (open unless named), cancelled ones included, by start.
	 *
	 * @param array<string, mixed> $params
	 * @return list<NextFleetBooking> each in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not see this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \InvalidArgumentException if `from` or `to` is not an instant
	 */
	public function list(string $userId, string $vehicleUuid, array $params): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::VIEW, $vehicleUuid);
		$from = Field::read('from', 'count', Field::MOMENT, $params['from'] ?? null);
		$to = Field::read('to', 'count', Field::MOMENT, $params['to'] ?? null);

		return $this->wired($userId, $vehicle, $this->bookings->findSpanning(
			(int)$vehicle->getId(),
			is_int($from) ? $from : $this->time->getTime() - self::LOOKBACK,
			is_int($to) ? $to : null,
		));
	}

	/**
	 * Books the vehicle for the caller, or, as its owner or a manager, for `user_id`: anybody who
	 * may book it (docs/architecture.md#booking-for-a-driver).
	 *
	 * @param array<string, mixed> $fields
	 * @return NextFleetBooking the booking as written, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not log on this vehicle, or names somebody else without answering its bookings
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \InvalidArgumentException if a field is not what its column holds, the vehicle is not in service, or `user_id` names nobody who may book the vehicle
	 */
	public function book(string $userId, string $vehicleUuid, array $fields): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::LOG, $vehicleUuid);
		$once = Once::of(
			$fields,
			$this->bookings,
			static fn (Booking $row): bool => $row->getVehicleId() === (int)$vehicle->getId(),
			fn (Booking $row): array => $this->wired($userId, $vehicle, [$row])[0],
		);

		// Whom it is for, and whether the car is in service, is asked of a new booking only: a retry
		// answers the row it wrote, whatever became of the booker's access or of the car since. A car
		// out of service is the answer before any other, since nothing else would make it bookable;
		// only the client_uuid's own checks come first, as finding the retry's row needs them.
		// mayStillBook() asks again under the hold, for a lay-up that commits in between.
		return $once->run(function () use ($userId, $vehicle, $fields, $once): array {
			self::inService($vehicle);

			return $this->insert($userId, $this->booker($userId, $vehicle, $fields['user_id'] ?? null), $vehicle, $fields, $once);
		});
	}

	/**
	 * Whom an approver may name to book() for: booker()'s rule, asked of everybody who holds `log`,
	 * the caller included, by name.
	 *
	 * @return list<NextFleetRecipient>
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user answers no bookings of this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 */
	public function bookers(string $userId, string $vehicleUuid): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::VIEW, $vehicleUuid);
		if (!$this->access->mayApprove($userId, $vehicle)) {
			throw new AccessDeniedException();
		}
		$named = [];
		foreach ($this->access->holders($vehicle, VehicleAccess::LOG) as $uid) {
			if ($this->users->userExists($uid)) {
				$named[] = ['user_id' => $uid, 'display_name' => $this->nameOf($uid)];
			}
		}
		usort($named, static fn (array $one, array $other): int => strnatcasecmp($one['display_name'], $other['display_name']));

		return $named;
	}

	/**
	 * Whom book() books for: the caller unless they name somebody else. Only an approver names
	 * another, since the booking stands at once; and only somebody who may book the vehicle
	 * themselves, so a booking never hands out access. The name is stored as the instance spells
	 * it (Names::spelled()), or the booking would be nobody's to confirm or check out.
	 *
	 * @throws AccessDeniedException
	 * @throws \InvalidArgumentException
	 */
	private function booker(string $userId, Vehicle $vehicle, mixed $named): string {
		if ($named === null || $named === '') {
			return $userId;
		}
		if (!is_string($named)) {
			throw new \InvalidArgumentException('user_id is a uid');
		}
		$uid = $this->names->spelled(Access::USER, $named);
		if ($uid === $userId) {
			return $userId;
		}
		if (!$this->access->mayApprove($userId, $vehicle)) {
			throw new AccessDeniedException();
		}
		if ($uid === null || !$this->access->may($uid, VehicleAccess::LOG, $vehicle)) {
			throw new \InvalidArgumentException('user_id names nobody who may book this vehicle');
		}

		return $uid;
	}

	/**
	 * Whether the booker may still book, asked again under the hold of the vehicle as it stands:
	 * the gate and booker() asked before it. A revoke, a transfer or an erasure that committed in
	 * between cancelled the booker's bookings (lapse()) and would leave this one standing. A
	 * person named is asked to exist as well, as every write that names an account is
	 * (docs/architecture.md#deleting-and-erasing). The car is asked to be in service again here,
	 * so a lay-up that committed in between is seen too.
	 *
	 * @throws AccessDeniedException if the caller may no longer book for themselves
	 * @throws \InvalidArgumentException if the car is out of service, or the person named may no longer book, or is gone
	 */
	private function mayStillBook(string $userId, string $booker, Vehicle $vehicle): void {
		$held = $this->vehicles->findAnyById((int)$vehicle->getId());
		self::inService($held);
		if ($booker === $userId) {
			if (!$this->access->may($booker, VehicleAccess::LOG, $held)) {
				throw new AccessDeniedException();
			}

			return;
		}
		if (!$this->names->existsNow(Access::USER, $booker) || !$this->access->may($booker, VehicleAccess::LOG, $held)) {
			throw new \InvalidArgumentException('user_id names nobody who may book this vehicle');
		}
	}

	/**
	 * What book() writes once it knows the request is no retry. A booking for somebody else stands
	 * on its approver's word, so it waits for nobody.
	 *
	 * @param array<string, mixed> $fields
	 * @param Once<Booking> $once
	 * @return NextFleetBooking
	 * @throws \InvalidArgumentException
	 * @throws BookingConflictException
	 */
	private function insert(string $userId, string $booker, Vehicle $vehicle, array $fields, Once $once): array {
		$booking = new Booking();
		$once->stamp($booking);
		$booking->setVehicleId((int)$vehicle->getId());
		$booking->setUserId($booker);
		$booking->setCreatedBy($userId);
		$booking->setState(Booking::BOOKED);
		$this->apply($booking, $fields);

		// Retried on a deadlock (docs/architecture.md#concurrency).
		/** @var array{Booking, list<Booking>} $result */
		$result = $this->atomicRetry(function () use ($userId, $booker, $vehicle, $booking, $once): array {
			$this->vehicles->hold((int)$vehicle->getId());
			$once->check();
			$this->mayStillBook($userId, $booker, $vehicle);
			if ($this->asksApproval($vehicle) && !$this->takesNow($userId, $vehicle, $booking)) {
				$this->approvalFor($userId, $vehicle, $booking);
			}
			$this->claim($booking);
			$inserted = $this->bookings->insert($booking);

			return [$inserted, $this->outages->chooseBookedFor($vehicle, $inserted, $userId)];
		}, $this->db);
		[$written, $affected] = $result;
		// After the booking stands: a notification out before a rollback would go out again. The
		// list hears of a request once it is approved (answer()).
		if ($written->waits()) {
			$this->notices->tellRequested($vehicle, $written);
		} else {
			// The booker of a booking made for them hears of it in a notice of their own. Nobody took
			// that car yet, whatever its start: the driver checks it out, and a check-out tells nobody.
			$told = $written->madeByAnother() ? $this->notices->tellBookedFor($vehicle, $written) : [];
			$this->notices->tell($vehicle, $written, self::atOnce($written) ? Vehicle::NOTICE_TAKEN : Vehicle::NOTICE_BOOKED, $userId, $told);
		}
		$this->outages->tell($vehicle, $affected);
		$this->publish($vehicle, match (true) {
			$written->waits() => Publisher::REQUESTED,
			self::atOnce($written) => Publisher::TAKEN_NOW,
			default => Publisher::BOOKED,
		}, $written, $userId);

		return $this->wired($userId, $vehicle, [$written])[0];
	}

	/**
	 * Whether the booker booked it to take the car at once (Take it now): their own, starting
	 * within the slack of when it was made, and standing on no answer but their own. Its own take is
	 * part of that step, so it tells nobody again (tookAtOnce()).
	 */
	private static function atOnce(Booking $booking): bool {
		$approval = $booking->getApproval();

		return !$booking->madeByAnother()
			&& $booking->getStartsAt() <= $booking->getCreatedAt() + self::START_SLACK
			&& ($approval === null || ($approval === Booking::APPROVED && $booking->getApprovalBy() === $booking->getUserId()));
	}

	/**
	 * Whether the check-out was Take it now's own take, which the booking's row tells. The check-out
	 * and the row's wording both ask this, so a move before an early take cannot say "took" twice;
	 * nothing changes what it reads once the car is out.
	 */
	public static function tookAtOnce(Booking $booking): bool {
		$out = $booking->getOutAt();

		return self::atOnce($booking)
			&& $out !== null
			&& $booking->getOutBy() === $booking->getUserId()
			&& $out <= $booking->getCreatedAt() + self::START_SLACK;
	}

	/**
	 * Publishes the booking's Activity Row once the write has committed.
	 *
	 * @param ?string $actor null for a change the system made
	 * @param array<string, int> $from a move's span before it (Publisher::span())
	 */
	private function publish(Vehicle $vehicle, string $subject, Booking $booking, ?string $actor, array $from = []): void {
		$this->activity->publish($vehicle, $subject, self::rowOf($booking) + $from, $actor);
	}

	/** @return array<string, mixed> what a booking's row keeps of it */
	private static function rowOf(Booking $booking): array {
		return ['booking' => $booking->getUuid()] + Publisher::span($booking);
	}

	/**
	 * Moves the span or rewrites the purpose, while the car is not yet taken. The booker's change to
	 * a booking asked back is their answer, a new purpose too: it asks its approvers again.
	 *
	 * @param array<string, mixed> $fields
	 * @param int $expectedUpdatedAt the `updated_at` the client read
	 * @return NextFleetBooking the booking as it now stands, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if it is not the user's to change
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if the booking has changed since
	 * @throws \InvalidArgumentException if a field is not what its column holds, or the car is out
	 * @throws BookingConflictException if another live booking holds the new span
	 */
	public function change(string $userId, string $vehicleUuid, string $bookingUuid, int $expectedUpdatedAt, array $fields): array {
		$vehicle = $this->bookable($userId, $vehicleUuid);

		/** @var array{Booking, bool, bool, bool, bool, array<string, int>, list<Booking>} $result */
		$result = $this->atomicRetry(function () use ($userId, $vehicle, $bookingUuid, $expectedUpdatedAt, $fields): array {
			$booking = $this->inState($userId, $vehicle, $bookingUuid, $expectedUpdatedAt, Booking::BOOKED);
			$this->refuseLapsed($booking, $vehicle);
			$was = [$booking->getStartsAt(), $booking->getEndsAt()];
			$from = Publisher::span($booking, 'from_');
			$started = [$booking->getStartsAt(), $booking->getStartsAtOff()];
			$wasPurpose = $booking->getPurpose();
			[$heard, $waited] = [$booking->heard(), $booking->waits()];
			$this->apply($booking, $fields);
			$moved = $was !== [$booking->getStartsAt(), $booking->getEndsAt()];
			// The booker has no other way to answer than this; a save that changes nothing says nothing.
			$replies = $booking->getApproval() === Booking::ASKED && $booking->getUserId() === $userId
				&& ($moved || $booking->getPurpose() !== $wasPurpose);
			// An answer was given to a span, so a new purpose keeps it, unless it is the booker's reply.
			// Moved to a span a new booking would take now, it is taken now and keeps what it had
			// been told. A request asked something, and an approver answers it.
			if (($moved || $replies) && $this->asksApproval($vehicle) && ($waited || !$this->takesNow($userId, $vehicle, $booking))) {
				// A booking from before the switch was heard of by its list when it was made.
				$booking->setAnnounced($heard);
				$this->approvalFor($userId, $vehicle, $booking);
			}
			$this->claim($booking);

			$written = $this->bookings->updateChecked($booking, $expectedUpdatedAt);
			$affected = $moved ? $this->outages->chooseBookedFor($vehicle, $written, $userId, $started) : [];

			return [$written, $moved, $replies, $heard, $waited, $from, $affected];
		}, $this->db);
		[$changed, $moved, $replies, $heard, $waited, $from, $affected] = $result;
		// A new purpose alone is no news to anybody, unless it is the booker's reply: that asks every
		// approver again.
		if ($moved || $replies) {
			if ($changed->waits()) {
				$this->notices->tellRequested($vehicle, $changed);
			} else {
				$this->notices->tellSettled($vehicle, $changed, $heard, $userId);
			}
			// An approver moving a request answered it.
			if ($waited && !$changed->waits()) {
				$this->notices->tellAnswered($vehicle, $changed, $userId);
			}
		}
		$this->outages->tell($vehicle, $affected);
		// The stream tells where the booking is; a new purpose is not that.
		if ($moved) {
			$this->publish($vehicle, Publisher::MOVED, $changed, $userId, $from);
		}
		// approvalFor() answered it: the approver's move is their approval.
		if ($waited && !$changed->waits()) {
			$this->publish($vehicle, Publisher::APPROVED, $changed, $userId);
		}

		return $this->wired($userId, $vehicle, [$changed])[0];
	}

	/**
	 * Cancels the booking. The row stays, `cancelled`, and holds the vehicle no longer.
	 *
	 * @param int $expectedUpdatedAt the `updated_at` the client read
	 * @return NextFleetBooking the booking as it was left, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if it is not the user's to cancel
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if the booking has changed since
	 * @throws \InvalidArgumentException if it is no longer `booked`
	 */
	public function cancel(string $userId, string $vehicleUuid, string $bookingUuid, int $expectedUpdatedAt): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::LOG, $vehicleUuid);

		$cancelled = $this->atomicRetry(function () use ($userId, $vehicle, $bookingUuid, $expectedUpdatedAt): Booking {
			$booking = $this->inState($userId, $vehicle, $bookingUuid, $expectedUpdatedAt, Booking::BOOKED);
			$booking->setState(Booking::CANCELLED);

			return $this->bookings->updateChecked($booking, $expectedUpdatedAt);
		}, $this->db);
		// After the cancel stands: a notification out before a rollback would go out again.
		$told = [];
		if ($cancelled->getUserId() !== $userId) {
			$this->notices->tellCancelled($vehicle, $cancelled);
		} elseif ($cancelled->madeByAnother()) {
			$told = $this->notices->tellCancelledByBooker($vehicle, $cancelled);
		}
		$this->notices->tellSettled($vehicle, $cancelled, $cancelled->heard(), $userId, $told);
		$this->publish($vehicle, Publisher::CANCELLED, $cancelled, $userId);

		return $this->wired($userId, $vehicle, [$cancelled])[0];
	}

	/**
	 * Confirms, as its booker, a booking somebody else made for them. Nothing waits on it: the
	 * booking stood before. The first confirmation is the one kept.
	 *
	 * @return NextFleetBooking the booking, `seen_at` set, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the booking is not the user's
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \InvalidArgumentException if the user made it themselves
	 */
	public function seen(string $userId, string $vehicleUuid, string $bookingUuid): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::VIEW, $vehicleUuid);

		$seen = $this->atomicRetry(function () use ($userId, $vehicle, $bookingUuid): Booking {
			$this->vehicles->hold((int)$vehicle->getId());
			$booking = $this->bookings->findOnVehicle((int)$vehicle->getId(), $bookingUuid);
			if ($booking->getUserId() !== $userId) {
				throw new AccessDeniedException();
			}
			if (!$booking->madeByAnother()) {
				throw new \InvalidArgumentException('only a booking somebody else made for you is confirmed');
			}
			if ($booking->getSeenAt() !== null) {
				return $booking;
			}
			$booking->setSeenAt($this->time->getTime());

			return $this->bookings->updateChecked($booking, $booking->getUpdatedAt());
		}, $this->db);

		return $this->wired($userId, $vehicle, [$seen])[0];
	}

	/**
	 * Answers a booking that waits for one, as the owner or a manager: approved, asked back with
	 * a question, or declined, which cancels it and frees its span. The comment is the
	 * booker's to read.
	 *
	 * @param value-of<self::ANSWERS> $answer
	 * @param array<string, mixed> $fields `comment`, if any
	 * @param int $expectedUpdatedAt the `updated_at` the client read: a booking moved since is
	 *                               not the one the approver saw
	 * @return NextFleetBooking the booking as answered, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user does not answer bookings of this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if the booking has changed since
	 * @throws \InvalidArgumentException if it is no answer, or the booking waits for none
	 */
	public function answer(string $userId, string $vehicleUuid, string $bookingUuid, int $expectedUpdatedAt, string $answer, array $fields): array {
		if (!in_array($answer, self::ANSWERS, true)) {
			throw new \InvalidArgumentException('an answer approves, asks back or declines');
		}
		$comment = Field::read('comment', 'text', Field::TEXT, $fields['comment'] ?? null);
		$vehicle = $this->gate->reach($userId, VehicleAccess::EDIT, $vehicleUuid);

		/** @var array{Booking, bool} $result */
		$result = $this->atomicRetry(function () use ($userId, $vehicle, $bookingUuid, $expectedUpdatedAt, $answer, $comment): array {
			$booking = $this->inState($userId, $vehicle, $bookingUuid, $expectedUpdatedAt, Booking::BOOKED);
			if (!$booking->waits()) {
				throw new \InvalidArgumentException('only a booking waiting for an answer is answered');
			}
			// declineUnanswered() answers it within the hour.
			if ($this->time->getTime() >= $booking->getEndsAt()) {
				throw new \InvalidArgumentException('the booking is over, so it is answered no more');
			}
			$heard = $booking->heard();
			if ($answer === Booking::APPROVED) {
				if (!$this->approve($userId, $booking, $this->vehicles->findAnyById((int)$vehicle->getId()))) {
					throw new \InvalidArgumentException('the booker may no longer book this vehicle');
				}
			} else {
				// A question would wait for a booker who cannot answer it: a decline is what is left.
				if ($answer === Booking::ASKED) {
					$this->refuseLapsed($booking, $vehicle);
				}
				$booking->setApproval($answer);
				$booking->setApprovalBy($userId);
			}
			$booking->setApprovalComment(is_string($comment) ? $comment : null);
			if ($answer === Booking::DECLINED) {
				$booking->setState(Booking::CANCELLED);
			}

			return [$this->bookings->updateChecked($booking, $expectedUpdatedAt), $heard];
		}, $this->db);
		[$answered, $heard] = $result;
		// After the answer stands: a notification out before a rollback would go out again.
		$this->notices->tellAnswered($vehicle, $answered, $userId);
		$this->notices->tellSettled($vehicle, $answered, $heard, $userId);
		$this->publish($vehicle, match ($answer) {
			Booking::APPROVED => Publisher::APPROVED,
			Booking::ASKED => Publisher::ASKED,
			default => Publisher::DECLINED,
		}, $answered, $userId);

		return $this->wired($userId, $vehicle, [$answered])[0];
	}

	/**
	 * Declines every booking still waiting for an answer at its end (Booking::waits()), by nobody
	 * and with no comment: the span it held is over. The booker is told, and the list only if it
	 * had heard of it. For the hourly PendingJob. A booking that fails is logged and left for the
	 * next hour; the rest still go.
	 */
	public function declineUnanswered(): void {
		$now = $this->time->getTime();
		foreach ($this->bookings->findWaitingEnded($now) as $found) {
			try {
				$this->decline($found, $now);
			} catch (\Throwable $e) {
				$this->logger->error('A booking request was not declined at its end', ['exception' => $e]);
			}
		}
	}

	/**
	 * One of declineUnanswered()'s requests.
	 */
	private function decline(Booking $found, int $now): void {
		$vehicle = $this->vehicles->findAnyById($found->getVehicleId());
		/** @var array{?Booking, bool} $result */
		$result = $this->atomicRetry(function () use ($found, $now): array {
			// Read again under the hold: an approver may have answered since.
			$this->vehicles->hold($found->getVehicleId());
			$booking = $this->bookings->findOnVehicle($found->getVehicleId(), $found->getUuid());
			if ($booking->getState() !== Booking::BOOKED || !$booking->waits() || $booking->getEndsAt() > $now) {
				return [null, false];
			}
			$heard = $booking->heard();
			$booking->setState(Booking::CANCELLED);
			$booking->setApproval(Booking::DECLINED);
			$booking->setApprovalBy(null);
			$booking->setApprovalComment(null);

			return [$this->bookings->updateChecked($booking, $booking->getUpdatedAt()), $heard];
		}, $this->db);
		[$declined, $heard] = $result;
		if ($declined === null) {
			return;
		}
		// A deleted vehicle's notices are taken back with it. Its rows wait, unread, for a restore.
		if ($vehicle->getDeletedAt() === null) {
			$this->notices->tellAnswered($vehicle, $declined, '');
			$this->notices->tellSettled($vehicle, $declined, $heard, '');
		}
		$this->publish($vehicle, Publisher::UNANSWERED, $declined, null);
	}

	/**
	 * Cancels each booking of the vehicle not yet taken and not yet over whose booker may no longer
	 * book it: a booking stands on its booker's `log` (docs/architecture.md#bookings). Requests
	 * too. A car `out` stays out: it is with the driver, and the owner or a manager checks it in.
	 * Asks every booker, not only the one a write named: a group's members are not listed on its
	 * grant. Asks of the vehicle read again here, not the caller's copy: a transfer that committed
	 * before the hold moved who owns it. In the caller's transaction, under the vehicle's hold,
	 * after the write that took `log`.
	 *
	 * @return list<array{Booking, bool}> each booking cancelled, and whether its list had heard of
	 *                                    it, for tellLapsed() once the caller has committed
	 */
	public function lapse(Vehicle $vehicle): array {
		$held = $this->vehicles->findAnyById((int)$vehicle->getId());

		return $this->cancelLapsed($held, $this->bookings->findSpanning((int)$vehicle->getId(), $this->time->getTime(), null))[0];
	}

	/**
	 * lapse()'s rule over the bookings given: each `booked` one whose booker may not book the
	 * vehicle as held is cancelled, asked once per booker.
	 *
	 * @param list<Booking> $bookings
	 * @return array{list<array{Booking, bool}>, list<Booking>} each booking cancelled, and whether
	 *                                                          its list had heard of it; then the `booked` ones that stand
	 */
	private function cancelLapsed(Vehicle $held, array $bookings): array {
		$lapsed = [];
		$standing = [];
		/** @var array<string, bool> $books by booker */
		$books = [];
		foreach ($bookings as $booking) {
			if ($booking->getState() !== Booking::BOOKED) {
				continue;
			}
			$booker = $booking->getUserId();
			if ($books[$booker] ??= $this->access->may($booker, VehicleAccess::LOG, $held)) {
				$standing[] = $booking;
				continue;
			}
			$heard = $booking->heard();
			$booking->setState(Booking::CANCELLED);
			$lapsed[] = [$this->bookings->updateChecked($booking, $booking->getUpdatedAt()), $heard];
		}

		return [$lapsed, $standing];
	}

	/**
	 * Tells of what lapse() cancelled, after the caller's commit: a notification out before a
	 * rollback would go out again. The booker hears why while their account exists, also when
	 * they left the vehicle themselves: leaving did not name the bookings it ended. The list hears
	 * of a cancel by its rule.
	 *
	 * @param list<array{Booking, bool}> $lapsed what lapse() answered
	 * @param string $actor who wrote, or '' for a job or the shell
	 */
	public function tellLapsed(Vehicle $vehicle, array $lapsed, string $actor): void {
		$rows = [];
		foreach ($lapsed as [$booking, $heard]) {
			if ($this->users->userExists($booking->getUserId())) {
				$this->notices->tellLapsed($vehicle, $booking);
			}
			$this->notices->tellSettled($vehicle, $booking, $heard, $actor);
			$rows[] = [Publisher::LAPSED, self::rowOf($booking)];
		}
		// The rule cancelled them, not whoever wrote: the rows name nobody.
		$this->activity->publishBySystem($vehicle, $rows);
	}

	/**
	 * Hands the car over to the booker (CONTEXT.md, Pool): the moment is the server's, the counter,
	 * level and note the booker's. Writes no Reading - the trip the check-in prompts is the evidence.
	 *
	 * @param array<string, mixed> $fields
	 * @param ?int $expectedUpdatedAt the `updated_at` the client read, or null to let the state alone decide
	 * @return NextFleetBooking the booking, `out`, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if it is not the user's to take
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws StaleUpdateException if the booking changed since the token
	 * @throws \InvalidArgumentException if a field is not what its column holds, or the booking is
	 *                                   not `booked` or is over
	 * @throws BookingConflictException if another booking of the vehicle is `out`, or holds the
	 *                                  hours before an early start
	 */
	public function checkOut(string $userId, string $vehicleUuid, string $bookingUuid, array $fields, ?int $expectedUpdatedAt = null): array {
		$vehicle = $this->bookable($userId, $vehicleUuid);
		[$odo, $level, $notes, $atOff] = self::handover($fields);
		$now = $this->time->getTime();

		$out = $this->atomicRetry(function () use ($userId, $vehicle, $bookingUuid, $odo, $level, $notes, $atOff, $now, $fields, $expectedUpdatedAt): Booking {
			$booking = $this->inState($userId, $vehicle, $bookingUuid, $expectedUpdatedAt, Booking::BOOKED, $fields);
			if ($now >= $booking->getEndsAt()) {
				throw new \InvalidArgumentException('the booking is over, so the car is no longer taken under it');
			}
			if ($booking->waits()) {
				throw new \InvalidArgumentException('the booking waits for an answer, so the car is not taken under it yet');
			}
			$this->refuseLapsed($booking, $vehicle);
			$taken = $this->bookings->findOut((int)$vehicle->getId());
			if ($taken !== null) {
				throw $this->conflict('the vehicle is still out', $taken);
			}
			// Early is allowed, but it claims the hours before the start as well.
			$before = $now < $booking->getStartsAt()
				? $this->bookings->findLiveOverlapping((int)$vehicle->getId(), $now, $booking->getStartsAt(), $now, $booking->getId())[0] ?? null
				: null;
			if ($before !== null) {
				throw $this->conflict('the vehicle is booked until then', $before);
			}
			$booking->setState(Booking::OUT);
			$booking->setOutAt($now);
			$booking->setOutAtOff($atOff);
			$booking->setOutAtTz(Field::momentZone('at_tz', $fields, null, $now, $atOff));
			$booking->setOutOdo($odo);
			$booking->setOutLevel($level);
			$booking->setOutNotes($notes);
			$booking->setOutBy($userId);

			return $this->bookings->updateChecked($booking, $booking->getUpdatedAt());
		}, $this->db);
		if (!self::tookAtOnce($out)) {
			$this->publish($vehicle, Publisher::TAKEN, $out, $userId);
		}

		return $this->wired($userId, $vehicle, [$out])[0];
	}

	/**
	 * Takes the car back, as check-out took it, and answers the trip the handover describes for the
	 * entry sheet to prefill. Logs no trip: a business trip needs a purpose and a partner only the
	 * driver knows. Any vehicle, since a car laid up while out still comes back.
	 *
	 * @param array<string, mixed> $fields
	 * @param ?int $expectedUpdatedAt as checkOut() takes it
	 * @return NextFleetBooking the booking, `returned`, in its wire form, its `trip_draft` set
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if it is not the user's to give back
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws StaleUpdateException if the booking changed since the token
	 * @throws \InvalidArgumentException if a field is not what its column holds, or the car is not out
	 */
	public function checkIn(string $userId, string $vehicleUuid, string $bookingUuid, array $fields, ?int $expectedUpdatedAt = null): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::LOG, $vehicleUuid);
		[$odo, $level, $notes, $atOff] = self::handover($fields);
		$now = $this->time->getTime();

		$in = $this->atomicRetry(function () use ($userId, $vehicle, $bookingUuid, $odo, $level, $notes, $atOff, $now, $fields, $expectedUpdatedAt): Booking {
			$booking = $this->inState($userId, $vehicle, $bookingUuid, $expectedUpdatedAt, Booking::OUT, $fields);
			$booking->setState(Booking::RETURNED);
			$booking->setInAt($now);
			$booking->setInAtOff($atOff);
			$booking->setInAtTz(Field::momentZone('at_tz', $fields, null, $now, $atOff));
			$booking->setInOdo($odo);
			$booking->setInLevel($level);
			$booking->setInNotes($notes);
			$booking->setInBy($userId);

			return $this->bookings->updateChecked($booking, $booking->getUpdatedAt());
		}, $this->db);
		$this->notices->tell($vehicle, $in, Vehicle::NOTICE_RETURNED, $userId);
		$this->publish($vehicle, Publisher::RETURNED, $in, $userId);

		return $this->wired($userId, $vehicle, [$in])[0];
	}

	/**
	 * Ties a trip just written to the booking it was logged from. Inside the trip's transaction and
	 * under the vehicle's hold, so two trips logged from one booking cannot both be tied, and a
	 * refusal takes the trip back with it.
	 *
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if it is not the user's booking to log
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if the vehicle has no such booking
	 * @throws BookingConflictException if the car is not back yet, or the booking has its trip
	 */
	public function tie(string $userId, Vehicle $vehicle, string $bookingUuid, Trip $trip): void {
		$booking = $this->theirs($userId, $vehicle, $bookingUuid);
		if ($booking->getState() !== Booking::RETURNED) {
			throw $this->conflict('only a booking whose car is back is logged as a trip', $booking);
		}
		if ($booking->getTripId() !== null) {
			throw $this->conflict('the booking has its trip already', $booking);
		}
		$booking->setTripId((int)$trip->getId());
		$this->bookings->updateChecked($booking, $booking->getUpdatedAt());
	}

	/**
	 * The trip a returned booking describes: out to in, counter to counter, and the vehicle's
	 * default cost centre. No category: only the driver knows whether the drive was business.
	 *
	 * @return array{started_at: ?int, started_at_off: ?int, started_at_tz: ?string, ended_at: ?int, ended_at_off: ?int, ended_at_tz: ?string, start_odo: ?int, end_odo: ?int, purpose: ?string, cost_centre_uuid: ?string}
	 */
	private static function draft(Booking $booking, ?string $centre): array {
		return [
			'started_at' => $booking->getOutAt(),
			'started_at_off' => $booking->getOutAtOff(),
			'started_at_tz' => $booking->getOutAtTz(),
			'ended_at' => $booking->getInAt(),
			'ended_at_off' => $booking->getInAtOff(),
			'ended_at_tz' => $booking->getInAtTz(),
			'start_odo' => $booking->getOutOdo(),
			'end_odo' => $booking->getInOdo(),
			'purpose' => $booking->getPurpose(),
			'cost_centre_uuid' => $centre,
		];
	}

	/**
	 * The vehicle, for a booking to be moved or taken on it: `log`, and in service. book() asks the
	 * same once it knows the request is no retry, and again under its hold (mayStillBook()).
	 *
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \InvalidArgumentException
	 */
	private function bookable(string $userId, string $vehicleUuid): Vehicle {
		$vehicle = $this->gate->reach($userId, VehicleAccess::LOG, $vehicleUuid);
		self::inService($vehicle);

		return $vehicle;
	}

	/**
	 * A laid-up or sold car is not in the pool.
	 *
	 * @throws \InvalidArgumentException
	 */
	private static function inService(Vehicle $vehicle): void {
		if ($vehicle->getLifecycle() !== Vehicle::ACTIVE) {
			throw new \InvalidArgumentException('the vehicle is not in service, so it takes no booking');
		}
	}

	/**
	 * One booking of the vehicle, under its hold, that is the user's to act on and in `state`.
	 * The token is checked here as well as by the write, so a stale client hears 412 rather than
	 * a refusal of a span or state it never saw. A handover's token is optional: without it, what
	 * counts is the state the car is in when it is taken. With it, the retry of a handover whose
	 * answer was lost hears 412 and reads back whether `out_by` or `in_by` names its writer. Its
	 * counter is checked against the units the sheet showed (ShownUnits).
	 *
	 * @param array<string, mixed> $fields a handover's request
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws StaleUpdateException
	 * @throws \InvalidArgumentException
	 */
	private function inState(string $userId, Vehicle $vehicle, string $bookingUuid, ?int $expectedUpdatedAt, string $state, array $fields = []): Booking {
		$this->vehicles->holdUnits($vehicle);
		$booking = $this->theirs($userId, $vehicle, $bookingUuid);
		ShownUnits::check($vehicle, $fields);
		if ($expectedUpdatedAt !== null && $booking->getUpdatedAt() !== $expectedUpdatedAt) {
			throw new StaleUpdateException('fleet_bookings row ' . (string)$booking->getId() . ' has changed since it was read');
		}
		if ($booking->getState() !== $state) {
			throw new \InvalidArgumentException(match ($state) {
				Booking::BOOKED => 'only a booking not yet taken changes, is cancelled or is checked out',
				default => 'only a booking whose car is out is checked in',
			});
		}

		return $booking;
	}

	/**
	 * One booking of the vehicle that is the user's to act on (VehicleAccess::mayBooking()).
	 *
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 */
	private function theirs(string $userId, Vehicle $vehicle, string $bookingUuid): Booking {
		$booking = $this->bookings->findOnVehicle((int)$vehicle->getId(), $bookingUuid);
		if (!$this->access->mayBooking($userId, $vehicle, $booking->getUserId())) {
			throw new AccessDeniedException();
		}

		return $booking;
	}

	/**
	 * What a handover states, at check-out and check-in alike: the counter, required; the tank or
	 * battery as a percentage; a note; and the offset of the moment the server takes.
	 *
	 * @param array<string, mixed> $fields
	 * @return array{int, ?int, ?string, int}
	 * @throws \InvalidArgumentException
	 */
	private static function handover(array $fields): array {
		$odo = self::required('odo', 'count', $fields, Field::COUNTER);
		$level = Field::read('level', 'count', 100, $fields['level'] ?? null);
		$notes = Field::read('notes', 'text', Field::TEXT, $fields['notes'] ?? null);

		return [$odo, is_int($level) ? $level : null, is_string($notes) ? $notes : null, self::required('at_off', 'offset', $fields)];
	}

	/**
	 * The next midnight after now where the user lives: their Nextcloud zone, else the offset the
	 * sheet sent. From now rather than the start, which may lie five minutes ahead and past
	 * midnight; and from their zone where they set one, since a client may send any offset.
	 */
	private function dayEnd(string $userId, Booking $booking): int {
		$now = $this->time->getTime();
		$zone = $this->zones->own($userId);
		$here = $zone === null
			? Jurisdictions::localTime($now, $booking->getStartsAtOff())
			: (new \DateTimeImmutable('@' . $now))->setTimezone($zone);

		return $here->modify('tomorrow')->getTimestamp();
	}

	/**
	 * Whether the user's booking is Take it now, which waits for nobody: their own, starting
	 * within the slack, back by the end of their day (docs/architecture.md#booking-approval).
	 * Take it now books, then checks out, from the client, so a start within the slack is the car
	 * taken. Kept past the day it is a booking ahead, and a driver the owner blocked asks like
	 * anybody. Made for somebody else, it is approved by its maker.
	 *
	 * A moved booking's start may lie further behind only as it stood already: apply() lets no
	 * new one, so what a move adds lies between now and midnight, as a new Take it now's would.
	 * Under the vehicle's hold, which the owner's block of a driver takes too (GrantService::change()).
	 */
	private function takesNow(string $userId, Vehicle $vehicle, Booking $booking): bool {
		return $booking->getUserId() === $userId
			&& $booking->getStartsAt() <= $this->time->getTime() + self::START_SLACK
			&& $booking->getEndsAt() <= $this->dayEnd($userId, $booking)
			&& $this->access->may($userId, VehicleAccess::TAKE_NOW, $this->vehicles->findAnyById((int)$vehicle->getId()));
	}

	/**
	 * Whether the vehicle's bookings wait for an answer, read again under its hold: the vehicle
	 * the caller reached was read before it, and turning approval off, the vehicle's or the
	 * owner's default, approves what waits under the same row (VehicleService::update(),
	 * VehicleService::approveByDefault()). Only that way round matters: a booking made while
	 * approval is turned on is one made before it.
	 */
	private function asksApproval(Vehicle $vehicle): bool {
		if (!$vehicle->needsApproval()) {
			return false;
		}
		$held = $this->vehicles->findAnyById((int)$vehicle->getId());
		$this->vehicles->refreshOwnerApproval($held);

		return $held->needsApproval();
	}

	/**
	 * Approves every booking of the vehicle that waits for an answer, as the user, once nobody
	 * needs to give one (VehicleService::update(), approveByDefault(), restore()). A question asked
	 * back is moot then. One whose booker may no longer book is cancelled instead, by lapse()'s
	 * rule: with nobody to answer it, it would wait on for an approval the server refuses. Only
	 * what waits: VehicleService::update() calls this on every edit while approval is off, and an
	 * edit cancels no booking that stands. One over already is past answering:
	 * declineUnanswered() declines it. In the caller's transaction, under the vehicle's hold, with
	 * the vehicle as written there.
	 *
	 * Answers each booking approved, and whether its list had heard of it before (Booking::heard());
	 * then each one cancelled, the same way, for tellLapsed() once the caller has committed.
	 *
	 * @return array{list<array{Booking, bool}>, list<array{Booking, bool}>}
	 */
	public function approveWaiting(string $userId, Vehicle $held): array {
		[$lapsed, $standing] = $this->cancelLapsed($held, $this->bookings->findWaiting((int)$held->getId(), $this->time->getTime()));
		$approved = [];
		foreach ($standing as $booking) {
			$heard = $booking->heard();
			$booking->approve($userId);
			$booking->setApprovalComment(null);
			$approved[] = [$this->bookings->updateChecked($booking, $booking->getUpdatedAt()), $heard];
		}

		return [$approved, $lapsed];
	}

	/**
	 * Approves the booking as the user, unless its booker may no longer book the vehicle as it
	 * stands under the hold: a booking stands on its booker's `log` (docs/architecture.md#bookings).
	 * lapse() cancels a request with it, but one left from before 1.1.0, or one whose booker left a
	 * group before ForgetMemberJob ran, still waits: an approver declines it, or nobody, and
	 * declineUnanswered() does at its end. approvalFor() needs no such step: book() and change()
	 * asked the booker first; nor does approveWaiting(), whose cancelLapsed() did.
	 *
	 * @return bool whether it approved
	 */
	private function approve(string $userId, Booking $booking, Vehicle $held): bool {
		if (!$this->access->may($booking->getUserId(), VehicleAccess::LOG, $held)) {
			return false;
		}
		$booking->approve($userId);

		return true;
	}

	/**
	 * Refuses to move, take or ask back a booking whose booker may no longer book the vehicle as it
	 * stands under the hold. Such a booking is only cancelled, or declined (approve()): moved or
	 * taken, it would stand again without its booker's `log`, and a question would wait for a
	 * booker who cannot answer it.
	 *
	 * @throws \InvalidArgumentException
	 */
	private function refuseLapsed(Booking $booking, Vehicle $vehicle): void {
		if (!$this->access->may($booking->getUserId(), VehicleAccess::LOG, $this->vehicles->findAnyById((int)$vehicle->getId()))) {
			throw new \InvalidArgumentException('the booker may no longer book this vehicle, so the booking is only cancelled');
		}
	}

	/**
	 * Where a booking the user makes or moves stands on a vehicle whose bookings wait for an
	 * answer: an approver's own hand answers it, anyone else's asks. What was said about the
	 * span before goes with it.
	 */
	private function approvalFor(string $userId, Vehicle $vehicle, Booking $booking): void {
		if ($this->access->mayApprove($userId, $vehicle)) {
			$booking->approve($userId);
		} else {
			$booking->setApproval(Booking::REQUESTED);
			$booking->setApprovalBy(null);
		}
		$booking->setApprovalComment(null);
	}

	/**
	 * Refuses the span when another live booking holds any second of it - an `out` one the hours it
	 * was taken early and those it is overdue as well. Under the vehicle's hold, or two bookings
	 * checked at once could both find it free.
	 *
	 * @throws BookingConflictException
	 */
	private function claim(Booking $booking): void {
		$held = $this->bookings->findLiveOverlapping($booking->getVehicleId(), $booking->getStartsAt(), $booking->getEndsAt(), $this->time->getTime(), $booking->getId())[0] ?? null;
		if ($held !== null) {
			throw $this->conflict($held->getState() === Booking::OUT ? 'the vehicle is still out then' : 'the vehicle is booked then', $held);
		}
	}

	/** The refusal that names the booking in the way, so the sheet can say whose it is and when. */
	private function conflict(string $message, Booking $held): BookingConflictException {
		return new BookingConflictException($message, [
			'uuid' => $held->getUuid(),
			'user_id' => $held->getUserId(),
			'user_name' => $this->nameOf($held->getUserId()),
			'starts_at' => $held->getStartsAt(),
			'starts_at_off' => $held->getStartsAtOff(),
			'ends_at' => $held->getEndsAt(),
			'ends_at_off' => $held->getEndsAtOff(),
			// `out` is "still with Anna", anything else "booked by Anna": the sheet words it by this.
			'state' => $held->getState(),
			// A request in the way reads "requested by Anna".
			'approval' => $held->getApproval(),
		]);
	}

	/**
	 * The span and the purpose, as the sheet sends them. A booking that is over already would be
	 * a trip, so it cannot be made.
	 *
	 * @param array<string, mixed> $fields
	 * @throws \InvalidArgumentException
	 */
	private function apply(Booking $booking, array $fields): void {
		// What an edit started from: a span kept as it was is not measured against bounds it predates.
		[$wasStart, $wasEnd] = $booking->getId() === null ? [null, null] : [$booking->getStartsAt(), $booking->getEndsAt()];
		$booking->setStartsAt(self::required('starts_at', 'count', $fields, Field::MOMENT));
		$booking->setStartsAtOff(self::required('starts_at_off', 'offset', $fields));
		$booking->setEndsAt(self::required('ends_at', 'count', $fields, Field::MOMENT));
		$booking->setEndsAtOff(self::required('ends_at_off', 'offset', $fields));
		$booking->setStartsAtTz(Field::momentZone('starts_at_tz', $fields, $booking->getStartsAtTz(), $booking->getStartsAt(), $booking->getStartsAtOff()));
		$booking->setEndsAtTz(Field::momentZone('ends_at_tz', $fields, $booking->getEndsAtTz(), $booking->getEndsAt(), $booking->getEndsAtOff()));
		$purpose = Field::read('purpose', 'text', 255, $fields['purpose'] ?? null);
		$booking->setPurpose(is_string($purpose) ? $purpose : null);

		if ($booking->getEndsAt() <= $booking->getStartsAt()) {
			throw new \InvalidArgumentException('ends_at is after starts_at');
		}
		$now = $this->time->getTime();
		if ($booking->getEndsAt() <= $now) {
			throw new \InvalidArgumentException('ends_at is still to come');
		}
		$kept = $booking->getStartsAt() === $wasStart && $booking->getEndsAt() === $wasEnd;
		// A pool car held for a season is no booking but a reassignment, and one held years ahead
		// blocks a span nobody can plan around (docs/security.md).
		if (!$kept && $booking->getEndsAt() - $booking->getStartsAt() > self::LONGEST) {
			throw new \InvalidArgumentException('a booking spans 90 days at most');
		}
		if (!$kept && $booking->getEndsAt() > $now + self::AHEAD) {
			throw new \InvalidArgumentException('ends_at is a year ahead at most');
		}
		// Taking the car now sends the moment the sheet was saved, a little behind by the time it
		// arrives. Someone running late keeps the start they booked; a new one may not lie behind.
		if ($booking->getStartsAt() < $now - self::START_SLACK && $booking->getStartsAt() !== $wasStart) {
			throw new \InvalidArgumentException('starts_at is in the past');
		}
	}

	/**
	 * A number the request must carry: a span's field, since a PUT states the whole booking, or a
	 * handover's counter and offset.
	 *
	 * @param array<string, mixed> $fields
	 * @throws \InvalidArgumentException
	 */
	private static function required(string $column, string $kind, array $fields, ?int $bound = null): int {
		$value = Field::read($column, $kind, $bound, $fields[$column] ?? null);
		if (!is_int($value)) {
			throw new \InvalidArgumentException($column . ' is required');
		}

		return $value;
	}

	/** An erased booker's pseudonym has no account, and reads as itself. */
	private function nameOf(string $uid): string {
		return $this->users->getDisplayName($uid) ?? $uid;
	}

	/**
	 * What looks wrong about a handover, worked out on every read and never stored, so a Reading
	 * entered later changes it; never a refusal, since the car has moved whatever the screen says.
	 * The counter at check-out is measured against the vehicle's when the car was taken, not now:
	 * the trip logged from the booking moves the counter past it.
	 *
	 * @param ?int $counterAtOut the vehicle's main counter at `out_at` (BookingMapper::findCountersAtOut())
	 * @return list<self::ODO_BELOW|self::LATE>
	 */
	private static function flags(Booking $booking, ?int $counterAtOut): array {
		$flags = [];
		$outOdo = $booking->getOutOdo();
		$inOdo = $booking->getInOdo();
		if ($outOdo !== null && (($counterAtOut !== null && $outOdo < $counterAtOut) || ($inOdo !== null && $inOdo < $outOdo))) {
			$flags[] = self::ODO_BELOW;
		}
		$inAt = $booking->getInAt();
		if ($inAt !== null && $inAt > $booking->getEndsAt()) {
			$flags[] = self::LATE;
		}

		return $flags;
	}

	/**
	 * Bookings in their wire form: the booker by name, the trip by uuid, and `may` - what the
	 * caller may do to each, so the screen offers what the server takes.
	 *
	 * @param list<Booking> $bookings
	 * @return list<NextFleetBooking>
	 */
	public function wired(string $userId, Vehicle $vehicle, array $bookings): array {
		$tripIds = [];
		foreach ($bookings as $booking) {
			$tripId = $booking->getTripId();
			if ($tripId !== null) {
				$tripIds[] = $tripId;
			}
		}
		$trips = $this->trips->findAnyByIds((int)$vehicle->getId(), $tripIds);
		$counters = $this->bookings->findCountersAtOut($bookings);
		$now = $this->time->getTime();
		$names = [];
		/** @var array<string, bool> $books whether each booker may still book, asked once per booker */
		$books = [];
		$approves = $this->access->mayApprove($userId, $vehicle);
		// What a trip logged from a returned booking takes, as any new trip does.
		$centre = $this->costCentres->defaultOf($vehicle)?->getUuid();

		return array_map(function (Booking $booking) use ($userId, $vehicle, $trips, $counters, $now, $approves, $centre, &$names, &$books): array {
			$booker = $booking->getUserId();
			$names[$booker] ??= $this->nameOf($booker);
			$maker = $booking->getCreatedBy();
			$names[$maker] ??= $this->nameOf($maker);
			$state = $booking->getState();
			$trip = $trips[$booking->getTripId() ?? 0] ?? null;
			$untripped = $state === Booking::RETURNED && $booking->getTripId() === null;
			// bookable()'s rule: a laid-up car keeps its bookings but moves none and is not taken.
			$active = $vehicle->getLifecycle() === Vehicle::ACTIVE;
			$mine = $this->access->mayBooking($userId, $vehicle, $booker);
			$answers = $state === Booking::BOOKED && $booking->waits() && $approves && $now < $booking->getEndsAt();
			// refuseLapsed()'s rule: a booking whose booker may no longer book is only cancelled or
			// declined. Asked only where it hides something, and of a caller acting on their own
			// booking never: the gate gave them `log` to act on it at all.
			$hides = ($mine && $state === Booking::BOOKED) || $answers;
			$stands = !$hides || $booker === $userId || ($books[$booker] ??= $this->access->may($booker, VehicleAccess::LOG, $vehicle));
			$may = $mine ? array_keys(array_filter([
				'edit' => $state === Booking::BOOKED && $active && $stands,
				'cancel' => $state === Booking::BOOKED,
				'check_out' => $state === Booking::BOOKED && $active && $now < $booking->getEndsAt() && !$booking->waits() && $stands,
				'check_in' => $state === Booking::OUT,
				'log_trip' => $untripped,
				// Handover photos. DocumentService takes a paper on any booking by the same rule;
				// the screen offers only those handed over, which are the ones a photo is of.
				'attach' => $state === Booking::OUT || $state === Booking::RETURNED,
			])) : [];
			// The trip opens in the entry sheet by its own rule, as its timeline row does
			// (VehicleGate::changes()); a voided one is no longer read.
			if ($trip !== null && $trip->getDeletedAt() === null && $this->access->mayChange($userId, VehicleAccess::EDIT, $vehicle, $trip->getCreatedBy())) {
				$may[] = 'open_trip';
			}
			// answer()'s rule, one word for each answer.
			if ($answers) {
				array_push($may, ...($stands ? ['approve', 'ask', 'decline'] : ['decline']));
			}

			return [
				'uuid' => $booking->getUuid(),
				'user_id' => $booker,
				'user_name' => $names[$booker],
				'starts_at' => $booking->getStartsAt(),
				'starts_at_off' => $booking->getStartsAtOff(),
				'ends_at' => $booking->getEndsAt(),
				'ends_at_off' => $booking->getEndsAtOff(),
				'starts_at_tz' => $booking->getStartsAtTz(),
				'ends_at_tz' => $booking->getEndsAtTz(),
				'purpose' => $booking->getPurpose(),
				'state' => $state,
				'out_at' => $booking->getOutAt(),
				'out_at_off' => $booking->getOutAtOff(),
				'out_at_tz' => $booking->getOutAtTz(),
				'out_odo' => $booking->getOutOdo(),
				'out_level' => $booking->getOutLevel(),
				'out_notes' => $booking->getOutNotes(),
				'out_by' => $booking->getOutBy(),
				'in_at' => $booking->getInAt(),
				'in_at_off' => $booking->getInAtOff(),
				'in_at_tz' => $booking->getInAtTz(),
				'in_odo' => $booking->getInOdo(),
				'in_level' => $booking->getInLevel(),
				'in_notes' => $booking->getInNotes(),
				'in_by' => $booking->getInBy(),
				'trip_uuid' => $trip?->getUuid(),
				// The trip stays tied when voided: the booking was driven, whatever became of its log.
				'trip_voided' => $trip?->getDeletedAt() !== null,
				'trip_draft' => $untripped ? self::draft($booking, $centre) : null,
				'approval' => $booking->getApproval(),
				// Between the booker and whoever answers: a question may be about the booker.
				'approval_comment' => $booker === $userId || $approves ? $booking->getApprovalComment() : null,
				'approval_by' => $booking->getApprovalBy(),
				'flags' => self::flags($booking, $counters[(int)$booking->getId()] ?? null),
				'created_at' => $booking->getCreatedAt(),
				'updated_at' => $booking->getUpdatedAt(),
				'created_by' => $maker,
				'created_by_name' => $names[$maker],
				// Whether the booker read their notice is the booker's and their approvers' to know.
				'seen_at' => $booker === $userId || $approves ? $booking->getSeenAt() : null,
				'may' => $may,
			];
		}, $bookings);
	}
}
