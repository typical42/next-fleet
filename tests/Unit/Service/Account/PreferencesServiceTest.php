<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Account;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Db\HeldPreferences;
use OCA\NextFleet\Jurisdiction\Generic;
use OCA\NextFleet\Jurisdiction\IClaimRenderer;
use OCA\NextFleet\Jurisdiction\IJurisdiction;
use OCA\NextFleet\Jurisdiction\ILogbookRules;
use OCA\NextFleet\Jurisdiction\IRateProvider;
use OCA\NextFleet\Jurisdiction\IReportRenderer;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Service\Account\PreferencesService;
use OCA\NextFleet\Service\Entries\OwnFiles;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Units\UnitDefaults;
use OCA\NextFleet\Tests\Stub\RegisteredProfiles;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * What the personal settings screen reads and what it may write: one user's own choices, and the
 * vocabulary each of them is picked from.
 */
class PreferencesServiceTest extends TestCase {
	private const USER = 'alice';
	/** Two vehicles, as the uuids the client dismisses hints by (lib/Db/BaseMapper.php). */
	private const VEHICLE = '0195e2f1-0000-4000-8000-000000000001';
	private const OTHER = '0195e2f1-0000-4000-8000-000000000002';

	private IConfig&MockObject $config;
	private VehicleService&MockObject $vehicles;
	private IAppConfig&MockObject $appConfig;
	private HeldPreferences&MockObject $held;

	/** This user's config, as the double holds it. @var array<string, string> */
	private array $stored = [];
	/** This user's Nextcloud locale. */
	private string $locale = 'de_DE';

