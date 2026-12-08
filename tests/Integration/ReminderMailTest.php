<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\BackgroundJob\ReminderJob;
use OCA\NextFleet\Db\HeldPreferences;
use OCA\NextFleet\Db\OdoReadingMapper;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Db\ReminderReceipt;
use OCA\NextFleet\Db\ReminderReceiptMapper;
use OCA\NextFleet\Db\ReminderRecipientMapper;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Service\Entries\MaintenanceService;
use OCA\NextFleet\Service\Entries\OdometerService;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Reminders\MailService;
use OCA\NextFleet\Service\Reminders\NotificationService;
use OCA\NextFleet\Service\Reminders\RecipientService;
use OCA\NextFleet\Service\Reminders\ReminderService;
use OCA\NextFleet\Service\Reminders\UserZone;
use OCA\NextFleet\Service\Support\Catalogues;
use OCA\NextFleet\Service\Units\UnitChange;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Http\Client\IClientService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The mail digest as the job sends it, read back from Mailpit, the dev stack's SMTP sink
 * (.docker/compose.yml). It empties Mailpit and writes to the instance it runs against
 * (docs/development.md#testing).
 */
class ReminderMailTest extends TestCase {
	use Accounts;
	use CountsQueries;
	use FormalGerman;

	private const OWNER = 'nextfleet-test-mail-owner';
	/** On the list, with no Vehicle Access: told the plate and title, not given the link. */
	private const OUTSIDER = 'nextfleet-test-mail-outsider';

	private const LANGUAGES = [self::OWNER => 'de', self::OUTSIDER => 'en'];

	private static string $password;
	private VehicleService $vehicles;
	private ReminderService $reminders;
	private RecipientService $recipients;

	public static function setUpBeforeClass(): void {
		self::deleteAccounts(array_keys(self::LANGUAGES));
		self::$password = bin2hex(random_bytes(16));
		$users = \OCP\Server::get(IUserManager::class);
		$config = \OCP\Server::get(IConfig::class);
		foreach (self::LANGUAGES as $uid => $language) {
			$users->createUser($uid, self::$password)->setSystemEMailAddress($uid . '@example.org');
			$config->setUserValue($uid, 'core', 'lang', $language);
		}
	}

	public static function tearDownAfterClass(): void {
		self::deleteAccounts(array_keys(self::LANGUAGES));
	}

	protected function setUp(): void {
		\OCP\Server::get(IAppManager::class)->loadApps();
		$this->vehicles = \OCP\Server::get(VehicleService::class);
		$this->reminders = \OCP\Server::get(ReminderService::class);
		$this->recipients = \OCP\Server::get(RecipientService::class);
		$this->forget();
		$this->mailpit('DELETE', '/messages');
	}

	/** Before the accounts go: a deleted account's uid is on none of its rows. */
	protected function tearDown(): void {
		$this->forget();
	}

	/**
	 * The rows and the notifications this suite invents gone for real, and the accounts as
	 * setUpBeforeClass() left them: a case may move one's zone or disable it.
	 */
	private function forget(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		$people = array_keys(self::LANGUAGES);
		foreach (['fleet_vehicles' => 'user_id', 'fleet_odo_readings' => 'created_by', 'fleet_reminders' => 'created_by', 'fleet_reminder_recipients' => 'user_id', 'fleet_reminder_receipts' => 'user_id', 'fleet_maintenance' => 'created_by', 'fleet_audit' => 'created_by'] as $table => $column) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter($people, $qb::PARAM_STR_ARRAY)));
			$qb->executeStatement();
		}
		$manager = \OCP\Server::get(\OCP\Notification\IManager::class);
		$users = \OCP\Server::get(IUserManager::class);
		foreach ($people as $uid) {
			$manager->markProcessed($manager->createNotification()->setApp(Application::APP_ID)->setUser($uid));
			\OCP\Server::get(IConfig::class)->deleteUserValue($uid, 'core', 'timezone');
			\OCP\Server::get(IConfig::class)->setUserValue($uid, 'core', 'lang', self::LANGUAGES[$uid]);
			\OCP\Server::get(IConfig::class)->deleteUserValue($uid, Application::APP_ID, MailService::CHECKED);
			$users->get($uid)?->setEnabled(true);
		}
		// Past IConfig, as the claim is written (Db\HeldPreferences).
		$qb = $db->getQueryBuilder();
		$qb->delete('preferences')
			->where($qb->expr()->in('userid', $qb->createNamedParameter($people, $qb::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->eq('appid', $qb->createNamedParameter(Application::APP_ID)))
			->andWhere($qb->expr()->eq('configkey', $qb->createNamedParameter(MailService::CLAIMED)));
		$qb->executeStatement();
	}

	/** A HU/AU due in four weeks reaches the owner's inbox once, in German. */
	public function testTheOwnerGetsOneDigestADayInTheirLanguage(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);

		$this->runAt('2031-05-03 07:00');
		$this->runAt('2031-05-03 08:00');

		$mails = $this->mails(self::OWNER);
		$this->assertCount(1, $mails);
		$this->assertSame('Erinnerungen für deine Fahrzeuge', $mails[0]['Subject']);
		$this->assertStringContainsString('B-XY 123', $mails[0]['Text']);
		$this->assertStringContainsString('Hauptuntersuchung (HU/AU) ist am 31.05.2031 fällig', $mails[0]['Text']);
		$this->assertStringContainsString('vehicle=' . $vehicle->getUuid(), $mails[0]['Text']);
	}

	/** Core's footer included: the mail has one language from top to bottom. */
	public function testAFormalGermanAccountGetsAGermanDigest(): void {
		\OCP\Server::get(IConfig::class)->setUserValue(self::OWNER, 'core', 'lang', 'de_DE');
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);

		$this->runAt('2031-05-03 07:00');

		[$mail] = $this->mails(self::OWNER);
		$this->assertSame(self::formalOr('Erinnerungen für Ihre Fahrzeuge', 'Erinnerungen für deine Fahrzeuge'), $mail['Subject']);
		$this->assertStringContainsString(self::formalOr('bitte nicht antworten', 'Bitte antworte nicht'), $mail['Text']);
	}

	/** A vehicle without a plate is named as the screen names it, not left blank above its lines. */
	public function testAVehicleWithoutAPlateGoesByItsDisplayName(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['display_name' => 'Blue van', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);

		$this->runAt('2031-05-03 07:00');

		$this->assertStringContainsString('Blue van – ', $this->mails(self::OWNER)[0]['Text']);
	}

	/** A reminder's line in the plain text ends at its words: the list item carries no meta info. */
	public function testAPlainTextLineEndsAtItsWords(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);

		$this->runAt('2031-05-03 07:00');

		$mails = $this->mails(self::OWNER);
		$this->assertCount(1, $mails);
		$this->assertMatchesRegularExpression('/ist am 31\.05\.2031 fällig\r?\n/', $mails[0]['Text']);
	}

	/** 07:00 is the recipient's: before it nothing goes, in their zone as in the server's. */
	public function testTheDigestWaitsForSevenInTheRecipientsTimeZone(): void {
		\OCP\Server::get(IConfig::class)->setUserValue(self::OWNER, 'core', 'timezone', 'Europe/Berlin');
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);

		// 06:00 in Berlin.
		$this->runAt('2031-05-03 04:00');
		$this->assertSame([], $this->mails(self::OWNER));

		// 07:00 in Berlin, 05:00 on the server.
		$this->runAt('2031-05-03 05:00');
		$this->assertCount(1, $this->mails(self::OWNER));
	}

	/** Weekly goes on Monday and monthly on the 1st, with whatever is news by then. */
	public function testWeeklyWaitsForMondayAndMonthlyForTheFirst(): void {
		$weekly = $this->vehicles->create(self::OWNER, ['plate' => 'B-WK 1', 'reminder_mail' => 'weekly']);
		$monthly = $this->vehicles->create(self::OWNER, ['plate' => 'B-MO 1', 'reminder_mail' => 'monthly']);
		foreach ([$weekly, $monthly] as $vehicle) {
			$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);
		}

		// Saturday.
		$this->runAt('2031-05-03 07:00');
		$this->assertSame([], $this->mails(self::OWNER));

		// Monday: the weekly one only.
		$this->runAt('2031-05-05 07:00');
		$mails = $this->mails(self::OWNER);
		$this->assertCount(1, $mails);
		$this->assertStringContainsString('B-WK 1', $mails[0]['Text']);
		$this->assertStringNotContainsString('B-MO 1', $mails[0]['Text']);

		// The 1st of June, a Sunday: overdue is news for the monthly one.
		$this->runAt('2031-06-01 07:00');
		$mails = $this->mails(self::OWNER);
		$this->assertCount(2, $mails);
		$this->assertStringContainsString('B-MO 1', $mails[0]['Text']);
		$this->assertStringNotContainsString('B-WK 1', $mails[0]['Text']);
	}

	/** One mail covers every vehicle with news; the next day, only what is new since. */
	public function testOneMailCoversEveryVehicleAndNoNewsSendsNothing(): void {
		foreach (['B-AA 1', 'B-BB 2'] as $plate) {
			$vehicle = $this->vehicles->create(self::OWNER, ['plate' => $plate, 'reminder_mail' => 'daily']);
			$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);
		}

		$this->runAt('2031-05-03 07:00');
		$this->runAt('2031-05-04 07:00');

		$mails = $this->mails(self::OWNER);
		$this->assertCount(1, $mails);
		$this->assertStringContainsString('B-AA 1', $mails[0]['Text']);
		$this->assertStringContainsString('B-BB 2', $mails[0]['Text']);
	}

	/** A new due date is news by mail too, though the point it reached has the same name. */
	public function testAnEditedDueDateIsMailedAgain(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);
		$this->runAt('2031-05-03 07:00');
		$reminder = $this->reminders->list(self::OWNER, $vehicle->getUuid())[0];

		$this->reminders->update(self::OWNER, $vehicle->getUuid(), $reminder['uuid'], $reminder['updated_at'], ['mode' => 'date', 'due_date' => '2031-05-20']);
		// Still one mail a day: the moved point's mail still counts for today.
		$this->runAt('2031-05-03 08:00');
		$this->assertCount(1, $this->mails(self::OWNER));
		$this->runAt('2031-05-04 07:00');

		$mails = $this->mails(self::OWNER);
		$this->assertCount(2, $mails);
		$this->assertStringContainsString('Hauptuntersuchung (HU/AU) ist am 20.05.2031 fällig', $mails[0]['Text']);
	}

	/**
	 * The work was logged two years too early, so "due today" was mailed at once; the record was
	 * deleted and entered again with the right year. The occurrence it closes to is the one that
	 * was mailed, at another due, so that due is mailed on its day.
	 */
	public function testAnOccurrenceClosedAgainAtAnotherDueIsMailedOnItsDay(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$hu = $this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2026-12-15']);
		$maintenance = \OCP\Server::get(MaintenanceService::class);
		$work = static fn (string $day): array => ['done_at' => (new \DateTimeImmutable($day . ' 10:00', new \DateTimeZone('UTC')))->getTimestamp(), 'done_at_off' => 0, 'title' => 'HU/AU', 'cost' => 14900, 'closes' => $hu['uuid']];
		$wrong = $maintenance->record(self::OWNER, $vehicle->getUuid(), $work('2024-11-20'));
		// The HU/AU is due at the end of the month two years after the work.
		$this->runAt('2026-11-30 07:00');
		$this->assertCount(1, $this->mails(self::OWNER));

		$maintenance->delete(self::OWNER, $vehicle->getUuid(), $wrong['uuid'], $wrong['updated_at']);
		$maintenance->record(self::OWNER, $vehicle->getUuid(), $work('2026-11-20'));
		$this->runAt('2028-11-30 07:00');

		$mails = $this->mails(self::OWNER);
		$this->assertCount(2, $mails);
		$this->assertStringContainsString('Hauptuntersuchung (HU/AU) ist heute fällig', $mails[0]['Text']);
	}

	/**
	 * A mail for another due of the point gives way and still counts for the day; an older one that
	 * gave way before goes, or the unique index would refuse the second.
	 */
	public function testAMailForAnotherDueGivesWayToTheNewOne(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2026-12-15']);
		$reminder = \OCP\Server::get(ReminderMapper::class)->findByVehicle((int)$vehicle->getId())[0];
		$receipts = \OCP\Server::get(ReminderReceiptMapper::class);

		foreach (['2026-12-15', '2028-11-20', '2028-12-15'] as $i => $due) {
			$reminder->setDueDate(new \DateTime($due));
			$this->assertNotNull($receipts->claim($reminder, 'due_date', ReminderReceipt::MAIL, self::OWNER, 1000 + $i));
		}
		$this->assertNull($receipts->claim($reminder, 'due_date', ReminderReceipt::MAIL, self::OWNER, 2000));

		$this->assertSame(
			[['~due_date', '2028-11-20', 1001], ['due_date', '2028-12-15', 1002]],
			array_map(static fn (ReminderReceipt $receipt): array => [$receipt->getPoint(), $receipt->getDueDate()?->format('Y-m-d'), $receipt->getSentAt()], $receipts->findByOccurrence($reminder)),
		);
	}

	/** A mail receipt written before receipts kept their due still counts: the upgrade mails no burst. */
	public function testAMailReceiptWithoutADueStillCounts(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);
		$receipt = new ReminderReceipt();
		$receipt->setReminderId((int)\OCP\Server::get(ReminderMapper::class)->findByVehicle((int)$vehicle->getId())[0]->getId());
		$receipt->setOccurrence(1);
		$receipt->setPoint('month_before');
		$receipt->setChannel(ReminderReceipt::MAIL);
		$receipt->setUserId(self::OWNER);
		// A day before, so the digest still runs today.
		$receipt->setSentAt((new \DateTimeImmutable('2031-05-02 07:00', new \DateTimeZone('UTC')))->getTimestamp());
		$receipt->setCreatedBy(self::OWNER);
		\OCP\Server::get(ReminderReceiptMapper::class)->insert($receipt);

		$this->runAt('2031-05-03 07:00');

		$this->assertSame([], $this->mails(self::OWNER));
	}

	/** A km warning was mailed; a corrected day moves only the due date, so it is not mailed again. */
	public function testACorrectedDayDoesNotMailTheKmWarningAgain(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$oil = $this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'oil_change', 'due_date' => '2027-03-01', 'due_odo' => 60000]);
		$maintenance = \OCP\Server::get(MaintenanceService::class);
		$work = static fn (string $day): array => ['done_at' => (new \DateTimeImmutable($day . ' 10:00', new \DateTimeZone('UTC')))->getTimestamp(), 'done_at_off' => 0, 'title' => 'Oil change', 'cost' => 18990, 'odo' => 58500, 'closes' => $oil['uuid']];
		$record = $maintenance->record(self::OWNER, $vehicle->getUuid(), $work('2027-02-10'));
		\OCP\Server::get(OdometerService::class)->record(self::OWNER, $vehicle->getUuid(), ['read_at' => (new \DateTimeImmutable('2027-11-01 10:00', new \DateTimeZone('UTC')))->getTimestamp(), 'read_at_off' => 0, 'value' => 72600]);
		$this->runAt('2027-11-02 07:00');
		$this->assertCount(1, $this->mails(self::OWNER));

		$maintenance->update(self::OWNER, $vehicle->getUuid(), $record['uuid'], $record['updated_at'], $work('2027-02-12'));
		$this->runAt('2027-11-03 07:00');

		$this->assertCount(1, $this->mails(self::OWNER));
	}

	/**
	 * A conversion rewrites the due, and the bell drops a notice whose due moved: it rings again in
	 * the new unit. A mail cannot be taken back, so it is not sent again. The undo the same way.
	 */
	public function testAConversionAndItsUndoRingTheBellAgainAndMailNothing(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-KM 1', 'odo_unit' => 'km', 'reminder_mail' => 'daily']);
		\OCP\Server::get(OdometerService::class)->record(self::OWNER, $vehicle->getUuid(), ['read_at' => 1750000000, 'read_at_off' => 0, 'value' => 16100]);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['title' => 'Oil', 'mode' => 'odo', 'due_odo' => 16000]);
		$this->runAt('2031-05-03 07:00');
		$this->assertSame(['2031-05-03'], $this->notifiedOn(self::OWNER));
		$this->assertCount(1, $this->mails(self::OWNER));
		$units = \OCP\Server::get(UnitChange::class);

		['vehicle' => $converted] = $units->change(self::OWNER, $vehicle->getUuid(), $vehicle->getUpdatedAt(), ['odo_unit' => 'mi', 'convert' => ['odo_unit']]);
		$this->runAt('2031-05-04 07:00');

		$this->assertSame(['2031-05-04'], $this->notifiedOn(self::OWNER), 'told again, once');
		$this->assertCount(1, $this->mails(self::OWNER));

		$units->undo(self::OWNER, $vehicle->getUuid(), $converted->getUpdatedAt());
		$this->runAt('2031-05-05 07:00');

		$this->assertSame(['2031-05-05'], $this->notifiedOn(self::OWNER), 'told again, once');
		$this->assertCount(1, $this->mails(self::OWNER));
	}

	/** Off, laid up or disposed: nothing by mail. */
	public function testAVehicleOffOrOutOfServiceIsNotMailed(): void {
		foreach ([['reminder_mail' => 'off'], ['reminder_mail' => 'daily', 'lifecycle' => 'laid_up']] as $fields) {
			$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123'] + $fields);
			$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);
		}

		$this->runAt('2031-05-03 07:00');

		$this->assertSame([], $this->mails(self::OWNER));
	}

	/** A tractor counts engine hours, and its mail says so. */
	public function testALeadByCounterNamesTheVehiclesUnit(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-TR 1', 'odo_unit' => 'h', 'reminder_mail' => 'daily']);
		\OCP\Server::get(OdometerService::class)->record(self::OWNER, $vehicle->getUuid(), ['read_at' => 1750000000, 'read_at_off' => 0, 'value' => 1450]);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['title' => 'Hydrauliköl', 'mode' => 'odo', 'due_odo' => 1500, 'lead_odo' => 100]);

		$this->runAt('2031-05-03 07:00');

		$mails = $this->mails(self::OWNER);
		$this->assertCount(1, $mails);
		$this->assertStringContainsString('Hydrauliköl ist bei 1500 h fällig', $mails[0]['Text']);
	}

	/** Miles stay miles whatever language the mail is in: the unit is the vehicle's, the words the reader's. */
	public function testALeadInMilesNamesTheMilesInEachReadersLanguage(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-MI 1', 'odo_unit' => 'mi', 'reminder_mail' => 'daily']);
		$this->recipients->add(self::OWNER, $vehicle->getUuid(), self::OUTSIDER);
		\OCP\Server::get(OdometerService::class)->record(self::OWNER, $vehicle->getUuid(), ['read_at' => 1750000000, 'read_at_off' => 0, 'value' => 9500]);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['title' => 'Oil', 'mode' => 'odo', 'due_odo' => 10000, 'lead_odo' => 600]);

		$this->runAt('2031-05-03 07:00');

		$this->assertStringContainsString('Oil ist bei 10000 mi fällig', $this->mails(self::OWNER)[0]['Text']);
		$this->assertStringContainsString('Oil is due at 10000 mi', $this->mails(self::OUTSIDER)[0]['Text']);
	}

	/** A disabled account on the list is told nothing. */
	public function testADisabledAccountIsNotMailed(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);
		\OCP\Server::get(IUserManager::class)->get(self::OWNER)?->setEnabled(false);

		$this->runAt('2031-05-03 07:00');

		$this->assertSame([], $this->mails(self::OWNER));
	}

	/** A receipt dated after now - a clock set ahead once - does not count as today's mail. */
	public function testAReceiptFromTheFutureDoesNotCountAsMailed(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);
		$this->runAt('2031-06-01 07:00');
		$this->mailpit('DELETE', '/messages');

		$this->runAt('2031-05-03 07:00');

		$this->assertCount(1, $this->mails(self::OWNER));
	}

	/** Being on the list grants nothing: told in their own language, given no way in. */
	public function testARecipientWithoutAccessIsMailedWithoutALink(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$this->recipients->add(self::OWNER, $vehicle->getUuid(), self::OUTSIDER);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['title' => 'Insurance', 'mode' => 'date', 'due_date' => '2031-05-31']);

		$this->runAt('2031-05-31 07:00');

		$mails = $this->mails(self::OUTSIDER);
		$this->assertCount(1, $mails);
		$this->assertSame('Reminders for your vehicles', $mails[0]['Subject']);
		$this->assertStringContainsString('Insurance is due today', $mails[0]['Text']);
		$this->assertStringNotContainsString('vehicle=', $mails[0]['Text']);
	}

	/** A refusing SMTP server silences neither the notification nor tomorrow's mail. */
	public function testARefusingMailServerLeavesTheNotificationAndTomorrowsMail(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);

		$this->runAt('2031-05-03 07:00', refusing: true);

		$this->assertCount(1, $this->notifications(self::OWNER));
		$this->assertSame([], $this->mails(self::OWNER));

		$this->runAt('2031-05-04 07:00');

		$mails = $this->mails(self::OWNER);
		$this->assertCount(1, $mails);
		$this->assertStringContainsString('Hauptuntersuchung (HU/AU) ist am 31.05.2031 fällig', $mails[0]['Text']);
	}

	/** A mail that fails takes nobody else's with it, and goes on the next run, the same day. */
	public function testAMailThatFailsLeavesTheOthersMailedAndGoesNextRun(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$this->recipients->add(self::OWNER, $vehicle->getUuid(), self::OUTSIDER);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);

		// The owner's mail is the round's first: the owner joined the list first.
		$this->runAt('2031-05-03 07:00', throwingFirst: true);

		$this->assertSame([], $this->mails(self::OWNER));
		$this->assertCount(1, $this->mails(self::OUTSIDER));

		$this->runAt('2031-05-03 08:00');

		$this->assertCount(1, $this->mails(self::OWNER));
		$this->assertCount(1, $this->mails(self::OUTSIDER));
	}

	/**
	 * Two runs at once - the hourly job and `occ nextfleet:reminders --send` - send one mail: a
	 * run that starts while another holds the recipient's claim sends nothing.
	 */
	public function testARunThatStartsInsideAnothersClaimSendsNothing(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);
		$inside = null;
		// After the first run asked whether the day's mail went, before its first vehicle commits.
		$receipts = new class(\OCP\Server::get(IDBConnection::class), \OCP\Server::get(ITimeFactory::class), \OCP\Server::get(ISecureRandom::class)) extends ReminderReceiptMapper {
			/** @var ?\Closure(): void */
			public ?\Closure $hook = null;

			public function lastSent(string $userId, string $channel, int $now): ?int {
				$last = parent::lastSent($userId, $channel, $now);
				$hook = $this->hook;
				$this->hook = null;
				$hook?->__invoke();

				return $last;
			}
		};
		$receipts->hook = function () use (&$inside): void {
			$this->mailAt('2031-05-03 07:01')->digest();
			$inside = $this->mails(self::OWNER);
		};

		$this->mailAt('2031-05-03 07:00', receipts: $receipts)->digest();

		$this->assertCount(0, $inside ?? ['the run inside never ran'], 'the run inside the claim mailed');
		$this->assertCount(1, $this->mails(self::OWNER));
	}

	/** A failed mail gives the recipient's day back, so the next run tries again at once. */
	public function testAFailedMailGivesTheDayBack(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);

		$this->runAt('2031-05-03 07:00', throwingFirst: true);
		$this->runAt('2031-05-03 07:01');

		$this->assertCount(1, $this->mails(self::OWNER));
	}

	/**
	 * A claim stands for a quarter of an hour either side of the clock: a run that read the time
	 * a second before the claiming one still finds it, and one a run left when it died lapses.
	 */
	public function testAClaimStandsAQuarterOfAnHourEitherSideOfTheClock(): void {
		$this->dueOnTheThird();

		$this->claimAs('2031-05-03 07:00:01 other');
		$this->mailAt('2031-05-03 07:00')->digest();
		$this->assertSame([], $this->mails(self::OWNER));

		$this->claimAs('2031-05-03 07:00 died');
		$this->mailAt('2031-05-03 07:14')->digest();
		$this->assertSame([], $this->mails(self::OWNER));
		$this->mailAt('2031-05-03 07:15')->digest();
		$this->assertCount(1, $this->mails(self::OWNER));
	}

	/**
	 * A check that outlasted its claim sends nothing once another run took it over, and its
	 * points go with the next mail.
	 */
	public function testACheckWhoseClaimWasTakenOverSendsNothing(): void {
		$this->dueOnTheThird();
		$receipts = new class(\OCP\Server::get(IDBConnection::class), \OCP\Server::get(ITimeFactory::class), \OCP\Server::get(ISecureRandom::class)) extends ReminderReceiptMapper {
			/** @var ?\Closure(): void */
			public ?\Closure $hook = null;

			public function lastSent(string $userId, string $channel, int $now): ?int {
				$hook = $this->hook;
				$this->hook = null;
				$hook?->__invoke();

				return parent::lastSent($userId, $channel, $now);
			}
		};
		$receipts->hook = fn () => $this->claimAs('2031-05-03 07:00 other');

		$this->mailAt('2031-05-03 07:00', receipts: $receipts)->digest();
		$this->assertSame([], $this->mails(self::OWNER));

		$this->mailAt('2031-05-03 07:15')->digest();
		$this->assertCount(1, $this->mails(self::OWNER));
	}

	/** The owner's daily mail has a HU/AU to tell on 3 May 2031. */
	private function dueOnTheThird(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);
	}

	/** The owner's claim as another run stores it: "<moment in UTC> <its own part>". */
	private function claimAs(string $claim): void {
		$at = strrpos($claim, ' ');
		$value = (new \DateTimeImmutable(substr($claim, 0, $at), new \DateTimeZone('UTC')))->getTimestamp() . substr($claim, $at);
		\OCP\Server::get(HeldPreferences::class)->change(self::OWNER, MailService::CLAIMED, static fn (): string => $value);
	}

	/** The hourly job reads only the vehicles a reminder could ring for: the rest cost it nothing. */
	public function testVehiclesWithoutALiveReminderCostTheJobNothing(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $vehicle->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);
		$this->runAt('2031-05-03 07:00');
		$one = self::queriesOf(fn () => $this->runAt('2031-05-03 08:00'));

		for ($i = 0; $i < 5; $i++) {
			$quiet = $this->vehicles->create(self::OWNER, ['plate' => 'B-QQ ' . $i, 'reminder_mail' => 'daily']);
			if ($i === 0) {
				// Dismissed is as quiet as none: nothing moves it on but a person.
				$dismissed = $this->reminders->create(self::OWNER, $quiet->getUuid(), ['title' => 'Insurance', 'mode' => 'date', 'due_date' => '2031-05-31']);
				$this->reminders->dismiss(self::OWNER, $quiet->getUuid(), $dismissed['uuid'], $dismissed['updated_at']);
			}
		}
		$six = self::queriesOf(fn () => $this->runAt('2031-05-03 09:00'));

		$this->assertSame($one, $six);
	}

	/**
	 * A daily digest with nothing new is checked once that day, not every hour, however many
	 * vehicles it covers: news found later on them goes with tomorrow's.
	 */
	public function testADayWithNothingNewIsCheckedOnce(): void {
		$first = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $first->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2032-05-31']);
		$this->mailAt('2031-05-03 07:00')->digest();
		$one = self::queriesOf(fn () => $this->mailAt('2031-05-03 08:00')->digest());

		for ($i = 0; $i < 4; $i++) {
			$more = $this->vehicles->create(self::OWNER, ['plate' => 'B-MM ' . $i, 'reminder_mail' => 'daily']);
			$this->reminders->create(self::OWNER, $more->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2032-05-31']);
		}
		$this->mailAt('2031-05-03 09:00')->digest();
		$five = self::queriesOf(fn () => $this->mailAt('2031-05-03 10:00')->digest());
		$this->assertSame($one, $five);

		$reminder = $this->reminders->list(self::OWNER, $first->getUuid())[0];
		$this->reminders->update(self::OWNER, $first->getUuid(), $reminder['uuid'], $reminder['updated_at'], ['mode' => 'date', 'due_date' => '2031-05-31']);
		$this->mailAt('2031-05-03 11:00')->digest();
		$this->assertSame([], $this->mails(self::OWNER));
		$this->mailAt('2031-05-04 07:00')->digest();
		$this->assertCount(1, $this->mails(self::OWNER));
	}

	/**
	 * A vehicle that joins the recipient's list after the day's check - added, or given its first
	 * reminder - was never checked, so it is that day.
	 */
	public function testAVehicleNewToTheListIsCheckedTheSameDay(): void {
		$quiet = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $quiet->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2032-05-31']);
		$this->mailAt('2031-05-03 07:00')->digest();

		$due = $this->vehicles->create(self::OWNER, ['plate' => 'B-DD 1', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $due->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);
		$this->mailAt('2031-05-03 08:00')->digest();

		$mails = $this->mails(self::OWNER);
		$this->assertCount(1, $mails);
		$this->assertStringContainsString('B-DD 1', $mails[0]['Text']);
	}

	/** Checked that day, but the day's digest went already: its news goes with tomorrow's. */
	public function testAVehicleNewToTheListAfterTheDaysMailWaitsForTomorrow(): void {
		$first = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $first->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);
		$this->mailAt('2031-05-03 07:00')->digest();

		$due = $this->vehicles->create(self::OWNER, ['plate' => 'B-DD 1', 'reminder_mail' => 'daily']);
		$this->reminders->create(self::OWNER, $due->getUuid(), ['template_key' => 'hu_au', 'due_date' => '2031-05-31']);
		$this->mailAt('2031-05-03 08:00')->digest();

		$this->assertCount(1, $this->mails(self::OWNER));
		$this->mailAt('2031-05-04 07:00')->digest();
		$texts = array_column($this->mails(self::OWNER), 'Text');
		$this->assertCount(2, $texts);
		// Each vehicle's news once: the first day's, and the newcomer's the day after.
		$this->assertCount(1, array_filter($texts, static fn (string $text): bool => str_contains($text, 'B-DD 1')));
		$this->assertCount(1, array_filter($texts, static fn (string $text): bool => str_contains($text, 'B-XY 123')));
	}

	/**
	 * The job, on a clock set to that moment in UTC. A refusing mailer answers the way
	 * Nextcloud's does when the SMTP server turns the message down: every recipient failed. A
	 * throwing one breaks with an \Error on the round's first mail, as a TypeError in a mail plugin
	 * would.
	 */
	private function runAt(string $moment, bool $refusing = false, bool $throwingFirst = false): void {
		$clock = $this->clockAt($moment);
		$mailer = \OCP\Server::get(IMailer::class);
		if ($refusing || $throwingFirst) {
			$real = $mailer;
			$mailer = $this->createMock(IMailer::class);
			$mailer->method('createMessage')->willReturnCallback(static fn () => $real->createMessage());
			$mailer->method('createEMailTemplate')->willReturnCallback(static fn (string $id, array $data = []) => $real->createEMailTemplate($id, $data));
			$mailer->method('send')->willReturnCallback(static function (IMessage $message) use ($real, $refusing, &$throwingFirst): array {
				if ($refusing) {
					return [self::OWNER . '@example.org'];
				}
				if ($throwingFirst) {
					$throwingFirst = false;
					throw new \Error('the mailer broke');
				}

				return $real->send($message);
			});
		}

		$notifications = new NotificationService(
			\OCP\Server::get(VehicleMapper::class),
			\OCP\Server::get(ReminderMapper::class),
			\OCP\Server::get(ReminderRecipientMapper::class),
			\OCP\Server::get(ReminderReceiptMapper::class),
			\OCP\Server::get(OdoReadingMapper::class),
			\OCP\Server::get(\OCP\Notification\IManager::class),
			$clock,
			\OCP\Server::get(IDBConnection::class),
			\OCP\Server::get(LoggerInterface::class),
			\OCP\Server::get(IUserManager::class),
		);
		(new ReminderJob($clock, $notifications, $this->mailAt($moment, $mailer), $this->createMock(\OCA\NextFleet\Service\Reminders\BudgetWarnings::class)))->start(\OCP\Server::get(IJobList::class));
	}

	/** The digest alone, on a clock set to that moment in UTC. */
	private function mailAt(string $moment, ?IMailer $mailer = null, ?ReminderReceiptMapper $receipts = null): MailService {
		return new MailService(
			\OCP\Server::get(VehicleMapper::class),
			\OCP\Server::get(ReminderMapper::class),
			$receipts ?? \OCP\Server::get(ReminderReceiptMapper::class),
			\OCP\Server::get(OdoReadingMapper::class),
			\OCP\Server::get(VehicleAccess::class),
			$mailer ?? \OCP\Server::get(IMailer::class),
			\OCP\Server::get(IUserManager::class),
			\OCP\Server::get(Catalogues::class),
			\OCP\Server::get(IConfig::class),
			\OCP\Server::get(UserZone::class),
			\OCP\Server::get(IURLGenerator::class),
			$this->clockAt($moment),
			\OCP\Server::get(IDBConnection::class),
			\OCP\Server::get(LoggerInterface::class),
			\OCP\Server::get(HeldPreferences::class),
		);
	}

	private function clockAt(string $moment): ITimeFactory {
		$now = new \DateTimeImmutable($moment, new \DateTimeZone('UTC'));
		$clock = $this->createMock(ITimeFactory::class);
		$clock->method('now')->willReturn($now);
		$clock->method('getTime')->willReturn($now->getTimestamp());
		$clock->method('getDateTime')->willReturnCallback(static fn (): \DateTime => \DateTime::createFromImmutable($now));

		return $clock;
	}

	/**
	 * What reached one address, newest first, with its plain text.
	 *
	 * @return list<array{Subject: string, Text: string}>
	 */
	private function mails(string $uid): array {
		$list = $this->mailpit('GET', '/search?query=' . rawurlencode('to:' . $uid . '@example.org'));

		return array_map(fn (array $one): array => $this->mailpit('GET', '/message/' . $one['ID']), $list['messages']);
	}

	private function mailpit(string $method, string $path): array {
		$response = \OCP\Server::get(IClientService::class)->newClient()->request($method, Endpoints::mailpit() . $path, [
			'nextcloud' => ['allow_local_address' => true],
		]);

		return json_decode((string)$response->getBody(), true) ?? [];
	}

	/** @return list<string> the day of each of the user's notifications of this app, in UTC */
	private function notifiedOn(string $uid): array {
		return array_map(static fn (array $one): string => (new \DateTimeImmutable((string)$one['datetime']))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'), $this->notifications($uid));
	}

	/** @return list<array<string, mixed>> the user's notifications of this app, over OCS */
	private function notifications(string $uid): array {
		$response = \OCP\Server::get(IClientService::class)->newClient()->get(
			Endpoints::server() . '/ocs/v2.php/apps/notifications/api/v2/notifications?format=json',
			[
				'auth' => [$uid, self::$password],
				'headers' => ['OCS-APIRequest' => 'true'],
				'nextcloud' => ['allow_local_address' => true],
			],
		);
		$data = json_decode((string)$response->getBody(), true)['ocs']['data'];

		return array_values(array_filter($data, static fn (array $one): bool => $one['app'] === Application::APP_ID));
	}
}
