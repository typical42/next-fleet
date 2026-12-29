<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Activity;

use OCA\NextFleet\Activity\AccessSetting;
use OCA\NextFleet\Activity\BookingSetting;
use OCA\NextFleet\Activity\EntrySetting;
use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\Activity\ReminderSetting;
use OCA\NextFleet\Activity\StatusSetting;
use OCA\NextFleet\BackgroundJob\SystemRowJob;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Entries\AfterCommit;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Tests\Stub\BulkActivityManager;
use OCA\NextFleet\Tests\Stub\SpyLogger;
use OCA\NextFleet\Tests\Stub\Untranslated;
use OCP\Activity\IEvent;
use OCP\Activity\IManager;
use OCP\Activity\ISetting;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

/**
 * Who gets a copy of an Activity Row, and when (CONTEXT.md, Activity Row).
 */
class PublisherTest extends TestCase {
	/** @var array<string, mixed> what the event was given, by setter */
	private array $set = [];
	/** @var list<array{list<string>, string}> each bulk publish: its readers and its setting's type */
	private array $bulk = [];
	/** @var list<string> each single publish's reader */
	private array $single = [];
	/** @var list<array{string, mixed}> each job queued: its class and argument */
	private array $jobs = [];
	private SpyLogger $logger;
	private AfterCommit $after;
	/** How often who sees the vehicle was looked up: a query per group grant, and its members. */
	private int $lookups = 0;
	/** @var list<string> who was removed from a group in another process, and whom Nextcloud's group cache still lists */
	private array $removed = [];

	protected function setUp(): void {
		$this->logger = new SpyLogger();
		$this->after = new AfterCommit($this->createMock(IDBConnection::class), $this->logger);
	}

	public function testEveryoneWhoSeesTheVehicleButTheActorGetsTheRow(): void {
		$this->publisher(['anna', 'ben', 'carl'])->publish(self::vehicle(), Publisher::BOOKED, ['booking' => 'b-1'], 'ben');

		$this->assertSame([[['anna', 'carl'], 'nextfleet_bookings']], $this->bulk);
		$this->assertSame('ben', $this->set['setAuthor']);
		$this->assertSame(['booking_made', ['actor' => 'ben', 'booking' => 'b-1']], $this->set['setSubject']);
		$this->assertSame(['nextfleet_vehicle', 5, 'v-uuid'], $this->set['setObject']);
		$this->assertSame('nextfleet', $this->set['setApp']);
		$this->assertSame(1_900_000_000, $this->set['setTimestamp']);
	}

	/**
	 * Nextcloud makes the session user the author of a row with none, so a change the system makes
	 * waits for a job, which runs with no session.
	 */
	public function testAChangeOfTheSystemIsLeftToAJob(): void {
		$this->publisher(['anna', 'ben'])->publish(self::vehicle(), Publisher::LAPSED, ['booking' => 'b-1'], null);

		$this->assertSame([], $this->bulk);
		$this->assertSame([[SystemRowJob::class, ['vehicle' => 5, 'rows' => [['booking_lapsed', ['booking' => 'b-1']]]]]], $this->jobs);
	}

	/** In AJAX and webcron mode a request runs one job: a revoke that ends many bookings queues one. */
	public function testTheSystemRowsOfOneWriteShareAJob(): void {
		$this->publisher(['anna', 'ben'])->publishBySystem(self::vehicle(), [
			[Publisher::LAPSED, ['booking' => 'b-1']],
			[Publisher::LAPSED, ['booking' => 'b-2']],
		]);

		$this->assertSame([[SystemRowJob::class, ['vehicle' => 5, 'rows' => [
			['booking_lapsed', ['booking' => 'b-1']],
			['booking_lapsed', ['booking' => 'b-2']],
		]]]], $this->jobs);
	}

