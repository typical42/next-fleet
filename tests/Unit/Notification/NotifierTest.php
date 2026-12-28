<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Notification;

use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\Budget;
use OCA\NextFleet\Db\BudgetMapper;
use OCA\NextFleet\Db\Outage;
use OCA\NextFleet\Db\OutageMapper;
use OCA\NextFleet\Db\Reminder;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Db\ReminderRecipient;
use OCA\NextFleet\Db\ReminderRecipientMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Notification\Notifier;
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
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\IAction;
use OCP\Notification\INotification;
use OCP\Notification\UnknownNotificationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every point the engine receipts, and every role a grant gives, reads as a sentence; the
 * integration suites (tests/Integration/ReminderJobTest.php, GrantNotificationTest.php) show them
 * arriving in a real language.
 */
class NotifierTest extends TestCase {
	/** What the notifier read, one word per read. @var list<string> */
	private array $asked = [];
	/** @return array<string, array{string, ?string, ?int, string}> */
	public static function points(): array {
		return [
			'a month before' => ['month_before', '2031-05-31', null, 'B-XY 123: Oil change is due on 31 May 2031'],
			'the month it is due' => ['month_start', '2031-05-31', null, 'B-XY 123: Oil change is due on 31 May 2031'],
			'on the day' => ['due_date', '2031-05-31', null, 'B-XY 123: Oil change is due today'],
			'the lead by km' => ['odo', null, 150000, 'B-XY 123: Oil change is due at 150000 km'],
			'the km reached' => ['odo_due', null, 150000, 'B-XY 123: Oil change is due'],
			'the day after' => ['overdue', '2031-05-31', null, 'B-XY 123: Oil change is overdue (due 31 May 2031)'],
		];
	}

	#[DataProvider('points')]
	public function testEachPointReadsAsASentence(string $point, ?string $dueDate, ?int $dueOdo, string $expected): void {
		$parsed = null;
		$notification = $this->notification($point, $dueDate, $dueOdo);
		$notification->method('setParsedSubject')->willReturnCallback(function (string $subject) use (&$parsed, $notification) {
			$parsed = $subject;

			return $notification;
		});

		$this->notifier(reminder: self::reminder($dueDate, $dueOdo))->prepare($notification, 'en');

		$this->assertSame($expected, $parsed);
	}

	/** Taken off the list - by hand, or pruned with a revoke - while the notice stood. */
	public function testAReminderForAReaderOffTheListIsProcessed(): void {
		$this->expectException(AlreadyProcessedException::class);

		$this->notifier(listed: false)->prepare($this->notification('due_date', '2031-05-31', null), 'en');
	}

	/** @return array<string, array{\Closure(Reminder): void}> */
	public static function overReminders(): array {
		return [
			'deleted' => [static fn (Reminder $r) => $r->setDeletedAt(1)],
			'done' => [static fn (Reminder $r) => $r->setState(Reminder::DONE)],
			'dismissed' => [static fn (Reminder $r) => $r->setState(Reminder::DISMISSED)],
			'snoozed' => [static fn (Reminder $r) => $r->setState(Reminder::SNOOZED)],
			'on to its next occurrence' => [static fn (Reminder $r) => $r->setOccurrence(2)],
			// An edit racing the sweep: the notice would tell the old date until the next round.
			'given another due date' => [static fn (Reminder $r) => $r->setDueDate(new \DateTime('2031-06-30'))],
			'given a due km' => [static fn (Reminder $r) => $r->setDueOdo(150000)],
		];
	}

	/** Sent after the sweep's commit, it may arrive after the change that should have taken it back. */
	#[DataProvider('overReminders')]
	public function testANoticeItsReminderHasLeftIsProcessed(\Closure $leave): void {
		$reminder = self::reminder();
		$leave($reminder);

		$this->expectException(AlreadyProcessedException::class);
		$this->notifier(reminder: $reminder)->prepare($this->notification('due_date', '2031-05-31', null), 'en');
	}

	public function testANoticeWhoseReminderIsGoneIsProcessed(): void {
		$this->expectException(AlreadyProcessedException::class);
		$this->notifier(gone: true)->prepare($this->notification('due_date', '2031-05-31', null), 'en');
	}

	/** Deleted for good since, or its owner erased. */
	public function testANoticeWhoseVehicleIsGoneIsProcessed(): void {
		$this->expectException(AlreadyProcessedException::class);
		$this->notifier(vehicleGone: true)->prepare($this->notification('due_date', '2031-05-31', null), 'en');
	}

	/** The server hands every notice to every notifier; this one prepares its app's alone. */
	public function testAnotherAppsNoticeIsRefused(): void {
		$notifier = $this->notifier();
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('files');

		$this->assertSame('nextfleet', $notifier->getID());
		$this->expectException(UnknownNotificationException::class);
		$notifier->prepare($notification, 'en');
	}

