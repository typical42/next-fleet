<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Units;

/**
 * Whole numbers as strings of digits, worked as at school, for a conversion that must stay exact
 * past what an integer holds: a factor of ten digits times a large amount. Nextcloud requires
 * neither bcmath nor GMP, so neither is assumed.
 */
final class Digits {
	/** Two strings of digits multiplied; the product keeps leading zeros. */
	public static function times(string $a, string $b): string {
		$product = array_fill(0, strlen($a) + strlen($b), 0);
		for ($i = strlen($a) - 1; $i >= 0; $i--) {
			for ($j = strlen($b) - 1; $j >= 0; $j--) {
				$sum = $product[$i + $j + 1] + (int)$a[$i] * (int)$b[$j];
				$product[$i + $j + 1] = $sum % 10;
				$product[$i + $j] += intdiv($sum, 10);
			}
		}

		return implode('', $product);
	}

	/**
	 * A string of digits divided by a whole number, the remainder dropped; the quotient keeps
	 * leading zeros.
	 *
	 * @param positive-int $divisor at most a tenth of PHP_INT_MAX, so the carry stays an integer
	 */
	public static function divided(string $digits, int $divisor): string {
		$quotient = '';
		$carry = 0;
		foreach (str_split($digits) as $digit) {
			$carry = $carry * 10 + (int)$digit;
			$quotient .= intdiv($carry, $divisor);
			$carry %= $divisor;
		}

		return $quotient;
	}
}
