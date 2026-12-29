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
use OCA\NextFleet\Db\Outage;
use OCA\NextFleet\Db\OutageMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use Psr\Log\LoggerInterface;

/**
 * Tells the bookers a vehicle's Status affects that it is out of use
 * (docs/architecture.md#status-notices). In two steps: choose() inside the write, so whom it tells
 * is stored with the Outage, and tell() after its commit.
 */
class OutageNotices {
	/** The notice's object: the vehicle, so a booker has one of it at a time. */
	public const OBJECT = 'outage';

	public function __construct(
		private BookingMapper $bookings,
		private OutageMapper $outages,
		private Names $names,
		private VehicleAccess $access,
		private UserZone $zones,
		private IManager $notifications,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * The bookings to tell of an open Outage about to be written, one per booker, and notes them in
	 * its `told`. The caller holds the vehicle, so no booking is made meanwhile.
	 *
	 * @param string $actor who writes it, and is not told
	 * @param Outage|null $was the Outage before a change, or null for a new Status
	 * @return list<Booking>
	 */
	public function choose(Vehicle $vehicle, Outage $outage, string $actor, ?Outage $was = null): array {
		if ($outage->getEndedAt() !== null) {
			return [];
		}
		$now = $this->time->getTime();
		$today = $this->today($actor);
		if ($was !== null) {
			$day = $outage->getExpectedBack()?->format('Y-m-d');
			// Moved to a day already past, it is overdue, which tells nobody.
			if ($day === $was->getExpectedBack()?->format('Y-m-d') || ($day !== null && $day < $today)) {
				return [];
			}
		}
		$vehicleId = (int)$vehicle->getId();
		$done = [$actor => true] + $this->told($outage);

		$chosen = [];
		foreach ($this->bookings->findSpanning($vehicleId, $now, null) as $booking) {
			$booker = $booking->getUserId();
			[$at, $off] = [$booking->getStartsAt(), $booking->getStartsAtOff()];
			if ($booking->getState() !== Booking::BOOKED || isset($done[$booker]) || !$outage->affects($at, $off, $today)) {
				continue;
			}
			// The old day at its word: that it passed told nobody, so a new day has to.
			if ($was?->affects($at, $off)) {
				continue;
			}
			$done[$booker] = true;
			if ($this->reaches($booker, $vehicle)) {
				$chosen[] = $booking;
			}
		}
		if ($chosen !== []) {
			self::note($outage, $chosen);
		}

		return $chosen;
	}

	/**
	 * The booking somebody else just made or moved, if its booker is to be told of the vehicle's
	 * Status, and notes it in the Outage's `told`: whoever wrote it saw the warning, and the booker
	 * did not. The caller holds the vehicle.
	 *
	 * @param array{int, int}|null $was the start before a move and its offset; affected then too, it is no news
	 * @return list<Booking> for tell()
	 */
	public function chooseBookedFor(Vehicle $vehicle, Booking $booking, string $actor, ?array $was = null): array {
		$booker = $booking->getUserId();
		$vehicleId = (int)$vehicle->getId();
		$outage = $booker === $actor ? null : $this->outages->findOpenAmong([$vehicleId])[$vehicleId] ?? null;
		if ($outage === null
			// Whoever set the Status knows it.
			|| $outage->getCreatedBy() === $booker
			|| !$outage->affects($booking->getStartsAt(), $booking->getStartsAtOff(), $this->today($actor))
			|| ($was !== null && $outage->affects($was[0], $was[1], $this->today($actor)))
			|| isset($this->told($outage)[$booker])
			|| !$this->reaches($booker, $vehicle)) {
			return [];
		}
		self::note($outage, [$booking]);
		$this->outages->keepTold($outage);

		return [$booking];
	}

	/**
	 * Sends what choose() chose, each in place of an unread one of an earlier Outage. The notifier
	 * words it when the list is read (Notifier::outOfUse()). For after the commit; a failure is
	 * logged, not thrown.
	 *
	 * @param list<Booking> $bookings
	 */
	public function tell(Vehicle $vehicle, array $bookings): void {
		foreach ($bookings as $booking) {
			try {
				$this->notifications->markProcessed($this->about($vehicle)->setUser($booking->getUserId()));
				$this->notifications->notify($this->about($vehicle)
					->setUser($booking->getUserId())
					->setDateTime(\DateTime::createFromImmutable($this->time->now()))
					->setSubject(self::OBJECT, ['vehicle' => $vehicle->getUuid(), 'booking' => $booking->getUuid(), 'starts_at' => $booking->getStartsAt()]));
			} catch (\Throwable $e) {
				$this->logger->error('A status notice of vehicle ' . $vehicle->getUuid() . ' was not sent', ['exception' => $e]);
			}
		}
	}

	/** Every notice of the vehicle's Status, read or not. */
	public function withdrawAll(Vehicle $vehicle): void {
		$this->notifications->markProcessed($this->about($vehicle));
	}

	/** The day it is for the user. */
	private function today(string $userId): string {
		return (new \DateTimeImmutable('@' . $this->time->getTime()))->setTimezone($this->zones->of($userId))->format('Y-m-d');
	}

	/**
	 * The bookers told of the Outage, by uid.
	 *
	 * @return array<array-key, true>
	 */
	private function told(Outage $outage): array {
		$told = [];
		// By their bookings of any age, since the one they were told of may be over or cancelled.
		foreach ($this->bookings->findAnyByIds($outage->getVehicleId(), $outage->getTold() ?? []) as $booking) {
			$told[$booking->getUserId()] = true;
		}

		return $told;
	}

	/** @param list<Booking> $chosen */
	private static function note(Outage $outage, array $chosen): void {
		$outage->setTold([...$outage->getTold() ?? [], ...array_map(static fn (Booking $booking): int => (int)$booking->getId(), $chosen)]);
	}

	private function about(Vehicle $vehicle): INotification {
		return $this->notifications->createNotification()
			->setApp(Application::APP_ID)
			->setObject(self::OBJECT, $vehicle->getUuid());
	}

	/**
	 * Whether the booker has an account and sees the vehicle. A user backend that fails to answer
	 * costs the notice and not the write.
	 *
	 * @throws DbException for the transaction to be retried or rolled back
	 */
	private function reaches(string $booker, Vehicle $vehicle): bool {
		try {
			return $this->names->spelled(Access::USER, $booker) !== null && $this->access->may($booker, VehicleAccess::VIEW, $vehicle);
		} catch (DbException $e) {
			throw $e;
		} catch (\Throwable $e) {
			$this->logger->error('Whether a booker sees vehicle ' . $vehicle->getUuid() . ' is unknown, so they are not told of its status', ['exception' => $e]);

			return false;
		}
	}
}
