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
