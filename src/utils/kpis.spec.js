/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'

import { tilesOf } from './kpis.js'

const CAR = { uuid: 'v-1', updated_at: 1700000000, odo_value: 48210, odo_unit: 'km', volume_unit: 'l', second_unit: null, currency: 'EUR', energy_types: ['diesel'], may: ['view', 'costs'] }

/**
 * @param {object} [cost] - what differs from a plain euro period with a distance
 * @return {import('../services/api.types.js').Cost} the cost part of an answer
 */
function cost(cost = {}) {
	return { currency: 'EUR', net: false, per: 'km', distance: 1000, hours: null, total: 20000, energy: 12000, maintenance: 0, expenses: [], value: 2000, energy_value: 1200, value_per_hour: null, energy_value_per_hour: null, tco: null, incomplete: false, unstated: false, ...cost }
}

/**
 * @param {object} [kpis] - what differs from an answer with nothing in it but the cost
 * @return {import('../services/api.types.js').Kpis} the answer
 */
function kpis(kpis = {}) {
	return { consumption: [], consumption_per_hour: null, measured: ['diesel'], measured_per_hour: null, wall_side: null, cost: cost(), hours: null, ...kpis }
}

const DIESEL = { energy: 'diesel', amount: 61000, distance: 1000, per: 'km', value: 6.1, unit: 'l_100km' }

/**
 * @param {ReturnType<typeof tilesOf>} tiles - the header
 * @param {string} label - what the tile is called
 * @return {ReturnType<typeof tilesOf>[number]|undefined} the tile, when the header has one called so
 */
function tile(tiles, label) {
	return tiles.find((one) => one.label === label)
}

/**
 * @param {import('../services/api.types.js').Vehicle} vehicle - the vehicle as it was read
 * @param {import('../services/api.types.js').Kpis} now - the period's figures
 * @param {import('../services/api.types.js').Kpis|null} before - the period before's
 * @param {string} locale - the reader's
 * @return {ReturnType<typeof tilesOf>} the header but the odometer, which belongs to no period
 */
function periodTiles(vehicle, now, before, locale) {
	return tilesOf(vehicle, now, before, locale).slice(1)
}

