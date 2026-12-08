<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Figures;

use OCA\NextFleet\Db\Audit;
use OCA\NextFleet\Db\AuditMapper;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\TripMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Exception\AccessDeniedException;
use OCA\NextFleet\Jurisdiction\De\Profile as GermanProfile;
use OCA\NextFleet\Jurisdiction\IClaimRenderer;
use OCA\NextFleet\Jurisdiction\IJurisdiction;
use OCA\NextFleet\Jurisdiction\ILogbookRules;
use OCA\NextFleet\Jurisdiction\IRateProvider;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Jurisdiction\MileageClaim;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCA\NextFleet\Service\Figures\Completeness;
use OCA\NextFleet\Service\Figures\LogbookPeriods;
use OCA\NextFleet\Service\Figures\MileageClaimExport;
use OCP\IDateTimeZone;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * What the core hands a country to print as a mileage claim: which trips it values, at which rate,
 * and what it leaves out of the total. How it prints is tests/Country's.
 */
class MileageClaimExportTest extends TestCase {
	private const VEHICLE = '0195e2f1-0000-4000-8000-000000000001';
	private const VEHICLE_ID = 7;
	private const OWNER = 'alice';
	private const DRIVER = 'carol';
	private const SOURCE = 'https://example.org/the-rate';

	/** @var list<Trip> */
	private array $tripRows = [];
	private int $nextId = 1;
	private string $odoUnit = 'km';
	/** The plate the vehicle carries today. */
	private ?string $plate = 'B-XY 123';
	/** The type the vehicle has today. */
	private string $type = 'car';
	/** The vehicle's jurisdiction today. */
	private string $jurisdiction = 'somewhere';
	/** @var list<Audit> the vehicle's trail */
	private array $trail = [];
	/** The distance the rate pays for. */
	private string $rateUnit = 'km';
	private bool $hasRates = true;
	private bool $hasRenderer = true;
	/** Whether the owner shares the costs with the driver. */
	private bool $costsShared = true;
	private ?MileageClaim $printed = null;
	/** @var list<string> the local days a rate was asked for */
	private array $asked = [];
	/** @var list<array<string, mixed>> */
	private array $logged = [];

