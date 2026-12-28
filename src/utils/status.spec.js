/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import CASES from '../../tests/Fixture/affected-bookings.json'
import { affects, outageWords, statedMoment, statusWords } from './status.js'

/** Local noon on 4 March 2031, so the reader's day is the 4th in any zone. */
const TODAY = new Date(2031, 2, 4, 12, 0)

/**
 * @param {object|null} status - the vehicle's `status`
 * @param {string} [lifecycle] - its lifecycle
 * @return {any} a vehicle as listed
 */
function vehicle(status, lifecycle = 'active') {
	return { uuid: 'v-1', lifecycle, status }
}

const WORKSHOP = { outage: 'o-1', value: 'workshop', started_at: 1930000000, started_at_off: 60, expected_back: null, workshop: null, note: null, updated_at: 1930000000 }

beforeEach(() => {
	vi.useFakeTimers({ toFake: ['Date'] })
	vi.setSystemTime(TODAY)
})

afterEach(() => {
	vi.useRealTimers()
})

describe('the status in words', () => {
	it('says a vehicle without an outage is ready', () => {
		expect(statusWords(vehicle(null))).toEqual({ words: 'Ready', tone: 'ready' })
	})

	it('says a vehicle in the workshop in amber, with the day where one is known', () => {
		expect(statusWords(vehicle(WORKSHOP))).toEqual({ words: 'In the workshop', tone: 'amber' })
		expect(statusWords(vehicle({ ...WORKSHOP, expected_back: '2031-03-06' })))
			.toEqual({ words: 'In the workshop, expected back on Mar 6, 2031', tone: 'amber' })
	})

	it('says a defective vehicle in red', () => {
		expect(statusWords(vehicle({ ...WORKSHOP, value: 'defective' }))).toEqual({ words: 'Defective', tone: 'red' })
	})

	/** On the day itself it may still come. */
	it('is overdue from the day after the one it was expected back on', () => {
		expect(statusWords(vehicle({ ...WORKSHOP, expected_back: '2031-03-04' }))?.tone).toBe('amber')
		expect(statusWords(vehicle({ ...WORKSHOP, expected_back: '2031-03-03' })))
			.toEqual({ words: 'In the workshop, overdue: expected back on Mar 3, 2031', tone: 'red' })
	})

	it('says nothing of a vehicle disposed of', () => {
		expect(statusWords(vehicle(WORKSHOP, 'disposed'))).toBeNull()
	})
})

describe('an outage named in a refusal', () => {
	it('says what it was and from when to when', () => {
		const over = /** @type {any} */ ({ status: 'workshop', started_at: 1930000000, started_at_off: 0, ended_at: 1930003600, ended_at_off: 0 })

		expect(outageWords(over)).toMatch(/^In the workshop, Feb 27, 2031, 11:06\sPM – Feb 28, 2031, 12:06\sAM$/)
		expect(outageWords({ ...over, status: 'defective', ended_at: null, ended_at_off: null })).toMatch(/^Defective since Feb 27, 2031, 11:06\sPM$/)
	})
})

describe('a moment picked near the start of a status', () => {
	/** 11:00 by the reader's clock; the status began within that minute, stated one hour west. */
	const ELEVEN = new Date(2025, 2, 4, 11, 0)
	const BEGAN = { at: ELEVEN.getTime() / 1000 + 30, off: -ELEVEN.getTimezoneOffset() - 60 }

	it('is the start when it is the same minute, whatever clock each was stated by', () => {
		expect(statedMoment(ELEVEN, null, BEGAN).at).toBe(BEGAN.at)
	})

	it('stays the earlier one picked, though the start\'s own clock showed that time', () => {
		const ten = new Date(2025, 2, 4, 10, 0)

		expect(statedMoment(ten, null, BEGAN).at).toBe(ten.getTime() / 1000)
	})
})

describe('whether a status affects a booking', () => {
	it.each(CASES)('$case: $affected', ({ status, expected_back: day, today, starts, affected }) => {
		vi.setSystemTime(new Date(`${today}T12:00:00`))
		const [, sign, hours, minutes] = /([+-])(\d\d):(\d\d)$/.exec(starts) ?? []
		const start = { at: Date.parse(starts) / 1000, off: Number(`${sign}1`) * (Number(hours) * 60 + Number(minutes)) }

		expect(affects(status === null ? null : /** @type {any} */ ({ ...WORKSHOP, value: status, expected_back: day }), start)).toBe(affected)
	})

	/** A start not filled in yet can be on no day, but no day helps a vehicle nobody expects back. */
	it('needs no start where every booking is affected', () => {
		expect(affects(/** @type {any} */ (WORKSHOP), null)).toBe(true)
		expect(affects(/** @type {any} */ ({ ...WORKSHOP, expected_back: '2031-03-06' }), null)).toBe(false)
	})
})
