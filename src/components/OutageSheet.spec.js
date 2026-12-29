/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { changeOutage, ConflictError, listOutages, OfflineError, OutageConflictError, RefusedError } from '../services/api.js'
import OutageSheet from './OutageSheet.vue'
import WorkshopField from './WorkshopField.vue'

vi.mock('../services/api.js', async (original) => ({
	...await original(),
	changeOutage: vi.fn(),
	listOutages: vi.fn(),
}))

/** Local noon on 4 March 2031, a whole minute, as the picker holds one. */
const NOW = new Date(2031, 2, 4, 12, 0)
const SECONDS = NOW.getTime() / 1000
// Subtracted, as a negated zero is no 0 to toEqual(), and UTC has one.
const OFF = 0 - NOW.getTimezoneOffset()
const HERE = Intl.DateTimeFormat().resolvedOptions().timeZone
const HOUR = 3600

const PAST = /** @type {any} */ ({
	uuid: 'o-1',
	status: 'workshop',
	started_at: SECONDS - 5 * HOUR,
	started_at_off: OFF,
	started_at_tz: HERE,
	ended_at: SECONDS - 2 * HOUR,
	ended_at_off: OFF,
	ended_at_tz: HERE,
	ended_by: 'me',
	expected_back: '2031-03-06',
	workshop: 'Müller',
	note: 'Gearbox',
	updated_at: 1930000000,
})
/** What the sheet writes of PAST untouched. */
const SENT = {
	started_at: SECONDS - 5 * HOUR,
	started_at_off: OFF,
	started_at_tz: HERE,
	ended_at: SECONDS - 2 * HOUR,
	ended_at_off: OFF,
	ended_at_tz: HERE,
	workshop: 'Müller',
	note: 'Gearbox',
}

/**
 * @param {object} [outage] - the one it opens on
 * @return {import('@vue/test-utils').VueWrapper} the sheet
 */
