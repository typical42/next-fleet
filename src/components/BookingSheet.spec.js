/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { inZone } from '../../tests/js/zone.js'
import { BookingConflictError, changeBooking, ConflictError, createBooking, listBookers, listBookings, OfflineError, UnansweredError } from '../services/api.js'
import BookingSheet from './BookingSheet.vue'
import StatusWarning from './StatusWarning.vue'

vi.mock('../services/api.js', async (original) => ({
	...await original(),
	changeBooking: vi.fn(),
	createBooking: vi.fn(),
	listBookers: vi.fn(),
	listBookings: vi.fn(),
}))

vi.mock('@nextcloud/auth', async (original) => ({
	...await original(),
	getCurrentUser: () => ({ uid: 'me' }),
}))

vi.mock('@nextcloud/l10n', async (original) => ({
	...await original(),
	getCanonicalLocale: () => 'en-GB',
}))

const VEHICLE = { uuid: 'v-1', updated_at: 1700000000, plate: 'B-XY 123', lifecycle: 'active', may: ['view', 'log'] }

/**
 * Now: Fri 2 Oct 2026, 13:20 in Berlin. An instant, not a wall clock, because the bookings in the
 * way are instants too: built from the run's zone, now would fall after them in Los Angeles.
 */
const NOW = 1790940000

/** 16:00 and 19:30 that Friday in Berlin, as instants, so they are ahead of NOW in any zone. */
const FRIDAY_FOUR = new Date((NOW + 160 * 60) * 1000)
const FRIDAY_SEVEN = new Date((NOW + 370 * 60) * 1000)
/** The browser's zone, which a new booking is planned in. */
const HERE = Intl.DateTimeFormat().resolvedOptions().timeZone

/** @type {import('../services/api.types.js').Booking} */
const MINE = /** @type {any} */ ({
	uuid: 'b-1',
	updated_at: 1790000000,
	user_id: 'me',
	user_name: 'Me',
	starts_at: FRIDAY_FOUR.getTime() / 1000,
	starts_at_off: -FRIDAY_FOUR.getTimezoneOffset(),
	ends_at: FRIDAY_SEVEN.getTime() / 1000,
	ends_at_off: -FRIDAY_SEVEN.getTimezoneOffset(),
	purpose: 'Client visit',
	state: 'booked',
	may: ['edit', 'cancel', 'check_out'],
})

/**
 * @param {object|null} [booking] - the booking to change, or none to book
 * @param {object} [vehicle] - the vehicle it is on
 * @return {import('@vue/test-utils').VueWrapper} the sheet
 */
