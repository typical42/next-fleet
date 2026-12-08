/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'
import { formatCount, formatDecimal, formatMoney, moneyComplaint, parseDecimal, parseMoney, parseWhole } from './numbers.js'

vi.mock('@nextcloud/l10n', () => ({
	getCanonicalLocale: () => 'en-GB',
	t: (/** @type {string} */ app, /** @type {string} */ text, /** @type {Record<string, string>} */ vars = {}) => text.replace(/\{(\w+)\}/g, (/** @type {string} */ whole, /** @type {string} */ key) => vars[key] ?? whole),
}))

describe('formatCount', () => {
	/**
	 * A separator is the locale's, not the language's (docs/ui.md#languages): a German-speaking
	 * user reading an English UI still counts in thousands with a dot.
	 */
	it('groups thousands the way the locale does', () => {
		expect(formatCount(148320, 'de-DE')).toBe('148.320')
		expect(formatCount(148320, 'en-GB')).toBe('148,320')
	})
})

describe('formatMoney', () => {
	it('writes cents in the vehicle\'s currency, the way the locale does', () => {
		// Intl keeps the symbol on the amount's line with a no-break space.
		expect(formatMoney(8210, 'EUR', 'de-DE')).toBe('82,10 €')
		expect(formatMoney(8210, 'EUR', 'en-GB')).toBe('€82.10')
	})

	it('writes the bare amount when the vehicle has no currency', () => {
		expect(formatMoney(8210, null, 'de-DE')).toBe('82,10')
	})

	/** The currency is free text of three characters (lib/Service/Entries/VehicleService.php). */
	it('writes a code Intl does not know beside the amount rather than failing', () => {
		expect(formatMoney(8210, 'X!', 'en-GB')).toBe('82.10 X!')
	})

	it('writes as many decimals as the currency has', () => {
		expect(formatMoney(500000, 'JPY', 'en-US')).toBe('¥5,000')
		expect(formatMoney(123, 'KWD', 'en-US')).toBe('KWD 1.230')
	})

	/** The column keeps hundredths whatever the currency; a yen with cents rounds on screen only. */
	it('rounds a stored fraction of a yen on screen only', () => {
		expect(formatMoney(500050, 'JPY', 'en-US')).toBe('¥5,001')
	})
})

describe('parseMoney', () => {
	it('reads an amount in a currency with cents as hundredths', () => {
		expect(parseMoney('1.234,56', 'EUR')).toBe(123456)
		expect(parseMoney('82.1', 'EUR')).toBe(8210)
		expect(parseMoney('82.1', null)).toBe(8210)
	})

	it('reads whole yen and refuses a decimal', () => {
		expect(parseMoney('5000', 'JPY')).toBe(500000)
		expect(parseMoney('5.000', 'JPY')).toBe(500000)
		expect(parseMoney('5000,5', 'JPY')).toBeNull()
	})

	/** Thousandths of a dinar are read, then kept as hundredths: the third decimal rounds half up. */
	it('reads three decimals of a dinar and keeps two', () => {
		expect(parseMoney('1.234', 'KWD')).toBe(123)
		expect(parseMoney('1.235', 'KWD')).toBe(124)
		expect(parseMoney('1,5', 'KWD')).toBe(150)
		expect(parseMoney('1.2345', 'KWD')).toBeNull()
	})

	it('reads whole yen grouped as English writes them', () => {
		expect(parseMoney('5,000', 'JPY')).toBe(500000)
		expect(parseMoney('5,000,000', 'JPY')).toBe(500000000)
		expect(parseMoney('5,00', 'JPY')).toBeNull()
	})

	/** A yen with cents came from a file or from before; a field still saying it saves it as it is. */
	it('keeps a stored fraction of a yen the field still shows', () => {
		expect(parseMoney('5000.5', 'JPY', 500050)).toBe(500050)
		expect(parseMoney('5000,5', 'JPY', 500050)).toBe(500050)
		expect(parseMoney('5000.6', 'JPY', 500050)).toBeNull()
	})

	it('reads a code as the server keeps it, in capitals and without spaces', () => {
		expect(parseMoney('5000', ' jpy ')).toBe(500000)
		expect(parseMoney('5000,5', ' jpy ')).toBeNull()
	})

	it('reads back what a money field shows, in every currency and locale', () => {
		for (const locale of ['en-US', 'de-DE', 'ja-JP']) {
			for (const cents of [0, 5, 8210, 123456, 99999999]) {
				expect(parseMoney(formatDecimal(cents, 2, locale), 'EUR')).toBe(cents)
				expect(parseMoney(formatDecimal(cents, 2, locale), 'KWD')).toBe(cents)
				expect(parseMoney(formatDecimal(cents * 100, 2, locale), 'JPY')).toBe(cents * 100)
			}
		}
	})
})

