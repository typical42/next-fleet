<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Reminders;

use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\Db\OdoReadingMapper;
use OCA\NextFleet\Db\Reminder;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Jurisdiction\IServiceTemplates;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Reminders\NotificationService;
use OCA\NextFleet\Service\Reminders\ReminderEngine;
use OCA\NextFleet\Service\Reminders\ReminderService;
use OCA\NextFleet\Service\Reminders\UserZone;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A snooze ends at a midnight still to come where the person is: in their Nextcloud zone or at the
 * offset the sheet sent, the later of the two, else whichever of them there is, else in UTC
 * (docs/architecture.md#time).
 */
class SnoozeDayTest extends TestCase {
	private const MANAGER = 'mara';
	/** 2026-12-11 01:00 UTC: 20:00 on the 10th in New York. */
	private const EVENING_IN_NEW_YORK = 1796950800;
	private const NEW_YORK = -300;

	private ?Reminder $written = null;

	/** Tomorrow in New York is the 11th, though the server's day is the 11th already. */
	public function testWithoutAZoneTheSentOffsetSaysWhichDayItIs(): void {
		$snoozed = $this->snooze('', '2026-12-11', self::NEW_YORK);

		$this->assertSame('2026-12-11', $snoozed['snoozed_until']);
	}

	public function testTheUsersOwnZoneSaysWhichDayItIs(): void {
		$snoozed = $this->snooze('America/New_York', '2026-12-11', null);

		$this->assertSame('2026-12-11', $snoozed['snoozed_until']);
	}

	/**
	 * Away from the zone they set, the sheet offers the browser's tomorrow: the earlier of the two
	 * days counts, as a snooze to either is no snooze into the past.
	 */
	public function testABrowserBehindTheUsersZoneMayPickItsTomorrow(): void {
		$snoozed = $this->snooze('Europe/Berlin', '2026-12-11', self::NEW_YORK);

		$this->assertSame('2026-12-11', $snoozed['snoozed_until']);
	}

	public function testABrowserAheadOfTheUsersZoneMayPickTheZonesTomorrow(): void {
		$snoozed = $this->snooze('America/New_York', '2026-12-11', 60);

		$this->assertSame('2026-12-11', $snoozed['snoozed_until']);
	}

	public function testTodayInBothIsRefused(): void {
		$this->expectExceptionMessage('until is a day still to come');

		$this->snooze('Europe/Berlin', '2026-12-10', self::NEW_YORK);
	}

	public function testTodayWhereThePersonIsIsRefused(): void {
		$this->expectExceptionMessage('until is a day still to come');

		$this->snooze('', '2026-12-10', self::NEW_YORK);
	}

	/** A client that sends no offset, from before it was asked for, gets the server's day. */
	public function testWithoutEitherTheServersDayCounts(): void {
		$this->expectExceptionMessage('until is a day still to come');

		$this->snooze('', '2026-12-11', null);
	}

	/**
	 * The snooze ends at midnight where the snoozer was, so the offset it is checked at is stored
	 * with it: the sent one, or the zone's at the start of that day, or with both the one whose
	 * midnight comes later, as the earlier of the two days counts above. With neither it ends in
	 * UTC, as the server's day counts.
	 *
	 * @return array<string, array{string, string, mixed, ?int}>
	 */
	public static function snoozers(): array {
		return [
			'a browser alone' => ['', '2026-12-11', self::NEW_YORK, self::NEW_YORK],
			'a zone alone' => ['America/New_York', '2026-12-11', null, self::NEW_YORK],
			'a browser behind the zone' => ['Europe/Berlin', '2026-12-11', self::NEW_YORK, self::NEW_YORK],
			'a browser ahead of the zone' => ['America/New_York', '2026-12-11', 60, self::NEW_YORK],
			'the zone in summer time on that day' => ['Europe/Berlin', '2027-04-01', null, 120],
			// Summer time starts at midnight there: the day starts at 01:00 −03, which is 00:00 −04.
			'a zone whose summer time starts at midnight' => ['America/Santiago', '2027-09-05', null, -240],
			'neither' => ['', '2026-12-12', null, null],
		];
	}

	#[DataProvider('snoozers')]
	public function testASnoozeKeepsTheOffsetItsDayWasCheckedAt(string $zone, string $until, mixed $off, ?int $stored): void {
		$this->snooze($zone, $until, $off);

		$this->assertSame($stored, $this->written?->getSnoozedOff());
	}

	/**
	 * Until tomorrow, picked at 20:00 in New York, when the server's day is tomorrow already: the
	 * reminder stays snoozed till midnight in New York, not over at once.
	 */
	public function testTomorrowPickedInTheEveningWestOfUtcHoldsTillItsMidnightThere(): void {
		$this->snooze('', '2026-12-11', self::NEW_YORK);
		$written = $this->written;
		$this->assertNotNull($written);

		$this->assertSame(Reminder::SNOOZED, ReminderEngine::evaluate($written, new \DateTimeImmutable('@' . self::EVENING_IN_NEW_YORK), null)['state']);
		$this->assertSame(Reminder::WARNED, ReminderEngine::evaluate($written, new \DateTimeImmutable('2026-12-11 05:00 UTC'), null)['state']);
	}

	public function testAnOffsetThatIsNoOffsetIsRefused(): void {
		$this->expectExceptionMessage('off is a UTC offset in minutes');

		$this->snooze('', '2026-12-12', 'evening');
	}

	/** @return array<string, mixed> */
	private function snooze(string $zone, string $until, mixed $off): array {
		$vehicle = new Vehicle();
		$vehicle->setId(7);
		$vehicle->setUuid('0195e2f1-0000-4000-8000-000000000001');
		$gate = $this->createMock(VehicleGate::class);
		$gate->method('reach')->willReturn($vehicle);
		$reminder = new Reminder();
		$reminder->setUuid('0195e2f1-0000-4000-8000-000000000002');
		$reminder->setVehicleId(7);
		$reminder->setTitle('Tyres');
		$reminder->setMode(Reminder::DATE);
		$reminder->setDueDate(new \DateTime('2026-12-12'));
		$reminder->setState(Reminder::DUE);
		$reminder->setOccurrence(1);
		$reminders = $this->createMock(ReminderMapper::class);
		$reminders->method('findOnVehicle')->willReturn($reminder);
		$reminders->method('updateChecked')->willReturnCallback(fn (Reminder $written): Reminder => $this->written = $written);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('now')->willReturn(new \DateTimeImmutable('@' . self::EVENING_IN_NEW_YORK));
		$time->method('getTime')->willReturn(self::EVENING_IN_NEW_YORK);
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->with(self::MANAGER, 'core', 'timezone', '')->willReturn($zone);

		return (new ReminderService(
			$reminders,
			$this->createMock(VehicleService::class),
			$gate,
			$this->createMock(VehicleMapper::class),
			$this->createMock(IServiceTemplates::class),
			$this->createMock(Jurisdictions::class),
			$this->createMock(OdoReadingMapper::class),
			$time,
			$this->createMock(IDBConnection::class),
			$this->createMock(NotificationService::class),
			new UserZone($config),
			$this->createMock(Publisher::class),
		))->snooze(self::MANAGER, $vehicle->getUuid(), $reminder->getUuid(), 1, $until, $off);
	}
}
