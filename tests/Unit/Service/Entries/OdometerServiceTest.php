<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Entries;

use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Db\OdoReadingMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Exception\AccessDeniedException;
use OCA\NextFleet\Exception\UnitsChangedException;
use OCA\NextFleet\Service\Entries\OdometerService;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The six rules of docs/architecture.md#odometer-rules: what a Reading is worth against the ones
 * around it, and what the vehicle then shows.
 */
class OdometerServiceTest extends TestCase {
	private const VEHICLE = '0195e2f1-0000-4000-8000-000000000001';
	private const OWNER = 'alice';
	private const DRIVER = 'carol';
	private const STRANGER = 'bob';

	/** The readings the mapper stands for, in insertion order. @var list<OdoReading> */
	private array $rows = [];
	private int $nextId = 1;
	private ?int $cached = null;
	private ?int $cachedSecond = null;
	/** What the vehicle counts beside its kilometres: null, or `h`. */
	private ?string $secondUnit = null;
	/** Every read, write and transaction boundary, in the order they happened. @var list<string> */
	private array $calls = [];

	private OdoReadingMapper&MockObject $readings;
	private VehicleMapper&MockObject $vehicles;
	private VehicleGate&MockObject $gate;
	private IDBConnection&MockObject $db;

	protected function setUp(): void {
		$this->rows = [];
		$this->nextId = 1;
		$this->cached = null;
		$this->cachedSecond = null;
		$this->secondUnit = null;
		$this->calls = [];

		// A store, not an expectation: every rule reads a Reading back against its neighbours.
		$this->readings = $this->createMock(OdoReadingMapper::class);
		$this->readings->method('insert')->willReturnCallback(function (OdoReading $reading): OdoReading {
			// Ids as the base mapper gives them (BaseMapperTest), or two readings look alike.
			$reading->setId($this->nextId);
			$reading->setUuid('0195e2f1-0000-4000-8000-00000000000' . $this->nextId++);
			$this->rows[] = $reading;
			$this->calls[] = 'reading';

			return $reading;
		});
		$this->readings->method('flag')->willReturnCallback(
			static function (OdoReading $reading, bool $flagged): void {
				$reading->setFlagged($flagged);
			},
		);
		$this->readings->method('findAllForVehicle')->willReturnCallback(
			fn (int $vehicleId): array => $this->ordered($vehicleId),
		);
		$this->readings->method('findChain')->willReturnCallback(function (int $vehicleId, string $counter): array {
			$this->calls[] = 'chain read';

			return $this->ordered($vehicleId, $counter);
		});
		$this->readings->method('findNewestAtOrBefore')->willReturnCallback(
			function (int $vehicleId, string $counter, int $readAt): ?OdoReading {
				$this->calls[] = 'base read';
				$earlier = array_filter(
					$this->ordered($vehicleId, $counter),
					static fn (OdoReading $reading): bool => $reading->getReadAt() <= $readAt,
				);

				return $earlier === [] ? null : end($earlier);
			},
		);

		$this->vehicles = $this->createMock(VehicleMapper::class);
		$this->vehicles->method('cacheOdoValue')
			->willReturnCallback(function (int $vehicleId, ?int $value): void {
				$this->cached = $value;
				$this->calls[] = 'cache';
			});
		$this->vehicles->method('cacheSecondValue')
			->willReturnCallback(function (int $vehicleId, ?int $value): void {
				$this->cachedSecond = $value;
			});
		$this->vehicles->method('hold')->willReturnCallback(function (): void {
			$this->calls[] = 'hold';
		});
		// A unit change committed before the hold, read again under it.
		$this->vehicles->method('holdUnits')->willReturnCallback(function (Vehicle $vehicle): void {
			$this->calls[] = 'hold';
			$vehicle->setOdoUnit('mi');
		});

		$this->db = $this->createMock(IDBConnection::class);
		$this->db->method('beginTransaction')->willReturnCallback(function (): void {
			$this->calls[] = 'begin';
		});
		$this->db->method('commit')->willReturnCallback(function (): void {
			$this->calls[] = 'commit';
		});

		// Who reaches which vehicle is VehicleAccessTest's; these tests state which operation the
		// odometer asks the gate for.
		$this->gate = $this->createMock(VehicleGate::class);
		$this->gate->method('reach')->willReturnCallback(
			function (string $userId, string $operation): Vehicle {
				$allowed = match ($userId) {
					self::OWNER => true,
					self::DRIVER => $operation === VehicleAccess::VIEW,
					default => false,
				};
				if (!$allowed) {
					throw new AccessDeniedException();
				}

				return $this->vehicle();
			},
		);
	}

