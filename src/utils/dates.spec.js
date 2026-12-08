/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'

import { inZone } from '../../tests/js/zone.js'
import { formatDay, formatMonth, formatSpan, formatWhen, fromPicker, fullMoment, isoInstant, monthKey, parseDay, shortDate, toPicker } from './dates.js'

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

/**
 * A stored moment in a picker that reads the browser's clock: what a sheet edits. Run in Berlin,
 * so the stored offset and the browser's differ, and the browser zone skips and repeats an hour.
 */
describe('a stored moment in the picker', () => {
	inZone('Europe/Berlin')

	/** 31 December 2025, 23:50 in Lisbon: already the new year in Berlin. */
	const LISBON_NIGHT = { at: 1767225000, off: 0, tz: null }

	it('shows the wall clock of the stored offset, not the browser\'s', () => {
		const shown = toPicker(LISBON_NIGHT.at, LISBON_NIGHT.off)

		expect([shown.getFullYear(), shown.getMonth(), shown.getDate(), shown.getHours(), shown.getMinutes()]).toEqual([2025, 11, 31, 23, 50])
	})

	it('goes back as it came when nobody touched it', () => {
		expect(fromPicker(toPicker(LISBON_NIGHT.at, LISBON_NIGHT.off), LISBON_NIGHT)).toEqual(LISBON_NIGHT)
	})

	it('keeps the stored offset for a time the editor picked', () => {
		expect(fromPicker(new Date(2025, 11, 31, 23, 55), LISBON_NIGHT)).toEqual({ at: 1767225300, off: 0, tz: null })
	})

	/** 29 March 2026, 02:30 at offset 0: Berlin goes from 02:00 straight to 03:00 that night. */
	it('goes back as it came on a wall clock the browser skips', () => {
		const skipped = { at: 1774751400, off: 0, tz: null }

		expect(fromPicker(toPicker(skipped.at, skipped.off), skipped)).toEqual(skipped)
	})

	/** 25 October 2026, 02:30 at offset 0: Berlin reads 02:30 twice that night. */
	it('reads a wall clock the browser repeats at the stored offset', () => {
		const repeated = { at: 1792895400, off: 0, tz: null }
		const shown = toPicker(repeated.at, repeated.off)

		expect([shown.getDate(), shown.getHours(), shown.getMinutes()]).toEqual([25, 2, 30])
		expect(fromPicker(shown, repeated)).toEqual(repeated)
		expect(fromPicker(new Date(2026, 9, 25, 2, 30), LISBON_NIGHT)).toEqual(repeated)
	})

	/** Stored where the browser is, the moment follows the browser's summer time when it moves. */
	it('takes the browser\'s offset for a moment moved in the zone it was stored in', () => {
		// 10 January 2026, 12:00 in Berlin, moved to 10 July, 12:00: summer time.
		const winter = { at: 1768042800, off: 60 }

		expect(fromPicker(new Date(2026, 6, 10, 12, 0), winter)).toEqual({ at: 1783677600, off: 120, tz: 'Europe/Berlin' })
	})

	/** 25 October 2026, the second 02:30 in Berlin: the picker can only hold the first. */
	it('goes back as it came in the hour the browser repeats', () => {
		const second = { at: 1792891800, off: 60, tz: null }

		expect(fromPicker(toPicker(second.at, second.off), second)).toEqual(second)
	})

	it('takes the browser\'s offset for a new entry', () => {
		const summer = new Date(2026, 6, 1, 12, 0)

		expect(fromPicker(summer, null)).toEqual({ at: Math.floor(summer.getTime() / 1000), off: 120, tz: 'Europe/Berlin' })
	})
})

/**
 * A moment that names the zone it was stated in, edited from Berlin: moved, it takes that zone's
 * offset at the picked wall clock, as a clock there would read it.
 */
describe('a stored moment that names its zone', () => {
	inZone('Europe/Berlin')

	/** 10 January 2026, 12:00 in Lisbon. */
	const LISBON_WINTER = { at: 1768046400, off: 0, tz: 'Europe/Lisbon' }

	it('takes the summer time of its own zone when moved into it', () => {
		expect(fromPicker(new Date(2026, 6, 10, 12, 0), LISBON_WINTER)).toEqual({ at: 1783681200, off: 60, tz: 'Europe/Lisbon' })
	})

	it('takes the summer time of a zone west of the browser', () => {
		const newYork = { at: 1768064400, off: -300, tz: 'America/New_York' }

		expect(fromPicker(new Date(2026, 6, 10, 12, 0), newYork)).toEqual({ at: 1783699200, off: -240, tz: 'America/New_York' })
	})

	it('goes back as it came when nobody touched it', () => {
		expect(fromPicker(toPicker(LISBON_WINTER.at, LISBON_WINTER.off), LISBON_WINTER)).toEqual(LISBON_WINTER)
	})

	/** 29 March 2026: Lisbon goes from 01:00 straight to 02:00. */
	it('reads a wall clock its zone skips an hour later, as a clock there would', () => {
		expect(fromPicker(new Date(2026, 2, 29, 1, 30), LISBON_WINTER)).toEqual({ at: 1774747800, off: 60, tz: 'Europe/Lisbon' })
	})

	/** 25 October 2026: Lisbon reads 01:30 twice. */
	it('reads a wall clock its zone repeats as the first of the two', () => {
		expect(fromPicker(new Date(2026, 9, 25, 1, 30), LISBON_WINTER)).toEqual({ at: 1792888200, off: 60, tz: 'Europe/Lisbon' })
	})

	/** The server keeps the zone only where it gives that offset (Field::momentZone()). */
	it('keeps its stored offset and names its zone still where the browser knows no such zone', () => {
		const unknown = { ...LISBON_WINTER, tz: 'Nowhere/Atlantis' }

		expect(fromPicker(new Date(2026, 6, 10, 12, 0), unknown)).toEqual({ at: 1783684800, off: 0, tz: 'Nowhere/Atlantis' })
	})
})
