/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { ConflictError, deleteOutage, getVehicle, listOutages, OfflineError, restoreOutage, UnansweredError } from '../services/api.js'
import { useVehiclesStore } from '../store/index.js'
import OutageSheet from './OutageSheet.vue'
import VehicleOutages from './VehicleOutages.vue'

vi.mock('../services/api.js', async (original) => ({
	...await original(),
	deleteOutage: vi.fn(),
	getVehicle: vi.fn(),
	listOutages: vi.fn(),
	restoreOutage: vi.fn(),
}))

const VEHICLE = /** @type {any} */ ({ uuid: 'v-1', updated_at: 1700000000, plate: 'B-XY 123', lifecycle: 'active', may: ['view', 'log', 'edit'], status: null })
const PAST = /** @type {any} */ ({ uuid: 'o-1', status: 'workshop', started_at: 1929000000, started_at_off: 0, ended_at: 1929090000, ended_at_off: 0, workshop: 'Müller', note: 'Gearbox', updated_at: 1929090000 })
const OPEN = /** @type {any} */ ({ uuid: 'o-2', status: 'defective', started_at: 1930000000, started_at_off: 0, ended_at: null, ended_at_off: null, workshop: null, note: null, updated_at: 1930000000 })
const OUT = { ...VEHICLE, status: { outage: 'o-2', value: 'defective', updated_at: 1930000000 } }

/**
 * @param {object} [vehicle] - whose history it is
 * @return {Promise<import('@vue/test-utils').VueWrapper>} the section, its list read
 */