	/**
	 * A config that remembers: a double that always answered the default would agree with a write
	 * that went nowhere.
	 */
	protected function setUp(): void {
		$this->vehicles = $this->createMock(VehicleService::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->config = $this->createMock(IConfig::class);
		$this->config->method('getUserValue')->willReturnCallback(
			function (string $userId, string $appId, string $key, string $default): string {
				// Nextcloud's own setting, read for the defaults (UnitDefaults).
				if ($appId === 'core' && $key === 'locale') {
					return $this->locale;
				}
				$this->assertSame(Application::APP_ID, $appId, 'a preference was read from another app');

				return $userId === self::USER ? ($this->stored[$key] ?? $default) : $default;
			},
		);
		$this->config->method('setUserValue')->willReturnCallback(
			function (string $userId, string $appId, string $key, string $value): void {
				$this->assertSame(self::USER, $userId);
				$this->assertSame(Application::APP_ID, $appId, 'a preference was stored under another app');
				$this->stored[$key] = $value;
			},
		);
		// The dismissal lists, in the same store: core's table is what both write.
		$this->held = $this->createMock(HeldPreferences::class);
		$this->held->method('read')->willReturnCallback(
			fn (string $userId, array $keys): array => $userId === self::USER ? array_intersect_key($this->stored, array_flip($keys)) : [],
		);
		$this->held->method('change')->willReturnCallback(
			function (string $userId, string $key, callable $change): string {
				$this->assertSame(self::USER, $userId);

				return $this->stored[$key] = $change($this->stored[$key] ?? '');
			},
		);
	}

	/** The real registration list: only it can say what the screen may offer. */
	private function service(): PreferencesService {
		return new PreferencesService($this->config, RegisteredProfiles::jurisdictions(), $this->createMock(OwnFiles::class), $this->vehicles, $this->defaults(RegisteredProfiles::jurisdictions()), $this->appConfig, $this->held);
	}

	private function defaults(Jurisdictions $jurisdictions): UnitDefaults {
		return new UnitDefaults($this->config, $this->createMock(IFactory::class), $this->createMock(IUserManager::class), $jurisdictions);
	}

	/**
	 * The dropdown is fed by the registration list and by nothing else, so a country added under
	 * lib/Jurisdiction/ reaches the screen without a second edit (docs/contributing.md).
	 */
	public function testItOffersEveryRegisteredJurisdiction(): void {
		$jurisdictions = $this->service()->forUser(self::USER)['jurisdictions'];

		$this->assertSame(['de', 'generic'], array_column($jurisdictions, 'key'));
		foreach ($jurisdictions as $jurisdiction) {
			$this->assertNotSame('', $jurisdiction['name'], $jurisdiction['key'] . ' is offered unnamed');
		}
	}

	/**
	 * The Reports screen offers the Fahrtenbuch only for a vehicle whose country prints one, and the
	 * profile is what knows that. The doubles take Germany's away, which no real profile does, so the
	 * flag cannot come from the key.
	 */
	public function testItSaysWhichJurisdictionsPrintALogbook(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(function (string $id): IJurisdiction {
			$profile = $this->createMock(IJurisdiction::class);
			$profile->method('key')->willReturn($id === Generic\Profile::class ? 'generic' : 'de');
			$profile->method('displayName')->willReturn($id);
			$profile->method('logbookRenderer')->willReturn($id === Generic\Profile::class ? $this->createMock(IReportRenderer::class) : null);

			return $profile;
		});

		$jurisdictions = (new PreferencesService($this->config, new Jurisdictions($container), $this->createMock(OwnFiles::class), $this->vehicles, $this->defaults(new Jurisdictions($container)), $this->appConfig, $this->held))->forUser(self::USER)['jurisdictions'];

		$this->assertSame(['de' => false, 'generic' => true], array_column($jurisdictions, 'logbook_export', 'key'));
	}

	/**
	 * A mileage claim is offered where the country prints one and states a rate to value a trip
	 * at; either alone would open a 404.
	 */
	public function testItSaysWhichJurisdictionsPrintAMileageClaim(): void {
		$profiles = [];
		foreach (['both' => [true, true], 'no rates' => [true, false], 'no page' => [false, true]] as $key => [$page, $rates]) {
			$profile = $this->createMock(IJurisdiction::class);
			$profile->method('key')->willReturn($key);
			$profile->method('claimRenderer')->willReturn($page ? $this->createMock(IClaimRenderer::class) : null);
			$profile->method('rates')->willReturn($rates ? $this->createMock(IRateProvider::class) : null);
			$profiles[] = $profile;
		}
		$jurisdictions = $this->createMock(Jurisdictions::class);
		$jurisdictions->method('all')->willReturn($profiles);

		$answers = (new PreferencesService($this->config, $jurisdictions, $this->createMock(OwnFiles::class), $this->vehicles, $this->defaults($jurisdictions), $this->appConfig, $this->held))->forUser(self::USER)['jurisdictions'];

		$this->assertSame(['both' => true, 'no rates' => false, 'no page' => false], array_column($answers, 'mileage_claim', 'key'));
	}

	/**
	 * The overview asks whether to keep a logbook only where the country has a logbook ruleset - a
	 * tax office to keep it for - and the profile is what knows that, not the key.
	 */
	public function testItSaysWhichJurisdictionsHaveLogbookRules(): void {
		$profiles = [];
		foreach (['ruled' => true, 'free' => false] as $key => $ruled) {
			$profile = $this->createMock(IJurisdiction::class);
			$profile->method('key')->willReturn($key);
			$profile->method('logbookRules')->willReturn($ruled ? $this->createMock(ILogbookRules::class) : null);
			$profiles[] = $profile;
		}
		$jurisdictions = $this->createMock(Jurisdictions::class);
		$jurisdictions->method('all')->willReturn($profiles);

		$answers = (new PreferencesService($this->config, $jurisdictions, $this->createMock(OwnFiles::class), $this->vehicles, $this->defaults($jurisdictions), $this->appConfig, $this->held))->forUser(self::USER)['jurisdictions'];

		$this->assertSame(['ruled' => true, 'free' => false], array_column($answers, 'logbook_rules', 'key'));
	}

	/** A user who has never opened the screen already has the answer a vehicle would take. */
	public function testItReadsTheLocalesJurisdictionUntilSomebodyChoosesOne(): void {
		$this->assertSame('de', $this->service()->forUser(self::USER)['preferences']['jurisdiction']);

		$this->locale = 'en_US';
		$this->assertSame('generic', $this->service()->forUser(self::USER)['preferences']['jurisdiction']);
	}

	/** The units are shown beside the Country, from the same locale until somebody chooses. */
	public function testItReadsTheLocalesUnitsUntilSomebodyChoosesThem(): void {
		$this->locale = 'en_US';
		$preferences = $this->service()->forUser(self::USER)['preferences'];

		$this->assertSame(
			['odo_unit' => 'mi', 'volume_unit' => 'us_gal', 'gas_unit' => 'kg', 'consumption_unit' => 'mpg_us'],
			array_intersect_key($preferences, UnitDefaults::UNITS),
		);
	}

	public function testItWritesTheUnitsANewVehicleTakes(): void {
		$units = ['odo_unit' => 'mi', 'volume_unit' => 'uk_gal', 'gas_unit' => 'gge', 'consumption_unit' => 'mpg_uk'];

		$saved = $this->service()->write(self::USER, $units);

		$this->assertSame($units, $this->stored);
		$this->assertSame($units, array_intersect_key($saved['preferences'], UnitDefaults::UNITS));
	}

	/**
	 * A country a later release dropped is reported as stored, not corrected to the default: the
	 * screen shows what the next vehicle is really written under (lib/Service/Entries/VehicleService.php).
	 */
	public function testItReadsAStoredJurisdictionTheListNoLongerOffers(): void {
		$this->stored['jurisdiction'] = 'zz';

		$this->assertSame('zz', $this->service()->forUser(self::USER)['preferences']['jurisdiction']);
	}

	/** Nothing dismissed is an empty list, not null. */
	public function testItReadsNoDismissedHintUntilSomebodyDismissesOne(): void {
		$this->assertSame([], $this->service()->forUser(self::USER)['preferences']['dismissed_hints']);
	}

	public function testItWritesAJurisdictionTheListOffers(): void {
		$saved = $this->service()->write(self::USER, ['jurisdiction' => 'generic']);

		$this->assertSame(['jurisdiction' => 'generic'], $this->stored);
		$this->assertSame('generic', $saved['preferences']['jurisdiction']);
	}

	/** Stored, an unregistered key would put every later vehicle under the generic profile. */
	public function testItRefusesAJurisdictionNobodyRegistered(): void {
		try {
			$this->service()->write(self::USER, ['jurisdiction' => 'zz']);
			$this->fail('an unregistered jurisdiction was stored');
		} catch (\InvalidArgumentException) {
			$this->assertSame([], $this->stored);
		}
	}

	public function testItWritesTheHintsTheScreenHasDismissed(): void {
		$saved = $this->service()->write(self::USER, ['dismissed_hints' => [self::VEHICLE, self::OTHER]]);

		$this->assertSame([self::VEHICLE, self::OTHER], $saved['preferences']['dismissed_hints']);
		$this->assertSame([self::VEHICLE, self::OTHER], $this->service()->forUser(self::USER)['preferences']['dismissed_hints']);
	}

	/**
	 * A dismissal adds to what is stored: another tab's list, read before this tab's dismissal was
	 * stored, does not bring that hint back. No screen takes a dismissal back.
	 */
	public function testADismissalAddsToTheStoredListAndTakesNothingFromIt(): void {
		foreach (['dismissed_hints', 'dismissed_logbook_hints', 'dismissed_unit_hints'] as $key) {
			$this->service()->write(self::USER, [$key => [self::VEHICLE]]);

			$this->assertSame([self::VEHICLE, self::OTHER], $this->service()->write(self::USER, [$key => [self::OTHER]])['preferences'][$key], $key);
			$this->assertSame([self::VEHICLE, self::OTHER], $this->service()->write(self::USER, [$key => []])['preferences'][$key], $key);
		}
	}

	/** Past the bound, the oldest dismissals give way to the newest (docs/security.md). */
	public function testPastAThousandTheOldestDismissalsGiveWay(): void {
		$many = array_map(static fn (int $i): string => sprintf('00000000-0000-4000-8000-%012d', $i), range(1, 1_000));
		$this->service()->write(self::USER, ['dismissed_hints' => $many]);

		$kept = $this->service()->write(self::USER, ['dismissed_hints' => [self::VEHICLE]])['preferences']['dismissed_hints'];

		$this->assertCount(1_000, $kept);
		$this->assertSame([$many[1], self::VEHICLE], [$kept[0], $kept[999]]);
	}

	/**
	 * A hint is dismissed per vehicle, so the list holds vehicle uuids and nothing else: a
	 * preference is no store for whatever arrives.
	 *
	 * @dataProvider notAListOfVehicles
	 */
	public function testItRefusesADismissalThatNamesNoVehicle(mixed $sent): void {
		try {
			$this->service()->write(self::USER, ['dismissed_hints' => $sent]);
			$this->fail('a dismissal naming no vehicle was stored');
		} catch (\InvalidArgumentException) {
			$this->assertSame([], $this->stored);
		}
	}

	/** The list is one config value: a thousand vehicles' hints, and no more (docs/security.md). */
	public function testItRefusesMoreDismissalsThanAThousand(): void {
		$many = array_map(static fn (int $i): string => sprintf('00000000-0000-4000-8000-%012d', $i), range(1, 1_001));
		$this->service()->write(self::USER, ['dismissed_hints' => array_slice($many, 0, 1_000)]);

		$this->expectExceptionObject(new \InvalidArgumentException('dismissed_hints holds 1000 vehicles at most'));
		$this->service()->write(self::USER, ['dismissed_hints' => $many]);
	}

	/**
	 * The Logbook Mode question is its own answer: dismissing what is missing from a vehicle says
	 * nothing about keeping a logbook with it, and the other way round.
	 */
	public function testTheLogbookQuestionIsDismissedApartFromTheMissingDetails(): void {
		$this->assertSame([], $this->service()->forUser(self::USER)['preferences']['dismissed_logbook_hints']);

		$saved = $this->service()->write(self::USER, ['dismissed_logbook_hints' => [self::VEHICLE]]);

		$this->assertSame([self::VEHICLE], $saved['preferences']['dismissed_logbook_hints']);
		$this->assertSame([], $saved['preferences']['dismissed_hints']);
		$this->assertSame([self::VEHICLE], $this->service()->forUser(self::USER)['preferences']['dismissed_logbook_hints']);
	}

	/** The question about a vehicle's units is answered apart from both, by "Keep". */
	public function testTheUnitQuestionIsDismissedApartFromTheOthers(): void {
		$saved = $this->service()->write(self::USER, ['dismissed_unit_hints' => [self::VEHICLE]]);

		$this->assertSame([self::VEHICLE], $saved['preferences']['dismissed_unit_hints']);
		$this->assertSame([], $saved['preferences']['dismissed_hints']);
		$this->assertSame([], $saved['preferences']['dismissed_logbook_hints']);
	}

	/** The moment the vehicles began to name their units, as the migration stamped it, or none. */
	public function testTheSettingsSayWhenTheVehiclesBeganToNameTheirUnits(): void {
		$this->assertNull($this->service()->forUser(self::USER)['units_since']);

		$this->appConfig->method('hasKey')->with(Application::APP_ID, 'units_since')->willReturn(true);
		$this->appConfig->method('getValueInt')->with(Application::APP_ID, 'units_since')->willReturn(1764806400);

		$this->assertSame(1764806400, $this->service()->forUser(self::USER)['units_since']);
	}

	public function testALogbookDismissalNamesVehiclesAndNoMoreThanAThousand(): void {
		$many = array_map(static fn (int $i): string => sprintf('00000000-0000-4000-8000-%012d', $i), range(1, 1_001));

		try {
			$this->service()->write(self::USER, ['dismissed_logbook_hints' => ['nope']]);
			$this->fail('a dismissal naming no vehicle was stored');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('dismissed_logbook_hints holds something that is no vehicle uuid', $e->getMessage());
		}
		$this->expectExceptionObject(new \InvalidArgumentException('dismissed_logbook_hints holds 1000 vehicles at most'));
		$this->service()->write(self::USER, ['dismissed_logbook_hints' => $many]);
	}

	/**
	 * One request is one answer: a payload the route refuses changes nothing at all, or the screen
	 * would be told nothing was stored while a preference had already moved.
	 */
	public function testARefusedRequestStoresNoneOfItsOtherPreferences(): void {
		try {
			$this->service()->write(self::USER, ['jurisdiction' => 'generic', 'dismissed_hints' => ['nope']]);
			$this->fail('a refused request was written anyway');
		} catch (\InvalidArgumentException) {
			$this->assertSame([], $this->stored);
		}
	}

	/**
	 * Gross figures and the last twelve months are where everybody starts
	 * (docs/ui.md#one-timeline-not-a-tab-per-table).
	 */
	public function testItReadsGrossAndTheLastTwelveMonthsUntilSomebodyChooses(): void {
		$preferences = $this->service()->forUser(self::USER)['preferences'];

		$this->assertFalse($preferences['reclaim_vat']);
		$this->assertSame('last-12', $preferences['kpi_period']);
	}

	/** Nobody has an inbox until they choose its folder; the Inbox screen stays hidden until then. */
	public function testItReadsNoInboxFolderUntilSomebodyChoosesOne(): void {
		$this->assertNull($this->service()->forUser(self::USER)['preferences']['inbox_folder']);
	}

	public function testItWritesThatThisUserReclaimsVatAndTakesItBack(): void {
		$this->assertTrue($this->service()->write(self::USER, ['reclaim_vat' => true])['preferences']['reclaim_vat']);
		$this->assertTrue($this->service()->forUser(self::USER)['preferences']['reclaim_vat']);

		$this->assertFalse($this->service()->write(self::USER, ['reclaim_vat' => false])['preferences']['reclaim_vat']);
		$this->assertFalse($this->service()->forUser(self::USER)['preferences']['reclaim_vat']);
	}

	/** Statistics and Partners show the reader's own units until the reader chooses each vehicle's. */
	public function testItReadsMyUnitsForFiguresUntilSomebodyChoosesEachVehiclesOwn(): void {
		$this->assertSame('mine', $this->service()->forUser(self::USER)['preferences']['figure_units']);

		$this->service()->write(self::USER, ['figure_units' => 'vehicle']);

		$this->assertSame('vehicle', $this->service()->forUser(self::USER)['preferences']['figure_units']);
	}

	public function testItWritesThePeriodTheHeaderShows(): void {
		$this->service()->write(self::USER, ['kpi_period' => 'last-year']);

		$this->assertSame('last-year', $this->service()->forUser(self::USER)['preferences']['kpi_period']);
	}

	/**
	 * A period the header does not offer would leave it showing nothing selected, and a loose
	 * boolean would be some answer nobody gave.
	 *
	 * @dataProvider notAPreference
	 */
	public function testItRefusesAnAnswerThePreferenceDoesNotTake(string $key, mixed $sent): void {
		try {
			$this->service()->write(self::USER, [$key => $sent]);
			$this->fail("$key took an answer it does not offer");
		} catch (\InvalidArgumentException) {
			$this->assertSame([], $this->stored);
		}
	}

	/** @return iterable<string, array{string, mixed}> */
	public static function notAPreference(): iterable {
		yield 'VAT as a word' => ['reclaim_vat', 'yes'];
		yield 'VAT as a number' => ['reclaim_vat', 1];
		yield 'a period nobody offers' => ['kpi_period', 'last-week'];
		yield 'a period as a number' => ['kpi_period', 12];
		yield 'units nobody offers' => ['figure_units', 'yours'];
		yield 'a grid factor as a word' => ['grid_factor', '120'];
		yield 'a grid factor with a fraction' => ['grid_factor', 120.5];
		yield 'a grid factor below nothing' => ['grid_factor', -1];
		yield 'a grid factor no grid has' => ['grid_factor', 5001];
		yield 'an inbox folder as a path' => ['inbox_folder', 'Belege'];
		yield 'an inbox folder as a word' => ['inbox_folder', '42'];
		yield 'approval as a word' => ['booking_approval', 'yes'];
		yield 'a counter of hours, which comes with a machine' => ['odo_unit', 'h'];
		yield 'a volume unit nobody offers' => ['volume_unit', 'barrel'];
		yield 'a gas unit as nothing' => ['gas_unit', null];
		yield 'a consumption unit of another kind' => ['consumption_unit', 'km'];
	}

	/** Off until the owner says so; the vehicles write it, so turning it off answers what waits on them. */
	public function testTheVehiclesWriteTheDefaultForBookings(): void {
		$this->assertFalse($this->service()->forUser(self::USER)['preferences']['booking_approval']);
		$this->vehicles->expects($this->once())->method('approveByDefault')->with(self::USER, false);

		$this->service()->write(self::USER, ['booking_approval' => false]);
	}

	/** Offered only to an owner of a vehicle somebody else uses or used. */
	public function testItSaysWhetherTheUserOwnsASharedVehicle(): void {
		$this->vehicles->method('ownsShared')->willReturn(true);

		$this->assertTrue($this->service()->forUser(self::USER)['owns_shared']);
	}

	/**
	 * The electricity a person charges is theirs to state: a green tariff is not the country's
	 * average. No answer is the country's figure, and the screen shows it beside the field.
	 */
	public function testItWritesThisUsersGridFactorAndClearsIt(): void {
		$this->assertNull($this->service()->forUser(self::USER)['preferences']['grid_factor']);

		$this->service()->write(self::USER, ['grid_factor' => 120]);
		$this->assertSame(120, $this->service()->forUser(self::USER)['preferences']['grid_factor']);

		// Zero is a stated answer - a tariff from nothing but wind - and not a cleared one.
		$this->service()->write(self::USER, ['grid_factor' => 0]);
		$this->assertSame(0, $this->service()->forUser(self::USER)['preferences']['grid_factor']);

		$this->service()->write(self::USER, ['grid_factor' => null]);
		$this->assertNull($this->service()->forUser(self::USER)['preferences']['grid_factor']);
	}

	/** Each country's average travels with it, so the screen can say what an empty field means. */
	public function testEachJurisdictionStatesItsGridAverage(): void {
		$grids = array_column($this->service()->forUser(self::USER)['jurisdictions'], 'grid_factor', 'key');

		$this->assertSame(344, $grids['de']['grams'] ?? null);
		$this->assertNull($grids['generic']);
	}

	public function testAPeriodALaterReleaseDroppedReadsAsTheDefault(): void {
		$this->stored['kpi_period'] = 'last-week';

		$this->assertSame('last-12', $this->service()->forUser(self::USER)['preferences']['kpi_period']);
	}

	/** @return iterable<string, array{mixed}> */
	public static function notAListOfVehicles(): iterable {
		yield 'a single uuid rather than a list' => [self::VEHICLE];
		yield 'a plate' => [['B-XY 123']];
		yield 'a number' => [[42]];
		yield 'a uuid with a character too many' => [[self::VEHICLE . 'a']];
	}

	/**
	 * Nextcloud merges its own routing parameters into every request: fields this app does not
	 * know are noise, not a bad request.
	 */
	public function testItIgnoresWhatIsNotAPreference(): void {
		$this->service()->write(self::USER, ['_route' => 'nextfleet.preferences.update', 'plate' => 'B-XY 123']);

		$this->assertSame([], $this->stored);
	}
}
