<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Units;

use OCA\NextFleet\Service\Support\Field;
use OCA\NextFleet\Service\Units\Units;
use PHPUnit\Framework\TestCase;

/**
 * The one table of factors (docs/adr/0014-a-measured-value-keeps-its-unit.md). Only a worked-out
 * figure passes through it; a stored value never does.
 */
class UnitsTest extends TestCase {
	/** @return iterable<string, array{float, string, string, string, float}> worked by hand from each unit's definition */
	public static function known(): iterable {
		yield 'a mile is 1.609344 km' => [1.0, Units::DISTANCE, 'mi', 'km', 1.609344];
		yield '10 000 mi' => [10000.0, Units::DISTANCE, 'mi', 'km', 16093.44];
		yield 'a kilometre in miles' => [1.609344, Units::DISTANCE, 'km', 'mi', 1.0];
		yield 'a US gallon is 3.785411784 l' => [1.0, Units::VOLUME, 'us_gal', 'l', 3.785411784];
		yield 'an imperial gallon is 4.54609 l' => [1.0, Units::VOLUME, 'uk_gal', 'l', 4.54609];
		yield 'one gallon in the other' => [1.0, Units::VOLUME, 'uk_gal', 'us_gal', 4.54609 / 3.785411784];
		yield 'a gasoline gallon equivalent is 2.5673328142 kg' => [1.0, Units::GAS, 'gge', 'kg', 2.5673328142];
		yield 'a kilogram in GGE' => [2.5673328142, Units::GAS, 'kg', 'gge', 1.0];
		yield 'a unit in itself' => [42.5, Units::DISTANCE, 'km', 'km', 42.5];
	}

	/** @dataProvider known */
	public function testAFigureConvertsByTheUnitsDefinition(float $value, string $kind, string $from, string $to, float $expected): void {
		$this->assertEqualsWithDelta($expected, Units::convert($value, $kind, $from, $to), 1e-9 * max(1.0, $expected));
	}

	/**
	 * What one conversion does, the way back undoes, for every pair of units and values from a
	 * tenth to a hundred million.
	 */
	public function testAFigureConvertedThereAndBackIsTheFigure(): void {
		mt_srand(14);
		foreach ([Units::DISTANCE, Units::VOLUME, Units::GAS] as $kind) {
			foreach (array_filter(Units::of($kind), fn (string $unit): bool => Units::hasFactor($kind, $unit)) as $from) {
				foreach (array_filter(Units::of($kind), fn (string $unit): bool => Units::hasFactor($kind, $unit)) as $to) {
					for ($i = 0; $i < 200; $i++) {
						$value = mt_rand(1, 1_000_000_000) / 10;
						$back = Units::convert(Units::convert($value, $kind, $from, $to), $kind, $to, $from);
						$this->assertEqualsWithDelta($value, $back, $value * 1e-12, $kind . ' ' . $from . ' → ' . $to);
					}
				}
			}
		}
	}

	/** @return iterable<string, array{int, string, string, int}> worked by hand from 1 mi = 1.609344 km */
	public static function whole(): iterable {
		yield 'nothing' => [0, 'mi', 'km', 0];
		yield '10 mi is 16.09344 km' => [10, 'mi', 'km', 16];
		yield '1 mi is 1.609344 km' => [1, 'mi', 'km', 2];
		yield '311 mi is 500.505984 km' => [311, 'mi', 'km', 501];
		yield '123 456 mi is 198 683.172864 km' => [123456, 'mi', 'km', 198683];
		yield '12 573 km is exactly 7 812.5 mi' => [12573, 'km', 'mi', 7813];
		yield '12 572 km is 7 811.88… mi' => [12572, 'km', 'mi', 7812];
		yield 'a unit in itself' => [4711, 'km', 'km', 4711];
	}

	/**
	 * Exact and half up, with no float on the way: a float can land a hair below a half that the
	 * decimal factors make exact, and round it down.
	 *
	 * @dataProvider whole
	 */
	public function testAWholeValueConvertsToTheNearestWholeUnitHalfUp(int $value, string $from, string $to, int $expected): void {
		$this->assertSame($expected, Units::whole($value, Units::DISTANCE, $from, $to));
	}

