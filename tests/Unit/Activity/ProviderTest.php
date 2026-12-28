<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Activity;

use OCA\NextFleet\Activity\Provider;
use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\Db\BaseEntity;
use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\Energy;
use OCA\NextFleet\Db\EnergyMapper;
use OCA\NextFleet\Db\Expense;
use OCA\NextFleet\Db\ExpenseMapper;
use OCA\NextFleet\Db\Maintenance;
use OCA\NextFleet\Db\MaintenanceMapper;
use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Db\OdoReadingMapper;
use OCA\NextFleet\Db\Outage;
use OCA\NextFleet\Db\OutageMapper;
use OCA\NextFleet\Db\Reminder;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\TripMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Support\Catalogues;
use OCA\NextFleet\Tests\Stub\Untranslated;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\Activity\IManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each Activity Row reads as a sentence while its reader may see what it tells, and is skipped
 * once they may not (CONTEXT.md, Activity Row).
 */
class ProviderTest extends TestCase {
	/** 2030-01-01 10:00 UTC. */
	private const AT = 1_893_492_000;
	private const SPAN = ['booking' => 'b-1', 'starts_at' => self::AT, 'starts_at_off' => 0, 'ends_at' => self::AT + 4 * 3600, 'ends_at_off' => 0];

	/** @var array<string, mixed> what parse() gave the event, by setter */
	private array $set = [];
	/** What each reader may do on the vehicle when the process began, as Nextcloud's group cache keeps it. */
	private const MAY = [
		'anna' => [VehicleAccess::VIEW, VehicleAccess::LOG, VehicleAccess::EDIT, VehicleAccess::DELETE, VehicleAccess::OWN, VehicleAccess::COSTS],
		'ben' => [VehicleAccess::VIEW, VehicleAccess::LOG],
		'carl' => [VehicleAccess::VIEW],
	];

	/** @var array<string, list<string>> what each reader may do on the vehicle now */
	private array $may = self::MAY;
	private ?Vehicle $vehicle;
	private ?Booking $booking;
	/** @var array<string, BaseEntity> the live rows of each kind, by uuid */
	private array $rows = [];
	private ?Reminder $reminder = null;
	/** The clock the provider reads. */
	private int $now = self::AT;
	/** Whether the Activity app asks for a PNG icon, as its mail does. */
	private bool $png = false;
	/** How often the provider asked where an image is. */
	private int $images = 0;
	/** @var array<string, int> how often the provider asked each source */
	private array $lookups = ['vehicle' => 0, 'may' => 0, 'groups' => 0, 'booking' => 0];
	/** The vehicle the next row is about. */
	private int $objectId = 5;
	/** One provider per test, as the server keeps one per process. */
	private ?Provider $provider = null;

	protected function setUp(): void {
		$this->vehicle = new Vehicle();
		$this->vehicle->setId(5);
		$this->vehicle->setUuid('v-uuid');
		$this->vehicle->setUserId('anna');
		$this->vehicle->setPlate('B-XY 123');
		$this->booking = new Booking();
		$this->booking->setUserId('ben');
		$this->booking->setCreatedBy('ben');
		$this->booking->setUuid('b-1');
	}

	public function testABookingNamesWhoBookedWhichVehicleWhen(): void {
		$this->parse(Publisher::BOOKED, self::SPAN, author: 'ben', reader: 'anna');

		$this->assertSame('Ben booked B-XY 123 from 2030-01-01 10:00 to 2030-01-01 14:00', $this->set['setParsedSubject']);
		[$rich, $parameters] = $this->set['setRichSubject'];
		$this->assertSame('{actor} booked {vehicle} from 2030-01-01 10:00 to 2030-01-01 14:00', $rich);
		$this->assertSame(['type' => 'user', 'id' => 'ben', 'name' => 'Ben'], $parameters['actor']);
		$this->assertSame(['type' => 'highlight', 'id' => 'v-uuid', 'name' => 'B-XY 123', 'link' => 'https://cloud/apps/nextfleet/?vehicle=v-uuid'], $parameters['vehicle']);
		$this->assertSame('https://cloud/apps/nextfleet/?vehicle=v-uuid', $this->set['setLink']);
		$this->assertSame('https://cloud/apps/nextfleet/img/app-dark.svg', $this->set['setIcon']);
	}

	/** A mail is read from the Activity app's queue, which keeps no author: the row names them. */
	public function testAMailNamesWhoDidIt(): void {
		$this->parse(Publisher::BOOKED, self::SPAN + ['actor' => 'anna'], author: '', reader: 'carl');

		$this->assertSame('Anna booked B-XY 123 for Ben from 2030-01-01 10:00 to 2030-01-01 14:00', $this->set['setParsedSubject']);
		$this->assertSame(['type' => 'user', 'id' => 'anna', 'name' => 'Anna'], $this->set['setRichSubject'][1]['actor']);
	}

