/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { ConflictError, NotFoundError, OfflineError, RefusedError, UnansweredError, createReminder, deleteEntry, dismissReminder, getVehicle, listReminders, reminderTemplates, snoozeReminder, UnitsChangedError, updateEntry } from '../services/api.js'
import { useVehiclesStore } from '../store/index.js'
import ReminderSheet from './ReminderSheet.vue'

// The store is left real: a delete goes through it so the undo toast can offer it back.
vi.mock('../services/api.js', async (original) => ({
	...await original(),
	createReminder: vi.fn(),
	deleteEntry: vi.fn(),
	dismissReminder: vi.fn(),
	getVehicle: vi.fn(),
	listReminders: vi.fn(),
	reminderTemplates: vi.fn(),
	snoozeReminder: vi.fn(),
	updateEntry: vi.fn(),
}))

const VEHICLE = { uuid: 'v-1', updated_at: 1700000000, plate: 'B-XY 123', odo_unit: 'km' }

/** @type {any[]} */
const TEMPLATES = [
	{ key: 'oil_change', mode: 'either', recur_months: 12, recur_odo: 15000, lead_odo: 1000 },
	{ key: 'tyre_swap', mode: 'date', recur_months: 6, recur_odo: null, lead_odo: null },
	{ key: 'hu_au', mode: 'date', recur_months: 24, recur_odo: null, lead_odo: null },
]

/** @type {any} */
const OWN = {
	uuid: 'r-1',
	updated_at: 1700000100,
	template_key: null,
	title: 'Insurance renewal',
	mode: 'date',
	due_date: '2026-12-31',
	due_odo: null,
	lead_odo: null,
	warn_month_before: true,
	warn_month_start: false,
	warn_due_date: true,
	recur_months: 12,
	recur_odo: null,
	state: 'planned',
	snoozed_until: null,
	estimate: null,
}

/**
 * @param {object|null} [reminder] - the reminder to edit, or nothing for a new one
 * @param {object} [vehicle] - the vehicle it hangs off
 * @return {Promise<import('@vue/test-utils').VueWrapper>} the sheet, past its first read
 */
