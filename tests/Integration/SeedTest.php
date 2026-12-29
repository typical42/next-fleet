<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\Command\SeedCommand;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\TripMapper;
use OCA\NextFleet\Service\Entries\DocumentService;
use OCA\NextFleet\Service\Entries\OdometerService;
use OCA\NextFleet\Service\Entries\OutageService;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Figures\KpiService;
use OCA\NextFleet\Service\Figures\MileageClaimExport;
use OCA\NextFleet\Service\Reminders\ReminderService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The demo fleet, written through the real services and read back as the vehicle header reads
 * it: the costs it seeds have to add up to the figures the screenshots and the E2E expect.
 *
 * It seeds an account of its own, which a real one has to be: the papers go into its Files.
 */
class SeedTest extends TestCase {
	use Accounts;

	private const USER = 'nextfleet-test-seed';

	/** @var array<string, array<string, mixed>> the header's figures over the last year, by plate */
	private static array $kpis = [];
	/** @var array<string, int> flagged Readings, by plate */
	private static array $flagged = [];
	/** @var array<string, list<array<string, mixed>>> the reminders as the banner reads them, by plate */
	private static array $reminders = [];
	/** The day the fleet was seeded on, which every due date is counted from. */
	private static string $today = '';

	public static function setUpBeforeClass(): void {
		self::deleteAccounts([self::USER]);
		\OCP\Server::get(IUserManager::class)->createUser(self::USER, bin2hex(random_bytes(16)));
		$tester = new CommandTester(\OCP\Server::get(SeedCommand::class));
		self::assertSame(0, $tester->execute(['user' => self::USER]), $tester->getDisplay());

		$vehicles = \OCP\Server::get(VehicleService::class);
		$kpis = \OCP\Server::get(KpiService::class);
		$odometer = \OCP\Server::get(OdometerService::class);
		$reminders = \OCP\Server::get(ReminderService::class);
		$now = \OCP\Server::get(ITimeFactory::class)->getTime();
		// The day a due date is read against, which is the server's (docs/architecture.md#time).
		self::$today = \OCP\Server::get(ITimeFactory::class)->now()->format('Y-m-d');
		foreach ($vehicles->list(self::USER) as $vehicle) {
			$plate = (string)$vehicle->getPlate();
			if (!str_starts_with($plate, 'NF-')) {
				continue;
			}
			self::$kpis[$plate] = $kpis->of(self::USER, $vehicle->getUuid(), ['from' => $now - 365 * 86400, 'to' => $now + 1, 'net' => 'true']);
			self::$flagged[$plate] = count(array_filter(
				$odometer->list(self::USER, $vehicle->getUuid()),
				static fn ($reading): bool => $reading->getFlagged(),
			));
			self::$reminders[$plate] = $reminders->list(self::USER, $vehicle->getUuid());
		}
	}

	public static function tearDownAfterClass(): void {
		self::deleteAccounts([self::USER]);
	}

	/**
	 * The only flags are the two the fleet definition promises: the derived row the Passat's last
	 * reading contradicts, and the hybrid's cluster swap. A cost row's counter that broke a chain
	 * would show up here.
	 */
	public function testNoCostRowFlagsAReading(): void {
		$this->assertSame(1, self::$flagged['NF-DE 100']);
		$this->assertSame(1, self::$flagged['NF-PH 200']);
		$this->assertSame(0, self::$flagged['NF-LW 300']);
		$this->assertSame(0, self::$flagged['NF-LK 700']);
	}

	/** Consumption per energy, in the unit the counter counts. */
	public function testEachFuelledVehicleStatesItsConsumption(): void {
		$this->assertSame(['diesel'], $this->energies('NF-DE 100'));
		$this->assertSame(['electric', 'petrol'], $this->energies('NF-PH 200'));
		$this->assertSame(['diesel'], $this->energies('NF-LW 300'));
		$this->assertSame('h', self::$kpis['NF-LW 300']['consumption'][0]['per']);
		$this->assertSame(['diesel'], $this->energies('NF-LK 700'));
		$this->assertSame('km', self::$kpis['NF-LK 700']['consumption'][0]['per']);
	}

	/** The partial and the missed previous leave the Passat at a plausible diesel figure. */
	public function testThePassatBurnsWhatAPassatBurns(): void {
		$value = self::$kpis['NF-DE 100']['consumption'][0]['value'];

		$this->assertGreaterThan(5.5, $value);
		$this->assertLessThan(6.5, $value);
	}