	public function testABookingMadeForAnotherNamesTheBooker(): void {
		$this->parse(Publisher::BOOKED, self::SPAN, author: 'anna', reader: 'carl');

		$this->assertSame('Anna booked B-XY 123 for Ben from 2030-01-01 10:00 to 2030-01-01 14:00', $this->set['setParsedSubject']);
	}

	/** The span stored with the row, not the booking's now: a later move has a row of its own. */
	public function testAMoveReadsFromWhereToWhere(): void {
		$moved = ['from_starts_at' => self::AT - 86400, 'from_starts_at_off' => 60, 'from_ends_at' => self::AT - 86400 + 3600, 'from_ends_at_off' => 60] + self::SPAN;

		$this->parse(Publisher::MOVED, $moved, author: 'ben', reader: 'anna');

		$this->assertSame('Ben moved their booking of B-XY 123 from 2029-12-31 11:00 – 2029-12-31 12:00 to 2030-01-01 10:00 – 2030-01-01 14:00', $this->set['setParsedSubject']);

		$this->parse(Publisher::MOVED, $moved, author: 'anna', reader: 'carl');

		$this->assertSame('Anna moved the booking of B-XY 123 by Ben from 2029-12-31 11:00 – 2029-12-31 12:00 to 2030-01-01 10:00 – 2030-01-01 14:00', $this->set['setParsedSubject']);
	}

	/** A request is no booking until it is answered. */
	public function testARequest(): void {
		$this->parse(Publisher::REQUESTED, self::SPAN, author: 'ben', reader: 'anna');

		$this->assertSame('Ben asked to book B-XY 123 from 2030-01-01 10:00 to 2030-01-01 14:00', $this->set['setParsedSubject']);
	}

	public function testTheBookerCancelsTheirOwnBooking(): void {
		$this->parse(Publisher::CANCELLED, self::SPAN, author: 'ben', reader: 'anna');

		$this->assertSame('Ben cancelled their booking of B-XY 123 from 2030-01-01 10:00', $this->set['setParsedSubject']);
	}

	/** @return array<string, array{string, array<string, mixed>, string}> */
	public static function bookingEvents(): array {
		return [
			'cancelled' => [Publisher::CANCELLED, self::SPAN, 'Anna cancelled the booking of B-XY 123 by Ben from 2030-01-01 10:00'],
			'approved' => [Publisher::APPROVED, self::SPAN, 'Anna approved the booking of B-XY 123 by Ben from 2030-01-01 10:00'],
			'asked back' => [Publisher::ASKED, self::SPAN, 'Anna asked Ben about the booking of B-XY 123 from 2030-01-01 10:00'],
			'declined' => [Publisher::DECLINED, self::SPAN, 'Anna declined the booking of B-XY 123 by Ben from 2030-01-01 10:00'],
			'handed over' => [Publisher::TAKEN, self::SPAN, 'Anna handed B-XY 123 over to Ben'],
			'taken back' => [Publisher::RETURNED, self::SPAN, 'Anna took B-XY 123 back from Ben'],
		];
	}

	/** The booker's own handover names them once. */
	public function testTheBookerTakesAndReturnsTheCar(): void {
		$this->parse(Publisher::TAKEN, self::SPAN, author: 'ben', reader: 'anna');
		$this->assertSame('Ben took B-XY 123', $this->set['setParsedSubject']);

		$this->parse(Publisher::RETURNED, self::SPAN, author: 'ben', reader: 'anna');
		$this->assertSame('Ben returned B-XY 123', $this->set['setParsedSubject']);
	}

	/** @param array<string, mixed> $parameters */
	#[DataProvider('bookingEvents')]
	public function testEachBookingEventReadsAsASentence(string $subject, array $parameters, string $expected): void {
		$this->parse($subject, $parameters, author: 'anna', reader: 'carl');

		$this->assertSame($expected, $this->set['setParsedSubject']);
	}

	/** Nobody did it: the row names the booker only. */
	public function testAChangeOfTheSystemNamesNobodyWhoDidIt(): void {
		$this->parse(Publisher::UNANSWERED, self::SPAN, author: '', reader: 'anna');
		$this->assertSame('The booking of B-XY 123 by Ben from 2030-01-01 10:00 was declined, as nobody answered it before its end', $this->set['setParsedSubject']);

		$this->parse(Publisher::LAPSED, self::SPAN, author: 'anna', reader: 'carl');
		$this->assertSame('The booking of B-XY 123 by Ben from 2030-01-01 10:00 was cancelled, as Ben could no longer book this vehicle', $this->set['setParsedSubject']);
	}

	/** Take It Now is a booking until the car is out: a check-out can still be refused. */
	public function testATakeItNowNotYetTakenReadsAsABooking(): void {
		$this->parse(Publisher::TAKEN_NOW, self::SPAN, author: 'ben', reader: 'anna');

		$this->assertSame('Ben booked B-XY 123 from 2030-01-01 10:00 to 2030-01-01 14:00', $this->set['setParsedSubject']);
	}

