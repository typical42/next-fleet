/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { changeUnits, ConflictError, getPreferences, getVehicle, previewUnits, RefusedError } from '../services/api.js'
import { useVehiclesStore } from '../store/index.js'
import { usePreferencesStore } from '../store/preferences.js'
import UnitSheet from './UnitSheet.vue'

vi.mock('../services/api.js', async (original) => ({
	...await original(),
	changeUnits: vi.fn(),
	getPreferences: vi.fn(),
	getVehicle: vi.fn(),
	previewUnits: vi.fn(),
}))

/** A car in kilometres and litres. */
const CAR = {
	uuid: 'v-1',
	updated_at: 1700000000,
	plate: 'NF-UN 100',
	odo_unit: 'km',
	volume_unit: 'l',
	gas_unit: 'kg',
	currency: 'EUR',
	energy_types: ['petrol'],
	logbook_mode: false,
	may: ['view', 'log', 'edit', 'delete', 'own'],
}

/** What the server answers for a counter converted to miles. */
const PREVIEW = {
	units: { odo_unit: { from: 'km', to: 'mi', convert: true } },
	reading: { before: 1300, after: 808 },
	fill_up: null,
	tank_ml: null,
	values: 14,
	unfit: [{ uuid: 't-1', started_at: 1700000000, started_at_off: 60, distance: 1, counted: 0 }],
}

/**
 * The sheet over a vehicle the store holds, with the owner's defaults in miles and litres.
 *
 * @param {any} [vehicle] - the vehicle
 * @param {object} [props] - the other props, by default as the hint opens it
 * @return {Promise<import('@vue/test-utils').VueWrapper>} the mounted sheet
 */