	/** Nextcloud 31 refuses a job whose argument is over 4000 characters of JSON. */
	public function testManySystemRowsAreSplitIntoJobsNextcloudTakes(): void {
		$rows = [];
		for ($i = 0; $i < 60; $i++) {
			$rows[] = [Publisher::LAPSED, ['booking' => sprintf('0b6c5f0e-4a1d-4c55-9a7e-%012d', $i), 'starts_at' => 1_900_000_000, 'starts_at_off' => -36000, 'ends_at' => 1_900_086_400, 'ends_at_off' => -36000]];
		}

		$this->publisher(['anna'])->publishBySystem(self::vehicle(), $rows);

		$this->assertGreaterThan(1, count($this->jobs));
		foreach ($this->jobs as [$job, $argument]) {
			$this->assertSame(SystemRowJob::class, $job);
			$this->assertLessThanOrEqual(4000, strlen((string)json_encode($argument)));
			$this->assertSame(5, $argument['vehicle'] ?? null);
		}
		$this->assertSame($rows, array_merge(...array_map(static fn (array $job): array => $job[1]['rows'], $this->jobs)));
	}

	/** A job that cannot be queued costs the write's other jobs nothing. */
	public function testAJobThatCannotBeQueuedCostsTheOtherJobsNothing(): void {
		$rows = [];
		for ($i = 0; $i < 60; $i++) {
			$rows[] = [Publisher::LAPSED, ['booking' => sprintf('0b6c5f0e-4a1d-4c55-9a7e-%012d', $i), 'starts_at' => 1_900_000_000]];
		}

		$this->publisher(['anna'], queueFails: 1)->publishBySystem(self::vehicle(), $rows);

		$queued = array_merge(...array_map(static fn (array $job): array => $job[1]['rows'], $this->jobs));
		$this->assertNotSame([], $queued);
		$this->assertSame(array_slice($rows, -count($queued)), $queued, 'the rows after the first job');
		$this->assertCount(1, $this->logger->lines);
	}

	/**
	 * The job's row names nobody and leaves nobody out. It is stamped when the job runs: the stream
	 * pages by row id, so a row dated back would fall between two pages.
	 */
	public function testAChangeOfTheSystemGoesToEveryone(): void {
		$this->publisher(['anna', 'ben'])->publishQueued(self::vehicle(), [[Publisher::LAPSED, ['booking' => 'b-1']]]);

		$this->assertSame([[['anna', 'ben'], 'nextfleet_bookings']], $this->bulk);
		$this->assertSame('', $this->set['setAuthor']);
		$this->assertSame(['booking_lapsed', ['booking' => 'b-1']], $this->set['setSubject']);
		$this->assertSame(1_900_000_000, $this->set['setTimestamp']);
	}

	/** A job looks up who sees the vehicle once for all its rows. */
	public function testAJobLooksUpItsReadersOnce(): void {
		$this->publisher(['anna', 'ben'])->publishQueued(self::vehicle(), [
			[Publisher::LAPSED, ['booking' => 'b-1']],
			[Publisher::LAPSED, ['booking' => 'b-2']],
		]);

		$this->assertSame(1, $this->lookups);
		$this->assertSame([[['anna', 'ben'], 'nextfleet_bookings'], [['anna', 'ben'], 'nextfleet_bookings']], $this->bulk);
	}

	/** A row the job cannot publish is logged; the others are still published. */
	public function testAJobRowOfNoKnownSubjectCostsTheOthersNothing(): void {
		$this->publisher(['anna'])->publishQueued(self::vehicle(), [
			['booking_painted', ['booking' => 'b-1']],
			[Publisher::LAPSED, ['booking' => 'b-2']],
		]);

		$this->assertSame([[['anna'], 'nextfleet_bookings']], $this->bulk);
		$this->assertSame(LogLevel::ERROR, $this->logger->lines[0]['level'] ?? null);
	}

	/**
	 * The job may run in a worker that has lived for hours, and Nextcloud keeps each group's members
	 * for the life of the process: who was removed from a group since gets no copy.
	 */
	public function testAChangeOfTheSystemGoesToWhoSeesTheVehicleNow(): void {
		$this->removed = ['carl'];

		$this->publisher(['anna', 'ben'])->publishQueued(self::vehicle(), [[Publisher::LAPSED, ['booking' => 'b-1']]]);

		$this->assertSame([[['anna', 'ben'], 'nextfleet_bookings']], $this->bulk);
	}