	/** Stored before 0.3.1, it names no occurrence; the reminder's state still decides. */
	public function testANoticeWithoutAnOccurrenceStillReads(): void {
		$reminder = self::reminder();
		$reminder->setOccurrence(3);
		$parsed = null;
		$notification = $this->notification('due_date', '2031-05-31', null, null);
		$notification->method('setParsedSubject')->willReturnCallback(function (string $subject) use (&$parsed, $notification) {
			$parsed = $subject;

			return $notification;
		});

		$this->notifier(reminder: $reminder)->prepare($notification, 'en');

		$this->assertSame('B-XY 123: Oil change is due today', $parsed);
	}

	public function testATractorsLeadNamesItsHours(): void {
		$parsed = null;
		$notification = $this->notification('odo', null, 1500);
		$notification->method('setParsedSubject')->willReturnCallback(function (string $subject) use (&$parsed, $notification) {
			$parsed = $subject;

			return $notification;
		});

		$this->notifier(reminder: self::reminder(null, 1500), unit: 'h')->prepare($notification, 'en');

		$this->assertSame('B-XY 123: Oil change is due at 1500 h', $parsed);
	}

	public function testALeadInMilesNamesTheMiles(): void {
		$parsed = null;
		$notification = $this->notification('odo', null, 10000);
		$notification->method('setParsedSubject')->willReturnCallback(function (string $subject) use (&$parsed, $notification) {
			$parsed = $subject;

			return $notification;
		});

		$this->notifier(reminder: self::reminder(null, 10000), unit: 'mi')->prepare($notification, 'en');

		$this->assertSame('B-XY 123: Oil change is due at 10000 mi', $parsed);
	}

	/** What the notice said when it rang stays, though the plate changed and a name came since. */
	public function testAPlatedNoticeKeepsThePlateItRangWith(): void {
		$parsed = null;
		$notification = $this->notification('due_date', '2031-05-31', null);
		$notification->method('setParsedSubject')->willReturnCallback(function (string $subject) use (&$parsed, $notification) {
			$parsed = $subject;

			return $notification;
		});

		$this->notifier(plate: 'B-NEW 1', displayName: 'Harvester')->prepare($notification, 'en');

		$this->assertSame('B-XY 123: Oil change is due today', $parsed);
	}

	/** @return array<string, array{?string, ?string, ?string, string}> */
	public static function platelessVehicles(): array {
		return [
			'by its display name' => [null, 'Harvester', 'Fendt', 'Harvester'],
			'by its make' => [null, null, 'Fendt', 'Fendt'],
			'by a plate added since' => ['B-NEW 1', 'Harvester', 'Fendt', 'B-NEW 1'],
		];
	}

	/** Rang without a plate, it names the vehicle as the screen does now. */
	#[DataProvider('platelessVehicles')]
	public function testAPlatelessNoticeNamesTheVehicle(?string $plate, ?string $displayName, ?string $make, string $expected): void {
		$parsed = null;
		$notification = $this->notification('due_date', '2031-05-31', null, plate: '');
		$notification->method('setParsedSubject')->willReturnCallback(function (string $subject) use (&$parsed, $notification) {
			$parsed = $subject;

			return $notification;
		});

		$this->notifier(plate: $plate, displayName: $displayName, make: $make)->prepare($notification, 'en');

		$this->assertSame($expected . ': Oil change is due today', $parsed);
	}

	/**
	 * A notification list holds many notices of one vehicle, and Nextcloud prepares each on its
	 * own: the vehicle, who may see it, its reminders and its list are read once for all of them.
	 */
	public function testManyNoticesOfOneVehicleReadItOnce(): void {
		$notifier = $this->notifier();

		foreach (['month_before', 'due_date', 'overdue'] as $point) {
			$notifier->prepare($this->notification($point, '2031-05-31', null), 'en');
		}

		$reads = array_count_values($this->asked);
		ksort($reads);
		$this->assertSame(['access' => 1, 'list' => 1, 'reminders' => 1, 'vehicle' => 1], $reads);
	}

	/** A group's grant reaches each member as a notice of their own, all prepared by one process. */
	public function testOneGrantToManyIsReadOnce(): void {
		$grant = new Access();
		$grant->setRole('viewer');
		$notifier = $this->notifier($grant);

		for ($i = 0; $i < 3; $i++) {
			$notification = $this->notification(GrantNotices::OBJECT, null, null);
			$notification->method('getObjectType')->willReturn(GrantNotices::OBJECT);
			$notification->method('getObjectId')->willReturn('g-1');
			$notification->method('setParsedSubject')->willReturnSelf();
			$notifier->prepare($notification, 'en');
		}

		$this->assertSame(1, array_count_values($this->asked)['grant']);
	}

	public function testAPointThisAppDoesNotSendIsRefused(): void {
		$this->expectException(UnknownNotificationException::class);

		$this->notifier()->prepare($this->notification('someday', null, null), 'en');
	}

	/** @return array<string, array{string, string}> */
	public static function roles(): array {
		return [
			'manager' => ['manager', 'Anna gave you access to B-XY 123 as a manager'],
			'driver' => ['driver', 'Anna gave you access to B-XY 123 as a driver'],
			'viewer' => ['viewer', 'Anna gave you access to B-XY 123 as a viewer'],
		];
	}

