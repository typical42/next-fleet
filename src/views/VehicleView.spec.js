/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import NcButton from '@nextcloud/vue/components/NcButton'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'

import DueBanner from '../components/DueBanner.vue'
import EntrySheet from '../components/EntrySheet.vue'
import ImportSheet from '../components/ImportSheet.vue'
import KpiHeader from '../components/KpiHeader.vue'
import LeaveVehicle from '../components/LeaveVehicle.vue'
import StatusSheet from '../components/StatusSheet.vue'
import Timeline from '../components/Timeline.vue'
import VehicleBookings from '../components/VehicleBookings.vue'
import VehicleDocuments from '../components/VehicleDocuments.vue'
import VehicleOutages from '../components/VehicleOutages.vue'
import VehicleSheet from '../components/VehicleSheet.vue'
import VehicleSticker from '../components/VehicleSticker.vue'
import { getVehicle, readKpis, readTimeline } from '../services/api.js'
import VehicleView from './VehicleView.vue'

// The timeline and the header mount for real, so their calls out are stubbed.
vi.mock('../services/api.js', async (original) => ({
	...await original(),
	readTimeline: vi.fn(),
	readKpis: vi.fn(),
	getVehicle: vi.fn(),
}))

const OWNER = ['view', 'log', 'edit', 'delete', 'own', 'costs']
const VEHICLE = { uuid: 'v-1', updated_at: 1700000000, plate: 'B-XY 123', lifecycle: 'active', may: OWNER, ever_granted: true }

const reload = vi.fn()
const relist = vi.fn()
const Bookings = defineComponent({
	name: 'VehicleBookings',
	props: { vehicle: { type: Object, required: true }, papers: { type: Array, default: () => [] } },
	emits: ['log', 'open', 'changed'],
	setup(_, { expose }) {
		expose({ reload })
		return () => h('div')
	},
})

const Documents = defineComponent({
	name: 'VehicleDocuments',
	props: { vehicle: { type: Object, required: true } },
	emits: ['listed'],
	setup(_, { expose }) {
		expose({ reload: relist })
		return () => h('div')
	},
})

/**
 * @param {object} [more] - props beyond the vehicle
 * @return {import('@vue/test-utils').VueWrapper} the screen, mounted on one vehicle
 */
function screen(more = {}) {
	// Stubbed buttons render their slot, so they can be told apart by text. The timeline and the
	// header stay real: they must read again after a write.
	return shallowMount(VehicleView, {
		props: { vehicle: VEHICLE, ...more },
		global: { renderStubDefaultSlot: true, stubs: { Timeline: false, KpiHeader: false, VehicleBookings: Bookings, VehicleDocuments: Documents } },
	})
}

beforeEach(() => {
	setActivePinia(createPinia())
	vi.resetAllMocks()
	vi.mocked(readTimeline).mockResolvedValue(/** @type {any} */ ({ rows: [], next: null }))
	vi.mocked(readKpis).mockReturnValue(new Promise(() => {}))
})

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted screen
 * @param {string} text - what the button says
 * @return {any} the button, or undefined when the screen has none saying that
 */