	private function service(): OdometerService {
		return new OdometerService($this->readings, $this->vehicles, $this->gate, $this->db, $this->createMock(Publisher::class));
	}

	private function vehicle(): Vehicle {
		return Vehicle::fromRow([
			'id' => 7,
			'uuid' => self::VEHICLE,
			'user_id' => self::OWNER,
			'odo_unit' => 'km',
			'second_unit' => $this->secondUnit,
			'updated_at' => 1750000000,
		]);
	}

	/**
	 * Readings come back in `(read_at, id)` order, which is the mapper's contract
	 * (OdometerTest checks the query itself keeps it), and on one counter when one is named.
	 *
	 * @return list<OdoReading>
	 */
	private function ordered(int $vehicleId, ?string $counter = null): array {
		$rows = array_values(array_filter(
			$this->rows,
			static fn (OdoReading $reading): bool => $reading->getVehicleId() === $vehicleId
				&& ($counter === null || $reading->getCounter() === $counter),
		));
		usort($rows, static fn (OdoReading $a, OdoReading $b): int
			=> [$a->getReadAt(), $a->getId()] <=> [$b->getReadAt(), $b->getId()]);

		return $rows;
	}

	/**
	 * The plain case, and rule 2 with it: a number somebody read off the counter is observed, and
	 * the vehicle caches it rather than counting anything up.
	 */
	public function testANumberOffTheCounterIsWhatTheVehicleThenShows(): void {
		$reading = $this->service()->record(self::OWNER, self::VEHICLE, [
			'read_at' => 1750000000,
			'read_at_off' => 120,
			'value' => '120450',
		]);

		$this->assertSame(120450, $reading->getValue());
		$this->assertSame('observed', $reading->getOrigin());
		$this->assertFalse($reading->getFlagged());
		$this->assertSame(120450, $this->cached);
	}

	/**
	 * Rule 3: cluster swaps and imports really do reset the counter, and the app cannot tell one
	 * from a typo - so the row is saved, flagged, and the timeline asks.
	 */
	public function testAReadingThatWentBackwardsIsFlaggedAndNotRefused(): void {
		$service = $this->service();
		$service->record(self::OWNER, self::VEHICLE, $this->at(1750000000, 120450));

		$back = $service->record(self::OWNER, self::VEHICLE, $this->at(1750086400, 4200));

		$this->assertTrue($back->getFlagged());
		$this->assertSame(4200, $back->getValue());
		// The counter is what the counter says, flag or no flag (rule 2).
		$this->assertSame(4200, $this->cached);
	}

	/**
	 * Rule 6: a driver who knows the distance and not the counter leaves the number out, and the
	 * Reading is computed from the last one - marked as computed, because consumption may not
	 * rest on it.
	 */
	public function testADistanceInsteadOfANumberDerivesTheReading(): void {
		$service = $this->service();
		$service->record(self::OWNER, self::VEHICLE, $this->at(1750000000, 120450));

		$derived = $service->record(self::OWNER, self::VEHICLE, [
			'read_at' => 1750086400,
			'read_at_off' => 120,
			'distance' => '137',
		]);

		$this->assertSame(120587, $derived->getValue());
		$this->assertSame(OdometerService::DERIVED, $derived->getOrigin());
		$this->assertFalse($derived->getFlagged());
		$this->assertSame(120587, $this->cached);
	}

