<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\Db\Outage;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Exception\AccessDeniedException;
use OCA\NextFleet\Exception\OutageConflictException;
use OCA\NextFleet\Exception\RefusedException;
use OCA\NextFleet\Exception\StaleUpdateException;
use OCA\NextFleet\Service\Account\GrantService;
use OCA\NextFleet\Service\Entries\OutageService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The owner and the managers say whether a vehicle can be used now, and whoever sees the vehicle
 * reads it (CONTEXT.md, Status and Outage).
 *
 * It writes to the instance it runs against (docs/development.md#testing).
 */
class OutageTest extends TestCase {
	use CountsQueries;

	/** Not an account: `user_id` is a string column with no key on it. */
	private const OWNER = 'nextfleet-test-otg-owner';
	/** Accounts, since a grantee has to exist on the instance. */
	private const MANAGER = 'nextfleet-test-otg-manager';
	private const DRIVER = 'nextfleet-test-otg-driver';
	private const VIEWER = 'nextfleet-test-otg-viewer';
	private const STRANGER = 'nextfleet-test-otg-stranger';
	private const DAY = 86400;

	private OutageService $outages;
	private VehicleService $vehicles;

	public static function setUpBeforeClass(): void {
		$users = Server::get(IUserManager::class);
		foreach ([self::MANAGER, self::DRIVER, self::VIEWER] as $uid) {
			$users->get($uid)?->delete();
			$users->createUser($uid, bin2hex(random_bytes(16)));
		}
	}

	public static function tearDownAfterClass(): void {
		foreach ([self::MANAGER, self::DRIVER, self::VIEWER] as $uid) {
			Server::get(IUserManager::class)->get($uid)?->delete();
		}
	}

	protected function setUp(): void {
		$this->outages = Server::get(OutageService::class);
		$this->vehicles = Server::get(VehicleService::class);
		$this->forget();
	}

	protected function tearDown(): void {
		$this->forget();
	}

	private function forget(): void {
		$db = Server::get(IDBConnection::class);
		$tables = [
			'fleet_outages' => 'created_by',
			'fleet_access' => 'created_by',
			'fleet_reminder_recipients' => 'created_by',
			'fleet_vehicles' => 'user_id',
		];
		foreach ($tables as $table => $column) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter(
				[self::OWNER, self::MANAGER, self::DRIVER, self::VIEWER],
				$qb::PARAM_STR_ARRAY,
			)));
			$qb->executeStatement();
		}
	}

	public function testANewVehicleIsReady(): void {
		$this->assertNull($this->statusOf($this->vehicle()));
	}

	public function testTheOwnerSendsTheVehicleToTheWorkshop(): void {
		$vehicle = $this->vehicle();
		$before = time();

		$made = $this->outages->set(self::OWNER, $vehicle->getUuid(), [
			'status' => 'workshop', 'started_at_off' => 120, 'expected_back' => '2031-03-04', 'workshop' => 'Müller', 'note' => 'Gearbox',
		]);

		$this->assertSame(
			['workshop', 120, '2031-03-04', 'Müller', 'Gearbox', null, self::OWNER, null],
			[$made['status'], $made['started_at_off'], $made['expected_back'], $made['workshop'], $made['note'], $made['ended_at'], $made['created_by'], $made['ended_by']],
		);
		$this->assertGreaterThanOrEqual($before, $made['started_at'], 'left out, the start is now');
		$this->assertLessThanOrEqual(time(), $made['started_at']);
		$this->assertSame([
			'outage' => $made['uuid'],
			'value' => 'workshop',
			'started_at' => $made['started_at'],
			'started_at_off' => 120,
			'started_at_tz' => null,
			'expected_back' => '2031-03-04',
			'workshop' => 'Müller',
			'note' => 'Gearbox',
			'updated_at' => $made['updated_at'],
		], $this->statusOf($vehicle));
	}

	/** A Defective vehicle is at no workshop and has no day it is expected back. */
	public function testDefectiveKeepsTheNoteAlone(): void {
		$vehicle = $this->vehicle();

		$made = $this->set($vehicle, 'defective', ['expected_back' => '2031-03-04', 'workshop' => 'Müller', 'note' => 'No brakes']);

		$this->assertSame([null, null, 'No brakes'], [$made['expected_back'], $made['workshop'], $made['note']]);
	}

	/** Every field but the Status is optional, the note of a Defective one too. */
	public function testAStatusNeedsNoFieldOfItsOwn(): void {
		$this->assertNull($this->set($this->vehicle(), 'defective')['note']);
	}

	public function testReadyIsNoStatusToSet(): void {
		$vehicle = $this->vehicle();

		try {
			$this->set($vehicle, 'ready');
			$this->fail('taken');
		} catch (\InvalidArgumentException $e) {
			$this->assertStringContainsString('status', $e->getMessage());
		}
		$this->assertNull($this->statusOf($vehicle));
	}

	public function testAManagerSetsChangesAndEndsAStatus(): void {
		$vehicle = $this->vehicle();
		$this->grant($vehicle, self::MANAGER, 'manager');

		$made = $this->set($vehicle, 'workshop', by: self::MANAGER);
		$changed = $this->outages->update(self::MANAGER, $vehicle->getUuid(), $made['uuid'], $made['updated_at'], ['workshop' => 'Schulze']);
		$ended = $this->end($vehicle, $changed, by: self::MANAGER);

		$this->assertSame([self::MANAGER, self::MANAGER], [$ended['created_by'], $ended['ended_by']]);
		$this->assertNull($this->statusOf($vehicle));
	}

	/** @return iterable<string, array{string, string}> */
	public static function readers(): iterable {
		yield 'a driver' => [self::DRIVER, 'driver'];
		yield 'a viewer' => [self::VIEWER, 'viewer'];
	}

	/** The note included: the sheet says so to whoever writes it. */
	#[DataProvider('readers')]
	public function testADriverOrAViewerReadsTheStatusAndWritesNone(string $uid, string $role): void {
		$vehicle = $this->vehicle();
		$this->grant($vehicle, $uid, $role);
		$made = $this->set($vehicle, 'defective', ['note' => 'No brakes']);

		$this->assertSame('No brakes', $this->statusOf($vehicle, $uid)['note'] ?? null);
		$this->assertSame([$made], $this->outages->list($uid, $vehicle->getUuid()));
		$this->assertDenied(fn () => $this->set($vehicle, 'workshop', ['replaces' => $made['uuid'], 'updated_at' => $made['updated_at']], $uid));
		$this->assertDenied(fn () => $this->outages->update($uid, $vehicle->getUuid(), $made['uuid'], $made['updated_at'], ['note' => 'Fine']));
		$this->assertDenied(fn () => $this->end($vehicle, $made, by: $uid));
		$this->assertSame([$made], $this->outages->list(self::OWNER, $vehicle->getUuid()));
	}

	public function testAStrangerReadsNoOutage(): void {
		$vehicle = $this->vehicle();
		$this->set($vehicle, 'defective');

		$this->assertDenied(fn () => $this->outages->list(self::STRANGER, $vehicle->getUuid()));
	}

	/** Whoever sets a Status without having seen the open one is told of it rather than ending it. */
	public function testAVehicleHasOneOpenOutage(): void {
		$vehicle = $this->vehicle();
		$open = $this->set($vehicle, 'defective');

		$this->assertConflict($open, fn () => $this->set($vehicle, 'workshop'));
		$this->assertSame([$open], $this->outages->list(self::OWNER, $vehicle->getUuid()));
	}

	/** Defective, then the workshop, is two rows that share a moment. */
	public function testASwitchEndsTheOneAndStartsTheOther(): void {
		$vehicle = $this->vehicle();
		$defective = $this->set($vehicle, 'defective', ['started_at' => time() - self::DAY]);
		$moment = time() - 3600;

		$workshop = $this->set($vehicle, 'workshop', ['replaces' => $defective['uuid'], 'updated_at' => $defective['updated_at'], 'started_at' => $moment, 'started_at_off' => 60]);

		$this->assertSame('workshop', $this->statusOf($vehicle)['value'] ?? null);
		[$newest, $before] = $this->outages->list(self::OWNER, $vehicle->getUuid());
		$this->assertSame($workshop, $newest);
		$this->assertSame(
			[$defective['uuid'], $moment, 60, self::OWNER],
			[$before['uuid'], $before['ended_at'], $before['ended_at_off'], $before['ended_by']],
		);
	}

	public function testASwitchOfAnOutageChangedSinceIsStale(): void {
		$vehicle = $this->vehicle();
		$defective = $this->set($vehicle, 'defective');
		$this->outages->update(self::OWNER, $vehicle->getUuid(), $defective['uuid'], $defective['updated_at'], ['note' => 'No brakes']);

		try {
			$this->set($vehicle, 'workshop', ['replaces' => $defective['uuid'], 'updated_at' => $defective['updated_at']]);
			$this->fail('switched');
		} catch (StaleUpdateException) {
		}
		$this->assertSame('defective', $this->statusOf($vehicle)['value'] ?? null);
		$this->assertCount(1, $this->outages->list(self::OWNER, $vehicle->getUuid()));
	}

	/** Ended meanwhile, the outage the switch names is not the open one any more. */
	public function testASwitchOfAnOutageEndedSinceIsStale(): void {
		$vehicle = $this->vehicle();
		$defective = $this->set($vehicle, 'defective');
		$ended = $this->end($vehicle, $defective);

		$this->expectException(StaleUpdateException::class);
		$this->set($vehicle, 'workshop', ['replaces' => $ended['uuid'], 'updated_at' => $ended['updated_at']]);
	}

	/** The same Status again is a change of the open row, not a second one. */
	public function testASwitchToTheSameStatusIsRefused(): void {
		$vehicle = $this->vehicle();
		$open = $this->set($vehicle, 'defective');

		$this->assertRefused(OutageService::SAME_STATUS, fn () => $this->set($vehicle, 'defective', ['replaces' => $open['uuid'], 'updated_at' => $open['updated_at']]));
	}

	public function testANewDayChangesTheOpenRowAndLeavesTheRest(): void {
		$vehicle = $this->vehicle();
		$made = $this->set($vehicle, 'workshop', ['expected_back' => '2031-03-04', 'workshop' => 'Müller', 'note' => 'Gearbox']);

		$changed = $this->outages->update(self::OWNER, $vehicle->getUuid(), $made['uuid'], $made['updated_at'], ['expected_back' => '2031-03-09']);

		$this->assertSame(['2031-03-09', 'Müller', 'Gearbox', $made['started_at']], [$changed['expected_back'], $changed['workshop'], $changed['note'], $changed['started_at']]);
		$this->assertSame([$changed], $this->outages->list(self::OWNER, $vehicle->getUuid()));
		$this->expectException(StaleUpdateException::class);
		$this->outages->update(self::OWNER, $vehicle->getUuid(), $made['uuid'], $made['updated_at'], ['expected_back' => null]);
	}

	/** The zone is what a later move across a summer-time change reads its offset from. */
	public function testAMovedStartKeepsItsZoneWhenNoneIsSent(): void {
		$vehicle = $this->vehicle();
		$noon = 1750000000;
		$made = $this->set($vehicle, 'defective', ['started_at' => $noon, 'started_at_off' => 120, 'started_at_tz' => 'Europe/Berlin']);

		$moved = $this->outages->update(self::OWNER, $vehicle->getUuid(), $made['uuid'], $made['updated_at'], ['started_at' => $noon - 3600, 'started_at_off' => 120]);

		$this->assertSame([$noon - 3600, 'Europe/Berlin'], [$moved['started_at'], $moved['started_at_tz']]);
	}

	public function testBackToReadyEndsTheOutageAtTheMomentNamed(): void {
		$vehicle = $this->vehicle();
		$made = $this->set($vehicle, 'workshop', ['started_at' => time() - self::DAY]);
		$moment = time() - 3600;

		$ended = $this->end($vehicle, $made, ['ended_at' => $moment, 'ended_at_off' => 60]);

		$this->assertSame([$moment, 60], [$ended['ended_at'], $ended['ended_at_off']]);
		$this->assertNull($this->statusOf($vehicle));
		$this->assertRefused(OutageService::ENDED, fn () => $this->end($vehicle, $ended));
	}

	public function testNeitherEndLiesInTheFuture(): void {
		$vehicle = $this->vehicle();
		$this->assertRefused(OutageService::IN_FUTURE, fn () => $this->set($vehicle, 'workshop', ['started_at' => time() + 3600]));
		$this->assertNull($this->statusOf($vehicle));

		$made = $this->set($vehicle, 'workshop');
		$this->assertRefused(OutageService::IN_FUTURE, fn () => $this->end($vehicle, $made, ['ended_at' => time() + 3600]));
		$this->assertRefused(OutageService::IN_FUTURE, fn () => $this->outages->update(self::OWNER, $vehicle->getUuid(), $made['uuid'], $made['updated_at'], ['started_at' => time() + 3600, 'started_at_off' => 120]));
		$this->assertSame([$made], $this->outages->list(self::OWNER, $vehicle->getUuid()));
	}

	public function testAnOutageDoesNotEndBeforeItStarts(): void {
		$vehicle = $this->vehicle();
		$made = $this->set($vehicle, 'workshop', ['started_at' => time() - 3600]);

		$this->assertRefused(OutageService::ENDS_BEFORE_START, fn () => $this->end($vehicle, $made, ['ended_at' => time() - 7200]));
	}

	/** Backdated into a stay that is over: the vehicle was out of use once then, not twice. */
	public function testOutagesNeverOverlap(): void {
		$vehicle = $this->vehicle();
		$end = time() - self::DAY;
		$past = $this->end($vehicle, $this->set($vehicle, 'workshop', ['started_at' => $end - self::DAY]), ['ended_at' => $end]);

		$this->assertConflict($past, fn () => $this->set($vehicle, 'defective', ['started_at' => $end - 1]));

		$next = $this->set($vehicle, 'defective', ['started_at' => $end]);
		$this->assertSame($end, $next['started_at'], 'two may share a moment, end to start');
		$this->assertConflict($past, fn () => $this->outages->update(self::OWNER, $vehicle->getUuid(), $next['uuid'], $next['updated_at'], ['started_at' => $end - 1, 'started_at_off' => 120]));
	}

	/** A switch cannot begin before the Outage it ends did. */
	public function testASwitchDoesNotStartBeforeTheOutageItEnds(): void {
		$vehicle = $this->vehicle();
		$open = $this->set($vehicle, 'defective', ['started_at' => time() - 3600]);

		$this->assertConflict($open, fn () => $this->set($vehicle, 'workshop', ['replaces' => $open['uuid'], 'updated_at' => $open['updated_at'], 'started_at' => time() - 7200]));
		$this->assertSame([$open], $this->outages->list(self::OWNER, $vehicle->getUuid()));
	}

	public function testALaidUpVehicleTakesAStatusAndADisposedOneDoesNot(): void {
		$this->assertSame('defective', $this->set($this->vehicle(['lifecycle' => Vehicle::LAID_UP]), 'defective')['status']);

		$sold = $this->vehicle(['lifecycle' => Vehicle::DISPOSED]);
		$this->assertRefused(OutageService::DISPOSED, fn () => $this->set($sold, 'defective'));
	}

	/**
	 * An outage is reached through its own vehicle only: a manager of one car writes to no other's.
	 *
	 * @dataProvider writesOfAnOutage
	 */
	public function testAnOutageOfAnotherVehicleIsNotFound(string $write): void {
		$theirs = $this->vehicle();
		$made = $this->set($theirs, 'defective');
		$mine = $this->vehicle();
		$this->grant($mine, self::MANAGER, 'manager');
		$arguments = [self::MANAGER, $mine->getUuid(), $made['uuid'], $made['updated_at']];

		try {
			match ($write) {
				'update' => $this->outages->update(...[...$arguments, ['note' => 'Mine']]),
				'end' => $this->outages->end(...[...$arguments, ['ended_at_off' => 120]]),
				'delete' => $this->outages->delete(...$arguments),
				'restore' => $this->outages->restore(...$arguments),
			};
			$this->fail('reached through another vehicle');
		} catch (\OCP\AppFramework\Db\DoesNotExistException) {
		}

		$this->assertSame($made, $this->outages->list(self::OWNER, $theirs->getUuid())[0]);
	}

	/** @return iterable<string, array{string}> */
	public static function writesOfAnOutage(): iterable {
		foreach (['update', 'end', 'delete', 'restore'] as $write) {
			yield $write => [$write];
		}
	}

	/** The fleet list names each vehicle's Status in one query, however many are out of use. */
	public function testAListReadsEveryStatusInOneQuery(): void {
		foreach (['defective', 'workshop', 'defective', 'workshop'] as $status) {
			$this->set($this->vehicle(), $status);
		}
		$this->vehicle();
		$statements = self::statementsOf(fn () => $this->vehicles->list(self::OWNER));

		$this->assertCount(1, preg_grep('/fleet_outages/', $statements));
		$values = array_map(static fn (Vehicle $vehicle): ?string => $vehicle->jsonSerialize()['status']['value'] ?? null, $this->vehicles->list(self::OWNER));
		sort($values);
		$this->assertSame([null, 'defective', 'defective', 'workshop', 'workshop'], $values);
	}

	/** A stay that is over is corrected where it was entered wrong; who ended it stays. */
	public function testAPastOutageIsChanged(): void {
		$vehicle = $this->vehicle();
		$this->grant($vehicle, self::MANAGER, 'manager');
		$end = time() - self::DAY;
		$past = $this->past($vehicle, $end - self::DAY, $end);

		$changed = $this->outages->update(self::MANAGER, $vehicle->getUuid(), $past['uuid'], $past['updated_at'], [
			'started_at' => $end - 7200, 'started_at_off' => 60, 'ended_at' => $end - 3600, 'ended_at_off' => 60, 'workshop' => 'Schulze', 'note' => 'Clutch',
		]);

		$this->assertSame(
			[$end - 7200, $end - 3600, 60, 'Schulze', 'Clutch', self::OWNER],
			[$changed['started_at'], $changed['ended_at'], $changed['ended_at_off'], $changed['workshop'], $changed['note'], $changed['ended_by']],
		);
		$this->assertSame([$changed], $this->outages->list(self::OWNER, $vehicle->getUuid()));
		$this->assertNull($this->statusOf($vehicle));
	}

	public function testAChangedEndObeysTheRulesOfAnEnd(): void {
		$vehicle = $this->vehicle();
		$end = time() - self::DAY;
		$past = $this->past($vehicle, $end - 3600, $end);
		$open = $this->set($vehicle, 'defective', ['started_at' => $end + 3600]);
		$change = fn (array $outage, mixed $at): array => $this->outages->update(self::OWNER, $vehicle->getUuid(), $outage['uuid'], $outage['updated_at'], ['ended_at' => $at, 'ended_at_off' => 120]);

		$this->assertConflict($open, fn () => $change($past, $end + 3601));
		$this->assertRefused(OutageService::ENDS_BEFORE_START, fn () => $change($past, $end - 3601));
		$this->assertRefused(OutageService::IN_FUTURE, fn () => $change($past, time() + 3600));
		// Reopening one is a new Status, and ending the open one is back to Ready.
		foreach ([[$past, null], [$open, time()]] as [$outage, $at]) {
			try {
				$change($outage, $at);
				$this->fail('changed');
			} catch (\InvalidArgumentException $e) {
				$this->assertStringContainsString('ended_at', $e->getMessage());
			}
		}
		$this->assertSame([$open, $past], $this->outages->list(self::OWNER, $vehicle->getUuid()));
		$this->assertSame($end + 3600, $change($past, $end + 3600)['ended_at'], 'two may share a moment, end to start');
	}

	public function testDeletingAPastOutageIsUndone(): void {
		$vehicle = $this->vehicle();
		$end = time() - self::DAY;
		$past = $this->past($vehicle, $end - self::DAY, $end);

		$deleted = $this->outages->delete(self::OWNER, $vehicle->getUuid(), $past['uuid'], $past['updated_at']);
		$this->assertSame([], $this->outages->list(self::OWNER, $vehicle->getUuid()));
		$again = $this->outages->delete(self::OWNER, $vehicle->getUuid(), $past['uuid'], $past['updated_at']);
		$this->assertSame($deleted, $again, 'a retried delete answers the row the first one left');

		$back = $this->outages->restore(self::OWNER, $vehicle->getUuid(), $past['uuid'], $deleted['updated_at']);
		$this->assertNull($back['deleted_at']);
		$this->assertSame([$back], $this->outages->list(self::OWNER, $vehicle->getUuid()));
		$this->expectException(StaleUpdateException::class);
		$this->outages->restore(self::OWNER, $vehicle->getUuid(), $past['uuid'], $deleted['updated_at']);
	}

	public function testDeletingTheOpenOutageMakesTheVehicleReadyAndItsUndoBringsTheStatusBack(): void {
		$vehicle = $this->vehicle();
		$open = $this->set($vehicle, 'defective');

		$deleted = $this->outages->delete(self::OWNER, $vehicle->getUuid(), $open['uuid'], $open['updated_at']);
		$this->assertNull($this->statusOf($vehicle));

		$this->outages->restore(self::OWNER, $vehicle->getUuid(), $open['uuid'], $deleted['updated_at']);
		$this->assertSame($open['uuid'], $this->statusOf($vehicle)['outage'] ?? null);
	}

	/** The time was given to another outage meanwhile, or a second one would be open. */
	public function testAnUndoThatWouldOverlapIsRefused(): void {
		$vehicle = $this->vehicle();
		$end = time() - self::DAY;
		$past = $this->past($vehicle, $end - self::DAY, $end);
		$deleted = $this->outages->delete(self::OWNER, $vehicle->getUuid(), $past['uuid'], $past['updated_at']);
		$open = $this->set($vehicle, 'defective', ['started_at' => $end - 1]);

		$this->assertConflict($open, fn () => $this->outages->restore(self::OWNER, $vehicle->getUuid(), $past['uuid'], $deleted['updated_at']));

		$gone = $this->outages->delete(self::OWNER, $vehicle->getUuid(), $open['uuid'], $open['updated_at']);
		$other = $this->set($vehicle, 'workshop');
		$this->assertConflict($other, fn () => $this->outages->restore(self::OWNER, $vehicle->getUuid(), $open['uuid'], $gone['updated_at']));
		$this->assertSame([$other], $this->outages->list(self::OWNER, $vehicle->getUuid()));
	}

	#[DataProvider('readers')]
	public function testADriverOrAViewerDeletesAndRestoresNone(string $uid, string $role): void {
		$vehicle = $this->vehicle();
		$this->grant($vehicle, $uid, $role);
		$made = $this->set($vehicle, 'defective');

		$this->assertDenied(fn () => $this->outages->delete($uid, $vehicle->getUuid(), $made['uuid'], $made['updated_at']));
		$deleted = $this->outages->delete(self::OWNER, $vehicle->getUuid(), $made['uuid'], $made['updated_at']);
		$this->assertDenied(fn () => $this->outages->restore($uid, $vehicle->getUuid(), $made['uuid'], $deleted['updated_at']));
	}

	/** The end is stated where the person who disposed of the vehicle lives; its request names no offset. */
	public function testDisposingOfTheVehicleEndsItsOpenOutage(): void {
		$vehicle = $this->vehicle();
		$this->grant($vehicle, self::MANAGER, 'manager');
		Server::get(IConfig::class)->setUserValue(self::MANAGER, 'core', 'timezone', 'Asia/Kolkata');
		$open = $this->set($vehicle, 'defective', ['started_at' => time() - 3600]);
		$before = time();

		$sold = $this->lifecycle($vehicle, Vehicle::DISPOSED, self::MANAGER);

		$this->assertNull($sold->jsonSerialize()['status']);
		[$ended] = $this->outages->list(self::OWNER, $vehicle->getUuid());
		$this->assertSame([$open['uuid'], 330, 'Asia/Kolkata', self::MANAGER], [$ended['uuid'], $ended['ended_at_off'], $ended['ended_at_tz'], $ended['ended_by']]);
		$this->assertGreaterThanOrEqual($before, $ended['ended_at']);

		$this->lifecycle($vehicle, Vehicle::ACTIVE);
		$this->assertNull($this->statusOf($vehicle), 'making it active again reopens nothing');
	}

	public function testLayingTheVehicleUpLeavesItsStatus(): void {
		$vehicle = $this->vehicle();
		$open = $this->set($vehicle, 'defective');

		$this->lifecycle($vehicle, Vehicle::LAID_UP);

		$this->assertSame($open['uuid'], $this->statusOf($vehicle)['outage'] ?? null);
	}

	/** A refused edit of the vehicle leaves the outage as it was. */
	public function testAStaleDisposalEndsNothing(): void {
		$vehicle = $this->vehicle();
		$open = $this->set($vehicle, 'defective');

		try {
			$this->vehicles->update(self::OWNER, $vehicle->getUuid(), $vehicle->getUpdatedAt() - 1, ['lifecycle' => Vehicle::DISPOSED]);
			$this->fail('written');
		} catch (StaleUpdateException) {
		}
		$this->assertSame([$open], $this->outages->list(self::OWNER, $vehicle->getUuid()));
	}

	/** Its history can still be corrected, but no undo gives it a Status. */
	public function testADisposedVehiclesHistoryIsCorrectedAndNoStatusComesBack(): void {
		$vehicle = $this->vehicle();
		$end = time() - self::DAY;
		$past = $this->past($vehicle, $end - 3600, $end);
		$open = $this->set($vehicle, 'defective');
		$gone = $this->outages->delete(self::OWNER, $vehicle->getUuid(), $open['uuid'], $open['updated_at']);
		$this->lifecycle($vehicle, Vehicle::DISPOSED);

		$changed = $this->outages->update(self::OWNER, $vehicle->getUuid(), $past['uuid'], $past['updated_at'], ['note' => 'Clutch']);
		$this->assertRefused(OutageService::DISPOSED, fn () => $this->outages->restore(self::OWNER, $vehicle->getUuid(), $open['uuid'], $gone['updated_at']));
		$deleted = $this->outages->delete(self::OWNER, $vehicle->getUuid(), $past['uuid'], $changed['updated_at']);
		$this->outages->restore(self::OWNER, $vehicle->getUuid(), $past['uuid'], $deleted['updated_at']);

		$this->assertSame([$past['uuid']], array_column($this->outages->list(self::OWNER, $vehicle->getUuid()), 'uuid'));
	}

	/** What its bookers were told stays the server's own, and names no account. */
	public function testToldStaysOffTheWire(): void {
		$made = $this->set($this->vehicle(), 'workshop');

		$this->assertArrayNotHasKey('told', $made);
	}

	/**
	 * A stay that is over.
	 *
	 * @return array<string, mixed>
	 */
	private function past(Vehicle $vehicle, int $from, int $to): array {
		return $this->end($vehicle, $this->set($vehicle, 'workshop', ['started_at' => $from]), ['ended_at' => $to]);
	}

	private function lifecycle(Vehicle $vehicle, string $lifecycle, string $by = self::OWNER): Vehicle {
		return $this->vehicles->update($by, $vehicle->getUuid(), $this->vehicles->find(self::OWNER, $vehicle->getUuid())->getUpdatedAt(), ['lifecycle' => $lifecycle]);
	}

	/** @param array<string, mixed> $fields */
	private function vehicle(array $fields = []): Vehicle {
		return $this->vehicles->create(self::OWNER, $fields + ['plate' => 'NF-OT 1']);
	}

	/**
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private function set(Vehicle $vehicle, string $status, array $fields = [], string $by = self::OWNER): array {
		return $this->outages->set($by, $vehicle->getUuid(), $fields + ['status' => $status, 'started_at_off' => 120]);
	}

	/**
	 * @param array<string, mixed> $outage
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private function end(Vehicle $vehicle, array $outage, array $fields = [], string $by = self::OWNER): array {
		return $this->outages->end($by, $vehicle->getUuid(), $outage['uuid'], $outage['updated_at'], $fields + ['ended_at_off' => 120]);
	}

	/** @return array<string, mixed>|null */
	private function statusOf(Vehicle $vehicle, string $reader = self::OWNER): ?array {
		return $this->vehicles->find($reader, $vehicle->getUuid())->jsonSerialize()['status'];
	}

	private function grant(Vehicle $vehicle, string $grantee, string $role): void {
		Server::get(GrantService::class)->grant(self::OWNER, $vehicle->getUuid(), ['grantee' => $grantee, 'grantee_type' => 'user', 'role' => $role]);
	}

	/** @param callable(): mixed $call */
	private function assertDenied(callable $call): void {
		$denied = false;
		try {
			$call();
		} catch (AccessDeniedException) {
			$denied = true;
		}
		$this->assertTrue($denied);
	}

	/** @param callable(): mixed $call */
	private function assertRefused(string $reason, callable $call): void {
		try {
			$call();
			$this->fail('not refused');
		} catch (RefusedException $e) {
			$this->assertSame($reason, $e->reason);
		}
	}

	/**
	 * @param array<string, mixed> $held the outage in the way, which the refusal names
	 * @param callable(): mixed $call
	 */
	private function assertConflict(array $held, callable $call): void {
		try {
			$call();
			$this->fail('no conflict');
		} catch (OutageConflictException $e) {
			$this->assertSame($held, $e->outage);
		}
	}
}
