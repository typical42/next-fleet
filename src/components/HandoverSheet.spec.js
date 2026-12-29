/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { useVehiclesStore } from '../store/index.js'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { BookingConflictError, changeBooking, checkIn, checkOut, ConflictError, createBooking, getVehicle, listBookings, OfflineError, RefusedError, UnansweredError, UnitsChangedError } from '../services/api.js'
import HandoverSheet from './HandoverSheet.vue'
import StatusWarning from './StatusWarning.vue'

vi.mock('../services/api.js', async (original) => ({
	...await original(),
	changeBooking: vi.fn(),
	checkIn: vi.fn(),
	checkOut: vi.fn(),
	createBooking: vi.fn(),
	getVehicle: vi.fn(),
	listBookings: vi.fn(),
}))

vi.mock('@nextcloud/l10n', async (original) => ({
	...await original(),
	getCanonicalLocale: () => 'en-GB',
}))

vi.mock('@nextcloud/auth', async (original) => ({
	...await original(),
	getCurrentUser: () => ({ uid: 'me' }),
}))

const VEHICLE = { uuid: 'v-1', updated_at: 1700000000, plate: 'B-XY 123', lifecycle: 'active', odo_value: 52000, odo_unit: 'km', may: ['view', 'log', 'take_now'] }

/** A driver's bookings on it wait for an answer. */
const APPROVAL = { ...VEHICLE, booking_approval: true }

/** The same, for a driver whose Take it now the owner blocked. */
const BLOCKED = { ...APPROVAL, may: ['view', 'log'] }

/** Built from a local wall clock, so the expectations hold in whatever zone the run is in. */
const FRIDAY_ONE_TWENTY = new Date(2026, 9, 2, 13, 20)
/** The browser's zone, which a handover is stated in. */
const HERE = Intl.DateTimeFormat().resolvedOptions().timeZone

/** @type {import('../services/api.types.js').Booking} */
const MINE = /** @type {any} */ ({
	uuid: 'b-1',
	updated_at: 1790000000,
	user_id: 'me',
	user_name: 'Me',
	starts_at: new Date(2026, 9, 2, 14, 0).getTime() / 1000,
	starts_at_off: 120,
	ends_at: new Date(2026, 9, 2, 18, 0).getTime() / 1000,
	ends_at_off: 120,
	purpose: 'Client visit',
	state: 'booked',
	out_odo: null,
	flags: [],
	may: ['edit', 'cancel', 'check_out'],
})

/**
 * Anna's, Friday 10:00–12:00 in Berlin, as a 409 names it.
 *
 * @type {import('../services/api.types.js').BookingHeld}
 */
const ANNAS = { uuid: 'b-2', user_id: 'anna', user_name: 'Anna', starts_at: Date.UTC(2026, 9, 2, 8) / 1000, starts_at_off: 120, ends_at: Date.UTC(2026, 9, 2, 10) / 1000, ends_at_off: 120, state: 'booked', approval: null }

/**
 * @param {object|null} [booking] - the booking the car is taken or given back under, or none to take it now
 * @param {number|null} [lastIn] - the counter the car last came back at
 * @param {object} [vehicle] - the vehicle it is
 * @return {import('@vue/test-utils').VueWrapper} the sheet
 */
