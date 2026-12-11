<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\Activity\AccessSetting;
use OCA\NextFleet\Activity\EntrySetting;
use OCA\NextFleet\Activity\Erasure;
use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\BackgroundJob\ActivityErasureJob;
use OCA\NextFleet\BackgroundJob\ErasureAgainJob;
use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Db\OdoReadingMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Account\ActivityErasure;
use OCA\NextFleet\Service\Account\ErasureService;
use OCA\NextFleet\Service\Account\GrantService;
use OCA\NextFleet\Service\Account\Pending;
use OCA\NextFleet\Service\Entries\OdometerService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCP\App\IAppManager;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * An erasure reaches the Activity Rows: no uid of the erased account is left in the Activity app's
 * tables, and its rows read as the pseudonym (docs/adr/0015-an-activity-row-holds-ids.md).
 *
 * It writes to the instance it runs against (docs/development.md#testing), and needs the activity
 * app enabled there.
 */
class ErasureActivityTest extends TestCase {
	use Accounts;
	use ActivityRows;
	use CountsQueries;

	/** Every uid of this class begins so, and no other class's does. */
	private const PREFIX = 'nextfleet-test-eras-';
	/** Owns the car, shown as "Anna". */
	private const OWNER = self::PREFIX . 'owner';
	/** Views it, shown as "Ben". */
	private const BEN = self::PREFIX . 'ben';
	/** No account: one that went before its erasure ran. */
	private const GHOST = self::PREFIX . 'ghost';

	private static string $password;
	/** Counts the cases, for uids no case before this one used. */
	private static int $case = 0;
	/** Drives the car, and is erased; shown as "Dora". */
	private string $dora;
	/** Views it, and is erased; shown as "Eve". */
	private string $eve;
	/** No account: a uid that begins with Eve's. */
	private string $eve2;
	/** @var list<int> */
	private array $vehicleIds = [];
	/**
	 * Accounts another process deleted. This process still holds them in its cache, and a delete
	 * of a cached account that is gone fails after it set the `deleted.home-path` preference,
	 * which then stays.
	 *
	 * @var list<string>
	 */
	private array $deletedElsewhere = [];

	public static function setUpBeforeClass(): void {
		// With every case's Dora and Eve a crashed run left, whichever case it reached.
		$db = \OCP\Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->select('uid')->from('users')->where($qb->expr()->like('uid', $qb->createNamedParameter($db->escapeLikeParameter(self::PREFIX) . '%')));
		$left = array_map('strval', $qb->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
		self::deleteAccounts(array_values(array_unique([self::OWNER, self::BEN, ...$left])));
		self::$password = bin2hex(random_bytes(16));
		foreach ([self::OWNER => 'Anna', self::BEN => 'Ben'] as $uid => $name) {
			self::account($uid, $name);
		}
	}

	public static function tearDownAfterClass(): void {
		self::deleteAccounts([self::OWNER, self::BEN]);
	}

	/**
	 * Dora and Eve are erased by the cases, so each case has its own. A uid deleted and made again
	 * in one process would not do: a deletion in another process leaves the account in this
	 * process's cache, so it is never made again, and deleting it again erases nothing.
	 */
	protected function setUp(): void {
		// First: tearDown() reads them also when a check below fails.
		$case = ++self::$case;
		$this->dora = self::PREFIX . 'dora-' . $case;
		$this->eve = self::PREFIX . 'eve-' . $case;
		$this->eve2 = $this->eve . 'x';
		$apps = \OCP\Server::get(IAppManager::class);
		$this->assertTrue($apps->isEnabledForUser('activity'), 'the activity app is off on this server');
		// As a request does: on Nextcloud 31 the Activity app finds a type's mail setting only once
		// the app that registers it is loaded.
		$apps->loadApp(Application::APP_ID);
		self::deleteAccounts([$this->dora, $this->eve]);
		self::account($this->dora, 'Dora');
		self::account($this->eve, 'Eve');
		self::forgetActivityRows([...$this->people(), $this->eve2]);
	}

	private static function account(string $uid, string $name): void {
		\OCP\Server::get(IUserManager::class)->createUser($uid, self::$password)?->setDisplayName($name);
		\OCP\Server::get(IConfig::class)->setUserValue($uid, 'core', 'lang', 'en');
	}

	/** @return list<string> */
	private function people(): array {
		return [self::OWNER, self::BEN, $this->dora, $this->eve];
	}

	/** The rows this suite invents, NextFleet's and the Activity app's, and the mail settings it set. */
	protected function tearDown(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		foreach ($this->vehicleIds as $id) {
			foreach (['fleet_access', 'fleet_odo_readings', 'fleet_reminder_recipients', 'fleet_booking_recipients', 'fleet_vehicles'] as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq($table === 'fleet_vehicles' ? 'id' : 'vehicle_id', $qb->createNamedParameter($id, $qb::PARAM_INT)));
				$qb->executeStatement();
			}
		}
		$this->vehicleIds = [];
		$qb = $db->getQueryBuilder();
		$qb->delete('fleet_audit')->where($qb->expr()->in('created_by', $qb->createNamedParameter($this->people(), $qb::PARAM_STR_ARRAY)));
		$qb->executeStatement();
		self::forgetActivityRows([...$this->people(), $this->eve2]);
		$qb = $db->getQueryBuilder();
		$qb->delete('activity')->where($qb->expr()->eq('app', $qb->createNamedParameter('files')))
			->andWhere($qb->expr()->eq('affecteduser', $qb->createNamedParameter(self::OWNER)));
		$qb->executeStatement();
		$config = \OCP\Server::get(IConfig::class);
		foreach ($this->people() as $uid) {
			foreach (['notify_email_' . AccessSetting::TYPE, 'notify_email_' . EntrySetting::TYPE, 'notify_setting_batchtime'] as $key) {
				$config->deleteUserValue($uid, 'activity', $key);
			}
		}
		// The ghost has no account; this takes its late pass off the job list.
		self::deleteAccounts(array_values(array_diff([$this->dora, $this->eve, self::GHOST], $this->deletedElsewhere)));
		$jobs = \OCP\Server::get(IJobList::class);
		foreach ($this->deletedElsewhere as $uid) {
			$jobs->remove(ErasureAgainJob::class, ['uid' => $uid]);
		}
		// A case that failed before it finished an erasure leaves it pending, and cron would retry it.
		$pending = \OCP\Server::get(Pending::class);
		foreach ($pending->of(Pending::ERASURE) as $mark) {
			if ($mark['id'] === self::GHOST) {
				$pending->end(...$mark['marks']);
			}
		}
		foreach ([...$this->people(), self::GHOST] as $uid) {
			$jobs->remove(ActivityErasureJob::class, ['uid' => $uid]);
			$pending->end(...array_column($pending->activity($uid), 'key'));
		}
	}

	/** Dora's reading reaches Anna and Ben; once Dora is erased, it names her pseudonym, as the reading does. */
	public function testAnErasedAuthorReadsAsTheirPseudonym(): void {
		$vehicle = $this->vehicle();
		$reading = $this->logReading($this->dora, $vehicle);

		\OCP\Server::get(IUserManager::class)->get($this->dora)?->delete();
		self::runActivityErasures($this->dora);

		$pseudonym = \OCP\Server::get(OdoReadingMapper::class)->findAnyByUuid($reading)->getCreatedBy();
		$this->assertStringStartsWith(ErasureService::PREFIX, $pseudonym);
		$this->assertSame([[Publisher::ENTRY, $pseudonym, [self::BEN, $this->eve, self::OWNER]]], self::activityEvents($this->people()));
		$this->assertSame([], $this->naming($this->dora));
		$this->assertSame([$pseudonym . ' logged an odometer reading for NF-EA 100'], $this->subjects(self::OWNER));
	}

	/** Eve gave up the car: Anna's row names her twice, as its author and as its grantee. Neither stays. */
	public function testAnErasedGranteeInAnothersRowReadsAsTheirPseudonym(): void {
		$vehicle = $this->vehicle();
		\OCP\Server::get(GrantService::class)->leave($this->eve, $vehicle->getUuid());

		\OCP\Server::get(IUserManager::class)->get($this->eve)?->delete();
		self::runActivityErasures($this->eve);

		[$row] = self::activityRows($this->people());
		$pseudonym = $row['author'];
		$this->assertStringStartsWith(ErasureService::PREFIX, $pseudonym);
		$this->assertSame([self::OWNER, Publisher::LEFT, ['actor' => $pseudonym, 'grantee' => $pseudonym, 'grantee_type' => 'user', 'role' => 'viewer']], [$row['reader'], $row['subject'], $row['parameters']]);
		$this->assertSame([], $this->naming($this->eve));
		$this->assertSame([$pseudonym . ' gave up access to NF-EA 100'], $this->subjects(self::OWNER));
	}

	/** A mail Anna has not been sent yet names Eve as who did it and as the grantee; it names the pseudonym once Eve is erased. */
	public function testAQueuedMailLosesTheUid(): void {
		$vehicle = $this->vehicle();
		$this->mailTo(self::OWNER, AccessSetting::TYPE);
		\OCP\Server::get(GrantService::class)->leave($this->eve, $vehicle->getUuid());
		$this->assertSame([[$this->eve, $this->eve]], array_map(static fn (array $mail): array => [$mail['actor'] ?? null, $mail['grantee'] ?? null], $this->queued(self::OWNER)), 'no mail was queued');

		\OCP\Server::get(IUserManager::class)->get($this->eve)?->delete();
		self::runActivityErasures($this->eve);

		[$mail] = $this->queued(self::OWNER);
		$this->assertStringStartsWith(ErasureService::PREFIX, (string)$mail['grantee']);
		$this->assertSame($mail['grantee'], $mail['actor'] ?? null);
		$this->assertSame([], $this->naming($this->eve));
	}

	/** Dora's reading is queued as a mail to Anna, which names Dora as who did it: once Dora is erased, it names her pseudonym. */
	public function testAQueuedMailLosesItsActor(): void {
		$vehicle = $this->vehicle();
		$this->mailTo(self::OWNER, EntrySetting::TYPE);
		$reading = $this->logReading($this->dora, $vehicle);
		$this->assertSame([$this->dora], array_column($this->queued(self::OWNER), 'actor'), 'no mail was queued');

		\OCP\Server::get(IUserManager::class)->get($this->dora)?->delete();
		self::runActivityErasures($this->dora);

		$pseudonym = \OCP\Server::get(OdoReadingMapper::class)->findAnyByUuid($reading)->getCreatedBy();
		$this->assertSame([$pseudonym], array_column($this->queued(self::OWNER), 'actor'));
		$this->assertSame([], $this->naming($this->dora));
	}

	/**
	 * A request that found Eve before she went publishes after the erasure: the late pass renames
	 * that row, the stream's and the mail's alike, under a pseudonym of its own.
	 */
	public function testARowPublishedDuringTheErasureIsRenamedByTheLatePass(): void {
		$vehicle = $this->vehicle();
		$this->mailTo(self::OWNER, AccessSetting::TYPE);
		\OCP\Server::get(GrantService::class)->leave($this->eve, $vehicle->getUuid());
		\OCP\Server::get(IUserManager::class)->get($this->eve)?->delete();
		self::runActivityErasures($this->eve);
		$first = self::activityRows($this->people())[0]['author'];

		\OCP\Server::get(Publisher::class)->publish($vehicle, Publisher::LEFT, ['grantee' => $this->eve, 'grantee_type' => Access::USER, 'role' => 'viewer'], $this->eve);
		$this->assertNotSame([], $this->naming($this->eve), 'the late row names nobody to rename');
		\OCP\Server::get(ErasureService::class)->again($this->eve);
		self::runActivityErasures($this->eve);

		$this->assertSame([], $this->naming($this->eve));
		$authors = array_values(array_unique(array_column(self::activityRows($this->people()), 'author')));
		$this->assertCount(2, $authors);
		$this->assertSame($first, $authors[0]);
		$this->assertStringStartsWith(ErasureService::PREFIX, $authors[1]);
		$this->assertNotSame($first, $authors[1]);
	}

	/**
	 * The deletion request asks the Activity tables only how far they reach, an index lookup, and
	 * renames nothing there: a busy driver's rows would take longer than a request may. The job
	 * renames them.
	 */
	public function testADeletionOnlyAsksHowFarTheActivityTablesReach(): void {
		$vehicle = $this->vehicle();
		$this->ghostsReading($vehicle);
		$prefix = \OCP\Server::get(IConfig::class)->getSystemValueString('dbtableprefix', 'oc_');

		$statements = self::statementsOf(static fn () => \OCP\Server::get(ErasureService::class)->erase(self::GHOST));

		$onActivity = array_values(array_filter($statements, static fn (string $sql): bool => preg_match('/\b' . preg_quote($prefix, '/') . 'activity(_mq)?\b/', $sql) === 1));
		$this->assertCount(2, $onActivity, implode("\n", $onActivity));
		foreach ($onActivity as $sql) {
			$this->assertMatchesRegularExpression('/^SELECT MAX\(/i', $sql);
		}
		$this->assertNotSame([], $this->naming(self::GHOST), 'the request renamed the Activity rows');

		self::runActivityErasures(self::GHOST);

		$this->assertSame([], $this->naming(self::GHOST));
	}

	/**
	 * The job's run fails after the account's reading was renamed. The hourly retry renames the
	 * account's rows under the reading's pseudonym, so the owner can still tell which entries in
	 * the stream are whose.
	 */
	public function testAnErasureFinishedLaterKeepsItsPseudonym(): void {
		$vehicle = $this->vehicle();
		$reading = $this->ghostsReading($vehicle);
		\OCP\Server::get(ErasureService::class)->erase(self::GHOST);
		try {
			$this->failingActivityPart()->run(self::GHOST);
			$this->fail('the Activity part did not fail');
		} catch (\RuntimeException) {
		}
		$pseudonym = \OCP\Server::get(OdoReadingMapper::class)->findAnyByUuid($reading)->getCreatedBy();
		$this->assertStringStartsWith(ErasureService::PREFIX, $pseudonym);
		$this->assertNotSame([], $this->naming(self::GHOST), 'the Activity part left nothing to finish');
		$this->assertSame([1], array_column(\OCP\Server::get(Pending::class)->activity(self::GHOST), 'failures'));

		// What PendingJob does for the ghost, and for no other erasure the instance has pending.
		\OCP\Server::get(ActivityErasure::class)->run(self::GHOST, ActivityErasure::TRIES);

		$this->assertSame([], $this->naming(self::GHOST));
		$rows = self::activityRows($this->people());
		$this->assertSame([$pseudonym], array_values(array_unique(array_column($rows, 'author'))));
		$this->assertSame([$pseudonym], $this->actorsOf([$reading]));
		$this->assertSame([], \OCP\Server::get(Pending::class)->activity(self::GHOST));
	}

	/**
	 * A first erasure's Activity part still waits when an account made again under the uid is
	 * deleted: that may be another person, so their deletion renames under a pseudonym of its own.
	 * Each part renames only the rows that were there when its pass ran, so neither takes the
	 * other's.
	 */
	public function testANewDeletionOfTheUidDrawsItsOwnPseudonym(): void {
		$vehicle = $this->vehicle();
		$first = $this->ghostsReading($vehicle);
		\OCP\Server::get(ErasureService::class)->erase(self::GHOST);
		$second = $this->ghostsReading($vehicle);

		\OCP\Server::get(ErasureService::class)->erase(self::GHOST);
		self::runActivityErasures(self::GHOST);

		$readings = \OCP\Server::get(OdoReadingMapper::class);
		$pseudonyms = [$readings->findAnyByUuid($first)->getCreatedBy(), $readings->findAnyByUuid($second)->getCreatedBy()];
		$this->assertStringStartsWith(ErasureService::PREFIX, $pseudonyms[1]);
		$this->assertNotSame($pseudonyms[0], $pseudonyms[1]);
		$this->assertSame($pseudonyms, $this->actorsOf([$first, $second]));
		$this->assertSame([], $this->naming(self::GHOST));
	}

	/**
	 * A row written after the pass ran is no row of the erased person: an account made again
	 * under the uid wrote it, and keeps it.
	 */
	public function testTheJobLeavesTheRowsOfAnAccountMadeAgain(): void {
		$vehicle = $this->vehicle();
		$erased = $this->ghostsReading($vehicle);
		\OCP\Server::get(ErasureService::class)->erase(self::GHOST);
		$kept = $this->ghostsReading($vehicle);

		self::runActivityErasures(self::GHOST);

		$pseudonym = \OCP\Server::get(OdoReadingMapper::class)->findAnyByUuid($erased)->getCreatedBy();
		$this->assertSame([$pseudonym, self::GHOST], $this->actorsOf([$erased, $kept]));
	}

	/** A run cut short resumes at its cursor: the rows up to it are done, and are not read again. */
	public function testAKilledRunResumesFromItsCursor(): void {
		$vehicle = $this->vehicle();
		$done = $this->ghostsReading($vehicle);
		$cursor = max(array_column(self::copiesOf($done), 'activity_id'));
		$left = $this->ghostsReading($vehicle);
		\OCP\Server::get(ErasureService::class)->erase(self::GHOST);
		$pending = \OCP\Server::get(Pending::class);
		[$mark] = $pending->activity(self::GHOST);
		// As a run killed after its first batch leaves the mark: one batch here, as the rows are few.
		$pending->advance($mark['key'], 'activity', $cursor);

		self::runActivityErasures(self::GHOST);

		$pseudonym = \OCP\Server::get(OdoReadingMapper::class)->findAnyByUuid($left)->getCreatedBy();
		$this->assertSame([self::GHOST, $pseudonym], $this->actorsOf([$done, $left]));
	}

	/**
	 * A row published while the sweep ran can have its author renamed after the sweep read the
	 * actors. The next pass still finds the uid in its parameters.
	 */
	public function testARowWhoseAuthorWasRenamedFirstLosesItsActorToo(): void {
		$vehicle = $this->vehicle();
		$this->insertRow((int)$vehicle->getId(), 'nextfleet', ErasureService::PREFIX . 'k3x9', Publisher::ENTRY, ['actor' => $this->eve, 'kind' => 'odometer', 'entry' => 'a1'], EntrySetting::TYPE);

		\OCP\Server::get(IUserManager::class)->get($this->eve)?->delete();
		self::runActivityErasures($this->eve);

		$this->assertSame([], $this->naming($this->eve));
	}

	/**
	 * With the Activity app off at the deletion, it deletes none of Dora's copies; the erasure
	 * deletes NextFleet's, and renames her as an author. Once the app is on again, Anna's stream
	 * shows the pseudonym.
	 */
	public function testAnErasureWithTheActivityAppOffLeavesNoUid(): void {
		$vehicle = $this->vehicle();
		$this->mailTo($this->dora, EntrySetting::TYPE);
		$this->logReading(self::OWNER, $vehicle);
		$reading = $this->logReading($this->dora, $vehicle);
		$this->assertNotSame([], $this->queued($this->dora), 'no mail was queued for Dora');

		$apps = \OCP\Server::get(IAppManager::class);
		$apps->disableApp('activity');
		try {
			// Before the run: a run that deleted her and then failed leaves her cached too.
			$this->deletedElsewhere[] = $this->dora;
			self::inAnotherProcess([], 'user:delete', $this->dora);
		} finally {
			self::activityOnAgain(self::OWNER, self::$password);
		}
		self::runActivityErasures($this->dora);

		$pseudonym = \OCP\Server::get(OdoReadingMapper::class)->findAnyByUuid($reading)->getCreatedBy();
		$this->assertStringStartsWith(ErasureService::PREFIX, $pseudonym);
		$this->assertSame([], $this->naming($this->dora));
		$this->assertSame([], $this->queued($this->dora));
		$this->assertContains($pseudonym . ' logged an odometer reading for NF-EA 100', $this->subjects(self::OWNER));
	}

	/**
	 * Only the uid itself, and only where NextFleet names a person: a uid that begins with Eve's, a
	 * group named like her, a parameter that is no person, and another app's row all stay.
	 */
	public function testOnlyTheUidItselfIsRenamed(): void {
		$vehicle = $this->vehicle();
		$kept = [
			['nextfleet', $this->eve2, Publisher::LEFT, ['actor' => $this->eve2, 'grantee' => $this->eve2,'grantee_type' => Access::USER, 'role' => 'viewer']],
			['nextfleet', self::OWNER, Publisher::GIVEN, ['grantee' => $this->eve, 'grantee_type' => Access::GROUP, 'role' => 'viewer']],
			['nextfleet', self::OWNER, Publisher::ENTRY, ['kind' => 'odometer', 'entry' => $this->eve]],
			['files', $this->eve, 'shared_with_by', ['grantee' => $this->eve, 'grantee_type' => Access::USER]],
		];
		foreach ($kept as [$app, $author, $subject, $parameters]) {
			$this->insertRow((int)$vehicle->getId(), $app, $author, $subject, $parameters);
		}

		\OCP\Server::get(IUserManager::class)->get($this->eve)?->delete();
		self::runActivityErasures($this->eve);

		$this->assertSame($kept, $this->ownersRows());
	}

	/**
	 * The sweep reads a row only where NextFleet writes a person: a row the account wrote, and an
	 * access row. Eve as the grantee of a row of another type is nowhere NextFleet puts her, and
	 * the sweep does not read that row: it would read every row otherwise.
	 */
	public function testOnlyARowTheAccountWroteOrAnAccessRowIsRead(): void {
		$vehicle = $this->vehicle();
		$kept = [
			['nextfleet', self::OWNER, Publisher::ENTRY, ['actor' => self::OWNER, 'grantee' => $this->eve, 'grantee_type' => Access::USER]],
		];
		foreach ($kept as [$app, $author, $subject, $parameters]) {
			$this->insertRow((int)$vehicle->getId(), $app, $author, $subject, $parameters, EntrySetting::TYPE);
		}
		$this->insertMail((int)$vehicle->getId(), EntrySetting::TYPE, ['actor' => self::OWNER, 'grantee' => $this->eve, 'grantee_type' => Access::USER]);

		\OCP\Server::get(IUserManager::class)->get($this->eve)?->delete();
		self::runActivityErasures($this->eve);

		$this->assertSame($kept, $this->ownersRows());
		$this->assertSame([['actor' => self::OWNER, 'grantee' => $this->eve, 'grantee_type' => Access::USER]], $this->queued(self::OWNER));
	}

	/** Anna's car, which Ben and Eve view and Dora drives; no row yet. */
	private function vehicle(): Vehicle {
		$vehicle = \OCP\Server::get(VehicleService::class)->create(self::OWNER, ['plate' => 'NF-EA 100']);
		$this->vehicleIds[] = (int)$vehicle->getId();
		foreach ([self::BEN => 'viewer', $this->dora => 'driver', $this->eve => 'viewer'] as $grantee => $role) {
			$grant = new Access();
			$grant->setVehicleId((int)$vehicle->getId());
			$grant->setGrantee($grantee);
			$grant->setGranteeType(Access::USER);
			$grant->setRole($role);
			$grant->setCreatedBy(self::OWNER);
			\OCP\Server::get(AccessMapper::class)->insert($grant);
		}

		return $vehicle;
	}

	/**
	 * A reading by an account that is gone already, and its row: what a deletion leaves for its
	 * erasure, without the deletion's own erasure.
	 *
	 * @return string the reading's uuid
	 */
	private function ghostsReading(Vehicle $vehicle): string {
		$reading = new OdoReading();
		$reading->setVehicleId((int)$vehicle->getId());
		$reading->setCreatedBy(self::GHOST);
		$reading->setReadAt(1_750_000_000);
		$reading->setReadAtOff(0);
		$reading->setValue(12000);
		$reading->setKind(OdoReading::READING);
		$reading->setOrigin(OdometerService::OBSERVED);
		$reading->setSourceType(OdoReading::MANUAL);
		$uuid = \OCP\Server::get(OdoReadingMapper::class)->insert($reading)->getUuid();
		\OCP\Server::get(Publisher::class)->publish($vehicle, Publisher::ENTRY, ['kind' => 'odometer', 'entry' => $uuid], self::GHOST);

		return $uuid;
	}

	/**
	 * Runs the Activity part of these accounts' erasures as cron does, and no other erasure's the
	 * instance has queued.
	 */
	private static function runActivityErasures(string ...$uids): void {
		$jobs = \OCP\Server::get(IJobList::class);
		$ran = 0;
		foreach ($jobs->getJobsIterator(ActivityErasureJob::class, null, 0) as $job) {
			if (in_array(((array)$job->getArgument())['uid'] ?? null, $uids, true)) {
				$job->start($jobs);
				$ran++;
			}
		}
		self::assertGreaterThan(0, $ran, 'no Activity part of these erasures was queued');
	}

	/**
	 * The copies in the stream of the row of an entry.
	 *
	 * @return list<array{activity_id: int}>
	 */
	private static function copiesOf(string $entry): array {
		$db = \OCP\Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->select('activity_id')->from('activity')
			->where($qb->expr()->eq('app', $qb->createNamedParameter(Application::APP_ID)))
			->andWhere($qb->expr()->like('subjectparams', $qb->createNamedParameter('%' . $db->escapeLikeParameter((string)json_encode($entry)) . '%')));

		return array_map(static fn (array $row): array => ['activity_id' => (int)$row['activity_id']], $qb->executeQuery()->fetchAll());
	}

	/** The Activity part as the container builds it, but each batch fails. */
	private function failingActivityPart(): ActivityErasure {
		$failing = new class(\OCP\Server::get(IDBConnection::class)) extends Erasure {
			public function batch(string $table, string $uid, string $pseudonym, int $after, int $bound): int {
				throw new \RuntimeException('the activity table is locked');
			}
		};

		return new ActivityErasure($failing, \OCP\Server::get(Pending::class), \OCP\Server::get(IJobList::class), \OCP\Server::get(LoggerInterface::class));
	}

	/**
	 * The NextFleet rows of the ghost's readings in the stream, by reading: the actor of each.
	 *
	 * @param list<string> $readings
	 * @return list<mixed>
	 */
	private function actorsOf(array $readings): array {
		$actors = [];
		foreach ($readings as $reading) {
			$named = array_values(array_unique(array_map(
				static fn (array $row): mixed => $row['parameters']['actor'] ?? null,
				array_filter(self::activityRows($this->people()), static fn (array $row): bool => ($row['parameters']['entry'] ?? null) === $reading),
			)));
			$this->assertCount(1, $named, 'the copies of one row name different actors');
			$actors[] = $named[0];
		}

		return $actors;
	}

	/** @return string the reading's uuid */
	private function logReading(string $uid, Vehicle $vehicle): string {
		return \OCP\Server::get(OdometerService::class)->record($uid, $vehicle->getUuid(), ['read_at' => 1_750_000_000, 'read_at_off' => 120, 'value' => random_int(1000, 9000)])->getUuid();
	}

	/** Mail for the type, sent at once: the Activity app queues a row for it until then. */
	private function mailTo(string $uid, string $type): void {
		$config = \OCP\Server::get(IConfig::class);
		$config->setUserValue($uid, 'activity', 'notify_email_' . $type, '1');
		$config->setUserValue($uid, 'activity', 'notify_setting_batchtime', '0');
	}

	/**
	 * The parameters of the NextFleet mails queued for the reader.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function queued(string $reader): array {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('amq_subjectparams')->from('activity_mq')
			->where($qb->expr()->eq('amq_appid', $qb->createNamedParameter(Application::APP_ID)))
			->andWhere($qb->expr()->eq('amq_affecteduser', $qb->createNamedParameter($reader)))
			->orderBy('mail_id');

		return array_map(static fn (mixed $json): array => (array)json_decode((string)$json, true), $qb->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
	}

	/**
	 * Every place a NextFleet row in either table holds the uid: as the reader, the author, or a
	 * value of its parameters.
	 *
	 * @return list<string>
	 */
	private function naming(string $uid): array {
		$db = \OCP\Server::get(IDBConnection::class);
		$found = [];
		$tables = [
			'activity' => ['app', ['affecteduser', 'user'], 'subjectparams'],
			'activity_mq' => ['amq_appid', ['amq_affecteduser'], 'amq_subjectparams'],
		];
		foreach ($tables as $table => [$app, $people, $parameters]) {
			$qb = $db->getQueryBuilder();
			$qb->select(...[...$people, $parameters])->from($table)
				->where($qb->expr()->eq($app, $qb->createNamedParameter(Application::APP_ID)));
			$result = $qb->executeQuery();
			while (($row = $result->fetch()) !== false) {
				foreach ($people as $column) {
					if ($row[$column] === $uid) {
						$found[] = $table . '.' . $column;
					}
				}
				$decoded = (array)json_decode((string)$row[$parameters], true);
				array_walk_recursive($decoded, static function (mixed $value) use ($uid, $table, $parameters, &$found): void {
					if ($value === $uid) {
						$found[] = $table . '.' . $parameters;
					}
				});
			}
			$result->closeCursor();
		}

		return $found;
	}

	/**
	 * A row for Anna as another write would leave it.
	 *
	 * @param array<string, string> $parameters
	 */
	private function insertRow(int $vehicleId, string $app, string $author, string $subject, array $parameters, string $type = AccessSetting::TYPE): void {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->insert('activity')->values([
			'timestamp' => $qb->createNamedParameter(1_750_000_000, $qb::PARAM_INT),
			'priority' => $qb->createNamedParameter(30, $qb::PARAM_INT),
			'type' => $qb->createNamedParameter($app === 'files' ? 'shared' : $type),
			'user' => $qb->createNamedParameter($author),
			'affecteduser' => $qb->createNamedParameter(self::OWNER),
			'app' => $qb->createNamedParameter($app),
			'subject' => $qb->createNamedParameter($subject),
			'subjectparams' => $qb->createNamedParameter(json_encode($parameters)),
			'message' => $qb->createNamedParameter(''),
			'messageparams' => $qb->createNamedParameter('[]'),
			'file' => $qb->createNamedParameter(''),
			'link' => $qb->createNamedParameter(''),
			'object_type' => $qb->createNamedParameter($app === 'files' ? 'files' : Publisher::OBJECT),
			'object_id' => $qb->createNamedParameter($vehicleId, $qb::PARAM_INT),
		]);
		$qb->executeStatement();
	}

	/**
	 * A mail queued for Anna, as the Activity app queues one.
	 *
	 * @param array<string, string> $parameters
	 */
	private function insertMail(int $vehicleId, string $type, array $parameters): void {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->insert('activity_mq')->values([
			'amq_timestamp' => $qb->createNamedParameter(1_750_000_000, $qb::PARAM_INT),
			'amq_latest_send' => $qb->createNamedParameter(1_750_000_000, $qb::PARAM_INT),
			'amq_type' => $qb->createNamedParameter($type),
			'amq_affecteduser' => $qb->createNamedParameter(self::OWNER),
			'amq_appid' => $qb->createNamedParameter(Application::APP_ID),
			'amq_subject' => $qb->createNamedParameter(Publisher::ENTRY),
			'amq_subjectparams' => $qb->createNamedParameter(json_encode($parameters)),
			'object_type' => $qb->createNamedParameter(Publisher::OBJECT),
			'object_id' => $qb->createNamedParameter($vehicleId, $qb::PARAM_INT),
		]);
		$qb->executeStatement();
	}

	/**
	 * Anna's rows of either app: app, author, subject, parameters.
	 *
	 * @return list<array{string, string, string, array<string, mixed>}>
	 */
	private function ownersRows(): array {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('app', 'user', 'subject', 'subjectparams')->from('activity')
			->where($qb->expr()->in('app', $qb->createNamedParameter(['nextfleet', 'files'], $qb::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->eq('affecteduser', $qb->createNamedParameter(self::OWNER)))
			->orderBy('activity_id');
		$rows = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$rows[] = [(string)$row['app'], (string)$row['user'], (string)$row['subject'], (array)json_decode((string)$row['subjectparams'], true)];
		}

		return $rows;
	}

	/** @return list<string> the reader's stream, newest first */
	private function subjects(string $uid): array {
		return array_column(self::activityStream($uid, self::$password), 'subject');
	}
}