	#[DataProvider('roles')]
	public function testAGrantNamesTheOwnerTheVehicleAndTheRole(string $role, string $expected): void {
		$grant = new Access();
		$grant->setRole($role);
		$parsed = null;
		$notification = $this->notification(GrantNotices::OBJECT, null, null);
		$notification->method('getObjectType')->willReturn(GrantNotices::OBJECT);
		$notification->method('getObjectId')->willReturn('g-1');
		$notification->method('setParsedSubject')->willReturnCallback(function (string $subject) use (&$parsed, $notification) {
			$parsed = $subject;

			return $notification;
		});

		$this->notifier($grant)->prepare($notification, 'en');

		$this->assertSame($expected, $parsed);
	}

	/** Revoked while the list was on its way: nothing is left to tell. */
	public function testAGrantThatIsGoneIsProcessed(): void {
		$notification = $this->notification(GrantNotices::OBJECT, null, null);
		$notification->method('getObjectType')->willReturn(GrantNotices::OBJECT);
		$notification->method('getObjectId')->willReturn('g-1');

		$this->expectException(AlreadyProcessedException::class);
		$this->notifier()->prepare($notification, 'en');
	}

	/** A grantee who no longer sees the vehicle - a former member, an erased account - is told nothing. */
	public function testAGrantTheReaderNoLongerSeesIsProcessed(): void {
		$grant = new Access();
		$grant->setRole('viewer');
		$notification = $this->notification(GrantNotices::OBJECT, null, null);
		$notification->method('getObjectType')->willReturn(GrantNotices::OBJECT);
		$notification->method('getObjectId')->willReturn('g-1');

		$this->expectException(AlreadyProcessedException::class);
		$this->notifier($grant, sees: false)->prepare($notification, 'en');
	}

	/** @return array<string, array{int, string}> */
	public static function shares(): array {
		return [
			'80 %' => [80, 'B-XY 123: 80 % of the budget for 2031 is used'],
			'100 %' => [100, 'B-XY 123: The budget for 2031 is used up'],
		];
	}

	#[DataProvider('shares')]
	public function testABudgetsWarningNamesTheShareAndTheYear(int $share, string $expected): void {
		$parsed = null;
		$notification = $this->budgetNotice($share);
		$notification->method('setParsedSubject')->willReturnCallback(function (string $subject) use (&$parsed, $notification) {
			$parsed = $subject;

			return $notification;
		});

		$this->notifier(budget: self::budget($share))->prepare($notification, 'en');

		$this->assertSame($expected, $parsed);
	}

	/** @return array<string, array{\Closure(Budget): void}> */
	public static function budgetsMovedOn(): array {
		return [
			'raised past the share' => [static fn (Budget $budget) => $budget->setWarned(0)],
			'deleted' => [static fn (Budget $budget) => $budget->setDeletedAt(1)],
			'on another vehicle' => [static fn (Budget $budget) => $budget->setVehicleId(99)],
		];
	}

	/** @param \Closure(Budget): void $move */
	#[DataProvider('budgetsMovedOn')]
	public function testABudgetsWarningNoLongerTrueIsProcessed(\Closure $move): void {
		$budget = self::budget(80);
		$move($budget);

		$this->expectException(AlreadyProcessedException::class);
		$this->notifier(budget: $budget)->prepare($this->budgetNotice(80), 'en');
	}

	/** A manager made a driver no longer sees what the car costs. */
	public function testABudgetsWarningToAReaderWithoutCostsIsProcessed(): void {
		$this->expectException(AlreadyProcessedException::class);
		$this->notifier(sees: false, budget: self::budget(80))->prepare($this->budgetNotice(80), 'en');
	}

	public function testABudgetsWarningWhoseBudgetIsGoneIsProcessed(): void {
		$this->expectException(AlreadyProcessedException::class);
		$this->notifier()->prepare($this->budgetNotice(80), 'en');
	}

	/** @return array<string, array{?string}> */
	public static function cancellers(): array {
		return [
			'as sent now' => [null],
			// Stored before 0.3.0: the uid stays in the store, the words no longer read it.
			'naming who cancelled' => ['dave'],
			'naming a gone account' => ['gone'],
		];
	}

	/**
	 * Which booking, by the start as the booker planned it, at its own offset rather than the
	 * server's - and never who cancelled.
	 */
	#[DataProvider('cancellers')]
	public function testACancelSaysWhichBookingAndNamesNobody(?string $by): void {
		$booking = new Booking();
		$booking->setState(Booking::CANCELLED);
		$booking->setStartsAt(2093238000);
		$booking->setStartsAtOff(120);
		$parsed = null;
		$notification = $this->cancelNotice($by);
		$notification->method('setParsedSubject')->willReturnCallback(function (string $subject) use (&$parsed, $notification) {
			$parsed = $subject;

			return $notification;
		});

		$this->notifier(null, $booking)->prepare($notification, 'en');

		$this->assertSame('Your booking of B-XY 123 on 1 May 2036 at 09:00 was cancelled', $parsed);
	}

