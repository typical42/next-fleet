/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import { flushPromises, mount, shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { answerBooking, cancelBooking, ConflictError, getVehicle, listBookings, OfflineError, readEntry, UnansweredError } from '../services/api.js'
import { useVehiclesStore } from '../store/index.js'
import { savePaper } from '../utils/papers.js'
import BookingSheet from './BookingSheet.vue'
import HandoverSheet from './HandoverSheet.vue'
import VehicleBookings from './VehicleBookings.vue'

vi.mock('../services/api.js', async (original) => ({
	...await original(),
	answerBooking: vi.fn(),
	cancelBooking: vi.fn(),
	getVehicle: vi.fn(),
	listBookings: vi.fn(),
	readEntry: vi.fn(),
}))

vi.mock('../utils/papers.js', () => ({ savePaper: vi.fn(async () => '') }))

vi.mock('@nextcloud/l10n', async (original) => ({
	...await original(),
	getCanonicalLocale: () => 'en-GB',
}))

vi.mock('@nextcloud/auth', async (original) => ({
	...await original(),
	getCurrentUser: () => ({ uid: 'me' }),
}))

const VEHICLE = { uuid: 'v-1', updated_at: 1700000000, plate: 'B-XY 123', lifecycle: 'active', may: ['view', 'log', 'book'] }
const VIEWER = { ...VEHICLE, may: ['view'] }
/** Logs, but a laid-up car takes no booking, so the server leaves `book` out. */
const LAID_UP = { ...VEHICLE, lifecycle: 'laid_up', may: ['view', 'log'] }

/** Friday 2 October 2026, 13:20 in Berlin: between the two bookings below. */
const NOW = 1790940000

/**
 * @param {object} more - what differs from a plain booking of Anna's
 * @return {import('../services/api.types.js').Booking} the booking
 */
function booking(more) {
	const plain = {
		uuid: 'b-0',
		updated_at: 1790000000,
		user_id: 'anna',
		user_name: 'Anna',
		starts_at_off: 120,
		ends_at_off: 120,
		purpose: null,
		state: 'booked',
		trip_uuid: null,
		seen_at: null,
		may: [],
		...more,
	}

	// Made by its booker unless it says otherwise.
	return /** @type {any} */ ({ created_by: plain.user_id, created_by_name: plain.user_name, ...plain })
}

/** Monday's, over. */
const PAST = booking({ uuid: 'b-1', starts_at: 1790582400, ends_at: 1790596800, state: 'returned' })
/** Friday afternoon, the reader's own. */
const COMING = booking({ uuid: 'b-2', user_id: 'me', user_name: 'Me', starts_at: 1790942400, ends_at: 1790956800, purpose: 'Client visit', may: ['edit', 'cancel', 'check_out'] })
/** Saturday, Anna's, and the reader may do nothing with it. */
const ANNAS = booking({ uuid: 'b-3', starts_at: 1791014400, ends_at: 1791028800 })

/**
 * @param {object} [vehicle] - the vehicle, and with it what the session may do on it
 * @param {import('../services/api.types.js').Document[]} [papers] - the vehicle's, as the screen hands them down
 * @return {Promise<import('@vue/test-utils').VueWrapper>} the section, once its list was read
 */
async function section(vehicle = VEHICLE, papers = []) {
	const wrapper = shallowMount(VehicleBookings, {
		props: { vehicle, papers },
		global: { renderStubDefaultSlot: true },
	})
	await flushPromises()
	return wrapper
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the section, or a part of it
 * @param {string} text - the button's words
 * @return {any} the button
 */
function button(wrapper, text) {
	return wrapper.findAllComponents(NcButton).find((one) => one.text() === text)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the section
 * @param {string} uuid - the booking
 * @return {any} its row
 */
function row(wrapper, uuid) {
	return wrapper.get(`[data-booking="${uuid}"]`)
}

beforeEach(() => {
	setActivePinia(createPinia())
	vi.resetAllMocks()
	vi.useFakeTimers({ toFake: ['Date'] })
	vi.setSystemTime(NOW * 1000)
	vi.mocked(getVehicle).mockResolvedValue(VEHICLE)
	vi.mocked(listBookings).mockResolvedValue([PAST, COMING, ANNAS])
	vi.mocked(cancelBooking).mockResolvedValue({ ...COMING, state: 'cancelled' })
})

afterEach(() => {
	vi.useRealTimers()
})

describe('the bookings section', () => {
	it('lists the coming bookings, then the last week\'s', async () => {
		const wrapper = await section()

		expect(listBookings).toHaveBeenCalledWith('v-1')
		expect(wrapper.findAll('.bookings__coming [data-booking]').map((one) => one.attributes('data-booking'))).toEqual(['b-2', 'b-3'])
		expect(wrapper.findAll('.bookings__past [data-booking]').map((one) => one.attributes('data-booking'))).toEqual(['b-1'])
	})

	it('says who, when, what for and where it stands', async () => {
		const wrapper = await section()

		const text = row(wrapper, 'b-2').text()
		expect(text).toContain('Me')
		expect(text).toContain('Fri 02/10, 14:00–18:00')
		expect(text).toContain('Client visit')
		expect(text).toContain('Booked')
		expect(row(wrapper, 'b-1').text()).toContain('Returned')
	})

	it('shows a booking\'s handover photos on its row, each a link to our download', async () => {
		const photo = /** @type {import('../services/api.types.js').Document} */ ({ uuid: 'd-1', kind: 'photo', file_id: 7, name: 'scratch.jpg', mime: 'image/jpeg', linked_type: 'booking', linked_uuid: 'b-1', may: [] })
		const receipt = /** @type {import('../services/api.types.js').Document} */ ({ ...photo, uuid: 'd-2', name: 'fuel.pdf', linked_type: 'energy', linked_uuid: 'b-2' })

		const wrapper = await section(VEHICLE, [photo, receipt])

		const links = row(wrapper, 'b-1').findAll('.bookings__papers a')
		expect(links.map((/** @type {any} */ one) => one.attributes('aria-label'))).toEqual(['Open scratch.jpg'])
		expect(links[0].attributes('href')).toContain('/apps/nextfleet/vehicles/v-1/documents/d-1')
		expect(row(wrapper, 'b-2').find('.bookings__papers').exists()).toBe(false)
	})

	/** Followed, a refusal would replace the app with a page of JSON (src/utils/papers.js). */
	it('saves a handover photo through the download, and says on the row why it was not', async () => {
		const photo = /** @type {import('../services/api.types.js').Document} */ ({ uuid: 'd-1', kind: 'photo', file_id: 7, name: 'scratch.jpg', mime: 'image/jpeg', linked_type: 'booking', linked_uuid: 'b-1', may: [] })
		vi.mocked(savePaper).mockResolvedValueOnce('Somebody is saving this file right now. Try again in a moment.')
		const wrapper = await section(VEHICLE, [photo])

		await row(wrapper, 'b-1').get('.bookings__papers a').trigger('click')
		await flushPromises()

		expect(savePaper).toHaveBeenCalledWith('v-1', photo)
		expect(row(wrapper, 'b-1').get('.bookings__papers').text()).toContain('Somebody is saving this file right now.')
		expect(row(wrapper, 'b-2').text()).not.toContain('Somebody is saving')
	})

	/** The server lists a return still waiting for its trip however old: the heading claims no week. */
	it('heads the ones behind the reader as earlier', async () => {
		const wrapper = await section()

		expect(wrapper.get('.bookings__past').text()).toContain('Earlier')
		expect(wrapper.text()).not.toContain('Last 7 days')
	})

	it('keeps a car that is still out among the coming ones', async () => {
		vi.mocked(listBookings).mockResolvedValue([booking({ uuid: 'b-4', starts_at: 1790582400, ends_at: 1790596800, state: 'out' })])

		const wrapper = await section()

		expect(wrapper.findAll('.bookings__coming [data-booking]')).toHaveLength(1)
	})

	it('teaches rather than saying nothing', async () => {
		vi.mocked(listBookings).mockResolvedValue([])

		const wrapper = await section()

		expect(wrapper.find('.bookings__empty').text()).toContain('Book the vehicle')
	})

	it('says only that there are none to someone who may not book', async () => {
		vi.mocked(listBookings).mockResolvedValue([])

		const wrapper = await section(VIEWER)

		expect(wrapper.find('.bookings__empty').text()).toBe('No bookings.')
	})

	it('says so when the list is refused', async () => {
		vi.mocked(listBookings).mockRejectedValue(new Error('The server answered 500'))

		const wrapper = await section()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toContain('500')
	})

	it('reads the list again when an undo restores something', async () => {
		const wrapper = await section()

		useVehiclesStore().restored++
		await flushPromises()

		expect(listBookings).toHaveBeenCalledTimes(2)
		expect(wrapper.findAll('[data-booking]')).toHaveLength(3)
	})

	/** The first vehicle's list arriving last would put its bookings on the second. */
	it('drops the answer for a vehicle the screen has moved on from', async () => {
		/** @type {(list: any) => void} */
		let late = () => {}
		vi.mocked(listBookings).mockReturnValueOnce(new Promise((resolve) => { late = resolve }))
		const wrapper = await section()

		vi.mocked(listBookings).mockResolvedValueOnce([ANNAS])
		await wrapper.setProps({ vehicle: { ...VEHICLE, uuid: 'v-2' } })
		await flushPromises()
		late([PAST, COMING])
		await flushPromises()

		expect(listBookings).toHaveBeenLastCalledWith('v-2')
		expect(wrapper.findAll('[data-booking]').map((one) => one.attributes('data-booking'))).toEqual(['b-3'])
	})
})

describe('booking', () => {
	/** By the vehicle's `book`: `log` on a car in service, as the server's rule is. */
	it('offers Book where the vehicle says book, and nowhere else', async () => {
		expect(button(await section(), 'Book')).toBeDefined()
		expect(button(await section(VIEWER), 'Book')).toBeUndefined()
		expect(button(await section(LAID_UP), 'Book')).toBeUndefined()
	})

	it('opens the sheet, and reads the list again once it is saved', async () => {
		const wrapper = await section()

		await button(wrapper, 'Book').vm.$emit('click')
		const sheet = /** @type {any} */ (wrapper.getComponent(BookingSheet))
		expect(sheet.props('booking')).toBeNull()

		await sheet.vm.$emit('saved', COMING)
		await flushPromises()

		expect(wrapper.findComponent(BookingSheet).exists()).toBe(false)
		expect(listBookings).toHaveBeenCalledTimes(2)
		expect(wrapper.emitted('changed')).toHaveLength(1)
	})
})

describe('changing and cancelling', () => {
	/** By the booking's own `may`, which knows whose it is and where it stands. */
	it('offers Change and Cancel on the rows that allow them, and nowhere else', async () => {
		const wrapper = await section()

		expect(button(row(wrapper, 'b-2'), 'Change')).toBeDefined()
		expect(button(row(wrapper, 'b-2'), 'Cancel booking')).toBeDefined()
		expect(row(wrapper, 'b-3').findAllComponents(NcButton)).toHaveLength(0)
	})

	it('names the booking in each row button\'s label', async () => {
		const wrapper = await section()

		expect(row(wrapper, 'b-2').findAllComponents(NcButton).map((/** @type {any} */ one) => one.props('ariaLabel'))).toEqual([
			'Take the car, booked Fri 02/10, 14:00–18:00',
			'Change the booking Fri 02/10, 14:00–18:00',
			'Cancel booking Fri 02/10, 14:00–18:00',
		])
	})

	it('opens the sheet on the booking', async () => {
		const wrapper = await section()

		await button(row(wrapper, 'b-2'), 'Change').vm.$emit('click')

		expect(/** @type {any} */ (wrapper.getComponent(BookingSheet)).props('booking')).toEqual(COMING)
	})

	it('asks once before it cancels', async () => {
		const wrapper = await section()

		await button(row(wrapper, 'b-2'), 'Cancel booking').vm.$emit('click')
		expect(cancelBooking).not.toHaveBeenCalled()
		expect(row(wrapper, 'b-2').text()).toContain('Cancel this booking?')

		await button(row(wrapper, 'b-2'), 'Yes, cancel it').vm.$emit('click')
		await flushPromises()

		expect(cancelBooking).toHaveBeenCalledWith('v-1', COMING)
		expect(listBookings).toHaveBeenCalledTimes(2)
		expect(wrapper.emitted('changed')).toHaveLength(1)
	})

	it('moves focus to the question and back to the button that asked it', async () => {
		const wrapper = mount(VehicleBookings, { props: { vehicle: VEHICLE, papers: [] }, attachTo: document.body })
		await flushPromises()

		await row(wrapper, 'b-2').get('.bookings__cancel').trigger('click')
		await flushPromises()
		expect(document.activeElement?.textContent?.trim()).toBe('Keep it')

		await /** @type {HTMLElement} */ (document.activeElement).click()
		await flushPromises()
		expect(document.activeElement).toBe(row(wrapper, 'b-2').get('.bookings__cancel').element)
		wrapper.unmount()
	})

	it('keeps focus on the row once its booking is cancelled', async () => {
		const wrapper = mount(VehicleBookings, { props: { vehicle: VEHICLE, papers: [] }, attachTo: document.body })
		await flushPromises()
		vi.mocked(listBookings).mockResolvedValue([PAST, { ...COMING, state: 'cancelled', may: [] }, ANNAS])

		await row(wrapper, 'b-2').get('.bookings__cancel').trigger('click')
		await flushPromises()
		await /** @type {HTMLElement} */ ([...document.querySelectorAll('.bookings__question button')].find((one) => one.textContent?.trim() === 'Yes, cancel it')).click()
		await flushPromises()

		expect(document.activeElement).toBe(row(wrapper, 'b-2').element)
		wrapper.unmount()
	})

	it('leaves the booking alone when the question is answered no', async () => {
		const wrapper = await section()

		await button(row(wrapper, 'b-2'), 'Cancel booking').vm.$emit('click')
		await button(row(wrapper, 'b-2'), 'Keep it').vm.$emit('click')

		expect(cancelBooking).not.toHaveBeenCalled()
		expect(button(row(wrapper, 'b-2'), 'Cancel booking')).toBeDefined()
	})

	it('says a refused cancel in words', async () => {
		vi.mocked(cancelBooking).mockRejectedValue(new Error('only a booking not yet taken changes, is cancelled or is checked out'))
		const wrapper = await section()

		await button(row(wrapper, 'b-2'), 'Cancel booking').vm.$emit('click')
		await button(row(wrapper, 'b-2'), 'Yes, cancel it').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('This booking was taken, returned or cancelled meanwhile.')
		expect(wrapper.getComponent(NcNoteCard).props('showAlert')).toBe(true)
	})

	/** What the booking now is decides whether a cancel still makes sense. */
	it('says so when the booking changed meanwhile, and shows it as it now stands', async () => {
		vi.mocked(cancelBooking).mockRejectedValue(new ConflictError('Changed since you read it'))
		const wrapper = await section()

		await button(row(wrapper, 'b-2'), 'Cancel booking').vm.$emit('click')
		await button(row(wrapper, 'b-2'), 'Yes, cancel it').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toContain('changed somewhere else')
		expect(listBookings).toHaveBeenCalledTimes(2)
	})

	/** A lost answer is no refusal: the list read after it tells whether the cancel went through. */
	it('claims no failure for a cancel whose answer was lost when the list shows it cancelled', async () => {
		vi.mocked(cancelBooking).mockRejectedValue(new UnansweredError('The server answered 502'))
		const wrapper = await section()
		vi.mocked(listBookings).mockResolvedValue([PAST, { ...COMING, updated_at: 1790000060, state: 'cancelled', may: [] }, ANNAS])

		await button(row(wrapper, 'b-2'), 'Cancel booking').vm.$emit('click')
		await button(row(wrapper, 'b-2'), 'Yes, cancel it').vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).exists()).toBe(false)
	})

	it('says a cancel whose answer was lost failed while the list still shows the booking', async () => {
		vi.mocked(cancelBooking).mockRejectedValue(new OfflineError('No connection to the server.'))
		const wrapper = await section()

		await button(row(wrapper, 'b-2'), 'Cancel booking').vm.$emit('click')
		await button(row(wrapper, 'b-2'), 'Yes, cancel it').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('The booking was not cancelled: No connection to the server.')
	})
})

describe('approval', () => {
	/** The reader's own, waiting; Anna's, asked back with a question the reader may read. */
	const MINE = booking({ ...COMING, approval: 'requested' })
	const ASKED = booking({ ...ANNAS, approval: 'asked', approval_comment: 'The van instead?' })

	it('says where the answer stands, to the booker and to everyone else', async () => {
		const others = booking({ ...ANNAS, uuid: 'b-4', approval: 'requested' })
		vi.mocked(listBookings).mockResolvedValue([MINE, others, booking({ ...PAST, state: 'cancelled', approval: 'declined' })])
		const wrapper = await section()

		expect(row(wrapper, 'b-2').text()).toContain('Waiting for approval')
		expect(row(wrapper, 'b-4').text()).toContain('Requested')
		expect(row(wrapper, 'b-1').text()).toContain('Declined')
	})

	it('shows the answer\'s comment on the row', async () => {
		vi.mocked(listBookings).mockResolvedValue([ASKED])
		const wrapper = await section()

		expect(row(wrapper, 'b-3').text()).toContain('Asked back')
		expect(row(wrapper, 'b-3').text()).toContain('The van instead?')
	})

	/** One button opens the three answers and a comment, as Cancel opens its question. */
	it('lets an approver answer with a comment', async () => {
		const waiting = booking({ ...ANNAS, approval: 'requested', may: ['edit', 'cancel', 'check_out', 'approve', 'ask', 'decline'] })
		vi.mocked(listBookings).mockResolvedValue([waiting])
		vi.mocked(answerBooking).mockResolvedValue(booking({ ...waiting, approval: 'approved' }))
		const wrapper = await section()

		expect(button(row(wrapper, 'b-3'), 'Approve')).toBeUndefined()
		await button(row(wrapper, 'b-3'), 'Answer').vm.$emit('click')
		await wrapper.findComponent(NcTextArea).vm.$emit('update:modelValue', 'Fill it up after')
		await button(row(wrapper, 'b-3'), 'Approve').vm.$emit('click')
		await flushPromises()

		expect(answerBooking).toHaveBeenCalledWith('v-1', waiting, 'approve', 'Fill it up after')
		expect(listBookings).toHaveBeenCalledTimes(2)
		expect(button(row(wrapper, 'b-3'), 'Approve')).toBeUndefined()
	})

	it('keeps the answers and the comment open when the answer is refused', async () => {
		const waiting = booking({ ...ANNAS, approval: 'requested', may: ['approve', 'ask', 'decline'] })
		vi.mocked(listBookings).mockResolvedValue([waiting])
		vi.mocked(answerBooking).mockRejectedValue(new Error('offline'))
		const wrapper = await section()

		await button(row(wrapper, 'b-3'), 'Answer').vm.$emit('click')
		await wrapper.findComponent(NcTextArea).vm.$emit('update:modelValue', 'Fill it up after')
		await button(row(wrapper, 'b-3'), 'Decline').vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toContain('offline')
		expect(wrapper.findComponent(NcTextArea).props('modelValue')).toBe('Fill it up after')
		expect(button(row(wrapper, 'b-3'), 'Decline')).toBeDefined()
	})

	it('claims no failure for an answer whose own answer was lost when the list shows it given', async () => {
		const waiting = booking({ ...ANNAS, approval: 'requested', may: ['approve', 'ask', 'decline'] })
		vi.mocked(listBookings).mockResolvedValue([waiting])
		vi.mocked(answerBooking).mockRejectedValue(new UnansweredError('The server answered 502'))
		const wrapper = await section()
		vi.mocked(listBookings).mockResolvedValue([booking({ ...waiting, updated_at: 1790000060, approval: 'asked', approval_by: 'me', approval_comment: 'Or the bus?', may: [] })])

		await button(row(wrapper, 'b-3'), 'Answer').vm.$emit('click')
		await wrapper.findComponent(NcTextArea).vm.$emit('update:modelValue', ' Or the bus? ')
		await button(row(wrapper, 'b-3'), 'Ask back').vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).exists()).toBe(false)
		expect(wrapper.findComponent(NcTextArea).exists()).toBe(false)
	})

	it('keeps the comment of an answer whose own answer was lost when the row stands as it was read', async () => {
		const asked = booking({ ...ANNAS, approval: 'asked', approval_by: 'me', approval_comment: 'The van instead?', may: ['approve', 'ask', 'decline'] })
		vi.mocked(listBookings).mockResolvedValue([asked])
		vi.mocked(answerBooking).mockRejectedValue(new OfflineError('No connection to the server.'))
		const wrapper = await section()

		await button(row(wrapper, 'b-3'), 'Answer').vm.$emit('click')
		await wrapper.findComponent(NcTextArea).vm.$emit('update:modelValue', 'The van instead?')
		await button(row(wrapper, 'b-3'), 'Ask back').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('The answer was not saved: No connection to the server.')
		expect(wrapper.findComponent(NcTextArea).props('modelValue')).toBe('The van instead?')
	})

	it('says an answer whose own answer was lost failed when somebody else answered otherwise', async () => {
		const waiting = booking({ ...ANNAS, approval: 'requested', may: ['approve', 'ask', 'decline'] })
		vi.mocked(listBookings).mockResolvedValue([waiting])
		vi.mocked(answerBooking).mockRejectedValue(new UnansweredError('The server answered 502'))
		const wrapper = await section()
		vi.mocked(listBookings).mockResolvedValue([booking({ ...waiting, approval: 'approved', approval_by: 'ben', may: [] })])

		await button(row(wrapper, 'b-3'), 'Answer').vm.$emit('click')
		await button(row(wrapper, 'b-3'), 'Ask back').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('The answer was not saved: The server did not answer. Try again in a moment.')
	})

	/** Approval switched off in the vehicle sheet approves every booking that waits. */
	it('closes the answers and the refusal once the screen reads the list again after a write elsewhere', async () => {
		const waiting = booking({ ...ANNAS, approval: 'requested', may: ['edit', 'approve', 'ask', 'decline'] })
		vi.mocked(listBookings).mockResolvedValue([waiting])
		vi.mocked(answerBooking).mockRejectedValue(new Error('offline'))
		const wrapper = await section()
		await button(row(wrapper, 'b-3'), 'Answer').vm.$emit('click')
		await button(row(wrapper, 'b-3'), 'Decline').vm.$emit('click')
		await flushPromises()

		vi.mocked(listBookings).mockResolvedValue([booking({ ...waiting, approval: 'approved', may: ['edit'] })])
		await /** @type {any} */ (wrapper.vm).reload()
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).exists()).toBe(false)
		expect(wrapper.findComponent(NcTextArea).exists()).toBe(false)
		expect(button(row(wrapper, 'b-3'), 'Answer')).toBeUndefined()
		expect(button(row(wrapper, 'b-3'), 'Change')).toBeDefined()
	})

	it('offers ask back and decline beside approve, and no answer without the right', async () => {
		const waiting = booking({ ...ANNAS, approval: 'requested', may: ['approve', 'ask', 'decline'] })
		vi.mocked(listBookings).mockResolvedValue([waiting, MINE])
		vi.mocked(answerBooking).mockResolvedValue(booking({ ...waiting, state: 'cancelled', approval: 'declined' }))
		const wrapper = await section()

		expect(button(row(wrapper, 'b-2'), 'Answer')).toBeUndefined()
		await button(row(wrapper, 'b-3'), 'Answer').vm.$emit('click')
		expect(button(row(wrapper, 'b-3'), 'Ask back')).toBeDefined()
		await button(row(wrapper, 'b-3'), 'Decline').vm.$emit('click')
		await flushPromises()

		expect(answerBooking).toHaveBeenCalledWith('v-1', waiting, 'decline', '')
	})

	/** A request whose booker may no longer book is only declined (BookingService::wired()). */
	it('opens the answers with decline alone when the server offers no other', async () => {
		const lapsed = booking({ ...ANNAS, approval: 'requested', may: ['cancel', 'decline'] })
		vi.mocked(listBookings).mockResolvedValue([lapsed])
		vi.mocked(answerBooking).mockResolvedValue(booking({ ...lapsed, state: 'cancelled', approval: 'declined' }))
		const wrapper = await section()

		await button(row(wrapper, 'b-3'), 'Answer').vm.$emit('click')
		expect(button(row(wrapper, 'b-3'), 'Approve')).toBeUndefined()
		expect(button(row(wrapper, 'b-3'), 'Ask back')).toBeUndefined()
		await button(row(wrapper, 'b-3'), 'Decline').vm.$emit('click')
		await flushPromises()

		expect(answerBooking).toHaveBeenCalledWith('v-1', lapsed, 'decline', '')
	})
})