	public function testATakeItNowTakenReadsAsTaken(): void {
		$this->booking?->setCreatedAt(self::AT);
		$this->booking?->setStartsAt(self::AT);
		$this->booking?->setOutAt(self::AT + 60);
		$this->booking?->setOutBy('ben');

		$this->parse(Publisher::TAKEN_NOW, self::SPAN, author: 'ben', reader: 'anna');

		$this->assertSame('Ben took B-XY 123 now, until 2030-01-01 14:00', $this->set['setParsedSubject']);
	}

	/** Another's handover, and the booker's own take later on, are rows of their own. */
	public function testATakeItNowTakenOtherwiseStillReadsAsABooking(): void {
		$this->booking?->setCreatedAt(self::AT);
		$this->booking?->setOutAt(self::AT + 60);
		$this->booking?->setOutBy('anna');
		$this->parse(Publisher::TAKEN_NOW, self::SPAN, author: 'ben', reader: 'carl');
		$this->assertSame('Ben booked B-XY 123 from 2030-01-01 10:00 to 2030-01-01 14:00', $this->set['setParsedSubject']);

		$this->booking?->setOutAt(self::AT + 301);
		$this->booking?->setOutBy('ben');
		$this->parse(Publisher::TAKEN_NOW, self::SPAN, author: 'ben', reader: 'carl');
		$this->assertSame('Ben booked B-XY 123 from 2030-01-01 10:00 to 2030-01-01 14:00', $this->set['setParsedSubject']);
	}

	/** @return array<string, array{int, ?string, ?string}> start, approval, approved by */
	public static function takeItNowEndedBeforeTheTake(): array {
		return [
			'start moved past the slack' => [self::AT + 1200, null, null],
			'approved by another' => [self::AT, Booking::APPROVED, 'anna'],
		];
	}

	/** Moved or approved off Take It Now before the take: the check-out has a "took" row of its own, so this one tells the booking. */
	#[DataProvider('takeItNowEndedBeforeTheTake')]
	public function testATakeItNowMovedOffNowReadsAsABookingWhenTaken(int $start, ?string $approval, ?string $approvedBy): void {
		$this->booking?->setCreatedAt(self::AT);
		$this->booking?->setStartsAt($start);
		$this->booking?->setApproval($approval);
		$this->booking?->setApprovalBy($approvedBy);
		$this->booking?->setOutAt(self::AT + 60);
		$this->booking?->setOutBy('ben');

		$this->parse(Publisher::TAKEN_NOW, self::SPAN, author: 'ben', reader: 'anna');

		$this->assertSame('Ben booked B-XY 123 from 2030-01-01 10:00 to 2030-01-01 14:00', $this->set['setParsedSubject']);
	}

	/** No bubble for a profile that is not there; a parameter, so no reader takes the text for markup. */
	public function testAnErasedPersonReadsAsTheirPseudonymWithNoBubble(): void {
		$this->booking?->setUserId('erased:k3x9qk3x9qk3x9qk3x9q');

		$this->parse(Publisher::CANCELLED, self::SPAN, author: 'erased:k3x9qk3x9qk3x9qk3x9q', reader: 'anna');

		[$rich, $parameters] = $this->set['setRichSubject'];
		$this->assertSame('{actor} cancelled their booking of {vehicle} from 2030-01-01 10:00', $rich);
		$this->assertSame(['type' => 'highlight', 'id' => 'erased:k3x9qk3x9qk3x9qk3x9q', 'name' => 'erased:k3x9qk3x9qk3x9qk3x9q'], $parameters['actor']);
		$this->assertSame('erased:k3x9qk3x9qk3x9qk3x9q cancelled their booking of B-XY 123 from 2030-01-01 10:00', $this->set['setParsedSubject']);
	}

	/** A uid with no account yet: deleted, its erasure still to come. */
	public function testAPersonWithNoAccountReadsAsTheirUid(): void {
		$this->booking?->setUserId('gone');

		$this->parse(Publisher::TAKEN, self::SPAN, author: 'gone', reader: 'anna');

		$this->assertSame('{actor} took {vehicle}', $this->set['setRichSubject'][0]);
		$this->assertSame(['type' => 'highlight', 'id' => 'gone', 'name' => 'gone'], $this->set['setRichSubject'][1]['actor']);
	}

	/** The Activity mail takes the rich subject as HTML and escapes only the parameters. */
	public function testMarkupInADeletedGroupStaysAValue(): void {
		$this->parse(Publisher::REVOKED, ['grantee' => '<b>g</b>', 'grantee_type' => 'group', 'role' => 'driver'], author: 'anna', reader: 'anna');

		[$rich, $parameters] = $this->set['setRichSubject'];
		$this->assertSame('{actor} removed the access of the group {grantee} to {vehicle}', $rich);
		$this->assertSame(['type' => 'highlight', 'id' => '<b>g</b>', 'name' => '<b>g</b>'], $parameters['grantee']);
	}

