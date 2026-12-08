/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { t } from './l10n.js'

/** @typedef {[number, number, number]} Day year, month from 0, day - as `new Date()` takes them */

/**
 * The periods the vehicle header offers, the default first
 * (docs/ui.md#one-timeline-not-a-tab-per-table).
 */
export const PERIODS = ['last-12', 'this-year', 'last-year', 'month']

/**
 * @param {string} period - one of PERIODS
 * @return {string} what the picker calls it
 */
export function periodWord(period) {
	return {
		'last-12': t('nextfleet', 'Last 12 months'),
		'this-year': t('nextfleet', 'This year'),
		'last-year': t('nextfleet', 'Last year'),
		month: t('nextfleet', 'One month'),
	}[period] ?? period
}

/**
 * A period as the header reads it: `[from, to)` in unix seconds between the browser's local
 * midnights, since a year starts where the person is. `before`, the period compared with, is the
 * same span one step back: a year for the yearly ones, a month for a month.
 *
 * @param {string} period - one of PERIODS
 * @param {Date} now - the moment the header is read
 * @param {string|null} [month] - `YYYY-MM` for the month period; this month when not given
 * @return {{from: number, to: number, before: {from: number, to: number}}}
 */
export function periodOf(period, now, month = null) {
	const year = now.getFullYear()
	// Counted as a date, not as day 30 of February, which a step back would carry into March.
	const next = new Date(year, now.getMonth(), now.getDate() + 1)
	/** @type {Day} */
	const tomorrow = [next.getFullYear(), next.getMonth(), next.getDate()]
	/** @type {Record<string, [Day, Day, number]>} start, end and step in months */
	const yearly = {
		// Twelve months back from tomorrow, by the same step `before` takes, so the two meet.
		'last-12': [[tomorrow[0] - 1, tomorrow[1], tomorrow[2]], tomorrow, 12],
		'this-year': [[year, 0, 1], tomorrow, 12],
		'last-year': [[year - 1, 0, 1], [year, 0, 1], 12],
	}
	const [start, end, step] = yearly[period] ?? monthOf(month, now)

	/** @type {(day: Day, back?: number) => number} */
	const instant = ([y, m, d], back = 0) => new Date(y, m - back, d).getTime() / 1000

	return {
		from: instant(start),
		to: instant(end),
		before: { from: instant(start, step), to: instant(end, step) },
	}
}

/**
 * @param {string|null} month - `YYYY-MM`, or null for the month `now` is in
 * @param {Date} now - the moment the header is read
 * @return {[Day, Day, number]} its first day, the next month's, and a one-month step
 */
function monthOf(month, now) {
	const [year, index] = month ? [Number(month.slice(0, 4)), Number(month.slice(5, 7)) - 1] : [now.getFullYear(), now.getMonth()]

	return [[year, index, 1], [year, index + 1, 1], 1]
}