function sheet(booking = null, vehicle = VEHICLE) {
	return shallowMount(BookingSheet, {
		props: { vehicle, booking },
		global: {
			renderStubDefaultSlot: true,
			stubs: { NcDialog: { template: '<div class="dialog"><slot /><slot name="actions" /></div>' } },
		},
	})
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the sheet
 * @param {string} label - the picker's label
 * @return {any} the picker
 */
function picker(wrapper, label) {
	return wrapper.findAllComponents(NcDateTimePickerNative).find((one) => one.props('label') === label)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the sheet
 * @param {string} text - the button's words
 * @return {any} the button
 */
function button(wrapper, text) {
	return wrapper.findAllComponents(NcButton).find((one) => one.text() === text)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the sheet
 * @param {string} text - the button's words
 */
async function press(wrapper, text) {
	await button(wrapper, text).vm.$emit('click')
	await flushPromises()
}

beforeEach(() => {
	vi.resetAllMocks()
	vi.useFakeTimers({ toFake: ['Date'] })
	vi.setSystemTime(NOW * 1000)
	vi.mocked(createBooking).mockResolvedValue(MINE)
	vi.mocked(changeBooking).mockResolvedValue(MINE)
})

afterEach(() => {
	vi.useRealTimers()
})

describe('booking a vehicle', () => {
	/** 14:00 in Berlin is the next full hour in any zone a whole number of hours from UTC. */
	it('starts at the next full hour and ends two hours later', () => {
		const wrapper = sheet()

		expect(picker(wrapper, 'Start').props('modelValue')).toEqual(new Date((NOW + 40 * 60) * 1000))
		expect(picker(wrapper, 'End').props('modelValue')).toEqual(new Date((NOW + 160 * 60) * 1000))
	})

	/** Each end travels with the offset of its own moment, as every instant does (docs/architecture.md#time). */
	it('books the span and the purpose, each end with its offset', async () => {
		const wrapper = sheet()
		await picker(wrapper, 'Start').vm.$emit('update:modelValue', FRIDAY_FOUR)
		await picker(wrapper, 'End').vm.$emit('update:modelValue', FRIDAY_SEVEN)
		await wrapper.getComponent(NcTextField).vm.$emit('update:modelValue', 'Client visit')

		await press(wrapper, 'Book')

		expect(createBooking).toHaveBeenCalledWith('v-1', {
			starts_at: FRIDAY_FOUR.getTime() / 1000,
			starts_at_off: -FRIDAY_FOUR.getTimezoneOffset(),
			starts_at_tz: HERE,
			ends_at: FRIDAY_SEVEN.getTime() / 1000,
			ends_at_off: -FRIDAY_SEVEN.getTimezoneOffset(),
			ends_at_tz: HERE,
			purpose: 'Client visit',
			client_uuid: expect.any(String),
		})
		expect(wrapper.emitted('saved')).toEqual([[MINE]])
	})

	/**
	 * A double-booked car is what a pool exists to prevent; the sheet names whose, keeps the form.
	 */
	it('names the booking in the way and keeps what was typed', async () => {
		vi.mocked(createBooking).mockRejectedValue(new BookingConflictError('the vehicle is booked then', {
			uuid: 'b-2',
			user_id: 'anna',
			user_name: 'Anna',
			starts_at: 1790942400,
			starts_at_off: 120,
			ends_at: 1790956800,
			ends_at_off: 120,
			state: 'booked',
			approval: null,
		}))
		const wrapper = sheet()
		await wrapper.getComponent(NcTextField).vm.$emit('update:modelValue', 'Client visit')

		await press(wrapper, 'Book')

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('Booked by Anna, Fri 02/10, 14:00–18:00')
		expect(wrapper.getComponent(NcTextField).props('modelValue')).toBe('Client visit')
		expect(wrapper.emitted('saved')).toBeUndefined()
	})

	/** A request waiting for its answer holds the span all the same (docs/api.md#booking-approval). */
	it('names a request in the way as one', async () => {
		vi.mocked(createBooking).mockRejectedValue(new BookingConflictError('the vehicle is booked then', {
			uuid: 'b-2',
			user_id: 'anna',
			user_name: 'Anna',
			starts_at: 1790942400,
			starts_at_off: 120,
			ends_at: 1790956800,
			ends_at_off: 120,
			state: 'booked',
			approval: 'requested',
		}))
		const wrapper = sheet()

		await press(wrapper, 'Book')

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('Requested by Anna, Fri 02/10, 14:00–18:00')
	})

	it('says who has the car when the one in the way is out', async () => {
		vi.mocked(createBooking).mockRejectedValue(new BookingConflictError('the vehicle is booked then', {
			uuid: 'b-2',
			user_id: 'anna',
			user_name: 'Anna',
			starts_at: 1790942400,
			starts_at_off: 120,
			ends_at: 1790956800,
			ends_at_off: 120,
			state: 'out',
			approval: null,
		}))
		const wrapper = sheet()

		await press(wrapper, 'Book')

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('With Anna until Fri 02/10, 18:00')
	})

	it('says the car is still with them when the one in the way is overdue', async () => {
		vi.mocked(createBooking).mockRejectedValue(new BookingConflictError('the vehicle is still out then', {
			uuid: 'b-2',
			user_id: 'anna',
			user_name: 'Anna',
			starts_at: 1790582400,
			starts_at_off: 120,
			ends_at: 1790596800,
			ends_at_off: 120,
			state: 'out',
			approval: null,
		}))
		const wrapper = sheet()

		await press(wrapper, 'Book')

		expect(wrapper.getComponent(NcNoteCard).props('text')).toMatch(/^Still with Anna, booked Mon 28\/09, 10:00\s*–\s*14:00$/)
	})

	/** The server's words are English and name columns; a refusal the sheet knows reads as the user's. */
	it('says a refusal it knows in words, and keeps the sheet', async () => {
		vi.mocked(createBooking).mockRejectedValue(new Error('the vehicle is not in service, so it takes no booking'))
		const wrapper = sheet()

		await press(wrapper, 'Book')

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('The vehicle is not in service, so it takes no booking.')
		expect(wrapper.emitted('saved')).toBeUndefined()
	})

	it('says a refusal it does not know as it came', async () => {
		vi.mocked(createBooking).mockRejectedValue(new Error('The server answered 500'))
		const wrapper = sheet()

		await press(wrapper, 'Book')

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('The server answered 500')
	})

	/** Checked before sending, in words, rather than answered by the server in its own. */
	it('refuses an end before the start, or one gone by, without asking the server', async () => {
		const wrapper = sheet()
		await picker(wrapper, 'Start').vm.$emit('update:modelValue', FRIDAY_SEVEN)
		await picker(wrapper, 'End').vm.$emit('update:modelValue', FRIDAY_FOUR)

		await press(wrapper, 'Book')

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('The end of a booking comes after its start.')

		await picker(wrapper, 'Start').vm.$emit('update:modelValue', new Date((NOW - 3 * 3600) * 1000))
		await picker(wrapper, 'End').vm.$emit('update:modelValue', new Date((NOW - 3600) * 1000))

		await press(wrapper, 'Try again')

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('A booking ends in the future. A drive that is over is logged as a trip.')
		expect(createBooking).not.toHaveBeenCalled()
	})

	/** The server's bounds (docs/security.md), checked before sending. */
	it('refuses a span over 90 days, or an end over a year ahead, without asking the server', async () => {
		const wrapper = sheet()
		await picker(wrapper, 'Start').vm.$emit('update:modelValue', new Date(2026, 9, 3, 9, 0))
		await picker(wrapper, 'End').vm.$emit('update:modelValue', new Date(2027, 0, 1, 12, 0))

		await press(wrapper, 'Book')

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('A booking lasts 90 days at most.')

		await picker(wrapper, 'Start').vm.$emit('update:modelValue', new Date(2027, 9, 1, 9, 0))
		await picker(wrapper, 'End').vm.$emit('update:modelValue', new Date(2027, 9, 3, 9, 0))

		await press(wrapper, 'Try again')

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('A booking ends no more than a year from now.')
		expect(createBooking).not.toHaveBeenCalled()
	})

	it('says a start in the past in words', async () => {
		vi.mocked(createBooking).mockRejectedValue(new Error('starts_at is in the past'))
		const wrapper = sheet()

		await press(wrapper, 'Book')

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('A booking does not start in the past.')
	})

	/**
	 * A retry answers the booking a lost try wrote (docs/api.md#retried-creates); without the
	 * uuid it would be refused as booked by the person themselves.
	 */
	describe('whose answer was lost', () => {
		/**
		 * @param {Error} lost - what the first try got
		 * @return {Promise<import('@vue/test-utils').VueWrapper>} the sheet after the lost try
		 */
		async function lostOnce(lost) {
			vi.mocked(createBooking).mockRejectedValueOnce(lost)
			const wrapper = sheet()
			await picker(wrapper, 'Start').vm.$emit('update:modelValue', FRIDAY_FOUR)
			await picker(wrapper, 'End').vm.$emit('update:modelValue', FRIDAY_SEVEN)
			await press(wrapper, 'Book')

			return wrapper
		}

		it('names the booking before it is sent, the same on a retry', async () => {
			const wrapper = await lostOnce(new UnansweredError('The server answered 502'))

			await press(wrapper, 'Try again')

			const sent = vi.mocked(createBooking).mock.calls.map(([, fields]) => /** @type {{client_uuid: string}} */ (fields).client_uuid)
			expect(sent[0]).toMatch(/^[0-9a-f-]{36}$/)
			expect(sent[1]).toBe(sent[0])
			expect(changeBooking).not.toHaveBeenCalled()
			expect(wrapper.emitted('saved')).toEqual([[MINE]])
		})

		it('follows the answered retry with a change that carries the correction', async () => {
			const wrapper = await lostOnce(new OfflineError('No connection to the server.'))
			const later = new Date(FRIDAY_SEVEN.getTime() + 3600 * 1000)
			await picker(wrapper, 'End').vm.$emit('update:modelValue', later)

			await press(wrapper, 'Try again')

			expect(changeBooking).toHaveBeenCalledWith('v-1', MINE, expect.objectContaining({ ends_at: later.getTime() / 1000 }))
			expect(vi.mocked(changeBooking).mock.calls[0][2]).not.toHaveProperty('client_uuid')
			expect(wrapper.emitted('saved')).toEqual([[MINE]])
		})

		it('says the booking is saved already when the correction is refused', async () => {
			const wrapper = await lostOnce(new UnansweredError('The server answered 502'))
			vi.mocked(changeBooking).mockRejectedValueOnce(new Error('starts_at is in the past'))
			await wrapper.getComponent(NcTextField).vm.$emit('update:modelValue', 'Client visit')

			await press(wrapper, 'Try again')

			expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('A booking does not start in the past. This was saved already, without your last changes.')
		})

		it('says the booking is saved already when the correction clashes', async () => {
			const wrapper = await lostOnce(new UnansweredError('The server answered 502'))
			vi.mocked(changeBooking).mockRejectedValueOnce(new BookingConflictError('the vehicle is booked then', {
				uuid: 'b-2',
				user_id: 'anna',
				user_name: 'Anna',
				starts_at: 1790942400,
				starts_at_off: 120,
				ends_at: 1790956800,
				ends_at_off: 120,
				state: 'booked',
				approval: null,
			}))
			await picker(wrapper, 'End').vm.$emit('update:modelValue', new Date(FRIDAY_SEVEN.getTime() + 3600 * 1000))

			await press(wrapper, 'Try again')

			expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('Booked by Anna, Fri 02/10, 14:00–18:00 This was saved already, without your last changes.')
		})

		it('says the booking is saved already when it changed before the correction', async () => {
			const wrapper = await lostOnce(new UnansweredError('The server answered 502'))
			vi.mocked(changeBooking).mockRejectedValueOnce(new ConflictError('changed'))
			await wrapper.getComponent(NcTextField).vm.$emit('update:modelValue', 'Client visit')

			await press(wrapper, 'Try again')

			expect(wrapper.getComponent(NcNoteCard).props('text')).toMatch(/ This was saved already, without your last changes\.$/)
		})

		/** Each retry answers the row afresh, so a change made elsewhere says nothing about the try after it. */
		it('offers no Save anyway once a later try is refused for another reason', async () => {
			const wrapper = await lostOnce(new UnansweredError('The server answered 502'))
			vi.mocked(changeBooking).mockRejectedValueOnce(new ConflictError('changed'))
				.mockRejectedValueOnce(new Error('starts_at is in the past'))
			await wrapper.getComponent(NcTextField).vm.$emit('update:modelValue', 'Client visit')
			await press(wrapper, 'Try again')

			await press(wrapper, 'Save anyway')

			expect(changeBooking).toHaveBeenCalledTimes(2)
			expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('A booking does not start in the past. This was saved already, without your last changes.')
			expect(button(wrapper, 'Try again')).toBeDefined()
			expect(button(wrapper, 'Save anyway')).toBeUndefined()
		})

		it('offers no Save anyway once a later try fails its own check', async () => {
			const wrapper = await lostOnce(new UnansweredError('The server answered 502'))
			vi.mocked(changeBooking).mockRejectedValueOnce(new ConflictError('changed'))
			await wrapper.getComponent(NcTextField).vm.$emit('update:modelValue', 'Client visit')
			await press(wrapper, 'Try again')

			await picker(wrapper, 'End').vm.$emit('update:modelValue', null)
			await press(wrapper, 'Save anyway')

			expect(wrapper.getComponent(NcNoteCard).props('text')).toMatch(/^A booking needs a start and an end\./)
			expect(button(wrapper, 'Save anyway')).toBeUndefined()
		})

		/** That correction may have gone through. */
		it('claims nothing about the correction whose own answer was lost', async () => {
			const wrapper = await lostOnce(new UnansweredError('The server answered 502'))
			vi.mocked(changeBooking).mockRejectedValueOnce(new OfflineError('No connection to the server.'))
			await wrapper.getComponent(NcTextField).vm.$emit('update:modelValue', 'Client visit')

			await press(wrapper, 'Try again')

			expect(wrapper.getComponent(NcNoteCard).props('text')).not.toContain('without your last changes')
		})
	})
})

describe('booking for a driver', () => {
	/** The owner's view of a car that is shared. */
	const POOL = { ...VEHICLE, ever_granted: true, may: ['view', 'log', 'edit', 'delete', 'own', 'costs', 'take_now'] }
	const BOOKERS = [{ user_id: 'anna', display_name: 'Anna' }, { user_id: 'me', display_name: 'Maria' }, { user_id: 'ben', display_name: 'Ben' }]

	/**
	 * @param {import('@vue/test-utils').VueWrapper} wrapper - the sheet
	 * @return {any} the For field, or undefined
	 */
	function whom(wrapper) {
		return wrapper.findAllComponents(NcSelect).find((/** @type {any} */ one) => one.props('inputLabel') === 'For')
	}

	beforeEach(() => {
		vi.mocked(listBookers).mockResolvedValue(BOOKERS)
	})

	it('offers the approver of a shared car Me first, then whoever else may book it', async () => {
		const wrapper = sheet(null, POOL)
		await flushPromises()

		expect(whom(wrapper).props('options').map((/** @type {any} */ one) => one.label)).toEqual(['Me', 'Anna', 'Ben'])
		expect(whom(wrapper).props('modelValue').label).toBe('Me')
		expect(listBookers).toHaveBeenCalledWith('v-1')
	})

	it('books for the driver chosen, and for the session without a name', async () => {
		const wrapper = sheet(null, POOL)
		await flushPromises()

		await press(wrapper, 'Book')
		await whom(wrapper).vm.$emit('update:modelValue', whom(wrapper).props('options')[2])
		await press(wrapper, 'Book')

		expect(vi.mocked(createBooking).mock.calls[0][1]).not.toHaveProperty('user_id')
		expect(vi.mocked(createBooking).mock.calls[1][1]).toMatchObject({ user_id: 'ben' })
	})

	it('asks nobody whom to book for where only the session may', async () => {
		vi.mocked(listBookers).mockResolvedValue([{ user_id: 'me', display_name: 'Maria' }])
		const wrapper = sheet(null, POOL)
		await flushPromises()

		expect(whom(wrapper)).toBeUndefined()
	})

	it('offers no choice to a driver, on a car never shared, or on a change', async () => {
		const driver = sheet(null, { ...POOL, may: ['view', 'log', 'take_now'] })
		const alone = sheet(null, { ...POOL, ever_granted: false })
		const change = sheet(MINE, POOL)
		await flushPromises()

		expect([whom(driver), whom(alone), whom(change)]).toEqual([undefined, undefined, undefined])
		expect(listBookers).not.toHaveBeenCalled()
	})

	/** A change keeps whom a booking is for, so the person a lost try named stays. */
	it('keeps whom it is for until a save goes through, and says why', async () => {
		vi.mocked(createBooking).mockRejectedValueOnce(new UnansweredError('The server answered 502'))
		const wrapper = sheet(null, POOL)
		await flushPromises()
		await whom(wrapper).vm.$emit('update:modelValue', whom(wrapper).props('options')[2])

		await press(wrapper, 'Book')

		expect(whom(wrapper).props('disabled')).toBe(true)
		expect(wrapper.text()).toContain('The last save may have gone through, so whom it is for stays until a save succeeds.')
	})

	it('says the list could not be read, and books for the session', async () => {
		vi.mocked(listBookers).mockRejectedValue(new Error('the server went away'))
		const wrapper = sheet(null, POOL)
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('The list could not be read: the server went away')
		expect(whom(wrapper)).toBeUndefined()
	})
})

describe('changing a booking', () => {
	it('opens on the booking and writes it back under its token', async () => {
		const wrapper = sheet(MINE)

		expect(picker(wrapper, 'Start').props('modelValue')).toEqual(FRIDAY_FOUR)
		expect(picker(wrapper, 'End').props('modelValue')).toEqual(FRIDAY_SEVEN)
		expect(wrapper.getComponent(NcTextField).props('modelValue')).toBe('Client visit')

		await press(wrapper, 'Save')

		expect(changeBooking).toHaveBeenCalledWith('v-1', MINE, expect.objectContaining({ purpose: 'Client visit', starts_at: MINE.starts_at }))
		expect(wrapper.emitted('saved')).toEqual([[MINE]])
	})

	/**
	 * As every sheet does (docs/ui.md#the-entry-sheet-in-detail): what is on screen wins, once the
	 * person has been told.
	 */
	it('says it moved on, and the next save writes over it at the token read back', async () => {
		vi.mocked(changeBooking).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		vi.mocked(listBookings).mockResolvedValue([{ ...MINE, updated_at: 1790000999 }])
		const wrapper = sheet(MINE)

		await press(wrapper, 'Save')
		expect(wrapper.getComponent(NcNoteCard).props('type')).toBe('warning')

		await press(wrapper, 'Save anyway')

		expect(changeBooking).toHaveBeenLastCalledWith('v-1', expect.objectContaining({ updated_at: 1790000999 }), expect.anything())
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	/** Its lost try moved the token the retry carried (docs/ui.md#the-entry-sheet-in-detail). */
	it.each([
		['takes the change as saved when the booking read back holds it', 'Workshop', 1],
		['still offers to save anyway when the booking read back holds somebody else\'s', 'Errand', 0],
	])('%s, after a lost answer', async (title, stored, saved) => {
		vi.mocked(changeBooking)
			.mockRejectedValueOnce(new OfflineError('offline'))
			.mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		vi.mocked(listBookings).mockResolvedValue([{ ...MINE, purpose: stored, updated_at: 1790000999 }])
		const wrapper = sheet(MINE)
		await wrapper.getComponent(NcTextField).vm.$emit('update:modelValue', 'Workshop')

		await press(wrapper, 'Save')
		await press(wrapper, 'Try again')

		expect(changeBooking).toHaveBeenCalledTimes(2)
		// The list starts a week back by default; a booking running longer started before.
		expect(listBookings).toHaveBeenCalledWith('v-1', { from: MINE.starts_at })
		expect(wrapper.emitted('saved') ?? []).toHaveLength(saved)
		expect(button(wrapper, 'Save anyway') === undefined).toBe(saved === 1)
	})

	/** The booker answers a question by changing the booking (docs/api.md#booking-approval). */
	it('shows the booker the question, and that saving answers it', () => {
		const wrapper = sheet({ ...MINE, approval: 'asked', approval_comment: 'Could you take the van?' })

		const cards = wrapper.findAllComponents(NcNoteCard).map((card) => [card.props('heading'), card.props('text')])
		expect(cards).toEqual([['Question: Could you take the van?', 'Saving a change answers the question, and the booking waits for approval again.']])
	})

	it('shows the hint without a question, and nothing to anyone but the booker', () => {
		const asked = { ...MINE, approval: 'asked', approval_comment: null }
		expect(sheet(asked).findAllComponents(NcNoteCard).map((card) => [card.props('heading'), card.props('text')]))
			.toEqual([[undefined, 'Saving a change answers the question, and the booking waits for approval again.']])

		expect(sheet({ ...asked, user_id: 'ben' }).findAllComponents(NcNoteCard)).toHaveLength(0)
		expect(sheet({ ...MINE, approval: 'requested' }).findAllComponents(NcNoteCard)).toHaveLength(0)
	})

	/** Answered meanwhile, a save answers nothing more, and the sheet says so no longer. */
	it('drops the hint once the booking read back is no longer asked', async () => {
		const asked = { ...MINE, approval: 'asked', approval_comment: 'Why?' }
		vi.mocked(changeBooking).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		vi.mocked(listBookings).mockResolvedValue([{ ...asked, approval: 'approved', updated_at: 1790000999 }])
		const wrapper = sheet(asked)

		await press(wrapper, 'Save')
		vi.mocked(changeBooking).mockReturnValueOnce(new Promise(() => {}))
		await press(wrapper, 'Save anyway')

		expect(wrapper.findAllComponents(NcNoteCard).filter((card) => card.props('type') === 'info')).toHaveLength(0)
	})

	/** BookingService keeps a span that predates its bounds, so the sheet sends it too. */
	it('keeps a span longer than the bounds allow when only the purpose changes', async () => {
		const long = { ...MINE, ends_at: MINE.starts_at + 120 * 86400 }
		const wrapper = sheet(long)
		await wrapper.getComponent(NcTextField).vm.$emit('update:modelValue', 'Season')

		await press(wrapper, 'Save')

		expect(changeBooking).toHaveBeenCalledWith('v-1', long, expect.objectContaining({ purpose: 'Season', ends_at: long.ends_at }))

		await picker(wrapper, 'End').vm.$emit('update:modelValue', new Date(picker(wrapper, 'End').props('modelValue').getTime() + 3600 * 1000))
		await press(wrapper, 'Save')

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('A booking lasts 90 days at most.')
		expect(changeBooking).toHaveBeenCalledTimes(1)
	})

	/** Each end lives in the offset it was planned at (docs/architecture.md#time), not the browser's. */
	describe('planned in another time zone', () => {
		inZone('Europe/Berlin')

		const LISBON = { ...MINE, starts_at_off: 0, ends_at_off: 0 }

		it('shows each end at its own clock, and keeps its offset when only the purpose changes', async () => {
			const wrapper = sheet(LISBON)
			// 14:00 and 17:30 in Lisbon.
			expect(picker(wrapper, 'Start').props('modelValue').getHours()).toBe(14)
			expect(picker(wrapper, 'End').props('modelValue').getHours()).toBe(17)
			await wrapper.getComponent(NcTextField).vm.$emit('update:modelValue', 'Season')

			await press(wrapper, 'Save')

			expect(changeBooking).toHaveBeenCalledWith('v-1', LISBON, expect.objectContaining({ starts_at: LISBON.starts_at, starts_at_off: 0, ends_at: LISBON.ends_at, ends_at_off: 0 }))
		})

		it('reads an end the editor moved at that end\'s offset', async () => {
			const wrapper = sheet(LISBON)
			await picker(wrapper, 'End').vm.$emit('update:modelValue', new Date(2026, 9, 2, 18, 30))

			await press(wrapper, 'Save')

			// 18:30 at offset 0.
			expect(changeBooking).toHaveBeenCalledWith('v-1', LISBON, expect.objectContaining({ ends_at: LISBON.ends_at + 3600, ends_at_off: 0 }))
		})

		/** Planned in Lisbon's summer time, and moved past the night it ends. */
		it('moves an end by the summer time of the zone it was planned in', async () => {
			const zoned = { ...MINE, starts_at_off: 60, starts_at_tz: 'Europe/Lisbon', ends_at_off: 60, ends_at_tz: 'Europe/Lisbon' }
			const wrapper = sheet(zoned)
			await picker(wrapper, 'End').vm.$emit('update:modelValue', new Date(2026, 9, 27, 18, 0))

			await press(wrapper, 'Save')

			// 27 October, 18:00 in Lisbon, at +0.
			expect(changeBooking).toHaveBeenCalledWith('v-1', zoned, expect.objectContaining({
				starts_at: zoned.starts_at,
				starts_at_off: 60,
				starts_at_tz: 'Europe/Lisbon',
				ends_at: 1793124000,
				ends_at_off: 0,
				ends_at_tz: 'Europe/Lisbon',
			}))
		})
	})
})

describe('closing the sheet', () => {
	it('closes on Esc and on Cancel', async () => {
		const wrapper = sheet()

		await wrapper.find('.sheet').trigger('keydown.esc')
		await press(wrapper, 'Cancel')

		expect(wrapper.emitted('close')).toHaveLength(2)
	})

	/** Esc in a date field belongs to the picker the browser opened (VehicleSheet.vue says why). */
	it('stays open on Esc in a date field', async () => {
		const wrapper = sheet()

		await picker(wrapper, 'Start').trigger('keydown.esc')
		await picker(wrapper, 'End').trigger('keydown.esc')

		expect(wrapper.emitted('close')).toBeUndefined()
	})

	it('stays open while a save is in flight', async () => {
		vi.mocked(createBooking).mockReturnValue(new Promise(() => {}))
		const wrapper = sheet()

		await press(wrapper, 'Book')
		await wrapper.find('.sheet').trigger('keydown.esc')

		expect(wrapper.emitted('close')).toBeUndefined()
	})
})

describe('on a vehicle out of use', () => {
	const DEFECTIVE = { ...VEHICLE, status: { outage: 'o-1', value: 'defective', expected_back: null, note: null } }
	/** Expected back on the Saturday, the day after now. */
	const WORKSHOP = { ...VEHICLE, status: { outage: 'o-1', value: 'workshop', expected_back: '2026-10-03', note: null } }

	/**
	 * @param {import('@vue/test-utils').VueWrapper} wrapper - the sheet
	 * @return {boolean} it warns
	 */
	function warns(wrapper) {
		return /** @type {any} */ (wrapper.getComponent(StatusWarning)).props('shown')
	}

	it('warns, and books all the same', async () => {
		const wrapper = sheet(null, DEFECTIVE)

		expect(warns(wrapper)).toBe(true)
		await press(wrapper, 'Book')

		expect(wrapper.emitted('saved')).toEqual([[MINE]])
	})

	it('does not warn on a ready vehicle', () => {
		expect(warns(sheet())).toBe(false)
	})

	describe('with a day it is expected back', () => {
		inZone('Europe/Berlin')

		it('follows the start as it moves past that day and back', async () => {
			const wrapper = sheet(null, WORKSHOP)
			expect(warns(wrapper)).toBe(true)

			await picker(wrapper, 'Start').vm.$emit('update:modelValue', new Date(2026, 9, 4, 8, 0))
			expect(warns(wrapper)).toBe(false)
			await picker(wrapper, 'Start').vm.$emit('update:modelValue', new Date(2026, 9, 3, 23, 0))
			expect(warns(wrapper)).toBe(true)
			await picker(wrapper, 'Start').vm.$emit('update:modelValue', null)
			expect(warns(wrapper)).toBe(false)
		})

		/** A year typed by keyboard passes through 0002, 0020 and 0202, all before that day. */
		it('does not warn of a year that is only half typed', async () => {
			const wrapper = sheet(null, WORKSHOP)
			const typed = new Date(2026, 9, 4, 8, 0)
			typed.setFullYear(202)

			await picker(wrapper, 'Start').vm.$emit('update:modelValue', typed)

			expect(warns(wrapper)).toBe(false)
		})

		/** 23:30 on the Saturday in New York is the Sunday in Berlin. */
		it('reads the start of a booking being moved at the offset it was planned at', async () => {
			const there = { ...MINE, starts_at: Date.UTC(2026, 9, 4, 3, 30) / 1000, starts_at_off: -240, ends_at: Date.UTC(2026, 9, 4, 6) / 1000, ends_at_off: -240 }
			const wrapper = sheet(there, WORKSHOP)
			expect(warns(wrapper)).toBe(true)

			await picker(wrapper, 'Start').vm.$emit('update:modelValue', new Date(2026, 9, 4, 0, 30))
			expect(warns(wrapper)).toBe(false)
		})
	})
})
