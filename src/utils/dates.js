/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getCanonicalLocale } from '@nextcloud/l10n'

/**
 * The day a row belongs to, short, as the reader's locale writes it. The month is the sticky header
 * above it (docs/ui.md#one-timeline-not-a-tab-per-table), so the row itself says only the day and
 * the month it repeats.
 *
 * @param {number} instant - when it happened, seconds
 * @param {number} offset - the UTC offset it happened at, minutes
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {string} the day, `03.09.` in German and `03/09` in English
 */
export function shortDate(instant, offset, locale = getCanonicalLocale()) {
	return new Intl.DateTimeFormat(locale, { day: '2-digit', month: '2-digit', timeZone: 'UTC' })
		.format(local(instant, offset))
}

/**
 * A day named on its own, where no month header says the year: in a list that spans years.
 *
 * @param {number} instant - when it happened, seconds
 * @param {number} offset - the UTC offset it happened at, minutes
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {string} the day, `03.09.2026` in German and `09/03/2026` in American English
 */
export function formatDate(instant, offset, locale = getCanonicalLocale()) {
	return new Intl.DateTimeFormat(locale, { day: '2-digit', month: '2-digit', year: 'numeric', timeZone: 'UTC' })
		.format(local(instant, offset))
}

/**
 * A moment named on its own, where no month header says which month and year it is in - a question
 * put to the driver about it, say.
 *
 * @param {number} instant - when it happened, seconds
 * @param {number} offset - the UTC offset it happened at, minutes
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {string} the date and the time, `03.09.2026, 01:30` in German
 */
export function fullMoment(instant, offset, locale = getCanonicalLocale()) {
	return new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short', timeZone: 'UTC' })
		.format(local(instant, offset))
}

/**
 * A booking's span. It is looked at within days of it, so the weekday stands in for the year, and a
 * span within one day names the day once.
 *
 * @param {number} from - its first second
 * @param {number} fromOff - the UTC offset that end was planned at, minutes
 * @param {number} to - the second after its last
 * @param {number} toOff - the UTC offset that end was planned at, minutes
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {string} the span, `Fri 02/10, 14:00–18:00` in British English
 */
