<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Figures;

use OCA\NextFleet\Db\Energy;
use OCA\NextFleet\Db\EnergyMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Jurisdiction\IJurisdiction;
use OCA\NextFleet\Jurisdiction\IRateProvider;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Service\Figures\EmissionService;
use PHPUnit\Framework\TestCase;

/**
 * A fuel factor counts grams per litre, or per kilogram for CNG (IRateProvider::emissionFactorAt()),
 * so an amount in another unit is worked out in litres or kilograms first; the stored amount stays as
 * filled.
 */
class EmissionServiceTest extends TestCase {
	/** 2650 g of CO₂ per litre of diesel, 344 g per kWh from the grid. */
	private const DIESEL = 2650;
	private const GRID = 344;
	/** A test factor per kilogram of CNG, not a country's. */
	private const CNG = 2500;

	public function testALitreBurnsAtItsFactor(): void {
		$this->assertSame(106000, $this->grams('l', 'diesel', 40000));
	}

	/** 10 US gallons are 37.85411784 l: 100 313.4 g, rounded to the gram. */
	public function testAUsGallonBurnsAsTheLitresItHolds(): void {
		$this->assertSame(100313, $this->grams('us_gal', 'diesel', 10000));
	}

	/** 10 imperial gallons are 45.4609 l: 120 471.385 g. */
	public function testAnImperialGallonBurnsAsTheLitresItHolds(): void {
		$this->assertSame(120471, $this->grams('uk_gal', 'diesel', 10000));
	}

	/** A charge is watt-hours whatever the vehicle fills its tank in. */
	public function testAChargeIsNotAVolume(): void {
		$this->assertSame(3440, $this->grams('us_gal', 'electric', 10000));
	}

	public function testAKilogramOfCngBurnsAtItsFactor(): void {
		$this->assertSame(30000, $this->grams('l', 'cng', 12000, 'kg'));
	}

	/** 4 GGE are 10.269331 kg: 25 673 g. */
	public function testAGasolineGallonEquivalentBurnsAsTheKilogramsItHolds(): void {
		$this->assertSame(25673, $this->grams('us_gal', 'cng', 4000, 'gge'));
	}

	/** A cubic metre of gas has no fixed mass, so its CO₂ is unavailable, not zero. */
	public function testACubicMetreOfCngLeavesTheFigureUnstated(): void {
		$co2 = $this->co2('l', 'cng', 12000, 'm3');

		$this->assertNull($co2['grams'] ?? null);
		$this->assertTrue($co2['unstated'] ?? false);
	}

	private function grams(string $volumeUnit, string $energy, int $amount, string $gasUnit = 'kg'): ?int {
		return $this->co2($volumeUnit, $energy, $amount, $gasUnit)['grams'] ?? null;
	}

	/** @return ?array<string, mixed> */
	private function co2(string $volumeUnit, string $energy, int $amount, string $gasUnit): ?array {
		$rates = $this->createMock(IRateProvider::class);
		$rates->method('emissionFactorAt')->willReturnCallback(fn (string $fuel): int => $fuel === 'cng' ? self::CNG : self::DIESEL);
		$rates->method('gridFactor')->willReturn(['grams' => self::GRID, 'year' => 2025, 'source' => 'https://example.org/grid']);
		$rates->method('emissionSourceUrl')->willReturn('https://example.org/fuels');
		$jurisdiction = $this->createMock(IJurisdiction::class);
		$jurisdiction->method('rates')->willReturn($rates);
		$jurisdictions = $this->createMock(Jurisdictions::class);
		$jurisdictions->method('get')->willReturn($jurisdiction);
		$mapper = $this->createMock(EnergyMapper::class);
		$mapper->method('findBetween')->willReturn([Energy::fromRow([
			'id' => 1,
			'vehicle_id' => 7,
			'filled_at' => 1740000000,
			'filled_at_off' => 60,
			'energy' => $energy,
			'amount' => $amount,
		])]);

		$vehicle = Vehicle::fromRow(['id' => 7, 'jurisdiction' => 'xx', 'volume_unit' => $volumeUnit, 'gas_unit' => $gasUnit]);

		return (new EmissionService($mapper, $jurisdictions))->of($vehicle, 0, PHP_INT_MAX, null);
	}
}