async function sheet(vehicle = CAR, props = { fromHint: true }) {
	useVehiclesStore().upsert(vehicle)
	// Only the counter differs from the car.
	vi.mocked(getPreferences).mockResolvedValue(/** @type {any} */ ({
		preferences: { odo_unit: 'mi', volume_unit: 'l', gas_unit: 'kg', consumption_unit: 'mpg_us', dismissed_hints: [], dismissed_logbook_hints: [] },
		jurisdictions: [],
	}))
	await usePreferencesStore().load()

	return shallowMount(UnitSheet, {
		props: { vehicle, ...props },
		global: {
			renderStubDefaultSlot: true,
			stubs: { NcDialog: { template: '<div class="dialog"><slot /><slot name="actions" /></div>' } },
		},
	})
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted sheet
 * @param {string} text - what the button says
 * @return {any} the button, or undefined
 */
function button(wrapper, text) {
	return wrapper.findAllComponents(NcButton).find((one) => one.text() === text)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted sheet
 * @param {string} text - what the answer says
 * @return {any} the radio button, or undefined
 */
function answer(wrapper, text) {
	return wrapper.findAllComponents(NcCheckboxRadioSwitch).find((one) => one.text() === text)
}

beforeEach(() => {
	setActivePinia(createPinia())
	vi.resetAllMocks()
})

describe('the unit sheet', () => {
	it('starts each unit at the owner\'s and asks what the numbers are', async () => {
		const wrapper = await sheet()

		const counter = /** @type {any} */ (wrapper.findAllComponents(NcSelect).find((one) => /** @type {any} */ (one).props('inputLabel') === 'Counter unit'))
		expect(counter?.props('modelValue')?.id).toBe('mi')
		expect(answer(wrapper, 'The numbers are already miles')).toBeDefined()
		expect(answer(wrapper, 'The numbers are kilometres: convert them')).toBeDefined()
		// A unit left as it is asks nothing.
		expect(answer(wrapper, 'The numbers are already litres')).toBeUndefined()
	})

	it('starts each unit at the vehicle\'s when opened from the vehicle sheet', async () => {
		const wrapper = await sheet(CAR, {})

		const counter = /** @type {any} */ (wrapper.findAllComponents(NcSelect).find((one) => /** @type {any} */ (one).props('inputLabel') === 'Counter unit'))
		expect(counter?.props('modelValue')?.id).toBe('km')
		expect(answer(wrapper, 'The numbers are already miles')).toBeUndefined()
		expect(button(wrapper, 'Preview').props('disabled')).toBe(true)
	})

	it('shows the preview only once every changed unit is answered', async () => {
		const wrapper = await sheet()
		expect(button(wrapper, 'Preview').props('disabled')).toBe(true)

		await answer(wrapper, 'The numbers are kilometres: convert them').vm.$emit('update:modelValue', 'convert')

		expect(button(wrapper, 'Preview').props('disabled')).toBe(false)
	})

	it('previews what converts, and lists a trip that no longer fits its readings', async () => {
		vi.mocked(previewUnits).mockResolvedValue(PREVIEW)
		const wrapper = await sheet()
		await answer(wrapper, 'The numbers are kilometres: convert them').vm.$emit('update:modelValue', 'convert')

		await button(wrapper, 'Preview').vm.$emit('click')
		await flushPromises()

		expect(previewUnits).toHaveBeenCalledWith('v-1', { odo_unit: 'mi', convert: ['odo_unit'] })
		expect(wrapper.text()).toContain('Kilometres → miles: converted')
		expect(wrapper.text()).toContain('Values that change: 14')
		expect(wrapper.text()).toMatch(/1,300 km.*808 mi/)
		expect(wrapper.text()).toContain('no longer fits')
	})

	it('counts the values that change in the reader\'s format', async () => {
		vi.mocked(previewUnits).mockResolvedValue({ ...PREVIEW, values: 2347 })
		const wrapper = await sheet()
		await answer(wrapper, 'The numbers are kilometres: convert them').vm.$emit('update:modelValue', 'convert')

		await button(wrapper, 'Preview').vm.$emit('click')
		await flushPromises()

		expect(wrapper.text()).toContain('Values that change: 2,347')
	})

	/** A greyed choice with no reason reads as a fault. */
	it('says why gas in cubic metres cannot be converted', async () => {
		const cng = { ...CAR, energy_types: ['cng'] }
		const wrapper = await sheet(cng, {})
		expect(wrapper.text()).not.toContain('no fixed mass')

		const gas = /** @type {any} */ (wrapper.findAllComponents(NcSelect).find((one) => /** @type {any} */ (one).props('inputLabel') === 'Gas unit'))
		await gas.vm.$emit('update:modelValue', { id: 'm3', label: 'Cubic metres' })

		expect(answer(wrapper, 'The numbers are kilograms: convert them').props('disabled')).toBe(true)
		expect(wrapper.text()).toContain('A cubic metre of gas has no fixed mass, so these numbers cannot be converted.')
	})

	it('changes the units and hands the undo to the toast', async () => {
		vi.mocked(previewUnits).mockResolvedValue(PREVIEW)
		vi.mocked(changeUnits).mockResolvedValue({ vehicle: { ...CAR, odo_unit: 'mi', updated_at: 1700000100 }, change: 41 })
		const wrapper = await sheet()
		await answer(wrapper, 'The numbers are kilometres: convert them').vm.$emit('update:modelValue', 'convert')
		await button(wrapper, 'Preview').vm.$emit('click')
		await flushPromises()

		await button(wrapper, 'Change units').vm.$emit('click')
		await flushPromises()

		expect(changeUnits).toHaveBeenCalledWith(expect.objectContaining({ uuid: 'v-1', updated_at: 1700000000 }), { odo_unit: 'mi', convert: ['odo_unit'] })
		expect(useVehiclesStore().offer).toEqual({ kind: 'units', vehicle: 'v-1', change: 41 })
		expect(wrapper.emitted('changed')).toHaveLength(1)
	})

	/** A written logbook keeps its numbers (docs/architecture.md#the-unit-change). */
	it('offers only the relabel under Logbook Mode', async () => {
		const wrapper = await sheet({ ...CAR, logbook_mode: true })

		expect(answer(wrapper, 'The numbers are kilometres: convert them').props('disabled')).toBe(true)
		expect(answer(wrapper, 'The numbers are already miles').props('disabled')).toBe(false)
		expect(wrapper.text()).not.toContain('no fixed mass')
	})

	it('says why the server kept the numbers', async () => {
		vi.mocked(previewUnits).mockRejectedValue(new RefusedError('kept', 'logbook_kept'))
		const wrapper = await sheet()
		await answer(wrapper, 'The numbers are kilometres: convert them').vm.$emit('update:modelValue', 'convert')

		await button(wrapper, 'Preview').vm.$emit('click')
		await flushPromises()

		const notes = wrapper.findAllComponents(NcNoteCard).map((one) => one.props('text'))
		expect(notes).toContain('Trips of this vehicle are in a logbook, which keeps its numbers. Choose "The numbers are already …" instead.')
	})

	/** Opened again, the sheet reads the store, which the refusal brought up to date. */
	it('asks to open it again when the vehicle changed since, and holds the vehicle as it is now', async () => {
		vi.mocked(previewUnits).mockResolvedValue(PREVIEW)
		vi.mocked(changeUnits).mockRejectedValue(new ConflictError('moved'))
		vi.mocked(getVehicle).mockResolvedValue({ ...CAR, updated_at: 1700000500 })
		const wrapper = await sheet()
		await answer(wrapper, 'The numbers are kilometres: convert them').vm.$emit('update:modelValue', 'convert')
		await button(wrapper, 'Preview').vm.$emit('click')
		await flushPromises()

		await button(wrapper, 'Change units').vm.$emit('click')
		await flushPromises()

		const notes = wrapper.findAllComponents(NcNoteCard).map((one) => one.props('text'))
		expect(notes).toContain('Somebody wrote to this vehicle since the preview. Close this window and open it again.')
		expect(wrapper.emitted('changed')).toBeUndefined()
		expect(useVehiclesStore().byUuid.get('v-1')?.updated_at).toBe(1700000500)
		// The preview no longer stands, so it is not offered again.
		expect(button(wrapper, 'Change units').props('disabled')).toBe(true)
		// Back keeps saying why nothing is offered.
		await button(wrapper, 'Back').vm.$emit('click')
		expect(button(wrapper, 'Preview').props('disabled')).toBe(true)
		expect(wrapper.findAllComponents(NcNoteCard).map((one) => one.props('text')))
			.toContain('Somebody wrote to this vehicle since the preview. Close this window and open it again.')
	})
})