	/** Brought back, or gone: the cancel is no longer news. */
	public function testABookingNoLongerCancelledIsProcessed(): void {
		$booking = new Booking();
		$booking->setState(Booking::BOOKED);

		$this->expectException(AlreadyProcessedException::class);
		$this->notifier(null, $booking)->prepare($this->cancelNotice(), 'en');
	}

	public function testABookingThatIsGoneIsProcessed(): void {
		$this->expectException(AlreadyProcessedException::class);
		$this->notifier()->prepare($this->cancelNotice(), 'en');
	}

	/** A kept notice would tell a former driver the vehicle's plate as it changes. */
	public function testACancelTheBookerNoLongerSeesIsProcessed(): void {
		$booking = new Booking();
		$booking->setState(Booking::CANCELLED);

		$this->expectException(AlreadyProcessedException::class);
		$this->notifier(null, $booking, sees: false)->prepare($this->cancelNotice(), 'en');
	}

	/** @return array<string, array{string, array<string, int|null>, string}> */
	public static function bookingEvents(): array {
		$span = ['starts_at' => 2093238000, 'starts_at_off' => 120, 'ends_at' => 2093248800, 'ends_at_off' => 120];

		return [
			'booked' => ['booked', $span, 'Dave booked B-XY 123 from 1 May 2036, 09:00 to 1 May 2036, 12:00'],
			'taken now' => ['taken', $span, 'Dave took B-XY 123 until 1 May 2036, 12:00'],
			'changed' => ['changed', $span, 'The booking of B-XY 123 by Dave now runs from 1 May 2036, 09:00 to 1 May 2036, 12:00'],
			'cancelled' => ['cancelled', $span, 'The booking of B-XY 123 by Dave from 1 May 2036, 09:00 was cancelled'],
			'returned' => ['returned', ['odo' => 12345, 'level' => 40], 'Dave returned B-XY 123 at 12345 km, tank or battery at 40%'],
			'returned, no level' => ['returned', ['odo' => 12345, 'level' => null], 'Dave returned B-XY 123 at 12345 km'],
		];
	}

	/**
	 * The booker by name as they are called now, the span as it was sent, each at its own offset.
	 *
	 * @param array<string, int|null> $p
	 */
	#[DataProvider('bookingEvents')]
	public function testABookingEventReadsAsASentence(string $event, array $p, string $expected): void {
		$booking = new Booking();
		$booking->setUserId('dave');
		$booking->setState(Booking::BOOKED);
		$parsed = null;
		$notification = $this->eventNotice($event, $p);
		$notification->method('setParsedSubject')->willReturnCallback(function (string $subject) use (&$parsed, $notification) {
			$parsed = $subject;

			return $notification;
		});

		$this->notifier(null, $booking)->prepare($notification, 'en');

		$this->assertSame($expected, $parsed);
	}

	public function testAReturnInHoursNamesTheHours(): void {
		$booking = new Booking();
		$booking->setUserId('erased-x');
		$parsed = null;
		$notification = $this->eventNotice('returned', ['odo' => 812, 'level' => null]);
		$notification->method('setParsedSubject')->willReturnCallback(function (string $subject) use (&$parsed, $notification) {
			$parsed = $subject;

			return $notification;
		});

		$this->notifier(null, $booking, unit: 'h')->prepare($notification, 'en');

		// An erased booker's pseudonym has no account, and reads as itself.
		$this->assertSame('erased-x returned B-XY 123 at 812 h', $parsed);
	}

	/** @return array<string, array{array<string, int|null>, string}> */
	public static function returnsInMiles(): array {
		return [
			'with a level' => [['odo' => 52140, 'level' => 75], 'Dave returned B-XY 123 at 52140 mi, tank or battery at 75%'],
			'without' => [['odo' => 52140, 'level' => null], 'Dave returned B-XY 123 at 52140 mi'],
		];
	}

	/**
	 * @param array<string, int|null> $p
	 */
	#[DataProvider('returnsInMiles')]
	public function testAReturnInMilesNamesTheMiles(array $p, string $expected): void {
		$booking = new Booking();
		$booking->setUserId('dave');
		$parsed = null;
		$notification = $this->eventNotice('returned', $p);
		$notification->method('setParsedSubject')->willReturnCallback(function (string $subject) use (&$parsed, $notification) {
			$parsed = $subject;

			return $notification;
		});

		$this->notifier(null, $booking, unit: 'mi')->prepare($notification, 'en');

		$this->assertSame($expected, $parsed);
	}

	/** @return array<string, array{array<string, int|string|null>, string}> */
	public static function returnsAfterAUnitChange(): array {
		return [
			'sent with its unit' => [['odo' => 52140, 'level' => null, 'odo_unit' => 'km'], 'Dave returned B-XY 123 at 52140 km'],
			'sent before notices named it' => [['odo' => 52140, 'level' => null], 'Dave returned B-XY 123 at 52140 mi'],
		];
	}