	/** @return iterable<string, array{int, int}> km to mi in hundreds, worked by hand */
	public static function hundreds(): iterable {
		yield '50 292 km is exactly 31 250 mi' => [50292, 31300];
		yield '241 km is 149.75 mi, though its whole miles round up' => [241, 100];
		yield '15 000 km is 9 320.6 mi' => [15000, 9300];
	}

	/**
	 * A step rounds the figure itself, never its whole units: that would round twice.
	 *
	 * @dataProvider hundreds
	 */
	public function testAWholeValueRoundsHalfUpToAStep(int $km, int $expected): void {
		$this->assertSame($expected, Units::whole($km, Units::DISTANCE, 'km', 'mi', 100));
	}

	/**
	 * Thousandths of a large fill-up, between two units whose digits are long, so the factors'
	 * product is past what an integer holds.
	 */
	public function testALargeAmountConvertsBetweenGallonsExactly(): void {
		// 1 000 000 × 4.54609 / 3.785411784 = 1 200 949.9…, worked out with whole digits.
		$this->assertSame(1200950, Units::whole(1000000, Units::VOLUME, 'uk_gal', 'us_gal'));
		$this->assertSame(1000000, Units::whole(1200950, Units::VOLUME, 'us_gal', 'uk_gal'));
	}

	/** 1 000 000 thousandths × 5.660 lb × 0.45359237 kg/lb = 2 567 332.8142 g. */
	public function testAThousandGgeAreTheirMassToTheGram(): void {
		$this->assertSame(2567333, Units::whole(1000000, Units::GAS, 'gge', 'kg'));
		$this->assertSame(1000000, Units::whole(2567333, Units::GAS, 'kg', 'gge'));
	}

	/** @return iterable<string, array{string, string, string, int}> worked out with bcmath, at the largest amount or price Field takes */
	public static function largest(): iterable {
		yield 'GGE in kg' => [Units::GAS, 'gge', 'kg', 2567332814200];
		yield 'kg in GGE' => [Units::GAS, 'kg', 'gge', 389509297146];
		yield 'imperial in US gallons' => [Units::VOLUME, 'uk_gal', 'us_gal', 1200949925505];
		yield 'US in imperial gallons' => [Units::VOLUME, 'us_gal', 'uk_gal', 832674184629];
		yield 'km in mi' => [Units::DISTANCE, 'km', 'mi', 621371192237];
	}

	/**
	 * A unit change converts every amount and unit price it finds, so what the server took it
	 * converts too, however long the factors' digits.
	 *
	 * @dataProvider largest
	 */
	public function testTheLargestValueAnEntryTakesConvertsExactly(string $kind, string $from, string $to, int $expected): void {
		$this->assertSame(Field::AMOUNT, Field::MONEY);
		$this->assertSame($expected, Units::whole(Field::AMOUNT, $kind, $from, $to));
		$this->assertSame(-$expected, Units::whole(-Field::AMOUNT, $kind, $from, $to));
	}

	/** @return iterable<string, array{int, string, string}> */
	public static function beyond(): iterable {
		yield 'the largest integer in kg' => [PHP_INT_MAX, 'gge', 'kg'];
		yield 'the largest integer in mi' => [PHP_INT_MAX, 'km', 'mi'];
		yield 'the smallest integer' => [PHP_INT_MIN, 'kg', 'kg'];
	}

	/**
	 * A result of more than eighteen digits is refused, never cut off.
	 *
	 * @dataProvider beyond
	 */
	public function testAValueBeyondAnIntegerIsRefused(int $value, string $from, string $to): void {
		$kind = $from === 'km' ? Units::DISTANCE : Units::GAS;
		$this->expectException(\InvalidArgumentException::class);
		Units::whole($value, $kind, $from, $to);
	}

	public function testEachKindNamesItsUnits(): void {
		$this->assertSame(['km', 'mi'], Units::of(Units::DISTANCE));
		$this->assertSame(['l', 'us_gal', 'uk_gal'], Units::of(Units::VOLUME));
		$this->assertSame(['kg', 'm3', 'gge'], Units::of(Units::GAS));
	}