	/**
	 * The vehicles that measure in units of their own read their consumption in their own form,
	 * worked out from amounts and counters stored as typed, and no Reading of theirs is flagged.
	 * The figures are the fill-ups' sums: 1110 mi on 55.5 US gal, 1380 mi on 180.3 l, 1715 km on
	 * 240.3 l, 1360 km on 90 l, and 830 mi on 171 l.
	 */
	public function testAVehicleMeasuredInItsOwnUnitsReadsItsConsumptionInItsOwnForm(): void {
		$expected = [
			'NF-SD 801' => ['mpg_us', 20.0, 'mi'],
			'NF-SL 802' => ['mpg_uk', 34.8, 'mi'],
			'NF-SC 803' => ['mpg_uk', 20.2, 'km'],
			'NF-SO 804' => ['km_l', 15.1, 'km'],
			'NF-SM 805' => ['l_100km', 12.8, 'mi'],
		];
		foreach ($expected as $plate => [$unit, $value, $per]) {
			/** @var list<array{unit: ?string, per: string, value: float}> $consumption */
			$consumption = self::$kpis[$plate]['consumption'];
			$this->assertCount(1, $consumption, $plate);
			$this->assertSame([$unit, $per], [$consumption[0]['unit'], $consumption[0]['per']], $plate);
			$this->assertEqualsWithDelta($value, $consumption[0]['value'], 0.05, $plate);
			$this->assertSame(0, self::$flagged[$plate], $plate);
		}
	}

	public function testTheHybridHasAWallSideFigure(): void {
		$this->assertNotNull(self::$kpis['NF-PH 200']['wall_side']);
	}

	/** Net of VAT, with the rows nobody stated a rate for counted gross and said so. */
	public function testCostPerDistanceIsNetAndSaysWhereItIsNot(): void {
		$cost = self::$kpis['NF-DE 100']['cost'];

		$this->assertTrue($cost['net']);
		$this->assertTrue($cost['unstated']);
		$this->assertFalse($cost['incomplete']);
		$this->assertNotNull($cost['value']);
		$this->assertNotNull($cost['energy_value']);
		$this->assertNotNull($cost['tco']);
	}

	public function testTheTrailerStatesItsCostsAsATotal(): void {
		$cost = self::$kpis['NF-AH 400']['cost'];

		$this->assertNull($cost['distance']);
		$this->assertSame(16130, $cost['total']);
	}

	public function testTheTruckStatesTheHoursItRan(): void {
		$this->assertSame(248, self::$kpis['NF-LK 700']['hours']);
	}

	/** What the truck burns and costs per engine hour, which the per-hour tiles show. */
	public function testTheTruckStatesItsFiguresPerEngineHour(): void {
		$perHour = self::$kpis['NF-LK 700']['consumption_per_hour'];

		$this->assertNotEmpty($perHour, 'no hour segment closed in the year');
		$this->assertSame('h', $perHour[0]['per']);
		$this->assertGreaterThan(4.5, $perHour[0]['value']);
		$this->assertLessThan(6.0, $perHour[0]['value']);
		$this->assertNotNull(self::$kpis['NF-LK 700']['cost']['value_per_hour']);
		$this->assertNotNull(self::$kpis['NF-LK 700']['cost']['energy_value_per_hour']);
	}

	/**
	 * The inspection the due banner and the job have something to say about: three weeks out, so
	 * it is a month past its first warning point and the demo shows an amber reminder.
	 */
	public function testAnInspectionIsDueInAboutThreeWeeks(): void {
		$inspection = $this->reminder('NF-PH 200', 'hu_au');

		$this->assertSame('date', $inspection['mode']);
		$this->assertGreaterThan(self::$today, $inspection['due_date']);
		$this->assertLessThanOrEqual($this->dayIn(28), $inspection['due_date']);
		$this->assertGreaterThanOrEqual($this->dayIn(14), $inspection['due_date']);
		$this->assertSame('warned', $inspection['state']);
	}

	/**
	 * By kilometres, past its lead and with a pace behind it, so the banner has both a warned
	 * reminder and an estimated date rather than "not enough data yet".
	 */
	public function testTheOilChangeIsByKilometresAndEstimatesADate(): void {
		$oil = $this->reminder('NF-DE 100', 'oil_change');

		$this->assertSame('odo', $oil['mode']);
		$this->assertNull($oil['due_date']);
		$this->assertSame(15000, $oil['recur_odo']);
		$this->assertSame('warned', $oil['state']);
		$this->assertNotNull($oil['estimate'], 'the Passat has no pace to estimate the oil change from');
		$this->assertGreaterThan(self::$today, $oil['estimate']);
	}

	/**
	 * A truck is inspected twice as often as a car (lib/Jurisdiction/De/InspectionScheme.php), and
	 * the interval is the scheme's: the fleet states the due date and nothing else.
	 */
	public function testTheTruckIsInspectedEveryTwelveMonths(): void {
		$this->assertSame(12, $this->reminder('NF-LK 700', 'hu_au')['recur_months']);
		$this->assertSame(24, $this->reminder('NF-PH 200', 'hu_au')['recur_months']);
		// Far enough out to be the green one in the overview's traffic light.
		$this->assertSame('planned', $this->reminder('NF-LK 700', 'hu_au')['state']);
	}