function sheet(booking = MINE, lastIn = null, vehicle = VEHICLE) {
	return shallowMount(HandoverSheet, {
		props: { vehicle, booking, lastIn },
		global: {
			renderStubDefaultSlot: true,
			stubs: { NcDialog: { props: ['name'], template: '<div class="dialog"><h2>{{ name }}</h2><slot /><slot name="actions" /></div>' } },
		},
	})
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the sheet
 * @param {string} label - the field's label
 * @return {any} the field
 */
function field(wrapper, label) {
	return wrapper.findAllComponents(NcTextField).find((one) => one.props('label') === label)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the sheet
 * @param {string} text - the button's words
 * @return {any} the button
 */
function button(wrapper, text) {
	return wrapper.findAllComponents(NcButton).find((one) => one.text() === text)
}

beforeEach(() => {
	setActivePinia(createPinia())
	vi.resetAllMocks()
	vi.useFakeTimers({ toFake: ['Date'] })
	vi.setSystemTime(FRIDAY_ONE_TWENTY)
})

afterEach(() => {
	vi.useRealTimers()
})

describe('taking the car', () => {
	it('prefills the counter from the vehicle and checks out with what was stated', async () => {
		const out = { ...MINE, state: /** @type {const} */ ('out') }
		vi.mocked(checkOut).mockResolvedValue(out)
		const wrapper = sheet()

		expect(field(wrapper, 'Counter reading (km)').props('modelValue')).toBe('52000')
		await field(wrapper, 'Counter reading (km)').vm.$emit('update:modelValue', '52140')
		await field(wrapper, 'Tank or battery (%)').vm.$emit('update:modelValue', '80')
		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()

		expect(checkOut).toHaveBeenCalledWith('v-1', MINE, { odo: 52140, level: 80, at_off: -FRIDAY_ONE_TWENTY.getTimezoneOffset(), at_tz: HERE, units: { odo_unit: 'km' } })
		expect(wrapper.emitted('saved')).toEqual([[out]])
	})

	/** The counter stated is a value in the counter unit, which ends a unit change's undo (store.measured()). */
	it('ends the undo of a unit change with the counter it states', async () => {
		vi.mocked(checkOut).mockResolvedValue({ ...MINE, state: /** @type {const} */ ('out') })
		useVehiclesStore().offer = { kind: 'units', vehicle: 'v-1', change: 41 }
		const wrapper = sheet()

		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()

		expect(useVehiclesStore().offer).toBeNull()
	})

	/** The owner or a manager taking someone else's booking is not the one who drives. */
	it('hands the car over to the booker on someone else\'s booking', async () => {
		const annas = { ...MINE, user_id: 'anna', user_name: 'Anna' }
		vi.mocked(checkOut).mockResolvedValue({ ...annas, state: /** @type {const} */ ('out') })
		const wrapper = sheet(annas)

		expect(wrapper.get('h2').text()).toBe('Hand over to Anna')
		await button(wrapper, 'Hand over to Anna').vm.$emit('click')
		await flushPromises()

		expect(checkOut).toHaveBeenCalledWith('v-1', annas, expect.anything())
		expect(sheet().get('h2').text()).toBe('Take the car')
		expect(sheet(null).get('h2').text()).toBe('Take the car')
	})

	it('prefills the larger of the vehicle\'s counter and the one the car last came back at', () => {
		expect(field(sheet(MINE, 52140), 'Counter reading (km)').props('modelValue')).toBe('52140')
		expect(field(sheet(MINE, 51000), 'Counter reading (km)').props('modelValue')).toBe('52000')
	})

	describe('when the units changed meanwhile', () => {
		/** The last return, whose counter the conversion moved with the vehicle's. */
		const RETURNED = /** @type {any} */ ({ ...MINE, uuid: 'b-0', state: 'returned', trip_uuid: null, in_odo: 32398, in_at: FRIDAY_ONE_TWENTY.getTime() / 1000 - 3600 })

		beforeEach(() => {
			vi.mocked(checkOut).mockRejectedValueOnce(new UnitsChangedError('The units of the vehicle changed since you read it'))
			vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...VEHICLE, odo_unit: 'mi', odo_value: 32311 }))
			vi.mocked(listBookings).mockResolvedValue([RETURNED])
		})

		/** 52 140 km sent as miles would put the car 32 000 miles on; the sheet filled it in, so it reads it again. */
		it('fills in again the counter nobody changed, in the unit read again', async () => {
			vi.mocked(checkOut).mockResolvedValueOnce({ ...MINE, state: /** @type {const} */ ('out') })
			const wrapper = sheet(MINE, 52140)

			await button(wrapper, 'Take the car').vm.$emit('click')
			await flushPromises()

			expect(listBookings).toHaveBeenCalledWith('v-1')
			expect(field(wrapper, 'Counter reading (mi)').props('modelValue')).toBe('32398')
			await button(wrapper, 'Take the car').vm.$emit('click')
			await flushPromises()

			expect(checkOut).toHaveBeenLastCalledWith('v-1', MINE, expect.objectContaining({ odo: 32398, units: { odo_unit: 'mi' } }))
		})

		it('keeps a counter the driver typed, for them to check', async () => {
			const wrapper = sheet()

			await field(wrapper, 'Counter reading (km)').vm.$emit('update:modelValue', '52140')
			await button(wrapper, 'Take the car').vm.$emit('click')
			await flushPromises()

			expect(field(wrapper, 'Counter reading (mi)').props('modelValue')).toBe('52140')
		})

		/** Its counter would stay in the old unit; sent under the old one, the server refuses it again. */
		it.each([
			['the bookings', () => vi.mocked(listBookings).mockRejectedValue(new OfflineError('offline'))],
			['the vehicle', () => vi.mocked(getVehicle).mockRejectedValue(new OfflineError('offline'))],
		])('stays on the old units when %s cannot be read', async (what, fail) => {
			fail()
			const wrapper = sheet()

			await button(wrapper, 'Take the car').vm.$emit('click')
			await flushPromises()
			await button(wrapper, 'Take the car').vm.$emit('click')
			await flushPromises()

			expect(field(wrapper, 'Counter reading (km)').props('modelValue')).toBe('52000')
			expect(checkOut).toHaveBeenLastCalledWith('v-1', MINE, expect.objectContaining({ odo: 52000, units: { odo_unit: 'km' } }))
		})
	})

	/** The refusal names whose the car is, so the driver knows whom to ask, and the form stays. */
	it('says the car is still with someone, and keeps the values', async () => {
		vi.mocked(checkOut).mockRejectedValue(new BookingConflictError('the vehicle is still out', { ...ANNAS, state: /** @type {const} */ ('out') }))
		const wrapper = sheet()

		await field(wrapper, 'Counter reading (km)').vm.$emit('update:modelValue', '52140')
		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('Still with Anna, booked Fri 02/10, 10:00–12:00')
		expect(field(wrapper, 'Counter reading (km)').props('modelValue')).toBe('52140')
		expect(wrapper.emitted('saved')).toBeUndefined()
	})

	/** Taking it early claims the hours before the start, which someone else may hold. */
	it('says who holds the hours before the start', async () => {
		vi.mocked(checkOut).mockRejectedValue(new BookingConflictError('the vehicle is booked until then', ANNAS))
		const wrapper = sheet()

		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('Booked by Anna, Fri 02/10, 10:00–12:00')
	})

	it('refuses a counter that is not one, and a level over 100', async () => {
		const wrapper = sheet()

		await field(wrapper, 'Counter reading (km)').vm.$emit('update:modelValue', '7,2')
		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()
		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('That is not a counter reading.')

		await field(wrapper, 'Counter reading (km)').vm.$emit('update:modelValue', '52140')
		await field(wrapper, 'Tank or battery (%)').vm.$emit('update:modelValue', '120')
		await button(wrapper, 'Try again').vm.$emit('click')
		await flushPromises()
		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('The tank or battery is a percentage, 0 to 100.')

		expect(checkOut).not.toHaveBeenCalled()
	})

	/** The server's words are English and name columns; a refusal the sheet knows reads as the user's. */
	it('says a refusal it knows in words', async () => {
		vi.mocked(checkOut).mockRejectedValue(new Error('the booking is over, so the car is no longer taken under it'))
		const wrapper = sheet()

		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('The booking is over, so the car is no longer taken under it.')
	})

	describe('after a lost answer', () => {
		const TAKEN = new RefusedError('only a booking not yet taken changes, is cancelled or is checked out', '')

		/**
		 * @param {import('@vue/test-utils').VueWrapper} wrapper - the sheet
		 * @return {Promise<void>} when the car was taken twice, the first answer lost
		 */
		async function takeTwice(wrapper) {
			await field(wrapper, 'Counter reading (km)').vm.$emit('update:modelValue', '52140')
			await button(wrapper, 'Take the car').vm.$emit('click')
			await flushPromises()
			await button(wrapper, 'Try again').vm.$emit('click')
			await flushPromises()
		}

		/** The retry carries the token the lost try moved, so the server answers 412 before the state. */
		it('takes the check-out the lost try made as the answer', async () => {
			const out = /** @type {any} */ ({ ...MINE, state: 'out', out_odo: 52140, out_level: null, out_notes: null, out_by: 'me' })
			vi.mocked(checkOut).mockRejectedValueOnce(new UnansweredError('The server answered 502')).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
			vi.mocked(listBookings).mockResolvedValue([out])
			useVehiclesStore().offer = { kind: 'units', vehicle: 'v-1', change: 41 }
			const wrapper = sheet()

			await takeTwice(wrapper)

			expect(listBookings).toHaveBeenCalledWith('v-1', { from: MINE.starts_at })
			expect(wrapper.emitted('saved')).toEqual([[out]])
			expect(useVehiclesStore().offer).toBeNull()
		})

		/** Who handed it over says so, not the values: the counter may have been converted since. */
		it('takes the check-out the lost try made as the answer when the state refuses the retry', async () => {
			const out = /** @type {any} */ ({ ...MINE, state: 'out', out_odo: 32397, out_level: null, out_notes: null, out_by: 'me' })
			vi.mocked(checkOut).mockRejectedValueOnce(new UnansweredError('The server answered 502')).mockRejectedValueOnce(TAKEN)
			vi.mocked(listBookings).mockResolvedValue([out])
			const wrapper = sheet()

			await takeTwice(wrapper)

			expect(wrapper.emitted('saved')).toEqual([[out]])
		})

		it('says the booking was taken meanwhile when somebody else took the car with the same counter', async () => {
			vi.mocked(checkOut).mockRejectedValueOnce(new UnansweredError('The server answered 502')).mockRejectedValueOnce(TAKEN)
			const out = /** @type {any} */ ({ ...MINE, state: 'out', out_odo: 52140, out_level: null, out_notes: null, out_by: 'anna' })
			vi.mocked(listBookings).mockResolvedValue([out])
			const wrapper = sheet()

			await takeTwice(wrapper)

			expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('This booking was taken, returned or cancelled meanwhile.')
			expect(wrapper.emitted('saved')).toBeUndefined()
		})
	})

	/** Somebody changed the booking since the sheet read it: the next try goes under the booking read again. */
	it('reads the booking again on a 412, says it changed, and tries again under the token read', async () => {
		const read = { ...MINE, updated_at: MINE.updated_at + 5, purpose: 'Site visit' }
		const out = { ...read, state: /** @type {const} */ ('out') }
		vi.mocked(checkOut).mockRejectedValueOnce(new ConflictError('Changed since you read it')).mockResolvedValueOnce(out)
		vi.mocked(listBookings).mockResolvedValue([read])
		const wrapper = sheet()

		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('This was changed somewhere else meanwhile.')
		expect(wrapper.emitted('saved')).toBeUndefined()

		await button(wrapper, 'Try again').vm.$emit('click')
		await flushPromises()

		expect(checkOut).toHaveBeenLastCalledWith('v-1', read, expect.objectContaining({ odo: 52000 }))
		expect(wrapper.emitted('saved')).toEqual([[out]])
	})

	it('says a note over the bound in words', async () => {
		vi.mocked(checkOut).mockRejectedValue(new Error('notes is longer than 10000 characters'))
		const wrapper = sheet()

		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('The note is longer than 10,000 characters.')
	})

	/**
	 * Taken now, the booking would stand and the list hear "taken" before the check-out refused the
	 * note. The bound counts characters of the trimmed note, as the server's Field::read() does,
	 * not UTF-16 units.
	 */
	it('refuses a note over the bound before it books', async () => {
		const wrapper = sheet(null)

		await wrapper.getComponent(NcTextArea).vm.$emit('update:modelValue', 'x'.repeat(10001))
		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()
		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('The note is longer than 10,000 characters.')
		expect(createBooking).not.toHaveBeenCalled()

		vi.mocked(createBooking).mockRejectedValue(new Error('The server answered 500'))
		await wrapper.getComponent(NcTextArea).vm.$emit('update:modelValue', '🚗'.repeat(10000))
		await button(wrapper, 'Try again').vm.$emit('click')
		await flushPromises()
		expect(createBooking).toHaveBeenCalledTimes(1)

		await wrapper.getComponent(NcTextArea).vm.$emit('update:modelValue', `${'x'.repeat(10000)}\n`)
		await button(wrapper, 'Try again').vm.$emit('click')
		await flushPromises()
		expect(createBooking).toHaveBeenCalledTimes(2)
	})
})

