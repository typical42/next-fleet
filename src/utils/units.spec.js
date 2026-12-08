/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { CONSUMPTION, convert, DISTANCE, GAS, hasFactor, shownUnits, unitsInQuestion, unitsOf, VOLUME } from './units.js'

describe('convert', () => {
	// Worked by hand from each unit's definition, as lib/Service/Units/Units.php is tested.
	it.each([
		[1, DISTANCE, 'mi', 'km', 1.609344],
		[10000, DISTANCE, 'mi', 'km', 16093.44],
		[1.609344, DISTANCE, 'km', 'mi', 1],
		[1, VOLUME, 'us_gal', 'l', 3.785411784],
		[1, VOLUME, 'uk_gal', 'l', 4.54609],
		[1, GAS, 'gge', 'kg', 2.5673328142],
		[42.5, DISTANCE, 'km', 'km', 42.5],
	])('converts %d %s from %s to %s by the definition', (value, kind, from, to, expected) => {
		expect(convert(value, kind, from, to)).toBeCloseTo(expected, 9)
	})

	it('weighs a thousand GGE to the gram, as the server does', () => {
		// 1000 × 5.660 lb × 0.45359237 kg/lb = 2567.3328142 kg.
		expect(Math.round(convert(1000, GAS, 'gge', 'kg') * 1000)).toBe(2567333)
	})

	it('gives back the figure it converted, for every pair of units', () => {
		// A fixed sequence, so a failure is the same failure on the next run.
		let seed = 14
		const next = () => {
			seed = (seed * 48271) % 2147483647
			return seed / 2147483647
		}
		for (const kind of [DISTANCE, VOLUME, GAS]) {
			const units = unitsOf(kind).filter((unit) => hasFactor(kind, unit))
			for (const from of units) {
				for (const to of units) {
					for (let i = 0; i < 200; i++) {
						const value = Math.round(next() * 1e9) / 10 + 0.1
						const back = convert(convert(value, kind, from, to), kind, to, from)
						expect(Math.abs(back - value)).toBeLessThanOrEqual(value * 1e-12)
					}
				}
			}
		}
	})

	it('converts no cubic metre of gas, whose mass depends on pressure', () => {
		expect(hasFactor(GAS, 'm3')).toBe(false)
		expect(() => convert(1, GAS, 'm3', 'kg')).toThrow()
	})

	it('refuses a unit the kind does not have', () => {
		expect(() => convert(1, DISTANCE, 'h', 'km')).toThrow()
	})
})

describe('unitsOf', () => {
	it('names the units of each kind, as the server does', () => {
		expect(unitsOf(DISTANCE)).toEqual(['km', 'mi'])
		expect(unitsOf(VOLUME)).toEqual(['l', 'us_gal', 'uk_gal'])
		expect(unitsOf(GAS)).toEqual(['kg', 'm3', 'gge'])
		expect(unitsOf(CONSUMPTION)).toEqual(['l_100km', 'km_l', 'mpg_us', 'mpg_uk'])
	})
})

describe('unitsInQuestion', () => {
	const MINE = { odo_unit: 'mi', volume_unit: 'us_gal', gas_unit: 'gge' }

	it('asks about each unit the vehicle takes that is not the owner\'s', () => {
		const car = { odo_unit: 'km', volume_unit: 'l', gas_unit: 'kg', energy_types: ['petrol', 'cng'] }

		expect(unitsInQuestion(car, MINE)).toEqual([
			{ column: 'odo_unit', kind: DISTANCE, from: 'km', to: 'mi' },
			{ column: 'volume_unit', kind: VOLUME, from: 'l', to: 'us_gal' },
			{ column: 'gas_unit', kind: GAS, from: 'kg', to: 'gge' },
		])
	})

	it('leaves out what the vehicle does not fill and the units already the owner\'s', () => {
		const ev = { odo_unit: 'mi', volume_unit: 'l', gas_unit: 'kg', energy_types: ['electric'] }

		expect(unitsInQuestion(ev, MINE)).toEqual([])
	})

	/** Hours have no other unit of their kind to be in. */
	it('does not ask about a counter of hours', () => {
		const tractor = { odo_unit: 'h', volume_unit: 'l', gas_unit: 'kg', energy_types: ['diesel'] }

		expect(unitsInQuestion(tractor, MINE).map((one) => one.column)).toEqual(['volume_unit'])
	})

	it('asks nothing before the defaults are read', () => {
		expect(unitsInQuestion({ odo_unit: 'km', energy_types: ['petrol'] }, null)).toEqual([])
	})
})

describe('shownUnits', () => {
	const CAR = { odo_unit: 'mi', volume_unit: 'us_gal', gas_unit: 'gge' }

	it('names only the units the write\'s numbers count in', () => {
		expect(shownUnits(CAR, ['odo_unit', 'volume_unit'])).toEqual({ units: { odo_unit: 'mi', volume_unit: 'us_gal' } })
	})

	/** No `units` is checked as before, and an empty one would claim a check that compares nothing. */
	it('sends nothing for a write without a measured number', () => {
		expect(shownUnits(CAR, [])).toEqual({})
	})

	it('leaves out a unit the vehicle was not read with', () => {
		expect(shownUnits({ odo_unit: 'km' }, ['odo_unit', 'gas_unit'])).toEqual({ units: { odo_unit: 'km' } })
		expect(shownUnits({ odo_unit: null }, ['odo_unit'])).toEqual({})
	})
})