	/**
	 * The other half of rule 6: a number somebody actually read wins over the ones the app
	 * computed, so the derived rows it contradicts are flagged - never silently corrected, and
	 * never at the cost of flagging the one row that is certainly right.
	 */
	public function testAnObservedReadingBeatsTheDerivedChainItContradicts(): void {
		$service = $this->service();
		$service->record(self::OWNER, self::VEHICLE, $this->at(1750000000, 120000));
		$service->record(self::OWNER, self::VEHICLE, $this->drove(1750086400, 400));
		$service->record(self::OWNER, self::VEHICLE, $this->drove(1750172800, 400));

		$observed = $service->record(self::OWNER, self::VEHICLE, $this->at(1750259200, 120300));

		$this->assertFalse($observed->getFlagged());
		$this->assertSame(
			[120000 => false, 120400 => true, 120800 => true, 120300 => false],
			$this->chain($service),
		);
		$this->assertSame(120300, $this->cached);
	}

	/**
	 * Rules 3 and 6 are not alternatives. A derived row between the two observed ones is
	 * contradicted and flagged - and the counter still went back on numbers somebody read, so
	 * that row is in question too. Blaming the computed row alone would hide a cluster swap.
	 */
	public function testAnObservedReadingBelowTheLastObservedOneIsInQuestionToo(): void {
		$service = $this->service();
		$service->record(self::OWNER, self::VEHICLE, $this->at(1750000000, 120000));
		$service->record(self::OWNER, self::VEHICLE, $this->drove(1750086400, 50));

		$service->record(self::OWNER, self::VEHICLE, $this->at(1750172800, 119000));

		$this->assertSame([120000 => false, 120050 => true, 119000 => true], $this->chain($service));
	}

	/**
	 * Rule 1: a Reading entered three days late is dated three days back, so it lands between
	 * two that were already there - and both of its new neighbours are judged again. The row
	 * that read backwards now follows a smaller number and is no longer in question; the late
	 * row has taken its place.
	 */
	public function testAReadingEnteredLateIsJudgedWhereItHappened(): void {
		$service = $this->service();
		$service->record(self::OWNER, self::VEHICLE, $this->at(1750000000, 120000));
		$backwards = $service->record(self::OWNER, self::VEHICLE, $this->at(1750172800, 119000));
		$this->assertTrue($backwards->getFlagged());

		$late = $service->record(self::OWNER, self::VEHICLE, $this->at(1750086400, 118000));

		$this->assertTrue($late->getFlagged());
		$this->assertSame([120000 => false, 118000 => true, 119000 => false], $this->chain($service));
		// The newest reading is the newest by date, not the largest number.
		$this->assertSame(119000, $this->cached);
	}

	/**
	 * Rule 2 against two writers at once: each settles the chain and caches its newest value, so
	 * one that read the chain before the other's Reading committed could cache last and leave the
	 * vehicle on the older number. The vehicle is held before the Entry counts from anything, so the
	 * second waits for the first to commit and reads its Reading.
	 */
	public function testAnEntryHoldsTheVehicleBeforeItReadsTheChain(): void {
		$service = $this->service();
		$service->record(self::OWNER, self::VEHICLE, $this->at(1750000000, 120450));
		$before = count($this->calls);

		$service->record(self::OWNER, self::VEHICLE, $this->drove(1750086400, 137));

		$this->assertSame(
			['begin', 'hold', 'base read', 'reading', 'chain read', 'cache', 'commit'],
			array_slice($this->calls, $before),
		);
	}

	/**
	 * A fill-up or a record just inserted has written no Reading yet, so there is none to look
	 * for: an import of thousands would pay one query per row for an empty answer.
	 */
	public function testAJustInsertedEntryWritesItsReadingsWithoutLookingForOld(): void {
		$this->secondUnit = 'h';
		$this->readings->method('findAnyForSource')->willReturnCallback(function (): array {
			$this->calls[] = 'source read';

			return [];
		});

		$this->service()->followEntry($this->vehicle(), self::OWNER, self::OWNER, OdoReading::ENERGY, 3, 1750000000, 120, 120450, 5000, false, fresh: true);

		$this->assertNotContains('source read', $this->calls);
		$this->assertSame([120450, 5000], array_map(static fn (OdoReading $reading): int => $reading->getValue(), $this->rows));
	}

