/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { ConflictError, createCostCentre, deleteCostCentre, listCostCentres, NotFoundError, OfflineError, RefusedError, UnansweredError, updateCostCentre } from '../services/api.js'
import CostCentreList from './CostCentreList.vue'

vi.mock('../services/api.js', async (original) => ({
	...await original(),
	createCostCentre: vi.fn(),
	deleteCostCentre: vi.fn(),
	listCostCentres: vi.fn(),
	updateCostCentre: vi.fn(),
}))
vi.mock('@nextcloud/auth', () => ({
	getCurrentUser: () => ({ uid: 'owner' }),
	getRequestToken: () => 'token',
}))

const SALES = { uuid: 'c-1', user_id: 'owner', code: '4711', name: 'Sales', archived: false, created_at: 1, updated_at: 10 }
const OLD = { uuid: 'c-2', user_id: 'owner', code: null, name: 'Old project', archived: true, created_at: 2, updated_at: 20 }
/** The list of an owner whose vehicle the user drives: read along, never shown here. */
const THEIRS = { uuid: 'c-3', user_id: 'boss', code: null, name: 'Pool', archived: false, created_at: 3, updated_at: 30 }

/**
 * @return {Promise<import('@vue/test-utils').VueWrapper>} the list, past its first read
 */
async function list() {
	const wrapper = shallowMount(CostCentreList, { global: { renderStubDefaultSlot: true } })
	await flushPromises()

	return wrapper
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted list
 * @param {string} label - what the button says
 * @param {number} [at] - which of the buttons with that label
 * @return {any} the button
 */
function button(wrapper, label, at = 0) {
	return wrapper.findAllComponents(NcButton).filter((/** @type {any} */ one) => one.text() === label).at(at)
}

/**
 * @param {any} within - the wrapper or a part of it
 * @param {string} label - the field's label
 * @return {any} the field
 */
function field(within, label) {
	return within.findAllComponents(NcTextField).find((/** @type {any} */ one) => one.props('label') === label)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted list
 * @return {string} the message on screen, or nothing
 */
function message(wrapper) {
	return wrapper.findComponent(NcNoteCard).exists() ? String(wrapper.findComponent(NcNoteCard).props('text')) : ''
}

beforeEach(() => {
	vi.clearAllMocks()
	vi.mocked(listCostCentres).mockResolvedValue([SALES, OLD, THEIRS])
})

describe('CostCentreList', () => {
	it('shows the user\'s own list, archived ones marked', async () => {
		const wrapper = await list()

		const names = wrapper.findAll('.centres__name').map((one) => one.text())
		expect(names).toEqual(['4711 Sales', 'Old project (archived)'])
	})

	it('says when the list is empty', async () => {
		vi.mocked(listCostCentres).mockResolvedValue([THEIRS])

		const wrapper = await list()

		expect(wrapper.text()).toContain('No cost centres yet.')
	})

	it('adds a cost centre, an empty code as none, and empties the fields', async () => {
		const added = { ...SALES, uuid: 'c-9', code: null, name: 'Service' }
		vi.mocked(createCostCentre).mockResolvedValue(added)
		const wrapper = await list()
		vi.mocked(listCostCentres).mockResolvedValue([SALES, OLD, added])
		const form = wrapper.find('.centres__add')

		await field(form, 'Code').vm.$emit('update:modelValue', '  ')
		await field(form, 'Name').vm.$emit('update:modelValue', ' Service ')
		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()

		expect(createCostCentre).toHaveBeenCalledWith({ code: null, name: 'Service', client_uuid: expect.any(String) })
		expect(wrapper.findAll('.centres__name').map((one) => one.text())).toContain('Service')
		expect(field(form, 'Name').props('modelValue')).toBe('')
	})

	/** The server's order is its collation's, which a sort in the browser could contradict. */
	it('shows the list in the server\'s order after an add', async () => {
		const added = { ...SALES, uuid: 'c-9', code: null, name: 'Akquise' }
		vi.mocked(createCostCentre).mockResolvedValue(added)
		const wrapper = await list()
		vi.mocked(listCostCentres).mockResolvedValue([added, SALES, OLD])

		await field(wrapper.find('.centres__add'), 'Name').vm.$emit('update:modelValue', 'Akquise')
		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()

		expect(wrapper.findAll('.centres__name').map((one) => one.text())).toEqual(['Akquise', '4711 Sales', 'Old project (archived)'])
		expect(message(wrapper)).toBe('')
	})

	it('keeps an added cost centre on screen when the list cannot be read again', async () => {
		vi.mocked(createCostCentre).mockResolvedValue({ ...SALES, uuid: 'c-9', code: null, name: 'Service' })
		const wrapper = await list()
		vi.mocked(listCostCentres).mockRejectedValue(new Error('offline'))

		await field(wrapper.find('.centres__add'), 'Name').vm.$emit('update:modelValue', 'Service')
		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()

		expect(wrapper.findAll('.centres__name').map((one) => one.text())).toContain('Service')
		expect(message(wrapper)).toBe('')
	})

	/**
	 * A retry answers the record a lost try wrote (docs/api.md#retried-creates), rather than
	 * "another cost centre has the name". The next record is another row.
	 */
	it('adds a record again under the uuid of the try whose answer was lost, the next under its own', async () => {
		const added = { ...SALES, uuid: 'c-9', code: null, name: 'Service' }
		vi.mocked(createCostCentre).mockRejectedValueOnce(new UnansweredError('The server answered 502')).mockResolvedValue(added)
		const wrapper = await list()
		const form = wrapper.find('.centres__add')
		await field(form, 'Name').vm.$emit('update:modelValue', 'Service')
		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()

		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()
		await field(form, 'Name').vm.$emit('update:modelValue', 'Fleet')
		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()

		const sent = vi.mocked(createCostCentre).mock.calls.map(([fields]) => /** @type {{client_uuid: string}} */ (fields).client_uuid)
		expect(sent[0]).toMatch(/^[0-9a-f-]{36}$/)
		expect(sent[1]).toBe(sent[0])
		expect(sent[2]).not.toBe(sent[0])
		expect(updateCostCentre).not.toHaveBeenCalled()
	})

	it('writes a name corrected after a lost answer over the record the retry answered', async () => {
		const added = { ...SALES, uuid: 'c-9', code: null, name: 'Service' }
		vi.mocked(createCostCentre).mockRejectedValueOnce(new OfflineError('No connection to the server.')).mockResolvedValue(added)
		vi.mocked(updateCostCentre).mockResolvedValue({ ...added, name: 'Services', updated_at: 11 })
		const wrapper = await list()
		const form = wrapper.find('.centres__add')
		await field(form, 'Name').vm.$emit('update:modelValue', 'Service')
		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()

		await field(form, 'Name').vm.$emit('update:modelValue', 'Services')
		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()

		expect(updateCostCentre).toHaveBeenCalledWith(added, { code: null, name: 'Services', archived: false })
	})

	/** The form names no archive, so the correction is no way to take one back. */
	it('keeps the record archived that was archived after its lost answer', async () => {
		const added = { ...OLD, uuid: 'c-9', name: 'Service' }
		vi.mocked(createCostCentre).mockRejectedValueOnce(new OfflineError('No connection to the server.')).mockResolvedValue(added)
		vi.mocked(updateCostCentre).mockResolvedValue({ ...added, name: 'Services', updated_at: 21 })
		const wrapper = await list()
		const form = wrapper.find('.centres__add')
		await field(form, 'Name').vm.$emit('update:modelValue', 'Service')
		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()

		await field(form, 'Name').vm.$emit('update:modelValue', 'Services')
		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()

		expect(updateCostCentre).toHaveBeenCalledWith(added, { code: null, name: 'Services', archived: true })
	})

	it('says only that the record is gone when it was deleted before the correction, and reads the list once', async () => {
		vi.mocked(createCostCentre).mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			.mockResolvedValue({ ...SALES, uuid: 'c-9', code: null, name: 'Service' })
		vi.mocked(updateCostCentre).mockRejectedValue(new NotFoundError('No such cost centre'))
		const wrapper = await list()
		const form = wrapper.find('.centres__add')
		await field(form, 'Name').vm.$emit('update:modelValue', 'Service')
		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()
		vi.mocked(listCostCentres).mockClear()

		await field(form, 'Name').vm.$emit('update:modelValue', 'Services')
		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()

		expect(message(wrapper)).toBe('This cost centre no longer exists. The list now shows what is left.')
		expect(listCostCentres).toHaveBeenCalledTimes(1)
	})

	it('reads the list once when the correction after a lost answer meets a change made elsewhere', async () => {
		vi.mocked(createCostCentre).mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			.mockResolvedValue({ ...SALES, uuid: 'c-9', code: null, name: 'Service' })
		vi.mocked(updateCostCentre).mockRejectedValue(new ConflictError('changed'))
		const wrapper = await list()
		const form = wrapper.find('.centres__add')
		await field(form, 'Name').vm.$emit('update:modelValue', 'Service')
		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()
		vi.mocked(listCostCentres).mockClear()

		await field(form, 'Name').vm.$emit('update:modelValue', 'Services')
		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()

		expect(listCostCentres).toHaveBeenCalledTimes(1)
		expect(message(wrapper)).toBe('This cost centre was changed somewhere else. The list now shows it as it is. This was saved already, without your last changes.')
	})

	/** That correction may have gone through. */
	it('claims nothing about the correction whose own answer was lost', async () => {
		vi.mocked(createCostCentre).mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			.mockResolvedValue({ ...SALES, uuid: 'c-9', code: null, name: 'Service' })
		vi.mocked(updateCostCentre).mockRejectedValue(new OfflineError('No connection to the server.'))
		const wrapper = await list()
		const form = wrapper.find('.centres__add')
		await field(form, 'Name').vm.$emit('update:modelValue', 'Service')
		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()

		await field(form, 'Name').vm.$emit('update:modelValue', 'Services')
		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()

		expect(message(wrapper)).not.toContain('without your last changes')
	})

	/** A retry does not undo a delete (docs/api.md#retried-creates). */
	it('lists no record deleted after its lost answer, says so, and adds anew next time', async () => {
		vi.mocked(createCostCentre)
			.mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			.mockImplementation(async (fields) => ({ ...SALES, uuid: /** @type {{client_uuid: string}} */ (fields).client_uuid, code: null, name: 'Service', deleted_at: 100 }))
		const wrapper = await list()
		const form = wrapper.find('.centres__add')
		await field(form, 'Name').vm.$emit('update:modelValue', 'Service')
		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()
		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()

		expect(wrapper.findAll('.centres__name').map((one) => one.text())).toEqual(['4711 Sales', 'Old project (archived)'])
		expect(message(wrapper)).toBe('This cost centre no longer exists. The list now shows what is left.')
		expect(field(form, 'Name').props('modelValue')).toBe('Service')

		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()
		const sent = vi.mocked(createCostCentre).mock.calls.map(([fields]) => /** @type {{client_uuid: string}} */ (fields).client_uuid)
		expect(sent[1]).toBe(sent[0])
		expect(sent[2]).not.toBe(sent[0])
	})

	describe('whose correction after a lost answer is refused', () => {
		/**
		 * @return {Promise<{wrapper: import('@vue/test-utils').VueWrapper, landed: import('../services/api.types.js').CostCentre}>} the list,
		 *   after "Service" landed unanswered and its correction to a name taken was refused
		 */
		async function refusedCorrection() {
			vi.mocked(createCostCentre)
				.mockRejectedValueOnce(new OfflineError('No connection to the server.'))
				.mockImplementation(async (fields) => ({ ...SALES, uuid: /** @type {{client_uuid: string}} */ (fields).client_uuid, code: null, name: 'Service' }))
			vi.mocked(updateCostCentre).mockRejectedValue(new RefusedError('name taken', 'name_taken'))
			const wrapper = await list()
			const form = wrapper.find('.centres__add')
			await field(form, 'Name').vm.$emit('update:modelValue', 'Service')
			await button(wrapper, 'Add cost centre').vm.$emit('click')
			await flushPromises()
			const landed = { ...SALES, uuid: /** @type {{client_uuid: string}} */ (vi.mocked(createCostCentre).mock.calls[0][0]).client_uuid, code: null, name: 'Service' }
			vi.mocked(listCostCentres).mockResolvedValue([SALES, OLD, landed])

			await field(form, 'Name').vm.$emit('update:modelValue', 'Sales')
			await button(wrapper, 'Add cost centre').vm.$emit('click')
			await flushPromises()

			return { wrapper, landed }
		}

		it('lists the record that landed and says it was saved without the correction', async () => {
			const { wrapper } = await refusedCorrection()

			expect(wrapper.findAll('.centres__name').map((one) => one.text())).toContain('Service')
			expect(message(wrapper)).toBe('Another cost centre has this name. This was saved already, without your last changes.')
		})

		/** A retry under the old uuid would answer the deleted record (docs/api.md#retried-creates). */
		it('adds anew once that record is deleted', async () => {
			const { wrapper, landed } = await refusedCorrection()
			vi.mocked(deleteCostCentre).mockResolvedValue({ uuid: landed.uuid, deleted_at: 100 })

			await button(wrapper, 'Delete', 2).vm.$emit('click')
			await flushPromises()
			await field(wrapper.find('.centres__add'), 'Name').vm.$emit('update:modelValue', 'Fleet')
			await button(wrapper, 'Add cost centre').vm.$emit('click')
			await flushPromises()

			expect(vi.mocked(deleteCostCentre).mock.calls[0][0].uuid).toBe(landed.uuid)
			const calls = vi.mocked(createCostCentre).mock.calls
			expect(/** @type {{client_uuid: string}} */ (calls[calls.length - 1][0]).client_uuid).not.toBe(landed.uuid)
		})
	})

	it('adds nothing without a name', async () => {
		const wrapper = await list()

		await button(wrapper, 'Add cost centre').vm.$emit('click')

		expect(createCostCentre).not.toHaveBeenCalled()
		expect(message(wrapper)).toBe('A cost centre needs a name.')
	})

	it('says which value another cost centre has already', async () => {
		vi.mocked(createCostCentre).mockRejectedValue(new RefusedError('taken', 'code_taken'))
		const wrapper = await list()
		const form = wrapper.find('.centres__add')

		await field(form, 'Code').vm.$emit('update:modelValue', '4711')
		await field(form, 'Name').vm.$emit('update:modelValue', 'Service')
		await button(wrapper, 'Add cost centre').vm.$emit('click')
		await flushPromises()

		expect(message(wrapper)).toBe('Another cost centre has this code.')
		expect(field(form, 'Name').props('modelValue')).toBe('Service')
	})

	it('renames a cost centre in its row and keeps whether it is archived', async () => {
		const renamed = { ...SALES, name: 'Sales North', updated_at: 11 }
		vi.mocked(updateCostCentre).mockResolvedValue(renamed)
		const wrapper = await list()
		vi.mocked(listCostCentres).mockResolvedValue([OLD, renamed])

		await button(wrapper, 'Rename').vm.$emit('click')
		const row = wrapper.find('.centres__edit')
		expect(field(row, 'Code').props('modelValue')).toBe('4711')
		await field(row, 'Name').vm.$emit('update:modelValue', 'Sales North')
		await button(wrapper, 'Save').vm.$emit('click')
		await flushPromises()

		expect(updateCostCentre).toHaveBeenCalledWith(SALES, { code: '4711', name: 'Sales North', archived: false })
		expect(wrapper.findAll('.centres__name').map((one) => one.text())).toContain('4711 Sales North')
		expect(wrapper.find('.centres__edit').exists()).toBe(false)
	})

	it('archives a cost centre and offers an archived one again', async () => {
		vi.mocked(updateCostCentre).mockImplementation(async (/** @type {any} */ centre, /** @type {any} */ fields) => ({ ...centre, ...fields, updated_at: centre.updated_at + 1 }))
		const wrapper = await list()

		await button(wrapper, 'Archive').vm.$emit('click')
		await flushPromises()
		// Both are archived now; the second row is the one that was before.
		await button(wrapper, 'Offer again', 1).vm.$emit('click')
		await flushPromises()

		expect(updateCostCentre).toHaveBeenNthCalledWith(1, SALES, { code: '4711', name: 'Sales', archived: true })
		expect(vi.mocked(updateCostCentre).mock.calls[1][1]).toEqual({ code: null, name: 'Old project', archived: false })
	})

	it('deletes a cost centre nothing names', async () => {
		vi.mocked(deleteCostCentre).mockResolvedValue({ uuid: 'c-1', deleted_at: 99 })
		const wrapper = await list()

		await button(wrapper, 'Delete').vm.$emit('click')
		await flushPromises()

		expect(deleteCostCentre).toHaveBeenCalledWith(SALES)
		expect(wrapper.findAll('.centres__name').map((one) => one.text())).toEqual(['Old project (archived)'])
	})

	it('says to archive one that entries name', async () => {
		vi.mocked(deleteCostCentre).mockRejectedValue(new RefusedError('in use', 'in_use'))
		const wrapper = await list()

		await button(wrapper, 'Delete').vm.$emit('click')
		await flushPromises()

		expect(message(wrapper)).toBe('Entries or a vehicle use this cost centre. Archive it instead.')
		expect(wrapper.findAll('.centres__name')).toHaveLength(2)
	})

	/** Its lost try moved the token the retry carried (docs/ui.md#the-entry-sheet-in-detail). */
	it.each([
		['takes an archive whose answer was lost as made when the list read back shows it', true, ''],
		['still says it changed elsewhere when the list read back shows somebody else\'s', false, 'This cost centre was changed somewhere else. The list now shows it as it is.'],
	])('%s', async (title, archived, said) => {
		vi.mocked(updateCostCentre)
			.mockRejectedValueOnce(new OfflineError('offline'))
			.mockRejectedValueOnce(new ConflictError('stale'))
		const wrapper = await list()
		vi.mocked(listCostCentres).mockResolvedValue([{ ...SALES, name: archived ? 'Sales' : 'Sales East', archived, updated_at: 12 }])

		await button(wrapper, 'Archive').vm.$emit('click')
		await flushPromises()
		await button(wrapper, 'Archive').vm.$emit('click')
		await flushPromises()

		expect(updateCostCentre).toHaveBeenCalledTimes(2)
		expect(message(wrapper)).toBe(said)
	})

	/** The archive goes out over the row read back, which holds the rename. */
	it('keeps a rename whose answer was lost when the archive after it meets its token', async () => {
		vi.mocked(updateCostCentre)
			.mockRejectedValueOnce(new OfflineError('offline'))
			.mockRejectedValueOnce(new ConflictError('stale'))
			.mockImplementation(async (centre, fields) => ({ ...centre, ...fields, updated_at: 13 }))
		const wrapper = await list()
		vi.mocked(listCostCentres).mockResolvedValue([{ ...SALES, name: 'Sales East', updated_at: 12 }])

		await button(wrapper, 'Rename').vm.$emit('click')
		await field(wrapper, 'Name').vm.$emit('update:modelValue', 'Sales East')
		await button(wrapper, 'Save').vm.$emit('click')
		await flushPromises()
		await button(wrapper, 'Cancel').vm.$emit('click')
		await button(wrapper, 'Archive').vm.$emit('click')
		await flushPromises()

		expect(updateCostCentre).toHaveBeenLastCalledWith(expect.objectContaining({ updated_at: 12 }), { code: '4711', name: 'Sales East', archived: true })
		expect(message(wrapper)).toBe('')
	})

	it('reads the list again when a record changed since it was read', async () => {
		vi.mocked(updateCostCentre).mockRejectedValue(new ConflictError('stale'))
		const wrapper = await list()
		vi.mocked(listCostCentres).mockResolvedValue([{ ...SALES, name: 'Sales East', updated_at: 12 }])

		await button(wrapper, 'Archive').vm.$emit('click')
		await flushPromises()

		expect(message(wrapper)).toBe('This cost centre was changed somewhere else. The list now shows it as it is.')
		expect(wrapper.findAll('.centres__name').map((one) => one.text())).toEqual(['4711 Sales East'])
	})

	it('reads the list again when a record is gone since it was read', async () => {
		vi.mocked(updateCostCentre).mockRejectedValue(new NotFoundError('No such cost centre'))
		const wrapper = await list()
		vi.mocked(listCostCentres).mockResolvedValue([OLD])

		await button(wrapper, 'Rename').vm.$emit('click')
		await button(wrapper, 'Save').vm.$emit('click')
		await flushPromises()

		expect(message(wrapper)).toBe('This cost centre no longer exists. The list now shows what is left.')
		expect(wrapper.findAll('.centres__name').map((one) => one.text())).toEqual(['Old project (archived)'])
		expect(wrapper.find('.centres__edit').exists()).toBe(false)
	})

	/**
	 * A screen reader tabbing through the rows hears which record each button acts on. Each name
	 * holds what the button shows, so voice control finds it by that.
	 */
	it('names the record in each row button', async () => {
		const wrapper = await list()

		const rows = wrapper.findAll('.centres__row').map((row) => row.findAllComponents(NcButton).map((/** @type {any} */ one) => one.props('ariaLabel')))
		expect(rows).toEqual([
			['Rename 4711 Sales', 'Archive 4711 Sales', 'Delete 4711 Sales'],
			['Rename Old project (archived)', 'Offer again: Old project (archived)', 'Delete Old project (archived)'],
		])
	})

	it('says when the list cannot be read', async () => {
		vi.mocked(listCostCentres).mockRejectedValue(new Error('No connection'))

		const wrapper = await list()

		expect(message(wrapper)).toBe('No connection')
		expect(wrapper.text()).not.toContain('No cost centres yet.')
	})
})
