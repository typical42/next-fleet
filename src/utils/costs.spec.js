/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'

import { barsOf, co2Of, labelsOf, tableOf } from './costs.js'

/**
 * @param {object} [sum] - what differs from a priced period with nothing in it
 * @return {import('../services/api.types.js').CostSum} the period's cost
 */
function sum(sum = {}) {
	return { total: 0, energy: 0, maintenance: 0, expenses: [], incomplete: false, unstated: false, ...sum }
}

/** A period with no rows: no sums at all (lib/Service/Figures/StatisticsService.php). */
const EMPTY = sum({ total: null, energy: null, maintenance: null, expenses: null })

/**
 * @param {Record<number, import('../services/api.types.js').CostSum>} sums - the buckets that differ from
 *   empty, by index
 * @param {import('../services/api.types.js').CostSum} [range] - the range's
 * @param {number} [count] - how many buckets
 * @return {import('../services/api.types.js').CostSeries} one currency's series
 */
function series(sums, range = sum(), count = 12) {
	return { currency: 'EUR', buckets: Array.from({ length: count }, (_, i) => sums[i] ?? EMPTY), range }
}

/**
 * @param {string[]} starts - each bucket's first day, then the day after the last, in UTC
 * @param {'month'|'year'} [bucket] - what the buckets are
 * @return {import('../services/api.types.js').Statistics} a range as the route answers it, without costs
 */
function statistics(starts, bucket = 'month') {
	const at = starts.map((day) => Date.parse(`${day}T00:00:00Z`) / 1000)

	return { from: at[0], to: at[at.length - 1], bucket, buckets: at.slice(0, -1).map((from, i) => ({ from, to: at[i + 1] })), vehicles: [], costs: [], per_distance: [], consumption: [], distance: [], by_driver: [], by_cost_centre: [], co2: null, budget: null }
}

const YEAR = statistics([...Array.from({ length: 12 }, (_, i) => `2025-${String(i + 1).padStart(2, '0')}-01`), '2026-01-01'])

describe('the bars', () => {
	it('stacks energy, maintenance and expenses from the baseline, scaled to the dearest bucket', () => {
		const bars = barsOf(series({
			0: sum({ total: 20000, energy: 10000, maintenance: 6000, expenses: [{ category: 'toll', total: 1000 }, { category: null, total: 3000 }] }),
			1: sum({ total: 10000, energy: 10000 }),
		}))

		expect(bars[0]).toEqual({
			empty: false,
			bands: [
				{ band: 'energy', from: 0, to: 0.5 },
				{ band: 'maintenance', from: 0.5, to: 0.8 },
				{ band: 'expenses', from: 0.8, to: 1 },
			],
		})
		expect(bars[1].bands).toEqual([{ band: 'energy', from: 0, to: 0.5 }])
	})

	it('marks a bucket without rows as empty rather than drawing it at zero', () => {
		const bars = barsOf(series({ 2: sum({ total: 5000, energy: 5000 }) }))

		expect(bars).toHaveLength(12)
		expect(bars[0]).toEqual({ empty: true, bands: [] })
		expect(bars[2].empty).toBe(false)
	})

	it('draws a priced bucket that cost nothing as no bar, and not as empty', () => {
		expect(barsOf(series({ 0: sum() }))[0]).toEqual({ empty: false, bands: [] })
	})

	/** A refund is a row too, but a bar grows from the baseline up. */
	it('leaves a negative band out of the stack', () => {
		const bars = barsOf(series({ 0: sum({ total: 4000, energy: 5000, expenses: [{ category: 'fine', total: -1000 }] }) }))

		expect(bars[0].bands).toEqual([{ band: 'energy', from: 0, to: 1 }])
	})
})

describe('the bucket labels', () => {
	it('names the months of one calendar year by their short names', () => {
		const labels = labelsOf(YEAR, 'en', 'UTC')

		expect(labels).toHaveLength(12)
		expect([labels[0], labels[11]]).toEqual(['Jan', 'Dec'])
	})

	it('names the year beside each month of a range across two', () => {
		expect(labelsOf(statistics(['2024-11-01', '2024-12-01', '2025-01-01', '2025-02-01']), 'en', 'UTC'))
			.toEqual(['Nov 24', 'Dec 24', 'Jan 25'])
	})

	it('names years by their number', () => {
		expect(labelsOf(statistics(['2023-07-15', '2024-01-01', '2025-01-01', '2025-03-01'], 'year'), 'en', 'UTC'))
			.toEqual(['2023', '2024', '2025'])
	})

	/** The server cut the buckets at the reader's midnight; read in UTC, January would be December. */
	it('reads each bucket in the reader\'s zone', () => {
		const berlin = { ...YEAR, buckets: [{ from: Date.parse('2024-12-31T23:00:00Z') / 1000, to: Date.parse('2025-01-31T23:00:00Z') / 1000 }] }

		expect(labelsOf(berlin, 'en', 'Europe/Berlin')).toEqual(['Jan'])
	})
})