describe('a booking made for a driver', () => {
	/** The owner's view of the car. */
	const OWNER = { ...VEHICLE, may: ['view', 'log', 'edit', 'delete', 'own', 'costs', 'take_now', 'book'] }
	/** Anna's, which the reader booked for her. */
	const FOR_ANNA = booking({ ...ANNAS, created_by: 'me', created_by_name: 'Maria' })
	/** The reader's, which Olga booked for them. */
	const FOR_ME = booking({ ...COMING, created_by: 'olga', created_by_name: 'Olga' })

	it('tells an approver whom it is not yet seen by, until it is', async () => {
		vi.mocked(listBookings).mockResolvedValue([FOR_ANNA, booking({ ...FOR_ANNA, uuid: 'b-4', seen_at: 1790900000 }), booking({ ...FOR_ANNA, uuid: 'b-5', state: 'cancelled' })])
		const wrapper = await section(OWNER)

		expect(row(wrapper, 'b-3').text()).toContain('Not seen yet by Anna')
		expect(row(wrapper, 'b-4').text()).not.toContain('Not seen yet')
		expect(row(wrapper, 'b-5').text()).not.toContain('Not seen yet')
	})

	it('tells nobody else whether it was seen', async () => {
		vi.mocked(listBookings).mockResolvedValue([FOR_ANNA])
		const wrapper = await section()

		expect(row(wrapper, 'b-3').text()).not.toContain('Not seen yet')
	})

	it('tells the driver who booked it for them, and not that they have not seen it', async () => {
		vi.mocked(listBookings).mockResolvedValue([FOR_ME, COMING])
		const wrapper = await section(OWNER)

		expect(row(wrapper, 'b-2').text()).toContain('Booked for you by Olga')
		expect(row(wrapper, 'b-2').text()).not.toContain('Not seen yet')
	})

	it('says nothing of whom a booking was made by when its booker made it', async () => {
		vi.mocked(listBookings).mockResolvedValue([COMING, ANNAS])
		const wrapper = await section(OWNER)

		expect(wrapper.text()).not.toContain('Booked for you')
		expect(wrapper.text()).not.toContain('Not seen yet')
	})
})

