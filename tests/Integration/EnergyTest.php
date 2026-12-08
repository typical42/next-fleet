<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\EnergyMapper;
use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Db\OdoReadingMapper;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Exception\StaleUpdateException;
use OCA\NextFleet\Service\Entries\EnergyService;
use OCA\NextFleet\Service\Entries\OdometerService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * A fill-up against the real database: the row, the Readings its counters write, and the flags it
 * is answered with.
 *
 * It writes to the instance it runs against (docs/development.md#testing).
 */
class EnergyTest extends TestCase {
	/** Not a Nextcloud account: `user_id` is a string column with no key on it. */
	private const OWNER = 'nextfleet-test-alice';
	private const DRIVER = 'nextfleet-test-carol';
	private const PSEUDONYM = 'erased:nextfleettestcarol00';

	private EnergyService $energy;
	private OdometerService $odometer;
	private VehicleService $vehicles;

	protected function setUp(): void {
		$this->energy = \OCP\Server::get(EnergyService::class);
		$this->odometer = \OCP\Server::get(OdometerService::class);
		$this->vehicles = \OCP\Server::get(VehicleService::class);
		$this->forgetTestRows();
	}

	protected function tearDown(): void {
		$this->forgetTestRows();
	}

	/** The rows this suite invents, gone for real - a soft delete would outlive the run. */
	private function forgetTestRows(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		foreach (['fleet_vehicles' => 'user_id', 'fleet_access' => 'created_by', 'fleet_odo_readings' => 'created_by', 'fleet_energy' => 'created_by'] as $table => $column) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter([self::OWNER, self::DRIVER, self::PSEUDONYM], $qb::PARAM_STR_ARRAY)));
			$qb->executeStatement();
		}
	}

	/**
	 * Rule 5 for a fill-up: the counter it was given is an Observed Reading at the moment of the
	 * fill-up, named after the fill-up that wrote it.
	 */
	public function testAFillUpWithACounterWritesAnObservedReading(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel']]);

		$written = $this->energy->record(self::OWNER, $vehicle->getUuid(), $this->fillUp(['odo' => 120450]));

		$this->assertSame('diesel', $written['energy']);
		$this->assertSame(42000, $written['amount']);
		$readings = $this->odometer->list(self::OWNER, $vehicle->getUuid());
		$this->assertCount(1, $readings);
		$this->assertSame(120450, $readings[0]->getValue());
		$this->assertSame(1750000000, $readings[0]->getReadAt());
		$this->assertSame(120, $readings[0]->getReadAtOff());
		$this->assertSame(OdometerService::OBSERVED, $readings[0]->getOrigin());
		$this->assertSame(OdoReading::ENERGY, $readings[0]->getSourceType());
		$this->assertSame(OdoReading::MAIN, $readings[0]->getCounter());
		$this->assertSame(120450, $this->vehicles->find(self::OWNER, $vehicle->getUuid())->getOdoValue());
	}

	/**
	 * A counter is optional and never prefilled: without one the fill-up is saved and the
	 * odometer is left as it was.
	 */
	public function testAFillUpWithoutACounterWritesNoReading(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel']]);

		$written = $this->energy->record(self::OWNER, $vehicle->getUuid(), $this->fillUp());

		$this->assertNull($written['odo']);
		$this->assertSame([], $this->odometer->list(self::OWNER, $vehicle->getUuid()));
		$this->assertNull($this->vehicles->find(self::OWNER, $vehicle->getUuid())->getOdoValue());
	}

	/**
	 * Rule 4: a truck that counts engine hours writes one Reading per counter it was given, each
	 * on its own chain and cached on its own.
	 */
	public function testEachCounterGivenIsAReadingOnItsOwnChain(): void {
		$vehicle = $this->vehicles->create(self::OWNER, [
			'plate' => 'B-XY 123',
			'vehicle_type' => 'truck',
			'second_unit' => 'h',
			'energy_types' => ['diesel'],
		]);

		$this->energy->record(self::OWNER, $vehicle->getUuid(), $this->fillUp(['odo' => 300000, 'second_odo' => 5120]));

		$chains = [];
		foreach ($this->odometer->list(self::OWNER, $vehicle->getUuid()) as $reading) {
			$chains[$reading->getCounter()] = $reading->getValue();
		}
		$this->assertSame([OdoReading::MAIN => 300000, OdoReading::SECOND => 5120], $chains);
		$read = $this->vehicles->find(self::OWNER, $vehicle->getUuid());
		$this->assertSame(300000, $read->getOdoValue());
		$this->assertSame(5120, $read->getSecondValue());
	}

	/** An hour counter on a vehicle that counts none is a field for a chain that is not there. */
	public function testAnHourCounterOnAVehicleWithoutOneIsRefused(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel']]);

		$this->expectException(\InvalidArgumentException::class);
		$this->energy->record(self::OWNER, $vehicle->getUuid(), $this->fillUp(['second_odo' => 5120]));
	}

	/** When, in what offset, what and how much: without one of them there is no fill-up to log. */
	public function testAFillUpMissingWhatEveryOneCarriesIsRefused(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel']]);

		foreach (['filled_at', 'filled_at_off', 'energy', 'amount'] as $column) {
			try {
				$this->energy->record(self::OWNER, $vehicle->getUuid(), $this->fillUp([$column => null]));
				$this->fail($column . ' was not missed');
			} catch (\InvalidArgumentException $e) {
				$this->assertSame($column . ' is a field every fill-up carries', $e->getMessage());
			}
		}
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from('fleet_energy')->where($qb->expr()->eq('vehicle_id', $qb->createNamedParameter((int)$vehicle->getId(), $qb::PARAM_INT)));
		$this->assertSame(0, (int)$qb->executeQuery()->fetchOne());
	}

	public function testAPlausibleFillUpIsNotFlagged(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel']]);

		$this->assertSame([], $this->energy->record(self::OWNER, $vehicle->getUuid(), $this->fillUp())['flags']);
	}

	/**
	 * `energy_types` decides (docs/architecture.md#data-model), and the sheet never blocks: an
	 * energy the vehicle does not take is saved and flagged.
	 */
	public function testAnEnergyTheVehicleDoesNotTakeIsSavedAndFlagged(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel']]);

		$written = $this->energy->record(self::OWNER, $vehicle->getUuid(), $this->fillUp(['energy' => 'petrol']));

		$this->assertSame('petrol', $written['energy']);
		$this->assertSame([EnergyService::FOREIGN_ENERGY], $written['flags']);
	}

	/** A fill-up without a total is saved and says it has no price; there is none to derive. */
	public function testAFillUpWithoutATotalIsFlaggedNoPrice(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel']]);

		$written = $this->energy->record(self::OWNER, $vehicle->getUuid(), $this->fillUp(['total' => '']));

		$this->assertNull($written['total']);
		$this->assertNull($written['unit_price']);
		$this->assertSame([EnergyService::NO_PRICE], $written['flags']);
	}

	/**
	 * The unit price is derived from what was paid for how much: 73.50 for 42 litres is 1.750 a
	 * litre, which is 1750 tenths of a cent. A litre and a kilowatt-hour are both a thousand of
	 * what `amount` counts, so a charge derives the same way.
	 */
	public function testTheUnitPriceIsDerivedWhenNotGiven(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel', 'electric']]);
		$uuid = $vehicle->getUuid();

		$this->assertSame(1750, $this->energy->record(self::OWNER, $uuid, $this->fillUp())['unit_price']);
		// 12.34 for 30.5 kWh is 40.459... cents, so 405 tenths.
		$this->assertSame(405, $this->energy->record(self::OWNER, $uuid, $this->fillUp([
			'energy' => 'electric',
			'amount' => 30500,
			'total' => 1234,
		]))['unit_price']);
	}

	/** A unit price the pump stated is kept, even where the total says otherwise. */
	public function testAGivenUnitPriceIsKept(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel']]);

		$written = $this->energy->record(self::OWNER, $vehicle->getUuid(), $this->fillUp(['unit_price' => 1749]));

		$this->assertSame(1749, $written['unit_price']);
	}

	/**
	 * An edit that leaves the unit price out keeps it, unless it changed the total or the amount of
	 * a price derived from them: that one is derived again. A price stored without a total, or off
	 * the derived one by more than a conversion rounds, was typed and stays. A null derives it anew.
	 *
	 * @param array<string, mixed> $stored
	 * @param array<string, mixed> $edit
	 * @dataProvider unitPrices
	 */
	public function testAnEditThatLeavesOutTheUnitPriceKeepsItUnlessItWasDerived(array $stored, array $edit, ?int $expected): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel']]);
		$uuid = $vehicle->getUuid();
		$written = $this->energy->record(self::OWNER, $uuid, $this->fillUp($stored));

		$sent = $edit + array_diff_key($stored, ['unit_price' => true]);
		$edited = $this->energy->update(self::OWNER, $uuid, $written['uuid'], $written['updated_at'], $this->fillUp($sent));

		$this->assertSame($expected, $edited['unit_price']);
	}

	/** @return array<string, array{array<string, mixed>, array<string, mixed>, ?int}> */
	public static function unitPrices(): array {
		$untotalled = ['total' => null, 'unit_price' => 1899];

		return [
			'a price without a total, edited elsewhere' => [$untotalled, ['station' => 'Aral'], 1899],
			'a price without a total, a total added' => [$untotalled, ['total' => 7500], 1899],
			'a derived price, the total changed' => [[], ['total' => 7560], 1800],
			'a derived price, the amount changed' => [[], ['amount' => 35000], 2100],
			'a derived price, the total emptied' => [[], ['total' => null], 1750],
			'a price a conversion rounded, the total changed' => [['unit_price' => 1752], ['total' => 7560], 1800],
			'a typed price, the total changed' => [['unit_price' => 1799], ['total' => 7000], 1799],
			'a typed price, nulled' => [['unit_price' => 1799], ['unit_price' => null], 1750],
			'a price without a total, nulled' => [$untotalled, ['unit_price' => null], null],
		];
	}

	/**
	 * The charging place and DC switch show only where they apply, so an edit that leaves them out
	 * keeps them, unless it changes what they apply to: the place goes with the energy, DC with
	 * either. A null empties them.
	 *
	 * @param array<string, mixed> $stored
	 * @param array<string, mixed> $edit
	 * @param array{?string, bool} $expected location_kind and is_dc after the edit
	 * @dataProvider chargingPlaces
	 */
	public function testAnEditKeepsTheChargingPlaceItLeavesOutUnlessItMovesWhatItAppliesTo(array $stored, array $edit, array $expected): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel', 'electric']]);
		$uuid = $vehicle->getUuid();
		$written = $this->energy->record(self::OWNER, $uuid, $this->fillUp($stored));

		$sent = $edit + array_diff_key($stored, ['location_kind' => true, 'is_dc' => true]);

		$edited = $this->energy->update(self::OWNER, $uuid, $written['uuid'], $written['updated_at'], $this->fillUp($sent));

		$this->assertSame($expected, [$edited['location_kind'], $edited['is_dc']]);
	}

	/** @return array<string, array{array<string, mixed>, array<string, mixed>, array{?string, bool}}> */
	public static function chargingPlaces(): array {
		$public = ['energy' => 'electric', 'amount' => 30000, 'location_kind' => 'public', 'is_dc' => true];

		return [
			'a diesel fill-up an API client gave both' => [['location_kind' => 'home', 'is_dc' => true], ['station' => 'Aral'], ['home', true]],
			'a public charge whose station changes' => [$public, ['station' => 'Ionity'], ['public', true]],
			'a public charge moved home' => [$public, ['location_kind' => 'home'], ['home', false]],
			'a charge turned diesel' => [$public, ['energy' => 'diesel', 'amount' => 42000], [null, false]],
			'a place emptied' => [$public, ['location_kind' => null, 'is_dc' => false], [null, false]],
		];
	}

	/**
	 * The sheet's VAT is the vehicle's jurisdiction's rate on the day of the fill-up, read at the
	 * offset it was entered at: 2020-12-31 23:30 in Berlin is the 16 % of the German cut, and
	 * 2021-01-01 00:30 in Berlin is 19 %, though UTC is still on the 31st.
	 */
	public function testThePrefillStatesTheJurisdictionsRateOnTheDay(): void {
		$german = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'jurisdiction' => 'de']);
		$generic = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 124', 'jurisdiction' => 'generic']);

		$this->assertSame(1600, $this->energy->prefill(self::OWNER, $german->getUuid(), ['at' => 1609453800, 'off' => 60])['vat_rate']);
		$this->assertSame(1900, $this->energy->prefill(self::OWNER, $german->getUuid(), ['at' => 1609457400, 'off' => 60])['vat_rate']);
		$this->assertNull($this->energy->prefill(self::OWNER, $generic->getUuid(), ['at' => 1750000000, 'off' => 120])['vat_rate']);
	}

	/** A moment the prefill cannot read is a client that did not send one. */
	public function testThePrefillWantsAMoment(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123']);

		$this->expectException(\InvalidArgumentException::class);
		$this->energy->prefill(self::OWNER, $vehicle->getUuid(), ['off' => 120]);
	}

	/**
	 * The stations this vehicle has filled up at, the latest first, each with the unit price it
	 * last charged for that energy - a station selling diesel and electricity has two prices.
	 */
	public function testThePrefillOffersTheStationsWithTheirLastPrice(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel', 'electric']]);
		$uuid = $vehicle->getUuid();
		$this->energy->record(self::OWNER, $uuid, $this->fillUp(['station' => 'Aral Hauptstr.', 'unit_price' => 1750]));
		$this->energy->record(self::OWNER, $uuid, $this->fillUp(['filled_at' => 1750003600, 'station' => 'Shell Ring', 'unit_price' => 1699]));
		$this->energy->record(self::OWNER, $uuid, $this->fillUp(['filled_at' => 1750086400, 'station' => 'Aral Hauptstr.', 'unit_price' => 1799]));
		$this->energy->record(self::OWNER, $uuid, $this->fillUp(['filled_at' => 1750090000, 'station' => 'Aral Hauptstr.', 'energy' => 'electric', 'amount' => 30000, 'total' => 1590]));
		$this->energy->record(self::OWNER, $uuid, $this->fillUp(['filled_at' => 1750100000]));

		$this->assertSame([
			['station' => 'Aral Hauptstr.', 'energy' => 'electric', 'unit_price' => 530],
			['station' => 'Aral Hauptstr.', 'energy' => 'diesel', 'unit_price' => 1799],
			['station' => 'Shell Ring', 'energy' => 'diesel', 'unit_price' => 1699],
		], $this->energy->prefill(self::OWNER, $uuid, ['at' => 1750200000, 'off' => 120])['stations']);
	}

	/** Another vehicle's stations are its own history, not this one's. */
	public function testThePrefillOffersOnlyThisVehiclesStations(): void {
		$mine = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel']]);
		$other = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 124', 'energy_types' => ['diesel']]);
		$this->energy->record(self::OWNER, $other->getUuid(), $this->fillUp(['station' => 'Shell Ring']));

		$this->assertSame([], $this->energy->prefill(self::OWNER, $mine->getUuid(), ['at' => 1750200000, 'off' => 120])['stations']);
	}

	/**
	 * An edit rewrites the fill-up in place, and its Reading follows it to the new number and the
	 * new moment - the same row, not a second one.
	 */
	public function testAnEditMovesTheFillUpAndItsReading(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel']]);
		$uuid = $vehicle->getUuid();
		$written = $this->energy->record(self::OWNER, $uuid, $this->fillUp(['odo' => 120450]));
		$before = $this->odometer->list(self::OWNER, $uuid)[0];

		$edited = $this->energy->update(self::OWNER, $uuid, $written['uuid'], $written['updated_at'], $this->fillUp([
			'filled_at' => 1750003600,
			'odo' => 120540,
			'total' => '',
		]));

		$this->assertSame($written['uuid'], $edited['uuid']);
		$this->assertSame(1750003600, $edited['filled_at']);
		$this->assertSame([EnergyService::NO_PRICE], $edited['flags']);
		$readings = $this->odometer->list(self::OWNER, $uuid);
		$this->assertCount(1, $readings);
		$this->assertSame($before->getUuid(), $readings[0]->getUuid());
		$this->assertSame(120540, $readings[0]->getValue());
		$this->assertSame(1750003600, $readings[0]->getReadAt());
		$this->assertSame(120540, $this->vehicles->find(self::OWNER, $uuid)->getOdoValue());
	}

	/**
	 * A counter emptied on edit takes its Reading off the chain, and one added writes a Reading -
	 * each counter on its own chain, each cache restated.
	 */
	public function testAnEditAddsAndRemovesReadingsPerCounter(): void {
		$vehicle = $this->vehicles->create(self::OWNER, [
			'plate' => 'B-XY 123',
			'vehicle_type' => 'truck',
			'second_unit' => 'h',
			'energy_types' => ['diesel'],
		]);
		$uuid = $vehicle->getUuid();
		$written = $this->energy->record(self::OWNER, $uuid, $this->fillUp(['odo' => 300000]));

		$this->energy->update(self::OWNER, $uuid, $written['uuid'], $written['updated_at'], $this->fillUp(['second_odo' => 5120]));

		$readings = $this->odometer->list(self::OWNER, $uuid);
		$this->assertCount(1, $readings);
		$this->assertSame(OdoReading::SECOND, $readings[0]->getCounter());
		$this->assertSame(5120, $readings[0]->getValue());
		$read = $this->vehicles->find(self::OWNER, $uuid);
		$this->assertNull($read->getOdoValue());
		$this->assertSame(5120, $read->getSecondValue());
	}

	/**
	 * A counter the owner adds to a driver's fill-up is the fill-up's, so it is the driver's: the
	 * timeline offers them "Counter replaced" on it, by the fill-up's author (rule 5).
	 */
	public function testACounterAnEditAddsIsTheFillUpsAuthors(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel']]);
		$uuid = $vehicle->getUuid();
		$grant = new Access();
		$grant->setVehicleId((int)$vehicle->getId());
		$grant->setGrantee(self::DRIVER);
		$grant->setGranteeType(Access::USER);
		$grant->setRole('driver');
		$grant->setCreatedBy(self::OWNER);
		\OCP\Server::get(AccessMapper::class)->insert($grant);
		$this->odometer->record(self::OWNER, $uuid, ['read_at' => 1749900000, 'read_at_off' => 120, 'value' => 120000]);
		$written = $this->energy->record(self::DRIVER, $uuid, $this->fillUp());

		$this->energy->update(self::OWNER, $uuid, $written['uuid'], $written['updated_at'], $this->fillUp(['odo' => 1200]));

		$added = array_values(array_filter(
			$this->odometer->list(self::OWNER, $uuid),
			static fn (OdoReading $reading): bool => $reading->getSourceUuid() === $written['uuid'],
		))[0];
		$this->assertSame(self::DRIVER, $added->getCreatedBy());
		$this->assertTrue($added->getFlagged());
		$answered = $this->odometer->reset(self::DRIVER, $uuid, $added->getUuid(), $added->getUpdatedAt());
		$this->assertSame(OdoReading::RESET, $answered->getKind());
	}

	/**
	 * An erased author answers nothing, so a counter an edit adds to their fill-up is the editor's:
	 * the question it raises reaches an account.
	 */
	public function testACounterAnEditAddsToAnErasedAuthorsFillUpIsTheEditors(): void {
		$uuid = $this->vehicleWithDriver();
		$this->odometer->record(self::OWNER, $uuid, ['read_at' => 1749900000, 'read_at_off' => 120, 'value' => 120000]);
		$written = $this->energy->record(self::DRIVER, $uuid, $this->fillUp());
		$this->erase(self::DRIVER);

		$this->energy->update(self::OWNER, $uuid, $written['uuid'], $written['updated_at'], $this->fillUp(['odo' => 1200]));

		$this->assertSame([self::OWNER], $this->authorsOf($uuid, $written['uuid']));
	}

	/**
	 * A Reading an edit changes or an undo brings back on an erased author's fill-up asks its
	 * question again, so it passes to whoever wrote; a delete writes none.
	 */
	public function testAReadingAnEditChangesOrAnUndoBringsBackOnAnErasedAuthorsFillUpIsTheEditors(): void {
		$uuid = $this->vehicleWithDriver();
		$restored = $this->energy->record(self::DRIVER, $uuid, $this->fillUp(['odo' => 120450]));
		$edited = $this->energy->record(self::DRIVER, $uuid, $this->fillUp(['filled_at' => 1750100000, 'odo' => 120600]));
		$this->erase(self::DRIVER);

		$deleted = $this->energy->delete(self::OWNER, $uuid, $restored['uuid'], $restored['updated_at']);
		$this->energy->restore(self::OWNER, $uuid, $restored['uuid'], $deleted['updated_at']);
		$this->energy->update(self::OWNER, $uuid, $edited['uuid'], $edited['updated_at'], $this->fillUp(['filled_at' => 1750100000, 'odo' => 120650]));

		$this->assertSame([self::OWNER], $this->authorsOf($uuid, $restored['uuid']));
		$this->assertSame([self::OWNER], $this->authorsOf($uuid, $edited['uuid']));
	}

	/** An edit that leaves the counter as it was writes no Reading, so the Reading stays where it is. */
	public function testAnEditThatLeavesTheCounterLeavesAnErasedAuthorsReading(): void {
		$uuid = $this->vehicleWithDriver();
		$written = $this->energy->record(self::DRIVER, $uuid, $this->fillUp(['odo' => 120450]));
		$this->erase(self::DRIVER);

		$this->energy->update(self::OWNER, $uuid, $written['uuid'], $written['updated_at'], $this->fillUp(['odo' => 120450, 'total' => 7400]));

		$this->assertSame([self::PSEUDONYM], $this->authorsOf($uuid, $written['uuid']));
	}

	/** A vehicle of the owner's that the driver may log on. */
	private function vehicleWithDriver(): string {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel']]);
		$grant = new Access();
		$grant->setVehicleId((int)$vehicle->getId());
		$grant->setGrantee(self::DRIVER);
		$grant->setGranteeType(Access::USER);
		$grant->setRole('driver');
		$grant->setCreatedBy(self::OWNER);
		\OCP\Server::get(AccessMapper::class)->insert($grant);

		return $vehicle->getUuid();
	}

	/** What an erasure leaves of the account on the rows this suite reads. */
	private function erase(string $uid): void {
		foreach ([EnergyMapper::class, OdoReadingMapper::class, AccessMapper::class] as $mapper) {
			\OCP\Server::get($mapper)->pseudonymise($uid, self::PSEUDONYM);
		}
	}

	/** @return list<string> who each live Reading of the fill-up belongs to */
	private function authorsOf(string $vehicleUuid, string $fillUpUuid): array {
		return array_values(array_map(
			static fn (OdoReading $reading): string => $reading->getCreatedBy(),
			array_filter(
				$this->odometer->list(self::OWNER, $vehicleUuid),
				static fn (OdoReading $reading): bool => $reading->getSourceUuid() === $fillUpUuid,
			),
		));
	}

	/**
	 * Once the vehicle counts no engine hours, the sheet hides the field, so an edit that leaves it
	 * out keeps the hours and their Reading; switching hours on again shows them as they were.
	 */
	public function testAnEditAfterHoursAreSwitchedOffKeepsTheFillUpsHours(): void {
		$vehicle = $this->vehicles->create(self::OWNER, [
			'plate' => 'B-XY 123',
			'vehicle_type' => 'truck',
			'second_unit' => 'h',
			'energy_types' => ['diesel'],
		]);
		$uuid = $vehicle->getUuid();
		$written = $this->energy->record(self::OWNER, $uuid, $this->fillUp(['odo' => 300000, 'second_odo' => 5120]));
		$off = $this->vehicles->update(self::OWNER, $uuid, $this->vehicles->find(self::OWNER, $uuid)->getUpdatedAt(), ['second_unit' => '']);

		$edited = $this->energy->update(self::OWNER, $uuid, $written['uuid'], $written['updated_at'], $this->fillUp([
			'filled_at' => 1750003600,
			'odo' => 300050,
		]));
		// The value it holds, sent back, names nothing new.
		$edited = $this->energy->update(self::OWNER, $uuid, $written['uuid'], $edited['updated_at'], $this->fillUp([
			'filled_at' => 1750003600,
			'odo' => 300050,
			'second_odo' => 5120,
		]));

		$this->assertSame(5120, $edited['second_odo']);
		$hours = array_values(array_filter(
			$this->odometer->list(self::OWNER, $uuid),
			static fn (OdoReading $reading): bool => $reading->getCounter() === OdoReading::SECOND,
		));
		$this->assertCount(1, $hours);
		$this->assertSame([5120, 1750003600], [$hours[0]->getValue(), $hours[0]->getReadAt()]);

		$on = $this->vehicles->update(self::OWNER, $uuid, $off->getUpdatedAt(), ['second_unit' => 'h']);
		$this->assertSame([300050, 5120], [$on->getOdoValue(), $on->getSecondValue()]);
	}

	/**
	 * A sheet opened while hours were off leaves them out though they are on again by the save: what
	 * an edit does not name it keeps. Only a null empties them.
	 */
	public function testAnEditThatLeavesOutTheHoursKeepsThem(): void {
		$vehicle = $this->vehicles->create(self::OWNER, [
			'plate' => 'B-XY 123',
			'vehicle_type' => 'truck',
			'second_unit' => 'h',
			'energy_types' => ['diesel'],
		]);
		$uuid = $vehicle->getUuid();
		$written = $this->energy->record(self::OWNER, $uuid, $this->fillUp(['odo' => 300000, 'second_odo' => 5120]));

		$edited = $this->energy->update(self::OWNER, $uuid, $written['uuid'], $written['updated_at'], $this->fillUp(['odo' => 300050]));

		$this->assertSame(5120, $edited['second_odo']);
		$this->assertSame(5120, $this->vehicles->find(self::OWNER, $uuid)->getSecondValue());

		$emptied = $this->energy->update(self::OWNER, $uuid, $written['uuid'], $edited['updated_at'], $this->fillUp(['odo' => 300050, 'second_odo' => null]));

		$this->assertNull($emptied['second_odo']);
		$this->assertNull($this->vehicles->find(self::OWNER, $uuid)->getSecondValue());
	}

	/**
	 * Whether an edit keeps the hours is decided on `second_unit`, so the hold reads it again: hours
	 * switched off after the vehicle was reached would read as shown, and the absent field as emptied.
	 */
	public function testTheHoldReadsTheHoursAgain(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'second_unit' => 'h']);
		$reached = $this->vehicles->find(self::OWNER, $vehicle->getUuid());
		$this->vehicles->update(self::OWNER, $vehicle->getUuid(), $reached->getUpdatedAt(), ['second_unit' => '']);

		\OCP\Server::get(VehicleMapper::class)->holdUnits($reached);

		$this->assertNull($reached->getSecondUnit());
	}

	/** Hours a hidden field cannot show are no correction: a new number is refused. */
	public function testANewHourCounterAfterHoursAreSwitchedOffIsRefused(): void {
		$vehicle = $this->vehicles->create(self::OWNER, [
			'plate' => 'B-XY 123',
			'vehicle_type' => 'truck',
			'second_unit' => 'h',
			'energy_types' => ['diesel'],
		]);
		$uuid = $vehicle->getUuid();
		$written = $this->energy->record(self::OWNER, $uuid, $this->fillUp(['second_odo' => 5120]));
		$this->vehicles->update(self::OWNER, $uuid, $this->vehicles->find(self::OWNER, $uuid)->getUpdatedAt(), ['second_unit' => '']);

		$this->expectException(\InvalidArgumentException::class);
		$this->energy->update(self::OWNER, $uuid, $written['uuid'], $written['updated_at'], $this->fillUp(['second_odo' => 5130]));
	}

	/** A counter emptied and then stated again, at a new number, brings back the same Reading row. */
	public function testACounterStatedAgainReusesItsReading(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel']]);
		$uuid = $vehicle->getUuid();
		$written = $this->energy->record(self::OWNER, $uuid, $this->fillUp(['odo' => 120450]));
		$first = $this->odometer->list(self::OWNER, $uuid)[0];
		$emptied = $this->energy->update(self::OWNER, $uuid, $written['uuid'], $written['updated_at'], $this->fillUp());

		$this->energy->update(self::OWNER, $uuid, $written['uuid'], $emptied['updated_at'], $this->fillUp(['odo' => 120500]));

		$readings = $this->odometer->list(self::OWNER, $uuid);
		$this->assertCount(1, $readings);
		$this->assertSame($first->getUuid(), $readings[0]->getUuid());
		$this->assertSame(120500, $readings[0]->getValue());
		$this->assertSame(120500, $this->vehicles->find(self::OWNER, $uuid)->getOdoValue());
	}

	/** An edit on a token somebody else has moved on from changes nothing. */
	public function testAnEditThatLostTheRaceChangesNothing(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel']]);
		$uuid = $vehicle->getUuid();
		$written = $this->energy->record(self::OWNER, $uuid, $this->fillUp(['odo' => 120450]));
		$this->energy->update(self::OWNER, $uuid, $written['uuid'], $written['updated_at'], $this->fillUp(['odo' => 120460]));

		try {
			$this->energy->update(self::OWNER, $uuid, $written['uuid'], $written['updated_at'], $this->fillUp(['odo' => 999999]));
			$this->fail('a stale edit was written');
		} catch (StaleUpdateException) {
		}

		$this->assertSame(120460, $this->odometer->list(self::OWNER, $uuid)[0]->getValue());
	}

	/**
	 * A delete soft-deletes the fill-up and every Reading it wrote; undo brings back the same rows,
	 * on the token the delete answered with.
	 */
	public function testDeleteTakesTheReadingsAlongAndUndoBringsThemBack(): void {
		$vehicle = $this->vehicles->create(self::OWNER, [
			'plate' => 'B-XY 123',
			'vehicle_type' => 'truck',
			'second_unit' => 'h',
			'energy_types' => ['diesel'],
		]);
		$uuid = $vehicle->getUuid();
		$written = $this->energy->record(self::OWNER, $uuid, $this->fillUp(['odo' => 300000, 'second_odo' => 5120]));

		$deleted = $this->energy->delete(self::OWNER, $uuid, $written['uuid'], $written['updated_at']);

		$this->assertNotNull($deleted['deleted_at']);
		$this->assertSame([], $this->odometer->list(self::OWNER, $uuid));
		$read = $this->vehicles->find(self::OWNER, $uuid);
		$this->assertNull($read->getOdoValue());
		$this->assertNull($read->getSecondValue());

		$back = $this->energy->restore(self::OWNER, $uuid, $written['uuid'], $deleted['updated_at']);

		$this->assertNull($back['deleted_at']);
		$this->assertGreaterThan($deleted['updated_at'], $back['updated_at']);
		$this->assertSame(
			[300000, 5120],
			array_map(static fn (OdoReading $reading): int => $reading->getValue(), $this->odometer->list(self::OWNER, $uuid)),
		);
		$read = $this->vehicles->find(self::OWNER, $uuid);
		$this->assertSame(300000, $read->getOdoValue());
		$this->assertSame(5120, $read->getSecondValue());
	}

	/**
	 * A counter an earlier edit emptied stays gone through a delete and its undo: the undo brings
	 * back what the fill-up stated when it was deleted, nothing older.
	 */
	public function testUndoDoesNotBringBackAReadingAnEditRemoved(): void {
		$vehicle = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel']]);
		$uuid = $vehicle->getUuid();
		$written = $this->energy->record(self::OWNER, $uuid, $this->fillUp(['odo' => 120450]));
		$edited = $this->energy->update(self::OWNER, $uuid, $written['uuid'], $written['updated_at'], $this->fillUp());
		$deleted = $this->energy->delete(self::OWNER, $uuid, $written['uuid'], $edited['updated_at']);

		$this->energy->restore(self::OWNER, $uuid, $written['uuid'], $deleted['updated_at']);

		$this->assertSame([], $this->odometer->list(self::OWNER, $uuid));
	}

	/** Another vehicle's fill-up is not reached through this one, even by its owner. */
	public function testAFillUpIsReachedOnlyThroughItsOwnVehicle(): void {
		$mine = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 123', 'energy_types' => ['diesel']]);
		$other = $this->vehicles->create(self::OWNER, ['plate' => 'B-XY 124', 'energy_types' => ['diesel']]);
		$written = $this->energy->record(self::OWNER, $other->getUuid(), $this->fillUp());

		$this->expectException(DoesNotExistException::class);
		$this->energy->delete(self::OWNER, $mine->getUuid(), $written['uuid'], $written['updated_at']);
	}

	/**
	 * A fill-up as the sheet sends it, with what a test does not care about filled in.
	 *
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private function fillUp(array $fields = []): array {
		return $fields + [
			'filled_at' => 1750000000,
			'filled_at_off' => 120,
			'energy' => 'diesel',
			'amount' => 42000,
			'total' => 7350,
			'full_tank' => true,
		];
	}
}