describe('the header tiles', () => {
	it('states the odometer, consumption and the two costs of a plain car, in that order', () => {
		const tiles = tilesOf(CAR, kpis({ consumption: [DIESEL] }), null, 'en')

		expect(tiles.map((one) => [one.label, one.figure])).toEqual([
			['Odometer', '48,210 km'],
			['Diesel consumption', '6.1 l/100 km'],
			['Cost', '€20.00/100 km'],
			['Energy cost', '€12.00/100 km'],
		])
	})

	it('states a car in miles in its consumption unit, and its cost per 100 miles', () => {
		const car = { ...CAR, odo_value: 92013, odo_unit: 'mi', volume_unit: 'us_gal', currency: 'USD' }
		const tiles = tilesOf(car, kpis({ consumption: [{ ...DIESEL, per: 'mi', value: 30, unit: 'mpg_us' }], cost: cost({ currency: 'USD', per: 'mi' }) }), null, 'en-US')

		expect(tiles.map((one) => one.figure)).toEqual(['92,013 mi', '30.0 mpg', '$20.00/100 mi', '$12.00/100 mi'])
	})

	it('compares miles per gallon in miles per gallon', () => {
		const car = { ...CAR, odo_unit: 'mi', volume_unit: 'us_gal', currency: 'USD' }
		const mpg = { ...DIESEL, per: 'mi', unit: 'mpg_us' }

		const tiles = tilesOf(car, kpis({ consumption: [{ ...mpg, value: 30 }] }), kpis({ consumption: [{ ...mpg, value: 28 }] }), 'en-US')

		expect(tile(tiles, 'Diesel consumption')?.change).toBe('+2.0 mpg vs. the period before')
	})

	it('states no cost to a reader the owner keeps the costs from, and still states consumption', () => {
		const tiles = tilesOf({ ...CAR, may: ['view', 'log'] }, kpis({ consumption: [DIESEL] }), null, 'en')

		expect(tiles.map((one) => one.label)).toEqual(['Odometer', 'Diesel consumption'])
	})

	it('compares each figure with the period before, signed', () => {
		const before = kpis({ consumption: [{ ...DIESEL, value: 6.4 }], cost: cost({ value: 1900, energy_value: 1200 }) })
		const tiles = tilesOf(CAR, kpis({ consumption: [DIESEL] }), before, 'en')

		expect(tile(tiles, 'Diesel consumption')?.change).toBe('−0.3 l/100 km vs. the period before')
		expect(tile(tiles, 'Cost')?.change).toBe('+€1.00/100 km vs. the period before')
		expect(tile(tiles, 'Energy cost')?.change).toBe('±€0.00/100 km vs. the period before')
		// The counter is where the vehicle stands, not something a period has.
		expect(tile(tiles, 'Odometer')?.change).toBeNull()
	})

	it('says nothing about a period before that has no such figure', () => {
		const tiles = tilesOf(CAR, kpis({ consumption: [DIESEL] }), kpis({ cost: cost({ distance: null, value: null, energy_value: null }) }), 'en')

		expect(tile(tiles, 'Diesel consumption')?.change).toBeNull()
		expect(tile(tiles, 'Cost')?.change).toBeNull()
	})

	it('never compares a figure per hour with one per 100 km', () => {
		const before = kpis({ consumption: [{ ...DIESEL, per: 'h', value: 4.5, unit: null }], cost: cost({ per: 'h' }) })

		const tiles = tilesOf(CAR, kpis({ consumption: [DIESEL] }), before, 'en')

		expect(tile(tiles, 'Diesel consumption')?.change).toBeNull()
		expect(tile(tiles, 'Cost')?.change).toBeNull()
	})

	it('shows a plug-in hybrid two consumptions and the wall-side figure, never a blend', () => {
		const hybrid = { ...CAR, energy_types: ['petrol', 'electric'] }
		const answer = kpis({
			consumption: [
				{ energy: 'petrol', amount: 30000, distance: 500, per: 'km', value: 6, unit: 'l_100km' },
				{ energy: 'electric', amount: 90000, distance: 500, per: 'km', value: 18, unit: null },
			],
			wall_side: { amount: 100000, distance: 500, per: 'km', value: 20 },
		})

		const tiles = tilesOf(hybrid, answer, null, 'en')

		expect(tile(tiles, 'Petrol consumption')?.figure).toBe('6.0 l/100 km')
		expect(tile(tiles, 'Electric consumption')?.figure).toBe('18.0 kWh/100 km')
		expect(tile(tiles, 'Electric, at the charger')).toMatchObject({
			figure: '≈ 20.0 kWh/100 km',
			notes: ['Approximate: counted at the charger, so charging losses are included'],
		})
	})

	it('compares the wall-side figure with the period before', () => {
		const ev = { ...CAR, energy_types: ['electric'] }
		const before = kpis({ wall_side: { amount: 110000, distance: 500, per: 'km', value: 22 } })

		const tiles = tilesOf(ev, kpis({ wall_side: { amount: 100000, distance: 500, per: 'km', value: 20 } }), before, 'en')

		expect(tile(tiles, 'Electric, at the charger')?.change).toBe('−2.0 kWh/100 km vs. the period before')
	})

	it('shows the wall-side figure only on a vehicle that charges', () => {
		const tiles = tilesOf(CAR, kpis({ wall_side: { amount: 1000, distance: 10, per: 'km', value: 10 } }), null, 'en')

		expect(tile(tiles, 'Electric, at the charger')).toBeUndefined()
	})

	it('states an hour vehicle per hour', () => {
		const tractor = { ...CAR, odo_value: 1200, odo_unit: 'h' }
		const answer = kpis({ consumption: [{ ...DIESEL, per: 'h', value: 4.5, unit: null }], cost: cost({ per: 'h', value: 1500, energy_value: 900 }) })

		const tiles = tilesOf(tractor, answer, null, 'en')

		expect(tiles.map((one) => one.figure)).toEqual(['1,200 h', '4.5 l/h', '€15.00/h', '€9.00/h'])
	})

	it('states the period total when no Reading gives a distance', () => {
		const answer = kpis({ cost: cost({ distance: null, value: null, energy_value: null, total: 45000, energy: 5000 }) })
		const before = kpis({ cost: cost({ distance: null, value: null, energy_value: null, total: 40000, energy: 5000 }) })

		const tiles = tilesOf(CAR, answer, before, 'en')

		expect(tile(tiles, 'Cost in the period')).toMatchObject({ figure: '€450.00', change: '+€50.00 vs. the period before' })
		expect(tile(tiles, 'Energy cost in the period')?.figure).toBe('€50.00')
		expect(tile(tiles, 'Cost')).toBeUndefined()
	})

	it('compares no cost against a period before that recorded none', () => {
		const empty = { total: null, energy: null, value: null, energy_value: null, tco: null }

		const tiles = tilesOf(CAR, kpis(), kpis({ cost: cost(empty) }), 'en')
		const alone = tilesOf(CAR, kpis({ cost: cost(empty) }), null, 'en')

		expect(tile(tiles, 'Cost')).toMatchObject({ figure: '€20.00/100 km', change: null })
		expect(tile(tiles, 'Energy cost')?.change).toBeNull()
		expect(tile(alone, 'Cost')?.figure).toBe('€0.00/100 km')
	})

	it('compares a period that recorded no cost against nothing', () => {
		const empty = { total: null, energy: null, value: null, energy_value: null, tco: null }

		const tiles = tilesOf(CAR, kpis({ cost: cost(empty) }), kpis(), 'en')

		expect(tile(tiles, 'Cost')).toMatchObject({ figure: '€0.00/100 km', change: null })
		expect(tile(tiles, 'Energy cost')?.change).toBeNull()
	})

	it('says "no currency" instead of any cost on a vehicle without one', () => {
		const answer = kpis({ cost: cost({ currency: null, total: null, energy: null, value: null, energy_value: null }) })

		const tiles = tilesOf({ ...CAR, currency: null }, answer, null, 'en')

		expect(tile(tiles, 'Cost')?.figure).toBe('No currency')
		expect(tile(tiles, 'Energy cost')).toBeUndefined()
		expect(tile(tiles, 'Total cost of ownership')).toBeUndefined()
	})

	it('says what a cost figure leaves out', () => {
		const tiles = tilesOf(CAR, kpis({ cost: cost({ net: true, incomplete: true, unstated: true }) }), null, 'en')

		expect(tile(tiles, 'Cost')?.notes).toEqual([
			'Net of VAT',
			'Incomplete: a fill-up in the period has no price',
			'Entries without a VAT rate count gross',
		])
		expect(tile(tiles, 'Energy cost')?.notes).toEqual([
			'Net of VAT',
			'Incomplete: a fill-up in the period has no price',
			'Entries without a VAT rate count gross',
		])
	})

	it('shows the TCO only when there is one', () => {
		expect(tile(tilesOf(CAR, kpis(), null, 'en'), 'Total cost of ownership')).toBeUndefined()

		const tiles = tilesOf(CAR, kpis({ cost: cost({ tco: 3500 }) }), kpis({ cost: cost({ tco: 3000 }) }), 'en')

		expect(tile(tiles, 'Total cost of ownership')).toMatchObject({ figure: '€35.00/100 km', change: '+€5.00/100 km vs. the period before' })
	})

	it('states engine hours in the period on a two-counter vehicle, and what they mean for consumption', () => {
		const truck = { ...CAR, second_unit: 'h' }

		const tiles = tilesOf(truck, kpis({ consumption: [DIESEL], hours: 120 }), kpis({ hours: 100 }), 'en')

		expect(tile(tiles, 'Engine hours in the period')).toMatchObject({
			figure: '120 h',
			change: '+20 h vs. the period before',
			notes: ['Consumption includes fuel used while working'],
		})
		// Still measured against kilometres (docs/architecture.md); per hour is a tile of its own.
		expect(tile(tiles, 'Diesel consumption')?.figure).toBe('6.1 l/100 km')
	})

	it('states each energy per engine hour right after its per-100 km tile, compared per hour', () => {
		const truck = { ...CAR, second_unit: 'h', energy_types: ['diesel', 'electric'] }
		const ELECTRIC = { energy: 'electric', amount: 20000, distance: 100, per: 'km', value: 20, unit: null }
		const now = kpis({
			consumption: [DIESEL, ELECTRIC],
			consumption_per_hour: [{ energy: 'diesel', amount: 61000, distance: 10, per: 'h', value: 6.1, unit: null }],
		})
		const before = kpis({
			consumption: [{ ...DIESEL, value: 4.5 }],
			consumption_per_hour: [{ energy: 'diesel', amount: 45000, distance: 10, per: 'h', value: 4.5, unit: null }],
		})

		const tiles = periodTiles(truck, now, before, 'en')

		expect(tiles.map((one) => one.label).slice(0, 3)).toEqual(['Diesel consumption', 'Diesel consumption per engine hour', 'Electric consumption'])
		expect(tile(tiles, 'Diesel consumption per engine hour')).toMatchObject({
			figure: '6.1 l/h',
			change: '+1.6 l/h vs. the period before',
			notes: ['Includes fuel used while driving'],
		})
	})

	it('states each cost per engine hour right after its per-100 km tile, compared per hour', () => {
		const truck = { ...CAR, second_unit: 'h' }
		const now = kpis({ cost: cost({ hours: 10, value_per_hour: 3000, energy_value_per_hour: 1800, tco: 3500, net: true }) })
		const before = kpis({ cost: cost({ hours: 8, value_per_hour: 2500, energy_value_per_hour: null }) })

		const tiles = periodTiles(truck, now, before, 'en')

		expect(tiles.map((one) => [one.label, one.figure])).toEqual([
			['Cost', '€20.00/100 km'],
			['Cost per engine hour', '€30.00/h'],
			['Energy cost', '€12.00/100 km'],
			['Energy cost per engine hour', '€18.00/h'],
			['Total cost of ownership', '€35.00/100 km'],
		])
		expect(tile(tiles, 'Cost per engine hour')).toMatchObject({ change: '+€5.00/h vs. the period before', notes: ['Net of VAT'] })
		expect(tile(tiles, 'Energy cost per engine hour')?.change).toBeNull()
	})

	it('states a cost per engine hour beside the period total when no Reading gives a distance', () => {
		const truck = { ...CAR, second_unit: 'h' }

		const tiles = periodTiles(truck, kpis({ cost: cost({ distance: null, value: null, energy_value: null, hours: 10, value_per_hour: 3000, energy_value_per_hour: 1800 }) }), null, 'en')

		expect(tiles.map((one) => one.label)).toEqual(['Cost in the period', 'Cost per engine hour', 'Energy cost in the period', 'Energy cost per engine hour'])
	})

	it('states a period that ran engine hours but recorded no cost as zero per hour, as per 100 km', () => {
		const truck = { ...CAR, second_unit: 'h' }
		const empty = cost({ total: null, energy: null, value: null, energy_value: null, hours: 10 })

		const tiles = periodTiles(truck, kpis({ cost: empty }), kpis({ cost: cost({ hours: null }) }), 'en')

		expect(tile(tiles, 'Cost per engine hour')).toMatchObject({ figure: '€0.00/h', change: null })
		expect(tile(tiles, 'Cost')?.figure).toBe('€0.00/100 km')
	})

	it('states no cost per engine hour without engine hours, or on a vehicle that counts none', () => {
		const stale = kpis({ cost: cost({ hours: 10, value_per_hour: 3000, energy_value_per_hour: 1800 }) })

		expect(periodTiles({ ...CAR, second_unit: 'h' }, kpis(), null, 'en').map((one) => one.label)).toEqual(['Cost', 'Energy cost'])
		expect(periodTiles(CAR, stale, null, 'en').map((one) => one.label)).toEqual(['Cost', 'Energy cost'])
	})

	it('states no per-hour consumption on a vehicle that counts no engine hours, whatever an older answer says', () => {
		const stale = kpis({ consumption: [DIESEL], consumption_per_hour: [{ energy: 'diesel', amount: 61000, distance: 10, per: 'h', value: 6.1, unit: null }] })

		const tiles = periodTiles(CAR, stale, null, 'en')

		expect(tiles.map((one) => one.label)).not.toContain('Diesel consumption per engine hour')
	})

	it('says an energy never measured needs two full fill-ups, in place of its consumption', () => {
		const tiles = periodTiles(CAR, kpis({ measured: [] }), null, 'en')

		expect(tiles.map((one) => [one.label, one.figure])).toEqual([
			['Diesel consumption', 'Needs two full fill-ups'],
			['Cost', '€20.00/100 km'],
			['Energy cost', '€12.00/100 km'],
		])
		expect(tile(tiles, 'Diesel consumption')).toMatchObject({ change: null, notes: [] })
	})

	it('keeps a period quiet that closed no segment of an energy measured before', () => {
		const tiles = periodTiles(CAR, kpis({ measured: ['diesel'] }), null, 'en')

		expect(tile(tiles, 'Diesel consumption')).toBeUndefined()
	})

	it('hints only for the energy of a hybrid that was never measured', () => {
		const hybrid = { ...CAR, energy_types: ['petrol', 'diesel'] }
		const PETROL = { energy: 'petrol', amount: 30000, distance: 500, per: 'km', value: 6 }

		const tiles = periodTiles(hybrid, kpis({ consumption: [PETROL], measured: ['petrol'] }), null, 'en')

		expect(tiles.map((one) => [one.label, one.figure]).slice(0, 2)).toEqual([
			['Petrol consumption', '6.0 l/100 km'],
			['Diesel consumption', 'Needs two full fill-ups'],
		])
	})

	it('asks for engine hours on full fill-ups where an energy was measured per 100 km but never per hour', () => {
		const truck = { ...CAR, second_unit: 'h' }

		const tiles = periodTiles(truck, kpis({ consumption: [DIESEL], consumption_per_hour: [], measured_per_hour: [] }), null, 'en')

		expect(tiles.map((one) => [one.label, one.figure]).slice(0, 2)).toEqual([
			['Diesel consumption', '6.1 l/100 km'],
			['Diesel consumption per engine hour', 'Enter engine hours on full fill-ups'],
		])
	})

	it('asks for nothing per hour while the energy was never measured at all, or was per hour before', () => {
		const truck = { ...CAR, second_unit: 'h' }

		const never = periodTiles(truck, kpis({ consumption_per_hour: [], measured: [], measured_per_hour: [] }), null, 'en')
		const quiet = periodTiles(truck, kpis({ consumption: [DIESEL], consumption_per_hour: [], measured_per_hour: ['diesel'] }), null, 'en')

		expect(tile(never, 'Diesel consumption')?.figure).toBe('Needs two full fill-ups')
		expect(tile(never, 'Diesel consumption per engine hour')).toBeUndefined()
		expect(tile(quiet, 'Diesel consumption per engine hour')).toBeUndefined()
	})

	it('keeps a period quiet that closed no kilometre segment, engine hours or not', () => {
		const truck = { ...CAR, second_unit: 'h' }

		const tiles = periodTiles(truck, kpis({ consumption_per_hour: [], measured_per_hour: [] }), null, 'en')

		expect(tiles.map((one) => one.label)).toEqual(['Cost', 'Energy cost'])
	})

	it('asks for no full fill-ups where an energy is measured per engine hour alone', () => {
		const truck = { ...CAR, second_unit: 'h' }
		const answer = kpis({ consumption_per_hour: [{ energy: 'diesel', amount: 61000, distance: 10, per: 'h', value: 6.1, unit: null }], measured: [], measured_per_hour: ['diesel'] })

		const tiles = periodTiles(truck, answer, null, 'en')

		expect(tiles.map((one) => one.label).slice(0, 2)).toEqual(['Diesel consumption per engine hour', 'Cost'])
	})

	it('leaves the electric chain unhinted, as the charger gives the figure in any period with a charge', () => {
		const ev = { ...CAR, energy_types: ['electric'] }

		const charged = periodTiles(ev, kpis({ measured: [], wall_side: { amount: 100000, distance: 500, per: 'km', value: 20 } }), null, 'en')
		const uncharged = periodTiles(ev, kpis({ measured: [] }), null, 'en')

		expect(tile(charged, 'Electric consumption')).toBeUndefined()
		expect(tile(uncharged, 'Electric consumption')).toBeUndefined()
	})

	it('marks a hint, so it is not read as a figure', () => {
		const tiles = periodTiles(CAR, kpis({ measured: [] }), null, 'en')

		expect(tile(tiles, 'Diesel consumption')?.hint).toBe(true)
		expect(tile(tiles, 'Cost')?.hint).toBeUndefined()
	})

	it('asks for no engine hours on a vehicle that counts none, whatever an older answer says', () => {
		const tiles = periodTiles(CAR, kpis({ consumption: [DIESEL], consumption_per_hour: [], measured_per_hour: [] }), null, 'en')

		expect(tile(tiles, 'Diesel consumption per engine hour')).toBeUndefined()
	})

	it('leaves engine hours out when the second counter did not move', () => {
		expect(tile(tilesOf({ ...CAR, second_unit: 'h' }, kpis(), null, 'en'), 'Engine hours in the period')).toBeUndefined()
	})

	it('states the odometer alone until the period is read', () => {
		expect(tilesOf(CAR, null, null, 'en').map((one) => one.label)).toEqual(['Odometer'])
	})

	it('still says the counter was never read', () => {
		expect(tile(tilesOf({ ...CAR, odo_value: null }, kpis(), null, 'en'), 'Odometer')?.figure).toBe('Never read')
	})
})