	/**
	 * The sheet toggles between the counter and the distance
	 * (docs/ui.md#the-entry-sheet-in-detail), so both at once is a client that does not know which
	 * it means. Picking one would silently throw away a number somebody read, which is the opposite
	 * of rule 6.
	 */
	public function testANumberAndADistanceAtOnceIsRefused(): void {
		$service = $this->service();
		$service->record(self::OWNER, self::VEHICLE, $this->at(1750000000, 120000));

		$this->expectException(\InvalidArgumentException::class);
		$service->record(self::OWNER, self::VEHICLE, [
			'read_at' => 1750086400,
			'read_at_off' => 120,
			'value' => 120450,
			'distance' => 137,
		]);
	}

	/**
	 * Rule 4: a truck's engine hours are a counter of their own. 5 000 hours after 120 000 km is no
	 * counter going backwards, and the vehicle caches each chain's newest value in its own column.
	 */
	public function testEachCounterIsAChainOfItsOwn(): void {
		$this->secondUnit = 'h';
		$service = $this->service();
		$service->record(self::OWNER, self::VEHICLE, $this->at(1750000000, 120000));

		$hours = $service->record(self::OWNER, self::VEHICLE, $this->at(1750086400, 5000) + ['counter' => 'second']);
		$km = $service->record(self::OWNER, self::VEHICLE, $this->at(1750172800, 120100));

		$this->assertSame(OdoReading::SECOND, $hours->getCounter());
		$this->assertFalse($hours->getFlagged());
		$this->assertSame(OdoReading::MAIN, $km->getCounter());
		$this->assertFalse($km->getFlagged());
		$this->assertSame(120100, $this->cached);
		$this->assertSame(5000, $this->cachedSecond);
	}

	/**
	 * Rule 6 on the hour chain: hours worked count from the newest hour Reading, never from the
	 * kilometres read in between.
	 */
	public function testADistanceOnTheHourCounterCountsFromTheHourChain(): void {
		$this->secondUnit = 'h';
		$service = $this->service();
		$service->record(self::OWNER, self::VEHICLE, $this->at(1750000000, 5000) + ['counter' => 'second']);
		$service->record(self::OWNER, self::VEHICLE, $this->at(1750086400, 120000));

		$derived = $service->record(self::OWNER, self::VEHICLE, $this->drove(1750172800, 3) + ['counter' => 'second']);

		$this->assertSame(5003, $derived->getValue());
		$this->assertSame(OdometerService::DERIVED, $derived->getOrigin());
		$this->assertSame(5003, $this->cachedSecond);
		$this->assertSame(120000, $this->cached);
	}

	/**
	 * A vehicle that counts no engine hours has no second chain to put a Reading on, and a word
	 * that names no counter is a client that does not know which one it read.
	 */
	public function testACounterTheVehicleDoesNotHaveIsRefused(): void {
		$service = $this->service();
		foreach (['second', 'hours'] as $counter) {
			try {
				$service->record(self::OWNER, self::VEHICLE, $this->at(1750000000, 5000) + ['counter' => $counter]);
				$this->fail('a Reading landed on counter ' . $counter);
			} catch (\InvalidArgumentException) {
				$this->assertSame([], $this->rows);
			}
		}
	}

	/**
	 * The moment is stored with the offset it was read at (docs/architecture.md#time), and half
	 * the world's offsets are negative.
	 */
	public function testAReadingKeepsTheOffsetItWasReadAt(): void {
		$reading = $this->service()->record(self::OWNER, self::VEHICLE, [
			'read_at' => 1750000000,
			'read_at_off' => '-300',
			'value' => 120450,
		]);

		$this->assertSame(1750000000, $reading->getReadAt());
		$this->assertSame(-300, $reading->getReadAtOff());
	}

	/**
	 * The database would refuse these too, but as a 500 that names no field; here they are a 400
	 * the sheet can point at. An implausible number is still taken (rule 3,
	 * docs/ui.md#the-entry-sheet-in-detail).
	 *
	 * @param array<string, mixed> $fields
	 * @dataProvider misshapenReadings
	 */
	public function testARecordTheColumnsCannotHoldIsRefused(array $fields): void {
		$this->expectException(\InvalidArgumentException::class);

		$this->service()->record(self::OWNER, self::VEHICLE, $fields);
	}

