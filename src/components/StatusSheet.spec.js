/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { changeOutage, ConflictError, endOutage, getVehicle, listOutages, OfflineError, OutageConflictError, RefusedError, setStatus } from '../services/api.js'
import StatusSheet from './StatusSheet.vue'
import WorkshopField from './WorkshopField.vue'

vi.mock('../services/api.js', async (original) => ({
	...await original(),
	changeOutage: vi.fn(),
	endOutage: vi.fn(),
	getVehicle: vi.fn(),
	listOutages: vi.fn(),
	setStatus: vi.fn(),
}))

vi.mock('@nextcloud/auth', async (original) => ({
	...await original(),
	getCurrentUser: () => ({ uid: 'me' }),
}))

/** Local noon on 4 March 2031, a whole minute, as the picker holds one. */
const NOW = new Date(2031, 2, 4, 12, 0)
const SECONDS = NOW.getTime() / 1000
const OFF = -NOW.getTimezoneOffset()
const HERE = Intl.DateTimeFormat().resolvedOptions().timeZone

const VEHICLE = { uuid: 'v-1', updated_at: 1700000000, plate: 'B-XY 123', lifecycle: 'active', may: ['view', 'log', 'edit'], status: null }
const STATUS = { outage: 'o-1', value: 'workshop', started_at: SECONDS - 86400, started_at_off: OFF, started_at_tz: HERE, expected_back: '2031-03-06', workshop: 'Müller', note: 'Gearbox', updated_at: 1930000000 }
const IN_WORKSHOP = { ...VEHICLE, status: STATUS }
const OUTAGE = /** @type {any} */ ({ uuid: 'o-1', status: 'workshop', started_at: SECONDS - 86400, started_at_off: OFF, ended_at: null, ended_at_off: null, ended_by: null, updated_at: 1930000000 })

/**
 * @param {object} [vehicle] - whose status it is
 * @return {import('@vue/test-utils').VueWrapper} the sheet
 */