	/** A page of one reader's stream asks once for each vehicle, their rights on it and each record. */
	public function testOneReaderLooksUpEachThingOnce(): void {
		$this->parse(Publisher::BOOKED, self::SPAN, author: 'ben', reader: 'anna');
		$this->parse(Publisher::TAKEN, self::SPAN, author: 'ben', reader: 'anna');
		$this->parse(Publisher::RETURNED, self::SPAN, author: 'ben', reader: 'anna');

		$this->assertSame(['vehicle' => 1, 'may' => 1, 'groups' => 1, 'booking' => 1], $this->lookups);
	}

	/** The reader's groups come from the group backends once a window, however many vehicles the rows name. */
	public function testOneReaderGroupsAreAskedOnceForAllVehicles(): void {
		$this->parse(Publisher::TAKEN, self::SPAN, author: 'ben', reader: 'anna');
		$this->objectId = 6;
		$this->parse(Publisher::TAKEN, self::SPAN, author: 'ben', reader: 'anna');

		$this->assertSame(2, $this->lookups['may']);
		$this->assertSame(1, $this->lookups['groups']);
	}

	/** One process may mail many readers: each is asked about afresh. */
	public function testTheNextReaderIsAskedAfresh(): void {
		$this->parse(Publisher::TAKEN, self::SPAN, author: 'ben', reader: 'carl');
		$this->parse(Publisher::TAKEN, self::SPAN, author: 'ben', reader: 'anna');
		unset($this->may['carl']);

		$this->expectException(UnknownActivityException::class);

		$this->parse(Publisher::TAKEN, self::SPAN, author: 'ben', reader: 'carl');
	}

	/** A background worker lives for hours: a revoke, a costs switch or a trash shows within a minute. */
	public function testAMinuteLaterTheReadersRightsAreAskedAgain(): void {
		$this->live('expense', 'e-1', 'ben');
		$this->parse(Publisher::ENTRY, ['kind' => 'expense', 'entry' => 'e-1'], author: 'ben', reader: 'anna');
		$this->may['anna'] = [VehicleAccess::VIEW];
		$this->now = self::AT + 59;
		$this->parse(Publisher::ENTRY, ['kind' => 'expense', 'entry' => 'e-1'], author: 'ben', reader: 'anna');
		$this->now = self::AT + 60;

		$this->expectException(UnknownActivityException::class);

		$this->parse(Publisher::ENTRY, ['kind' => 'expense', 'entry' => 'e-1'], author: 'ben', reader: 'anna');
	}

	/**
	 * Nextcloud keeps each user's groups for the life of the process: a member removed from a group in
	 * a web request must still lose the vehicle in the worker's next window.
	 */
	public function testAMinuteLaterARemovalFromAGroupElsewhereShowsNothing(): void {
		$this->parse(Publisher::TAKEN, self::SPAN, author: 'ben', reader: 'carl');
		unset($this->may['carl']);
		$this->now = self::AT + 60;

		$this->expectException(UnknownActivityException::class);

		$this->parse(Publisher::TAKEN, self::SPAN, author: 'ben', reader: 'carl');
	}

	public function testAMinuteLaterTheRecordIsLookedUpAgain(): void {
		$this->parse(Publisher::TAKEN, self::SPAN, author: 'ben', reader: 'anna');
		$this->booking = null;
		$this->now = self::AT + 59;
		$this->parse(Publisher::TAKEN, self::SPAN, author: 'ben', reader: 'anna');
		$this->now = self::AT + 60;

		$this->expectException(UnknownActivityException::class);

		$this->parse(Publisher::TAKEN, self::SPAN, author: 'ben', reader: 'anna');
	}

	/** The Activity mail asks for a PNG: mail clients show no SVG. */
	public function testAMailGetsAPngIcon(): void {
		$this->png = true;

		$this->parse(Publisher::TAKEN, self::SPAN, author: 'ben', reader: 'anna');

		$this->assertSame('https://cloud/apps/nextfleet/img/app-dark.png', $this->set['setIcon']);
		$this->assertFileExists(__DIR__ . '/../../../img/app-dark.png');
	}

	/** Finding an image asks the disk; the icon changes only with the PNG switch. */
	public function testEachIconIsLookedUpOnce(): void {
		$this->parse(Publisher::TAKEN, self::SPAN, author: 'ben', reader: 'anna');
		$this->parse(Publisher::RETURNED, self::SPAN, author: 'ben', reader: 'anna');
		$this->png = true;
		$this->parse(Publisher::TAKEN, self::SPAN, author: 'ben', reader: 'anna');
		$this->parse(Publisher::RETURNED, self::SPAN, author: 'ben', reader: 'anna');
		$this->png = false;
		$this->parse(Publisher::TAKEN, self::SPAN, author: 'ben', reader: 'anna');

		$this->assertSame('https://cloud/apps/nextfleet/img/app-dark.svg', $this->set['setIcon']);
		$this->assertSame(2, $this->images);
	}