	/**
	 * A conversion since changes the booking's counter, not the notice: it reads in the unit it
	 * was sent in.
	 *
	 * @param array<string, int|string|null> $p
	 */
	#[DataProvider('returnsAfterAUnitChange')]
	public function testAReturnReadsInTheUnitItWasSentIn(array $p, string $expected): void {
		$booking = new Booking();
		$booking->setUserId('dave');
		$parsed = null;
		$notification = $this->eventNotice('returned', $p);
		$notification->method('setParsedSubject')->willReturnCallback(function (string $subject) use (&$parsed, $notification) {
			$parsed = $subject;

			return $notification;
		});

		$this->notifier(null, $booking, unit: 'mi')->prepare($notification, 'en');

		$this->assertSame($expected, $parsed);
	}

	public function testABookingEventTheReaderNoLongerSeesIsProcessed(): void {
		$booking = new Booking();
		$booking->setUserId('dave');

		$this->expectException(AlreadyProcessedException::class);
		$this->notifier(null, $booking, sees: false)->prepare($this->eventNotice('booked', []), 'en');
	}

	public function testABookingEventWhoseBookingIsGoneIsProcessed(): void {
		$this->expectException(AlreadyProcessedException::class);
		$this->notifier()->prepare($this->eventNotice('booked', []), 'en');
	}

	public function testABookingEventThisAppDoesNotSendIsRefused(): void {
		$booking = new Booking();
		$booking->setUserId('dave');

		$this->expectException(UnknownNotificationException::class);
		$this->notifier(null, $booking)->prepare($this->eventNotice('crashed', []), 'en');
	}

	/** @return array<string, array{?string, ?string}> */
	public static function questions(): array {
		return [
			'a short one' => ['Could you take the van?', 'Could you take the van?'],
			'a long one' => [str_repeat('ä', 250), str_repeat('ä', 199) . '…'],
			'none' => [null, null],
		];
	}

	/** The question rides along for the booker to read, shortened to a notice's length. */
	#[DataProvider('questions')]
	public function testAQuestionRidesInTheBookersNotice(?string $comment, ?string $expected): void {
		$booking = new Booking();
		$booking->setUserId('erin');
		$booking->setState(Booking::BOOKED);
		$booking->setApproval(Booking::ASKED);
		$booking->setApprovalBy('anna');
		$booking->setApprovalComment($comment);
		[$subject, $message] = [null, null];
		$notification = $this->approvalNotice(Booking::ASKED);
		$notification->method('setParsedSubject')->willReturnCallback(function (string $parsed) use (&$subject, $notification) {
			$subject = $parsed;

			return $notification;
		});
		$notification->method('setParsedMessage')->willReturnCallback(function (string $parsed) use (&$message, $notification) {
			$message = $parsed;

			return $notification;
		});

		$this->notifier(null, $booking)->prepare($notification, 'en');

		$this->assertSame('Anna has a question about your booking of B-XY 123 from 1 May 2036, 09:00', $subject);
		$this->assertSame($expected, $message);
	}

	/**
	 * A booking made for Erin names who made it and the span as it stands, and holds the button
	 * that confirms it (docs/architecture.md#booking-for-a-driver).
	 */
	public function testABookingMadeForTheReaderAsksThemToConfirm(): void {
		$subject = null;
		$labels = [];
		$notification = $this->madeForNotice(BookingNotices::BOOKED_FOR);
		$notification->method('setParsedSubject')->willReturnCallback(function (string $parsed) use (&$subject, $notification) {
			$subject = $parsed;

			return $notification;
		});
		$action = $this->createMock(IAction::class);
		foreach (['setLabel', 'setPrimary'] as $setter) {
			$action->method($setter)->willReturnSelf();
		}
		$action->method('setParsedLabel')->willReturnCallback(function (string $label) use (&$labels, $action) {
			$labels[] = $label;

			return $action;
		});
		$action->method('setLink')->willReturnCallback(function (string $link, string $type) use (&$labels, $action) {
			$labels[] = $type;

			return $action;
		});
		$notification->method('createAction')->willReturn($action);
		$notification->expects($this->once())->method('addParsedAction')->with($action);

		$this->notifier(null, $this->madeFor())->prepare($notification, 'en');

		$this->assertSame('Anna booked B-XY 123 for you from 1 May 2036, 09:00 to 1 May 2036, 12:00', $subject);
		$this->assertSame(['Seen', 'POST'], $labels);
	}

	/** @return array<string, array{\Closure(Booking): void}> */
	public static function settled(): array {
		return [
			'confirmed' => [static fn (Booking $booking) => $booking->setSeenAt(2093000000)],
			'cancelled' => [static fn (Booking $booking) => $booking->setState(Booking::CANCELLED)],
		];
	}

	/**
	 * Confirmed or cancelled, there is nothing left to confirm.
	 *
	 * @param \Closure(Booking): void $settle
	 */
	#[DataProvider('settled')]
	public function testABookingMadeForTheReaderAndSettledIsProcessed(\Closure $settle): void {
		$booking = $this->madeFor();
		$settle($booking);

		$this->expectException(AlreadyProcessedException::class);
		$this->notifier(null, $booking)->prepare($this->madeForNotice(BookingNotices::BOOKED_FOR), 'en');
	}

