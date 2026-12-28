<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Entries;

use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\Audit;
use OCA\NextFleet\Db\AuditMapper;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\OutageMapper;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Db\ReminderRecipientMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Exception\AccessDeniedException;
use OCA\NextFleet\Exception\CurrencyInUseException;
use OCA\NextFleet\Exception\UnitInUseException;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Service\Account\SyncEpoch;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\OutageService;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Pool\CostCentreLinks;
use OCA\NextFleet\Service\Reminders\BookingNotices;
use OCA\NextFleet\Service\Reminders\GrantNotices;
use OCA\NextFleet\Service\Reminders\NotificationService;
use OCA\NextFleet\Service\Support\Field;
use OCA\NextFleet\Service\Units\MoneyRows;
use OCA\NextFleet\Service\Units\UnitDefaults;
use OCA\NextFleet\Service\Units\UnitRows;
use OCA\NextFleet\Tests\Fixture\SharedCases;
use OCA\NextFleet\Tests\Stub\RegisteredProfiles;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The rules a vehicle is written under: who owns it, who reaches it, what a request may and may
 * not decide, and which columns are never left to the database.
 */
class VehicleServiceTest extends TestCase {
	private const UUID = '0195e2f1-0000-4000-8000-000000000001';
	private const OWNER = 'alice';
	private const DRIVER = 'carol';
	private const MANAGER = 'dave';
	private const STRANGER = 'bob';

	/** The trail, in the order it was written. @var list<Audit> */
	private array $audits = [];
	/** Every write and every transaction boundary, in the order they happened. @var list<string> */
	private array $calls = [];

	private VehicleMapper&MockObject $mapper;
	private IConfig&MockObject $config;
	private VehicleAccess&MockObject $access;
	private AuditMapper&MockObject $audit;
	private IDBConnection&MockObject $db;
	private IUserManager&MockObject $users;
	private MoneyRows&MockObject $money;
	private UnitRows&MockObject $unitRows;
	private SyncEpoch&MockObject $epoch;
	/** The owner's Nextcloud locale. */
	private string $locale = 'de_DE';

	protected function setUp(): void {
		$this->epoch = $this->createMock(SyncEpoch::class);
		$this->users = $this->createMock(IUserManager::class);

		$this->audits = [];
		$this->calls = [];

		$this->mapper = $this->createMock(VehicleMapper::class);
		$this->mapper->method('insert')->willReturnArgument(0);

		$this->audit = $this->createMock(AuditMapper::class);
		$this->audit->method('insert')->willReturnCallback(function (Audit $row): Audit {
			$this->audits[] = $row;
			$this->calls[] = 'audit';

			return $row;
		});

		// Both boundaries are recorded rather than counted, so a case can say not only that the
		// two writes happened but that they happened between them.
		$this->db = $this->createMock(IDBConnection::class);
		$this->db->method('beginTransaction')->willReturnCallback(function (): void {
			$this->calls[] = 'begin';
		});
		$this->db->method('commit')->willReturnCallback(function (): void {
			$this->calls[] = 'commit';
		});
		$this->db->method('rollBack')->willReturnCallback(function (): void {
			$this->calls[] = 'rollBack';
		});
		$this->money = $this->createMock(MoneyRows::class);
		$this->unitRows = $this->createMock(UnitRows::class);

		// The owner reads German: the defaults a create takes are then Germany's (UnitDefaultsTest).
		$this->config = $this->createMock(IConfig::class);
		$this->config->method('getUserValue')->willReturnCallback(
			fn (string $uid, string $app, string $key, mixed $default): mixed => $app === 'core' && $key === 'locale' ? $this->locale : $default,
		);

		// The rules of who reaches what are VehicleAccess's own (VehicleAccessTest); here it
		// stands for the answer: the owner may everything, a manager all but own, the driver may
		// look and log.
		$this->access = $this->createMock(VehicleAccess::class);
		$this->access->method('operations')->willReturnCallback(
			static fn (string $userId): array => match ($userId) {
				self::OWNER => ['view', 'log', 'edit', 'delete', 'own'],
				self::MANAGER => ['view', 'log', 'edit', 'delete'],
				self::DRIVER => ['view', 'log'],
				default => [],
			},
		);
		$this->access->method('reachable')->willReturn([]);
	}

	private function service(?CostCentreLinks $costCentres = null): VehicleService {
		$pool = $this->createMock(BookingService::class);
		$pool->method('approveWaiting')->willReturn([[], []]);

		return new VehicleService(
			$this->mapper,
			$this->access,
			new VehicleGate($this->mapper, $this->access, $this->users),
			$this->config,
			$this->audit,
			$this->db,
			$this->createMock(ReminderRecipientMapper::class),
			$this->createMock(ReminderMapper::class),
			$this->createMock(NotificationService::class),
			$this->createMock(GrantNotices::class),
			$this->createMock(BookingNotices::class),
			$this->createMock(BookingMapper::class),
			$pool,
			$this->createMock(ITimeFactory::class),
			$this->users,
			$this->money,
			$this->createMock(AccessMapper::class),
			$this->epoch,
			$costCentres ?? $this->createMock(CostCentreLinks::class),
			$this->unitRows,
			new UnitDefaults($this->config, $this->createMock(IFactory::class), $this->users, $this->jurisdictions()),
			$this->createMock(OutageMapper::class),
			$this->createMock(OutageService::class),
		);
	}

	/**
	 * The real registration list, not a double: what this service has to get right is which
	 * profile a vehicle is written under, and a stubbed profile would prove it against nothing.
	 */
	private function jurisdictions(): Jurisdictions {
		return RegisteredProfiles::jurisdictions();
	}

	/** A vehicle as a read hands it over: clean, with its own identity and dating. */
	private function stored(): Vehicle {
		return Vehicle::fromRow([
			'id' => 7,
			'uuid' => self::UUID,
			'user_id' => 'alice',
			'plate' => 'B-XY 123',
			'vehicle_type' => 'car',
			'odo_unit' => 'km',
			'jurisdiction' => 'uk',
			'lifecycle' => 'active',
			'created_at' => 1749000000,
			'updated_at' => 1750000000,
			'created_by' => 'alice',
		]);
	}

	/**
	 * A new vehicle waits for the owner's hold, which a partner merge or delete takes with every
	 * vehicle of the owner: one written meanwhile could carry a trip that links the record past
	 * them. The owner's hold comes before the cost centre's, the order an entry takes its vehicle's
	 * and the record's in.
	 */
	public function testCreateTakesTheOwnersHoldBeforeItWrites(): void {
		$this->mapper->method('holdOwner')->willReturnCallback(function (string $userId): void {
			$this->calls[] = 'hold owner ' . $userId;
		});
		$costCentres = $this->createMock(CostCentreLinks::class);
		$costCentres->method('hold')->willReturnCallback(function (): void {
			$this->calls[] = 'hold cost centre';
		});

		$this->service($costCentres)->create('alice', ['plate' => 'B-XY 123']);

		$this->assertSame(['begin', 'hold owner alice', 'hold cost centre', 'commit'], $this->calls);
	}

	public function testCreateTakesTheOwnerFromTheSessionAndNotFromTheRequest(): void {
		$vehicle = $this->service()->create('alice', [
			'plate' => 'B-XY 123',
			'user_id' => 'mallory',
			'created_by' => 'mallory',
		]);

		$this->assertSame('alice', $vehicle->getUserId());
		$this->assertSame('alice', $vehicle->getCreatedBy());
		$this->assertSame('B-XY 123', $vehicle->getPlate());
	}

	/**
	 * A freelancer's vehicles are all in one country, so the jurisdiction is not a field on the
	 * create form - it comes from the user's own setting
	 * (docs/ui.md#details-that-decide-whether-it-feels-easy).
	 */
	public function testCreateTakesTheJurisdictionFromThePersonalSetting(): void {
		$this->config = $this->createMock(IConfig::class);
		$this->config->method('getUserValue')->willReturnCallback(
			static fn (string $uid, string $app, string $key, string $default): string => $uid === 'alice' && $app === 'nextfleet' && $key === 'jurisdiction' ? 'uk' : $default,
		);

		$vehicle = $this->service()->create('alice', []);

		$this->assertSame('uk', $vehicle->getJurisdiction());
	}