async function section(vehicle = VEHICLE) {
	const wrapper = shallowMount(VehicleOutages, { props: { vehicle }, global: { renderStubDefaultSlot: true } })
	await flushPromises()

	return wrapper
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the section
 * @param {string} text - the button's words
 * @param {number} [nth] - which of the rows
 * @return {any} the button, or undefined
 */
function button(wrapper, text, nth = 0) {
	return wrapper.findAllComponents(NcButton).filter((one) => one.text() === text)[nth]
}

beforeEach(() => {
	setActivePinia(createPinia())
	vi.resetAllMocks()
	vi.mocked(listOutages).mockResolvedValue([PAST])
	vi.mocked(getVehicle).mockResolvedValue(VEHICLE)
	vi.mocked(deleteOutage).mockResolvedValue({ ...PAST, updated_at: 1929099999 })
})

describe('the status history', () => {
	it('shows nothing on a vehicle that was never out of use', async () => {
		vi.mocked(listOutages).mockResolvedValue([])

		expect((await section()).find('section').exists()).toBe(false)
	})

	it('says each status, from when to when, at which workshop and why', async () => {
		const text = (await section()).get('li').text()

		expect(text).toMatch(/In the workshop, Feb 16, 2031, .+ – Feb 17, 2031/)
		expect(text).toContain('Workshop: Müller')
		expect(text).toContain('Gearbox')
	})

	it('is folded while the vehicle is ready, open while it is not, and folded again when long', async () => {
		expect((await section()).get('details').attributes('open')).toBeUndefined()

		vi.mocked(listOutages).mockResolvedValue([OPEN, PAST])
		expect((await section(OUT)).get('details').attributes('open')).toBeDefined()

		vi.mocked(listOutages).mockResolvedValue([OPEN, ...Array.from({ length: 5 }, (_, n) => ({ ...PAST, uuid: `p-${n}` }))])
		const long = await section(OUT)
		expect(long.get('details').attributes('open')).toBeUndefined()
		expect(long.get('summary').text()).toBe('Status history (6)')
	})

	/** Unfolded by the reader, it stays so when the list is read again. */
	it('leaves the fold to the reader once it is shown', async () => {
		vi.mocked(listOutages).mockResolvedValue([OPEN, PAST])
		const wrapper = await section(OUT)
		vi.mocked(listOutages).mockResolvedValue([PAST])
		await wrapper.setProps({ vehicle: VEHICLE })
		await flushPromises()

		expect(listOutages).toHaveBeenCalledTimes(2)
		expect(wrapper.get('details').attributes('open')).toBeDefined()
	})

	it('offers no change to whoever may not edit the vehicle', async () => {
		expect((await section({ ...VEHICLE, may: ['view', 'log'] })).findAllComponents(NcButton)).toHaveLength(0)
	})

	it('changes a past one in its own sheet and reads the list again', async () => {
		const wrapper = await section()
		await button(wrapper, 'Change').vm.$emit('click')
		expect(/** @type {any} */ (wrapper.getComponent(OutageSheet)).props('outage')).toEqual(PAST)

		await wrapper.getComponent(OutageSheet).vm.$emit('saved')
		await flushPromises()

		expect(wrapper.findComponent(OutageSheet).exists()).toBe(false)
		expect(listOutages).toHaveBeenCalledTimes(2)
	})

	/** The open one is the status, which the screen's own sheet changes. */
	it('asks the screen to change the open one', async () => {
		vi.mocked(listOutages).mockResolvedValue([OPEN, PAST])
		const wrapper = await section(OUT)

		await button(wrapper, 'Change').vm.$emit('click')

		expect(wrapper.emitted('restate')).toHaveLength(1)
		expect(wrapper.findComponent(OutageSheet).exists()).toBe(false)
	})

	it('deletes one, holds the way back, and shows it again once undone', async () => {
		const wrapper = await section()
		vi.mocked(listOutages).mockResolvedValue([])

		await button(wrapper, 'Delete').vm.$emit('click')
		await flushPromises()
		expect(deleteOutage).toHaveBeenCalledWith('v-1', PAST)
		expect(wrapper.find('section').exists()).toBe(false)
		expect(wrapper.emitted('emptied')).toHaveLength(1)

		vi.mocked(listOutages).mockResolvedValue([PAST])
		await useVehiclesStore().undo()
		await flushPromises()
		expect(restoreOutage).toHaveBeenCalledWith('v-1', expect.objectContaining({ uuid: 'o-1', updated_at: 1929099999 }))
		expect(wrapper.findAll('li')).toHaveLength(1)
	})

	it('shows the outage as it stands when it was changed elsewhere before the delete', async () => {
		vi.mocked(deleteOutage).mockRejectedValue(new ConflictError('changed'))
		const wrapper = await section()
		vi.mocked(listOutages).mockResolvedValue([{ ...PAST, note: 'Clutch' }])

		await button(wrapper, 'Delete').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('This status was changed somewhere else. It is shown as it now stands.')
		expect(wrapper.get('li').text()).toContain('Clutch')
		// The header shows the open one, which may be the one that changed.
		expect(getVehicle).toHaveBeenCalledWith('v-1')
	})

	it('says why a delete failed and keeps the row', async () => {
		vi.mocked(deleteOutage).mockRejectedValue(new OfflineError('No connection to the server.'))
		const wrapper = await section()

		await button(wrapper, 'Delete').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('The status was not deleted: No connection to the server.')
		expect(wrapper.findAll('li')).toHaveLength(1)
	})

	/** The server took it: the row is gone, and the same delete again answers what the undo needs. */
	it('takes a delete whose answer was lost for done once the row is gone, with its undo', async () => {
		vi.mocked(deleteOutage).mockRejectedValueOnce(new UnansweredError('The server did not answer.'))
		const wrapper = await section()
		vi.mocked(listOutages).mockResolvedValue([])

		await button(wrapper, 'Delete').vm.$emit('click')
		await flushPromises()

		expect(wrapper.find('section').exists()).toBe(false)
		expect(getVehicle).toHaveBeenCalledWith('v-1')
		await useVehiclesStore().undo()
		expect(restoreOutage).toHaveBeenCalledWith('v-1', expect.objectContaining({ uuid: 'o-1', updated_at: 1929099999 }))
	})

	it('claims neither when the list cannot be read after a lost answer', async () => {
		vi.mocked(deleteOutage).mockRejectedValue(new OfflineError('No connection to the server.'))
		const wrapper = await section()
		vi.mocked(listOutages).mockRejectedValue(new OfflineError('No connection to the server.'))

		await button(wrapper, 'Delete').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('The status may be deleted already. Delete it again to be sure: No connection to the server.')
		expect(wrapper.findAll('li')).toHaveLength(1)
	})

	/** Another set or ended the status since the page was loaded, and the header shows the vehicle's. */
	it.each([
		['set', VEHICLE, [OPEN, PAST]],
		['ended', OUT, [PAST]],
		['changed', OUT, [{ ...OPEN, updated_at: 1930000500 }]],
	])('reads the vehicle again when its status was %s elsewhere', async (_, vehicle, list) => {
		vi.mocked(listOutages).mockResolvedValue(/** @type {any} */ (list))

		const wrapper = await section(vehicle)

		expect(getVehicle).toHaveBeenCalledTimes(1)
		expect(wrapper.findAll('li')).toHaveLength(list.length)
	})

	/** A new note under the same status shows in the header, so the list shows it too. */
	it('reads the list again after a change under the same status', async () => {
		vi.mocked(listOutages).mockResolvedValue([OPEN])
		const wrapper = await section(OUT)
		vi.mocked(listOutages).mockResolvedValue([{ ...OPEN, note: 'No brakes', updated_at: 1930000500 }])

		await wrapper.setProps({ vehicle: { ...OUT, status: { ...OUT.status, updated_at: 1930000500 } } })
		await flushPromises()

		expect(wrapper.get('li').text()).toContain('No brakes')
	})

	it('gives the focus to the list when one of several rows went', async () => {
		vi.mocked(listOutages).mockResolvedValue([PAST, { ...PAST, uuid: 'o-0' }])
		const wrapper = shallowMount(VehicleOutages, { props: { vehicle: VEHICLE }, global: { renderStubDefaultSlot: true }, attachTo: document.body })
		await flushPromises()
		vi.mocked(listOutages).mockResolvedValue([PAST])
		const focused = vi.spyOn(/** @type {HTMLElement} */ (wrapper.get('summary').element), 'focus')

		await button(wrapper, 'Delete', 1).vm.$emit('click')
		await flushPromises()

		expect(focused).toHaveBeenCalledTimes(1)
		wrapper.unmount()
	})

	/** On a slow line they may have reached Undo, or another field, before the list is in. */
	it('leaves the focus to whoever moved on meanwhile', async () => {
		const wrapper = shallowMount(VehicleOutages, { props: { vehicle: VEHICLE }, global: { renderStubDefaultSlot: true }, attachTo: document.body })
		await flushPromises()
		const elsewhere = document.body.appendChild(document.createElement('input'))
		vi.mocked(listOutages).mockResolvedValue([])
		elsewhere.focus()

		await button(wrapper, 'Delete').vm.$emit('click')
		await flushPromises()

		expect(wrapper.find('section').exists()).toBe(false)
		expect(wrapper.emitted('emptied')).toBeUndefined()
		elsewhere.remove()
		wrapper.unmount()
	})

	/** The read of the vehicle failed once, so the list reads it, and the change reads the list anew. */
	it('hands the focus on only once the newest list is in', async () => {
		vi.mocked(listOutages).mockResolvedValue([OPEN])
		const store = useVehiclesStore()
		const wrapper = await section(OUT)
		vi.spyOn(store, 'deleteOutage').mockResolvedValue()
		vi.spyOn(store, 'refresh').mockImplementation(async () => {
			await wrapper.setProps({ vehicle: VEHICLE })

			return VEHICLE
		})
		/** @type {(list: any[]) => void} */
		let answer = () => {}
		vi.mocked(listOutages).mockResolvedValueOnce([]).mockReturnValueOnce(new Promise((resolve) => {
			answer = resolve
		}))

		await button(wrapper, 'Delete').vm.$emit('click')
		await flushPromises()
		expect(wrapper.emitted('emptied')).toBeUndefined()

		answer([])
		await flushPromises()
		expect(wrapper.find('section').exists()).toBe(false)
		expect(wrapper.emitted('emptied')).toHaveLength(1)
	})

	it('reads no vehicle while the two agree', async () => {
		vi.mocked(listOutages).mockResolvedValue([OPEN, PAST])

		await section(OUT)

		expect(getVehicle).not.toHaveBeenCalled()
	})

	/** The shell swaps the vehicle under the screen. */
	it('drops an answer for a vehicle the screen has left', async () => {
		/** @type {(list: any[]) => void} */
		let answer = () => {}
		vi.mocked(listOutages).mockReturnValueOnce(new Promise((resolve) => {
			answer = resolve
		}))
		const wrapper = await section()
		vi.mocked(listOutages).mockResolvedValue([])
		await wrapper.setProps({ vehicle: { ...VEHICLE, uuid: 'v-2' } })
		answer([PAST])
		await flushPromises()

		expect(wrapper.find('section').exists()).toBe(false)
	})
})
