<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Api;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\TestCase;

/**
 * A client's vehicle in miles and US gallons (docs/api.md#time-and-units): every value it writes
 * comes back as written, and a unit stays once a value is in it. Each step leans on the one before.
 */
class UnitsTest extends TestCase {
	use Syncing;

	private const PREFIX = 'nextfleet-units-';

	private static Server $server;
	private static Account $owner;

	public static function setUpBeforeClass(): void {
		self::$server = Server::fromEnvironment();
		self::$server->forget(self::PREFIX);
		self::$owner = self::$server->account(self::PREFIX . 'owner-');
	}

	public static function tearDownAfterClass(): void {
		self::$server->forget(self::PREFIX);
	}

	/** @return array<string, mixed> the vehicle */
	public function testAVehicleInMilesTakesEachCounterValueAsWritten(): array {
		$created = self::$server->ocs(self::$owner, 'POST', '/vehicles', [
			'plate' => 'US 1', 'odo_unit' => 'mi', 'second_unit' => 'h', 'volume_unit' => 'us_gal', 'energy_types' => ['petrol'], 'tank_ml' => 15850,
		]);
		$this->assertSame(201, $created->status, $created->body);
		$vehicle = $created->data();
		$this->assertSame(['mi', 'h', 'us_gal', 15850], [$vehicle['odo_unit'], $vehicle['second_unit'], $vehicle['volume_unit'], $vehicle['tank_ml']]);
		$this->assertSame(['odo_unit' => false, 'volume_unit' => true, 'gas_unit' => false], $vehicle['units_frozen'], 'the tank is in gallons');
		$uuid = $vehicle['uuid'];

		$reading = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/readings", ['read_at' => 1750000000, 'read_at_off' => -300, 'value' => 92013]);
		$this->assertSame(201, $reading->status, $reading->body);
		$trip = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/trips", [
			'started_at' => 1750003600, 'started_at_off' => -300, 'ended_at' => 1750007200, 'ended_at_off' => -300,
			'category' => 'business', 'start_odo' => 92013, 'end_odo' => 92064,
		]);
		$this->assertSame(201, $trip->status, $trip->body);
		$short = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/trips", [
			'started_at' => 1750010800, 'started_at_off' => -300, 'ended_at' => 1750011400, 'ended_at_off' => -300,
			'category' => 'private', 'distance' => 3,
		]);
		$this->assertSame(201, $short->status, $short->body);
		$reminder = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/reminders", [
			'title' => 'Oil', 'mode' => 'odo', 'due_odo' => 97000, 'lead_odo' => 500, 'recur_odo' => 5000,
		]);
		$this->assertSame(201, $reminder->status, $reminder->body);
		$brakes = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/reminders", ['title' => 'Brakes', 'mode' => 'odo', 'due_odo' => 92100, 'recur_odo' => 20000]);
		$this->assertSame(201, $brakes->status, $brakes->body);
		$service = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/maintenance", [
			'done_at' => 1750012000, 'done_at_off' => -300, 'title' => 'Brake pads', 'odo' => 92090, 'closes' => $brakes->data()['uuid'],
		]);
		$this->assertSame(201, $service->status, $service->body);

		$read = self::$server->ocs(self::$owner, 'GET', "/vehicles/$uuid")->data();
		$this->assertSame(['mi', 92090], [$read['odo_unit'], $read['odo_value']]);
		$sync = $this->sync(self::$owner);
		$this->assertSame(92013, $this->synced($sync, 'readings', $reading->data()['uuid'])['row']['value']);
		$journey = $this->synced($sync, 'trips', $trip->data()['uuid'])['row'];
		$this->assertSame([92013, 92064], [$journey['start_odo'], $journey['end_odo']]);
		$this->assertSame(3, $this->synced($sync, 'trips', $short->data()['uuid'])['row']['distance']);
		$due = $this->synced($sync, 'reminders', $reminder->data()['uuid'])['row'];
		$this->assertSame([97000, 500, 5000], [$due['due_odo'], $due['lead_odo'], $due['recur_odo']]);
		$record = $this->synced($sync, 'maintenance', $service->data()['uuid'])['row'];
		$this->assertSame([92090, $brakes->data()['uuid']], [$record['odo'], $record['closes']]);
		$this->assertSame(112090, $this->synced($sync, 'reminders', $brakes->data()['uuid'])['row']['due_odo'], 'the next due, 20000 mi on');

		return $read;
	}

	/** @param array<string, mixed> $vehicle */
	#[Depends('testAVehicleInMilesTakesEachCounterValueAsWritten')]
	public function testTheCounterUnitStaysOnceAValueIsInIt(array $vehicle): void {
		$uuid = $vehicle['uuid'];
		$refused = self::$server->ocs(self::$owner, 'PUT', "/vehicles/$uuid", ['updated_at' => $vehicle['updated_at'], 'odo_unit' => 'km']);

		$this->assertSame(400, $refused->status, $refused->body);
		$this->assertSame('unit_in_use', $refused->data()['reason']);
		$this->assertSame('mi', self::$server->ocs(self::$owner, 'GET', "/vehicles/$uuid")->data()['odo_unit']);
	}

	/**
	 * Every vehicle answer says beforehand which unit the edit would refuse.
	 *
	 * @param array<string, mixed> $vehicle
	 */
	#[Depends('testAVehicleInMilesTakesEachCounterValueAsWritten')]
	public function testEveryVehicleSaysWhichOfItsUnitsAreFrozen(array $vehicle): void {
		$frozen = ['odo_unit' => true, 'volume_unit' => true, 'gas_unit' => false];
		$this->assertSame($frozen, $vehicle['units_frozen']);
		$listed = array_column(self::$server->ocs(self::$owner, 'GET', '/vehicles')->data(), 'units_frozen', 'uuid');
		$this->assertSame($frozen, $listed[$vehicle['uuid']]);
		$read = self::$server->ocs(self::$owner, 'GET', "/vehicles/{$vehicle['uuid']}")->data();
		$edited = self::$server->ocs(self::$owner, 'PUT', "/vehicles/{$vehicle['uuid']}", ['updated_at' => $read['updated_at'], 'color' => 'red']);
		$this->assertSame($frozen, $edited->data()['units_frozen'], $edited->body);
	}

	/**
	 * $3.459 a gallon for 10.532 gallons: each number is the pump's, and a total without a price
	 * gives the same price per gallon.
	 *
	 * @param array<string, mixed> $vehicle
	 */
	#[Depends('testAVehicleInMilesTakesEachCounterValueAsWritten')]
	public function testAVehicleInGallonsTakesEachFillUpAsWritten(array $vehicle): void {
		$uuid = $vehicle['uuid'];
		$priced = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/energy", [
			'filled_at' => 1750014000, 'filled_at_off' => -300, 'energy' => 'petrol', 'amount' => 10532, 'unit_price' => 3459, 'total' => 3643, 'full_tank' => true,
		]);
		$this->assertSame(201, $priced->status, $priced->body);
		$totalled = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/energy", [
			'filled_at' => 1750017600, 'filled_at_off' => -300, 'energy' => 'petrol', 'amount' => 10532, 'total' => 3643, 'full_tank' => true,
		]);
		$this->assertSame(201, $totalled->status, $totalled->body);

		$sync = $this->sync(self::$owner);
		foreach ([$priced, $totalled] as $fill) {
			$row = $this->synced($sync, 'energy', $fill->data()['uuid'])['row'];
			$this->assertSame([10532, 3459, 3643], [$row['amount'], $row['unit_price'], $row['total']]);
		}
	}

	/** @param array<string, mixed> $vehicle */
	#[Depends('testAVehicleInMilesTakesEachCounterValueAsWritten')]
	#[Depends('testAVehicleInGallonsTakesEachFillUpAsWritten')]
	public function testTheVolumeUnitStaysOnceAFillUpIsInIt(array $vehicle): void {
		$uuid = $vehicle['uuid'];
		$read = self::$server->ocs(self::$owner, 'GET', "/vehicles/$uuid")->data();
		$refused = self::$server->ocs(self::$owner, 'PUT', "/vehicles/$uuid", ['updated_at' => $read['updated_at'], 'volume_unit' => 'l']);

		$this->assertSame(400, $refused->status, $refused->body);
		$this->assertSame('unit_in_use', $refused->data()['reason']);
		$this->assertSame('us_gal', self::$server->ocs(self::$owner, 'GET', "/vehicles/$uuid")->data()['volume_unit']);
	}

	/**
	 * 10 US gallons over 300 miles read 30 mpg, and 7.84 l/100 km once the owner asks for that:
	 * the consumption unit holds no value, so it changes under recorded fill-ups.
	 */
	public function testConsumptionIsWorkedOutInTheVehiclesConsumptionUnit(): void {
		$created = self::$server->ocs(self::$owner, 'POST', '/vehicles', [
			'plate' => 'US 2', 'odo_unit' => 'mi', 'volume_unit' => 'us_gal', 'consumption_unit' => 'mpg_us', 'energy_types' => ['petrol'],
		]);
		$this->assertSame(201, $created->status, $created->body);
		$this->assertSame('mpg_us', $created->data()['consumption_unit']);
		$uuid = $created->data()['uuid'];
		foreach ([[1750000000, 41000], [1750090000, 41300]] as [$at, $odo]) {
			$fill = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/energy", [
				'filled_at' => $at, 'filled_at_off' => -300, 'energy' => 'petrol', 'amount' => 10000, 'odo' => $odo, 'full_tank' => true,
			]);
			$this->assertSame(201, $fill->status, $fill->body);
		}

		$period = ['from' => 1749900000, 'to' => 1750100000];
		$consumption = self::$server->ocs(self::$owner, 'GET', "/vehicles/$uuid/kpis", $period)->data()['consumption'][0];
		$this->assertSame([10000, 300, 'mi', 'mpg_us'], [$consumption['amount'], $consumption['distance'], $consumption['per'], $consumption['unit']]);
		$this->assertEqualsWithDelta(30.0, $consumption['value'], 1e-9);

		$read = self::$server->ocs(self::$owner, 'GET', "/vehicles/$uuid")->data();
		$changed = self::$server->ocs(self::$owner, 'PUT', "/vehicles/$uuid", ['updated_at' => $read['updated_at'], 'consumption_unit' => 'l_100km']);
		$this->assertSame(200, $changed->status, $changed->body);
		$consumption = self::$server->ocs(self::$owner, 'GET', "/vehicles/$uuid/kpis", $period)->data()['consumption'][0];
		$this->assertSame('l_100km', $consumption['unit']);
		$this->assertEqualsWithDelta(7.8405, $consumption['value'], 1e-4);
	}

	/**
	 * Statistics read a vehicle in miles in the reader's metric units when asked for "mine", in the
	 * vehicle's own without: 30 mpg are 7.84 l/100 km. The reader keeps the choice as a preference.
	 */
	public function testStatisticsShowFiguresInTheUnitsTheReaderAsksFor(): void {
		$created = self::$server->ocs(self::$owner, 'POST', '/vehicles', [
			'plate' => 'US 6', 'odo_unit' => 'mi', 'volume_unit' => 'us_gal', 'consumption_unit' => 'mpg_us', 'energy_types' => ['petrol'],
			'jurisdiction' => 'generic', 'currency' => 'USD',
		]);
		$this->assertSame(201, $created->status, $created->body);
		$uuid = $created->data()['uuid'];
		foreach ([[1750000000, 41000], [1750090000, 41300]] as [$at, $odo]) {
			$fill = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/energy", [
				'filled_at' => $at, 'filled_at_off' => -300, 'energy' => 'petrol', 'amount' => 10000, 'odo' => $odo, 'full_tank' => true,
			]);
			$this->assertSame(201, $fill->status, $fill->body);
		}
		$range = ['vehicle' => $uuid, 'from' => '2025-06-01', 'to' => '2025-07-01', 'tz' => 'UTC'];

		$mine = self::$server->ocs(self::$owner, 'GET', '/statistics', $range + ['units' => 'mine']);
		$this->assertSame(200, $mine->status, $mine->body);
		$line = $mine->data()['consumption'][0];
		$this->assertSame([37854, 483, 'km', 'l_100km', 'l'], [$line['amount'], $line['distance'], $line['per'], $line['unit'], $line['amount_unit']]);
		$this->assertEqualsWithDelta(7.8405, $line['value'], 1e-4);

		$own = self::$server->ocs(self::$owner, 'GET', '/statistics', $range)->data()['consumption'][0];
		$this->assertSame([10000, 300, 'mi', 'mpg_us', 'us_gal'], [$own['amount'], $own['distance'], $own['per'], $own['unit'], $own['amount_unit']]);

		$this->assertSame(400, self::$server->ocs(self::$owner, 'GET', '/statistics', $range + ['units' => 'yours'])->status);
		$chosen = self::$server->ocs(self::$owner, 'PUT', '/preferences', ['figure_units' => 'vehicle']);
		$this->assertSame('vehicle', $chosen->data()['preferences']['figure_units'], $chosen->body);
	}

	/**
	 * 8.250 GGE at $2.899: CNG keeps the pump's numbers in the gas unit, reads per 100 of the
	 * counter unit, and the first fill-up holds the unit.
	 */
	public function testAVehicleFillsUpCngInItsGasUnit(): void {
		$created = self::$server->ocs(self::$owner, 'POST', '/vehicles', [
			'plate' => 'US 3', 'odo_unit' => 'mi', 'volume_unit' => 'us_gal', 'gas_unit' => 'gge', 'energy_types' => ['petrol', 'cng'],
		]);
		$this->assertSame(201, $created->status, $created->body);
		$this->assertSame('gge', $created->data()['gas_unit']);
		$uuid = $created->data()['uuid'];
		$fills = [];
		foreach ([[1750000000, 20000], [1750090000, 20300]] as [$at, $odo]) {
			$fill = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/energy", [
				'filled_at' => $at, 'filled_at_off' => -300, 'energy' => 'cng', 'amount' => 8250, 'unit_price' => 2899, 'total' => 2392, 'odo' => $odo, 'full_tank' => true,
			]);
			$this->assertSame(201, $fill->status, $fill->body);
			$fills[] = $fill;
		}

		$sync = $this->sync(self::$owner);
		foreach ($fills as $fill) {
			$row = $this->synced($sync, 'energy', $fill->data()['uuid'])['row'];
			$this->assertSame([8250, 2899, 2392], [$row['amount'], $row['unit_price'], $row['total']]);
		}
		$consumption = self::$server->ocs(self::$owner, 'GET', "/vehicles/$uuid/kpis", ['from' => 1749900000, 'to' => 1750100000])->data()['consumption'][0];
		$this->assertSame(['cng', 8250, 300, 'mi', null], [$consumption['energy'], $consumption['amount'], $consumption['distance'], $consumption['per'], $consumption['unit']]);
		$this->assertEqualsWithDelta(2.75, $consumption['value'], 1e-9);

		$read = self::$server->ocs(self::$owner, 'GET', "/vehicles/$uuid")->data();
		$refused = self::$server->ocs(self::$owner, 'PUT', "/vehicles/$uuid", ['updated_at' => $read['updated_at'], 'gas_unit' => 'kg']);
		$this->assertSame(400, $refused->status, $refused->body);
		$this->assertSame('unit_in_use', $refused->data()['reason']);
	}

	/**
	 * A vehicle that names no unit takes its owner's defaults: the region of the locale, then what
	 * the owner stored beside the Country.
	 */
	public function testANewVehicleTakesTheUnitsOfItsOwnersLocaleAndChoice(): void {
		$american = self::$server->account(self::PREFIX . 'us-');
		self::$server->occ('user:setting', $american->uid, 'core', 'locale', 'en_US');

		$shown = self::$server->ocs($american, 'GET', '/preferences')->data()['preferences'];
		$this->assertSame(
			['generic', 'mi', 'us_gal', 'kg', 'mpg_us'],
			[$shown['jurisdiction'], $shown['odo_unit'], $shown['volume_unit'], $shown['gas_unit'], $shown['consumption_unit']],
		);
		$created = self::$server->ocs($american, 'POST', '/vehicles', ['plate' => 'US 4'])->data();
		$this->assertSame(['mi', 'us_gal', 'kg', 'mpg_us', 'USD'], [$created['odo_unit'], $created['volume_unit'], $created['gas_unit'], $created['consumption_unit'], $created['currency']]);

		$chosen = self::$server->ocs($american, 'PUT', '/preferences', ['volume_unit' => 'l', 'consumption_unit' => 'l_100km']);
		$this->assertSame(200, $chosen->status, $chosen->body);
		$next = self::$server->ocs($american, 'POST', '/vehicles', ['plate' => 'US 5'])->data();
		$this->assertSame(['mi', 'l', 'l_100km'], [$next['odo_unit'], $next['volume_unit'], $next['consumption_unit']]);

		$refused = self::$server->ocs($american, 'PUT', '/preferences', ['odo_unit' => 'h']);
		$this->assertSame(400, $refused->status, $refused->body);
	}

	/**
	 * A form read in km and saved after the owner converted to miles is refused with its reason
	 * (docs/api.md#units-the-sheet-showed); stating the units the vehicle has now, it is taken.
	 */
	public function testAWriteInUnitsTheVehicleNoLongerHasIsA412UnitsChanged(): void {
		$vehicle = self::$server->ocs(self::$owner, 'POST', '/vehicles', ['plate' => 'US 6', 'odo_unit' => 'km', 'energy_types' => ['petrol']])->data();
		$uuid = $vehicle['uuid'];
		$reading = ['read_at' => 1750000000, 'read_at_off' => -300, 'value' => 52140];
		$this->assertSame(201, self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/readings", $reading + ['units' => ['odo_unit' => 'km']])->status);
		$read = self::$server->ocs(self::$owner, 'GET', "/vehicles/$uuid")->data();
		$converted = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/units", ['updated_at' => $read['updated_at'], 'odo_unit' => 'mi', 'convert' => ['odo_unit']]);
		$this->assertSame(200, $converted->status, $converted->body);

		$later = ['read_at' => 1750086400, 'read_at_off' => -300, 'value' => 52150];
		$refused = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/readings", $later + ['units' => ['odo_unit' => 'km']]);

		$this->assertSame(412, $refused->status, $refused->body);
		$this->assertSame(['conflict' => true, 'reason' => 'units_changed'], array_intersect_key($refused->data(), ['conflict' => true, 'reason' => true]));
		$this->assertSame(201, self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/readings", ['value' => 32410] + $later + ['units' => ['odo_unit' => 'mi']])->status);
		$this->assertSame(400, self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/readings", $later + ['units' => 'km'])->status);
	}

	/**
	 * The unit change (docs/api.md#the-unit-change): the preview writes nothing, the change converts
	 * what `convert` names in its body, a stale token is a 412, and the undo gives every number back.
	 */
	public function testAClientPreviewsConvertsAndUndoesAUnitChange(): void {
		$uuid = self::$server->ocs(self::$owner, 'POST', '/vehicles', ['plate' => 'US 8', 'odo_unit' => 'km', 'energy_types' => ['petrol']])->data()['uuid'];
		$reading = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/readings", ['read_at' => 1750000000, 'read_at_off' => -300, 'value' => 52140]);
		$this->assertSame(201, $reading->status, $reading->body);
		$value = fn (): int => $this->synced($this->sync(self::$owner), 'readings', $reading->data()['uuid'])['row']['value'];
		$read = self::$server->ocs(self::$owner, 'GET', "/vehicles/$uuid")->data();

		$preview = self::$server->ocs(self::$owner, 'GET', "/vehicles/$uuid/units/preview", ['odo_unit' => 'mi', 'convert' => 'odo_unit']);
		$this->assertSame(200, $preview->status, $preview->body);
		$this->assertSame(['from' => 'km', 'to' => 'mi', 'convert' => true], $preview->data()['units']['odo_unit']);
		$this->assertSame(['before' => 52140, 'after' => 32398], $preview->data()['reading']);
		$this->assertSame(['km', 52140], [self::$server->ocs(self::$owner, 'GET', "/vehicles/$uuid")->data()['odo_unit'], $value()]);

		$change = ['odo_unit' => 'mi', 'convert' => ['odo_unit']];
		$stale = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/units", ['updated_at' => $read['updated_at'] - 1] + $change);
		$this->assertSame(412, $stale->status, $stale->body);
		$changed = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/units", ['updated_at' => $read['updated_at']] + $change);
		$this->assertSame(200, $changed->status, $changed->body);
		['vehicle' => $vehicle, 'change' => $id] = $changed->data();
		$this->assertSame(['mi', 32398, 32398], [$vehicle['odo_unit'], $vehicle['odo_value'], $value()]);

		$undone = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/units/undo", ['updated_at' => $vehicle['updated_at'], 'change' => $id]);
		$this->assertSame(200, $undone->status, $undone->body);
		$this->assertSame(['km', 52140, 52140], [$undone->data()['odo_unit'], $undone->data()['odo_value'], $value()]);
	}

	/**
	 * An undo that names its change leaves a newer one alone (docs/api.md#the-unit-change): the
	 * token read again says nothing of a change made since.
	 */
	public function testAnUndoNamingItsChangeIsRefusedOnceAnotherCameAfterIt(): void {
		$uuid = self::$server->ocs(self::$owner, 'POST', '/vehicles', ['plate' => 'US 10', 'odo_unit' => 'km', 'energy_types' => ['petrol']])->data()['uuid'];
		$token = fn (): int => self::$server->ocs(self::$owner, 'GET', "/vehicles/$uuid")->data()['updated_at'];
		$first = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/units", ['updated_at' => $token(), 'odo_unit' => 'mi']);
		$this->assertSame(200, $first->status, $first->body);
		$this->assertSame(200, self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/units", ['updated_at' => $token(), 'volume_unit' => 'us_gal'])->status);

		$refused = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/units/undo", ['updated_at' => $token(), 'change' => $first->data()['change']]);

		$this->assertSame(400, $refused->status, $refused->body);
		$this->assertSame(['reason' => 'not_undoable', 'ended' => 'vehicle'], array_intersect_key($refused->data(), ['reason' => true, 'ended' => true]));
		foreach (['first', true] as $wrong) {
			$named = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/units/undo", ['updated_at' => $token(), 'change' => $wrong]);
			$this->assertSame([400, null], [$named->status, $named->data()['reason'] ?? null], $named->body);
		}
		$this->assertSame(['mi', 'us_gal'], array_values(array_intersect_key(self::$server->ocs(self::$owner, 'GET', "/vehicles/$uuid")->data(), ['odo_unit' => true, 'volume_unit' => true])));
	}

	/**
	 * A partner's trips give each distance in its vehicle's unit, or in the reader's own with
	 * `units=mine`: 300 mi are 483 km.
	 */
	public function testAPartnersTripsGiveTheDistanceInTheUnitsTheReaderAsksFor(): void {
		$uuid = self::$server->ocs(self::$owner, 'POST', '/vehicles', ['plate' => 'US 9', 'odo_unit' => 'mi', 'energy_types' => ['petrol']])->data()['uuid'];
		$trip = self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/trips", [
			'started_at' => 1750003600, 'started_at_off' => -300, 'ended_at' => 1750014400, 'ended_at_off' => -300,
			'category' => 'business', 'start_odo' => 41000, 'end_odo' => 41300, 'purpose' => 'Visit', 'partner' => 'Acme Inc.',
		]);
		$this->assertSame(201, $trip->status, $trip->body);
		$partner = $trip->data()['partner_uuid'];
		// Not left to the server's default locale.
		$this->assertSame(200, self::$server->ocs(self::$owner, 'PUT', '/preferences', ['odo_unit' => 'km'])->status);

		$own = self::$server->ocs(self::$owner, 'GET', "/partners/$partner/trips");
		$this->assertSame(200, $own->status, $own->body);
		$this->assertSame([['per' => 'mi', 'trips' => 1, 'distance' => 300]], $own->data()['distance']);
		$mine = self::$server->ocs(self::$owner, 'GET', "/partners/$partner/trips", ['units' => 'mine']);
		$this->assertSame([['per' => 'km', 'trips' => 1, 'distance' => 483]], $mine->data()['distance'], $mine->body);
		$this->assertSame([483, 'km'], [$mine->data()['trips'][0]['distance'], $mine->data()['trips'][0]['per']]);
		$this->assertSame(400, self::$server->ocs(self::$owner, 'GET', "/partners/$partner/trips", ['units' => 'yours'])->status);
	}

	/**
	 * Only a value in a unit ends the undo (docs/api.md#the-unit-change): an expense leaves it open,
	 * a reading ends it, and the refusal says which.
	 */
	public function testAnUndoLastsUntilAValueInAUnitAndSaysWhatEndedIt(): void {
		$uuid = self::$server->ocs(self::$owner, 'POST', '/vehicles', ['plate' => 'US 7', 'odo_unit' => 'km', 'energy_types' => ['petrol']])->data()['uuid'];
		$this->assertSame(201, self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/readings", ['read_at' => 1750000000, 'read_at_off' => -300, 'value' => 52140])->status);
		$token = fn (): int => self::$server->ocs(self::$owner, 'GET', "/vehicles/$uuid")->data()['updated_at'];
		$change = fn () => self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/units", ['updated_at' => $token(), 'odo_unit' => 'mi', 'convert' => ['odo_unit']]);
		$undo = fn () => self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/units/undo", ['updated_at' => $token()]);

		$this->assertSame(200, $change()->status);
		$this->assertSame(201, self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/expenses", ['spent_at' => 1750003600, 'spent_at_off' => -300, 'category' => 'parking', 'amount' => 500])->status);
		$undone = $undo();
		$this->assertSame(200, $undone->status, $undone->body);

		$this->assertSame(200, $change()->status);
		$this->assertSame(201, self::$server->ocs(self::$owner, 'POST', "/vehicles/$uuid/readings", ['read_at' => 1750086400, 'read_at_off' => -300, 'value' => 32410])->status);
		$refused = $undo();
		$this->assertSame(400, $refused->status, $refused->body);
		$this->assertSame(['reason' => 'not_undoable', 'ended' => 'entry'], array_intersect_key($refused->data(), ['reason' => true, 'ended' => true]));
	}
}