	/** A user who never chose one gets the country of their locale's region (UnitDefaults). */
	public function testCreateFallsBackToTheJurisdictionOfTheLocale(): void {
		$vehicle = $this->service()->create('alice', []);

		$this->assertSame('de', $vehicle->getJurisdiction());
	}

	/** The generic profile states no currency, so the region's is taken. */
	public function testCreateUnderAProfileWithNoCurrencyTakesTheRegions(): void {
		$this->locale = 'ja_JP';

		$this->assertSame('JPY', $this->service()->create('alice', ['jurisdiction' => 'generic'])->getCurrency());
	}

	/** An owner in the United States gets miles, US gallons, mpg and dollars without choosing anything. */
	public function testCreateTakesTheOwnersUnitDefaults(): void {
		$this->locale = 'en_US';

		$vehicle = $this->service()->create('alice', []);

		$this->assertSame(
			['generic', 'mi', 'us_gal', 'kg', 'mpg_us', 'USD'],
			[$vehicle->getJurisdiction(), $vehicle->getOdoUnit(), $vehicle->getVolumeUnit(), $vehicle->getGasUnit(), $vehicle->getConsumptionUnit(), $vehicle->getCurrency()],
		);
	}

	/** A unit the request states wins over the default, each on its own. */
	public function testARequestOutranksTheUnitDefaults(): void {
		$this->locale = 'en_US';

		$vehicle = $this->service()->create('alice', ['volume_unit' => 'l', 'consumption_unit' => 'l_100km']);

		$this->assertSame(['mi', 'l', 'l_100km'], [$vehicle->getOdoUnit(), $vehicle->getVolumeUnit(), $vehicle->getConsumptionUnit()]);
	}

	/**
	 * A stored setting is not a request and never passed through a validator, so a value the
	 * column cannot hold would otherwise turn every single create into a 500.
	 */
	public function testCreateFallsBackWhenTheStoredSettingIsUnusable(): void {
		$this->config = $this->createMock(IConfig::class);
		$this->config->method('getUserValue')->willReturn('Bundesrepublik Deutschland');

		$this->assertSame('generic', $this->service()->create('alice', [])->getJurisdiction());
	}

	/**
	 * The create sheet asks for four fields (docs/ui.md#details-that-decide-whether-it-feels-easy),
	 * so the rest of what a row needs is decided here: a car, in service. The units and the
	 * currency are the owner's defaults (testCreateTakesUnitsAndCurrencyFromTheLocale).
	 */
	public function testCreateFillsInWhatTheSheetDoesNotAsk(): void {
		$vehicle = $this->service()->create('alice', []);

		$this->assertSame('car', $vehicle->getVehicleType());
		$this->assertSame('active', $vehicle->getLifecycle());
	}

	/** An owner in Germany gets kilometres, euros and the German rules. */
	public function testCreateTakesUnitsAndCurrencyFromTheLocale(): void {
		$vehicle = $this->service()->create('alice', []);

		$this->assertSame('de', $vehicle->getJurisdiction());
		$this->assertSame('km', $vehicle->getOdoUnit());
		$this->assertSame('EUR', $vehicle->getCurrency());
	}

	/**
	 * "I don't know" is an answer and has to break nothing: the generic profile names no
	 * currency, nor does a locale without a region, so the vehicle carries none and states its
	 * own later.
	 */
	public function testCreateUnderAProfileWithNoCurrencyWritesNone(): void {
		$this->locale = 'en';
		$vehicle = $this->service()->create('alice', ['jurisdiction' => 'generic']);

		$this->assertSame('generic', $vehicle->getJurisdiction());
		$this->assertSame('km', $vehicle->getOdoUnit());
		$this->assertNull($vehicle->getCurrency());
	}

	/**
	 * The profile is the vehicle's own, not the author's: a request that states a country is
	 * answered by that country, whatever the personal setting says.
	 */
	public function testAStatedJurisdictionDecidesTheDefaultsOverTheSetting(): void {
		$this->config = $this->createMock(IConfig::class);
		$this->config->method('getUserValue')->willReturn('generic');

		$vehicle = $this->service()->create('alice', ['jurisdiction' => 'de']);

		$this->assertSame('de', $vehicle->getJurisdiction());
		$this->assertSame('EUR', $vehicle->getCurrency());
	}

	/**
	 * A vehicle whose country left a later release still gets written: the key stays on the row,
	 * and the generic profile answers for it (lib/Jurisdiction/Jurisdictions.php).
	 */
	public function testAnUnknownJurisdictionIsAnsweredByTheGenericProfile(): void {
		$this->locale = 'en';
		$vehicle = $this->service()->create('alice', ['jurisdiction' => 'uk']);

		$this->assertSame('uk', $vehicle->getJurisdiction());
		$this->assertNull($vehicle->getCurrency());
	}

	/** A default is only a default: what the request states wins over what the country says. */
	public function testARequestOutranksTheProfilesDefaults(): void {
		$vehicle = $this->service()->create('alice', [
			'jurisdiction' => 'de',
			'currency' => 'CHF',
			'odo_unit' => 'h',
		]);

		$this->assertSame('CHF', $vehicle->getCurrency());
		$this->assertSame('h', $vehicle->getOdoUnit());
	}

	/**
	 * The vocabulary is CONTEXT.md's and the data model's, and a column that classifies is
	 * worth nothing once anything may be written into it.
	 *
	 * @param array<string, mixed> $fields
	 * @dataProvider foreignWords
	 */
	public function testCreateRefusesAWordTheDomainDoesNotHave(array $fields): void {
		$this->expectException(\InvalidArgumentException::class);

		$this->service()->create('alice', $fields);
	}

	/**
	 * @return iterable<string, array{array<string, mixed>}>
	 */
	public static function foreignWords(): iterable {
		yield 'vehicle_type' => [['vehicle_type' => 'spaceship']];
		yield 'engine' => [['engine' => 'steam']];
		yield 'odo_unit' => [['odo_unit' => 'miles']];
		yield 'lifecycle' => [['lifecycle' => 'archived']];
		yield 'reminder_mail' => [['reminder_mail' => 'hourly']];
		yield 'energy_types' => [['energy_types' => ['petrol', 'coal']]];
		yield 'energy_types is a set' => [['energy_types' => 'petrol']];
	}

	/**
	 * A tractor counts hours and a plug-in hybrid takes two energies - the awkward rows the
	 * data model was written for go in unchanged.
	 */
	public function testCreateKeepsTheDomainsOwnWords(): void {
		$vehicle = $this->service()->create('alice', [
			'vehicle_type' => 'tractor',
			'engine' => 'hybrid',
			'energy_types' => ['petrol', 'electric'],
			'odo_unit' => 'h',
			'lifecycle' => 'laid_up',
		]);

		$this->assertSame('tractor', $vehicle->getVehicleType());
		$this->assertSame('hybrid', $vehicle->getEngine());
		$this->assertSame(['petrol', 'electric'], $vehicle->getEnergyTypes());
		$this->assertSame('h', $vehicle->getOdoUnit());
		$this->assertSame('laid_up', $vehicle->getLifecycle());
	}

	/**
	 * The create sheet asks for the engine, not the energies; without them *Energy* has nothing
	 * to offer, so a first fill-up would wait on a trip to *Edit vehicle*.
	 *
	 * @param list<string> $energies
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('engines')]
	public function testCreateDerivesTheEnergiesFromTheEngineWhenNoneAreSent(string $engine, array $energies): void {
		$this->assertSame($energies, $this->service()->create('alice', ['engine' => $engine])->getEnergyTypes());
		$this->assertSame($energies, $this->service()->create('alice', ['engine' => $engine, 'energy_types' => []])->getEnergyTypes());
	}

	/** @return iterable<string, array{string, list<string>}> */
	public static function engines(): iterable {
		yield 'petrol' => ['petrol', ['petrol']];
		yield 'diesel' => ['diesel', ['diesel']];
		yield 'lpg' => ['lpg', ['petrol', 'lpg']];
		yield 'cng' => ['cng', ['petrol', 'cng']];
		yield 'electric' => ['electric', ['electric']];
		yield 'hybrid' => ['hybrid', ['petrol', 'electric']];
	}