describe('giving the car back', () => {
	const OUT = { ...MINE, state: /** @type {const} */ ('out'), out_odo: 52140, may: ['check_in'] }

	it('asks for the counter of a vehicle in miles in miles', () => {
		const wrapper = sheet(OUT, null, { ...VEHICLE, odo_unit: 'mi' })

		expect(field(wrapper, 'Counter reading (mi)').props('helperText')).toBe('Taken at 52,140 mi')
	})

	it('asks for the counter afresh, names the one it was taken at, and checks in with the note', async () => {
		const answer = /** @type {any} */ ({ ...OUT, state: 'returned', trip_draft: {} })
		vi.mocked(checkIn).mockResolvedValue(answer)
		const wrapper = sheet(OUT)

		expect(field(wrapper, 'Counter reading (km)').props('modelValue')).toBe('')
		expect(field(wrapper, 'Counter reading (km)').props('helperText')).toBe('Taken at 52,140 km')
		await field(wrapper, 'Counter reading (km)').vm.$emit('update:modelValue', '52310')
		await wrapper.getComponent(NcTextArea).vm.$emit('update:modelValue', 'Wiper fluid low')
		await button(wrapper, 'Return the car').vm.$emit('click')
		await flushPromises()

		expect(checkIn).toHaveBeenCalledWith('v-1', OUT, { odo: 52310, notes: 'Wiper fluid low', at_off: -FRIDAY_ONE_TWENTY.getTimezoneOffset(), at_tz: HERE, units: { odo_unit: 'km' } })
		expect(wrapper.emitted('saved')).toEqual([[answer]])
	})

	/**
	 * 52 310 typed as kilometres is not 52 310 miles. The sheet keeps the number for the driver to
	 * check against the unit the vehicle now counts in, and sends nothing until they do.
	 */
	it('keeps the counter and reads the vehicle again when its units changed meanwhile', async () => {
		vi.mocked(checkIn).mockRejectedValueOnce(new UnitsChangedError('The units of the vehicle changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...VEHICLE, odo_unit: 'mi', odo_value: 32505 }))
		const answer = /** @type {any} */ ({ ...OUT, state: 'returned', trip_draft: {} })
		vi.mocked(checkIn).mockResolvedValueOnce(answer)
		const wrapper = sheet(OUT)

		await field(wrapper, 'Counter reading (km)').vm.$emit('update:modelValue', '52310')
		await button(wrapper, 'Return the car').vm.$emit('click')
		await flushPromises()

		expect(getVehicle).toHaveBeenCalledWith('v-1')
		expect(wrapper.getComponent(NcNoteCard).props()).toMatchObject({ type: 'warning', text: 'The units of this vehicle changed while you had this open. Check the numbers before you save again.' })
		expect(field(wrapper, 'Counter reading (mi)').props('modelValue')).toBe('52310')
		// The booking's counter was converted too, but the sheet holds the copy it opened on.
		expect(field(wrapper, 'Counter reading (mi)').props('helperText')).toBe('')
		expect(checkIn).toHaveBeenCalledTimes(1)
		expect(wrapper.emitted('saved')).toBeUndefined()

		await field(wrapper, 'Counter reading (mi)').vm.$emit('update:modelValue', '32505')
		await button(wrapper, 'Return the car').vm.$emit('click')
		await flushPromises()

		expect(checkIn).toHaveBeenLastCalledWith('v-1', OUT, expect.objectContaining({ odo: 32505, units: { odo_unit: 'mi' } }))
		expect(wrapper.emitted('saved')).toEqual([[answer]])
	})

	describe('after a lost answer', () => {
		const NOT_OUT = new RefusedError('only a booking whose car is out is checked in', '')

		/**
		 * @param {import('@vue/test-utils').VueWrapper} wrapper - the sheet
		 * @return {Promise<void>} when the car was given back twice, the first answer lost
		 */
		async function returnTwice(wrapper) {
			await field(wrapper, 'Counter reading (km)').vm.$emit('update:modelValue', '52310')
			await wrapper.getComponent(NcTextArea).vm.$emit('update:modelValue', ' Wiper fluid low ')
			await button(wrapper, 'Return the car').vm.$emit('click')
			await flushPromises()
			await button(wrapper, 'Try again').vm.$emit('click')
			await flushPromises()
		}

		it('takes the return the lost try made as the answer, and asks for the trip', async () => {
			const returned = /** @type {any} */ ({ ...OUT, state: 'returned', in_odo: 52310, in_level: null, in_notes: 'Wiper fluid low', in_by: 'me', trip_draft: {}, may: ['log_trip'] })
			vi.mocked(checkIn).mockRejectedValueOnce(new UnansweredError('The server answered 502')).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
			vi.mocked(listBookings).mockResolvedValue([returned])
			const wrapper = sheet(OUT)

			await returnTwice(wrapper)

			expect(listBookings).toHaveBeenCalledWith('v-1', { from: OUT.starts_at })
			expect(wrapper.findComponent(NcNoteCard).exists()).toBe(false)
			expect(wrapper.emitted('saved')).toEqual([[returned]])
		})

		/**
		 * The unit change converted the counter the lost try stated and moved the booking's token, so
		 * the retry is refused for the units first and then for the token.
		 */
		it('takes the return the lost try made as the answer though the units changed between the tries', async () => {
			const returned = /** @type {any} */ ({ ...OUT, state: 'returned', in_odo: 32505, in_level: null, in_notes: 'Wiper fluid low', in_by: 'me', trip_draft: {}, may: ['log_trip'] })
			vi.mocked(checkIn)
				.mockRejectedValueOnce(new UnansweredError('The server answered 502'))
				.mockRejectedValueOnce(new UnitsChangedError('The units of the vehicle changed since you read it'))
				.mockRejectedValueOnce(NOT_OUT)
			vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...VEHICLE, odo_unit: 'mi', odo_value: 32505 }))
			vi.mocked(listBookings).mockResolvedValue([returned])
			const wrapper = sheet(OUT)

			await returnTwice(wrapper)
			await field(wrapper, 'Counter reading (mi)').vm.$emit('update:modelValue', '32505')
			await button(wrapper, 'Return the car').vm.$emit('click')
			await flushPromises()

			expect(checkIn).toHaveBeenLastCalledWith('v-1', returned, expect.objectContaining({ odo: 32505 }))
			expect(wrapper.emitted('saved')).toEqual([[returned]])
		})

		/** No route edits a handover; the trip it asks for takes the corrected counter. */
		it('takes the return the lost try made though the counter was corrected since', async () => {
			const returned = /** @type {any} */ ({ ...OUT, state: 'returned', in_odo: 52310, in_level: null, in_notes: 'Wiper fluid low', in_by: 'me', trip_draft: {}, may: ['log_trip'] })
			vi.mocked(checkIn).mockRejectedValueOnce(new UnansweredError('The server answered 502')).mockRejectedValueOnce(NOT_OUT)
			vi.mocked(listBookings).mockResolvedValue([returned])
			const wrapper = sheet(OUT)

			await field(wrapper, 'Counter reading (km)').vm.$emit('update:modelValue', '52310')
			await wrapper.getComponent(NcTextArea).vm.$emit('update:modelValue', 'Wiper fluid low')
			await button(wrapper, 'Return the car').vm.$emit('click')
			await flushPromises()
			await field(wrapper, 'Counter reading (km)').vm.$emit('update:modelValue', '52301')
			await button(wrapper, 'Try again').vm.$emit('click')
			await flushPromises()

			expect(wrapper.emitted('saved')).toEqual([[returned]])
		})

		it('says the car is not out when somebody else gave it back with the same counter', async () => {
			const returned = /** @type {any} */ ({ ...OUT, state: 'returned', in_odo: 52310, in_level: null, in_notes: 'Wiper fluid low', in_by: 'anna' })
			vi.mocked(checkIn).mockRejectedValueOnce(new OfflineError('No connection to the server.')).mockRejectedValueOnce(NOT_OUT)
			vi.mocked(listBookings).mockResolvedValue([returned])
			const wrapper = sheet(OUT)

			await returnTwice(wrapper)

			expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('The car is not out under this booking, so it is not given back under it.')
			expect(wrapper.emitted('saved')).toBeUndefined()
		})

		it('says the car is not out when the bookings cannot be read', async () => {
			vi.mocked(checkIn).mockRejectedValueOnce(new UnansweredError('The server answered 502')).mockRejectedValueOnce(NOT_OUT)
			vi.mocked(listBookings).mockRejectedValue(new OfflineError('No connection to the server.'))
			const wrapper = sheet(OUT)

			await returnTwice(wrapper)

			expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('The car is not out under this booking, so it is not given back under it.')
			expect(wrapper.emitted('saved')).toBeUndefined()
		})

		it('reads nothing back on a refusal with no lost answer before it', async () => {
			vi.mocked(checkIn).mockRejectedValue(NOT_OUT)
			const wrapper = sheet(OUT)

			await field(wrapper, 'Counter reading (km)').vm.$emit('update:modelValue', '52310')
			await button(wrapper, 'Return the car').vm.$emit('click')
			await flushPromises()

			expect(listBookings).not.toHaveBeenCalled()
			expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('The car is not out under this booking, so it is not given back under it.')
		})
	})

	it('still names the counter it was taken at when the vehicle cannot be read again', async () => {
		vi.mocked(checkIn).mockRejectedValueOnce(new UnitsChangedError('The units of the vehicle changed since you read it'))
		vi.mocked(getVehicle).mockRejectedValue(new OfflineError('offline'))
		const wrapper = sheet(OUT)

		await field(wrapper, 'Counter reading (km)').vm.$emit('update:modelValue', '52310')
		await button(wrapper, 'Return the car').vm.$emit('click')
		await flushPromises()

		expect(field(wrapper, 'Counter reading (km)').props('helperText')).toBe('Taken at 52,140 km')
	})
})

