<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Units;

/**
 * The only place that knows a conversion factor (docs/adr/0014-a-measured-value-keeps-its-unit.md).
 * A stored value is never converted; only a worked-out figure passes through here.
 * src/utils/units.js holds the same table for the screen.
 */
final class Units {
	public const DISTANCE = 'distance';
	public const VOLUME = 'volume';
	public const GAS = 'gas';
	public const CONSUMPTION = 'consumption';

	/**
	 * One of each unit in the first unit of its kind, exactly, by its legal definition:
	 * - a mile is 1760 yd of 0.9144 m (international yard and pound, 1959);
	 * - a US gallon is 231 in³ of 25.4 mm;
	 * - an imperial gallon is 4.54609 l (UK Weights and Measures Act 1985);
	 * - a gasoline gallon equivalent is 5.660 lb of natural gas (NIST Handbook 130), the pound
	 *   0.45359237 kg. The 2.567 kg often quoted is that mass rounded.
	 * Decimal strings, so code that multiplies without a float reads every digit. A cubic metre of
	 * gas holds no fixed mass, since that depends on pressure and temperature, so it has no factor.
	 *
	 * @var array<string, array<string, ?string>>
	 */
	private const FACTORS = [
		self::DISTANCE => ['km' => '1', 'mi' => '1.609344'],
		self::VOLUME => ['l' => '1', 'us_gal' => '3.785411784', 'uk_gal' => '4.54609'],
		self::GAS => ['kg' => '1', 'm3' => null, 'gge' => '2.5673328142'],
	];

	/**
	 * How a liquid's consumption is shown: the volume and the distance each form counts, and whether
	 * it states the distance per volume rather than the volume per 100 of the distance.
	 */
	private const FORMS = [
		'l_100km' => ['l', 'km', false],
		'km_l' => ['l', 'km', true],
		'mpg_us' => ['us_gal', 'mi', true],
		'mpg_uk' => ['uk_gal', 'mi', true],
	];

	/** @return list<string> */
	public static function of(string $kind): array {
		if ($kind === self::CONSUMPTION) {
			return array_keys(self::FORMS);
		}

		return array_keys(self::FACTORS[$kind] ?? throw new \InvalidArgumentException('No unit kind ' . $kind));
	}

	/** Whether a unit converts to the others of its kind; a cubic metre of gas does not. */
	public static function hasFactor(string $kind, string $unit): bool {
		return isset(self::FACTORS[$kind][$unit]);
	}

	/** @throws \InvalidArgumentException for a unit the kind does not have, or one without a factor */
	public static function factor(string $kind, string $unit): string {
		return self::FACTORS[$kind][$unit] ?? throw new \InvalidArgumentException($kind . ' has no unit ' . $unit);
	}

	/** @throws \InvalidArgumentException for a unit the kind does not have, or one without a factor */
	public static function convert(float $value, string $kind, string $from, string $to): float {
		return $value * (float)self::factor($kind, $from) / (float)self::factor($kind, $to);
	}

	/**
	 * A whole value in the nearest whole unit of another, half up. Worked in digits from the
	 * decimal factors, so a value that lands on a half exactly is not read a hair below it, and a
	 * long factor times a large value does not overflow.
	 *
	 * @param positive-int $step the multiple to round to, such as 100; rounding the whole units
	 *                           to it instead would round twice
	 * @throws \InvalidArgumentException for a unit the kind does not have, one without a factor, or
	 *                                   a value that converts to more than eighteen digits
	 */
	public static function whole(int $value, string $kind, string $from, string $to, int $step = 1): int {
		[$fromDigits, $fromScale] = self::integral(self::factor($kind, $from));
		[$toDigits, $toScale] = self::integral(self::factor($kind, $to));
		// Cut down first, so the divisor stays small enough for Digits::divided().
		$ratio = [$fromDigits * $toScale, $toDigits * $fromScale];
		$common = self::gcd(...$ratio);
		$times = intdiv($ratio[0], $common);
		$denominator = intdiv($ratio[1], $common) * $step;
		if (!is_int($denominator) || $denominator > intdiv(PHP_INT_MAX, 10)) {
			throw new \InvalidArgumentException('a step of ' . $step . ' is too large to round to');
		}
		// One digit more than kept, so the last one says which way to round.
		// The digits of the value, not abs(): the smallest integer has no positive twin.
		$digits = Digits::divided(Digits::times(ltrim((string)$value, '-'), (string)$times) . '0', $denominator);
		$kept = ltrim(substr($digits, 0, -1), '0');
		// Eighteen digits and a carry still fit an integer.
		if (strlen($kept) > 18 || ($steps = (int)$kept + ($digits[-1] >= '5' ? 1 : 0)) > intdiv(PHP_INT_MAX, $step)) {
			throw new \InvalidArgumentException($value . ' ' . $from . ' is too large to convert exactly');
		}
		$whole = $steps * $step;

		return $value < 0 ? -$whole : $whole;
	}

	private static function gcd(int $a, int $b): int {
		while ($b !== 0) {
			[$a, $b] = [$b, $a % $b];
		}

		return $a;
	}

	/**
	 * A decimal factor as its digits and the power of ten they are over: "1.609344" is 1609344
	 * over 1000000.
	 *
	 * @return array{int, int}
	 */
	private static function integral(string $factor): array {
		[$whole, $fraction] = explode('.', $factor . '.');

		return [(int)($whole . $fraction), 10 ** strlen($fraction)];
	}

	/**
	 * A consumption in one of the forms of(CONSUMPTION). A figure already in the form's units is
	 * multiplied by ones only, so it keeps every digit.
	 *
	 * @param float $per100 the volume burnt per 100 of the distance, in the units given
	 * @return ?float null where the form divides by a volume and none was burnt
	 * @throws \InvalidArgumentException for a unit or a form the table does not have
	 */
	public static function consumption(float $per100, string $volumeUnit, string $distanceUnit, string $form): ?float {
		[$volume, $distance, $inverted] = self::FORMS[$form] ?? throw new \InvalidArgumentException('No consumption form ' . $form);
		$figure = self::convert(self::convert($per100, self::VOLUME, $volumeUnit, $volume), self::DISTANCE, $distance, $distanceUnit);
		if (!$inverted) {
			return $figure;
		}

		return $figure === 0.0 ? null : 100 / $figure;
	}
}