	/** @return array<string, array{string, string}> */
	public static function entries(): array {
		return [
			'trip' => ['trip', 'Ben logged a trip with B-XY 123'],
			'fill-up' => ['energy', 'Ben logged a fill-up of B-XY 123'],
			'maintenance' => ['maintenance', 'Ben logged a maintenance record for B-XY 123'],
			'expense' => ['expense', 'Ben logged an expense for B-XY 123'],
			'odometer' => ['odometer', 'Ben logged an odometer reading for B-XY 123'],
		];
	}

	#[DataProvider('entries')]
	public function testEachEntryReadsAsASentence(string $kind, string $expected): void {
		$this->live($kind, 'e-1', 'ben');

		$this->parse(Publisher::ENTRY, ['kind' => $kind, 'entry' => 'e-1'], author: 'ben', reader: 'anna');

		$this->assertSame($expected, $this->set['setParsedSubject']);
	}

	public function testACharge(): void {
		$this->live('energy', 'e-1', 'ben');
		$energy = $this->rows['energy:e-1'];
		$this->assertInstanceOf(Energy::class, $energy);
		$energy->setEnergy('electric');

		$this->parse(Publisher::ENTRY, ['kind' => 'energy', 'entry' => 'e-1'], author: 'ben', reader: 'anna');

		$this->assertSame('Ben logged a charge of B-XY 123', $this->set['setParsedSubject']);
	}

	public function testAnImportCountsItsEntries(): void {
		$this->live('energy', 'e-9', 'ben');
		$entries = [['kind' => 'energy', 'uuid' => 'e-1'], ['kind' => 'energy', 'uuid' => 'e-9']];

		$this->parse(Publisher::IMPORTED, ['count' => 14, 'entries' => $entries], author: 'ben', reader: 'anna');
		$this->assertSame('Ben imported 14 entries into B-XY 123', $this->set['setParsedSubject']);

		$this->parse(Publisher::IMPORTED, ['count' => 1, 'entries' => [['kind' => 'energy', 'uuid' => 'e-9']]], author: 'ben', reader: 'anna');
		$this->assertSame('Ben imported one entry into B-XY 123', $this->set['setParsedSubject']);
	}

	public function testAReminderIsNamedByItsTitle(): void {
		$this->reminder = new Reminder();
		$this->reminder->setTemplateKey('oil_change');

		$this->parse(Publisher::SNOOZED, ['reminder' => 'r-1'], author: 'ben', reader: 'anna');
		$this->assertSame('Ben snoozed the reminder Oil change of B-XY 123', $this->set['setParsedSubject']);
		$this->assertSame(['type' => 'highlight', 'id' => 'r-1', 'name' => 'Oil change'], $this->set['setRichSubject'][1]['reminder']);

		$this->parse(Publisher::DISMISSED, ['reminder' => 'r-1'], author: 'ben', reader: 'anna');
		$this->assertSame('Ben skipped the reminder Oil change of B-XY 123 this time', $this->set['setParsedSubject']);
	}

	/** @return array<string, array{string, array<string, string>, string}> */
	public static function accessEvents(): array {
		$ben = ['grantee' => 'ben', 'grantee_type' => 'user'];
		$crew = ['grantee' => 'crew', 'grantee_type' => 'group'];

		return [
			'given a manager' => [Publisher::GIVEN, $ben + ['role' => 'manager'], 'Anna gave Ben access to B-XY 123 as a manager'],
			'given a driver' => [Publisher::GIVEN, $ben + ['role' => 'driver'], 'Anna gave Ben access to B-XY 123 as a driver'],
			'given a viewer' => [Publisher::GIVEN, $ben + ['role' => 'viewer'], 'Anna gave Ben access to B-XY 123 as a viewer'],
			'given a group' => [Publisher::GIVEN, $crew + ['role' => 'driver'], 'Anna gave the group Crew access to B-XY 123 as a driver'],
			'changed to a manager' => [Publisher::CHANGED, $ben + ['role' => 'manager'], 'Anna made Ben a manager of B-XY 123'],
			'changed to a driver' => [Publisher::CHANGED, $ben + ['role' => 'driver'], 'Anna made Ben a driver of B-XY 123'],
			'changed to a viewer' => [Publisher::CHANGED, $ben + ['role' => 'viewer'], 'Anna made Ben a viewer of B-XY 123'],
			'a group changed' => [Publisher::CHANGED, $crew + ['role' => 'viewer'], 'Anna made the group Crew a viewer of B-XY 123'],
			'revoked' => [Publisher::REVOKED, $ben + ['role' => 'driver'], 'Anna removed the access of Ben to B-XY 123'],
			'a group revoked' => [Publisher::REVOKED, $crew + ['role' => 'driver'], 'Anna removed the access of the group Crew to B-XY 123'],
			'a deleted group' => [Publisher::REVOKED, ['grantee' => 'old {vehicle}', 'grantee_type' => 'group', 'role' => 'driver'], 'Anna removed the access of the group old {vehicle} to B-XY 123'],
		];
	}

