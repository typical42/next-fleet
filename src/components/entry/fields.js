/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * How the entry sheet reads what was typed and puts back what the server holds. A field holds a
 * string throughout, so a refused save keeps what was typed.
 */

import { decimalComplaint, formatDecimal, moneyComplaint, parseDecimal, parseMoney, parseWhole } from '../../utils/numbers.js'

/**
 * What the entry sheet was opened with (src/components/EntrySheet.vue).
 *
 * @typedef {object} SheetProps
 * @property {import('../../services/api.types.js').Vehicle} vehicle - the vehicle the sheet is on
 * @property {import('../../services/api.types.js').Entry|null} entry - the row it edits, or null
 * @property {string|null} closes - the reminder a new Maintenance Record is to close
 * @property {import('../../services/api.types.js').Booking|null} booking - the returned booking
 *   whose trip this is
 * @property {{kind: 'energy'|'maintenance'|'expense', at: number}|null} receipt - the inbox file
 *   this new cost is logged from
 */

/**
 * The fields of one kind that hold a number in one of the vehicle's units, by name.
 *
 * @typedef {Record<string, import('vue').Ref<string>>} Measures
 */

/**
 * What each measure held as the sheet filled it in, by name. A field that still holds it is no
 * number anyone typed, so after a unit change the server's new number takes its place.
 *
 * @typedef {Record<string, string>} Filled
 */

/**
 * Carries the `.stop` for the Escape that dismisses a native date picker. The browser closes the
 * picker but still delivers the keydown to the input, which would close the sheet over everything
 * typed (src/components/VehicleSheet.vue).
 */
export function keepPicker() {}

/**
 * A number as somebody typed it. One nobody can read is asked about here, saving a round trip that
 * would come back in the server's words. What an empty field means is the caller's to decide.
 *
 * @param {import('vue').Ref<string>} input - the field
 * @param {string} complaint - what to say when it cannot be read
 * @return {number|null} the number, or null for an empty field
 * @throws {Error} when the field says something that is not a number
 */
export function whole(input, complaint) {
	return readField(input, parseWhole, () => complaint)
}

/**
 * A decimal as somebody typed it, as the integer its column holds - what whole() is for a counter.
 *
 * @param {import('vue').Ref<string>} input - the field
 * @param {number} places - how many decimals the column keeps
 * @param {string} complaint - what to say when it cannot be read
 * @return {number|null} the number, or null for an empty field
 * @throws {Error} when the field says something that is not a number
 */
export function decimal(input, places, complaint) {
	return readField(input, (text) => parseDecimal(text, places), (text) => decimalComplaint(text, complaint))
}

/**
 * Money as somebody typed it, in the decimals of the vehicle's currency, as the hundredths its
 * column holds. A field still showing what the Entry was opened with saves that, whatever the
 * currency's decimals make of it (parseMoney()).
 *
 * @param {SheetProps} sheet - what the sheet was opened with
 * @param {import('vue').Ref<string>} input - the field
 * @param {string} complaint - what to say when it cannot be read
 * @param {string} column - the column the field edits
 * @return {number|null} the hundredths, or null for an empty field
 * @throws {Error} when the field says something that is not a number
 */
export function money(sheet, input, complaint, column) {
	const currency = sheet.vehicle.currency
	const stored = sheet.entry === null ? null : /** @type {any} */ (sheet.entry)[sheet.entry.type][column] ?? null

	return readField(input, (text) => parseMoney(text, currency, stored), (text) => moneyComplaint(text, currency, complaint))
}

/**
 * @param {import('vue').Ref<string>} input - the field
 * @param {(text: string) => number|null} parse - what reads it
 * @param {(text: string) => string} complain - what to say when it cannot be read
 * @return {number|null} the number, or null for an empty field
 * @throws {Error} when the field says something that is not a number
 */
function readField(input, parse, complain) {
	if (input.value.trim() === '') {
		return null
	}

	const number = parse(input.value)
	if (number === null) {
		throw new Error(complain(input.value))
	}

	return number
}

/**
 * @template T
 * @param {Record<string, T|null>} fields - the values, as far as they were typed
 * @return {Record<string, T>} the ones that were - an absent field and an empty one are the
 *   same fact to the server, and leaving it out says so without the client asserting a null
 */
export function omitted(fields) {
	return /** @type {Record<string, T>} */ (Object.fromEntries(Object.entries(fields).filter(([, value]) => value !== null)))
}

/**
 * One moment of an entry. A cleared or half-typed date field leaves the picker holding null or an
 * invalid date, and an entry no timeline can place is said in the sheet's own words.
 *
 * @param {Date|null} moment - what a picker holds
 * @param {string} complaint - what to say when it holds none
 * @return {Date} that moment
 * @throws {Error} when the field holds no moment at all
 */
export function requireMoment(moment, complaint) {
	if (!(moment instanceof Date) || Number.isNaN(moment.getTime())) {
		throw new Error(complaint)
	}

	return moment
}

/**
 * @param {Date} moment - what a picker holds
 * @return {number} the instant, in seconds
 */
export function seconds(moment) {
	return Math.floor(moment.getTime() / 1000)
}

/**
 * @param {Date} moment - what a picker holds
 * @return {number} the UTC offset that moment is at, in minutes - the offset of the moment itself
 *   and not of now, so a trip entered in July and dated in January is stated as it was driven
 */
export function offset(moment) {
	return -moment.getTimezoneOffset()
}

/**
 * @param {unknown} value - a column as the API stated it
 * @return {string} it as a field holds it; an absent column is an empty field
 */
export function text(value) {
	return value === null || value === undefined ? '' : String(value)
}

/**
 * @param {number|null|undefined} value - an integer column
 * @param {number} places - how many decimals the column keeps
 * @return {string} it as a decimal field holds it, or nothing
 */
export function decimalText(value, places) {
	return value === null || value === undefined ? '' : formatDecimal(value, places)
}