function sheet(vehicle = VEHICLE) {
	return shallowMount(StatusSheet, {
		props: { vehicle },
		global: {
			renderStubDefaultSlot: true,
			stubs: { NcDialog: { template: '<div class="dialog"><slot /><slot name="actions" /></div>' } },
		},
	})
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the sheet
 * @param {any} component - the kind of field
 * @param {string} label - its label
 * @return {any} the field, or undefined
 */
function field(wrapper, component, label) {
	return wrapper.findAllComponents(component).find((/** @type {any} */ one) => one.props('label') === label)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the sheet
 * @param {string} value - the status to pick
 */
async function pick(wrapper, value) {
	await wrapper.findAllComponents(NcCheckboxRadioSwitch).find((/** @type {any} */ one) => one.props('value') === value)?.vm.$emit('update:modelValue', value)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the sheet
 * @param {string} text - the button's words
 * @return {any} the button, or undefined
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
	vi.setSystemTime(NOW)
	vi.mocked(setStatus).mockResolvedValue(OUTAGE)
	vi.mocked(changeOutage).mockResolvedValue(OUTAGE)
	vi.mocked(endOutage).mockResolvedValue(OUTAGE)
})

afterEach(() => {
	vi.useRealTimers()
})

describe('a vehicle that is ready', () => {
	it('opens on Ready, with nothing to save', () => {
		const wrapper = sheet()

		expect(wrapper.findAllComponents(NcCheckboxRadioSwitch).map((one) => one.text())).toEqual(['Ready', 'In the workshop', 'Defective'])
		expect(wrapper.getComponent(NcCheckboxRadioSwitch).props('modelValue')).toBe('ready')
		expect(button(wrapper, 'Save').props('disabled')).toBe(true)
		expect(wrapper.findAllComponents(NcDateTimePickerNative)).toHaveLength(0)
	})

	/** Left alone, the start is the server's now: the reader's clock may run ahead of it. */
	it('goes to the workshop from now on, with the fields of a workshop', async () => {
		const wrapper = sheet()
		await pick(wrapper, 'workshop')
		await wrapper.getComponent(WorkshopField).vm.$emit('update:modelValue', 'Müller')
		await field(wrapper, NcDateTimePickerNative, 'Expected back on').vm.$emit('update:modelValue', new Date(2031, 2, 6))
		await field(wrapper, NcTextArea, 'Note').vm.$emit('update:modelValue', 'Gearbox')

		await press(wrapper, 'Save')

		expect(setStatus).toHaveBeenCalledWith('v-1', {
			status: 'workshop',
			started_at_off: OFF,
			started_at_tz: HERE,
			expected_back: '2031-03-06',
			workshop: 'Müller',
			note: 'Gearbox',
			client_uuid: expect.any(String),
		})
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	it('sends a start the person picked, and refuses one in the future itself', async () => {
		const wrapper = sheet()
		await pick(wrapper, 'defective')
		await field(wrapper, NcDateTimePickerNative, 'Since').vm.$emit('update:modelValue', new Date(NOW.getTime() + 3600 * 1000))
		await press(wrapper, 'Save')

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('This time is still to come. A status starts and ends now or in the past.')
		expect(setStatus).not.toHaveBeenCalled()

		await field(wrapper, NcDateTimePickerNative, 'Since').vm.$emit('update:modelValue', new Date(NOW.getTime() - 3600 * 1000))
		await press(wrapper, 'Try again')

		expect(setStatus).toHaveBeenCalledWith('v-1', expect.objectContaining({ status: 'defective', started_at: SECONDS - 3600 }))
	})

	/** An emptied field is not "now": the person took the time away. */
	it('asks for the time once it was emptied', async () => {
		const wrapper = sheet()
		await pick(wrapper, 'defective')
		await field(wrapper, NcDateTimePickerNative, 'Since').vm.$emit('update:modelValue', null)

		await press(wrapper, 'Save')

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('A status needs the time it began or ended.')
		expect(setStatus).not.toHaveBeenCalled()
	})

	/** What an untouched time shows is what the server stamps, however long the sheet was open. */
	it('shows the time as it goes by until one is picked', async () => {
		vi.useFakeTimers({ toFake: ['Date', 'setInterval', 'clearInterval'], now: NOW })
		const wrapper = sheet()
		await pick(wrapper, 'defective')
		const since = () => field(wrapper, NcDateTimePickerNative, 'Since').props('modelValue')

		await vi.advanceTimersByTimeAsync(25 * 60 * 1000)
		expect(since()).toEqual(new Date(NOW.getTime() + 25 * 60 * 1000))

		await field(wrapper, NcDateTimePickerNative, 'Since').vm.$emit('update:modelValue', NOW)
		await vi.advanceTimersByTimeAsync(60 * 1000)
		expect(since()).toEqual(NOW)
		wrapper.unmount()
	})

	/** A hint, never a refusal. */
	it('asks what is broken while the note of a defective vehicle is empty, and saves without it', async () => {
		const wrapper = sheet()
		await pick(wrapper, 'defective')
		const hint = 'A short note helps the others: what is broken, and can the vehicle still be driven?'

		expect(wrapper.text()).toContain(hint)
		expect(wrapper.findComponent(WorkshopField).exists()).toBe(false)
		expect(field(wrapper, NcDateTimePickerNative, 'Expected back on')).toBeUndefined()
		await press(wrapper, 'Save')
		expect(setStatus).toHaveBeenCalledWith('v-1', expect.objectContaining({ status: 'defective', note: '' }))

		await field(wrapper, NcTextArea, 'Note').vm.$emit('update:modelValue', 'No brakes')
		expect(wrapper.text()).not.toContain(hint)
	})

	it('says who sees it', async () => {
		const wrapper = sheet()
		await pick(wrapper, 'workshop')

		expect(wrapper.text()).toContain('Everyone who can see this vehicle sees its status and the note.')
	})
})

describe('a vehicle with a status', () => {
	it('opens on it and changes the open one under its token', async () => {
		const wrapper = sheet(IN_WORKSHOP)
		expect(/** @type {any} */ (wrapper.getComponent(WorkshopField)).props('modelValue')).toBe('Müller')
		expect(field(wrapper, NcDateTimePickerNative, 'Since').props('modelValue')).toEqual(new Date(NOW.getTime() - 86400 * 1000))
		await field(wrapper, NcDateTimePickerNative, 'Expected back on').vm.$emit('update:modelValue', null)

		await press(wrapper, 'Save')

		expect(changeOutage).toHaveBeenCalledWith('v-1', { uuid: 'o-1', updated_at: 1930000000 }, {
			started_at: STATUS.started_at,
			started_at_off: OFF,
			started_at_tz: HERE,
			expected_back: null,
			workshop: 'Müller',
			note: 'Gearbox',
		})
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	it('switches to the other status, naming the one it ends', async () => {
		const wrapper = sheet(IN_WORKSHOP)
		await pick(wrapper, 'defective')
		expect(field(wrapper, NcTextArea, 'Note').props('modelValue')).toBe('')

		await press(wrapper, 'Save')

		expect(setStatus).toHaveBeenCalledWith('v-1', expect.objectContaining({ status: 'defective', replaces: 'o-1', updated_at: 1930000000 }))
	})

	it('goes back to ready from now on, or from the moment picked', async () => {
		const wrapper = sheet(IN_WORKSHOP)
		await pick(wrapper, 'ready')
		await press(wrapper, 'Save')

		expect(endOutage).toHaveBeenLastCalledWith('v-1', { uuid: 'o-1', updated_at: 1930000000 }, { ended_at_off: OFF, ended_at_tz: HERE })

		await field(wrapper, NcDateTimePickerNative, 'Ready since').vm.$emit('update:modelValue', new Date(NOW.getTime() - 3600 * 1000))
		await press(wrapper, 'Save')

		expect(endOutage).toHaveBeenLastCalledWith('v-1', expect.anything(), expect.objectContaining({ ended_at: SECONDS - 3600 }))
	})
})

/** The server stamps seconds, and the picker shows none. */
describe('a time picked at the minute the status began', () => {
	const HALF = { ...VEHICLE, status: { ...STATUS, started_at: STATUS.started_at + 30 } }
	const MINUTE = new Date(STATUS.started_at * 1000)

	it('is the start as stored, moved and put back', async () => {
		const wrapper = sheet(HALF)
		await field(wrapper, NcDateTimePickerNative, 'Since').vm.$emit('update:modelValue', MINUTE)

		await press(wrapper, 'Save')

		expect(changeOutage).toHaveBeenCalledWith('v-1', expect.anything(), expect.objectContaining({ started_at: STATUS.started_at + 30 }))
	})

	it('ends the status where it began, and not before', async () => {
		const wrapper = sheet(HALF)
		await pick(wrapper, 'ready')
		await field(wrapper, NcDateTimePickerNative, 'Ready since').vm.$emit('update:modelValue', MINUTE)

		await press(wrapper, 'Save')

		expect(endOutage).toHaveBeenCalledWith('v-1', expect.anything(), expect.objectContaining({ ended_at: STATUS.started_at + 30 }))
	})

	it('switches where it began, and not before', async () => {
		const wrapper = sheet(HALF)
		await pick(wrapper, 'defective')
		await field(wrapper, NcDateTimePickerNative, 'Since').vm.$emit('update:modelValue', MINUTE)

		await press(wrapper, 'Save')

		expect(setStatus).toHaveBeenCalledWith('v-1', expect.objectContaining({ started_at: STATUS.started_at + 30 }))
	})
})

describe('a refused save', () => {
	/** Another manager was quicker: the choice stays, and goes out against what stands now. */
	it('says the status moved on, and saves over it when asked', async () => {
		vi.mocked(setStatus).mockRejectedValueOnce(new OutageConflictError('another outage', OUTAGE))
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ (IN_WORKSHOP))
		const wrapper = sheet()
		await pick(wrapper, 'defective')

		await press(wrapper, 'Save')
		expect(wrapper.getComponent(NcNoteCard).props('type')).toBe('warning')

		await press(wrapper, 'Save anyway')

		expect(setStatus).toHaveBeenLastCalledWith('v-1', expect.objectContaining({ status: 'defective', replaces: 'o-1', updated_at: 1930000000 }))
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	it('reads the token anew after a change made elsewhere', async () => {
		vi.mocked(changeOutage).mockRejectedValueOnce(new ConflictError('changed'))
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...IN_WORKSHOP, status: { ...STATUS, updated_at: 1930000999 } }))
		const wrapper = sheet(IN_WORKSHOP)

		await press(wrapper, 'Save')
		await press(wrapper, 'Save anyway')

		expect(changeOutage).toHaveBeenLastCalledWith('v-1', { uuid: 'o-1', updated_at: 1930000999 }, expect.anything())
	})

	it('names the outage a start picked in the past falls into', async () => {
		vi.mocked(setStatus).mockRejectedValueOnce(new OutageConflictError('another outage', { ...OUTAGE, uuid: 'o-0', started_at: 1929000000, started_at_off: 0, ended_at: 1929003600, ended_at_off: 0 }))
		const wrapper = sheet()
		await pick(wrapper, 'defective')

		await press(wrapper, 'Save')

		expect(wrapper.getComponent(NcNoteCard).props('text')).toMatch(/^The vehicle already has a status for this time: In the workshop, Feb 16, 2031/)
		expect(button(wrapper, 'Save anyway')).toBeUndefined()
	})

	it('puts the reasons a person can meet into words', async () => {
		vi.mocked(setStatus).mockRejectedValueOnce(new RefusedError('the vehicle is disposed of', 'disposed'))
		const wrapper = sheet()
		await pick(wrapper, 'defective')

		await press(wrapper, 'Save')

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('This vehicle is disposed of, so it takes no status.')
	})

	/** The lost try may have written this status, and an outage keeps the one it has. */
	it('keeps the status chosen once an answer was lost, and sends the same one again', async () => {
		vi.mocked(setStatus).mockRejectedValueOnce(new OfflineError('No connection to the server.'))
		const wrapper = sheet()
		await pick(wrapper, 'defective')
		await press(wrapper, 'Save')

		expect(wrapper.getComponent(NcCheckboxRadioSwitch).props('disabled')).toBe(true)
		expect(wrapper.text()).toContain('The last save may have gone through, so the status stays until a save succeeds.')
		await press(wrapper, 'Try again')

		const sent = vi.mocked(setStatus).mock.calls.map(([, fields]) => fields.client_uuid)
		expect(sent[1]).toBe(sent[0])
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	/** The lost try landed and another made the vehicle ready since: a note on that past row is not the status asked for. */
	it('does not take an outage ended meanwhile for the status it set', async () => {
		vi.mocked(setStatus)
			.mockRejectedValueOnce(new OfflineError('offline'))
			.mockResolvedValueOnce({ ...OUTAGE, status: 'defective', ended_at: SECONDS, ended_at_off: OFF, ended_by: 'other' })
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ (VEHICLE))
		const wrapper = sheet()
		await pick(wrapper, 'defective')
		await press(wrapper, 'Save')
		await field(wrapper, NcTextArea, 'Note').vm.$emit('update:modelValue', 'No brakes')

		await press(wrapper, 'Try again')
		expect(wrapper.emitted('saved')).toBeUndefined()
		expect(changeOutage).not.toHaveBeenCalled()
		await press(wrapper, 'Save anyway')

		const sent = vi.mocked(setStatus).mock.calls.map(([, fields]) => fields.client_uuid)
		expect(sent[2]).not.toBe(sent[0])
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	/** Its lost try ended the outage, so the retry's token is old: the reader's own end is the answer. */
	it('takes its own end as saved after a lost answer', async () => {
		vi.mocked(endOutage).mockRejectedValueOnce(new OfflineError('offline')).mockRejectedValueOnce(new ConflictError('changed'))
		vi.mocked(listOutages).mockResolvedValue([{ ...OUTAGE, ended_at: SECONDS, ended_at_off: OFF, ended_by: 'me' }])
		const wrapper = sheet(IN_WORKSHOP)
		await pick(wrapper, 'ready')

		await press(wrapper, 'Save')
		await press(wrapper, 'Try again')

		expect(endOutage).toHaveBeenCalledTimes(2)
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	/** The server stamped the start, and the reader's clock may run behind it. */
	it('changes a status that began after the reader\'s now, as their clock has it', async () => {
		const wrapper = sheet({ ...VEHICLE, status: { ...STATUS, started_at: SECONDS + 300 } })
		await field(wrapper, NcTextArea, 'Note').vm.$emit('update:modelValue', 'Clutch')

		await press(wrapper, 'Save')

		expect(changeOutage).toHaveBeenCalledWith('v-1', expect.anything(), expect.objectContaining({ started_at: SECONDS + 300, note: 'Clutch' }))
	})

	/** The lost try wrote nothing, and a second outage of the same status would be refused for good. */
	it('writes over the same status another set while an answer was lost', async () => {
		vi.mocked(setStatus)
			.mockRejectedValueOnce(new OfflineError('offline'))
			.mockRejectedValueOnce(new OutageConflictError('another outage', { ...OUTAGE, status: 'defective' }))
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...VEHICLE, status: { ...STATUS, value: 'defective' } }))
		const wrapper = sheet()
		await pick(wrapper, 'defective')
		await field(wrapper, NcTextArea, 'Note').vm.$emit('update:modelValue', 'No brakes')

		await press(wrapper, 'Save')
		await press(wrapper, 'Try again')
		await press(wrapper, 'Save anyway')

		expect(setStatus).toHaveBeenCalledTimes(2)
		expect(changeOutage).toHaveBeenCalledWith('v-1', { uuid: 'o-1', updated_at: 1930000000 }, expect.objectContaining({ note: 'No brakes' }))
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	/** The end landed as first sent, and an ended outage is not ended again but corrected. */
	it('moves the end when another time was picked after a lost answer', async () => {
		vi.mocked(endOutage).mockRejectedValueOnce(new OfflineError('offline')).mockRejectedValueOnce(new ConflictError('changed'))
		const landed = { ...OUTAGE, ended_at: SECONDS, ended_at_off: OFF, ended_by: 'me', updated_at: 1930000500 }
		vi.mocked(listOutages).mockResolvedValue([landed])
		vi.mocked(changeOutage).mockRejectedValueOnce(new RefusedError('ends before', 'ends_before_start'))
		const wrapper = sheet(IN_WORKSHOP)
		await pick(wrapper, 'ready')
		await press(wrapper, 'Save')
		await field(wrapper, NcDateTimePickerNative, 'Ready since').vm.$emit('update:modelValue', new Date(NOW.getTime() - 48 * 3600 * 1000))

		await press(wrapper, 'Try again')
		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('The vehicle cannot be ready again before the status began.')
		await field(wrapper, NcDateTimePickerNative, 'Ready since').vm.$emit('update:modelValue', new Date(NOW.getTime() - 3600 * 1000))

		await press(wrapper, 'Try again')

		expect(endOutage).toHaveBeenCalledTimes(2)
		expect(changeOutage).toHaveBeenLastCalledWith('v-1', landed, expect.objectContaining({ ended_at: SECONDS - 3600 }))
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})
})

describe('closing the sheet', () => {
	it('closes on Esc and on Cancel, but not while a save is in flight', async () => {
		vi.mocked(endOutage).mockReturnValue(new Promise(() => {}))
		const wrapper = sheet(IN_WORKSHOP)
		await wrapper.find('.sheet').trigger('keydown.esc')
		await press(wrapper, 'Cancel')
		expect(wrapper.emitted('close')).toHaveLength(2)

		await pick(wrapper, 'ready')
		await press(wrapper, 'Save')
		await wrapper.find('.sheet').trigger('keydown.esc')

		expect(wrapper.emitted('close')).toHaveLength(2)
	})

	/** What stands may be the try nobody heard back from, so the page reads it. */
	it('says on closing whether a save was tried', async () => {
		vi.mocked(setStatus).mockRejectedValueOnce(new OfflineError('offline'))
		const wrapper = sheet()
		await press(wrapper, 'Cancel')
		await pick(wrapper, 'defective')
		await press(wrapper, 'Save')
		await press(wrapper, 'Cancel')

		expect(wrapper.emitted('close')).toEqual([[false], [true]])
	})
})
