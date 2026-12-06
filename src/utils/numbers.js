/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getCanonicalLocale } from '@nextcloud/l10n'

import { t } from './l10n.js'

/**
 * A grouped whole number, in any locale: at most three digits, then groups of exactly three. `\s`
 * also matches the no-break and narrow no-break spaces Intl groups with.
 */
const GROUPED = /^\d{1,3}(?:[.,\s]\d{3})+$/

/**
 * A count as the reader's locale writes it: separators, grouping and digits belong to the locale,
 * not the language (docs/ui.md#languages).
 *
 * @param {number} value - the whole number to write out
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {string} the number, grouped
 */
export function formatCount(value, locale = getCanonicalLocale()) {
	return new Intl.NumberFormat(locale).format(value)
}

/**
 * How many decimals a currency is written with: none for the yen, three for the Kuwaiti dinar. The
 * column keeps hundredths whatever this says (docs/architecture.md#data-model).
 *
 * @param {string|null|undefined} currency - the vehicle's code, as typed
 * @return {number} the currency's decimals; two where there is no currency or Intl does not know it
 */
export function moneyDigits(currency) {
	// A code stored before the server checked it, or one being typed, may carry spaces.
	const code = (currency ?? '').trim()
	try {
		return code
			? new Intl.NumberFormat('en', { style: 'currency', currency: code }).resolvedOptions().maximumFractionDigits ?? 2
			: 2
	} catch {
		// The column is free text, and Intl refuses a code it does not know.
		return 2
	}
}

/**
 * Gross cents as the reader's locale writes money, with the currency's own decimals. A vehicle
 * without a currency still saves its costs, so a row still states one: as a bare amount.
 *
 * @param {number} cents - the column's integer
 * @param {string|null|undefined} currency - the vehicle's code, as typed
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {string} the amount, with its currency where there is one
 */
export function formatMoney(cents, currency, locale = getCanonicalLocale()) {
	const digits = moneyDigits(currency)
	const plain = { minimumFractionDigits: digits, maximumFractionDigits: digits }
	if (currency) {
		try {
			return new Intl.NumberFormat(locale, { ...plain, style: 'currency', currency }).format(cents / 100)
		} catch {
			// The column is free text, and Intl refuses a code it does not know.
			return `${new Intl.NumberFormat(locale, plain).format(cents / 100)} ${currency}`
		}
	}

	return new Intl.NumberFormat(locale, plain).format(cents / 100)
}

/**
 * A column's integer as a decimal field shows it, in what parseDecimal() reads back: Latin digits,
 * no grouping, and the locale's mark where that is a comma, a point everywhere else.
 *
 * @param {number} value - the integer the column holds: basis points, tenths of a cent
 * @param {number} places - how many of its digits are decimals
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {string} the decimal, without trailing zeros
 */
export function formatDecimal(value, places, locale = getCanonicalLocale()) {
	const decimal = new Intl.NumberFormat(locale).formatToParts(0.5).find((part) => part.type === 'decimal')

	return String(value / 10 ** places).replace('.', decimal?.value === ',' ? ',' : '.')
}

/**
 * A counter as typed into the sheet. Counters are whole (docs/architecture.md#data-model), so a
 * dot, comma or space groups thousands, as the app itself writes them: `148.320` in German,
 * `148,320` in English (docs/ui.md#languages). Grouping separates exactly three digits, so `7,2`
 * is a question for the driver, not a number to round. Decimals go through parseDecimal().
 *
 * @param {string} input - what the field holds
 * @return {number|null} the counter, or null when the field says nothing usable
 */
export function parseWhole(input) {
	const typed = String(input).trim()
	if (/^\d+$/.test(typed)) {
		return Number(typed)
	}

	return GROUPED.test(typed) ? Number(typed.replace(/\D/g, '')) : null
}

/**
 * A decimal as somebody typed it, as the integer its column holds (docs/architecture.md#data-model):
 * a volume as thousandths, euros as cents. A comma and a point are both the decimal mark
 * (docs/ui.md#languages). A point also groups thousands, as a German receipt prints them, where it
 * cannot be the mark: before a comma, more than once, or with three digits after it in a field
 * that keeps two. A comma never groups: `1,799` is a German price per litre, and reading it as
 * 1 799 would put a thousand euros on the bill.
 *
 * @param {string} input - what the field holds
 * @param {number} places - how many decimals the column keeps: 3 for thousandths, 2 for cents
 * @return {number|null} the scaled whole number, or null when the field says nothing usable
 */