	/** A row by someone is published in their request; only a change the system makes waits. */
	public function testARowBySomeoneQueuesNoJob(): void {
		$this->publisher(['anna', 'ben'])->publish(self::vehicle(), Publisher::BOOKED, ['booking' => 'b-1'], 'ben');

		$this->assertSame([], $this->jobs);
	}

	public function testAJobThatCannotBeQueuedIsLoggedAndTheWriteGoesOn(): void {
		$this->publisher(['anna'], queueFails: 1)->publish(self::vehicle(), Publisher::UNANSWERED, ['booking' => 'b-1'], null);

		$this->assertSame(LogLevel::ERROR, $this->logger->lines[0]['level'] ?? null);
		$this->assertInstanceOf(\RuntimeException::class, $this->logger->lines[0]['context']['exception'] ?? null);
	}

	public function testEachSubjectHasItsType(): void {
		$publisher = $this->publisher(['anna', 'ben']);
		$publisher->publish(self::vehicle(), Publisher::ENTRY, [], 'ben');
		$publisher->publish(self::vehicle(), Publisher::IMPORTED, [], 'ben');
		$publisher->publish(self::vehicle(), Publisher::SNOOZED, [], 'ben');
		$publisher->publish(self::vehicle(), Publisher::REVOKED, [], 'ben');
		$publisher->publish(self::vehicle(), Publisher::WORKSHOP, [], 'ben');
		$publisher->publish(self::vehicle(), Publisher::DEFECTIVE, [], 'ben');
		$publisher->publish(self::vehicle(), Publisher::READY, [], 'ben');

		$this->assertSame(['nextfleet_entries', 'nextfleet_entries', 'nextfleet_reminders', 'nextfleet_access', 'nextfleet_status', 'nextfleet_status', 'nextfleet_status'], array_column($this->bulk, 1));
	}

	/** An access row tells no more than "Who can see this vehicle" shows every holder, so it goes to every holder but the actor. */
	public function testAnAccessRowGoesToEveryoneWhoSeesTheVehicle(): void {
		$publisher = $this->publisher(['anna', 'ben', 'carl', 'dora']);

		$publisher->publish(self::vehicle(), Publisher::GIVEN, ['grantee' => 'ben', 'grantee_type' => 'user', 'role' => 'driver'], 'anna');
		$publisher->publish(self::vehicle(), Publisher::CHANGED, ['grantee' => 'crew', 'grantee_type' => 'group', 'role' => 'viewer'], 'anna');
		$publisher->publish(self::vehicle(), Publisher::LEFT, ['grantee' => 'erik', 'grantee_type' => 'user', 'role' => 'viewer'], 'erik');

		$this->assertSame([
			[['ben', 'carl', 'dora'], 'nextfleet_access'],
			[['ben', 'carl', 'dora'], 'nextfleet_access'],
			[['anna', 'ben', 'carl', 'dora'], 'nextfleet_access'],
		], $this->bulk);
	}

	/**
	 * Provider would skip another's expense for a reader without `costs`; a copy stored anyway
	 * would mail them an empty "There was some activity".
	 */
	public function testAnotherSExpenseGoesOnlyToWhoSeesTheCosts(): void {
		$publisher = $this->publisher(['anna', 'mia', 'vera', 'ben'], may: [
			'anna' => ['view', 'log', 'edit', 'delete', 'own', 'costs', 'take_now'],
			'mia' => ['view', 'log', 'edit', 'delete', 'costs', 'take_now'],
			'ben' => ['view', 'log', 'take_now'],
		]);

		$written = self::vehicle();
		$written->setMay(['view', 'log', 'take_now']);

		$publisher->publish($written, Publisher::ENTRY, ['kind' => 'expense', 'entry' => 'e-1'], 'ben');
		$this->assertSame(['view', 'log', 'take_now'], $written->getMay(), 'the writer\'s vehicle is left as it was');
		$publisher->publish(self::vehicle(), Publisher::IMPORTED, ['count' => 2, 'entries' => [['kind' => 'energy', 'uuid' => 'f-1'], ['kind' => 'expense', 'uuid' => 'e-2']]], 'ben');
		$publisher->publish(self::vehicle(), Publisher::ENTRY, ['kind' => 'energy', 'entry' => 'f-2'], 'ben');
		$publisher->publish(self::vehicle(), Publisher::IMPORTED, ['count' => 1, 'entries' => [['kind' => 'energy', 'uuid' => 'f-3']]], 'ben');

		$this->assertSame([['anna', 'mia'], ['anna', 'mia'], ['anna', 'mia', 'vera'], ['anna', 'mia', 'vera']], array_column($this->bulk, 0));
	}

