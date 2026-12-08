/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'

import { periodOf } from './period.js'

// Local midnights, as the person's calendar has them: the periods are theirs, not UTC's.
/** @type {(year: number, month: number, day: number) => number} */
const at = (year, month, day) => new Date(year, month - 1, day).getTime() / 1000
const NOW = new Date(2026, 8, 19, 15, 30)

describe('the header period', () => {
	it('is the last twelve months up to the end of today by default, after the twelve before', () => {
		expect(periodOf('last-12', NOW)).toEqual({
			from: at(2025, 9, 20),
			to: at(2026, 9, 20),
			before: { from: at(2024, 9, 20), to: at(2025, 9, 20) },
		})
	})

	it('compares this year so far with last year as far', () => {
		expect(periodOf('this-year', NOW)).toEqual({
			from: at(2026, 1, 1),
			to: at(2026, 9, 20),
			before: { from: at(2025, 1, 1), to: at(2025, 9, 20) },
		})
	})

	it('compares last year with the one before it', () => {
		expect(periodOf('last-year', NOW)).toEqual({
			from: at(2025, 1, 1),
			to: at(2026, 1, 1),
			before: { from: at(2024, 1, 1), to: at(2025, 1, 1) },
		})
	})

	it('compares one month with the month before, across a year', () => {
		expect(periodOf('month', NOW, '2026-01')).toEqual({
			from: at(2026, 1, 1),
			to: at(2026, 2, 1),
			before: { from: at(2025, 12, 1), to: at(2026, 1, 1) },
		})
	})

	/**
	 * A year before 29 February is the 28th, so the twelve months start on 1 March, and each
	 * period compared with ends where its follower starts.
	 */
	it('starts a year back on 29 February at 1 March, and leaves no day between the two periods', () => {
		const leap = new Date(2028, 1, 29, 15, 30)

		expect(periodOf('last-12', leap)).toEqual({
			from: at(2027, 3, 1),
			to: at(2028, 3, 1),
			before: { from: at(2026, 3, 1), to: at(2027, 3, 1) },
		})
		expect(periodOf('this-year', leap).before).toEqual({ from: at(2027, 1, 1), to: at(2027, 3, 1) })
	})

	/** Twelve months back from tomorrow, on the days around 29 February too: no day in both periods. */
	it('meets the period it is compared with on the days around 29 February', () => {
		expect(periodOf('last-12', new Date(2028, 1, 28, 12))).toEqual({
			from: at(2027, 3, 1),
			to: at(2028, 2, 29),
			before: { from: at(2026, 3, 1), to: at(2027, 3, 1) },
		})
		expect(periodOf('last-12', new Date(2029, 1, 28, 12))).toEqual({
			from: at(2028, 3, 1),
			to: at(2029, 3, 1),
			before: { from: at(2027, 3, 1), to: at(2028, 3, 1) },
		})
	})

	it('takes this month when no month was picked', () => {
		expect(periodOf('month', NOW).from).toBe(at(2026, 9, 1))
	})
})