	/**
	 * Statistics charts a month: over the year before the run, no 30-day stretch of the
	 * Passat's is empty, so whichever months the seeding date puts on screen have bars.
	 */
	public function testThePassatHasACostInEveryMonthOfItsYear(): void {
		$kpis = \OCP\Server::get(KpiService::class);
		$now = \OCP\Server::get(ITimeFactory::class)->getTime();
		$uuid = $this->uuid('NF-DE 100');

		for ($month = 0; $month < 12; $month++) {
			$to = $now + 1 - $month * 30 * 86400;
			$cost = $kpis->of(self::USER, $uuid, ['from' => $to - 30 * 86400, 'to' => $to, 'net' => 'false'])['cost'];
			$this->assertNotNull($cost['total'], 'nothing to chart ' . $month . ' months back');
		}
	}

	/** The Fahrzeugschein on the vehicle screen, and the HU/AU's invoice behind its paperclip. */
	public function testThePassatCarriesItsPapers(): void {
		$papers = \OCP\Server::get(DocumentService::class)->list(self::USER, $this->uuid('NF-DE 100'));

		$this->assertSame(['registration', 'receipt'], array_column($papers, 'kind'));
		$this->assertNotContains(null, array_column($papers, 'name'), 'a seeded paper whose file is gone');
		$this->assertNull($papers[0]['linked_type']);
		$this->assertSame('maintenance', $papers[1]['linked_type']);
	}

	/**
	 * A business trip the mileage claim values at the statutory 0,30 €/km (De\RateProvider), and a
	 * private one it leaves out.
	 */
	public function testTheMileageClaimValuesTheBusinessTrip(): void {
		$trips = \OCP\Server::get(TripMapper::class)->findAnyStartedBetween(
			(int)\OCP\Server::get(VehicleGate::class)->reach(self::USER, 'view', $this->uuid('NF-DE 100'))->getId(),
			0,
			PHP_INT_MAX,
		);
		$this->assertSame(['business', 'private'], array_map(static fn (Trip $trip): string => (string)$trip->getCategory(), $trips));
		$business = $trips[0];
		$year = (int)(new \DateTimeImmutable('@' . ($business->getStartedAt() + 60 * $business->getStartedAtOff())))->format('Y');

		$page = (string)\OCP\Server::get(MileageClaimExport::class)->year(self::USER, $this->uuid('NF-DE 100'), $year);

		$this->assertStringContainsString('Kundentermin', $page);
		$this->assertStringNotContainsString('Einkauf', $page);
		// 90 km at 0,30 €.
		$this->assertStringContainsString('27,00', $page);
	}

	/** Each Status has a card to show: a workshop with a day still ahead, and a Defective vehicle that says why. */
	public function testTheTruckIsInTheWorkshopAndTheTractorDefective(): void {
		$status = [];
		foreach (\OCP\Server::get(VehicleService::class)->list(self::USER) as $vehicle) {
			$carried = $vehicle->jsonSerialize()['status'];
			if ($carried !== null) {
				$status[(string)$vehicle->getPlate()] = $carried;
			}
		}
		ksort($status);

		$this->assertSame(['NF-LK 700' => 'workshop', 'NF-LW 300' => 'defective'], array_map(static fn (array $one): string => $one['value'], $status));
		$this->assertGreaterThan(self::$today, $status['NF-LK 700']['expected_back']);
		$this->assertSame('MAN Truck & Bus Service', $status['NF-LK 700']['workshop']);
		$this->assertNotEmpty($status['NF-LW 300']['note']);
	}

	/** Ready now, with a breakdown that led to the workshop: two past outages, end to start. */
	public function testThePassatHasAHistoryAndIsReady(): void {
		$outages = \OCP\Server::get(OutageService::class)->list(self::USER, $this->uuid('NF-DE 100'));

		$this->assertSame(['workshop', 'defective'], array_column($outages, 'status'));
		$this->assertNotContains(null, array_column($outages, 'ended_at'));
		$this->assertSame($outages[1]['ended_at'], $outages[0]['started_at']);
	}

	private function uuid(string $plate): string {
		foreach (\OCP\Server::get(VehicleService::class)->list(self::USER) as $vehicle) {
			if ($vehicle->getPlate() === $plate) {
				return $vehicle->getUuid();
			}
		}
		$this->fail('the demo fleet has no ' . $plate);
	}

	/** @return array<string, mixed> */
	private function reminder(string $plate, string $key): array {
		foreach (self::$reminders[$plate] ?? [] as $reminder) {
			if ($reminder['template_key'] === $key) {
				return $reminder;
			}
		}
		$this->fail('the demo fleet has no ' . $key . ' on ' . $plate);
	}

	private function dayIn(int $days): string {
		return (new \DateTimeImmutable(self::$today))->modify('+' . $days . ' day')->format('Y-m-d');
	}

	/** @return list<string> */
	private function energies(string $plate): array {
		$energies = array_values(array_unique(array_column(self::$kpis[$plate]['consumption'], 'energy')));
		sort($energies);

		return $energies;
	}
}