function button(wrapper, text) {
	return wrapper.findAllComponents(NcButton).find((one) => one.text() === text)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted screen
 * @return {any} the vehicle sheet, whether the screen is showing one or not
 */
function sheet(wrapper) {
	return wrapper.findComponent(VehicleSheet)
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

describe('the vehicle screen', () => {
	it('offers the entry first and the edit beside it', () => {
		const wrapper = screen()

		// First in the markup too: reading, tab and wrapping order are the same order.
		expect(wrapper.findAllComponents(NcButton).map((one) => one.text()))
			.toEqual(['New entry', 'Change status', 'Costs', 'Edit vehicle'])
		expect(button(wrapper, 'New entry').props('variant')).toBe('primary')
		expect(button(wrapper, 'Edit vehicle').props('variant')).not.toBe('primary')
	})

	it('asks for the vehicle\'s costs', async () => {
		const wrapper = screen()

		await button(wrapper, 'Costs').vm.$emit('click')

		expect(wrapper.emitted('costs')).toHaveLength(1)
	})

	it('offers no costs to a driver the owner keeps them from', () => {
		const wrapper = screen({ vehicle: { ...VEHICLE, may: ['view', 'log', 'book'] } })

		expect(wrapper.findAllComponents(NcButton).map((one) => one.text())).toEqual(['New entry'])
	})

	it('edits the vehicle it is showing', async () => {
		const wrapper = screen()
		expect(sheet(wrapper).exists()).toBe(false)

		await button(wrapper, 'Edit vehicle').vm.$emit('click')

		// Equal rather than identical: a prop reaches the child through Vue's reactive proxy.
		expect(sheet(wrapper).props('vehicle')).toEqual(VEHICLE)
		expect(wrapper.findComponent(EntrySheet).exists()).toBe(false)
	})

	it('opens the entry sheet when n is pressed', async () => {
		const wrapper = screen()

		press(document.body, 'n')
		await wrapper.vm.$nextTick()

		expect(wrapper.findComponent(EntrySheet).exists()).toBe(true)
		expect(sheet(wrapper).exists()).toBe(false)
	})

	it('offers the QR sticker of the vehicle it is on', () => {
		expect(/** @type {any} */ (screen().findComponent(VehicleSticker)).props('vehicle')).toEqual(VEHICLE)
	})

	/** What it says is pinned in LeaveVehicle.spec.js. */
	it('offers leaving the vehicle it is on', () => {
		expect(/** @type {any} */ (screen().findComponent(LeaveVehicle)).props('vehicle')).toEqual(VEHICLE)
	})

	it('opens with the entry sheet up when the sticker asked for it', () => {
		expect(screen({ enter: true }).findComponent(EntrySheet).exists()).toBe(true)
		expect(screen().findComponent(EntrySheet).exists()).toBe(false)
	})

	it('leaves n alone when it is typed into a field', async () => {
		const wrapper = screen()
		const field = document.createElement('input')
		document.body.appendChild(field)

		press(field, 'n')
		await wrapper.vm.$nextTick()

		expect(wrapper.findComponent(EntrySheet).exists()).toBe(false)
		field.remove()
	})

	it('shows the timeline of the vehicle it is on', async () => {
		const wrapper = screen()
		await flushPromises()

		expect(/** @type {any} */ (wrapper.findComponent(Timeline)).props('vehicle')).toEqual(VEHICLE)
		expect(readTimeline).toHaveBeenCalledWith('v-1', { type: '', cursor: null })
	})

	/** The row just entered is the one the driver looks for; a cancelled sheet wrote nothing. */
	it('reads the timeline back once an entry is written, and not when one is cancelled', async () => {
		const wrapper = screen()
		await flushPromises()

		press(document.body, 'n')
		await wrapper.vm.$nextTick()
		await wrapper.findComponent(EntrySheet).vm.$emit('close')
		await flushPromises()
		expect(readTimeline).toHaveBeenCalledTimes(1)

		press(document.body, 'n')
		await wrapper.vm.$nextTick()
		await wrapper.findComponent(EntrySheet).vm.$emit('saved')
		await flushPromises()

		expect(readTimeline).toHaveBeenCalledTimes(2)
	})

	it('opens the entry sheet on a row the timeline hands up', async () => {
		const row = { type: 'odometer', occurred_at: 1788217200, occurred_at_off: 120, odometer: { uuid: 'r-1', value: 148320 } }
		const wrapper = screen()
		await flushPromises()

		await wrapper.findComponent(Timeline).vm.$emit('open', row)

		expect(/** @type {any} */ (wrapper.findComponent(EntrySheet)).props('entry')).toEqual(row)
		await wrapper.findComponent(EntrySheet).vm.$emit('saved')
		await wrapper.findComponent(EntrySheet).vm.$emit('close')
		await flushPromises()
		expect(readTimeline).toHaveBeenCalledTimes(2)
		expect(wrapper.findComponent(EntrySheet).exists()).toBe(false)
	})

	it('opens the entry sheet or the import from the empty timeline', async () => {
		const wrapper = screen()
		await flushPromises()

		await wrapper.findComponent(Timeline).vm.$emit('new')
		expect(/** @type {any} */ (wrapper.findComponent(EntrySheet)).props('entry')).toBeNull()
		await wrapper.findComponent(EntrySheet).vm.$emit('close')

		await wrapper.findComponent(Timeline).vm.$emit('import')
		expect(wrapper.findComponent(ImportSheet).exists()).toBe(true)
	})

	it('reads the header figures back once an entry is written', async () => {
		const wrapper = screen()
		await flushPromises()
		expect(/** @type {any} */ (wrapper.findComponent(KpiHeader)).props('vehicle')).toEqual(VEHICLE)
		expect(readKpis).toHaveBeenCalledTimes(2)

		press(document.body, 'n')
		await wrapper.vm.$nextTick()
		await wrapper.findComponent(EntrySheet).vm.$emit('saved')
		await flushPromises()

		expect(readKpis).toHaveBeenCalledTimes(4)
	})

	it('reads the bookings back after a write that moves the counter, and not after an expense', async () => {
		const wrapper = screen()
		await flushPromises()

		press(document.body, 'n')
		await wrapper.vm.$nextTick()
		await wrapper.findComponent(EntrySheet).vm.$emit('saved', { uuid: 'x-1' }, 'expense')
		await flushPromises()
		expect(reload).not.toHaveBeenCalled()

		await wrapper.findComponent(EntrySheet).vm.$emit('saved', { uuid: 'e-1' }, 'energy')
		await button(wrapper, 'Edit vehicle').vm.$emit('click')
		await sheet(wrapper).vm.$emit('import')
		await wrapper.findComponent(ImportSheet).vm.$emit('imported')
		await flushPromises()

		expect(reload).toHaveBeenCalledTimes(2)
	})

	it('shows Bookings only on a vehicle somebody else has or had access to', () => {
		expect(screen().findComponent(Bookings).exists()).toBe(true)
		expect(screen({ vehicle: { ...VEHICLE, ever_granted: false } }).findComponent(Bookings).exists()).toBe(false)
	})

	it('closes the sheet once the vehicle is saved', async () => {
		const wrapper = screen()

		await button(wrapper, 'Edit vehicle').vm.$emit('click')
		await sheet(wrapper).vm.$emit('saved', VEHICLE)

		expect(sheet(wrapper).exists()).toBe(false)
	})

	/** Approval switched off answers the waiting bookings (docs/api.md#booking-approval). */
	it('reads the bookings back once the vehicle is saved, and not when the sheet is closed', async () => {
		const wrapper = screen()
		await button(wrapper, 'Edit vehicle').vm.$emit('click')
		await sheet(wrapper).vm.$emit('close')
		expect(reload).not.toHaveBeenCalled()

		await button(wrapper, 'Edit vehicle').vm.$emit('click')
		await sheet(wrapper).vm.$emit('saved', VEHICLE)

		expect(reload).toHaveBeenCalledOnce()
	})

	/** One dialog at a time (docs/ui.md#importing). */
	it('swaps the vehicle sheet for the import, and reads back what it wrote', async () => {
		const wrapper = screen()
		await flushPromises()
		await button(wrapper, 'Edit vehicle').vm.$emit('click')

		await sheet(wrapper).vm.$emit('import')

		expect(sheet(wrapper).exists()).toBe(false)
		const importing = wrapper.findComponent(ImportSheet)
		expect(/** @type {any} */ (importing).props('vehicle')).toEqual(VEHICLE)
		vi.mocked(readTimeline).mockClear()

		await importing.vm.$emit('imported')
		await flushPromises()

		expect(wrapper.findComponent(ImportSheet).exists()).toBe(false)
		expect(readTimeline).toHaveBeenCalled()
	})

	/** A driver logs but does not edit the vehicle (CONTEXT.md, Vehicle Access). */
	it('offers a driver the entry and the sticker, not the edit', async () => {
		const wrapper = screen({ vehicle: { ...VEHICLE, may: ['view', 'log', 'costs'] } })

		expect(wrapper.findAllComponents(NcButton).map((one) => one.text())).toEqual(['New entry', 'Costs'])
		expect(wrapper.findComponent(VehicleSticker).exists()).toBe(true)
	})

	/**
	 * A viewer adds nothing: neither the button, the key nor the sticker's link opens the sheet.
	 */
	it('offers a viewer neither the entry, the sticker nor the edit', async () => {
		const viewer = { vehicle: { ...VEHICLE, may: ['view', 'costs'] } }
		const wrapper = screen(viewer)

		expect(wrapper.findAllComponents(NcButton).map((one) => one.text())).toEqual(['Costs'])
		expect(wrapper.findComponent(VehicleSticker).exists()).toBe(false)
		press(document.body, 'n')
		await wrapper.vm.$nextTick()
		expect(wrapper.findComponent(EntrySheet).exists()).toBe(false)
		expect(screen({ ...viewer, enter: true }).findComponent(EntrySheet).exists()).toBe(false)
	})

	/** Read once; the timeline shows linked ones as paperclips, the bookings handover photos. */
	it('hands the timeline and the bookings the papers the documents section listed', async () => {
		const wrapper = screen()
		const papers = [{ uuid: 'd-1', kind: 'receipt', linked_type: 'energy', linked_uuid: 'e-1' }]

		await wrapper.findComponent(VehicleDocuments).vm.$emit('listed', papers)

		expect(/** @type {any} */ (wrapper.findComponent(Timeline)).props('papers')).toEqual(papers)
		expect(/** @type {any} */ (wrapper.findComponent(VehicleBookings)).props('papers')).toEqual(papers)
	})

	/**
	 * What is coming due, then who has the car when, then the papers
	 * (docs/ui.md#the-bookings-section).
	 */
	it('shows the vehicle\'s bookings between the due banner and the documents', () => {
		const wrapper = screen()

		const order = wrapper.findAllComponents(DueBanner).concat(
			wrapper.findAllComponents(VehicleBookings),
			wrapper.findAllComponents(VehicleDocuments),
		).map((one) => one.element)
		expect(order).toHaveLength(3)
		const following = (/** @type {Element} */ a, /** @type {Element} */ b) => Boolean(a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING)
		expect(following(order[0], order[1]) && following(order[1], order[2])).toBe(true)
		expect(/** @type {any} */ (wrapper.findComponent(VehicleBookings)).props('vehicle')).toEqual(VEHICLE)
	})
})

describe('who has the car', () => {
	/** 2026-10-02 16:00 UTC: Friday 18:00 at +02:00. */
	const FRIDAY_SIX_PM = 1790956800

	afterEach(() => {
		vi.useRealTimers()
	})

	it('says who has the car until when, and the reader\'s own next booking', () => {
		vi.useFakeTimers({ toFake: ['Date'] })
		vi.setSystemTime(new Date('2026-10-02T12:00:00Z'))
		const vehicle = {
			...VEHICLE,
			out_with: { user_id: 'anna', user_name: 'Anna Adler', ends_at: FRIDAY_SIX_PM, ends_at_off: 120 },
			my_next_booking: { uuid: 'b-1', starts_at: FRIDAY_SIX_PM + 86400, starts_at_off: 120, ends_at: FRIDAY_SIX_PM + 86400 + 7200, ends_at_off: 120 },
		}
		const wrapper = screen({ vehicle })

		// The test run's locale is American English; Intl sets thin spaces around the dash and a
		// narrow no-break space before PM.
		expect(wrapper.find('.vehicle__holder').text()).toBe('With Anna Adler until Fri, 10/02, 06:00 PM')
		expect(wrapper.find('.vehicle__next').text()).toBe('Your booking: Sat, 10/03, 6:00 – 8:00 PM')
	})

	it('says the reader\'s next booking waits for approval while it does', () => {
		vi.useFakeTimers({ toFake: ['Date'] })
		vi.setSystemTime(new Date('2026-10-02T12:00:00Z'))
		const next = { uuid: 'b-1', starts_at: FRIDAY_SIX_PM + 86400, starts_at_off: 120, ends_at: FRIDAY_SIX_PM + 86400 + 7200, ends_at_off: 120 }

		// \s for the thin spaces Intl sets, as the case above says.
		const requested = screen({ vehicle: { ...VEHICLE, out_with: null, my_next_booking: { ...next, approval: 'requested' } } })
		expect(requested.find('.vehicle__next').text()).toMatch(/^Your booking, waiting for approval: Sat, 10\/03, 6:00\s–\s8:00\sPM$/)
		const asked = screen({ vehicle: { ...VEHICLE, out_with: null, my_next_booking: { ...next, approval: 'asked' } } })
		expect(asked.find('.vehicle__next').text()).toMatch(/^Your booking, asked back: Sat, 10\/03, 6:00\s–\s8:00\sPM$/)
		const approved = screen({ vehicle: { ...VEHICLE, out_with: null, my_next_booking: { ...next, approval: 'approved' } } })
		expect(approved.find('.vehicle__next').text()).toMatch(/^Your booking: Sat, 10\/03, 6:00\s–\s8:00\sPM$/)
	})

	it('says a car still out past its end is overdue', () => {
		vi.useFakeTimers({ toFake: ['Date'] })
		vi.setSystemTime(new Date('2026-10-03T08:00:00Z'))
		const wrapper = screen({ vehicle: { ...VEHICLE, out_with: { user_id: 'anna', user_name: 'Anna Adler', ends_at: FRIDAY_SIX_PM, ends_at_off: 120 } } })

		expect(wrapper.find('.vehicle__holder').text()).toBe('With Anna Adler, overdue since Fri, 10/02, 06:00 PM')
		expect(wrapper.find('.vehicle__holder').classes()).toContain('vehicle__holder--overdue')
	})

	it('says nothing of a car in the yard with no booking of the reader\'s', () => {
		const wrapper = screen({ vehicle: { ...VEHICLE, out_with: null, my_next_booking: null } })

		expect(wrapper.find('.vehicle__holder').exists()).toBe(false)
		expect(wrapper.find('.vehicle__next').exists()).toBe(false)
	})

	/** Leaving a direct grant while a group still reaches the car changes the role. */
	it('reads the timeline, the bookings and the documents back once a leave kept the vehicle', async () => {
		const wrapper = screen()
		await flushPromises()

		await wrapper.findComponent(LeaveVehicle).vm.$emit('kept')
		await flushPromises()

		expect(readTimeline).toHaveBeenCalledTimes(2)
		expect(reload).toHaveBeenCalledTimes(1)
		expect(relist).toHaveBeenCalledTimes(1)
	})

	/** A booking made, taken or given back changes the header, which reads the vehicle. */
	it('reads the vehicle back once the bookings section wrote', async () => {
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...VEHICLE, out_with: null }))
		const wrapper = screen()

		await wrapper.findComponent(Bookings).vm.$emit('changed')
		await flushPromises()

		expect(getVehicle).toHaveBeenCalledWith('v-1')
	})
})

