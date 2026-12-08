/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { ConflictError, createReminder, OfflineError, UnansweredError, updateEntry } from '../services/api.js'
import { useVehiclesStore } from '../store/index.js'
import InspectionSticker from './InspectionSticker.vue'

vi.mock('../services/api.js', async (original) => ({
	...await original(),
	createReminder: vi.fn(),
	updateEntry: vi.fn(),
}))

/** @type {any} */
const HU_AU = { key: 'hu_au', mode: 'date', recur_months: 24, recur_odo: null, lead_odo: null, first_due_months: 36 }

/**
 * @param {string|null} firstReg - the vehicle's first registration
 * @return {import('@vue/test-utils').VueWrapper} the question
 */
function sticker(firstReg) {
	return shallowMount(InspectionSticker, {
		props: { vehicle: { uuid: 'v-1', first_reg: firstReg }, template: HU_AU },
		global: { renderStubDefaultSlot: true },
	})
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the question
 * @return {any} the month select
 */
function month(wrapper) {
	return wrapper.findComponent(NcSelect)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the question
 * @return {any} the year field
 */
function year(wrapper) {
	return wrapper.findComponent(NcTextField)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the question
 * @return {Promise<void>} when the save has been answered
 */
async function save(wrapper) {
	await /** @type {any} */ (wrapper.findComponent(NcButton)).vm.$emit('click')
	await flushPromises()
}

beforeEach(() => {
	setActivePinia(createPinia())
	vi.resetAllMocks()
	vi.useFakeTimers({ toFake: ['Date'] })
	vi.setSystemTime(new Date(2026, 8, 22, 12))
	vi.mocked(createReminder).mockImplementation(async (uuid, fields) => /** @type {any} */ ({ uuid: 'r-hu', ...fields }))
})

afterEach(() => {
	vi.useRealTimers()
})

describe('the HU/AU sticker question', () => {
	it('asks for the month and year on the sticker', () => {
		const wrapper = sticker(null)

		expect(wrapper.text()).toContain('When is the next HU/AU?')
		expect(month(wrapper).props('modelValue')).toBeNull()
		expect(year(wrapper).props('modelValue')).toBe('')
	})

	/** The 36-month rule: a car registered in March 2024 is first inspected by March 2027. */
	it('prefills a young vehicle from its first inspection', () => {
		const wrapper = sticker('2024-03-15')

		expect(month(wrapper).props('modelValue').id).toBe(3)
		expect(year(wrapper).props('modelValue')).toBe('2027')
	})

	it('leaves an older vehicle to the sticker', () => {
		const wrapper = sticker('2020-03-15')

		expect(month(wrapper).props('modelValue')).toBeNull()
	})

	it('writes an HU/AU due by the last day of that month, and says so', async () => {
		const wrapper = sticker(null)
		await month(wrapper).vm.$emit('update:modelValue', month(wrapper).props('options')[1])
		await year(wrapper).vm.$emit('update:modelValue', '2028')

		await save(wrapper)

		expect(createReminder).toHaveBeenCalledWith('v-1', { template_key: 'hu_au', due_date: '2028-02-29', client_uuid: expect.any(String) })
		expect(wrapper.emitted('saved')).toHaveLength(1)
		expect(useVehiclesStore().reminded).toBe(1)
	})

	it('takes no second answer while the first is being shown', async () => {
		const wrapper = sticker('2024-03-15')

		await save(wrapper)

		expect(wrapper.findComponent(NcButton).props('disabled')).toBe(true)
	})

	it('writes nothing without a month and a year', async () => {
		const wrapper = sticker(null)
		await year(wrapper).vm.$emit('update:modelValue', '27')

		await save(wrapper)

		expect(createReminder).not.toHaveBeenCalled()
		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('Pick the month and year on the sticker.')
	})

	it('keeps the answer when the write fails', async () => {
		vi.mocked(createReminder).mockRejectedValueOnce(new Error('The server answered 500'))
		const wrapper = sticker('2024-03-15')

		await save(wrapper)

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('The server answered 500')
		expect(year(wrapper).props('modelValue')).toBe('2027')
		expect(wrapper.emitted('saved')).toBeUndefined()
	})
})

describe('the HU/AU sticker after a lost answer', () => {
	/** The reminder as the server stores the first try: the template filled the rest. */
	const STORED = {
		uuid: 'r-hu',
		template_key: 'hu_au',
		title: null,
		mode: 'date',
		due_date: '2027-03-31',
		due_odo: null,
		lead_odo: null,
		recur_months: 24,
		recur_odo: null,
		warn_month_before: true,
		warn_month_start: false,
		warn_due_date: true,
		updated_at: 1700,
		deleted_at: null,
	}

	it('sends every try under one client_uuid, so a retry adds no second HU/AU', async () => {
		vi.mocked(createReminder)
			.mockRejectedValueOnce(new OfflineError('offline'))
			.mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			.mockResolvedValueOnce(/** @type {any} */ (STORED))
		const wrapper = sticker('2024-03-15')

		await save(wrapper)
		await save(wrapper)
		await save(wrapper)

		const uuids = vi.mocked(createReminder).mock.calls.map(([, fields]) => /** @type {any} */ (fields).client_uuid)
		expect(uuids).toHaveLength(3)
		expect(uuids[0]).toEqual(expect.any(String))
		expect(new Set(uuids).size).toBe(1)
		expect(updateEntry).not.toHaveBeenCalled()
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	it('writes a month corrected after the lost answer over the reminder the lost try wrote', async () => {
		vi.mocked(createReminder)
			.mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			.mockResolvedValueOnce(/** @type {any} */ (STORED))
		vi.mocked(updateEntry).mockImplementation(async (uuid, type, row, fields) => /** @type {any} */ ({ ...row, ...fields, updated_at: 1800 }))
		const wrapper = sticker('2024-03-15')
		await save(wrapper)

		await month(wrapper).vm.$emit('update:modelValue', month(wrapper).props('options')[4])
		await save(wrapper)

		// An edit is a full replace, so the rest of the reminder travels as it stands.
		expect(updateEntry).toHaveBeenCalledWith('v-1', 'reminder', STORED, {
			mode: 'date',
			due_date: '2027-05-31',
			recur_months: 24,
			warn_month_before: true,
			warn_month_start: false,
			warn_due_date: true,
		})
		expect(wrapper.emitted('saved')).toHaveLength(1)
	})

	it('tells the banner to read the list again only once the correction is written', async () => {
		vi.mocked(createReminder)
			.mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			.mockResolvedValueOnce(/** @type {any} */ (STORED))
		/** @type {number[]} */
		const seen = []
		vi.mocked(updateEntry).mockImplementation(async (uuid, type, row, fields) => {
			seen.push(useVehiclesStore().reminded)

			return /** @type {any} */ ({ ...row, ...fields, updated_at: 1800 })
		})
		const wrapper = sticker('2024-03-15')
		await save(wrapper)

		await month(wrapper).vm.$emit('update:modelValue', month(wrapper).props('options')[4])
		await save(wrapper)

		expect(seen).toEqual([0])
		expect(useVehiclesStore().reminded).toBe(1)
	})

	it('says the reminder stands when the correction is refused', async () => {
		vi.mocked(createReminder)
			.mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			.mockResolvedValueOnce(/** @type {any} */ (STORED))
		vi.mocked(updateEntry).mockRejectedValueOnce(new ConflictError('changed'))
		const wrapper = sticker('2024-03-15')
		await save(wrapper)

		await month(wrapper).vm.$emit('update:modelValue', month(wrapper).props('options')[4])
		await save(wrapper)

		expect(wrapper.findComponent(NcNoteCard).props('text')).toContain('This was saved already, without your last changes.')
		expect(wrapper.findComponent(NcButton).props('disabled')).toBe(false)
		expect(wrapper.emitted('saved')).toBeUndefined()
		// The banner lists the reminder that stands, so it asks no more.
		expect(useVehiclesStore().reminded).toBe(1)
	})

	it('claims nothing about the correction whose own answer was lost', async () => {
		vi.mocked(createReminder)
			.mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			.mockResolvedValueOnce(/** @type {any} */ (STORED))
		vi.mocked(updateEntry).mockRejectedValueOnce(new UnansweredError('The server answered 502'))
		const wrapper = sticker('2024-03-15')
		await save(wrapper)

		await month(wrapper).vm.$emit('update:modelValue', month(wrapper).props('options')[4])
		await save(wrapper)

		expect(wrapper.findComponent(NcNoteCard).props('text')).not.toContain('without your last changes')
	})
})