export function formatSpan(from, fromOff, to, toOff, locale = getCanonicalLocale()) {
	return new Intl.DateTimeFormat(locale, { weekday: 'short', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', timeZone: 'UTC' })
		.formatRange(local(from, fromOff), local(to, toOff))
}

/**
 * One end of a booking, named the way formatSpan() names a span's.
 *
 * @param {number} instant - the moment, seconds
 * @param {number} offset - the UTC offset it was planned at, minutes
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {string} the moment, `Fri 02/10, 18:00` in British English
 */
export function formatWhen(instant, offset, locale = getCanonicalLocale()) {
	return new Intl.DateTimeFormat(locale, { weekday: 'short', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', timeZone: 'UTC' })
		.format(local(instant, offset))
}

/**
 * The month a row belongs to, as the sticky header names it.
 *
 * @param {number} instant - when it happened, seconds
 * @param {number} offset - the UTC offset it happened at, minutes
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {string} the month and its year
 */
export function formatMonth(instant, offset, locale = getCanonicalLocale()) {
	return new Intl.DateTimeFormat(locale, { month: 'long', year: 'numeric', timeZone: 'UTC' })
		.format(local(instant, offset))
}

/**
 * The moment as the markup states it: the wall clock the entry was made against, with the offset it
 * was made at. Anything reading the markup rather than the rendered text - a screen reader, a
 * scraper - gets the day the row is filed under, which the plain UTC instant would contradict
 * across midnight (docs/architecture.md#time).
 *
 * @param {number} instant - when it happened, seconds
 * @param {number} offset - the UTC offset it happened at, minutes
 * @return {string} the moment, `2026-09-03T01:30:00+02:00`
 */
export function isoInstant(instant, offset) {
	const size = Math.abs(offset)
	const zone = [Math.floor(size / 60), size % 60].map((part) => String(part).padStart(2, '0')).join(':')

	return `${local(instant, offset).toISOString().slice(0, 19)}${offset < 0 ? '-' : '+'}${zone}`
}

/**
 * What groups rows under one header. A key rather than the header's own words, because the words
 * are the locale's and two months of two years could otherwise be written alike.
 *
 * @param {number} instant - when it happened, seconds
 * @param {number} offset - the UTC offset it happened at, minutes
 * @return {string} the month, `YYYY-MM`
 */
export function monthKey(instant, offset) {
	return local(instant, offset).toISOString().slice(0, 7)
}

/**
 * An instant as the clock the entry was made against read it (docs/architecture.md#time). A
 * Fahrtenbuch is judged on local dates, so a trip ending 00:30 in Berlin belongs to that day, not
 * the one UTC is still on. Read back in UTC, so the browser's own zone never enters.
 *
 * @param {number} instant - when it happened, seconds
 * @param {number} offset - the UTC offset it happened at, minutes
 * @return {Date} that wall clock, to be read with UTC getters and formatters
 */
function local(instant, offset) {
	return new Date((instant + offset * 60) * 1000)
}

/**
 * A stored moment as a date-time picker holds it. The picker reads and writes the browser's clock,
 * so the moment is put in as the wall clock of its own offset, as the timeline shows it: a trip
 * driven at 23:50 in Lisbon reads 23:50 in Berlin too, not 00:50 the next day.
 *
 * @param {number} instant - when it happened, seconds
 * @param {number} offset - the UTC offset it happened at, minutes
 * @return {Date} that wall clock in the browser's zone; one the zone skips comes out an hour later
 */
export function toPicker(instant, offset) {
	const wall = local(instant, offset)
	const shown = new Date(wall.getUTCFullYear(), wall.getUTCMonth(), wall.getUTCDate(), wall.getUTCHours(), wall.getUTCMinutes(), wall.getUTCSeconds())
	// The constructor reads a year below 100 as 19xx.
	shown.setFullYear(wall.getUTCFullYear())

	return shown
}

/**
 * The inverse. A moment is read in the zone it was stated in (docs/architecture.md#time). A new
 * moment takes the browser's zone, at the moment itself and not now, so a trip entered in July and
 * dated in January is stated as it was driven. A moved one takes the zone it names, so it follows
 * that zone's summer time wherever the editor is. One that names none keeps its stored offset,
 * unless that is the browser's at its instant: then it was stated where the browser is.
 *
 * @param {Date} picked - what the picker holds
 * @param {{at: number, off: number, tz?: string|null}|null} held - the stored moment the picker was
 *   opened on, or null for a new one
 * @return {{at: number, off: number, tz: string|null}} the instant in seconds, its offset in
 *   minutes and the zone that gave the offset, null where no zone did
 */
export function fromPicker(picked, held) {
	const own = { at: Math.floor(picked.getTime() / 1000), off: -picked.getTimezoneOffset(), tz: browserZone() }
	if (held === null) {
		return own
	}
	const tz = held.tz ?? null
	// Untouched, it goes back as stored: the picker cannot hold a wall clock the browser skips,
	// nor the second of two it repeats.
	if (picked.getTime() === toPicker(held.at, held.off).getTime()) {
		return { at: held.at, off: held.off, tz }
	}
	const wall = wallOf(picked)
	const zoned = tz === null ? null : inZone(wall, tz)
	if (zoned !== null) {
		return { ...zoned, tz }
	}
	// A zone this browser does not know still goes back: the server keeps it where it gives the
	// offset sent (Field::momentZone()), so a browser that knows it moves the moment by it later.
	if (held.off === -new Date(held.at * 1000).getTimezoneOffset()) {
		return { ...own, tz: tz ?? own.tz }
	}

	return { at: wall / 1000 - held.off * 60, off: held.off, tz }
}

/** @return {string|null} the browser's IANA zone, null where it names none */
function browserZone() {
	return Intl.DateTimeFormat().resolvedOptions().timeZone ?? null
}

/**
 * @param {Date} picked - what the picker holds
 * @return {number} its wall clock read as UTC, in whole seconds' milliseconds
 */
function wallOf(picked) {
	const utc = new Date(Date.UTC(picked.getFullYear(), picked.getMonth(), picked.getDate(), picked.getHours(), picked.getMinutes(), picked.getSeconds()))
	// Date.UTC() reads a year below 100 as 19xx.
	utc.setUTCFullYear(picked.getFullYear())

	return utc.getTime()
}

/**
 * A wall clock read in a zone, as a clock there reads it: one the zone skips is an hour later, and
 * of two it repeats the first, as the browser's own Date does in its zone.
 *
 * @param {number} wall - the wall clock read as UTC, milliseconds
 * @param {string} zone - an IANA zone
 * @return {{at: number, off: number}|null} the instant in seconds and the zone's offset there, or
 *   null where the browser does not know the zone
 */
function inZone(wall, zone) {
	let offsetAt
	try {
		offsetAt = zoneOffsets(zone)
	} catch {
		return null
	}
	// No zone changes its offset twice in two days, so the offsets either side are all it can be.
	const before = offsetAt(wall - DAY)
	const after = offsetAt(wall + DAY)
	const fits = [before, after].filter((off) => offsetAt(wall - off * MINUTE) === off)
	// Two fit where the hour repeats; the larger offset is the earlier instant. None fit where it is
	// skipped, and the offset before the change reads the clock an hour on.
	const off = fits.length > 0 ? Math.max(...fits) : before
	const at = (wall - off * MINUTE) / 1000

	return { at, off: offsetAt(at * 1000) }
}

const MINUTE = 60 * 1000
const DAY = 24 * 60 * MINUTE

/**
 * @param {string} zone - an IANA zone
 * @return {(instant: number) => number} the zone's UTC offset in minutes at an instant in milliseconds
 * @throws {RangeError} where the browser does not know the zone
 */
function zoneOffsets(zone) {
	const format = new Intl.DateTimeFormat('en-US', {
		timeZone: zone,
		hourCycle: 'h23',
		era: 'short',
		year: 'numeric',
		month: 'numeric',
		day: 'numeric',
		hour: 'numeric',
		minute: 'numeric',
		second: 'numeric',
	})

	return (instant) => {
		const parts = Object.fromEntries(format.formatToParts(new Date(instant)).map((part) => [part.type, part.value]))
		const year = parts.era === 'BC' ? 1 - Number(parts.year) : Number(parts.year)
		const shown = new Date(Date.UTC(year, Number(parts.month) - 1, Number(parts.day), Number(parts.hour), Number(parts.minute), Number(parts.second)))
		shown.setUTCFullYear(year)

		return Math.round((shown.getTime() - Math.floor(instant / 1000) * 1000) / MINUTE)
	}
}

/**
 * A calendar day as the date picker wants it. The day is one fact and carries no time of day
 * (docs/architecture.md#time), so it is built at local midnight: `new Date('2019-03-07')` is UTC
 * midnight, which every local getter west of Greenwich reads back as the 6th.
 *
 * @param {string|null|undefined} day - the day as the API states it, `YYYY-MM-DD`
 * @return {Date|null} that day, or null when there is none
 */
export function parseDay(day) {
	const parts = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(day ?? '').trim())

	return parts === null ? null : new Date(Number(parts[1]), Number(parts[2]) - 1, Number(parts[3]))
}

/**
 * The inverse, with the same local getters the picker itself formats with.
 *
 * @param {Date|null|undefined} date - what the picker holds
 * @return {string} the day as the API states it, or the empty string for no day
 */
export function formatDay(date) {
	if (!(date instanceof Date) || Number.isNaN(date.getTime())) {
		return ''
	}

	return [
		String(date.getFullYear()).padStart(4, '0'),
		String(date.getMonth() + 1).padStart(2, '0'),
		String(date.getDate()).padStart(2, '0'),
	].join('-')
}