describe('the handover', () => {
	const OUT = booking({ uuid: 'b-5', user_id: 'me', user_name: 'Me', starts_at: 1790935200, ends_at: 1790949600, state: 'out', may: ['check_in'] })

	/** By the booking's own `may`, as Change and Cancel are. */
	it('offers Take the car on a booking that may be checked out, and opens the sheet on it', async () => {
		const wrapper = await section()

		expect(button(row(wrapper, 'b-3'), 'Take the car')).toBeUndefined()
		await button(row(wrapper, 'b-2'), 'Take the car').vm.$emit('click')

		expect(/** @type {any} */ (wrapper.getComponent(HandoverSheet)).props('booking')).toEqual(COMING)
	})

	/** The owner or a manager may check out anyone's booking: the button says whose car it becomes. */
	it('offers Hand over to the booker on someone else\'s booking, and opens the sheet on it', async () => {
		const annas = { ...ANNAS, may: ['check_out'] }
		vi.mocked(listBookings).mockResolvedValue([COMING, annas])
		const wrapper = await section()

		expect(button(row(wrapper, 'b-3'), 'Take the car')).toBeUndefined()
		const handOver = button(row(wrapper, 'b-3'), 'Hand over to Anna')
		expect(handOver.props('ariaLabel')).toBe('Hand over to Anna, booked Sat 03/10, 10:00–14:00')
		await handOver.vm.$emit('click')

		expect(/** @type {any} */ (wrapper.getComponent(HandoverSheet)).props('booking')).toEqual(annas)
	})

	/** The newest return's counter, not the largest: a counter that ran backwards is the car's now. */
	it('hands the sheet the counter the car last came back at', async () => {
		const older = booking({ uuid: 'b-6', starts_at: 1790582400, ends_at: 1790596800, state: 'returned', in_at: 1790596000, in_odo: 52300 })
		const newer = booking({ uuid: 'b-7', starts_at: 1790600000, ends_at: 1790610000, state: 'returned', in_at: 1790609000, in_odo: 52140 })
		vi.mocked(listBookings).mockResolvedValue([older, newer, COMING])
		const wrapper = await section()

		await button(row(wrapper, 'b-2'), 'Take the car').vm.$emit('click')

		expect(/** @type {any} */ (wrapper.getComponent(HandoverSheet)).props('lastIn')).toBe(52140)
	})

	/**
	 * A logged trip is the record and has moved the counter; its check-in counter no longer counts.
	 */
	it('hands the sheet no counter from a return whose trip is logged', async () => {
		const logged = booking({ uuid: 'b-6', starts_at: 1790582400, ends_at: 1790596800, state: 'returned', in_at: 1790596000, in_odo: 52300, trip_uuid: 't-1' })
		vi.mocked(listBookings).mockResolvedValue([logged, COMING])
		const wrapper = await section()

		await button(row(wrapper, 'b-2'), 'Take the car').vm.$emit('click')

		expect(/** @type {any} */ (wrapper.getComponent(HandoverSheet)).props('lastIn')).toBeNull()
	})

	it('offers Return the car on a booking that is out, and reads the list again once it is back', async () => {
		vi.mocked(listBookings).mockResolvedValue([OUT])
		const wrapper = await section()

		await button(row(wrapper, 'b-5'), 'Return the car').vm.$emit('click')
		const sheet = /** @type {any} */ (wrapper.getComponent(HandoverSheet))
		expect(sheet.props('booking')).toEqual(OUT)

		await sheet.vm.$emit('saved', { ...OUT, state: 'returned' })
		await flushPromises()

		expect(wrapper.findComponent(HandoverSheet).exists()).toBe(false)
		expect(listBookings).toHaveBeenCalledTimes(2)
		expect(wrapper.emitted('changed')).toHaveLength(1)
	})

	/** Nothing holds the car this minute, so whoever may log can take it without booking first. */
	it('offers Take it now while no booking holds the car, and opens the sheet on none', async () => {
		const wrapper = await section()

		await button(wrapper, 'Take it now').vm.$emit('click')

		expect(/** @type {any} */ (wrapper.getComponent(HandoverSheet)).props('booking')).toBeNull()
		expect(button(await section(VIEWER), 'Take it now')).toBeUndefined()
		expect(button(await section(LAID_UP), 'Take it now')).toBeUndefined()
	})

	/** The status may have been set since the page was opened, and the sheets warn by it. */
	it('reads the vehicle again when a sheet opens that warns of its status', async () => {
		const refresh = vi.spyOn(useVehiclesStore(), 'refresh').mockResolvedValue(null)
		const wrapper = await section()

		await button(wrapper, 'Book').vm.$emit('click')
		expect(refresh).toHaveBeenCalledTimes(1)
		await button(row(wrapper, 'b-2'), 'Change').vm.$emit('click')
		expect(refresh).toHaveBeenCalledTimes(2)
		await button(row(wrapper, 'b-2'), 'Take the car').vm.$emit('click')
		expect(refresh).toHaveBeenCalledTimes(3)
		await button(wrapper, 'Take it now').vm.$emit('click')

		expect(refresh).toHaveBeenCalledTimes(4)
		expect(refresh).toHaveBeenLastCalledWith('v-1')
	})

	it('does not read the vehicle again to give the car back, which warns of nothing', async () => {
		vi.mocked(listBookings).mockResolvedValue([OUT])
		const refresh = vi.spyOn(useVehiclesStore(), 'refresh').mockResolvedValue(null)
		const wrapper = await section()

		await button(row(wrapper, 'b-5'), 'Return the car').vm.$emit('click')

		expect(refresh).not.toHaveBeenCalled()
	})

	it('reads the list again when the sheet is closed unsaved', async () => {
		const wrapper = await section()

		await button(wrapper, 'Take it now').vm.$emit('click')
		await wrapper.getComponent(HandoverSheet).vm.$emit('close')
		await flushPromises()

		expect(wrapper.findComponent(HandoverSheet).exists()).toBe(false)
		expect(listBookings).toHaveBeenCalledTimes(2)
	})

	it('does not offer Take it now while a booking holds the car or it is out', async () => {
		vi.mocked(listBookings).mockResolvedValue([booking({ uuid: 'b-6', starts_at: 1790938800, ends_at: 1790946000 })])
		expect(button(await section(), 'Take it now')).toBeUndefined()

		vi.mocked(listBookings).mockResolvedValue([OUT])
		expect(button(await section(), 'Take it now')).toBeUndefined()
	})

	/** Flags are computed on read and never refuse; the row says them in words. */
	it('says on the row what the handover is in question for', async () => {
		vi.mocked(listBookings).mockResolvedValue([booking({ uuid: 'b-7', starts_at: 1790582400, ends_at: 1790596800, state: 'returned', flags: ['odo_below', 'late'] })])

		const wrapper = await section()

		const text = row(wrapper, 'b-7').text()
		expect(text).toContain('Counter below the one before')
		expect(text).toContain('Returned after the end')
	})
})

