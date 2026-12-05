/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { getPreferences, savePreferences } from '../services/api.js'
import { usePreferencesStore } from '../store/preferences.js'
import UnitHint from './UnitHint.vue'

// The store stays real: "Keep" is worth something only if it reaches the preferences.
vi.mock('../services/api.js', async (original) => ({
	...await original(),
	getPreferences: vi.fn(),
	savePreferences: vi.fn(),
}))

/** When the vehicles began to name their units. */
const SINCE = 1764806400

/** A car from before then, in kilometres and litres, owned by a reader who measures in miles. */
const OLD = {
	uuid: 'v-old',
	updated_at: 1700000000,
	created_at: SINCE - 86400,
	plate: 'NF-OL 100',
	odo_unit: 'km',
	volume_unit: 'l',
	gas_unit: 'kg',
	energy_types: ['petrol'],
	may: ['view', 'log', 'edit', 'delete', 'own'],
}

/**
 * @param {string[]} [dismissed] - the vehicles whose unit question is answered
 * @param {number|null} [since] - when the vehicles began to name their units
 * @return {any} the settings envelope the server answers with
 */
function settings(dismissed = [], since = SINCE) {
	return {
		preferences: { odo_unit: 'mi', volume_unit: 'us_gal', gas_unit: 'kg', consumption_unit: 'mpg_us', dismissed_hints: [], dismissed_logbook_hints: [], dismissed_unit_hints: dismissed },
		units_since: since,
		jurisdictions: [],
	}
}

/**
 * @param {any} vehicle - the vehicle whose page it is
 * @param {any} [answer] - what the preferences answer
 * @return {Promise<import('@vue/test-utils').VueWrapper>} the mounted hint
 */
async function hint(vehicle, answer = settings()) {
	vi.mocked(getPreferences).mockResolvedValue(answer)
	await usePreferencesStore().load()

	return shallowMount(UnitHint, { props: { vehicle }, global: { renderStubDefaultSlot: true } })
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted hint
 * @param {string} text - what the button says
 * @return {any} the button, or undefined
 */
function button(wrapper, text) {
	return wrapper.findAllComponents(NcButton).find((one) => one.text() === text)
}

beforeEach(() => {
	setActivePinia(createPinia())
	vi.resetAllMocks()
})

describe('the unit hint', () => {
	it('asks the owner of an old vehicle whose units are not theirs', async () => {
		const wrapper = await hint(OLD)

		expect(wrapper.text()).toContain('This vehicle uses kilometres instead of miles, litres instead of US gallons.')
		expect(button(wrapper, 'Change units')).toBeDefined()
	})

	it('hands "Change units" to the page, which opens the sheet', async () => {
		const wrapper = await hint(OLD)

		await button(wrapper, 'Change units').vm.$emit('click')

		expect(wrapper.emitted('change')).toHaveLength(1)
	})

	it('is gone for good after "Keep"', async () => {
		const wrapper = await hint(OLD)
		vi.mocked(savePreferences).mockResolvedValue(settings(['v-old']))

		await button(wrapper, 'Keep').vm.$emit('click')
		await flushPromises()

		expect(savePreferences).toHaveBeenCalledWith({ dismissed_unit_hints: ['v-old'] })
		expect(wrapper.text()).toBe('')
	})

	it('stays when "Keep" is refused, and says why', async () => {
		const wrapper = await hint(OLD)
		vi.mocked(savePreferences).mockRejectedValue(new Error('No connection'))

		await button(wrapper, 'Keep').vm.$emit('click')
		await flushPromises()

		expect(wrapper.findAllComponents(NcNoteCard).map((one) => one.props('text'))).toContain('No connection')
		expect(button(wrapper, 'Change units')).toBeDefined()
	})

	it.each([
		['a vehicle created with its own units', { ...OLD, created_at: SINCE + 1 }, settings()],
		['a vehicle already in the owner\'s units', { ...OLD, odo_unit: 'mi', volume_unit: 'us_gal' }, settings()],
		['a vehicle somebody else owns', { ...OLD, may: ['view', 'log', 'edit'] }, settings()],
		['a vehicle whose question is answered', OLD, settings(['v-old'])],
		['a server that does not say since when', OLD, settings([], null)],
	])('asks nothing about %s', async (_, vehicle, answer) => {
		const wrapper = await hint(vehicle, answer)

		expect(wrapper.text()).toBe('')
	})
})