	private function service(): MileageClaimExport {
		$trips = $this->createMock(TripMapper::class);
		$trips->method('findAnyStartedBetween')->willReturnCallback(
			fn (int $vehicleId, int $from, int $to): array => array_values(array_filter(
				$this->tripRows,
				static fn (Trip $trip): bool => $trip->getVehicleId() === $vehicleId
					&& $trip->getStartedAt() >= $from && $trip->getStartedAt() < $to,
			)),
		);

		$gate = $this->createMock(VehicleGate::class);
		$gate->method('reach')->willReturnCallback(
			function (string $userId, string $operation): Vehicle {
				$driverMay = $this->costsShared ? [VehicleAccess::VIEW, VehicleAccess::COSTS] : [VehicleAccess::VIEW];
				if ($userId !== self::OWNER && !($userId === self::DRIVER && in_array($operation, $driverMay, true))) {
					throw new AccessDeniedException();
				}

				return Vehicle::fromRow([
					'id' => self::VEHICLE_ID,
					'uuid' => self::VEHICLE,
					'plate' => $this->plate,
					'vehicle_type' => $this->type,
					'odo_unit' => $this->odoUnit,
					'jurisdiction' => $this->jurisdiction,
				]);
			},
		);

		// Nothing stated before 2 January, 30 ct from then, 35 ct from July: enough steps to see
		// which day each trip was valued on. 30,5 ct from October gives a line half a cent, and
		// 33,3 ct from December a line under half.
		$rates = $this->createMock(IRateProvider::class);
		$rates->method('mileageRateAt')->willReturnCallback(function (string $type, \DateTimeInterface $when): ?int {
			$day = $when->format('Y-m-d');
			$this->asked[] = $type . ' ' . $day;

			return match (true) {
				$day >= '2026-12-01' => 333,
				$day >= '2026-10-01' => 305,
				$day >= '2026-07-01' => 350,
				$day >= '2026-01-02' => 300,
				default => null,
			};
		});
		$rates->method('mileageSourceUrl')->willReturn(self::SOURCE);
		$rates->method('mileageUnit')->willReturnCallback(fn (): string => $this->rateUnit);

		$renderer = $this->createMock(IClaimRenderer::class);
		$renderer->method('render')->willReturnCallback(function (MileageClaim $claim): string {
			$this->printed = $claim;

			return '<!DOCTYPE html>printed';
		});

		// A business trip must state the plate and its purpose and nothing else, so the other
		// tests' trips are complete.
		$rules = $this->createMock(ILogbookRules::class);
		$rules->method('mandatoryFields')->willReturnCallback(
			static fn (string $category): array => $category === Trip::BUSINESS ? ['plate', 'purpose'] : [],
		);

		$profile = $this->createMock(IJurisdiction::class);
		$profile->method('logbookRules')->willReturn($rules);
		$profile->method('rates')->willReturnCallback(fn (): ?IRateProvider => $this->hasRates ? $rates : null);
		$profile->method('claimRenderer')->willReturnCallback(fn (): ?IClaimRenderer => $this->hasRenderer ? $renderer : null);
		// Germany's key stands for a country with no rates here, so a page can tell the two apart.
		$none = $this->createMock(IJurisdiction::class);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $class): IJurisdiction => $class === GermanProfile::class ? $none : $profile,
		);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('info')->willReturnCallback(function (string|\Stringable $message, array $context = []): void {
			$this->logged[] = $context;
		});

		$jurisdictions = new Jurisdictions($container);

		$audit = $this->createMock(AuditMapper::class);
		$audit->method('findForEntity')->willReturnCallback(fn (): array => $this->trail);
		$zone = $this->createMock(IDateTimeZone::class);
		$zone->method('getTimeZone')->willReturn(new \DateTimeZone('UTC'));

		return new MileageClaimExport($gate, $trips, $jurisdictions, new Completeness($jurisdictions, new LogbookPeriods($audit)), $logger, new LogbookPeriods($audit), $zone);
	}

	/** @param array<string, mixed> $row */
	private function trip(string $local, array $row = []): Trip {
		$id = $this->nextId++;
		$startedAt = (new \DateTimeImmutable($local . '+01:00'))->getTimestamp();
		$trip = Trip::fromRow($row + [
			'id' => $id,
			'uuid' => sprintf('0195e2f1-0000-4000-8000-%012d', $id),
			'vehicle_id' => self::VEHICLE_ID,
			'started_at' => $startedAt,
			'started_at_off' => 60,
			'ended_at' => $startedAt + 3600,
			'ended_at_off' => 60,
			'distance' => 100,
			'purpose' => 'Abnahme',
			'category' => Trip::BUSINESS,
			'created_by' => self::OWNER,
		]);
		$this->tripRows[] = $trip;

		return $trip;
	}

	private function claim(string $userId = self::OWNER): MileageClaim {
		$this->assertSame('<!DOCTYPE html>printed', $this->service()->year($userId, self::VEHICLE, 2026));
		$this->assertNotNull($this->printed);

		return $this->printed;
	}

	/**
	 * A plate cleared after the year, as a car deregistered: the trail says the year's trips ran
	 * under it, so each is complete and summed, though the vehicle carries none today.
	 */
	public function testATripCountsByThePlateItRanUnderNotTodays(): void {
		$this->plate = null;
		$this->trail[] = Audit::fromRow([
			'id' => 1,
			'entity' => Audit::VEHICLE,
			'entity_id' => self::VEHICLE_ID,
			'diff_json' => json_encode(['change' => 'edited', 'fields' => ['plate' => ['B-XY 123', null]]]),
			'created_at' => (new \DateTimeImmutable('2027-03-01T00:00:00Z'))->getTimestamp(),
			'created_by' => self::OWNER,
		]);
		$this->trip('2026-06-10T08:00:00');

		$claim = $this->claim();

		$this->assertSame([], $claim->lines[0]['missing']);
		// 100 km × 30,0 ct.
		$this->assertSame(3000, $claim->total);
		$this->assertSame(100, $claim->distance);
	}

	/** One row of the vehicle's trail, changing `$column` at `$at`. */
	private function changed(string $column, mixed $before, mixed $after, string $at): void {
		$this->trail[] = Audit::fromRow([
			'id' => count($this->trail) + 1,
			'entity' => Audit::VEHICLE,
			'entity_id' => self::VEHICLE_ID,
			'diff_json' => json_encode(['change' => 'edited', 'fields' => [$column => [$before, $after]]]),
			'created_at' => (new \DateTimeImmutable($at))->getTimestamp(),
			'created_by' => self::OWNER,
		]);
	}

	/**
	 * A type changed after the year does not reach back into it: its trips are valued as the
	 * vehicle stood when the year ended, so a change inside the year counts for all of it.
	 */
	public function testAPastYearIsValuedByTheTypeItEndedWith(): void {
		$this->type = 'motorcycle';
		$this->changed('vehicle_type', 'van', 'car', '2026-05-01T00:00:00Z');
		$this->changed('vehicle_type', 'car', 'motorcycle', '2027-02-01T00:00:00Z');
		$this->trip('2026-03-02T08:00:00');

		$this->claim();

		$this->assertSame(['car 2026-03-02'], $this->asked);
	}

	/**
	 * A vehicle moved after the year to a country with no claim still has the claim of the year it
	 * was in one, with that country's rates and rules.
	 */
	public function testAPastYearIsReadUnderTheRulesetItEndedWith(): void {
		$this->jurisdiction = 'de';
		$this->changed('jurisdiction', 'somewhere', 'de', '2027-02-01T00:00:00Z');
		$this->trip('2026-03-02T08:00:00', ['purpose' => null]);

		$claim = $this->claim();

		$this->assertSame(['purpose'], $claim->lines[0]['missing']);
		$this->assertSame(self::SOURCE, $claim->sourceUrl);
		$this->assertSame('somewhere', $claim->vehicle->getJurisdiction());
	}

	/**
	 * The page names the vehicle by every plate it carried in the year, not by today's: one given
	 * before the year and replaced inside it, the new one, and none of the plates after.
	 */
	public function testThePageNamesTheVehicleByThePlatesOfItsYear(): void {
		$this->plate = 'K-ZZ 9';
		$this->changed('plate', 'B-XY 123', 'M-AB 1', '2026-05-01T00:00:00Z');
		$this->changed('plate', 'M-AB 1', null, '2027-01-01T00:00:00+01:00');
		$this->changed('plate', null, 'K-ZZ 9', '2027-03-01T00:00:00Z');

		$this->assertSame('B-XY 123, M-AB 1', $this->claim()->vehicle->getPlate());
	}

	/** A plate given back is named again, so the last plate named is the one the year ended with. */
	public function testAPlateGivenBackInTheYearIsNamedAgain(): void {
		$this->changed('plate', 'B-XY 123', 'M-AB 1', '2026-03-01T00:00:00Z');
		$this->changed('plate', 'M-AB 1', null, '2026-05-01T00:00:00Z');
		$this->changed('plate', null, 'B-XY 123', '2026-07-01T00:00:00Z');

		$this->assertSame('B-XY 123, M-AB 1, B-XY 123', $this->claim()->vehicle->getPlate());
	}

	/** @return list<?int> */
	private static function amounts(MileageClaim $claim): array {
		return array_map(static fn (array $line): ?int => $line['amount'], $claim->lines);
	}

	/**
	 * Business trips only: a commute is a different deduction, a private trip is none, and a
	 * voided trip was never driven as far as the claim is concerned.
	 */
	public function testItValuesTheYearsBusinessTripsAndNothingElse(): void {
		$this->trip('2026-03-02T08:00:00', ['distance' => 120]);
		$this->trip('2026-03-03T08:00:00', ['category' => Trip::COMMUTE]);
		$this->trip('2026-03-04T08:00:00', ['category' => Trip::PRIVATE]);
		$this->trip('2026-03-05T08:00:00', ['deleted_at' => 1772700000]);
		$this->trip('2026-03-06T08:00:00', ['distance' => null, 'start_odo' => 50000, 'end_odo' => 50033]);

		$claim = $this->claim();

		$this->assertSame(2026, $claim->year);
		$this->assertSame(self::SOURCE, $claim->sourceUrl);
		$this->assertSame([1, 5], array_map(static fn (array $line): int => (int)$line['trip']->getId(), $claim->lines));
		$this->assertSame([120, 33], array_map(static fn (array $line): ?int => $line['distance'], $claim->lines));
		// 120 km × 30,0 ct and 33 km × 30,0 ct, in cents.
		$this->assertSame([3600, 990], self::amounts($claim));
		$this->assertSame(4590, $claim->total);
		$this->assertSame(153, $claim->distance);
	}

	/**
	 * A trip is valued at the rate on the day it set off there, not in UTC: 00:30 on 1 July in
	 * Berlin is still 30 June in UTC, and takes July's rate.
	 */
	public function testEachTripTakesTheRateOnItsOwnDay(): void {
		$this->trip('2026-06-30T12:00:00');
		$this->trip('2026-07-01T00:30:00', ['started_at_off' => 120, 'started_at' => gmmktime(22, 30, 0, 6, 30, 2026)]);

		$claim = $this->claim();

		$this->assertSame([300, 350], array_map(static fn (array $line): ?int => $line['rate'], $claim->lines));
		$this->assertSame(['car 2026-06-30', 'car 2026-07-01'], $this->asked);
		$this->assertSame(6500, $claim->total);
	}

	/**
	 * A day the table does not cover, or a trip whose kilometres nobody stated, prints with no
	 * amount and stays out of the total: a sum that silently counts it as nothing is wrong.
	 */
	public function testWhatCannotBeValuedIsLeftOutOfTheTotal(): void {
		$this->trip('2026-01-01T10:00:00');
		$this->trip('2026-01-02T10:00:00', ['distance' => null, 'end_odo' => 50000]);
		$this->trip('2026-01-03T10:00:00', ['distance' => 40]);

		$claim = $this->claim();

		$this->assertSame([null, null, 1200], self::amounts($claim));
		$this->assertNull($claim->lines[0]['rate']);
		$this->assertNull($claim->lines[1]['distance']);
		$this->assertSame(1200, $claim->total);
		$this->assertSame(40, $claim->distance);
	}

	/**
	 * Counters the wrong way round, kept from before the sheet refused them, state no distance: a
	 * negative line would lower the claim by kilometres nobody drove backwards.
	 */
	public function testABackwardsTripIsNoDistanceAndLowersNothing(): void {
		$this->trip('2026-03-02T08:00:00', ['distance' => null, 'start_odo' => 50040, 'end_odo' => 50000]);
		$this->trip('2026-03-03T08:00:00', ['distance' => 40]);

		$claim = $this->claim();

		$this->assertNull($claim->lines[0]['distance']);
		$this->assertSame([null, 1200], self::amounts($claim));
		$this->assertSame(1200, $claim->total);
		$this->assertSame(40, $claim->distance);
	}

	/**
	 * What the Finanzamt would not accept stays on the page, marked, and out of the total: a trip
	 * that leaves a required field unstated, and a Reconciliation Trip, which was worked out from
	 * the counter rather than recorded as driven.
	 */
	public function testIncompleteAndDerivedTripsAreListedButLeftOutOfTheTotal(): void {
		$this->trip('2026-03-02T08:00:00', ['distance' => 120]);
		$this->trip('2026-03-03T08:00:00', ['distance' => 40, 'purpose' => null]);
		$this->trip('2026-03-04T08:00:00', ['distance' => 10, 'reconciled' => true]);

		$claim = $this->claim();

		$this->assertSame([[], ['purpose'], []], array_map(static fn (array $line): array => $line['missing'] ?? [], $claim->lines));
		$this->assertSame([false, false, true], array_map(static fn (array $line): bool => $line['reconciled'] ?? false, $claim->lines));
		// Each is still valued, so the reader sees what completing it is worth.
		$this->assertSame([3600, 1200, 300], self::amounts($claim));
		$this->assertSame(3600, $claim->total);
		$this->assertSame(120, $claim->distance);
	}

	/** Half a cent rounds up, line by line, so the lines printed add up to the total printed. */
	public function testEachLineRoundsHalfACentUp(): void {
		$this->trip('2026-10-02T08:00:00', ['distance' => 1]);
		$this->trip('2026-10-03T08:00:00', ['distance' => 3]);

		$claim = $this->claim();

		// 1 km × 30,5 ct = 30,5 ct and 3 km × 30,5 ct = 91,5 ct.
		$this->assertSame([31, 92], self::amounts($claim));
		$this->assertSame(123, $claim->total);
	}

	/**
	 * Under half a cent rounds down, line by line: three lines of 33,3 ct claim 99 ct, where
	 * rounding the sum would claim 1 €, and rounding up would claim 1,02 €.
	 */
	public function testEachLineRoundsLessThanHalfACentDown(): void {
		foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $day) {
			$this->trip($day . 'T08:00:00', ['distance' => 1]);
		}

		$claim = $this->claim();

		$this->assertSame([33, 33, 33], self::amounts($claim));
		$this->assertSame(99, $claim->total);
	}

	/** Nothing valued is "not stated", never a claim of 0,00 €. */
	public function testAYearWithNothingValuedHasNoTotal(): void {
		$this->trip('2026-01-01T10:00:00');

		$claim = $this->claim();

		$this->assertCount(1, $claim->lines);
		$this->assertNull($claim->total);
		$this->assertNull($claim->distance);
	}

	/** A trip belongs to the year it set off in where it set off, as in the Fahrtenbuch. */
	public function testTheYearIsTheTripsOwn(): void {
		$this->trip('2026-01-01T00:30:00');
		$this->trip('2027-01-01T00:30:00');

		$claim = $this->claim();

		$this->assertCount(1, $claim->lines);
		$this->assertSame('car 2026-01-01', $this->asked[0]);
	}

	/** A claim is personal: each reader's lists the trips they entered, and nobody else's. */
	public function testItListsOnlyTheTripsTheReaderEntered(): void {
		$this->trip('2026-03-02T08:00:00', ['distance' => 120]);
		$this->trip('2026-03-03T08:00:00', ['distance' => 40, 'created_by' => self::DRIVER]);

		$this->assertSame([3600], self::amounts($this->claim(self::OWNER)));
		$this->assertSame([1200], self::amounts($this->claim(self::DRIVER)));
	}

	public function testADriverMayReadItAndAStrangerMayNot(): void {
		$this->claim(self::DRIVER);

		$this->expectException(AccessDeniedException::class);
		$this->service()->year('mallory', self::VEHICLE, 2026);
	}

	/**
	 * The claim puts a money value on the trips, so it is read with the costs: a driver the
	 * owner keeps them from has the logbook, not the claim.
	 */
	public function testADriverTheCostsAreKeptFromHasNoClaim(): void {
		$this->costsShared = false;

		$this->expectException(AccessDeniedException::class);
		$this->service()->year(self::DRIVER, self::VEHICLE, 2026);
	}

	/** Who read which vehicle's claim is logged by ids, as the logbook is (docs/security.md). */
	public function testReadingItIsLogged(): void {
		$this->claim();

		$this->assertSame([['app' => 'nextfleet', 'user' => self::OWNER, 'vehicle' => self::VEHICLE, 'year' => 2026]], $this->logged);
	}

	/**
	 * A counter in miles under a rate per kilometre: each trip keeps its miles as read, and is
	 * valued by its own kilometres, rounded half up alone, so the lines add up to the sums.
	 */
	public function testMilesAreValuedByEachTripsWholeKilometres(): void {
		$this->odoUnit = 'mi';
		$this->trip('2026-03-02T08:00:00', ['distance' => 10]);
		$this->trip('2026-03-03T08:00:00', ['distance' => 311]);
		$this->trip('2026-03-04T08:00:00', ['distance' => null, 'end_odo' => 50000]);

		$claim = $this->claim();

		$this->assertSame('km', $claim->unit);
		$this->assertSame([10, 311, null], array_map(static fn (array $line): ?int => $line['read'], $claim->lines));
		// 16.09344 km and 500.505984 km.
		$this->assertSame([16, 501, null], array_map(static fn (array $line): ?int => $line['distance'], $claim->lines));
		// 16 km × 30,0 ct and 501 km × 30,0 ct.
		$this->assertSame([480, 15030, null], self::amounts($claim));
		$this->assertSame(15510, $claim->total);
		$this->assertSame(517, $claim->distance);
	}

	/** A car counting kilometres under a rate per mile. */
	public function testKilometresAreValuedByEachTripsWholeMilesUnderARatePerMile(): void {
		$this->rateUnit = 'mi';
		$this->trip('2026-03-02T08:00:00', ['distance' => 100]);

		$claim = $this->claim();

		$this->assertSame('mi', $claim->unit);
		$this->assertSame(100, $claim->lines[0]['read']);
		// 62.137… mi × 30,0 ct.
		$this->assertSame(62, $claim->lines[0]['distance']);
		$this->assertSame([1860], self::amounts($claim));
	}

	/**
	 * Unavailable, not empty: where the country states no rate, prints no claim, or the vehicle
	 * counts hours, which no rate per distance values.
	 */
	public function testThereIsNoClaimWithoutARateAPageOrADistance(): void {
		$this->trip('2026-03-02T08:00:00');

		$this->hasRates = false;
		$this->assertNull($this->service()->year(self::OWNER, self::VEHICLE, 2026));

		$this->hasRates = true;
		$this->hasRenderer = false;
		$this->assertNull($this->service()->year(self::OWNER, self::VEHICLE, 2026));

		$this->hasRenderer = true;
		$this->odoUnit = 'h';
		$this->assertNull($this->service()->year(self::OWNER, self::VEHICLE, 2026));

		$this->assertNull($this->printed);
		$this->assertSame([], $this->logged);
	}
}