export function parseDecimal(input, places) {
	const typed = String(input).trim()
	const grouped = /^([1-9]\d{0,2}(?:\.\d{3})+)(?:,(\d*))?$/.exec(typed)
	const groups = grouped === null ? 0 : grouped[1].split('.').length - 1
	const parts = grouped !== null && (grouped[2] !== undefined || groups > 1 || places < 3)
		? [typed, grouped[1].replaceAll('.', ''), grouped[2]]
		: /^(\d*)(?:[.,](\d*))?$/.exec(typed)
	if (parts === null || (parts[1] + (parts[2] ?? '')) === '' || (parts[2] ?? '').length > places) {
		return null
	}

	return Number(parts[1] + (parts[2] ?? '').padEnd(places, '0'))
}

/**
 * An amount of money as somebody typed it, as the hundredths its column holds, read with the
 * currency's own decimals (moneyDigits()): `5000` yen, never a fraction of one, and `1.234` dinars,
 * where a field that kept two would read a thousands separator. A third decimal rounds half up,
 * since the column keeps two; the sheet shows the amount that is saved
 * (docs/ui.md#the-entry-sheet-in-detail).
 *
 * Without decimals a comma before three digits can only group, so `5,000` yen reads as Intl writes
 * it. A field that still says the stored amount saves it unchanged, even a fraction of a yen that
 * came from a file: rounding it away would change a value nobody touched.
 *
 * @param {string} input - what the field holds
 * @param {string|null|undefined} currency - the vehicle's code, as typed
 * @param {number|null} [stored] - the hundredths the field opened with, if any
 * @return {number|null} the hundredths, or null when the field says nothing usable
 */
export function parseMoney(input, currency, stored = null) {
	const digits = moneyDigits(currency)
	if (digits < 2 && stored !== null && parseDecimal(input, 2) === stored) {
		return stored
	}
	const text = String(input).trim()
	const typed = digits === 0 && /^[1-9]\d{0,2}(?:,\d{3})+$/.test(text)
		? Number(text.replaceAll(',', ''))
		: parseDecimal(text, digits)
	if (typed === null) {
		return null
	}
	if (digits <= 2) {
		return typed * 10 ** (2 - digits)
	}

	const step = 10 ** (digits - 2)

	return Math.floor((typed + step / 2) / step)
}

/**
 * The words under a money field in a currency with more decimals than the column keeps: the amount
 * parseMoney() saves, before the person saves it.
 *
 * @param {string} input - what the field holds
 * @param {string|null|undefined} currency - the vehicle's code, as typed
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {string} the saved amount, or nothing where the field saves what it shows
 */
export function moneySaved(input, currency, locale = getCanonicalLocale()) {
	const cents = moneyDigits(currency) > 2 ? parseMoney(input, currency) : null

	return cents === null ? '' : t('nextfleet', 'Saved as {amount}', { amount: formatMoney(cents, currency, locale) })
}

/**
 * What a money field says when parseMoney() could not read it: a decimal in a currency without any
 * is named as such, since the same text reads in a currency with cents.
 *
 * @param {string} input - what the field holds
 * @param {string|null|undefined} currency - the vehicle's code, as typed
 * @param {string} complaint - the field's words for a value that is not a number
 * @return {string} what to say
 */
export function moneyComplaint(input, currency, complaint) {
	return moneyDigits(currency) === 0 && parseDecimal(input, 2) !== null
		? t('nextfleet', 'Type a whole amount: {currency} has no decimals.', { currency: String(currency).trim().toUpperCase() })
		: decimalComplaint(input, complaint)
}

/**
 * What a decimal field says when parseDecimal() could not read it: two marks in it are a grouping
 * it would have had to guess at, which the driver can type away; anything else is the field's own
 * complaint.
 *
 * @param {string} input - what the field holds
 * @param {string} complaint - the field's words for a value that is not a number
 * @return {string} what to say
 */
export function decimalComplaint(input, complaint) {
	return /[.,].*[.,]/.test(String(input))
		? t('nextfleet', 'Type the amount without a thousands separator, e.g. 1234,56.')
		: complaint
}
