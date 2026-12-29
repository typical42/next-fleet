/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises, shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import CompleteHint from '../components/CompleteHint.vue'
import { listFleetReminders } from '../services/api.js'
import { useVehiclesStore } from '../store/index.js'
import OverviewView from './OverviewView.vue'

vi.mock('../services/api.js', async (original) => ({
	...await original(),
	listFleetReminders: vi.fn(),
}))
vi.mock('@nextcloud/auth', async (original) => ({
	...await original(),
	getCurrentUser: () => ({ uid: 'me' }),
}))

const VEHICLE = { uuid: 'v-1', updated_at: 1700000000, plate: 'B-XY 123', lifecycle: 'active' }
/** 2026-10-02 16:00 UTC: Friday 18:00 at +02:00. */
const FRIDAY_SIX_PM = 1790956800

/**
 * Mounts with a stand-in list item that shows its name in bold and its slots in place.
 *
 * @param {any[]} vehicles - the fleet
 * @return {import('@vue/test-utils').VueWrapper} the mounted overview
 */
function rows(vehicles) {
	return shallowMount(OverviewView, {
		props: { vehicles },
		global: {
			stubs: {
				NcListItem: {
					props: ['name', 'details'],
					template: '<li><b>{{ name }}</b> <slot name="subname" /> {{ details }}</li>',
				},
			},
		},
	})
}

/**
 * A component imported from a .vue file carries no prop types, so what it was handed is read
 * through a helper rather than typed (docs/development.md).
 *
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted overview
 * @return {any} the hint, whether or not it is there
 */
function hint(wrapper) {
	return wrapper.findComponent(CompleteHint)
}

/**
 * Types a key at the page rather than at the screen: the shortcut listens on the window, and
 * where the keystroke was aimed is what decides whether it counts.
 *
 * @param {EventTarget} at - what the keystroke is aimed at
 * @param {string} key - the key pressed
 */
function press(at, key) {
	at.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }))
}

beforeEach(() => {
	setActivePinia(createPinia())
	vi.mocked(listFleetReminders).mockResolvedValue([])
	// Only the clock: timers stay real, so flushPromises() and the hot key keep working.
	vi.useFakeTimers({ toFake: ['Date'] })
})

afterEach(() => {
	vi.useRealTimers()
})