	/** @param array<string, string> $parameters */
	#[DataProvider('accessEvents')]
	public function testEachAccessEventReadsAsASentence(string $subject, array $parameters, string $expected): void {
		$this->parse($subject, $parameters, author: 'anna', reader: 'anna');

		$this->assertSame($expected, $this->set['setParsedSubject']);
	}

	/** Every holder sees each grantee and role under "Who can see this vehicle", so any of them reads an access row. */
	public function testEveryoneWhoSeesTheVehicleReadsAnAccessRow(): void {
		$this->parse(Publisher::GIVEN, ['grantee' => 'ben', 'grantee_type' => 'user', 'role' => 'driver'], author: 'anna', reader: 'carl');
		$this->assertSame('Anna gave Ben access to B-XY 123 as a driver', $this->set['setParsedSubject']);

		$this->parse(Publisher::CHANGED, ['grantee' => 'carl', 'grantee_type' => 'user', 'role' => 'viewer'], author: 'anna', reader: 'ben');
		$this->assertSame('Anna made Carl a viewer of B-XY 123', $this->set['setParsedSubject']);

		$this->parse(Publisher::REVOKED, ['grantee' => 'crew', 'grantee_type' => 'group', 'role' => 'driver'], author: 'anna', reader: 'ben');
		$this->assertSame(['type' => 'user-group', 'id' => 'crew', 'name' => 'Crew'], $this->set['setRichSubject'][1]['grantee']);
	}

	public function testLeaving(): void {
		$this->parse(Publisher::LEFT, ['grantee' => 'ben', 'grantee_type' => 'user', 'role' => 'driver'], author: 'ben', reader: 'anna');

		$this->assertSame('Ben gave up access to B-XY 123', $this->set['setParsedSubject']);
	}

	/** @return array<string, array{string, string}> */
	public static function statusEvents(): array {
		return [
			'the workshop' => [Publisher::WORKSHOP, 'Anna set B-XY 123 to In the workshop'],
			'defective' => [Publisher::DEFECTIVE, 'Anna set B-XY 123 to Defective'],
			'ready' => [Publisher::READY, 'Anna set B-XY 123 back to Ready'],
		];
	}

	/** The Status as it was set: the outage may have ended since. The note is read in the app. */
	#[DataProvider('statusEvents')]
	public function testEachStatusEventNamesTheStatusAndNotTheNote(string $subject, string $expected): void {
		$this->live('outage', 'o-1', 'anna');
		$outage = $this->rows['outage:o-1'];
		$this->assertInstanceOf(Outage::class, $outage);
		$outage->setNote('Brakes gone');
		$outage->setEndedAt(self::AT);

		$this->parse($subject, ['outage' => 'o-1'], author: 'anna', reader: 'carl');

		$this->assertSame($expected, $this->set['setParsedSubject']);
		$this->assertStringNotContainsString('Brakes', (string)json_encode($this->set));
	}

	/** The delete made the vehicle Ready, so its row stands while the outage is deleted. */
	public function testReadyByADeleteShowsWhileThatDeleteStands(): void {
		$this->live('outage', 'o-1', 'anna');
		$this->rows['outage:o-1']->setDeletedAt(self::AT);

		$this->parse(Publisher::READY, ['outage' => 'o-1', 'deleted_at' => self::AT], author: 'anna', reader: 'carl');

		$this->assertSame('Anna set B-XY 123 back to Ready', $this->set['setParsedSubject']);
	}