describe('the status', () => {
	const STATUS = { outage: 'o-1', value: 'workshop', started_at: 1930000000, started_at_off: 0, expected_back: null, workshop: 'Müller', note: 'Gearbox\nnoisy', updated_at: 1930000000 }

	it('says a vehicle is ready, and nothing more', () => {
		const wrapper = screen({ vehicle: { ...VEHICLE, status: null } })

		expect(wrapper.find('.vehicle__status').text()).toBe('Ready')
		expect(wrapper.find('.vehicle__outage').exists()).toBe(false)
	})

	/** A driver reads all of it, the note too. */
	it('says where it is, since when and why, to whoever sees the vehicle', () => {
		const wrapper = screen({ vehicle: { ...VEHICLE, may: ['view'], status: STATUS } })

		expect(wrapper.find('.vehicle__status').text()).toBe('In the workshop')
		expect(wrapper.find('.vehicle__status').classes()).toContain('vehicle__status--amber')
		expect(wrapper.find('.vehicle__outage').text()).toMatch(/^Since Feb 27, 2031, 11:06\sPM · Workshop: Müller$/)
		expect(wrapper.find('.vehicle__note').text()).toBe('Gearbox\nnoisy')
		expect(button(wrapper, 'Change status')).toBeUndefined()
	})

	it('offers no change on a vehicle disposed of, which has no status', () => {
		const wrapper = screen({ vehicle: { ...VEHICLE, lifecycle: 'disposed', status: null } })

		expect(wrapper.find('.vehicle__status').exists()).toBe(false)
		expect(button(wrapper, 'Change status')).toBeUndefined()
	})

	it('opens the sheet, and reads the vehicle back once it saved', async () => {
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...VEHICLE, status: STATUS }))
		const wrapper = screen({ vehicle: { ...VEHICLE, status: null } })
		await button(wrapper, 'Change status').vm.$emit('click')

		await wrapper.findComponent(StatusSheet).vm.$emit('saved')
		await flushPromises()

		expect(getVehicle).toHaveBeenCalledWith('v-1')
		expect(wrapper.findComponent(StatusSheet).exists()).toBe(false)
	})

	it('opens the same sheet from the history, for the outage that is open', async () => {
		const wrapper = screen({ vehicle: { ...VEHICLE, status: STATUS } })

		await wrapper.getComponent(VehicleOutages).vm.$emit('restate')

		expect(wrapper.findComponent(StatusSheet).exists()).toBe(true)
	})

	/** The section went with its last row, and focus would fall to the page. */
	it('takes the focus once the history is empty', async () => {
		const wrapper = shallowMount(VehicleView, { props: { vehicle: { ...VEHICLE, status: null } }, attachTo: document.body })

		await wrapper.getComponent(VehicleOutages).vm.$emit('emptied')

		expect(document.activeElement).toBe(wrapper.get('h2').element)
		wrapper.unmount()
	})

	/** Its draft is about the vehicle it was opened on. */
	it('closes the sheet when the shell swaps the vehicle under it', async () => {
		const wrapper = screen({ vehicle: { ...VEHICLE, status: null } })
		await button(wrapper, 'Change status').vm.$emit('click')

		await wrapper.setProps({ vehicle: { ...VEHICLE, uuid: 'v-2', status: null } })

		expect(wrapper.findComponent(StatusSheet).exists()).toBe(false)
	})

	/** A save whose answer was lost may stand. */
	it.each([[true, 1], [false, 0]])('closed with a save tried: %s, it reads the vehicle back %i times', async (tried, times) => {
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ (VEHICLE))
		const wrapper = screen({ vehicle: { ...VEHICLE, status: null } })
		await button(wrapper, 'Change status').vm.$emit('click')
		vi.mocked(getVehicle).mockClear()

		await wrapper.findComponent(StatusSheet).vm.$emit('close', tried)
		await flushPromises()

		expect(getVehicle).toHaveBeenCalledTimes(times)
		expect(wrapper.findComponent(StatusSheet).exists()).toBe(false)
	})
})

