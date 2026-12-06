<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Controller\PreferencesController;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Units\UnitDefaults;
use OCP\AppFramework\Http;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * The settings screen against the real user config: what the route stores, and what the next
 * vehicle is written under because of it. The two halves are in different classes and agree only
 * on a config key, so nothing but a run through both proves they still meet.
 *
 * It writes to the instance it runs against (docs/development.md#testing).
 */
class PreferencesTest extends TestCase {
	/** Not Nextcloud accounts: user config is keyed by a string, and these are two of them. */
	private const OWNER = 'nextfleet-test-alice';
	private const STRANGER = 'nextfleet-test-bob';

	private VehicleService $vehicles;
	private IConfig $config;

	protected function setUp(): void {
		$this->vehicles = \OCP\Server::get(VehicleService::class);
		$this->config = \OCP\Server::get(IConfig::class);
		$this->forget();
		// Both read German, so a vehicle nobody chose a Country for is under de (UnitDefaults).
		foreach ([self::OWNER, self::STRANGER] as $person) {
			$this->config->setUserValue($person, 'core', 'locale', 'de_DE');
		}
	}

	protected function tearDown(): void {
		$this->forget();
	}

	/** The setting and the rows this suite invents, gone for real. */
	private function forget(): void {
		foreach ([self::OWNER, self::STRANGER] as $person) {
			$this->config->deleteUserValue($person, 'core', 'locale');
			$this->config->deleteUserValue($person, Application::APP_ID, 'jurisdiction');
			foreach (array_keys(UnitDefaults::UNITS) as $unit) {
				$this->config->deleteUserValue($person, Application::APP_ID, $unit);
			}
			$this->config->deleteUserValue($person, Application::APP_ID, 'dismissed_hints');
			$this->config->deleteUserValue($person, Application::APP_ID, 'dismissed_logbook_hints');
			$this->config->deleteUserValue($person, Application::APP_ID, 'reclaim_vat');
			$this->config->deleteUserValue($person, Application::APP_ID, 'kpi_period');
		}

		$db = \OCP\Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->delete('fleet_vehicles')
			->where($qb->expr()->in(
				'user_id',
				$qb->createNamedParameter([self::OWNER, self::STRANGER], $qb::PARAM_STR_ARRAY),
			));
		$qb->executeStatement();
	}

	/**
	 * The controller as a route reaches it, with a session that is whoever is asking.
	 *
	 * @param array<string, mixed> $params
	 */
	private function controller(array $params = [], string $userId = self::OWNER): PreferencesController {
		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn($params);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($userId);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return new PreferencesController(
			Application::APP_ID,
			$request,
			\OCP\Server::get(\OCA\NextFleet\Service\Account\PreferencesService::class),
			$session,
		);
	}

	/** A user who has never opened the screen sees their locale's answer and every country. */
	public function testTheScreenOpensOnTheLocalesJurisdiction(): void {
		$response = $this->controller()->index();

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('de', $response->getData()['preferences']['jurisdiction']);
		$this->assertSame(['de', 'generic'], array_column($response->getData()['jurisdictions'], 'key'));
	}

	/** A setting is a default for the next vehicle, never a migration of the ones that exist. */
	public function testWhatTheScreenSavesIsWhatTheNextVehicleIsWrittenUnder(): void {
		$before = $this->vehicles->create(self::OWNER, []);

		$this->assertSame(
			Http::STATUS_OK,
			$this->controller(['jurisdiction' => 'generic'])->update()->getStatus(),
		);
		$after = $this->vehicles->create(self::OWNER, []);

		$this->assertSame('generic', $after->getJurisdiction());
		$this->assertSame('EUR', $after->getCurrency(), 'the generic profile states none, so the region of the locale does');
		$this->assertSame('de', $this->vehicles->find(self::OWNER, $before->getUuid())->getJurisdiction());
	}

	/** Nobody chooses anything: the locale alone gives miles, US gallons, mpg and dollars. */
	public function testAUserInTheUnitedStatesGetsAmericanUnitsWithoutChoosing(): void {
		$this->config->setUserValue(self::OWNER, 'core', 'locale', 'en_US');

		$shown = $this->controller()->index()->getData()['preferences'];
		$vehicle = $this->vehicles->create(self::OWNER, []);

		$this->assertSame(
			['generic', 'mi', 'us_gal', 'kg', 'mpg_us'],
			[$shown['jurisdiction'], $shown['odo_unit'], $shown['volume_unit'], $shown['gas_unit'], $shown['consumption_unit']],
		);
		$this->assertSame(
			['generic', 'mi', 'us_gal', 'kg', 'mpg_us', 'USD'],
			[$vehicle->getJurisdiction(), $vehicle->getOdoUnit(), $vehicle->getVolumeUnit(), $vehicle->getGasUnit(), $vehicle->getConsumptionUnit(), $vehicle->getCurrency()],
		);
	}

	/** The units saved beside the Country are what the next vehicle takes; the Country stays the locale's. */
	public function testTheUnitsTheScreenSavesAreWhatTheNextVehicleTakes(): void {
		$saved = $this->controller(['odo_unit' => 'mi', 'volume_unit' => 'l', 'consumption_unit' => 'l_100km'])->update();
		$vehicle = $this->vehicles->create(self::OWNER, []);

		$this->assertSame(Http::STATUS_OK, $saved->getStatus());
		$this->assertSame(['de', 'mi', 'l', 'l_100km', 'EUR'], [$vehicle->getJurisdiction(), $vehicle->getOdoUnit(), $vehicle->getVolumeUnit(), $vehicle->getConsumptionUnit(), $vehicle->getCurrency()]);
	}

	/**
	 * A dismissed hint is a preference, not browser state
	 * (docs/ui.md#details-that-decide-whether-it-feels-easy): a fresh read sees it.
	 */
	public function testADismissedHintIsStillDismissedForTheNextSession(): void {
		$vehicle = $this->vehicles->create(self::OWNER, [])->getUuid();

		$saved = $this->controller(['dismissed_hints' => [$vehicle]])->update();

		$this->assertSame(Http::STATUS_OK, $saved->getStatus());
		$this->assertSame([$vehicle], $saved->getData()['preferences']['dismissed_hints']);
		$this->assertSame([$vehicle], $this->controller()->index()->getData()['preferences']['dismissed_hints']);
	}

	/** The logbook question's answer is kept the same way, in a list of its own. */
	public function testADismissedLogbookQuestionIsStillDismissedForTheNextSession(): void {
		$vehicle = $this->vehicles->create(self::OWNER, [])->getUuid();

		$this->controller(['dismissed_logbook_hints' => [$vehicle]])->update();

		$read = $this->controller()->index()->getData()['preferences'];
		$this->assertSame([$vehicle], $read['dismissed_logbook_hints']);
		$this->assertSame([], $read['dismissed_hints']);
	}

	/** The JSON body's boolean survives the request and the config's strings alike. */
	public function testVatAndThePeriodAreStillChosenForTheNextSession(): void {
		$saved = $this->controller(['reclaim_vat' => true, 'kpi_period' => 'this-year'])->update();

		$this->assertSame(Http::STATUS_OK, $saved->getStatus());
		$read = $this->controller()->index()->getData()['preferences'];
		$this->assertTrue($read['reclaim_vat']);
		$this->assertSame('this-year', $read['kpi_period']);
	}

	/** The screen offers the registration list, so the list is what it may send back. */
	public function testACountryNobodyRegisteredIsRefusedAndNothingIsStored(): void {
		$response = $this->controller(['jurisdiction' => 'zz'])->update();

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		$this->assertSame('', $this->config->getUserValue(self::OWNER, Application::APP_ID, 'jurisdiction', ''));
	}

	/**
	 * The route names no user, so a preference is reached through the session alone
	 * (docs/security.md). The IDOR sweep walks these routes but has no second user to check this.
	 */
	public function testOnePersonsChoiceIsNotAnothers(): void {
		$this->controller(['jurisdiction' => 'generic'], self::OWNER)->update();

		$this->assertSame(
			'de',
			$this->controller([], self::STRANGER)->index()->getData()['preferences']['jurisdiction'],
		);
	}

	/**
	 * Nothing registers these classes (lib/AppInfo/Application.php), so the container builds the
	 * chain from constructor types alone; a route it cannot build is a 500 no unit test sees.
	 */
	public function testTheControllerIsBuiltFromItsConstructorTypesAlone(): void {
		$this->assertInstanceOf(
			PreferencesController::class,
			\OCP\Server::get(PreferencesController::class),
		);
	}
}