	/** Each reason a row is not shown. @return array<string, array{\Closure(self): array{string, array<string, mixed>, string}}> */
	public static function skipped(): array {
		return [
			'the vehicle is gone' => [static function (self $test): array {
				$test->vehicle = null;

				return [Publisher::TAKEN, self::SPAN, 'anna'];
			}],
			'the vehicle is in the trash' => [static function (self $test): array {
				$test->vehicle?->setDeletedAt(self::AT);

				return [Publisher::TAKEN, self::SPAN, 'anna'];
			}],
			'the reader lost the vehicle' => [static fn (): array => [Publisher::TAKEN, self::SPAN, 'dave']],
			'the booking is gone' => [static function (self $test): array {
				$test->booking = null;

				return [Publisher::TAKEN, self::SPAN, 'anna'];
			}],
			'the entry is deleted or voided' => [static fn (): array => [Publisher::ENTRY, ['kind' => 'trip', 'entry' => 'e-1'], 'anna']],
			'an entry of a kind it does not know' => [static fn (): array => [Publisher::ENTRY, ['kind' => 'cake', 'entry' => 'e-1'], 'anna']],
			'another\'s expense for a reader without costs' => [static function (self $test): array {
				$test->live('expense', 'e-1', 'ben');

				return [Publisher::ENTRY, ['kind' => 'expense', 'entry' => 'e-1'], 'carl'];
			}],
			'the import was undone' => [static fn (): array => [Publisher::IMPORTED, ['count' => 2, 'entries' => [['kind' => 'energy', 'uuid' => 'e-1'], ['kind' => 'energy', 'uuid' => 'e-2']]], 'anna']],
			'another\'s import of expenses for a reader without costs' => [static function (self $test): array {
				$test->live('expense', 'e-1', 'ben');

				return [Publisher::IMPORTED, ['count' => 2, 'entries' => [['kind' => 'expense', 'uuid' => 'e-1'], ['kind' => 'expense', 'uuid' => 'e-2']]], 'carl'];
			}],
			'another\'s import with expenses among its records, for a reader without costs' => [static function (self $test): array {
				$test->live('maintenance', 'm-1', 'ben');

				return [Publisher::IMPORTED, ['count' => 3, 'entries' => [['kind' => 'maintenance', 'uuid' => 'm-1'], ['kind' => 'expense', 'uuid' => 'e-1']]], 'carl'];
			}],
			'the reminder is gone' => [static fn (): array => [Publisher::SNOOZED, ['reminder' => 'r-1'], 'anna']],
			'the outage is deleted' => [static fn (): array => [Publisher::DEFECTIVE, ['outage' => 'o-1'], 'anna']],
			'the outage that ended is deleted' => [static fn (): array => [Publisher::READY, ['outage' => 'o-1'], 'anna']],
			'the delete that made it ready was undone' => [static function (self $test): array {
				$test->live('outage', 'o-1', 'anna');

				return [Publisher::READY, ['outage' => 'o-1', 'deleted_at' => self::AT], 'anna'];
			}],
			'the delete that made it ready was undone, and another followed' => [static function (self $test): array {
				$test->live('outage', 'o-1', 'anna');
				$test->rows['outage:o-1']->setDeletedAt(self::AT + 60);

				return [Publisher::READY, ['outage' => 'o-1', 'deleted_at' => self::AT], 'anna'];
			}],
			'a subject it does not know' => [static fn (): array => ['booking_painted', self::SPAN, 'anna']],
			'a role it does not know' => [static fn (): array => [Publisher::GIVEN, ['grantee' => 'ben', 'grantee_type' => 'user', 'role' => 'pilot'], 'anna']],
		];
	}

	/** @param \Closure(self): array{string, array<string, mixed>, string} $arrange */
	#[DataProvider('skipped')]
	public function testARowItMayNotShowIsSkipped(\Closure $arrange): void {
		[$subject, $parameters, $reader] = $arrange($this);

		$this->expectException(UnknownActivityException::class);

		$this->parse($subject, $parameters, author: 'ben', reader: $reader);
	}

	public function testAnothersExpenseShowsToWhoSeesTheCosts(): void {
		$this->live('expense', 'e-1', 'carl');
		$this->parse(Publisher::ENTRY, ['kind' => 'expense', 'entry' => 'e-1'], author: 'carl', reader: 'anna');

		$this->assertSame('Carl logged an expense for B-XY 123', $this->set['setParsedSubject']);
	}

	/** An import of expenses tells only their number, so it shows wherever one of them would. */
	public function testAnothersImportOfExpensesShowsToWhoSeesTheCosts(): void {
		$this->live('expense', 'e-1', 'carl');
		$entries = [['kind' => 'expense', 'uuid' => 'e-1']];
		$this->parse(Publisher::IMPORTED, ['count' => 1, 'entries' => $entries], author: 'carl', reader: 'anna');

		$this->assertSame('Carl imported one entry into B-XY 123', $this->set['setParsedSubject']);
	}

	public function testAnotherAppsRowIsNotItsOwn(): void {
		$this->expectException(UnknownActivityException::class);

		$this->parse(Publisher::TAKEN, self::SPAN, author: 'ben', reader: 'anna', app: 'files');
	}

	/** Marks a row of the kind live on the vehicle, entered by the author. */
	private function live(string $kind, string $uuid, string $author): void {
		$row = match ($kind) {
			'trip' => new Trip(),
			'energy' => new Energy(),
			'expense' => new Expense(),
			'maintenance' => new Maintenance(),
			'outage' => new Outage(),
			default => new OdoReading(),
		};
		if ($row instanceof Energy) {
			$row->setEnergy('petrol');
		}
		$row->setUuid($uuid);
		$row->setCreatedBy($author);
		$this->rows[$kind . ':' . $uuid] = $row;
	}

