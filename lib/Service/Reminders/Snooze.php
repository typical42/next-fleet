<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Reminders;

use OCA\NextFleet\Db\Reminder;

/**
 * A snooze: the day it lasts until, and the snoozer's UTC offset, where that day starts. It ends at
 * midnight where the snoozer was, not where the server is (docs/architecture.md#time). One from
 * before the offset was stored has none and ends at midnight UTC, as it always did.
 */
final class Snooze {
	/**
	 * @param string $until a plain day, YYYY-MM-DD
	 * @param ?int $off the snoozer's UTC offset in minutes
	 */
	public function __construct(
		public readonly string $until,
		public readonly ?int $off = null,
	) {
	}

	/**
	 * @param ?string $until a plain day, YYYY-MM-DD; null is no snooze
	 */
	public static function at(?string $until, ?int $off): ?self {
		return $until === null ? null : new self($until, $off);
	}

	/**
	 * A snooze until that day starts in the zone. The offset comes from the instant it starts, not
	 * from the clock reading there: where summer time starts at midnight, 00:00 does not exist and
	 * the day starts at 01:00 of the new offset, which is 00:00 of the old one.
	 *
	 * @param string $until a plain day, YYYY-MM-DD
	 */
	public static function inZone(string $until, \DateTimeZone $zone): self {
		$starts = (new \DateTimeImmutable($until, $zone))->getTimestamp();

		return new self($until, intdiv(self::utcMidnight($until) - $starts, 60));
	}

	/** The reminder's snooze, if it has one. */
	public static function of(Reminder $reminder): ?self {
		return self::at($reminder->getSnoozedUntil()?->format('Y-m-d'), $reminder->getSnoozedOff());
	}

	/** Snoozes the reminder so, or clears its snooze. Only the day is on the wire. */
	public static function put(?self $snooze, Reminder $reminder): void {
		$reminder->setSnoozedUntil($snooze === null ? null : new \DateTime($snooze->until));
		$reminder->setSnoozedOff($snooze?->off);
	}

	/** The instant it ends: its day's midnight at its offset. */
	public function endsAt(): int {
		return self::utcMidnight($this->until) - ($this->off ?? 0) * 60;
	}

	private static function utcMidnight(string $day): int {
		return (new \DateTimeImmutable($day, new \DateTimeZone('UTC')))->getTimestamp();
	}

	/** The one that ends later, so both wishes hold; none counts as ended. */
	public static function later(?self $one, ?self $other): ?self {
		if ($one === null || $other === null) {
			return $one ?? $other;
		}

		return $other->endsAt() > $one->endsAt() ? $other : $one;
	}

	/** Whether both are the same snooze, or both none. */
	public static function same(?self $one, ?self $other): bool {
		return $one?->until === $other?->until && $one?->off === $other?->off;
	}
}