	/** Exact digits, for the code that multiplies without a float (Import\Values). */
	public function testAFactorIsItsExactDecimal(): void {
		$this->assertSame('1.609344', Units::factor(Units::DISTANCE, 'mi'));
		$this->assertSame('3.785411784', Units::factor(Units::VOLUME, 'us_gal'));
	}

	/** The screen converts with its own copy of the table, which must read the same digits. */
	public function testTheScreensTableHoldsTheSameFactors(): void {
		$script = (string)file_get_contents(__DIR__ . '/../../../../src/utils/units.js');
		foreach ([Units::DISTANCE, Units::VOLUME, Units::GAS] as $kind) {
			foreach (array_filter(Units::of($kind), fn (string $unit): bool => Units::hasFactor($kind, $unit)) as $unit) {
				$this->assertStringContainsString($unit . ": '" . Units::factor($kind, $unit) . "'", $script);
			}
		}
	}

	/**
	 * @return iterable<string, array{float, string, string, string, float}> a volume per 100 of a
	 *                                                                       distance, and the same
	 *                                                                       consumption in a form,
	 *                                                                       from published tables
	 */
	public static function consumptions(): iterable {
		yield '30 mpg US is 7.84 l/100 km' => [100 / 30, 'us_gal', 'mi', 'l_100km', 7.840486];
		yield '30 mpg US' => [100 / 30, 'us_gal', 'mi', 'mpg_us', 30.0];
		yield '10 l/100 km is 10 km/l' => [10.0, 'l', 'km', 'km_l', 10.0];
		yield '10 l/100 km is 23.5 mpg US' => [10.0, 'l', 'km', 'mpg_us', 23.521458];
		yield '10 l/100 km is 28.2 mpg UK' => [10.0, 'l', 'km', 'mpg_uk', 28.248094];
		yield '40 mpg UK is 7.06 l/100 km' => [100 / 40, 'uk_gal', 'mi', 'l_100km', 7.062023];
		yield 'litres per 100 mi in mpg UK' => [8.0, 'l', 'mi', 'mpg_uk', 56.826125];
		yield 'US gallons per 100 km in km/l' => [2.0, 'us_gal', 'km', 'km_l', 13.208603];
	}

	/** @dataProvider consumptions */
	public function testAConsumptionIsWorkedOutInEachForm(float $per100, string $volume, string $distance, string $form, float $expected): void {
		$this->assertEqualsWithDelta($expected, Units::consumption($per100, $volume, $distance, $form), 1e-6);
	}

	/** Existing vehicles read litres per 100 km; their figure must not move in the last digit. */
	public function testLitresPerHundredKilometresKeepTheirFigureExactly(): void {
		$this->assertSame(6.1, Units::consumption(6.1, 'l', 'km', 'l_100km'));
	}

	/** Nothing burnt over a distance is a figure per distance, but no distance per volume. */
	public function testAFormThatDividesByNoVolumeHasNoFigure(): void {
		$this->assertSame(0.0, Units::consumption(0.0, 'l', 'km', 'l_100km'));
		$this->assertNull(Units::consumption(0.0, 'l', 'km', 'km_l'));
		$this->assertNull(Units::consumption(0.0, 'us_gal', 'mi', 'mpg_us'));
	}

	public function testTheConsumptionFormsAreNamed(): void {
		$this->assertSame(['l_100km', 'km_l', 'mpg_us', 'mpg_uk'], Units::of(Units::CONSUMPTION));
	}

	/** Its mass depends on pressure and temperature, which nobody enters. */
	public function testACubicMetreOfGasConvertsToNothing(): void {
		$this->assertTrue(Units::hasFactor(Units::GAS, 'gge'));
		$this->assertFalse(Units::hasFactor(Units::GAS, 'm3'));
		$this->expectException(\InvalidArgumentException::class);
		Units::convert(1.0, Units::GAS, 'm3', 'kg');
	}

	public function testAUnitTheKindDoesNotHaveIsRefused(): void {
		$this->expectException(\InvalidArgumentException::class);
		Units::convert(1.0, Units::DISTANCE, 'h', 'km');
	}
}