describe('the overview', () => {
	/**
	 * The hint belongs on the overview alone, the screen that lists every vehicle
	 * (docs/ui.md#details-that-decide-whether-it-feels-easy).
	 */
	it('carries the hint over the fleet it lists', () => {
		const wrapper = shallowMount(OverviewView, { props: { vehicles: [VEHICLE] } })

		expect(hint(wrapper).props('vehicles')).toEqual([VEHICLE])
	})

	it('opens a vehicle the hint points at', async () => {
		const wrapper = shallowMount(OverviewView, { props: { vehicles: [VEHICLE] } })

		await hint(wrapper).vm.$emit('select', VEHICLE.uuid)

		expect(wrapper.emitted('select')?.[0]).toEqual([VEHICLE.uuid])
	})

	it('lists the disposed vehicles apart and opens them', async () => {
		vi.mocked(listFleetReminders).mockResolvedValue([])
		const SOLD = { ...VEHICLE, uuid: 'v-2', plate: 'B-OL 1', lifecycle: 'disposed' }
		const wrapper = shallowMount(OverviewView, {
			props: { vehicles: [VEHICLE], disposed: [SOLD] },
			global: { stubs: { NcListItem: { props: ['name'], template: '<li>{{ name }}</li>' } } },
		})
		await flushPromises()

		const sold = wrapper.find('.overview__disposed')
		expect(sold.text()).toBe('B-OL 1')
		expect(wrapper.find('.overview__list').text()).not.toContain('B-OL 1')
		await sold.find('li').trigger('click')
		expect(wrapper.emitted('select')).toEqual([['v-2']])
	})

	/** The overview is the only way back to the sold ones. */
	it('shows the empty state and the disposed vehicles when no other is left', async () => {
		vi.mocked(listFleetReminders).mockResolvedValue([])
		const wrapper = shallowMount(OverviewView, { props: { vehicles: [], disposed: [{ ...VEHICLE, lifecycle: 'disposed' }] } })
		await flushPromises()

		expect(wrapper.find('.overview__disposed').exists()).toBe(true)
		expect(wrapper.find('.overview__list').exists()).toBe(false)
		expect(wrapper.findComponent({ name: 'NcEmptyContent' }).exists()).toBe(true)
	})

	/** The toast offers an undo on every screen, and a maintenance write moves reminders too. */
	it('reads the reminders again after an undo and after a reminder moved', async () => {
		vi.mocked(listFleetReminders).mockClear()
		shallowMount(OverviewView, { props: { vehicles: [VEHICLE] } })
		await flushPromises()
		expect(listFleetReminders).toHaveBeenCalledTimes(1)

		useVehiclesStore().restored++
		await flushPromises()
		expect(listFleetReminders).toHaveBeenCalledTimes(2)

		useVehiclesStore().reminded++
		await flushPromises()
		expect(listFleetReminders).toHaveBeenCalledTimes(3)
	})

	it('drops an answer that comes back after a newer one', async () => {
		/** @type {(value: any) => void} */
		let late = () => {}
		vi.mocked(listFleetReminders)
			.mockReturnValueOnce(new Promise((resolve) => { late = resolve }))
			.mockResolvedValueOnce([])
		const wrapper = rows([VEHICLE])
		useVehiclesStore().restored++
		await flushPromises()

		late([{ uuid: 'r-1', vehicle: 'v-1', template_key: null, title: 'Insurance renewal', mode: 'date', due_date: '2026-09-01', due_odo: null, state: 'overdue', estimate: null }])
		await flushPromises()

		expect(wrapper.find('.overview__list').text()).not.toContain('Insurance renewal')
	})

	/** An empty fleet is taught, not hinted at: there is no vehicle to complete yet. */
	it('asks nothing of a fleet that has no vehicles', () => {
		const wrapper = shallowMount(OverviewView, { props: { vehicles: [] } })

		expect(hint(wrapper).exists()).toBe(false)
	})

	/**
	 * The empty state teaches by its one button
	 * (docs/ui.md#details-that-decide-whether-it-feels-easy).
	 */
	it('asks for the first vehicle from the empty state', async () => {
		const wrapper = shallowMount(OverviewView, {
			props: { vehicles: [] },
			global: { renderStubDefaultSlot: true, stubs: { NcEmptyContent: { template: '<div><slot name="action" /></div>' } } },
		})

		await wrapper.findComponent({ name: 'NcButton' }).vm.$emit('click')

		expect(wrapper.emitted('new')).toHaveLength(1)
	})

	it('opens a vehicle of the fleet it lists', async () => {
		const wrapper = rows([VEHICLE])
		await flushPromises()

		await wrapper.find('.overview__list li').trigger('click')

		expect(wrapper.emitted('select')).toEqual([[VEHICLE.uuid]])
	})

	it('asks for a new vehicle when n is pressed', () => {
		const wrapper = shallowMount(OverviewView, { props: { vehicles: [VEHICLE] } })

		press(document.body, 'n')

		expect(wrapper.emitted('new')?.length).toBe(1)
	})

	/**
	 * A to-do list (docs/ui.md#details-that-decide-whether-it-feels-easy): most urgent first, its
	 * state in a word beside the light.
	 */
	it('lists the fleet most urgent first, each with its light, its state and what comes due next', async () => {
		vi.mocked(listFleetReminders).mockResolvedValue(/** @type {any} */ ([
			{ uuid: 'r-1', vehicle: 'v-1', template_key: 'tyre_swap', title: null, mode: 'date', due_date: '2036-04-15', due_odo: null, state: 'planned', estimate: null },
			{ uuid: 'r-2', vehicle: 'v-2', template_key: null, title: 'Insurance renewal', mode: 'date', due_date: '2026-09-01', due_odo: null, state: 'overdue', estimate: null },
		]))
		const wrapper = rows([VEHICLE, { ...VEHICLE, uuid: 'v-2', plate: 'M-AB 1', odo_value: 148320, odo_unit: 'km' }])
		await flushPromises()

		const listed = wrapper.findAll('.overview__list li')
		expect(listed.map((row) => row.find('b').text())).toEqual(['M-AB 1', 'B-XY 123'])
		expect(listed[0].find('.overview__light--red').text()).toBe('Overdue')
		expect(listed[0].text()).toContain('Insurance renewal')
		expect(listed[0].text()).toContain('Due Sep 1, 2026')
		expect(listed[0].text()).toContain('148,320 km')
		expect(listed[1].find('.overview__light--green').text()).toBe('Planned')
		expect(listed[1].text()).toContain('Tyre swap')
	})

	it('states the counter of a vehicle in miles in miles', async () => {
		const wrapper = rows([{ ...VEHICLE, odo_value: 92013, odo_unit: 'mi' }])
		await flushPromises()

		expect(wrapper.find('.overview__list li').text()).toContain('92,013 mi')
		expect(wrapper.find('.overview__list li').text()).not.toContain('km')
	})

	/**
	 * Granted vehicles sort among the reader's own; the server sets `owned_by`, not the browser.
	 */
	it('names the owner of a vehicle somebody else owns, and nobody on the reader\'s own', async () => {
		vi.mocked(listFleetReminders).mockResolvedValue(/** @type {any} */ ([
			{ uuid: 'r-1', vehicle: 'v-2', template_key: null, title: 'Insurance renewal', mode: 'date', due_date: '2026-09-01', due_odo: null, state: 'overdue', estimate: null },
		]))
		const wrapper = rows([{ ...VEHICLE, owned_by: null }, { ...VEHICLE, uuid: 'v-2', plate: 'M-AB 1', owned_by: 'Anna O\'Brien' }])
		await flushPromises()

		const listed = wrapper.findAll('.overview__list li')
		expect(listed.map((row) => row.find('b').text())).toEqual(['M-AB 1', 'B-XY 123'])
		expect(listed[0].find('.overview__owner').text()).toBe('Owned by Anna O\'Brien')
		expect(listed[1].find('.overview__owner').exists()).toBe(false)
	})

	/** A car that is out says with whom and until when; the reader's own says "you". */
	it('says who has a car that is out, and until when', async () => {
		vi.setSystemTime(new Date('2026-10-02T12:00:00Z'))
		const wrapper = rows([
			{ ...VEHICLE, out_with: { user_id: 'anna', user_name: 'Anna O\'Brien', ends_at: FRIDAY_SIX_PM, ends_at_off: 120 } },
			{ ...VEHICLE, uuid: 'v-2', plate: 'M-AB 1', out_with: { user_id: 'me', user_name: 'Me', ends_at: FRIDAY_SIX_PM, ends_at_off: 120 } },
			{ ...VEHICLE, uuid: 'v-3', plate: 'M-AB 2', out_with: null },
		])
		await flushPromises()

		const holders = wrapper.findAll('.overview__list li').map((row) => row.find('.overview__holder'))
		// The test run's locale is American English.
		expect(holders[0].text()).toBe('With Anna O\'Brien until Fri, 10/02, 06:00 PM')
		expect(holders[1].text()).toBe('With you until Fri, 10/02, 06:00 PM')
		expect(holders[2].exists()).toBe(false)
	})

	/** Beside the holder, which stays: a car out with somebody can break down there. */
	it('says each vehicle\'s status in words and in its colour', async () => {
		vi.setSystemTime(new Date(2031, 2, 4, 12, 0))
		const status = { outage: 'o-1', value: 'workshop', started_at: 1930000000, started_at_off: 0, expected_back: null, workshop: null, note: null, updated_at: 1930000000 }
		const wrapper = rows([
			{ ...VEHICLE, plate: 'A 1', status: null },
			{ ...VEHICLE, uuid: 'v-2', plate: 'B 1', status: { ...status, expected_back: '2031-03-06' } },
			{ ...VEHICLE, uuid: 'v-3', plate: 'C 1', status: { ...status, expected_back: '2031-03-03' } },
			{ ...VEHICLE, uuid: 'v-4', plate: 'D 1', status: { ...status, value: 'defective' }, out_with: { user_id: 'me', user_name: 'Me', ends_at: 1930000000, ends_at_off: 0 } },
		])
		await flushPromises()

		const shown = wrapper.findAll('.overview__status')
		expect(shown.map((one) => one.text())).toEqual([
			'Ready',
			'In the workshop, expected back on Mar 6, 2031',
			'In the workshop, overdue: expected back on Mar 3, 2031',
			'Defective',
		])
		expect(shown.map((one) => one.classes().at(-1))).toEqual(['overview__status--ready', 'overview__status--amber', 'overview__status--red', 'overview__status--red'])
		expect(wrapper.findAll('.overview__list li')[3].find('.overview__holder').exists()).toBe(true)
	})

	/** Not given back by its end: the row says so in words, not by colour alone. */
	it('says a car still out past its end is overdue', async () => {
		vi.setSystemTime(new Date('2026-10-03T08:00:00Z'))
		const wrapper = rows([{ ...VEHICLE, out_with: { user_id: 'anna', user_name: 'Anna O\'Brien', ends_at: FRIDAY_SIX_PM, ends_at_off: 120 } }])
		await flushPromises()

		const holder = wrapper.find('.overview__holder')
		expect(holder.text()).toBe('With Anna O\'Brien, overdue since Fri, 10/02, 06:00 PM')
		expect(holder.classes()).toContain('overview__holder--overdue')
	})

	/**
	 * Status is never colour alone (docs/ui.md#details-that-decide-whether-it-feels-easy), green
	 * included.
	 */
	it('says a vehicle with nothing open has nothing due', async () => {
		const wrapper = rows([VEHICLE])
		await flushPromises()

		expect(wrapper.find('.overview__light--green').text()).toBe('Nothing due')
	})

	/** Reminders are what orders the list, not what makes it: a failed read still lists the fleet. */
	it('lists the fleet when its reminders cannot be read, and says why', async () => {
		vi.mocked(listFleetReminders).mockRejectedValue(new Error('Server error'))
		const wrapper = rows([VEHICLE])
		await flushPromises()

		expect(wrapper.findAll('.overview__list li')).toHaveLength(1)
		expect(wrapper.text()).toContain('The reminders could not be read: Server error')
	})

	/** An empty fleet is where the first vehicle is made, so the shortcut works there too. */
	it('asks for a new vehicle from the empty state as well', () => {
		const wrapper = shallowMount(OverviewView, { props: { vehicles: [] } })

		press(document.body, 'n')

		expect(wrapper.emitted('new')?.length).toBe(1)
	})
})
