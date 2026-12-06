/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'
import { formatDay, formatMonth, formatSpan, formatWhen, fullMoment, isoInstant, monthKey, parseDay, shortDate } from './dates.js'

vi.mock('@nextcloud/l10n', () => ({
	getCanonicalLocale: () => 'en-GB',
	t: (/** @type {string} */ app, /** @type {string} */ text, /** @type {Record<string, string>} */ vars = {}) => text.replace(/\{(\w+)\}/g, (/** @type {string} */ whole, /** @type {string} */ key) => vars[key] ?? whole),
}))

describe('a calendar day', () => {
	it('survives the trip through the picker', () => {
		expect(formatDay(parseDay('2019-03-07'))).toBe('2019-03-07')
		expect(formatDay(parseDay('2024-01-01'))).toBe('2024-01-01')
		expect(parseDay('2019-03-07')?.getDate()).toBe(7)
	})

	it('is nothing when there is no day', () => {
		expect(parseDay(null)).toBeNull()
		expect(parseDay('')).toBeNull()
		expect(formatDay(null)).toBe('')
	})
})

/** Half past midnight in Berlin on the 3rd, half past eleven on the 2nd in UTC. */
const BERLIN_NIGHT = { at: 1788391800, off: 120 }

/** An hour into September in Berlin, still August in UTC: the same question at a month boundary. */
const BERLIN_FIRST = { at: 1788217200, off: 120 }

describe('an instant on screen', () => {
	/** The day the driver was living in, with the separators the reader's locale writes. */
	it('is the day the offset it was entered at puts it on', () => {
		expect(shortDate(BERLIN_NIGHT.at, BERLIN_NIGHT.off, 'de-DE')).toBe('03.09.')
		expect(shortDate(BERLIN_NIGHT.at, BERLIN_NIGHT.off, 'en-GB')).toBe('03/09')
	})

	it('is named whole when nothing around it gives the month and year', () => {
		expect(fullMoment(BERLIN_NIGHT.at, BERLIN_NIGHT.off, 'de-DE')).toBe('03.09.2026, 01:30')
		expect(fullMoment(BERLIN_NIGHT.at, BERLIN_NIGHT.off, 'en-GB')).toBe('3 Sept 2026, 01:30')
	})

	/** The reason the offset is stored (docs/adr/0007-time-is-an-instant-plus-an-offset.md). */
	it('is a different day without its offset', () => {
		expect(shortDate(BERLIN_NIGHT.at, 0, 'de-DE')).toBe('02.09.')
	})

	it('states the same moment to a machine as to a reader', () => {
		expect(isoInstant(BERLIN_NIGHT.at, BERLIN_NIGHT.off)).toBe('2026-09-03T01:30:00+02:00')
		expect(isoInstant(BERLIN_NIGHT.at, 0)).toBe('2026-09-02T23:30:00+00:00')
		// Newfoundland is half an hour off the hour, and west of Greenwich.
		expect(isoInstant(BERLIN_NIGHT.at, -150)).toBe('2026-09-02T21:00:00-02:30')
	})

	/**
	 * The sticky header's word, and the key that groups the rows under it
	 * (docs/ui.md#one-timeline-not-a-tab-per-table).
	 */
	it('names its month and groups by it', () => {
		expect(formatMonth(BERLIN_FIRST.at, BERLIN_FIRST.off, 'de-DE')).toBe('September 2026')
		expect(monthKey(BERLIN_FIRST.at, BERLIN_FIRST.off)).toBe('2026-09')
		expect(monthKey(BERLIN_FIRST.at, 0)).toBe('2026-08')
	})
})

describe('formatSpan', () => {
	it('names a span within one day once, with both clock times', () => {
		expect(formatSpan(1790942400, 120, 1790956800, 120, 'en-GB')).toBe('Fri 02/10, 14:00–18:00')
		expect(formatSpan(1790942400, 120, 1790956800, 120, 'de-DE')).toBe('Fr., 02.10., 14:00–18:00 Uhr')
	})

	/** Each end is the wall clock of its own offset: a night that leaves summer time still ends at 10:00. */
	it('reads each end at its own offset', () => {
		expect(formatSpan(1792879200, 120, 1792918800, 60, 'en-GB')).toBe('Sun 25/10, 00:00–10:00')
	})

	// Intl sets the dash between thin spaces here.
	it('names both days when it runs over midnight', () => {
		expect(formatSpan(1790942400, 120, 1790942400 + 2 * 86400, 120, 'en-GB')).toBe('Fri 02/10, 14:00 – Sun 04/10, 14:00')
	})
})

describe('formatWhen', () => {
	it('names the weekday, the day and the clock time at the moment\'s own offset', () => {
		expect(formatWhen(1790956800, 120, 'en-GB')).toBe('Fri 02/10, 18:00')
		expect(formatWhen(1790956800, 120, 'de-DE')).toBe('Fr., 02.10., 18:00')
	})
})