describe('a booking becomes a trip', () => {
	const DRAFT = { started_at: 1790935200, started_at_off: 120, ended_at: 1790940000, ended_at_off: 120, start_odo: 52000, end_odo: 52140, purpose: null }
	const BACK = booking({ uuid: 'b-8', user_id: 'me', user_name: 'Me', starts_at: 1790935200, ends_at: 1790949600, state: 'returned', trip_draft: DRAFT, may: ['log_trip'] })

	/**
	 * The check-in is the prompt; the trip is the driver's to finish
	 * (docs/ui.md#the-bookings-section).
	 */
	it('asks for the trip once the car is back', async () => {
		vi.mocked(listBookings).mockResolvedValue([{ ...BACK, state: 'out', trip_draft: null, may: ['check_in'] }])
		const wrapper = await section()

		await button(row(wrapper, 'b-8'), 'Return the car').vm.$emit('click')
		await wrapper.getComponent(HandoverSheet).vm.$emit('saved', BACK)

		expect(wrapper.emitted('log')).toEqual([[BACK]])
	})

	it('asks for nothing when a sheet saved a booking that is not back', async () => {
		const wrapper = await section()

		await button(row(wrapper, 'b-2'), 'Take the car').vm.$emit('click')
		await wrapper.getComponent(HandoverSheet).vm.$emit('saved', { ...COMING, state: 'out', may: ['check_in'] })

		expect(wrapper.emitted('log')).toBeUndefined()
	})

	it('offers Log the trip on a returned booking without one', async () => {
		vi.mocked(listBookings).mockResolvedValue([BACK, { ...PAST, may: [] }])
		const wrapper = await section()

		expect(button(row(wrapper, 'b-1'), 'Log the trip')).toBeUndefined()
		await button(row(wrapper, 'b-8'), 'Log the trip').vm.$emit('click')

		expect(wrapper.emitted('log')).toEqual([[BACK]])
	})

	it('opens the trip a booking became', async () => {
		const trip = { type: 'trip', occurred_at: 1790935200, trip: { uuid: 't-1' } }
		vi.mocked(readEntry).mockResolvedValue(/** @type {any} */ (trip))
		vi.mocked(listBookings).mockResolvedValue([{ ...BACK, trip_uuid: 't-1', trip_voided: false, trip_draft: null, may: ['open_trip'] }])
		const wrapper = await section()

		await button(row(wrapper, 'b-8'), 'Show the trip').vm.$emit('click')
		await flushPromises()

		expect(readEntry).toHaveBeenCalledWith('v-1', 'trip', 't-1')
		expect(wrapper.emitted('open')).toEqual([[trip]])
	})

	/** The entry sheet would open the last vehicle's trip over this one. */
	it('drops a trip that arrives after the screen moved to another vehicle', async () => {
		/** @type {(entry: any) => void} */
		let late = () => {}
		vi.mocked(readEntry).mockReturnValue(new Promise((resolve) => { late = resolve }))
		vi.mocked(listBookings).mockResolvedValue([{ ...BACK, trip_uuid: 't-1', trip_voided: false, trip_draft: null, may: ['open_trip'] }])
		const wrapper = await section()

		await button(row(wrapper, 'b-8'), 'Show the trip').vm.$emit('click')
		await wrapper.setProps({ vehicle: { ...VEHICLE, uuid: 'v-2' } })
		late({ type: 'trip', trip: { uuid: 't-1' } })
		await flushPromises()

		expect(wrapper.emitted('open')).toBeUndefined()
	})

	/**
	 * The trip opens by its own rule, as on its timeline row; to anyone else the row says it is
	 * logged.
	 */
	it('says the trip is logged to a reader who may not open it', async () => {
		vi.mocked(listBookings).mockResolvedValue([{ ...BACK, trip_uuid: 't-1', trip_voided: false, trip_draft: null, may: [] }])
		const wrapper = await section()

		expect(row(wrapper, 'b-8').text()).toContain('Trip logged')
		expect(button(row(wrapper, 'b-8'), 'Show the trip')).toBeUndefined()
	})

	it('says so when the trip cannot be read', async () => {
		vi.mocked(readEntry).mockRejectedValue(new Error('The server answered 404'))
		vi.mocked(listBookings).mockResolvedValue([{ ...BACK, trip_uuid: 't-1', trip_voided: false, trip_draft: null, may: ['open_trip'] }])
		const wrapper = await section()

		await button(row(wrapper, 'b-8'), 'Show the trip').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toContain('404')
		expect(wrapper.emitted('open')).toBeUndefined()
	})

	/** A voided trip stays tied: the booking was driven, whatever became of its log. */
	it('says the trip was voided, and offers none to open', async () => {
		vi.mocked(listBookings).mockResolvedValue([{ ...BACK, trip_uuid: 't-1', trip_voided: true, trip_draft: null, may: [] }])
		const wrapper = await section()

		expect(row(wrapper, 'b-8').text()).toContain('Trip voided')
		expect(row(wrapper, 'b-8').text()).not.toContain('Trip logged')
		expect(button(row(wrapper, 'b-8'), 'Show the trip')).toBeUndefined()
	})
})