describe('taking it now', () => {
	const BOOKED_NOW = { ...MINE, uuid: 'b-9', starts_at: FRIDAY_ONE_TWENTY.getTime() / 1000 }

	/** No route of its own: a booking from now to the end the sheet asks for, then the check-out. */
	it('books from now to the end it asks for, then takes the car', async () => {
		vi.mocked(createBooking).mockResolvedValue(BOOKED_NOW)
		vi.mocked(checkOut).mockResolvedValue({ ...BOOKED_NOW, state: /** @type {const} */ ('out') })
		const wrapper = sheet(null)

		const end = wrapper.getComponent(NcDateTimePickerNative)
		expect(end.props('modelValue')).toEqual(new Date(2026, 9, 2, 16, 0))
		await end.vm.$emit('update:modelValue', new Date(2026, 9, 2, 17, 30))
		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()

		const off = -FRIDAY_ONE_TWENTY.getTimezoneOffset()
		expect(createBooking).toHaveBeenCalledWith('v-1', {
			starts_at: FRIDAY_ONE_TWENTY.getTime() / 1000,
			starts_at_off: off,
			starts_at_tz: HERE,
			ends_at: new Date(2026, 9, 2, 17, 30).getTime() / 1000,
			ends_at_off: -new Date(2026, 9, 2, 17, 30).getTimezoneOffset(),
			ends_at_tz: HERE,
			client_uuid: expect.any(String),
		})
		expect(checkOut).toHaveBeenCalledWith('v-1', BOOKED_NOW, { odo: 52000, at_off: off, at_tz: HERE, units: { odo_unit: 'km' } })
		expect(wrapper.emitted('saved')).toEqual([[{ ...BOOKED_NOW, state: /** @type {const} */ ('out') }]])
	})

	it('takes the car under the booking it already made when the check-out is tried again', async () => {
		vi.mocked(createBooking).mockResolvedValue(BOOKED_NOW)
		vi.mocked(checkOut).mockRejectedValueOnce(new Error('The server answered 500')).mockResolvedValueOnce({ ...BOOKED_NOW, state: /** @type {const} */ ('out') })
		const wrapper = sheet(null)

		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()
		expect(wrapper.getComponent(NcNoteCard).props('text')).toContain('500')
		// The end is the booking's now; changing it here would be ignored, so it cannot be.
		expect(wrapper.getComponent(NcDateTimePickerNative).attributes('disabled')).toBe('true')

		await button(wrapper, 'Try again').vm.$emit('click')
		await flushPromises()

		expect(createBooking).toHaveBeenCalledTimes(1)
		expect(checkOut).toHaveBeenLastCalledWith('v-1', BOOKED_NOW, expect.anything())
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	/**
	 * A retry answers the booking a lost try made (docs/api.md#retried-creates), so the car is taken
	 * under it rather than refused as booked by the driver themselves. Its start is that try's.
	 */
	it('takes the car under the booking a lost answer made', async () => {
		vi.mocked(createBooking).mockRejectedValueOnce(new UnansweredError('The server answered 502')).mockResolvedValueOnce(BOOKED_NOW)
		vi.mocked(checkOut).mockResolvedValue({ ...BOOKED_NOW, state: /** @type {const} */ ('out') })
		const wrapper = sheet(null)

		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()
		vi.setSystemTime(FRIDAY_ONE_TWENTY.getTime() + 40 * 1000)
		await button(wrapper, 'Try again').vm.$emit('click')
		await flushPromises()

		const sent = vi.mocked(createBooking).mock.calls.map(([, fields]) => /** @type {{client_uuid: string}} */ (fields).client_uuid)
		expect(sent[0]).toMatch(/^[0-9a-f-]{36}$/)
		expect(sent[1]).toBe(sent[0])
		expect(changeBooking).not.toHaveBeenCalled()
		expect(checkOut).toHaveBeenCalledWith('v-1', BOOKED_NOW, expect.anything())
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	it('moves the end of the booking a lost answer made to the one typed since', async () => {
		const later = { ...BOOKED_NOW, ends_at: new Date(2026, 9, 2, 18, 0).getTime() / 1000, updated_at: BOOKED_NOW.updated_at + 1 }
		vi.mocked(createBooking).mockRejectedValueOnce(new OfflineError('No connection to the server.')).mockResolvedValueOnce(BOOKED_NOW)
		vi.mocked(changeBooking).mockResolvedValue(later)
		vi.mocked(checkOut).mockResolvedValue({ ...later, state: /** @type {const} */ ('out') })
		const wrapper = sheet(null)
		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()

		await wrapper.getComponent(NcDateTimePickerNative).vm.$emit('update:modelValue', new Date(2026, 9, 2, 18, 0))
		await button(wrapper, 'Try again').vm.$emit('click')
		await flushPromises()

		expect(changeBooking).toHaveBeenCalledWith('v-1', BOOKED_NOW, {
			starts_at: BOOKED_NOW.starts_at,
			starts_at_off: BOOKED_NOW.starts_at_off,
			ends_at: later.ends_at,
			ends_at_off: -new Date(2026, 9, 2, 18, 0).getTimezoneOffset(),
		})
		expect(checkOut).toHaveBeenCalledWith('v-1', later, expect.anything())
	})

	it('says the car is booked already when the moved end is refused', async () => {
		vi.mocked(createBooking).mockRejectedValueOnce(new UnansweredError('The server answered 502')).mockResolvedValueOnce(BOOKED_NOW)
		vi.mocked(changeBooking).mockRejectedValue(new Error('The server answered 500'))
		const wrapper = sheet(null)
		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()

		await wrapper.getComponent(NcDateTimePickerNative).vm.$emit('update:modelValue', new Date(2026, 9, 2, 18, 0))
		await button(wrapper, 'Try again').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('The server answered 500 This was saved already, without your last changes.')
		expect(checkOut).not.toHaveBeenCalled()
	})

	it('says the car is booked already when the moved end clashes', async () => {
		vi.mocked(createBooking).mockRejectedValueOnce(new UnansweredError('The server answered 502')).mockResolvedValueOnce(BOOKED_NOW)
		vi.mocked(changeBooking).mockRejectedValue(new BookingConflictError('the vehicle is booked then', ANNAS))
		const wrapper = sheet(null)
		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()

		await wrapper.getComponent(NcDateTimePickerNative).vm.$emit('update:modelValue', new Date(2026, 9, 2, 18, 0))
		await button(wrapper, 'Try again').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toMatch(/^Booked by Anna, .* This was saved already, without your last changes\.$/)
		expect(checkOut).not.toHaveBeenCalled()
	})

	/** That change may have gone through. */
	it('claims nothing about the moved end whose own answer was lost', async () => {
		vi.mocked(createBooking).mockRejectedValueOnce(new UnansweredError('The server answered 502')).mockResolvedValueOnce(BOOKED_NOW)
		vi.mocked(changeBooking).mockRejectedValue(new OfflineError('No connection to the server.'))
		const wrapper = sheet(null)
		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()

		await wrapper.getComponent(NcDateTimePickerNative).vm.$emit('update:modelValue', new Date(2026, 9, 2, 18, 0))
		await button(wrapper, 'Try again').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).not.toContain('without your last changes')
	})

	/** Kept past midnight on a vehicle that wants answers, it is a request; nothing typed is asked for. */
	it('says before saving that a take-now past midnight becomes a request', async () => {
		const wrapper = sheet(null, null, APPROVAL)

		expect(button(wrapper, 'Take the car')).toBeDefined()
		expect(wrapper.findComponent(NcNoteCard).exists()).toBe(false)

		await wrapper.getComponent(NcDateTimePickerNative).vm.$emit('update:modelValue', new Date(2026, 9, 3, 0, 0))
		expect(wrapper.findComponent(NcNoteCard).exists()).toBe(false)

		await wrapper.getComponent(NcDateTimePickerNative).vm.$emit('update:modelValue', new Date(2026, 9, 3, 9, 0))
		const note = wrapper.getComponent(NcNoteCard)
		expect(note.props('heading')).toBe('Kept past midnight, this is a request that waits for approval.')
		expect(note.props('text')).toBe('You state the counter, the tank and the notes when you take the car.')
		expect(button(wrapper, 'Request')).toBeDefined()
		expect(wrapper.findComponent(NcTextField).exists()).toBe(false)
		expect(wrapper.findComponent(NcTextArea).exists()).toBe(false)
	})

	/** A driver the owner blocked asks for any take-now, back by midnight or not. */
	it('says before saving that a blocked driver\'s take-now is a request', () => {
		const wrapper = sheet(null, null, BLOCKED)

		expect(wrapper.getComponent(NcNoteCard).props('heading')).toBe('This is a request that waits for approval.')
		expect(button(wrapper, 'Request')).toBeDefined()
		expect(wrapper.findComponent(NcTextField).exists()).toBe(false)
	})

	/** The block narrows approval only: where nothing waits for an answer, the car is taken. */
	it('takes the car for a blocked driver where no approval applies', () => {
		const wrapper = sheet(null, null, { ...BLOCKED, booking_approval: false })

		expect(wrapper.findComponent(NcNoteCard).exists()).toBe(false)
		expect(button(wrapper, 'Take the car')).toBeDefined()
	})

	/** The owner and the managers answer requests, so theirs never waits (BookingService::insert()). */
	it('says nothing of a request to one who answers them', async () => {
		const wrapper = sheet(null, null, { ...APPROVAL, may: ['view', 'log', 'edit'] })

		await wrapper.getComponent(NcDateTimePickerNative).vm.$emit('update:modelValue', new Date(2026, 9, 3, 9, 0))

		expect(wrapper.findComponent(NcNoteCard).exists()).toBe(false)
		expect(button(wrapper, 'Take the car')).toBeDefined()
	})

	/** Kept past the day on a vehicle that wants answers, it is a request: booked, not taken, and said so. */
	it('leaves a take-now that waits for approval booked, takes nothing, and says it waits', async () => {
		const requested = { ...BOOKED_NOW, approval: /** @type {const} */ ('requested'), may: ['edit', 'cancel'] }
		vi.mocked(createBooking).mockResolvedValue(requested)
		const wrapper = sheet(null, null, APPROVAL)

		await wrapper.getComponent(NcDateTimePickerNative).vm.$emit('update:modelValue', new Date(2026, 9, 3, 9, 0))
		await button(wrapper, 'Request').vm.$emit('click')
		await flushPromises()

		expect(createBooking).toHaveBeenCalledTimes(1)
		expect(checkOut).not.toHaveBeenCalled()
		expect(wrapper.emitted('saved')).toBeUndefined()
		const alert = wrapper.getComponent(NcNoteCard)
		expect(alert.props('showAlert')).toBe(true)
		expect(alert.props('heading')).toBe('The booking waits for approval.')
		expect(alert.props('text')).toBe('You state the counter, the tank and the notes when you take the car.')
		expect(wrapper.findAllComponents(NcButton).map((one) => one.text())).toEqual(['Close'])

		await button(wrapper, 'Close').vm.$emit('click')
		expect(wrapper.emitted('close')).toHaveLength(1)
	})

	/** The button pressed is gone; a keyboard user lands on the one that is left. */
	it('moves focus to Close once a take-now comes back a request', async () => {
		vi.mocked(createBooking).mockResolvedValue({ ...BOOKED_NOW, approval: /** @type {const} */ ('requested') })
		const wrapper = shallowMount(HandoverSheet, {
			props: { vehicle: APPROVAL, booking: null, lastIn: null },
			attachTo: document.body,
			global: {
				renderStubDefaultSlot: true,
				stubs: {
					NcDialog: { template: '<div><slot /><slot name="actions" /></div>' },
					NcButton: { props: ['disabled'], template: '<button type="button" :disabled="disabled"><slot /></button>' },
				},
			},
		})

		await wrapper.getComponent(NcDateTimePickerNative).vm.$emit('update:modelValue', new Date(2026, 9, 3, 9, 0))
		await wrapper.get('button:last-of-type').trigger('click')
		await flushPromises()

		expect(document.activeElement).toBe(wrapper.get('button').element)
		expect(wrapper.get('button').text()).toBe('Close')
		wrapper.unmount()
	})

	/** The vehicle on screen may be older than the switch: what was typed is not dropped unsaid. */
	it('says so when a take-now the sheet thought free comes back a request', async () => {
		vi.mocked(createBooking).mockResolvedValue({ ...BOOKED_NOW, approval: /** @type {const} */ ('requested') })
		const wrapper = sheet(null)

		await field(wrapper, 'Counter reading (km)').vm.$emit('update:modelValue', '52140')
		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()

		expect(checkOut).not.toHaveBeenCalled()
		expect(wrapper.getComponent(NcNoteCard).props('heading')).toBe('The booking waits for approval.')
		expect(wrapper.findComponent(NcTextField).exists()).toBe(false)
	})

	/** The other way round, the counter was never asked for, so the car is not taken unread. */
	it('asks for the counter when a request the sheet foresaw needs no approval after all', async () => {
		vi.mocked(createBooking).mockResolvedValue(BOOKED_NOW)
		vi.mocked(checkOut).mockResolvedValue({ ...BOOKED_NOW, state: /** @type {const} */ ('out') })
		const wrapper = sheet(null, null, APPROVAL)

		await wrapper.getComponent(NcDateTimePickerNative).vm.$emit('update:modelValue', new Date(2026, 9, 3, 9, 0))
		await button(wrapper, 'Request').vm.$emit('click')
		await flushPromises()

		expect(checkOut).not.toHaveBeenCalled()
		const note = wrapper.getComponent(NcNoteCard)
		expect(note.props('type')).toBe('info')
		expect(note.props('text')).toBe('No approval needed after all. State the counter and take the car.')
		await field(wrapper, 'Counter reading (km)').vm.$emit('update:modelValue', '52140')
		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()

		expect(createBooking).toHaveBeenCalledTimes(1)
		expect(checkOut).toHaveBeenCalledWith('v-1', BOOKED_NOW, expect.objectContaining({ odo: 52140 }))
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	/** A refused request is still a request: the refusal joins the note, it does not replace it. */
	it('keeps saying it is a request when one is refused', async () => {
		vi.mocked(createBooking).mockRejectedValue(new BookingConflictError('the vehicle is booked then', ANNAS))
		const wrapper = sheet(null, null, APPROVAL)

		await wrapper.getComponent(NcDateTimePickerNative).vm.$emit('update:modelValue', new Date(2026, 9, 3, 9, 0))
		await button(wrapper, 'Request').vm.$emit('click')
		await flushPromises()

		expect(wrapper.findAllComponents(NcNoteCard).map((one) => one.props('heading') ?? one.props('text'))).toEqual([
			'Booked by Anna, Fri 02/10, 10:00–12:00',
			'Kept past midnight, this is a request that waits for approval.',
		])
		expect(button(wrapper, 'Request')).toBeDefined()
	})

	/** A booking that starts within the hour may stand in the way; it is named as on the booking sheet. */
	it('names the booking in the way of the span', async () => {
		vi.mocked(createBooking).mockRejectedValue(new BookingConflictError('the vehicle is booked then', ANNAS))
		const wrapper = sheet(null)

		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('Booked by Anna, Fri 02/10, 10:00–12:00')
		expect(checkOut).not.toHaveBeenCalled()
	})

	it('names a request in the way as one', async () => {
		vi.mocked(createBooking).mockRejectedValue(new BookingConflictError('the vehicle is booked then', { ...ANNAS, approval: 'asked' }))
		const wrapper = sheet(null)

		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('Requested by Anna, Fri 02/10, 10:00–12:00')
	})

	/** Checked before sending, in words; the start is now, so an end gone by is also before it. */
	it('refuses an end gone by without asking the server', async () => {
		const wrapper = sheet(null)

		await wrapper.getComponent(NcDateTimePickerNative).vm.$emit('update:modelValue', new Date(2026, 9, 2, 12, 0))
		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('A booking ends in the future. A drive that is over is logged as a trip.')
		expect(createBooking).not.toHaveBeenCalled()
	})
})

describe('closing the sheet', () => {
	it('closes on Esc and on Cancel', async () => {
		const wrapper = sheet()

		await wrapper.find('.sheet').trigger('keydown.esc')
		await button(wrapper, 'Cancel').vm.$emit('click')

		expect(wrapper.emitted('close')).toHaveLength(2)
	})

	/** Esc in the date field belongs to the picker the browser opened (VehicleSheet.vue says why). */
	it('stays open on Esc in the date field', async () => {
		const wrapper = sheet(null)

		await wrapper.getComponent(NcDateTimePickerNative).trigger('keydown.esc')

		expect(wrapper.emitted('close')).toBeUndefined()
	})

	it('stays open while a save is in flight', async () => {
		vi.mocked(checkOut).mockReturnValue(new Promise(() => {}))
		const wrapper = sheet()

		await button(wrapper, 'Take the car').vm.$emit('click')
		await wrapper.find('.sheet').trigger('keydown.esc')

		expect(wrapper.emitted('close')).toBeUndefined()
	})
})

describe('on a vehicle out of use', () => {
	/** Expected back before the booking below starts, so no rule about days is what warns. */
	const WORKSHOP = { ...VEHICLE, status: { outage: 'o-1', value: 'workshop', expected_back: '2026-10-02', note: null } }

	/**
	 * @param {import('@vue/test-utils').VueWrapper} wrapper - the sheet
	 * @return {boolean} it warns
	 */
	function warns(wrapper) {
		const warning = /** @type {any} */ (wrapper.findComponent(StatusWarning))

		return warning.exists() && warning.props('shown')
	}

	it('warns whoever takes the car, booked or now, and lets them take it', async () => {
		vi.mocked(checkOut).mockResolvedValue({ ...MINE, state: /** @type {const} */ ('out') })
		const later = { ...MINE, starts_at: MINE.starts_at + 7 * 86400, ends_at: MINE.ends_at + 7 * 86400 }
		const wrapper = sheet(later, null, WORKSHOP)

		expect(warns(wrapper)).toBe(true)
		expect(warns(sheet(null, null, WORKSHOP))).toBe(true)
		await button(wrapper, 'Take the car').vm.$emit('click')
		await flushPromises()

		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	it('says nothing on a ready vehicle, nor when the car is given back', () => {
		expect(warns(sheet())).toBe(false)
		expect(warns(sheet({ ...MINE, state: 'out', out_odo: 52000 }, null, WORKSHOP))).toBe(false)
	})
})