describe('the table', () => {
	const answer = series({
		0: sum({ total: 20000, energy: 10000, maintenance: 6000, expenses: [{ category: 'toll', total: 1000 }, { category: null, total: 3000 }] }),
		1: sum({ total: 10000, energy: 10000 }),
	}, sum({ total: 30000, energy: 20000, maintenance: 6000, expenses: [{ category: 'toll', total: 1000 }, { category: null, total: 3000 }] }))
	const labels = labelsOf(YEAR, 'en', 'UTC')

	it('heads the columns with the buckets, the whole range and each row\'s share of it', () => {
		const { columns } = tableOf(answer, labels, 'en')

		expect(columns).toHaveLength(14)
		expect(columns[0]).toBe('Jan')
		expect(columns[11]).toBe('Dec')
		expect(columns.slice(12)).toEqual(['Whole period', 'Share'])
	})

	it('breaks the expenses out by category under the three bands, and totals the bucket', () => {
		const { rows } = tableOf(answer, labels, 'en')

		expect(rows.map((row) => [row.label, row.item])).toEqual([
			['Energy', false],
			['Maintenance', false],
			['Expenses', false],
			['Toll', true],
			['Uncategorised', true],
			['Total', false],
		])
		expect(rows.map((row) => row.cells[0])).toEqual(['€100.00', '€60.00', '€40.00', '€10.00', '€30.00', '€200.00'])
		expect(rows.map((row) => row.cells[12])).toEqual(['€200.00', '€60.00', '€40.00', '€10.00', '€30.00', '€300.00'])
	})

	it('states each row\'s share of the whole range', () => {
		const { rows } = tableOf(answer, labels, 'en')

		expect(rows.map((row) => row.cells[13])).toEqual(['67%', '20%', '13%', '3%', '10%', '100%'])
	})

	it('states no share of a range that cost nothing', () => {
		const { rows } = tableOf(series({}, EMPTY), labels, 'en')

		expect(rows.map((row) => row.cells[13])).toEqual(['–', '–', '–', '–'])
	})

	it('states a zero for a category a priced bucket did not have', () => {
		const { rows } = tableOf(answer, labels, 'en')

		expect(rows.find((row) => row.label === 'Toll')?.cells[1]).toBe('€0.00')
	})

	it('says a bucket without rows has none, rather than a zero', () => {
		const { rows } = tableOf(answer, labels, 'en')

		expect(rows.map((row) => row.cells[2])).toEqual(['–', '–', '–', '–', '–', 'No entries'])
	})
})

describe('the CO₂ estimate', () => {
	const FUELS = 'https://example.org/fuels'
	const GRID = 'https://example.org/grid'

	it('states the kilograms as an estimate, and cites the fuel factors', () => {
		const co2 = co2Of({ grams: 109630, unstated: false, source: FUELS, year: null, grid: null }, 'en')

		expect(co2.figure).toBe('≈ 110 kg')
		expect(co2.notes).toEqual(['An estimate: what was filled up or charged, times its emission factor'])
		expect(co2.sources).toEqual([{ label: 'Fuel factors', href: FUELS }])
	})

	it('names the fuel factors\' year in their citation, as the grid factor\'s', () => {
		const co2 = co2Of({ grams: 109630, unstated: false, source: FUELS, year: 2022, grid: null }, 'en')

		expect(co2.sources).toEqual([{ label: 'Fuel factors 2022', href: FUELS }])
	})

	it('names the grid factor with its year and cites it', () => {
		const co2 = co2Of({ grams: 3630, unstated: false, source: FUELS, year: null, grid: { grams: 363, year: 2024, source: GRID } }, 'en')

		expect(co2.notes).toContain('Electricity at 363 g/kWh, the average of 2024')
		expect(co2.sources).toEqual([{ label: 'Fuel factors', href: FUELS }, { label: 'Grid factor 2024', href: GRID }])
	})

	it('says when electricity was read at the reader\'s own grid factor, which cites nothing', () => {
		const co2 = co2Of({ grams: 1200, unstated: false, source: FUELS, year: null, grid: { grams: 120, year: null, source: null } }, 'en')

		expect(co2.notes).toContain('Electricity at 120 g/kWh, your own figure from the settings')
		expect(co2.sources).toEqual([{ label: 'Fuel factors', href: FUELS }])
	})

	/** CNG in cubic metres has no factor though CNG has one: the note names both causes. */
	it('says it left out what has no factor for its energy or unit', () => {
		expect(co2Of({ grams: 1000, unstated: true, source: FUELS, year: null, grid: null }, 'en').notes)
			.toContain('Leaves out fill-ups with no emission factor for their energy or unit')
	})

	/** A CNG-only year had fill-ups; none of them has a factor. */
	it('says the figure is not stated when every fill-up lacks a factor', () => {
		const co2 = co2Of({ grams: null, unstated: true, source: FUELS, year: null, grid: null }, 'en')

		expect(co2.figure).toBe('Not stated')
		expect(co2.notes).toContain('Leaves out fill-ups with no emission factor for their energy or unit')
	})

	it('has no figure for a year with nothing burnt', () => {
		expect(co2Of({ grams: null, unstated: false, source: FUELS, year: null, grid: null }, 'en').figure).toBe('No fill-ups')
	})

	it('is unavailable, not zero, where the country states no factors', () => {
		expect(co2Of(null, 'en')).toEqual({
			figure: 'Unavailable',
			notes: ['The country this vehicle is kept under states no emission factors'],
			sources: [],
		})
	})
})