	/** Its maker hears of the booker's cancel while it stays cancelled. */
	public function testTheMakerHearsWhoCancelled(): void {
		$booking = $this->madeFor();
		$booking->setUserId('dave');
		$booking->setState(Booking::CANCELLED);
		$subject = null;
		$notification = $this->madeForNotice(BookingNotices::CANCELLED_BY_BOOKER);
		$notification->method('setParsedSubject')->willReturnCallback(function (string $parsed) use (&$subject, $notification) {
			$subject = $parsed;

			return $notification;
		});

		$this->notifier(null, $booking)->prepare($notification, 'en');

		$this->assertSame('Dave cancelled the booking of B-XY 123 from 1 May 2036, 09:00 that you made for them', $subject);
	}

	/** Anna's booking for Erin, ahead, at the span the notices print. */
	private function madeFor(): Booking {
		$booking = new Booking();
		$booking->setUserId('erin');
		$booking->setCreatedBy('anna');
		$booking->setState(Booking::BOOKED);
		$booking->setStartsAt(2093238000);
		$booking->setStartsAtOff(120);
		$booking->setEndsAt(2093248800);
		$booking->setEndsAtOff(120);

		return $booking;
	}

	/** @return INotification&\PHPUnit\Framework\MockObject\MockObject */
	private function madeForNotice(string $subject): INotification {
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('nextfleet');
		$notification->method('getUser')->willReturn('erin');
		$notification->method('getObjectType')->willReturn(BookingNotices::MADE_FOR);
		$notification->method('getObjectId')->willReturn('b-1');
		$notification->method('getSubject')->willReturn($subject);
		$notification->method('getSubjectParameters')->willReturn(['vehicle' => 'v-1', 'starts_at' => 2093238000, 'starts_at_off' => 120, 'ends_at' => 2093248800, 'ends_at_off' => 120]);
		$notification->method('setIcon')->willReturnSelf();

		return $notification;
	}

	/** The upgrade kept an account named like an erased driver; the admin is told which to look at. */
	public function testALookalikeNoticeNamesTheAccount(): void {
		$parsed = null;
		$notification = $this->lookalikeNotice('erased-l1v3xl1v3xl1v3xl1v3x');
		$notification->method('setParsedSubject')->willReturnCallback(function (string $subject) use (&$parsed, $notification) {
			$parsed = $subject;

			return $notification;
		});

		$this->notifier()->prepare($notification, 'en');

		$this->assertSame('The account erased-l1v3xl1v3xl1v3xl1v3x is named like an erased driver. If it was made to take their rows, delete it, which erases them; otherwise nothing is wrong.', $parsed);
	}

	/** Deleted since: there is nothing left to look at. */
	public function testALookalikeNoticeForAGoneAccountIsProcessed(): void {
		$this->expectException(AlreadyProcessedException::class);

		$this->notifier()->prepare($this->lookalikeNotice('erased-g0n3xg0n3xg0n3xg0n3x'), 'en');
	}

	/** @return INotification&\PHPUnit\Framework\MockObject\MockObject */
	private function lookalikeNotice(string $account): INotification {
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('nextfleet');
		$notification->method('getUser')->willReturn('admin');
		$notification->method('getObjectType')->willReturn(LookalikeNotices::OBJECT);
		$notification->method('getObjectId')->willReturn($account);
		$notification->method('getSubjectParameters')->willReturn(['account' => $account]);
		$notification->method('setIcon')->willReturnSelf();

		return $notification;
	}

	/** @return INotification&\PHPUnit\Framework\MockObject\MockObject */
	private function budgetNotice(int $share): INotification {
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('nextfleet');
		$notification->method('getUser')->willReturn('anna');
		$notification->method('getObjectType')->willReturn(BudgetWarnings::OBJECT);
		$notification->method('getObjectId')->willReturn('12');
		$notification->method('getSubject')->willReturn(BudgetWarnings::OBJECT);
		$notification->method('getSubjectParameters')->willReturn(['vehicle' => 'v-1', 'plate' => 'B-XY 123', 'year' => 2031, 'share' => $share]);
		$notification->method('setIcon')->willReturnSelf();

		return $notification;
	}

	/** The budget of vehicle 5 for 2031, its warning told up to that share. */
	private static function budget(int $warned): Budget {
		$budget = new Budget();
		$budget->setId(12);
		$budget->setVehicleId(5);
		$budget->setYear(2031);
		$budget->setWarned($warned);

		return $budget;
	}

	/** @return array<string, array{string, ?string, string}> */
	public static function statuses(): array {
		return [
			'defective' => [Outage::DEFECTIVE, null, 'Your booking of B-XY 123 from 1 May 2036, 09:00: the vehicle is defective'],
			'in the workshop' => [Outage::WORKSHOP, null, 'Your booking of B-XY 123 from 1 May 2036, 09:00: the vehicle is in the workshop'],
			'with a day' => [Outage::WORKSHOP, '2036-05-03', 'Your booking of B-XY 123 from 1 May 2036, 09:00: the vehicle is in the workshop, expected back on 3 May 2036'],
		];
	}

