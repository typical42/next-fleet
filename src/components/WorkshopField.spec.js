/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import NcTextField from '@nextcloud/vue/components/NcTextField'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { listOutages, maintenancePrefill, OfflineError } from '../services/api.js'
import WorkshopField from './WorkshopField.vue'

vi.mock('../services/api.js', async (original) => ({
	...await original(),
	listOutages: vi.fn(),
	maintenancePrefill: vi.fn(),
}))

/** @return {Promise<import('@vue/test-utils').VueWrapper>} the field, its suggestions read */
async function field() {
	const wrapper = shallowMount(WorkshopField, { props: { modelValue: '', vehicle: 'v-1' } })
	await flushPromises()

	return wrapper
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the field
 * @return {(string|undefined)[]} what it suggests
 */
function suggested(wrapper) {
	return wrapper.findAll('option').map((one) => one.attributes('value'))
}

beforeEach(() => {
	vi.resetAllMocks()
	vi.mocked(listOutages).mockResolvedValue(/** @type {any} */ ([{ workshop: 'Schulze' }, { workshop: null }, { workshop: 'Müller' }, { workshop: 'Schulze' }]))
	vi.mocked(maintenancePrefill).mockResolvedValue({ vat_rate: 1900, vendors: ['ATU', 'Müller'] })
})

describe('the workshop field', () => {
	it('suggests the workshops of past outages, then the vendors, each once and this vehicle\'s only', async () => {
		const wrapper = await field()

		expect(suggested(wrapper)).toEqual(['Schulze', 'Müller', 'ATU'])
		expect(wrapper.getComponent(NcTextField).attributes('list')).toBe(wrapper.get('datalist').attributes('id'))
		expect(listOutages).toHaveBeenCalledWith('v-1')
		expect(maintenancePrefill).toHaveBeenCalledWith('v-1', expect.any(Number), expect.any(Number))
	})

	/** A suggestion is a convenience: without it the name is typed. */
	it('suggests what it could read', async () => {
		vi.mocked(listOutages).mockRejectedValue(new OfflineError('offline'))

		expect(suggested(await field())).toEqual(['ATU', 'Müller'])
	})

	it('hands on what is typed', async () => {
		const wrapper = await field()
		await wrapper.getComponent(NcTextField).vm.$emit('update:modelValue', 'Huber')

		expect(wrapper.emitted('update:modelValue')).toEqual([['Huber']])
	})
})
