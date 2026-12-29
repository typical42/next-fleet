/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'

import StatusWarning from './StatusWarning.vue'

const STATUS = { outage: 'o-1', value: 'workshop', started_at: 1930000000, started_at_off: 60, expected_back: '2131-03-06', workshop: null, note: null, updated_at: 1930000000 }

/**
 * @param {object|null} status - the vehicle's `status`
 * @param {boolean} [shown] - whether the sheet warns
 * @return {import('@vue/test-utils').VueWrapper} the warning
 */
function warning(status, shown = true) {
	return mount(StatusWarning, {
		props: { vehicle: /** @type {any} */ ({ uuid: 'v-1', lifecycle: 'active', status }), shown, advice: 'You can go on all the same.' },
	})
}

describe('the warning about a vehicle out of use', () => {
	it('names the status, the day and the note, and what the sheet says about them', () => {
		const text = warning({ ...STATUS, note: 'Brakes grind' }).text()

		expect(text).toContain('In the workshop, expected back on Mar 6, 2131')
		expect(text).toContain('You can go on all the same.')
		expect(text).toContain('Note: Brakes grind')
	})

	it('leaves the note out where there is none', () => {
		const text = warning({ ...STATUS, value: 'defective', expected_back: null }).text()

		expect(text).toContain('Defective')
		expect(text).not.toContain('Note')
	})

	/** The region stands before the warning does, or a screen reader would not say it when it comes. */
	it('keeps an empty live region while it does not warn', () => {
		expect(warning(STATUS, false).get('[role="status"]').text()).toBe('')
	})
})