describe('a booking becomes a trip', () => {
	const BACK = { uuid: 'b-8', state: 'returned', trip_draft: { started_at: 1790935200 }, may: ['log_trip'] }

	/** Once saved, the row links the trip, so the section reads its list again. */
	it('opens the entry sheet on the trip of a returned booking, and reads the bookings back once it is saved', async () => {
		const wrapper = screen()
		await flushPromises()

		await wrapper.findComponent(Bookings).vm.$emit('log', BACK)
		const sheet = /** @type {any} */ (wrapper.getComponent(EntrySheet))
		expect(sheet.props('booking')).toEqual(BACK)
		await sheet.vm.$emit('saved', { uuid: 't-1' }, 'trip')
		await sheet.vm.$emit('close')
		await flushPromises()

		expect(reload).toHaveBeenCalledTimes(1)
		expect(readTimeline).toHaveBeenCalledTimes(2)
		expect(wrapper.findComponent(EntrySheet).exists()).toBe(false)
	})

	/** Voiding the trip there, or anywhere, changes what its booking's row says. */
	it('opens the entry sheet on the trip a booking became, and reads the bookings back after any write', async () => {
		const row = { type: 'trip', occurred_at: 1790935200, trip: { uuid: 't-1' } }
		const wrapper = screen()

		await wrapper.findComponent(Bookings).vm.$emit('open', row)
		const sheet = /** @type {any} */ (wrapper.getComponent(EntrySheet))
		expect(sheet.props('entry')).toEqual(row)
		await sheet.vm.$emit('saved', undefined, 'trip')

		expect(reload).toHaveBeenCalledTimes(1)
	})

	it('closes the booking\'s trip sheet when the vehicle changes', async () => {
		const wrapper = screen()

		await wrapper.findComponent(Bookings).vm.$emit('log', BACK)
		await wrapper.setProps({ vehicle: { ...VEHICLE, uuid: 'v-2' } })

		expect(wrapper.findComponent(EntrySheet).exists()).toBe(false)
	})
})