	#[DataProvider('statuses')]
	public function testAStatusNoticeNamesTheBookingAndTheStatus(string $status, ?string $back, string $expected): void {
		$parsed = null;
		$notification = $this->statusNotice();
		$notification->method('setParsedSubject')->willReturnCallback(function (string $subject) use (&$parsed, $notification) {
			$parsed = $subject;

			return $notification;
		});

		$this->notifier(null, self::booked(), outage: self::outage($status, $back))->prepare($notification, 'en');

		$this->assertSame($expected, $parsed);
	}

	/** @return array<string, array{?Booking, ?Outage, bool}> */
	public static function statusesNoLongerNews(): array {
		$taken = self::booked();
		$taken->setState(Booking::OUT);
		$other = self::outage(Outage::DEFECTIVE);
		$other->setTold([9]);

		return [
			'the vehicle is ready' => [self::booked(), null, true],
			'the car is taken' => [$taken, self::outage(Outage::DEFECTIVE), true],
			'the booking is gone' => [null, self::outage(Outage::DEFECTIVE), true],
			'the reader lost the vehicle' => [self::booked(), self::outage(Outage::DEFECTIVE), false],
			'it told of an earlier outage' => [self::booked(), $other, true],
		];
	}

	#[DataProvider('statusesNoLongerNews')]
	public function testAStatusNoticeNoLongerTrueIsProcessed(?Booking $booking, ?Outage $outage, bool $sees): void {
		$this->expectException(AlreadyProcessedException::class);
		$this->notifier(null, $booking, sees: $sees, outage: $outage)->prepare($this->statusNotice(), 'en');
	}

	private static function booked(): Booking {
		$booking = new Booking();
		$booking->setId(8);
		$booking->setUserId('erin');
		$booking->setState(Booking::BOOKED);
		$booking->setStartsAt(2093238000);
		$booking->setEndsAt(2093238000 + 3600);
		$booking->setStartsAtOff(120);

		return $booking;
	}

	private static function outage(string $status, ?string $back = null): Outage {
		$outage = new Outage();
		$outage->setStatus($status);
		$outage->setExpectedBack($back);
		$outage->setTold([8]);

		return $outage;
	}

	/** @return INotification&\PHPUnit\Framework\MockObject\MockObject */
	private function statusNotice(): INotification {
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('nextfleet');
		$notification->method('getUser')->willReturn('erin');
		$notification->method('getObjectType')->willReturn(OutageNotices::OBJECT);
		$notification->method('getObjectId')->willReturn('v-1');
		$notification->method('getSubjectParameters')->willReturn(['vehicle' => 'v-1', 'booking' => 'b-1', 'starts_at' => 2093238000]);
		$notification->method('setIcon')->willReturnSelf();

		return $notification;
	}

	/** @return INotification&\PHPUnit\Framework\MockObject\MockObject */
	private function cancelNotice(?string $by = null): INotification {
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('nextfleet');
		$notification->method('getUser')->willReturn('erin');
		$notification->method('getObjectType')->willReturn(BookingNotices::OBJECT);
		$notification->method('getObjectId')->willReturn('b-1');
		$notification->method('getSubjectParameters')->willReturn(['vehicle' => 'v-1'] + ($by === null ? [] : ['by' => $by]));
		$notification->method('setIcon')->willReturnSelf();

		return $notification;
	}

	/**
	 * @param array<string, int|string|null> $p
	 * @return INotification&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function eventNotice(string $event, array $p): INotification {
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('nextfleet');
		$notification->method('getUser')->willReturn('erin');
		$notification->method('getObjectType')->willReturn(BookingNotices::EVENT);
		$notification->method('getObjectId')->willReturn('b-1');
		$notification->method('getSubject')->willReturn($event);
		$notification->method('getSubjectParameters')->willReturn(['vehicle' => 'v-1'] + $p);
		$notification->method('setIcon')->willReturnSelf();

		return $notification;
	}

	/** @return INotification&\PHPUnit\Framework\MockObject\MockObject */
	private function approvalNotice(string $subject): INotification {
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('nextfleet');
		$notification->method('getUser')->willReturn('erin');
		$notification->method('getObjectType')->willReturn(BookingNotices::APPROVAL);
		$notification->method('getObjectId')->willReturn('b-1');
		$notification->method('getSubject')->willReturn($subject);
		$notification->method('getSubjectParameters')->willReturn(['vehicle' => 'v-1', 'starts_at' => 2093238000, 'starts_at_off' => 120, 'ends_at' => 2093248800, 'ends_at_off' => 120]);
		$notification->method('setIcon')->willReturnSelf();

		return $notification;
	}