	public function testSentEnergiesOutrankTheEngine(): void {
		$vehicle = $this->service()->create('alice', ['engine' => 'hybrid', 'energy_types' => ['diesel', 'electric']]);

		$this->assertSame(['diesel', 'electric'], $vehicle->getEnergyTypes());
	}

	public function testAVehicleWithoutAnEngineTakesNoEnergy(): void {
		$this->assertNull($this->service()->create('alice', ['plate' => 'B-XY 1'])->getEnergyTypes());
	}

	/** An edit says what the owner chose; emptying the energies there is a choice too. */
	public function testAnUpdateDerivesNothing(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());
		$this->mapper->method('updateChecked')->willReturnArgument(0);

		$vehicle = $this->service()->update(self::OWNER, self::UUID, 1750000000, ['engine' => 'petrol', 'energy_types' => []]);

		$this->assertNull($vehicle->getEnergyTypes());
	}

	/** A motorcycle is a type of its own: §9 EStG values its kilometre below a car's. */
	public function testAMotorcycleIsAVehicleType(): void {
		$vehicle = $this->service()->create('alice', ['vehicle_type' => 'motorcycle']);

		$this->assertSame('motorcycle', $vehicle->getVehicleType());
		$this->assertSame('km', $vehicle->getOdoUnit());
	}

	public function testATruckCountsEngineHoursBesideItsKilometres(): void {
		$vehicle = $this->service()->create('alice', ['vehicle_type' => 'truck', 'second_unit' => 'h']);

		$this->assertSame('truck', $vehicle->getVehicleType());
		$this->assertSame('km', $vehicle->getOdoUnit());
		$this->assertSame('h', $vehicle->getSecondUnit());
	}

	/** A car bought abroad keeps the counter it was built with (docs/adr/0014-a-measured-value-keeps-its-unit.md). */
	public function testAVehicleCountsMiles(): void {
		$vehicle = $this->service()->create('alice', ['odo_unit' => 'mi']);

		$this->assertSame('mi', $vehicle->getOdoUnit());
	}

	public function testATruckCountsEngineHoursBesideItsMiles(): void {
		$vehicle = $this->service()->create('alice', ['vehicle_type' => 'truck', 'odo_unit' => 'mi', 'second_unit' => 'h']);

		$this->assertSame(['mi', 'h'], [$vehicle->getOdoUnit(), $vehicle->getSecondUnit()]);
	}

	/**
	 * Every Reading and trip is in the counter's unit, so once one is recorded the unit stays: a
	 * new one would relabel every value without converting it. Checked under the vehicle's hold,
	 * as the currency is. Sending it back as it is still saves.
	 */
	public function testTheCounterUnitStaysOnceTheVehicleHasAReadingOrATrip(): void {
		$this->mapper->method('findByUuid')->willReturnCallback(fn (): Vehicle => $this->stored());
		$this->mapper->method('hold')->willReturnCallback(function (): void {
			$this->calls[] = 'hold';
		});
		$this->mapper->method('updateChecked')->willReturnArgument(0);
		$this->unitRows->method('counter')->willReturnCallback(function (int $vehicleId): bool {
			$this->calls[] = 'counter';

			return $vehicleId === 7;
		});

		$kept = $this->service()->update(self::OWNER, self::UUID, 1750000000, ['plate' => 'B-ZZ 9', 'odo_unit' => 'km']);
		$this->assertSame('km', $kept->getOdoUnit());

		$before = count($this->calls);
		try {
			$this->service()->update(self::OWNER, self::UUID, 1750000000, ['odo_unit' => 'mi']);
			$this->fail('the counter unit changed under recorded Readings');
		} catch (UnitInUseException $e) {
			$this->assertSame('unit_in_use', $e->reason);
		}
		$this->assertSame(['begin', 'hold', 'counter', 'rollBack'], array_slice($this->calls, $before));
	}

	public function testTheCounterUnitOfAVehicleWithoutReadingsMayChange(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());
		$this->mapper->method('updateChecked')->willReturnArgument(0);
		$this->unitRows->method('counter')->willReturn(false);

		$this->assertSame('mi', $this->service()->update(self::OWNER, self::UUID, 1750000000, ['odo_unit' => 'mi'])->getOdoUnit());
	}

	/** A car from abroad keeps the pump it was filled at (docs/adr/0014-a-measured-value-keeps-its-unit.md). */
	public function testAVehicleFillsUpInGallons(): void {
		$vehicle = $this->service()->create('alice', ['volume_unit' => 'us_gal', 'tank_ml' => 15850]);

		$this->assertSame(['us_gal', 15850], [$vehicle->getVolumeUnit(), $vehicle->getTankMl()]);
	}

	/** A vehicle from before units, and one whose request names none, counts litres. */
	public function testAVehicleThatNamesNoVolumeUnitCountsLitres(): void {
		$this->assertSame('l', $this->stored()->getVolumeUnit());
		$this->assertSame('l', $this->service()->create('alice', [])->getVolumeUnit());
	}

	public function testAVolumeUnitIsOneOfTheTable(): void {
		$this->expectException(\InvalidArgumentException::class);

		$this->service()->create('alice', ['volume_unit' => 'barrel']);
	}

	/**
	 * A liquid fill-up's amount and price are in the volume unit, so the first one freezes it,
	 * under the hold every fill-up takes. Sending it back as it is still saves.
	 */
	public function testTheVolumeUnitStaysOnceTheVehicleHasALiquidFillUp(): void {
		$this->mapper->method('findByUuid')->willReturnCallback(fn (): Vehicle => $this->stored());
		$this->mapper->method('hold')->willReturnCallback(function (): void {
			$this->calls[] = 'hold';
		});
		$this->mapper->method('updateChecked')->willReturnArgument(0);
		$this->unitRows->method('volume')->willReturnCallback(function (int $vehicleId): bool {
			$this->calls[] = 'volume';

			return $vehicleId === 7;
		});

		$kept = $this->service()->update(self::OWNER, self::UUID, 1750000000, ['plate' => 'B-ZZ 9', 'volume_unit' => 'l']);
		$this->assertSame('l', $kept->getVolumeUnit());

		$before = count($this->calls);
		try {
			$this->service()->update(self::OWNER, self::UUID, 1750000000, ['volume_unit' => 'us_gal']);
			$this->fail('the volume unit changed under recorded fill-ups');
		} catch (UnitInUseException $e) {
			$this->assertSame('unit_in_use', $e->reason);
		}
		$this->assertSame(['begin', 'hold', 'volume', 'rollBack'], array_slice($this->calls, $before));
	}

	/** The tank capacity is in the volume unit too. */
	public function testTheVolumeUnitStaysOnceTheTankIsOnFile(): void {
		$stored = $this->stored();
		$stored->setTankMl(60000);
		$stored->resetUpdatedFields();
		$this->mapper->method('findByUuid')->willReturn($stored);
		$this->mapper->method('updateChecked')->willReturnArgument(0);
		$this->unitRows->method('volume')->willReturn(false);

		$this->expectException(UnitInUseException::class);

		$this->service()->update(self::OWNER, self::UUID, 1750000000, ['volume_unit' => 'uk_gal', 'tank_ml' => 13200]);
	}

	public function testTheVolumeUnitOfAVehicleWithoutFillUpsMayChange(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());
		$this->mapper->method('updateChecked')->willReturnArgument(0);
		$this->unitRows->method('volume')->willReturn(false);

		$this->assertSame('uk_gal', $this->service()->update(self::OWNER, self::UUID, 1750000000, ['volume_unit' => 'uk_gal'])->getVolumeUnit());
	}

	public function testAVehicleFillsUpCngInTheGasUnitItNames(): void {
		$this->assertSame('gge', $this->service()->create('alice', ['gas_unit' => 'gge'])->getGasUnit());
	}

	/** CNG is sold by the kilogram; a vehicle from before units had its fill-ups read as such. */
	public function testAVehicleThatNamesNoGasUnitCountsKilograms(): void {
		$this->assertSame('kg', $this->stored()->getGasUnit());
		$this->assertSame('kg', $this->service()->create('alice', [])->getGasUnit());
	}

	public function testAGasUnitIsOneOfTheTable(): void {
		$this->expectException(\InvalidArgumentException::class);

		$this->service()->create('alice', ['gas_unit' => 'l']);
	}

	/** A CNG fill-up's amount and price are in the gas unit, so the first one freezes it. */
	public function testTheGasUnitStaysOnceTheVehicleHasACngFillUp(): void {
		$this->mapper->method('findByUuid')->willReturnCallback(fn (): Vehicle => $this->stored());
		$this->mapper->method('hold')->willReturnCallback(function (): void {
			$this->calls[] = 'hold';
		});
		$this->mapper->method('updateChecked')->willReturnArgument(0);
		$this->unitRows->method('gas')->willReturnCallback(function (int $vehicleId): bool {
			$this->calls[] = 'gas';

			return $vehicleId === 7;
		});

		$this->assertSame('kg', $this->service()->update(self::OWNER, self::UUID, 1750000000, ['plate' => 'B-ZZ 9', 'gas_unit' => 'kg'])->getGasUnit());

		$before = count($this->calls);
		try {
			$this->service()->update(self::OWNER, self::UUID, 1750000000, ['gas_unit' => 'm3']);
			$this->fail('the gas unit changed under recorded fill-ups');
		} catch (UnitInUseException $e) {
			$this->assertSame('unit_in_use', $e->reason);
		}
		$this->assertSame(['begin', 'hold', 'gas', 'rollBack'], array_slice($this->calls, $before));
	}

	/** A tank capacity is in the volume unit, so it does not hold the gas unit. */
	public function testTheGasUnitOfAVehicleWithoutCngFillUpsMayChange(): void {
		$stored = $this->stored();
		$stored->setTankMl(60000);
		$stored->resetUpdatedFields();
		$this->mapper->method('findByUuid')->willReturn($stored);
		$this->mapper->method('updateChecked')->willReturnArgument(0);
		$this->unitRows->method('gas')->willReturn(false);
		$this->unitRows->method('volume')->willReturn(true);

		$this->assertSame('gge', $this->service()->update(self::OWNER, self::UUID, 1750000000, ['gas_unit' => 'gge'])->getGasUnit());
	}

	public function testAVehicleShowsItsConsumptionInTheFormItNames(): void {
		$this->assertSame('mpg_us', $this->service()->create('alice', ['consumption_unit' => 'mpg_us'])->getConsumptionUnit());
	}

	/** A vehicle from before units, and one whose request names none, reads litres per 100 km. */
	public function testAVehicleThatNamesNoConsumptionUnitReadsLitresPerHundredKilometres(): void {
		$this->assertSame('l_100km', $this->stored()->getConsumptionUnit());
		$this->assertSame('l_100km', $this->service()->create('alice', [])->getConsumptionUnit());
	}

	public function testAConsumptionUnitIsOneOfTheTable(): void {
		$this->expectException(\InvalidArgumentException::class);

		$this->service()->create('alice', ['consumption_unit' => 'l_100mi']);
	}

	/** It holds no value, so it never freezes: no hold is asked about it. */
	public function testTheConsumptionUnitChangesUnderRecordedFillUps(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());
		$this->mapper->method('updateChecked')->willReturnArgument(0);
		$this->unitRows->method('volume')->willReturn(true);
		$this->unitRows->method('counter')->willReturn(true);

		$this->assertSame('km_l', $this->service()->update(self::OWNER, self::UUID, 1750000000, ['consumption_unit' => 'km_l'])->getConsumptionUnit());
	}

	public function testASecondCounterIsHoursOrNothing(): void {
		$this->expectException(\InvalidArgumentException::class);

		$this->service()->create('alice', ['second_unit' => 'km']);
	}

	/**
	 * Switching the second counter off is an empty field. The hour Readings stay; the switch
	 * only hides them.
	 */
	public function testSwitchingTheSecondCounterOffClearsIt(): void {
		$stored = $this->stored();
		$stored->setSecondUnit('h');
		$stored->resetUpdatedFields();
		$this->mapper->method('findByUuid')->willReturn($stored);
		$this->mapper->method('updateChecked')->willReturnArgument(0);

		$vehicle = $this->service()->update(self::OWNER, self::UUID, 1750000000, ['second_unit' => '']);

		$this->assertNull($vehicle->getSecondUnit());
	}

	/**
	 * Hours count beside kilometres and nothing else: a vehicle whose main counter is hours
	 * carries no second one, whatever the request says.
	 */
	public function testAnHourVehicleCarriesNoSecondCounter(): void {
		$vehicle = $this->service()->create('alice', ['odo_unit' => 'h', 'second_unit' => 'h']);

		$this->assertSame('h', $vehicle->getOdoUnit());
		$this->assertNull($vehicle->getSecondUnit());
	}

	/**
	 * An update is a write to the row the client read: the fields it sends, and the token it
	 * read, in one statement (docs/architecture.md#concurrency).
	 */
	public function testUpdateWritesTheGivenFieldsUnderTheClientsToken(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());
		$this->mapper->expects($this->once())
			->method('updateChecked')
			->with($this->anything(), 1750000000)
			->willReturnArgument(0);

		$vehicle = $this->service()->update(self::OWNER, self::UUID, 1750000000, ['plate' => 'B-ZZ 9']);

		$this->assertSame('B-ZZ 9', $vehicle->getPlate());
	}

	/**
	 * A currency stored before the check is sent back as it was by every sheet that saves the
	 * whole vehicle; refusing it would block a rename over a field nobody touched.
	 */
	public function testACurrencyFromBeforeTheCheckMayBeSentBackUnchanged(): void {
		$stored = $this->stored();
		$stored->setCurrency('€');
		$this->mapper->method('findByUuid')->willReturn($stored);
		$this->mapper->method('updateChecked')->willReturnArgument(0);

		$vehicle = $this->service()->update(self::OWNER, self::UUID, 1750000000, ['plate' => 'B-ZZ 9', 'currency' => '€']);

		$this->assertSame(['B-ZZ 9', '€'], [$vehicle->getPlate(), $vehicle->getCurrency()]);
		$this->expectException(\InvalidArgumentException::class);
		$this->service()->update(self::OWNER, self::UUID, 1750000000, ['currency' => '$']);
	}

	/**
	 * Every amount on a vehicle is in its currency, so once one is recorded the currency stays:
	 * a new code would relabel every cost without converting it. Checked under the vehicle's hold,
	 * which every money write takes, so a fill-up racing the edit is seen. Sending it back as it
	 * is still saves.
	 */
	public function testTheCurrencyStaysOnceTheVehicleHasCosts(): void {
		$stored = $this->stored();
		$stored->setCurrency('EUR');
		$this->mapper->method('findByUuid')->willReturnCallback(fn (): Vehicle => clone $stored);
		$this->mapper->method('hold')->willReturnCallback(function (): void {
			$this->calls[] = 'hold';
		});
		$this->mapper->method('updateChecked')->willReturnArgument(0);
		$this->money->method('exist')->willReturnCallback(function (int $vehicleId): bool {
			$this->calls[] = 'money';

			return $vehicleId === 7;
		});

		$kept = $this->service()->update(self::OWNER, self::UUID, 1750000000, ['plate' => 'B-ZZ 9', 'currency' => 'EUR']);
		$this->assertSame('EUR', $kept->getCurrency());

		$before = count($this->calls);
		try {
			$this->service()->update(self::OWNER, self::UUID, 1750000000, ['currency' => 'CHF']);
			$this->fail('the currency changed under recorded costs');
		} catch (CurrencyInUseException) {
		}
		$this->assertSame(['begin', 'hold', 'money', 'rollBack'], array_slice($this->calls, $before));
	}

	/**
	 * Amounts recorded under no currency, or under a sign from before the check, are in none yet:
	 * naming the code labels them rather than relabelling them, and it is what the import's refusal
	 * asks for (lib/Import/Cells.php money()).
	 *
	 * @dataProvider noCode
	 */
	public function testAVehicleWithoutACodeMayBeGivenOneOverItsCosts(?string $stored): void {
		$vehicle = $this->stored();
		$vehicle->setCurrency($stored);
		$this->mapper->method('findByUuid')->willReturn($vehicle);
		$this->mapper->method('updateChecked')->willReturnArgument(0);
		$this->money->method('exist')->willReturn(true);

		$this->assertSame('EUR', $this->service()->update(self::OWNER, self::UUID, 1750000000, ['currency' => 'EUR'])->getCurrency());
	}

	/** @return iterable<string, array{?string}> */
	public static function noCode(): iterable {
		yield 'none' => [null];
		yield 'a sign' => ['€'];
		yield 'lower case' => ['eur'];
	}

	public function testTheCurrencyOfAVehicleWithoutCostsMayChange(): void {
		$stored = $this->stored();
		$stored->setCurrency('EUR');
		$this->mapper->method('findByUuid')->willReturn($stored);
		$this->mapper->method('updateChecked')->willReturnArgument(0);
		$this->money->method('exist')->willReturn(false);

		$this->assertSame('CHF', $this->service()->update(self::OWNER, self::UUID, 1750000000, ['currency' => 'CHF'])->getCurrency());
	}

	/**
	 * The switch the vehicle edit sheet carries (docs/architecture.md#logbook-mode), a column a
	 * request decides like the lifecycle beside it. Switching off is a write like any other: a
	 * mode that could only ever go on would be a trap, not a setting.
	 */
	public function testTheModeIsSwitchedOnAndOffPerVehicle(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());
		$this->mapper->method('updateChecked')->willReturnArgument(0);

		$on = $this->service()->update(self::OWNER, self::UUID, 1750000000, ['logbook_mode' => true]);
		$this->assertTrue($on->getLogbookMode());

		$off = $this->service()->update(self::OWNER, self::UUID, 1750000000, ['logbook_mode' => false]);
		$this->assertFalse($off->getLogbookMode());
	}

	/**
	 * The flip is how the export later reconstructs the periods the mode was on
	 * (docs/architecture.md#logbook-mode), so it is recorded on the vehicle itself, and between the
	 * transaction's boundaries with the write it describes: a switch that landed without its row
	 * would leave the export with trips it cannot place on either side of it.
	 */
	public function testSwitchingTheModeOnIsRecordedOnTheVehicle(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());
		$this->mapper->method('updateChecked')->willReturnCallback(function (Vehicle $vehicle): Vehicle {
			$this->calls[] = 'vehicle';

			return $vehicle;
		});

		$this->service()->update(self::OWNER, self::UUID, 1750000000, ['logbook_mode' => true]);

		$this->assertCount(1, $this->audits);
		$this->assertSame(Audit::VEHICLE, $this->audits[0]->getEntity());
		$this->assertSame(7, $this->audits[0]->getEntityId());
		$this->assertSame(self::OWNER, $this->audits[0]->getCreatedBy());
		$this->assertSame(
			['change' => 'switched', 'fields' => ['logbook_mode' => [false, true]]],
			$this->audits[0]->getDiffJson(),
		);
		$this->assertSame(['begin', 'vehicle', 'audit', 'commit'], $this->calls);
	}

	/**
	 * Switching off is a flip like the other one and is recorded like it. An export that could
	 * see a mode begin but not end would state a period that is still running.
	 */
	public function testSwitchingTheModeOffIsRecordedToo(): void {
		$vehicle = $this->stored();
		$vehicle->setLogbookMode(true);
		$this->mapper->method('findByUuid')->willReturn($vehicle);
		$this->mapper->method('updateChecked')->willReturnArgument(0);

		$this->service()->update(self::OWNER, self::UUID, 1750000000, ['logbook_mode' => false]);

		$this->assertCount(1, $this->audits);
		$this->assertSame(
			['change' => 'switched', 'fields' => ['logbook_mode' => [true, false]]],
			$this->audits[0]->getDiffJson(),
		);
	}

	/**
	 * The trail records flips, not saves. A sheet sends every writable column on every save
	 * (docs/ui.md#the-edit-sheets-sections), so a row per save would be a trail of periods that
	 * never began - and the `false` a sheet sends for a vehicle nobody ever switched restates the
	 * column's own default rather than turning anything off.
	 */
	public function testASaveThatLeavesTheModeAsItWasRecordsNothing(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());
		$this->mapper->method('updateChecked')->willReturnArgument(0);

		$this->service()->update(self::OWNER, self::UUID, 1750000000, ['color' => 'blau', 'plate' => 'B-XY 123']);
		$this->service()->update(self::OWNER, self::UUID, 1750000000, ['logbook_mode' => false]);

		$this->assertSame([], $this->audits);
	}

	/**
	 * The facts a logbook or a cost is read under have a history, mode or not: the Fahrtenbuch
	 * prints the plate valid in each period, and an auditor asks when the country or the currency
	 * changed. One row per save, beside a flip of the mode where the save carried one too.
	 */
	public function testAChangeOfAVehicleFactIsRecordedModeOrNot(): void {
		$this->mapper->method('findByUuid')->willReturnCallback(fn (): Vehicle => $this->stored());
		$this->mapper->method('updateChecked')->willReturnCallback(function (Vehicle $vehicle): Vehicle {
			$this->calls[] = 'vehicle';

			return $vehicle;
		});

		$this->service()->update(self::OWNER, self::UUID, 1750000000, [
			'plate' => 'B-ZZ 9',
			'jurisdiction' => 'de',
			'currency' => 'EUR',
			'vehicle_type' => 'van',
			'color' => 'blau',
		]);
		$this->service()->update(self::OWNER, self::UUID, 1750000000, ['plate' => 'B-ZZ 10', 'logbook_mode' => true]);

		$this->assertSame([
			['change' => 'edited', 'fields' => ['plate' => ['B-XY 123', 'B-ZZ 9'], 'vehicle_type' => ['car', 'van'], 'currency' => [null, 'EUR'], 'jurisdiction' => ['uk', 'de']]],
			['change' => 'switched', 'fields' => ['plate' => ['B-XY 123', 'B-ZZ 10'], 'logbook_mode' => [false, true]]],
		], array_map(static fn (Audit $row): array => $row->getDiffJson(), $this->audits));
		$this->assertSame(['begin', 'vehicle', 'audit', 'commit', 'begin', 'vehicle', 'audit', 'commit'], $this->calls);
	}

	/** Denied before the write, not after it: the row is not touched at all. */
	public function testAStrangerDoesNotWriteAVehicle(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());
		$this->mapper->expects($this->never())->method('updateChecked');

		$this->expectException(AccessDeniedException::class);
		$this->service()->update(self::STRANGER, self::UUID, 1750000000, ['plate' => 'B-ZZ 9']);
	}

	/**
	 * Whether drivers and viewers see the costs is the owner's to say. A flip starts every
	 * client's sync over, after the write stands: rows already sent carry amounts a reader may
	 * no longer see, or lack ones they now may, and no `updated_at` of theirs moved.
	 */
	public function testTheOwnerKeepsTheCostsFromDriversAndEveryClientSyncsAgain(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());
		$this->mapper->method('updateChecked')->willReturnCallback(function (Vehicle $vehicle): Vehicle {
			$this->calls[] = 'vehicle';

			return $vehicle;
		});
		$this->epoch->method('reset')->willReturnCallback(function (): void {
			$this->calls[] = 'epoch';
		});

		$vehicle = $this->service()->update(self::OWNER, self::UUID, 1750000000, ['costs_shared' => false]);

		$this->assertFalse($vehicle->sharesCosts());
		$this->assertSame(['begin', 'vehicle', 'commit', 'epoch'], $this->calls);
	}

	/** A sheet sends the whole vehicle on every save; one that leaves the switch alone resets no sync. */
	public function testASaveThatLeavesTheSwitchAsItWasResetsNothing(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());
		$this->mapper->method('updateChecked')->willReturnArgument(0);
		$this->epoch->expects($this->never())->method('reset');

		$this->assertTrue($this->service()->update(self::OWNER, self::UUID, 1750000000, ['costs_shared' => true])->sharesCosts());
		// An empty switch is no choice, as an empty cadence is none.
		$this->assertTrue($this->service()->update(self::OWNER, self::UUID, 1750000000, ['costs_shared' => null])->sharesCosts());
	}

	/**
	 * A manager edits the vehicle, and their sheet sends the switch back as it was; changing it
	 * is refused before anything is written.
	 */
	public function testAManagerDoesNotFlipTheSwitch(): void {
		$this->mapper->method('findByUuid')->willReturnCallback(fn (): Vehicle => $this->stored());
		$this->mapper->method('updateChecked')->willReturnArgument(0);

		$kept = $this->service()->update(self::MANAGER, self::UUID, 1750000000, ['plate' => 'B-ZZ 9', 'costs_shared' => true]);
		$this->assertSame('B-ZZ 9', $kept->getPlate());

		$this->mapper->expects($this->never())->method('updateChecked');
		$this->expectException(AccessDeniedException::class);
		$this->service()->update(self::MANAGER, self::UUID, 1750000000, ['costs_shared' => false]);
	}

	/** The owner ticks what the booking notice list hears; ticking none is a choice. */
	public function testTheOwnerTicksTheBookingEvents(): void {
		$this->mapper->method('findByUuid')->willReturnCallback(fn (): Vehicle => $this->stored());
		$this->mapper->method('updateChecked')->willReturnArgument(0);
		$this->epoch->expects($this->never())->method('reset');

		$this->assertSame(['returned', 'cancelled'], $this->service()->update(self::OWNER, self::UUID, 1750000000, ['booking_notices' => ['returned', 'cancelled', 'returned']])->bookingNotices());
		$this->assertSame([], $this->service()->update(self::OWNER, self::UUID, 1750000000, ['booking_notices' => []])->bookingNotices());
		// Left out or null, it stays.
		$this->assertSame(['booked', 'taken'], $this->service()->update(self::OWNER, self::UUID, 1750000000, ['booking_notices' => null])->bookingNotices());
	}

	public function testABookingEventTheAppDoesNotSendIsRefused(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());

		$this->expectException(\InvalidArgumentException::class);
		$this->service()->update(self::OWNER, self::UUID, 1750000000, ['booking_notices' => ['booked', 'crashed']]);
	}

	/** As with the cost switch: a manager's sheet sends the events back as read, and nothing more. */
	public function testAManagerDoesNotTickTheBookingEvents(): void {
		$this->mapper->method('findByUuid')->willReturnCallback(fn (): Vehicle => $this->stored());
		$this->mapper->method('updateChecked')->willReturnArgument(0);

		$kept = $this->service()->update(self::MANAGER, self::UUID, 1750000000, ['plate' => 'B-ZZ 9', 'booking_notices' => ['taken', 'booked']]);
		$this->assertSame('B-ZZ 9', $kept->getPlate());

		$this->expectException(AccessDeniedException::class);
		$this->service()->update(self::MANAGER, self::UUID, 1750000000, ['booking_notices' => ['booked']]);
	}

	/** An empty cadence is no choice: the stored one stays. */
	public function testTheMailCadenceIsWrittenAndAnEmptyOneKeepsTheRows(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());
		$this->mapper->method('updateChecked')->willReturnArgument(0);

		$monthly = $this->service()->update(self::OWNER, self::UUID, 1750000000, ['reminder_mail' => 'monthly']);
		$kept = $this->service()->update(self::OWNER, self::UUID, 1750000000, ['reminder_mail' => '']);

		// One row read back both times, so the second write meets the first one's cadence.
		$this->assertSame('monthly', $monthly->getReminderMail());
		$this->assertSame('monthly', $kept->getReminderMail());
	}

	public function testUpdateKeepsWhatTheRequestDoesNotMention(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());
		$this->mapper->method('updateChecked')->willReturnArgument(0);

		$vehicle = $this->service()->update(self::OWNER, self::UUID, 1750000000, ['plate' => 'B-ZZ 9']);

		$this->assertSame('uk', $vehicle->getJurisdiction());
		$this->assertSame('alice', $vehicle->getUserId());
		$this->assertSame(self::UUID, $vehicle->getUuid());
	}

	/**
	 * Deleting is stamping the row, and it takes the same token as any other write - the tab
	 * that deletes a vehicle someone else has just edited loses too.
	 */
	public function testDeleteStampsTheRowUnderTheClientsToken(): void {
		$this->mapper->method('findAnyByUuid')->willReturn($this->stored());
		$this->mapper->method('findAnyById')->willReturn($this->stored());
		$this->mapper->expects($this->once())
			->method('softDelete')
			->with($this->anything(), 1750000000)
			->willReturnArgument(0);

		$this->service()->delete(self::OWNER, self::UUID, 1750000000);
	}

	/**
	 * A delete sent again while the first is still on its way reads the vehicle as it stood before
	 * either. Under the hold it finds the first one's, and answers that (docs/api.md#retried-deletes).
	 */
	public function testADeleteSentTwiceAtOnceAnswersTheFirstUnderTheHold(): void {
		$deleted = $this->stored();
		$deleted->setDeletedAt(1750000100);
		$deleted->setUpdatedAt(1750000100);
		$this->mapper->method('findAnyByUuid')->willReturn($this->stored());
		$this->mapper->method('findAnyById')->willReturn($deleted);
		$this->mapper->expects($this->once())->method('hold');
		$this->mapper->expects($this->never())->method('softDelete');

		$answer = $this->service()->delete(self::OWNER, self::UUID, 1750000000);

		$this->assertSame(1750000100, $answer->getUpdatedAt());
	}

	/**
	 * A check that stopped at "this user reaches the vehicle" would hand the co-driver the delete
	 * button. Which operation is asked for is half the question.
	 */
	public function testAGrantToLookIsNotAGrantToDelete(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());
		$this->mapper->method('findAnyByUuid')->willReturn($this->stored());
		$this->mapper->expects($this->never())->method('softDelete');

		$this->assertSame(self::UUID, $this->service()->find(self::DRIVER, self::UUID)->getUuid());

		$this->expectException(AccessDeniedException::class);
		$this->service()->delete(self::DRIVER, self::UUID, 1750000000);
	}

	/** The car is the owner's: a manager changes everything on it but whether it exists. */
	public function testAManagerDoesNotDeleteTheVehicle(): void {
		$this->mapper->method('findAnyByUuid')->willReturn($this->stored());
		$this->mapper->expects($this->never())->method('softDelete');

		$this->expectException(AccessDeniedException::class);
		$this->service()->delete(self::MANAGER, self::UUID, 1750000000);
	}

	/** Undo takes the right the delete took, so a manager cannot bring one back either. */
	public function testAManagerDoesNotRestoreTheVehicle(): void {
		$this->mapper->method('findAnyByUuid')->willReturn($this->stored());
		$this->mapper->expects($this->never())->method('restoreChecked');

		$this->expectException(AccessDeniedException::class);
		$this->service()->restore(self::MANAGER, self::UUID, 1750000000);
	}

	/**
	 * The vehicle says what the caller may do on it, from the same answer the gate just gave -
	 * the screen hides by it and nothing else.
	 */
	public function testAVehicleSaysWhatTheCallerMay(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());

		$this->assertSame(['view', 'log'], $this->service()->find(self::DRIVER, self::UUID)->getMay());
		$this->assertSame(['view', 'log', 'edit', 'delete', 'own'], $this->service()->find(self::OWNER, self::UUID)->getMay());
	}

	/** Whoever creates a vehicle owns it, and the answer says so at once. */
	public function testACreatedVehicleSaysItsCreatorMayEverything(): void {
		$vehicle = $this->service()->create(self::OWNER, ['plate' => 'B-XY 123']);

		$this->assertSame(['view', 'log', 'edit', 'delete', 'own'], $vehicle->getMay());
	}

	/**
	 * The overview is what a user owns and what they were granted. The grants resolve to ids
	 * once, and the vehicles come back in one query - not one per row
	 * (docs/architecture.md#nextcloud-integration). What each may do comes from those same rows.
	 */
	public function testTheListWidensToWhatWasGranted(): void {
		$this->access = $this->createMock(VehicleAccess::class);
		$this->access->method('reachable')->with(self::DRIVER)->willReturn([7 => ['view', 'log'], 9 => ['view']]);
		$this->access->expects($this->never())->method('operations');
		$this->access->method('listed')->willReturnCallback(
			static fn (string $userId, Vehicle $vehicle, array $reachable): array => $reachable[$vehicle->getId()] ?? [],
		);

		$this->mapper->expects($this->once())
			->method('findAllVisible')
			->with(self::DRIVER, [7, 9])
			->willReturn([$this->stored()]);

		$listed = $this->service()->list(self::DRIVER);

		$this->assertCount(1, $listed);
		$this->assertSame(['view', 'log'], $listed[0]->getMay());
	}

	/** Owning a vehicle takes no grant, so a user with none still sees their own fleet. */
	public function testTheListOfSomeoneWithNoGrantIsWhatTheyOwn(): void {
		$this->mapper->expects($this->once())
			->method('findAllVisible')
			->with(self::OWNER, [])
			->willReturn([$this->stored()]);

		$this->assertCount(1, $this->service()->list(self::OWNER));
	}

	/** Two vehicles of one owner cost one name lookup, not one per row. */
	public function testTheListLooksUpEachOwnerOnce(): void {
		$second = $this->stored();
		$second->setId(9);
		$this->mapper->method('findAllVisible')->willReturn([$this->stored(), $second]);
		$this->users->expects($this->once())->method('getDisplayName')->with(self::OWNER)->willReturn('Alice Adler');

		$listed = $this->service()->list(self::DRIVER);

		$this->assertSame(['Alice Adler', 'Alice Adler'], array_map(static fn (Vehicle $one): ?string => $one->getOwnedBy(), $listed));
	}

	/** The frozen units of the whole list are read in one call, and each vehicle carries its own. */
	public function testTheListReadsTheFrozenUnitsOfAllItsVehiclesAtOnce(): void {
		$second = $this->stored();
		$second->setId(9);
		$this->mapper->method('findAllVisible')->willReturn([$this->stored(), $second]);
		$this->unitRows->expects($this->once())
			->method('frozen')
			->willReturnCallback(static function (array $vehicles): void {
				foreach ($vehicles as $vehicle) {
					$vehicle->setUnitsFrozen(['odo_unit' => $vehicle->getId() === 9, 'volume_unit' => false, 'gas_unit' => false]);
				}
			});

		$listed = $this->service()->list(self::OWNER);

		$this->assertSame([false, true], array_map(static fn (Vehicle $one): bool => $one->jsonSerialize()['units_frozen']['odo_unit'], $listed));
	}

	/**
	 * The read names the newest unit change to the owner, who makes them, so a change whose answer
	 * was lost is recognised on a re-read. Whoever else reads the vehicle is told nothing of it.
	 */
	public function testTheReadNamesTheNewestUnitChangeToTheOwnerOnly(): void {
		$this->mapper->method('findByUuid')->willReturnCallback(fn (): Vehicle => $this->stored());
		$this->audit->expects($this->once())
			->method('lastUnitChanges')
			->with([7])
			->willReturn([7 => self::unitChange(41, ['change' => 'units', 'fields' => ['odo_unit' => ['km', 'mi']]])]);

		$this->assertSame(41, $this->service()->find(self::OWNER, self::UUID)->jsonSerialize()['unit_change']);
		$this->assertNull($this->service()->find(self::DRIVER, self::UUID)->jsonSerialize()['unit_change']);
	}

	/** An undo is no change the client sent, nor one an undo takes back. */
	public function testAnUndoAsTheNewestUnitChangeIsNamedAsNone(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());
		$this->audit->method('lastUnitChanges')
			->willReturn([7 => self::unitChange(42, ['change' => 'units', 'fields' => ['odo_unit' => ['mi', 'km']], 'undoes' => 41])]);

		$this->assertNull($this->service()->find(self::OWNER, self::UUID)->jsonSerialize()['unit_change']);
	}

	/** @param array<string, mixed> $diff */
	private static function unitChange(int $id, array $diff): Audit {
		$row = new Audit();
		$row->setId($id);
		$row->setEntity(Audit::VEHICLE);
		$row->setEntityId(7);
		$row->setDiffJson($diff);

		return $row;
	}

	/** A vehicle is found by its identity, never by the row number. */
	public function testFindGoesByTheIdentity(): void {
		$this->mapper->expects($this->once())
			->method('findByUuid')
			->with(self::UUID)
			->willReturn($this->stored());

		$this->assertSame(self::UUID, $this->service()->find(self::OWNER, self::UUID)->getUuid());
	}

	/** A uuid is all it takes to name a row, so every route asks first (docs/security.md). */
	public function testAStrangerDoesNotReachAVehicle(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());

		$this->expectException(AccessDeniedException::class);
		$this->service()->find(self::STRANGER, self::UUID);
	}

	/**
	 * A form posts strings, and the columns are integers and one calendar day. Sixty litres is
	 * millilitres, and the day is the day whatever the browser's timezone was.
	 */
	public function testCreateReadsWhatAFormPosts(): void {
		$vehicle = $this->service()->create('alice', [
			'tank_ml' => '60000',
			'purchase_price' => '1850000',
			'first_reg' => '2019-03-07',
		]);

		$this->assertSame(60000, $vehicle->getTankMl());
		$this->assertSame(1850000, $vehicle->getPurchasePrice());
		$this->assertSame('2019-03-07', $vehicle->getFirstReg()?->format('Y-m-d'));
	}

	/**
	 * The database would refuse each of these too, but as a 500 that names no field. Refusing
	 * them here is what makes the answer a 400 the sheet can point at.
	 *
	 * @param array<string, mixed> $fields
	 * @dataProvider misshapenValues
	 */
	public function testCreateRefusesAValueTheColumnCannotHold(array $fields): void {
		$this->expectException(\InvalidArgumentException::class);

		$this->service()->create('alice', $fields);
	}

	/**
	 * @return iterable<string, array{array<string, mixed>}>
	 */
	public static function misshapenValues(): iterable {
		yield 'a tank that is not a number' => [['tank_ml' => 'full']];
		yield 'a tank below empty' => [['tank_ml' => '-1']];
		yield 'a fractional tank' => [['tank_ml' => '4.5']];
		yield 'a tank past the bound' => [['tank_ml' => (string)(Field::CAPACITY + 1)]];
		yield 'a price below the bound' => [['purchase_price' => (string)(-Field::MONEY - 1)]];
		yield 'a German date' => [['first_reg' => '07.03.2019']];
		yield 'a day that is not one' => [['first_reg' => '2019-02-31']];
		yield 'a plate longer than the column' => [['plate' => str_repeat('B', 33)]];
		// An import can price nothing in it (lib/Import/Cells.php), and the costs add up under it.
		yield 'a currency sign' => [['currency' => '€']];
		yield 'a currency of two letters' => [['currency' => 'EU']];
		yield 'a currency with a digit' => [['currency' => 'EU1']];
	}

	public function testADisplayNameIsWrittenTrimmed(): void {
		$this->assertSame('Blue van', $this->service()->create('alice', ['display_name' => '  Blue van '])->getDisplayName());
	}

	/** Emptying the field clears the name: no blank label under the plate. */
	public function testAnEmptyDisplayNameIsNone(): void {
		$this->mapper->method('updateChecked')->willReturnArgument(0);
		$stored = $this->stored();
		$stored->setDisplayName('Blue van');
		$stored->resetUpdatedFields();
		$this->mapper->method('findByUuid')->willReturn($stored);

		$this->assertNull($this->service()->update('alice', self::UUID, 1750000000, ['display_name' => '   '])->getDisplayName());
	}

	/** Sixty-four characters, counted as a person counts them, not in bytes. */
	public function testADisplayNameFillsItsColumnAndNoMore(): void {
		$this->assertSame(str_repeat('Ä', 64), $this->service()->create('alice', ['display_name' => str_repeat('Ä', 64)])->getDisplayName());

		$this->expectException(\InvalidArgumentException::class);
		$this->service()->create('alice', ['display_name' => str_repeat('Ä', 65)]);
	}

	/**
	 * Field J as the certificate prints it, off-road suffix included.
	 *
	 * @dataProvider euCategories
	 */
	public function testAnEuCategoryIsWrittenAsTheCertificatePrintsIt(string $code): void {
		$this->assertSame($code, $this->service()->create('alice', ['eu_category' => ' ' . $code . ' '])->getEuCategory());
	}

	/** @return iterable<string, array{string}> */
	public static function euCategories(): iterable {
		yield 'a passenger car' => ['M1'];
		yield 'an off-road goods vehicle' => ['N3G'];
		yield 'a heavy trailer' => ['O4'];
		yield 'a parent L category' => ['L3e'];
		yield 'an L sub-category' => ['L3e-A2E'];
		yield 'a fast tractor' => ['T4.1b'];
		yield 'a slow track-laying tractor' => ['C2a'];
		yield 'towed equipment' => ['S2b'];
	}

	/** @dataProvider foreignCategories */
	public function testAnEuCategoryOutsideTheRegulationsIsRefused(string $code): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('eu_category is not an EU vehicle category');

		$this->service()->create('alice', ['eu_category' => $code]);
	}

	/** @return iterable<string, array{string}> */
	public static function foreignCategories(): iterable {
		yield 'a German key' => ['01'];
		yield 'lower case' => ['m1'];
		yield 'a tractor without its speed' => ['T1'];
		yield 'an off-road trailer' => ['O2G'];
		yield 'an off-road motorcycle' => ['L3eG'];
		yield 'the incomplete special-purpose suffix' => ['N1S'];
		yield 'a sub-category only the KBA lists' => ['L4e-A1'];
	}

	public function testAnEmptyEuCategoryIsNone(): void {
		$this->assertNull($this->service()->create('alice', ['eu_category' => ''])->getEuCategory());
	}

	/**
	 * Field 4 as KBA prints it, the add-on appended.
	 *
	 * @dataProvider bodyTypes
	 */
	public function testABodyTypeIsWrittenAsTheCertificatePrintsIt(string $category, string $body): void {
		$this->assertSame($body, $this->service()->create('alice', ['eu_category' => $category, 'body_type' => ' ' . $body . ' '])->getBodyType());
	}

	/** @return iterable<string, array{string, string}> */
	public static function bodyTypes(): iterable {
		foreach (self::fits(true) as $case => [$category, $body]) {
			yield $case => [(string)$category, $body];
		}
	}

	/** @dataProvider foreignBodyTypes */
	public function testABodyTypeOutsideTheRegulationsIsRefused(string $body): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('body_type is not an EU body code');

		$this->service()->create('alice', ['eu_category' => 'N3', 'body_type' => $body]);
	}

	/** @return iterable<string, array{string}> */
	public static function foreignBodyTypes(): iterable {
		yield 'no such code' => ['ZZ'];
		yield 'lower case' => ['ba'];
		yield 'an add-on after a code that takes none' => ['BB03'];
		yield 'no such add-on' => ['BA33'];
		yield 'a one-digit add-on' => ['BA3'];
		yield 'the KBA spelling of SL' => ['BCSL'];
		yield 'a legacy bus code' => ['CK'];
	}

	/** @dataProvider misfits */
	public function testABodyTypeOutsideItsCategoryIsRefused(?string $category, string $body): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('body_type does not fit eu_category');

		$this->service()->create('alice', ['eu_category' => $category, 'body_type' => $body]);
	}

	/** @return iterable<string, array{?string, string}> */
	public static function misfits(): iterable {
		return self::fits(false);
	}

	/**
	 * The pairs src/utils/registration.spec.js judges too, so the sheet offers what the server takes.
	 *
	 * @return array<string, array{?string, string}>
	 */
	private static function fits(bool $fits): array {
		$cases = [];
		/** @var array{case: string, category: ?string, body: string, fits: bool} $pair */
		foreach (SharedCases::read('registration-fits') as $pair) {
			if ($pair['fits'] === $fits) {
				$cases[$pair['case']] = [$pair['category'], $pair['body']];
			}
		}

		return $cases;
	}

	public function testAnEmptyBodyTypeIsNone(): void {
		$this->assertNull($this->service()->create('alice', ['eu_category' => 'M1', 'body_type' => ''])->getBodyType());
	}

	/** The pair is judged as the row ends up, so a category alone can leave the body type behind. */
	public function testANewCategoryMustFitTheBodyTypeTheVehicleKeeps(): void {
		$this->mapper->method('updateChecked')->willReturnArgument(0);
		$stored = $this->stored();
		$stored->setEuCategory('M1');
		$stored->setBodyType('AC');
		$stored->resetUpdatedFields();
		$this->mapper->method('findByUuid')->willReturn($stored);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('body_type does not fit eu_category');
		$this->service()->update('alice', self::UUID, 1750000000, ['eu_category' => 'N3']);
	}

	/** A pair stored without the check, by an import or by hand, stays until somebody changes it. */
	public function testAStoredMisfitDoesNotBlockAnEditThatKeepsIt(): void {
		$this->mapper->method('updateChecked')->willReturnArgument(0);
		$stored = $this->stored();
		$stored->setEuCategory('N1');
		$stored->setBodyType('AC');
		$stored->resetUpdatedFields();
		$this->mapper->method('findByUuid')->willReturn($stored);

		$updated = $this->service()->update('alice', self::UUID, 1750000000, ['plate' => 'B-XY 1', 'eu_category' => 'N1', 'body_type' => 'AC']);

		$this->assertSame('B-XY 1', $updated->getPlate());
	}

	/**
	 * A restore holds its vehicle and then reads the default. Holding the trashed vehicles too
	 * makes it wait for a new default, or the new default wait for it, so neither answers by the
	 * other's old state.
	 */
	public function testANewDefaultHoldsEveryOwnedVehicleTrashedOnesToo(): void {
		$owned = [];
		foreach ([3 => null, 5 => 1750000000, 9 => null] as $id => $deletedAt) {
			$vehicle = $this->stored();
			$vehicle->setId($id);
			$vehicle->setDeletedAt($deletedAt);
			$owned[] = $vehicle;
		}
		$this->mapper->method('findAnyOwnedBy')->willReturnCallback(
			static fn (): array => array_map(static fn (Vehicle $vehicle): Vehicle => clone $vehicle, $owned),
		);
		$held = [];
		$this->mapper->method('hold')->willReturnCallback(function (int $vehicleId) use (&$held): void {
			$held[] = $vehicleId;
		});
		$this->config->method('setUserValue')->willReturnCallback(function () use (&$held): void {
			$held[] = 'default';
		});

		$this->service()->approveByDefault(self::OWNER, true);

		$this->assertSame([3, 5, 9, 'default'], $held);
	}

	/**
	 * With no vehicle nothing is held, so two writes at once would both delete and then both
	 * insert the key. Then it is written as IConfig writes it, and no vehicle reads it.
	 */
	public function testANewDefaultWithoutAVehicleIsNotDeletedFirst(): void {
		$this->mapper->method('findAnyOwnedBy')->willReturn([]);
		$this->config->expects($this->never())->method('deleteUserValue');
		$this->config->expects($this->once())->method('setUserValue')->with(self::OWNER, 'nextfleet', Vehicle::OWNER_APPROVAL, '1');

		$this->service()->approveByDefault(self::OWNER, true);
	}

	/** A code typed in lower case is the code. */
	public function testACurrencyIsKeptUpperCase(): void {
		$this->assertSame('CHF', $this->service()->create('alice', ['currency' => ' chf '])->getCurrency());
	}
}