	public function testNobodyLeftToTellPublishesNothing(): void {
		$this->publisher(['anna'])->publish(self::vehicle(), Publisher::BOOKED, [], 'anna');

		$this->assertSame([], $this->bulk);
	}

	/** Nextcloud 31 has no bulkPublish(): one row per reader. */
	public function testWithoutABulkPublishEachReaderIsPublishedAlone(): void {
		$this->publisher(['anna', 'ben', 'carl'], bulk: false)->publish(self::vehicle(), Publisher::BOOKED, [], 'ben');

		$this->assertSame(['anna', 'carl'], $this->single);
	}

	/**
	 * Each copy is written alone, so a failed one costs the readers after it nothing. The failures
	 * are one log line, however many readers a broken table fails.
	 */
	public function testWithoutABulkPublishAFailedCopyCostsTheOthersNothing(): void {
		$this->publisher(['anna', 'ben', 'carl', 'dora'], bulk: false, fails: true)->publish(self::vehicle(), Publisher::BOOKED, [], 'ben');

		$this->assertSame(['anna', 'carl', 'dora'], $this->single);
		$this->assertCount(1, $this->logger->lines);
		$this->assertSame(LogLevel::ERROR, $this->logger->lines[0]['level']);
		$this->assertSame(['anna', 'dora'], $this->logger->lines[0]['context']['readers'] ?? null);
		$this->assertSame(Publisher::BOOKED, $this->logger->lines[0]['context']['subject'] ?? null);
		$this->assertInstanceOf(\RuntimeException::class, $this->logger->lines[0]['context']['exception'] ?? null);
	}

	/** The readers are those who see the vehicle once the write committed. */
	public function testARowWaitsForTheCommit(): void {
		$publisher = $this->publisher(['anna', 'ben']);

		$this->after->run(function () use ($publisher): void {
			$publisher->publish(self::vehicle(), Publisher::BOOKED, [], 'ben');
			$this->assertSame([], $this->bulk);
		});

		$this->assertSame([[['anna'], 'nextfleet_bookings']], $this->bulk);
	}

	public function testAFailureIsLoggedAndTheWriteGoesOn(): void {
		$publisher = $this->publisher(['anna', 'ben'], fails: true);

		$publisher->publish(self::vehicle(), Publisher::BOOKED, [], 'ben');

		$this->assertSame(LogLevel::ERROR, $this->logger->lines[0]['level'] ?? null);
		$this->assertInstanceOf(\RuntimeException::class, $this->logger->lines[0]['context']['exception'] ?? null);
	}

	/** A caller that publishes inside its own transaction is a bug for the log, not a failed write. */
	public function testAPublishInsideAForeignTransactionIsLoggedAndTheWriteGoesOn(): void {
		$db = $this->createMock(IDBConnection::class);
		$db->method('inTransaction')->willReturn(true);
		$this->after = new AfterCommit($db, $this->logger);

		$this->publisher(['anna', 'ben'])->publish(self::vehicle(), Publisher::BOOKED, [], 'ben');

		$this->assertSame([], $this->bulk);
		$this->assertSame(LogLevel::ERROR, $this->logger->lines[0]['level'] ?? null);
		$this->assertInstanceOf(\LogicException::class, $this->logger->lines[0]['context']['exception'] ?? null);
	}

	/** With the Activity app off Nextcloud drops the row anyway; expanding every group for it would be waste. */
	public function testWithTheActivityAppOffNobodyIsLookedUp(): void {
		$this->publisher(['anna', 'ben'], activityOn: false)->publish(self::vehicle(), Publisher::BOOKED, [], 'ben');

		$this->assertSame(0, $this->lookups);
		$this->assertSame([], $this->bulk);
		$this->assertSame([], $this->logger->lines);
	}