	/** The reminder a notice of the first occurrence was sent for, still open and where it rang. */
	private static function reminder(?string $dueDate = '2031-05-31', ?int $dueOdo = null): Reminder {
		$reminder = new Reminder();
		$reminder->setId(7);
		$reminder->setState(Reminder::DUE);
		$reminder->setOccurrence(1);
		$reminder->setDueDate($dueDate === null ? null : new \DateTime($dueDate));
		$reminder->setDueOdo($dueOdo);

		return $reminder;
	}

	private function notifier(?Access $grant = null, ?Booking $booking = null, bool $sees = true, bool $listed = true, ?Reminder $reminder = null, bool $gone = false, bool $vehicleGone = false, string $unit = 'km', ?string $plate = 'B-XY 123', ?string $displayName = null, ?string $make = null, ?Budget $budget = null, ?Outage $outage = null): Notifier {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, array $parameters = []): string => vsprintf($text, $parameters));
		$l->method('l')->willReturnCallback(static fn (string $type, \DateTime $day): string => $day->format(match ($type) {
			'time' => 'H:i',
			'datetime' => 'j F Y, H:i',
			default => 'j F Y',
		}));
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn($l);
		$vehicle = new Vehicle();
		$vehicle->setPlate($plate);
		$vehicle->setDisplayName($displayName);
		$vehicle->setManufacturer($make);
		$vehicle->setId(5);
		$vehicle->setUserId('anna');
		$vehicle->setOdoUnit($unit);
		$vehicles = $this->createMock(VehicleMapper::class);
		$vehicles->method('findByUuid')->willReturnCallback(function () use ($vehicle, $vehicleGone): Vehicle {
			$this->asked[] = 'vehicle';

			return $vehicleGone ? throw new DoesNotExistException('gone') : $vehicle;
		});
		$grants = $this->createMock(AccessMapper::class);
		$grants->method('findOnVehicle')->willReturnCallback(function () use ($grant): Access {
			$this->asked[] = 'grant';

			return $grant ?? throw new DoesNotExistException('gone');
		});
		$users = $this->createMock(IUserManager::class);
		$users->method('getDisplayName')->willReturnMap([['anna', 'Anna'], ['dave', 'Dave']]);
		$users->method('userExists')->willReturnCallback(static fn (string $uid): bool => $uid !== 'erased-g0n3xg0n3xg0n3xg0n3x');
		$bookings = $this->createMock(BookingMapper::class);
		if ($booking === null) {
			$bookings->method('findOnVehicle')->willThrowException(new DoesNotExistException('gone'));
		} else {
			$bookings->method('findOnVehicle')->willReturn($booking);
			$bookings->method('findSpanning')->willReturn([$booking]);
		}

		$access = $this->createMock(VehicleAccess::class);
		$access->method('may')->willReturnCallback(function () use ($sees): bool {
			$this->asked[] = 'access';

			return $sees;
		});
		$recipient = new ReminderRecipient();
		$recipient->setUserId($listed ? 'alice' : 'anna');
		$recipients = $this->createMock(ReminderRecipientMapper::class);
		$recipients->method('findByVehicle')->willReturnCallback(function () use ($recipient): array {
			$this->asked[] = 'list';

			return [$recipient];
		});

		$reminder ??= self::reminder();
		$reminders = $this->createMock(ReminderMapper::class);
		$reminders->method('findByVehicle')->willReturnCallback(function () use ($gone, $reminder): array {
			$this->asked[] = 'reminders';

			return $gone ? [] : [$reminder];
		});

		$budgets = $this->createMock(BudgetMapper::class);
		$budgets->method('findAnyById')->willReturnCallback(static fn (): Budget => $budget ?? throw new DoesNotExistException('gone'));

		$clock = $this->createMock(ITimeFactory::class);
		$clock->method('getTime')->willReturn(2093238000 - 86400);
		$zones = $this->createMock(UserZone::class);
		$zones->method('of')->willReturn(new \DateTimeZone('UTC'));
		$outages = $this->createMock(OutageMapper::class);
		$outages->method('findOpenAmong')->willReturn($outage === null ? [] : [5 => $outage]);

		return new Notifier(new Catalogues($factory, $this->createMock(IConfig::class)), $this->createMock(IURLGenerator::class), $vehicles, $access, $grants, $users, $bookings, $recipients, $reminders, $budgets, $outages, $clock, $zones);
	}

	/** @return INotification&\PHPUnit\Framework\MockObject\MockObject */
	private function notification(string $point, ?string $dueDate, ?int $dueOdo, ?int $occurrence = 1, string $plate = 'B-XY 123'): INotification {
		$notification = $this->createMock(INotification::class);
		$notification->method('getApp')->willReturn('nextfleet');
		$notification->method('getUser')->willReturn('alice');
		$notification->method('getObjectId')->willReturn('7');
		$notification->method('getSubject')->willReturn($point);
		$notification->method('getSubjectParameters')->willReturn([
			'vehicle' => 'v-1', 'plate' => $plate, 'template_key' => 'oil_change', 'title' => null,
			'due_date' => $dueDate, 'due_odo' => $dueOdo,
		] + ($occurrence === null ? [] : ['occurrence' => $occurrence]));
		$notification->method('setIcon')->willReturnSelf();

		return $notification;
	}
}