async function sheet(reminder = null, vehicle = VEHICLE) {
	const wrapper = shallowMount(ReminderSheet, {
		props: { vehicle, reminder },
		global: {
			renderStubDefaultSlot: true,
			stubs: { NcDialog: { template: '<div><slot /><slot name="actions" /></div>' } },
		},
	})
	await flushPromises()

	return wrapper
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the sheet
 * @param {string} label - the field's label
 * @return {any} the text field, select, switch or picker labelled so, or undefined
 */
function field(wrapper, label) {
	return [
		...wrapper.findAllComponents(NcTextField),
		...wrapper.findAllComponents(NcSelect),
		...wrapper.findAllComponents(NcFormBoxSwitch),
		...wrapper.findAllComponents(NcDateTimePickerNative),
	// A select's `label` names the option key; its visible label is `inputLabel`.
	].find((/** @type {any} */ one) => (one.props('inputLabel') ?? one.props('label')) === label)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the sheet
 * @return {string} what the note card says, or nothing when there is none
 */
function noted(wrapper) {
	const card = wrapper.findComponent(NcNoteCard)

	return card.exists() ? card.props('text') ?? '' : ''
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the sheet
 * @param {string} text - what the button says
 * @return {Promise<void>} when the click has been answered
 */
async function click(wrapper, text) {
	await /** @type {any} */ (wrapper.findAllComponents(NcButton).find((one) => one.text() === text)).vm.$emit('click')
	await flushPromises()
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the sheet
 * @param {string} label - the select's label
 * @param {string} id - the option to pick
 */
async function pick(wrapper, label, id) {
	const select = field(wrapper, label)
	await select.vm.$emit('update:modelValue', select.props('options').find((/** @type {{id: string}} */ one) => one.id === id))
}

beforeEach(() => {
	setActivePinia(createPinia())
	vi.resetAllMocks()
	vi.mocked(reminderTemplates).mockResolvedValue(TEMPLATES)
	vi.mocked(createReminder).mockImplementation(async (uuid, fields) => ({ ...OWN, ...fields }))
	vi.mocked(updateEntry).mockImplementation(async (uuid, type, reminder, fields) => ({ ...reminder, ...fields }))
	vi.mocked(snoozeReminder).mockResolvedValue(OWN)
	vi.mocked(dismissReminder).mockResolvedValue(OWN)
	vi.mocked(deleteEntry).mockImplementation(async (uuid, type, reminder) => ({ ...reminder, updated_at: 1700000900 }))
})

afterEach(() => {
	vi.useRealTimers()
})

describe('a new reminder', () => {
	it('starts from a template, which fills in what it knows', async () => {
		const wrapper = await sheet()

		expect(reminderTemplates).toHaveBeenCalledWith('v-1')
		await pick(wrapper, 'Reminder', 'oil_change')

		expect(field(wrapper, 'Title')).toBeUndefined()
		expect(field(wrapper, 'Due by').props('modelValue').id).toBe('either')
		expect(field(wrapper, 'Repeat every (months)').props('modelValue')).toBe('12')
		expect(field(wrapper, 'Repeat every (km)').props('modelValue')).toBe('15000')
		expect(field(wrapper, 'Warn before (km)').props('modelValue')).toBe('1000')
	})

	it('asks for the counter of a vehicle in miles in miles', async () => {
		vi.mocked(reminderTemplates).mockResolvedValue(TEMPLATES.map((one) => (one.key === 'oil_change' ? { ...one, recur_odo: 9300, lead_odo: 600 } : one)))
		const wrapper = await sheet(null, { ...VEHICLE, odo_unit: 'mi' })

		await pick(wrapper, 'Reminder', 'oil_change')

		expect(field(wrapper, 'Due at (mi)')).toBeDefined()
		expect(field(wrapper, 'Repeat every (mi)').props('modelValue')).toBe('9300')
		expect(field(wrapper, 'Warn before (mi)').props('modelValue')).toBe('600')
		expect(field(wrapper, 'Repeat every (km)')).toBeUndefined()
	})

	/** A template states its distances in the vehicle's unit, so the ones it filled in are read again. */
	it('fills in again what the template filled in when the units changed meanwhile', async () => {
		vi.mocked(createReminder).mockRejectedValueOnce(new UnitsChangedError('The units of the vehicle changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...VEHICLE, odo_unit: 'mi' }))
		const wrapper = await sheet()
		await pick(wrapper, 'Reminder', 'oil_change')
		await field(wrapper, 'Due date').vm.$emit('update:modelValue', new Date(2027, 3, 15))
		await field(wrapper, 'Due at (km)').vm.$emit('update:modelValue', '60000')
		await field(wrapper, 'Repeat every (km)').vm.$emit('update:modelValue', '20000')
		vi.mocked(reminderTemplates).mockResolvedValue(TEMPLATES.map((one) => (one.key === 'oil_change' ? { ...one, recur_odo: 9321, lead_odo: 621 } : one)))

		await click(wrapper, 'Add reminder')

		expect(reminderTemplates).toHaveBeenCalledTimes(2)
		expect(field(wrapper, 'Due at (mi)').props('modelValue')).toBe('60000')
		expect(field(wrapper, 'Repeat every (mi)').props('modelValue')).toBe('20000')
		expect(field(wrapper, 'Warn before (mi)').props('modelValue')).toBe('621')
	})

	it('offers the templates read again after the units changed meanwhile', async () => {
		vi.mocked(createReminder).mockRejectedValueOnce(new UnitsChangedError('The units of the vehicle changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...VEHICLE, odo_unit: 'mi' }))
		const wrapper = await sheet()
		await field(wrapper, 'Title').vm.$emit('update:modelValue', 'Chain')
		await pick(wrapper, 'Due by', 'odo')
		await field(wrapper, 'Due at (km)').vm.$emit('update:modelValue', '60000')
		vi.mocked(reminderTemplates).mockResolvedValue(TEMPLATES.map((one) => (one.key === 'oil_change' ? { ...one, recur_odo: 9321, lead_odo: 621 } : one)))

		await click(wrapper, 'Add reminder')
		await pick(wrapper, 'Reminder', 'oil_change')

		expect(field(wrapper, 'Repeat every (mi)').props('modelValue')).toBe('9321')
	})

	/** The sheet would show the old unit's numbers under the new unit's labels. */
	it('stays on the old units when the vehicle cannot be read again', async () => {
		vi.mocked(createReminder).mockRejectedValueOnce(new UnitsChangedError('The units of the vehicle changed since you read it'))
		vi.mocked(getVehicle).mockRejectedValue(new OfflineError('offline'))
		const wrapper = await sheet()
		await pick(wrapper, 'Reminder', 'oil_change')
		vi.mocked(reminderTemplates).mockResolvedValue(TEMPLATES.map((one) => (one.key === 'oil_change' ? { ...one, recur_odo: 9321, lead_odo: 621 } : one)))

		await click(wrapper, 'Add reminder')

		expect(field(wrapper, 'Repeat every (km)').props('modelValue')).toBe('15000')
	})

	it('saves a template by its key, with only the fields its mode reads', async () => {
		const wrapper = await sheet()
		await pick(wrapper, 'Reminder', 'tyre_swap')
		await field(wrapper, 'Due date').vm.$emit('update:modelValue', new Date(2027, 3, 15))

		await click(wrapper, 'Add reminder')

		expect(createReminder).toHaveBeenCalledWith('v-1', {
			template_key: 'tyre_swap',
			mode: 'date',
			due_date: '2027-04-15',
			recur_months: 6,
			warn_month_before: true,
			warn_month_start: false,
			warn_due_date: true,
			client_uuid: expect.any(String),
		})
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	/** Its point is a value in the counter unit, which ends a unit change's undo (store.measured()). */
	it('ends the undo of a unit change with a reminder by the counter', async () => {
		useVehiclesStore().offer = { kind: 'units', vehicle: 'v-1', change: 41 }
		const wrapper = await sheet()
		await field(wrapper, 'Title').vm.$emit('update:modelValue', 'Chain')
		await pick(wrapper, 'Due by', 'odo')
		await field(wrapper, 'Due at (km)').vm.$emit('update:modelValue', '160.000')

		await click(wrapper, 'Add reminder')

		expect(useVehiclesStore().offer).toBeNull()
	})

	it('saves an own title by the counter, grouped as the locale writes it', async () => {
		const wrapper = await sheet()
		await field(wrapper, 'Title').vm.$emit('update:modelValue', 'Chain')
		await pick(wrapper, 'Due by', 'odo')
		await field(wrapper, 'Due at (km)').vm.$emit('update:modelValue', '160.000')

		await click(wrapper, 'Add reminder')

		expect(createReminder).toHaveBeenCalledWith('v-1', { title: 'Chain', mode: 'odo', due_odo: 160000, lead_odo: null, recur_odo: null, units: { odo_unit: 'km' }, client_uuid: expect.any(String) })
		expect(field(wrapper, 'Warn a month before')).toBeUndefined()
	})

	it('stays open with what it holds when the server refuses', async () => {
		vi.mocked(createReminder).mockRejectedValue(new Error('due_date is a field every reminder by date carries'))
		const wrapper = await sheet()
		await field(wrapper, 'Title').vm.$emit('update:modelValue', 'Wax')

		await click(wrapper, 'Add reminder')

		expect(noted(wrapper)).toBe('A reminder due by date needs a due date.')
		expect(field(wrapper, 'Title').props('modelValue')).toBe('Wax')
		expect(wrapper.emitted('saved')).toBeUndefined()
	})

	it.each([
		['title is a field every reminder without a template carries', 'A reminder of your own needs a title.'],
		['title is longer than 255 characters', 'The title is longer than 255 characters.'],
		['due_odo is a field every reminder by odometer carries', 'A reminder due by the counter needs the reading it is due at.'],
		['a reminder by either recurs by both or by neither', 'A reminder due by date or counter repeats by both or by neither. Fill in both repeat fields, or leave both empty.'],
		['a recurrence is more than zero', 'A repeat is more than zero. Leave the field empty for no repeat.'],
		['recur_months is 1200 at most', 'A reminder repeats every 1,200 months at most.'],
		['mode is one of date, odo, either', 'mode is one of date, odo, either'],
	])('puts the refusal "%s" into words, or shows it as sent', async (message, words) => {
		vi.mocked(createReminder).mockRejectedValue(new Error(message))
		const wrapper = await sheet()

		await click(wrapper, 'Add reminder')

		expect(noted(wrapper)).toBe(words)
	})

	it('asks again for a counter it cannot read, and sends nothing', async () => {
		const wrapper = await sheet()
		await field(wrapper, 'Title').vm.$emit('update:modelValue', 'Chain')
		await pick(wrapper, 'Due by', 'odo')
		await field(wrapper, 'Due at (km)').vm.$emit('update:modelValue', '7,2')

		await click(wrapper, 'Add reminder')

		expect(createReminder).not.toHaveBeenCalled()
		expect(noted(wrapper)).toBe('Due at (km) is not a whole number.')
	})

	/**
	 * A retry answers the reminder a lost try wrote (docs/api.md#retried-creates), so a second
	 * reminder, and a second notice, never come of it.
	 */
	describe('whose answer was lost', () => {
		/**
		 * @param {Error} lost - what the first try got
		 * @return {Promise<import('@vue/test-utils').VueWrapper>} the sheet after the lost try
		 */
		async function lostOnce(lost) {
			vi.mocked(createReminder).mockRejectedValueOnce(lost)
			const wrapper = await sheet()
			await field(wrapper, 'Title').vm.$emit('update:modelValue', 'Wax')
			await field(wrapper, 'Due date').vm.$emit('update:modelValue', new Date(2027, 3, 15))
			await click(wrapper, 'Add reminder')

			return wrapper
		}

		it('names the reminder before it is sent, the same on a retry', async () => {
			const wrapper = await lostOnce(new UnansweredError('The server answered 502'))

			await click(wrapper, 'Try again')

			const sent = vi.mocked(createReminder).mock.calls.map(([, fields]) => /** @type {{client_uuid: string}} */ (fields).client_uuid)
			expect(sent[0]).toMatch(/^[0-9a-f-]{36}$/)
			expect(sent[1]).toBe(sent[0])
			expect(updateEntry).not.toHaveBeenCalled()
			expect(wrapper.emitted('saved')).toHaveLength(1)
		})

		it('follows the answered retry with an edit that carries the correction', async () => {
			const wrapper = await lostOnce(new OfflineError('No connection to the server.'))
			vi.mocked(createReminder).mockResolvedValueOnce({ ...OWN, uuid: 'r-9', title: 'Wax', updated_at: 1700000500 })
			await field(wrapper, 'Title').vm.$emit('update:modelValue', 'Wax and polish')

			await click(wrapper, 'Try again')

			expect(updateEntry).toHaveBeenCalledWith('v-1', 'reminder', expect.objectContaining({ uuid: 'r-9', updated_at: 1700000500 }), expect.objectContaining({ title: 'Wax and polish' }))
			expect(wrapper.emitted('saved')).toHaveLength(1)
		})

		/** An edit keeps the template a reminder was made from. */
		it('keeps the template until a save goes through, and says why', async () => {
			const wrapper = await lostOnce(new UnansweredError('The server answered 502'))
			const select = field(wrapper, 'Reminder')

			expect(select.props('disabled')).toBe(true)
			expect(wrapper.text()).toContain('The last save may have gone through, so the template stays until a save succeeds.')
		})

		it('says the reminder is saved already when the correction is refused', async () => {
			const wrapper = await lostOnce(new UnansweredError('The server answered 502'))
			vi.mocked(createReminder).mockResolvedValueOnce({ ...OWN, uuid: 'r-9', title: 'Wax' })
			vi.mocked(updateEntry).mockRejectedValueOnce(new Error('title is longer than 255 characters'))
			await field(wrapper, 'Title').vm.$emit('update:modelValue', 'Wax!')

			await click(wrapper, 'Try again')

			expect(noted(wrapper)).toBe('The title is longer than 255 characters. This was saved already, without your last changes.')
		})

		/** The sheet stays open, so nothing else tells the due banner a reminder came. */
		it('tells whoever lists reminders when the correction is refused', async () => {
			const wrapper = await lostOnce(new UnansweredError('The server answered 502'))
			vi.mocked(createReminder).mockResolvedValueOnce({ ...OWN, uuid: 'r-9', title: 'Wax' })
			vi.mocked(updateEntry).mockRejectedValueOnce(new ConflictError('stale'))
			await field(wrapper, 'Title').vm.$emit('update:modelValue', 'Wax!')
			const store = useVehiclesStore()
			const before = store.reminded

			await click(wrapper, 'Try again')

			expect(wrapper.emitted('saved')).toBeUndefined()
			expect(store.reminded).toBe(before + 1)
		})

		it('tells nobody of a later try that wrote nothing', async () => {
			const wrapper = await lostOnce(new UnansweredError('The server answered 502'))
			vi.mocked(createReminder).mockResolvedValueOnce({ ...OWN, uuid: 'r-9', title: 'Wax' })
				.mockRejectedValueOnce(new Error('title is longer than 255 characters'))
			vi.mocked(updateEntry).mockRejectedValueOnce(new ConflictError('stale'))
			await field(wrapper, 'Title').vm.$emit('update:modelValue', 'Wax!')
			await click(wrapper, 'Try again')
			const store = useVehiclesStore()
			const before = store.reminded

			await click(wrapper, 'Save anyway')

			expect(store.reminded).toBe(before)
		})

		/** The lost try wrote its counter in the vehicle's units, which ends a unit change's undo. */
		it('ends the undo of a unit change when the create landed and its correction is refused', async () => {
			vi.mocked(createReminder).mockRejectedValueOnce(new OfflineError('No connection to the server.'))
			useVehiclesStore().offer = { kind: 'units', vehicle: 'v-1', change: 41 }
			const wrapper = await sheet()
			await field(wrapper, 'Title').vm.$emit('update:modelValue', 'Chain')
			await pick(wrapper, 'Due by', 'odo')
			await field(wrapper, 'Due at (km)').vm.$emit('update:modelValue', '160000')
			await click(wrapper, 'Add reminder')
			vi.mocked(createReminder).mockResolvedValueOnce({ ...OWN, uuid: 'r-9', title: 'Chain', mode: 'odo', due_odo: 160000 })
			vi.mocked(updateEntry).mockRejectedValueOnce(new ConflictError('stale'))
			await field(wrapper, 'Title').vm.$emit('update:modelValue', 'Chain!')

			await click(wrapper, 'Try again')

			expect(useVehiclesStore().offer).toBeNull()
		})

		/** An edit replaces the whole reminder, so the mode the lost try sent leaves no field behind. */
		it('corrects the mode with only the fields the new mode reads', async () => {
			const wrapper = await lostOnce(new OfflineError('No connection to the server.'))
			vi.mocked(createReminder).mockResolvedValueOnce({ ...OWN, uuid: 'r-9', title: 'Wax' })
			await pick(wrapper, 'Due by', 'odo')
			await field(wrapper, 'Due at (km)').vm.$emit('update:modelValue', '160000')

			await click(wrapper, 'Try again')

			expect(vi.mocked(updateEntry).mock.calls[0][3]).toEqual({ title: 'Wax', mode: 'odo', due_odo: 160000, lead_odo: null, recur_odo: null, units: { odo_unit: 'km' } })
			expect(wrapper.emitted('saved')).toHaveLength(1)
		})

		it('says the reminder is saved already when the correction meets a change made elsewhere', async () => {
			const wrapper = await lostOnce(new OfflineError('No connection to the server.'))
			vi.mocked(createReminder).mockResolvedValueOnce({ ...OWN, uuid: 'r-9', title: 'Wax' })
			vi.mocked(updateEntry).mockRejectedValueOnce(new ConflictError('stale'))
			await field(wrapper, 'Title').vm.$emit('update:modelValue', 'Wax!')

			await click(wrapper, 'Try again')

			expect(noted(wrapper)).toMatch(/^This reminder was changed somewhere else .* This was saved already, without your last changes\.$/)
		})

		it('says the reminder is saved already when the correction meets a change of units', async () => {
			const wrapper = await lostOnce(new OfflineError('No connection to the server.'))
			vi.mocked(createReminder).mockResolvedValueOnce({ ...OWN, uuid: 'r-9', title: 'Wax' })
			vi.mocked(updateEntry).mockRejectedValueOnce(new UnitsChangedError('The units of the vehicle changed since you read it'))
			vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...VEHICLE, odo_unit: 'mi' }))
			await field(wrapper, 'Title').vm.$emit('update:modelValue', 'Wax!')

			await click(wrapper, 'Try again')

			expect(noted(wrapper)).toBe('The units of this vehicle changed while you had this open. Check the numbers before you save again. This was saved already, without your last changes.')
		})

		/** Each retry answers the row afresh, so a clash says nothing about the try after it. */
		it('says what refused the last try, not the clash before it', async () => {
			const wrapper = await lostOnce(new OfflineError('No connection to the server.'))
			vi.mocked(createReminder).mockResolvedValue({ ...OWN, uuid: 'r-9', title: 'Wax' })
			vi.mocked(updateEntry).mockRejectedValueOnce(new ConflictError('stale'))
				.mockRejectedValueOnce(new UnitsChangedError('The units of the vehicle changed since you read it'))
			vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...VEHICLE, odo_unit: 'mi' }))
			await field(wrapper, 'Title').vm.$emit('update:modelValue', 'Wax!')
			await click(wrapper, 'Try again')

			await click(wrapper, 'Save anyway')

			expect(updateEntry).toHaveBeenCalledTimes(2)
			expect(noted(wrapper)).toBe('The units of this vehicle changed while you had this open. Check the numbers before you save again. This was saved already, without your last changes.')
			expect(wrapper.findAllComponents(NcButton).map((one) => one.text())).not.toContain('Save anyway')
		})

		it('claims nothing about the correction whose own answer was lost', async () => {
			const wrapper = await lostOnce(new OfflineError('No connection to the server.'))
			vi.mocked(createReminder).mockResolvedValueOnce({ ...OWN, uuid: 'r-9', title: 'Wax' })
			vi.mocked(updateEntry).mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			await field(wrapper, 'Title').vm.$emit('update:modelValue', 'Wax!')

			await click(wrapper, 'Try again')

			expect(noted(wrapper)).not.toContain('without your last changes')
		})
	})
})

describe('an existing reminder', () => {
	it('opens with what it says and writes the whole of it back under its token', async () => {
		const wrapper = await sheet(OWN)
		expect(field(wrapper, 'Reminder')).toBeUndefined()
		expect(field(wrapper, 'Title').props('modelValue')).toBe('Insurance renewal')

		await field(wrapper, 'Repeat every (months)').vm.$emit('update:modelValue', '')
		await click(wrapper, 'Save')

		expect(updateEntry).toHaveBeenCalledWith('v-1', 'reminder', OWN, {
			title: 'Insurance renewal',
			mode: 'date',
			due_date: '2026-12-31',
			recur_months: null,
			warn_month_before: true,
			warn_month_start: false,
			warn_due_date: true,
		})
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	it('sends no title for a template, whose title translates', async () => {
		const wrapper = await sheet({ ...OWN, template_key: 'hu_au', title: null })

		expect(field(wrapper, 'Title')).toBeUndefined()
		await click(wrapper, 'Save')

		expect(vi.mocked(updateEntry).mock.calls[0][3]).not.toHaveProperty('title')
	})

	it('snoozes for a week, a month, or until a day', async () => {
		vi.useFakeTimers({ toFake: ['Date'] })
		vi.setSystemTime(new Date(2026, 8, 22, 10))
		const wrapper = await sheet(OWN)

		await click(wrapper, 'Snooze 1 week')
		await click(wrapper, 'Snooze 1 month')
		await field(wrapper, 'Snooze until').vm.$emit('update:modelValue', new Date(2026, 10, 3))
		await click(wrapper, 'Snooze until then')

		expect(vi.mocked(snoozeReminder).mock.calls.map((call) => call[2])).toEqual(['2026-09-29', '2026-10-22', '2026-11-03'])
		expect(snoozeReminder).toHaveBeenCalledWith('v-1', OWN, '2026-09-29')
	})

	/** The server decides, by the Nextcloud time zone, which can be a day ahead of the browser's. */
	it('says so when a snooze ends on a day gone by', async () => {
		vi.mocked(snoozeReminder).mockRejectedValue(new Error('until is a day still to come'))
		const wrapper = await sheet(OWN)

		await field(wrapper, 'Snooze until').vm.$emit('update:modelValue', new Date(2026, 10, 3))
		await click(wrapper, 'Snooze until then')

		expect(noted(wrapper)).toBe('A snooze ends on a day still to come.')
	})

	/** Done or skipped elsewhere: the server finds it closed before it asks the token. */
	it('says so when the occurrence was closed somewhere else', async () => {
		vi.mocked(dismissReminder).mockRejectedValue(new Error('this occurrence is over'))
		const wrapper = await sheet(OWN)

		await click(wrapper, 'Skip this time')

		expect(noted(wrapper)).toBe('This reminder was done or skipped somewhere else meanwhile.')
		expect(wrapper.emitted('saved')).toBeUndefined()
	})

	it('skips this occurrence', async () => {
		const wrapper = await sheet(OWN)

		await click(wrapper, 'Skip this time')

		expect(dismissReminder).toHaveBeenCalledWith('v-1', OWN)
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	it('deletes, and leaves the way back with the store', async () => {
		const wrapper = await sheet(OWN)

		await click(wrapper, 'Delete reminder')

		expect(deleteEntry).toHaveBeenCalledWith('v-1', 'reminder', { uuid: 'r-1', updated_at: 1700000100 })
		expect(useVehiclesStore().offer).toEqual({ kind: 'entry', vehicle: 'v-1', type: 'reminder', entry: expect.objectContaining({ updated_at: 1700000900 }) })
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	/** A refused snooze is not a refused save, so its note says what snoozing again does. */
	it('snoozes again under the token the list now holds', async () => {
		vi.mocked(snoozeReminder).mockRejectedValueOnce(new ConflictError('stale'))
		vi.mocked(listReminders).mockResolvedValue([{ ...OWN, updated_at: 1700000500 }])
		const wrapper = await sheet(OWN)

		await click(wrapper, 'Snooze 1 week')
		expect(noted(wrapper)).toContain('Doing the same again acts on it as it now stands.')
		await click(wrapper, 'Snooze 1 week')

		expect(vi.mocked(snoozeReminder).mock.calls[1][1]).toEqual(expect.objectContaining({ updated_at: 1700000500 }))
		expect(updateEntry).not.toHaveBeenCalled()
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	it('saves anyway under the token the list now holds', async () => {
		vi.mocked(updateEntry).mockRejectedValueOnce(new ConflictError('stale'))
		vi.mocked(listReminders).mockResolvedValue([{ ...OWN, updated_at: 1700000500 }])
		const wrapper = await sheet(OWN)

		await click(wrapper, 'Save')
		expect(noted(wrapper)).toContain('This reminder was changed somewhere else')
		await click(wrapper, 'Save anyway')

		expect(listReminders).toHaveBeenCalledWith('v-1')
		expect(vi.mocked(updateEntry).mock.calls[1][2]).toEqual(expect.objectContaining({ updated_at: 1700000500 }))
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	/** Its lost try moved the token the retry carried (docs/ui.md#the-entry-sheet-in-detail). */
	describe('retried after a lost answer', () => {
		/**
		 * @param {(...args: any[]) => Promise<any>} call - the write whose answer is lost, then refused with a 412
		 * @param {object} stored - the reminder as the list read back holds it
		 */
		function lost(call, stored) {
			vi.mocked(call)
				.mockRejectedValueOnce(new OfflineError('offline'))
				.mockRejectedValueOnce(new ConflictError('stale'))
			vi.mocked(listReminders).mockResolvedValue([{ ...OWN, ...stored, updated_at: 1700000500 }])
		}

		it('takes an edit as saved when the reminder read back holds it', async () => {
			lost(updateEntry, { recur_months: 6 })
			const wrapper = await sheet(OWN)
			await field(wrapper, 'Repeat every (months)').vm.$emit('update:modelValue', '6')

			await click(wrapper, 'Save')
			await click(wrapper, 'Try again')

			expect(updateEntry).toHaveBeenCalledTimes(2)
			expect(wrapper.emitted('saved')).toHaveLength(1)
		})

		/** Its state is worked out when it is read, and the snooze may have ended by then. */
		it('takes a snooze as made when the reminder read back is snoozed to that day', async () => {
			vi.useFakeTimers({ toFake: ['Date'] })
			vi.setSystemTime(new Date(2026, 8, 22, 10))
			lost(snoozeReminder, { state: 'due', snoozed_until: '2026-09-29' })
			const wrapper = await sheet(OWN)

			await click(wrapper, 'Snooze 1 week')
			await click(wrapper, 'Snooze 1 week')

			expect(snoozeReminder).toHaveBeenCalledTimes(2)
			expect(wrapper.emitted('saved')).toHaveLength(1)
		})

		/** The lost save moved the token the snooze carried. */
		it('snoozes under the token read back when a save before it landed though its answer was lost', async () => {
			vi.mocked(updateEntry).mockRejectedValueOnce(new OfflineError('offline'))
			vi.mocked(snoozeReminder).mockRejectedValueOnce(new ConflictError('stale')).mockResolvedValue(OWN)
			vi.mocked(listReminders).mockResolvedValue([{ ...OWN, recur_months: 6, updated_at: 1700000500 }])
			const wrapper = await sheet(OWN)
			await field(wrapper, 'Repeat every (months)').vm.$emit('update:modelValue', '6')

			await click(wrapper, 'Save')
			await click(wrapper, 'Snooze 1 week')

			expect(vi.mocked(snoozeReminder).mock.calls[1][1]).toEqual(expect.objectContaining({ updated_at: 1700000500 }))
			expect(wrapper.emitted('saved')).toHaveLength(1)
		})

		/** Skipping again would skip the next occurrence too. */
		it('takes a skip as made when the reminder read back has moved on to its next occurrence', async () => {
			lost(dismissReminder, { occurrence: 4, due_date: '2027-12-31' })
			const wrapper = await sheet({ ...OWN, occurrence: 3 })

			await click(wrapper, 'Skip this time')
			await click(wrapper, 'Skip this time')

			expect(dismissReminder).toHaveBeenCalledTimes(2)
			expect(wrapper.emitted('saved')).toHaveLength(1)
		})

		/** One that does not recur is left dismissed, and the server refuses its retry as over. */
		it('takes a skip of a reminder that does not recur as made when it reads back dismissed', async () => {
			vi.mocked(dismissReminder)
				.mockRejectedValueOnce(new OfflineError('offline'))
				.mockRejectedValueOnce(new RefusedError('this occurrence is over', ''))
			vi.mocked(listReminders).mockResolvedValue([{ ...OWN, recur_months: null, state: 'dismissed', updated_at: 1700000500 }])
			const wrapper = await sheet({ ...OWN, recur_months: null })

			await click(wrapper, 'Skip this time')
			await click(wrapper, 'Skip this time')

			expect(wrapper.emitted('saved')).toHaveLength(1)
			expect(noted(wrapper)).toBe('')
		})

		it('still offers to save anyway when the reminder read back holds somebody else\'s values', async () => {
			lost(updateEntry, { recur_months: 24 })
			const wrapper = await sheet(OWN)
			await field(wrapper, 'Repeat every (months)').vm.$emit('update:modelValue', '6')

			await click(wrapper, 'Save')
			await click(wrapper, 'Try again')

			expect(wrapper.emitted('saved')).toBeUndefined()
			expect(noted(wrapper)).toContain('This reminder was changed somewhere else')
		})
	})

	/** The server's 404 is English and names the route; the sheet knows it was the reminder. */
	it.each([
		['Save', updateEntry],
		['Snooze 1 week', snoozeReminder],
	])('says the reminder was deleted somewhere else when %s finds it gone', async (label, call) => {
		vi.mocked(call).mockRejectedValueOnce(new NotFoundError('No such vehicle or reminder'))
		const wrapper = await sheet(OWN)

		await click(wrapper, label)

		expect(noted(wrapper)).toBe('This reminder was deleted somewhere else.')
	})

	/** A reminder due at 160 000 km is not due at 160 000 mi; the sheet sends nothing until it is checked. */
	it('keeps a counter typed and reads the vehicle again when its units changed meanwhile', async () => {
		const BY_ODO = { ...OWN, mode: 'odo', due_date: null, recur_months: null, due_odo: 160000 }
		vi.mocked(updateEntry).mockRejectedValueOnce(new UnitsChangedError('The units of the vehicle changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...VEHICLE, odo_unit: 'mi' }))
		// A conversion moved its token too.
		const CONVERTED = { ...BY_ODO, due_odo: 99419, updated_at: 1700000700 }
		vi.mocked(listReminders).mockResolvedValue([CONVERTED])
		const wrapper = await sheet(BY_ODO)

		await field(wrapper, 'Warn before (km)').vm.$emit('update:modelValue', '1500')
		await click(wrapper, 'Save')

		expect(getVehicle).toHaveBeenCalledWith('v-1')
		expect(wrapper.getComponent(NcNoteCard).props()).toMatchObject({ type: 'warning', text: 'The units of this vehicle changed while you had this open. Check the numbers before you save again.' })
		expect(field(wrapper, 'Warn before (mi)').props('modelValue')).toBe('1500')
		expect(updateEntry).toHaveBeenCalledTimes(1)
		expect(wrapper.emitted('saved')).toBeUndefined()

		await field(wrapper, 'Warn before (mi)').vm.$emit('update:modelValue', '900')
		await click(wrapper, 'Save')

		expect(updateEntry).toHaveBeenLastCalledWith('v-1', 'reminder', CONVERTED, expect.objectContaining({ lead_odo: 900, units: { odo_unit: 'mi' } }))
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	/** The stored counters came in the old unit; nobody changed them, so they take the converted ones. */
	it('fills in again the counters nobody changed when the units changed meanwhile', async () => {
		const BY_ODO = { ...OWN, mode: 'odo', due_date: null, recur_months: null, due_odo: 160000, lead_odo: 1000, recur_odo: 15000 }
		vi.mocked(updateEntry).mockRejectedValueOnce(new UnitsChangedError('The units of the vehicle changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...VEHICLE, odo_unit: 'mi' }))
		const CONVERTED = { ...BY_ODO, due_odo: 99419, lead_odo: 621, recur_odo: 9321, updated_at: 1700000700 }
		vi.mocked(listReminders).mockResolvedValue([CONVERTED])
		const wrapper = await sheet(BY_ODO)

		await click(wrapper, 'Save')

		expect(field(wrapper, 'Due at (mi)').props('modelValue')).toBe('99419')
		expect(field(wrapper, 'Warn before (mi)').props('modelValue')).toBe('621')
		expect(field(wrapper, 'Repeat every (mi)').props('modelValue')).toBe('9321')
		await click(wrapper, 'Save')

		expect(updateEntry).toHaveBeenLastCalledWith('v-1', 'reminder', CONVERTED, expect.objectContaining({ due_odo: 99419, lead_odo: 621, recur_odo: 9321, units: { odo_unit: 'mi' } }))
	})

	it('says the reminder is gone when it is not there to read again after the units changed', async () => {
		const BY_ODO = { ...OWN, mode: 'odo', due_date: null, recur_months: null, due_odo: 160000 }
		vi.mocked(updateEntry).mockRejectedValueOnce(new UnitsChangedError('The units of the vehicle changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...VEHICLE, odo_unit: 'mi' }))
		vi.mocked(listReminders).mockResolvedValue([])
		const wrapper = await sheet(BY_ODO)

		await click(wrapper, 'Save')

		expect(noted(wrapper)).toBe('This reminder was deleted somewhere else.')
		expect(field(wrapper, 'Due at (km)').props('modelValue')).toBe('160000')
	})

	/** Its counters would stay in the old unit; sent under the old one, the server refuses them again. */
	it('stays on the old units when the reminder cannot be read again', async () => {
		const BY_ODO = { ...OWN, mode: 'odo', due_date: null, recur_months: null, due_odo: 160000 }
		vi.mocked(updateEntry).mockRejectedValueOnce(new UnitsChangedError('The units of the vehicle changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...VEHICLE, odo_unit: 'mi' }))
		vi.mocked(listReminders).mockRejectedValue(new OfflineError('offline'))
		const wrapper = await sheet(BY_ODO)

		await click(wrapper, 'Save')
		await click(wrapper, 'Save')

		expect(field(wrapper, 'Due at (km)').props('modelValue')).toBe('160000')
		expect(updateEntry).toHaveBeenLastCalledWith('v-1', 'reminder', BY_ODO, expect.objectContaining({ due_odo: 160000, units: { odo_unit: 'km' } }))
	})
})

describe('closing the sheet', () => {
	it('closes on Esc and on Cancel', async () => {
		const wrapper = await sheet()

		await wrapper.find('.sheet').trigger('keydown.esc')
		await click(wrapper, 'Cancel')

		expect(wrapper.emitted('close')).toHaveLength(2)
	})

	/** Esc in a date field belongs to the picker the browser opened (VehicleSheet.vue says why). */
	it('stays open on Esc in a date field', async () => {
		const wrapper = await sheet(OWN)

		await field(wrapper, 'Due date').trigger('keydown.esc')
		await field(wrapper, 'Snooze until').trigger('keydown.esc')

		expect(wrapper.emitted('close')).toBeUndefined()
	})

	it('stays open while a save is in flight', async () => {
		vi.mocked(updateEntry).mockReturnValue(new Promise(() => {}))
		const wrapper = await sheet(OWN)

		await click(wrapper, 'Save')
		await wrapper.find('.sheet').trigger('keydown.esc')

		expect(wrapper.emitted('close')).toBeUndefined()
	})
})