	/** @param array<string, mixed> $parameters */
	private function parse(string $subject, array $parameters, string $author, string $reader, string $app = 'nextfleet'): void {
		$this->set = [];
		$event = $this->createMock(IEvent::class);
		$event->method('getApp')->willReturn($app);
		$event->method('getSubject')->willReturn($subject);
		$event->method('getSubjectParameters')->willReturn($parameters);
		$event->method('getAuthor')->willReturn($author);
		$event->method('getAffectedUser')->willReturn($reader);
		$event->method('getObjectType')->willReturn('nextfleet_vehicle');
		$event->method('getObjectId')->willReturn($this->objectId);
		foreach (['setRichSubject', 'setParsedSubject', 'setLink', 'setIcon'] as $setter) {
			$event->method($setter)->willReturnCallback(function (mixed ...$arguments) use ($setter, $event): IEvent {
				$this->set[$setter] = count($arguments) === 1 ? $arguments[0] : $arguments;

				return $event;
			});
		}

		($this->provider ??= $this->provider())->parse('en', $event);
	}

	private function provider(): Provider {
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturn(new Untranslated());
		$catalogues = new Catalogues($factory, $this->createMock(IConfig::class));
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(static fn (string $route, array $parameters): string => 'https://cloud/apps/nextfleet/?vehicle=' . $parameters['vehicle']);
		$urls->method('imagePath')->willReturnCallback(function (string $app, string $image): string {
			$this->images++;

			return '/apps/' . $app . '/img/' . $image;
		});
		$urls->method('getAbsoluteURL')->willReturnCallback(static fn (string $path): string => 'https://cloud' . $path);
		$vehicles = $this->createMock(VehicleMapper::class);
		$vehicles->method('findAnyById')->willReturnCallback(function (): Vehicle {
			$this->lookups['vehicle']++;

			return clone ($this->vehicle ?? throw new DoesNotExistException('gone'));
		});
		$access = $this->createMock(VehicleAccess::class);
		$access->method('operations')->willReturnCallback(static fn (string $uid): array => self::MAY[$uid] ?? []);
		$access->method('groupIdsNow')->willReturnCallback(function (): array {
			$this->lookups['groups']++;

			return ['crew'];
		});
		$access->method('operationsNow')->willReturnCallback(function (string $uid): array {
			$this->lookups['may']++;

			return $this->may[$uid] ?? [];
		});
		$access->method('mayCost')->willReturnCallback(fn (string $uid, Vehicle $vehicle, ?string $createdBy): bool => in_array(VehicleAccess::COSTS, $vehicle->getMay(), true) || ($vehicle->getMay() !== [] && $createdBy === $uid));
		$users = $this->createMock(IUserManager::class);
		$users->method('getDisplayName')->willReturnCallback(static fn (string $uid): ?string => ['anna' => 'Anna', 'ben' => 'Ben', 'carl' => 'Carl'][$uid] ?? null);
		$crew = $this->createMock(IGroup::class);
		$crew->method('getGID')->willReturn('crew');
		$crew->method('getDisplayName')->willReturn('Crew');
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('get')->willReturnCallback(static fn (string $gid): ?IGroup => $gid === 'crew' ? $crew : null);
		$bookings = $this->createMock(BookingMapper::class);
		$bookings->method('findOnVehicle')->willReturnCallback(function (): Booking {
			$this->lookups['booking']++;

			return $this->booking ?? throw new DoesNotExistException('gone');
		});
		$reminders = $this->createMock(ReminderMapper::class);
		$reminders->method('findOnVehicle')->willReturnCallback(fn (): Reminder => $this->reminder ?? throw new DoesNotExistException('gone'));
		$activity = $this->createMock(IManager::class);
		$activity->method('getRequirePNG')->willReturnCallback(fn (): bool => $this->png);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);

		return new Provider($catalogues, $urls, $vehicles, $access, $users, $groups, $bookings, $reminders,
			$this->rowsOf(TripMapper::class, 'trip'), $this->rowsOf(EnergyMapper::class, 'energy'),
			$this->rowsOf(MaintenanceMapper::class, 'maintenance'), $this->rowsOf(ExpenseMapper::class, 'expense'),
			$this->rowsOf(OdoReadingMapper::class, 'odometer'), $this->rowsOf(OutageMapper::class, 'outage'), $activity, $time);
	}

	/**
	 * @template M of TripMapper|EnergyMapper|MaintenanceMapper|ExpenseMapper|OdoReadingMapper|OutageMapper
	 * @param class-string<M> $class
	 * @return M
	 */
	private function rowsOf(string $class, string $kind): object {
		$mapper = $this->createMock($class);
		$any = fn (int $vehicleId, string $uuid): BaseEntity => $this->rows[$kind . ':' . $uuid] ?? throw new DoesNotExistException('gone');
		$mapper->method('findAnyOnVehicle')->willReturnCallback($any);
		$mapper->method('findOnVehicle')->willReturnCallback(static function (int $vehicleId, string $uuid) use ($any): BaseEntity {
			$row = $any($vehicleId, $uuid);

			return $row->getDeletedAt() === null ? $row : throw new DoesNotExistException('deleted');
		});

		return $mapper;
	}
}