function sheet(outage = PAST) {
	return shallowMount(OutageSheet, {
		props: { vehicle: 'v-1', outage },
		global: {
			renderStubDefaultSlot: true,
			stubs: { NcDialog: { template: '<div class="dialog"><slot /><slot name="actions" /></div>' } },
		},
	})
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the sheet
 * @param {string} label - the picker's
 * @param {Date|null} date - what to pick
 */
async function pick(wrapper, label, date) {
	await wrapper.findAllComponents(NcDateTimePickerNative).find((/** @type {any} */ one) => one.props('label') === label)?.vm.$emit('update:modelValue', date)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the sheet
 * @param {string} text - the button's words
 */
async function press(wrapper, text) {
	await wrapper.findAllComponents(NcButton).find((one) => one.text() === text)?.vm.$emit('click')
	await flushPromises()
}

beforeEach(() => {
	vi.resetAllMocks()
	vi.useFakeTimers({ toFake: ['Date'] })
	vi.setSystemTime(NOW)
	vi.mocked(changeOutage).mockResolvedValue(PAST)
})

afterEach(() => {
	vi.useRealTimers()
})

describe('a past outage', () => {
	/** The picker shows no seconds, so the minute it was opened on is the moment stored. */
	it('keeps the seconds of a time moved and put back', async () => {
		const wrapper = sheet({ ...PAST, started_at: PAST.started_at + 30, ended_at: PAST.ended_at + 40 })
		await pick(wrapper, 'Since', new Date(PAST.started_at * 1000))
		await pick(wrapper, 'Until', new Date(PAST.ended_at * 1000))

		await press(wrapper, 'Save')

		expect(changeOutage).toHaveBeenCalledWith('v-1', expect.anything(), { ...SENT, started_at: SENT.started_at + 30, ended_at: SENT.ended_at + 40 })
	})

	it('ends where it began when both are the same minute', async () => {
		const wrapper = sheet({ ...PAST, started_at: PAST.started_at + 30 })
		await pick(wrapper, 'Until', new Date(PAST.started_at * 1000))

		await press(wrapper, 'Save')

		expect(changeOutage).toHaveBeenCalledWith('v-1', expect.anything(), expect.objectContaining({ started_at: SENT.started_at + 30, ended_at: SENT.started_at + 30 }))
	})

	it('is changed in its times, its workshop and its note, under its token', async () => {
		const wrapper = sheet()
		await pick(wrapper, 'Until', new Date(NOW.getTime() - HOUR * 1000))
		await wrapper.getComponent(WorkshopField).vm.$emit('update:modelValue', 'Schulze')
		await wrapper.getComponent(NcTextArea).vm.$emit('update:modelValue', 'Clutch')

		await press(wrapper, 'Save')

		expect(changeOutage).toHaveBeenCalledWith('v-1', PAST, { ...SENT, ended_at: SECONDS - HOUR, workshop: 'Schulze', note: 'Clutch' })
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	it('has no workshop when it was defective', async () => {
		const wrapper = sheet({ ...PAST, status: 'defective', workshop: null })

		expect(wrapper.findComponent(WorkshopField).exists()).toBe(false)
		await press(wrapper, 'Save')
		expect(vi.mocked(changeOutage).mock.calls[0][2]).not.toHaveProperty('workshop')
	})

	it('refuses a time that is missing or to come itself', async () => {
		const wrapper = sheet()
		await pick(wrapper, 'Until', null)
		await press(wrapper, 'Save')
		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('A status needs the time it began or ended.')

		await pick(wrapper, 'Until', new Date(NOW.getTime() + HOUR * 1000))
		await press(wrapper, 'Try again')
		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('This time is still to come. A status starts and ends now or in the past.')
		expect(changeOutage).not.toHaveBeenCalled()
	})

	it('names the outage in the way, and words the other refusals', async () => {
		vi.mocked(changeOutage)
			.mockRejectedValueOnce(new OutageConflictError('another outage', { ...PAST, uuid: 'o-2', status: 'defective', ended_at: null }))
			.mockRejectedValueOnce(new RefusedError('ends before', 'ends_before_start'))
		const wrapper = sheet()

		await press(wrapper, 'Save')
		expect(wrapper.getComponent(NcNoteCard).props('text')).toMatch(/^The vehicle already has a status for this time: Defective since Mar 4, 2031/)

		await press(wrapper, 'Try again')
		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('The vehicle cannot be ready again before the status began.')
		expect(wrapper.emitted('saved')).toBeUndefined()
	})

	it('reads the token anew after a change made elsewhere, when asked', async () => {
		vi.mocked(changeOutage).mockRejectedValueOnce(new ConflictError('changed'))
		vi.mocked(listOutages).mockResolvedValue([{ ...PAST, updated_at: 1930000999 }])
		const wrapper = sheet()

		await press(wrapper, 'Save')
		expect(wrapper.getComponent(NcNoteCard).props('type')).toBe('warning')
		await press(wrapper, 'Save anyway')

		expect(changeOutage).toHaveBeenLastCalledWith('v-1', expect.objectContaining({ updated_at: 1930000999 }), SENT)
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	it('says an outage deleted meanwhile is gone', async () => {
		vi.mocked(changeOutage).mockRejectedValueOnce(new ConflictError('changed'))
		vi.mocked(listOutages).mockResolvedValue([])
		const wrapper = sheet()

		await press(wrapper, 'Save')
		await press(wrapper, 'Save anyway')

		expect(wrapper.getComponent(NcNoteCard).props('text')).toBe('This is no longer there: it was deleted somewhere else, or your access to it ended.')
		expect(changeOutage).toHaveBeenCalledTimes(1)
	})

	/** The lost try moved the token, and what stands is what it sent. */
	it('takes its own change as saved after a lost answer', async () => {
		vi.mocked(changeOutage).mockRejectedValueOnce(new OfflineError('offline')).mockRejectedValueOnce(new ConflictError('changed'))
		vi.mocked(listOutages).mockResolvedValue([{ ...PAST, updated_at: 1930000999 }])
		const wrapper = sheet()

		await press(wrapper, 'Save')
		await press(wrapper, 'Try again')

		expect(changeOutage).toHaveBeenCalledTimes(2)
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})
})

it('says on closing whether a save was tried, and does not close during one', async () => {
	vi.mocked(changeOutage).mockReturnValue(new Promise(() => {}))
	const wrapper = sheet()
	await press(wrapper, 'Cancel')
	await press(wrapper, 'Save')
	await wrapper.find('.sheet').trigger('keydown.esc')

	expect(wrapper.emitted('close')).toEqual([[false]])
})