	/**
	 * @return iterable<string, array{array<string, mixed>}>
	 */
	public static function misshapenReadings(): iterable {
		yield 'no moment' => [['read_at_off' => 120, 'value' => 120450]];
		yield 'no number at all' => [['read_at' => 1750000000, 'read_at_off' => 120]];
		yield 'a number that is not one' => [['read_at' => 1750000000, 'read_at_off' => 120, 'value' => 'full']];
		yield 'a counter below zero' => [['read_at' => 1750000000, 'read_at_off' => 120, 'value' => -1]];
		yield 'a fractional counter' => [['read_at' => 1750000000, 'read_at_off' => 120, 'value' => '4.5']];
		yield 'an offset no clock has' => [['read_at' => 1750000000, 'read_at_off' => 2000, 'value' => 120450]];
		yield 'a distance with nothing before it' => [['read_at' => 1750000000, 'read_at_off' => 120, 'distance' => 137]];
	}

	/**
	 * A uuid is all it takes to name a vehicle, and everything hanging off one goes through the
	 * same gate (docs/security.md). Nothing is written on the way to the refusal.
	 */
	public function testAStrangerNeitherReadsNorWritesAnOdometer(): void {
		try {
			$this->service()->record(self::STRANGER, self::VEHICLE, $this->at(1750000000, 120450));
			$this->fail('a stranger wrote a reading');
		} catch (AccessDeniedException) {
			$this->assertSame([], $this->rows);
			$this->assertNull($this->cached);
		}

		$this->expectException(AccessDeniedException::class);
		$this->service()->list(self::STRANGER, self::VEHICLE);
	}

	/**
	 * A co-driver who may look at the vehicle may not move its odometer: writing a Reading
	 * rewrites what the vehicle shows, so it asks to edit, not to view.
	 */
	public function testAGrantToLookIsNotAGrantToWriteAReading(): void {
		$this->assertSame([], $this->service()->list(self::DRIVER, self::VEHICLE));

		$this->expectException(AccessDeniedException::class);
		$this->service()->record(self::DRIVER, self::VEHICLE, $this->at(1750000000, 120450));
	}

	/**
	 * The vehicle's odometer as the timeline shows it: what each Reading holds, and whether it
	 * is still waiting for its follow-up question.
	 *
	 * @return array<int, bool>
	 */
	private function chain(OdometerService $service): array {
		$chain = [];
		foreach ($service->list(self::OWNER, self::VEHICLE) as $reading) {
			$chain[$reading->getValue()] = $reading->getFlagged();
		}

		return $chain;
	}

	/**
	 * An Entry that knows the distance and not the counter.
	 *
	 * @return array<string, mixed>
	 */
	private function drove(int $readAt, int $distance): array {
		return ['read_at' => $readAt, 'read_at_off' => 120, 'distance' => $distance];
	}

	/**
	 * A Reading as the sheet posts one: the moment, its offset, the number.
	 *
	 * @return array<string, mixed>
	 */
	/**
	 * The gate's copy says km, the vehicle under the hold says mi (setUp()): a number read off a
	 * km sheet is refused, new or corrected, and one off a mi sheet is taken.
	 */
	public function testAReadingTypedInUnitsTheVehicleNoLongerHasIsRefused(): void {
		$service = $this->service();
		$km = ['units' => ['odo_unit' => 'km']];
		$taken = $service->record(self::OWNER, self::VEHICLE, $this->at(1750000000, 120450) + ['units' => ['odo_unit' => 'mi']]);
		$this->assertSame(120450, $taken->getValue());
		$this->readings->method('findOnVehicle')->willReturn($taken);

		foreach ([
			'a new Reading' => fn () => $service->record(self::OWNER, self::VEHICLE, $this->at(1750086400, 120500) + $km),
			'a correction' => fn () => $service->update(self::OWNER, self::VEHICLE, $taken->getUuid(), (int)$taken->getUpdatedAt(), $this->at(1750000000, 120460) + $km),
		] as $write => $call) {
			try {
				$call();
				$this->fail($write . ' was written in km on a vehicle in mi');
			} catch (UnitsChangedException) {
			}
		}

		$this->assertCount(1, $this->rows);
		$this->assertSame(120450, $this->rows[0]->getValue());
	}

	private function at(int $readAt, int $value): array {
		return ['read_at' => $readAt, 'read_at_off' => 120, 'value' => $value];
	}
}