describe('moneyComplaint', () => {
	it('says that a currency without cents takes a whole amount', () => {
		expect(moneyComplaint('5000,5', 'JPY', 'That is not a price.')).toBe('Type a whole amount: JPY has no decimals.')
		expect(moneyComplaint('a lot', 'JPY', 'That is not a price.')).toBe('That is not a price.')
		expect(moneyComplaint('5000,5', 'EUR', 'That is not a price.')).toBe('That is not a price.')
	})
})

/**
 * A counter typed is the counter parsed, and an amount formatted and parsed again is the amount,
 * in each locale: neither passes through a factor
 * (docs/adr/0014-a-measured-value-keeps-its-unit.md). The server's side is
 * tests/Integration/ValueAsWrittenTest.php.
 */
describe('a value written is the value read', () => {
	let seed = 14
	const next = () => {
		seed = (seed * 48271) % 2147483647
		return seed / 2147483647
	}

	it.each(['en-US', 'de-DE', 'ja-JP'])('in %s', (locale) => {
		for (let i = 0; i < 500; i++) {
			const counter = Math.floor(next() * 10_000_000)
			expect(parseWhole(String(counter))).toBe(counter)
			const thousandths = Math.floor(next() * 10_000_000)
			expect(parseDecimal(formatDecimal(thousandths, 3, locale), 3)).toBe(thousandths)
		}
	})
})

describe('parseWhole', () => {
	/** Reading German `148.320` with a decimal point would silently cache 148 as the odometer. */
	it('reads a grouped number back the way any locale writes it', () => {
		expect(parseWhole('148.320')).toBe(148320)
		expect(parseWhole('148,320')).toBe(148320)
		expect(parseWhole('148 320')).toBe(148320)
		expect(parseWhole('148320')).toBe(148320)
	})

	it('says nothing about a field that is not a whole number', () => {
		expect(parseWhole('7,2')).toBeNull()
		expect(parseWhole('full')).toBeNull()
		expect(parseWhole('-5')).toBeNull()
		expect(parseWhole('')).toBeNull()
	})
})

describe('formatDecimal', () => {
	/** Reads back via parseDecimal(): 1 900 basis points is 19 %, 1 799 tenths of a cent 1.799. */
	it('writes a scaled integer as the field would hold it', () => {
		expect(formatDecimal(1900, 2, 'de-DE')).toBe('19')
		expect(formatDecimal(1650, 2, 'de-DE')).toBe('16,5')
		expect(formatDecimal(1799, 3, 'de-DE')).toBe('1,799')
		expect(formatDecimal(123456, 3, 'en-GB')).toBe('123.456')
		expect(parseDecimal(formatDecimal(1799, 3, 'de-DE'), 3)).toBe(1799)
		// A locale with digits of its own still writes what parseDecimal() reads back.
		expect(parseDecimal(formatDecimal(1650, 2, 'fa'), 2)).toBe(1650)
	})
})

describe('parseDecimal', () => {
	/** 48,2 litres is 48 200 ml, 85,10 euros 8 510 cents, 1,799 a litre 1 799 tenths of a cent. */
	it('reads either decimal mark into the integer the column holds', () => {
		expect(parseDecimal('48,2', 3)).toBe(48200)
		expect(parseDecimal('48.2', 3)).toBe(48200)
		expect(parseDecimal('85,10', 2)).toBe(8510)
		expect(parseDecimal('1,799', 3)).toBe(1799)
		expect(parseDecimal('19', 2)).toBe(1900)
		expect(parseDecimal(' 7 ', 2)).toBe(700)
		expect(parseDecimal(',5', 3)).toBe(500)
	})

	/** In a field that keeps three decimals, `25.000` is twenty-five litres. */
	it('reads a point that groups thousands where nothing else can be meant', () => {
		expect(parseDecimal('1.234,56', 2)).toBe(123456)
		expect(parseDecimal('1.234,5', 3)).toBe(1234500)
		expect(parseDecimal('25.000', 2)).toBe(2500000)
		expect(parseDecimal('1.234.567', 2)).toBe(123456700)
		expect(parseDecimal('1.234.567,8', 3)).toBe(1234567800)
		expect(parseDecimal('25.000', 3)).toBe(25000)
	})

	it('says nothing about a field it cannot read without guessing', () => {
		expect(parseDecimal('1,2345', 3)).toBeNull()
		expect(parseDecimal('1,234.56', 2)).toBeNull()
		expect(parseDecimal('1.23,4', 2)).toBeNull()
		expect(parseDecimal('12.34.5', 2)).toBeNull()
		expect(parseDecimal('1.234,567', 2)).toBeNull()
		expect(parseDecimal('1234.567,8', 3)).toBeNull()
		// No thousand starts with a nought, so this is a price per litre typed into a field of cents.
		expect(parseDecimal('0.123', 2)).toBeNull()
		expect(parseDecimal('-5', 2)).toBeNull()
		expect(parseDecimal('full', 2)).toBeNull()
		expect(parseDecimal('', 2)).toBeNull()
	})
})