	/** Nor does a change of the system queue a job that would find it off. */
	public function testWithTheActivityAppOffNoJobIsQueued(): void {
		$this->publisher(['anna', 'ben'], activityOn: false)->publish(self::vehicle(), Publisher::LAPSED, ['booking' => 'b-1'], null);

		$this->assertSame([], $this->jobs);
	}

	public function testASubjectItDoesNotKnowIsRefused(): void {
		$this->expectException(\InvalidArgumentException::class);

		$this->publisher(['anna'])->publish(self::vehicle(), 'booking_painted', [], 'ben');
	}

	private static function vehicle(): Vehicle {
		$vehicle = new Vehicle();
		$vehicle->setId(5);
		$vehicle->setUuid('v-uuid');
		$vehicle->setUserId('anna');

		return $vehicle;
	}

	/**
	 * @param list<string> $holders who holds `view` on the vehicle
	 * @param array<string, list<string>> $may what a holder may, if more than `view`
	 * @param int $queueFails how many jobs, the first ones, cannot be queued
	 */
	private function publisher(array $holders, bool $bulk = true, bool $fails = false, bool $activityOn = true, array $may = [], int $queueFails = 0): Publisher {
		$viewers = [];
		foreach ($holders as $uid) {
			$viewers[$uid] = $may[$uid] ?? [VehicleAccess::VIEW];
		}
		// Only who sees the vehicle is made up; what each may then decides as the gate does.
		$access = $this->getMockBuilder(VehicleAccess::class)
			->setConstructorArgs([$this->createMock(AccessMapper::class), $this->createMock(IUserManager::class), $this->createMock(IGroupManager::class)])
			->onlyMethods(['viewers', 'viewersNow'])
			->getMock();
		$access->method('viewers')->willReturnCallback(function () use ($viewers): array {
			$this->lookups++;

			return $viewers + array_fill_keys($this->removed, [VehicleAccess::VIEW]);
		});
		$access->method('viewersNow')->willReturnCallback(function () use ($viewers): array {
			$this->lookups++;

			return $viewers;
		});
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isInstalled')->willReturnCallback(static fn (string $app): bool => $app === 'activity' && $activityOn);
		/** @var IManager&MockObject $manager */
		$manager = $this->createMock($bulk ? BulkActivityManager::class : IManager::class);
		$manager->method('generateEvent')->willReturnCallback(fn (): IEvent => $this->event());
		if ($bulk) {
			$manager->method('bulkPublish')->willReturnCallback(function (IEvent $event, array $readers, ISetting $setting) use ($fails): void {
				if ($fails) {
					throw new \RuntimeException('the activity table is gone');
				}
				$this->bulk[] = [$readers, $setting->getIdentifier()];
			});
		}
		$manager->method('publish')->willReturnCallback(function () use ($fails): void {
			$reader = (string)$this->set['setAffectedUser'];
			$this->single[] = $reader;
			if ($fails && in_array($reader, ['anna', 'dora'], true)) {
				throw new \RuntimeException('a lock wait timeout');
			}
		});
		$jobs = $this->createMock(IJobList::class);
		$jobs->method('add')->willReturnCallback(function (string $job, mixed $argument) use (&$queueFails): void {
			if ($queueFails-- > 0) {
				throw new \RuntimeException('the jobs table is locked');
			}
			$this->jobs[] = [$job, $argument];
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_900_000_000);
		$l = new Untranslated();

		return new Publisher($manager, $apps, $access, $this->after, $jobs, $time, $this->logger,
			new BookingSetting($l), new EntrySetting($l), new ReminderSetting($l), new AccessSetting($l), new StatusSetting($l));
	}

	/** An event that remembers what it was given. */
	private function event(): IEvent {
		$event = $this->createMock(IEvent::class);
		foreach (['setApp', 'setType', 'setAffectedUser', 'setAuthor', 'setTimestamp', 'setSubject', 'setObject', 'setLink'] as $setter) {
			$event->method($setter)->willReturnCallback(function (mixed ...$arguments) use ($setter, $event): IEvent {
				$this->set[$setter] = count($arguments) === 1 ? $arguments[0] : $arguments;

				return $event;
			});
		}

		return $event;
	}
}
