/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import NcButton from '@nextcloud/vue/components/NcButton'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { ChangedError, changeUnits, ConflictError, deleteEntry, deleteOutage, deleteVehicle, detachDocument, endOutage, ForbiddenError, getVehicle, listReminders, NotFoundError, OfflineError, OutageConflictError, readEntry, recordMaintenance, restoreDocument, restoreEntry, restoreOutage, restoreVehicle, RefusedError, runImport, TooManyError, UnansweredError, undoImport, undoUnits, UnitsChangedError, updateEntry } from '../services/api.js'
import { useVehiclesStore } from '../store/index.js'
import { failureReason } from '../utils/failures.js'
import UndoToast from './UndoToast.vue'

// The network is the api client's own seam (api.spec.js), and the store is left real: the way back
// is the token the store holds, so the wiring through it is part of what is under test.
vi.mock('../services/api.js', async (original) => ({
	...await original(),
	changeUnits: vi.fn(),
	deleteEntry: vi.fn(),
	deleteOutage: vi.fn(),
	deleteVehicle: vi.fn(),
	detachDocument: vi.fn(),
	endOutage: vi.fn(),
	getVehicle: vi.fn(),
	listReminders: vi.fn(),
	readEntry: vi.fn(),
	recordMaintenance: vi.fn(),
	restoreDocument: vi.fn(),
	restoreEntry: vi.fn(),
	restoreOutage: vi.fn(),
	restoreVehicle: vi.fn(),
	runImport: vi.fn(),
	undoImport: vi.fn(),
	undoUnits: vi.fn(),
	updateEntry: vi.fn(),
}))

const VEHICLE = { uuid: 'v-1', updated_at: 1700000000, plate: 'B-XY 123', lifecycle: 'active' }
/** What an import answered it created. */
const CREATED = [{ type: 'energy', uuid: 'e-1' }, { type: 'expense', uuid: 'x-1' }]
/** The same vehicle as the delete left it: one token further on, and out of the fleet. */
const DELETED = { ...VEHICLE, updated_at: 1700000800 }
/** @type {import('../services/api.types.js').Document} */
const PAPER = { uuid: 'd-1', kind: 'manual', file_id: 11, name: 'handbuch.pdf', mime: 'application/pdf', linked_type: null, linked_uuid: null, may: ['detach'] }

/**
 * The toast, after a vehicle was deleted through the store the way the sheet deletes one.
 *
 * @return {Promise<import('@vue/test-utils').VueWrapper>} the mounted toast
 */
async function toast() {
	const store = useVehiclesStore()
	store.upsert(VEHICLE)
	await store.remove(VEHICLE)

	// A button says what it does in its own slot, and that is how the two are told apart.
	return shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted toast
 * @param {string} text - what the button says
 * @return {any} the button, or undefined when the toast has none saying that
 */
function button(wrapper, text) {
	return wrapper.findAllComponents(NcButton).find((one) => one.text() === text)
}

beforeEach(() => {
	setActivePinia(createPinia())
	vi.resetAllMocks()
	vi.mocked(deleteVehicle).mockResolvedValue(DELETED)
	vi.mocked(restoreVehicle).mockResolvedValue(VEHICLE)
	vi.mocked(getVehicle).mockResolvedValue(VEHICLE)
	vi.mocked(deleteEntry).mockImplementation(async (uuid, type, entry) => ({ ...entry, updated_at: 1700000200 }))
	vi.mocked(restoreEntry).mockImplementation(async (uuid, type, entry) => entry)
})

describe('the toast after a status was deleted', () => {
	it('names the status that took the time meanwhile, and offers no second try', async () => {
		const outage = /** @type {any} */ ({ uuid: 'o-1', status: 'defective', started_at: 1930000000, started_at_off: 0, ended_at: null, updated_at: 1930000000 })
		vi.mocked(deleteOutage).mockResolvedValue(outage)
		vi.mocked(restoreOutage).mockRejectedValue(new OutageConflictError('another outage', outage))
		const store = useVehiclesStore()
		await store.deleteOutage('v-1', outage)
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })
		expect(wrapper.text()).toContain('The status was deleted.')

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(wrapper.text()).toMatch(/The status could not be brought back: The vehicle already has a status for this time: Defective since Feb 27, 2031/)
		expect(button(wrapper, 'Undo')).toBeUndefined()
	})
})

describe('the toast after a save', () => {
	afterEach(() => {
		vi.useRealTimers()
	})

	/**
	 * An edit replaced what the Entry said, so the way back writes that back under the token the
	 * edit answered with (docs/ui.md#the-entry-sheet-in-detail, saving returns with an undo toast).
	 */
	it('says an edit was saved and writes back what it replaced', async () => {
		vi.mocked(updateEntry).mockImplementation(async (uuid, type, entry, fields) => ({ ...entry, ...fields, updated_at: 1700000400 }))
		const store = useVehiclesStore()
		store.upsert(VEHICLE)
		store.wrote('v-1', 'energy', { uuid: 'e-1', updated_at: 1700000300 }, { amount: 48200 })
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		expect(wrapper.text()).toContain('Saved.')
		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(updateEntry).toHaveBeenCalledWith('v-1', 'energy', { uuid: 'e-1', updated_at: 1700000300 }, { amount: 48200 })
		expect(store.restored).toBe(1)
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	it('says when the edit could not be undone, and stops offering it', async () => {
		vi.mocked(updateEntry).mockRejectedValue(new Error('Changed since you read it'))
		const store = useVehiclesStore()
		store.wrote('v-1', 'expense', { uuid: 'x-1', updated_at: 1700000300 }, { amount: 4250 })
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(wrapper.text()).toContain('The change could not be undone: Changed since you read it')
		expect(button(wrapper, 'Undo')).toBeUndefined()
	})

	/** The edit was read in units the vehicle no longer has (docs/api.md#units-the-sheet-showed). */
	it('says in words that the units changed since the edit', async () => {
		vi.mocked(updateEntry).mockRejectedValue(new UnitsChangedError('The units of the vehicle changed since you read it'))
		const store = useVehiclesStore()
		store.wrote('v-1', 'trip', { uuid: 't-1', updated_at: 1700000300 }, { distance: 40, units: { odo_unit: 'km' } })
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(wrapper.text()).toContain('The change could not be undone: the units of this vehicle changed since.')
	})

	/**
	 * A new Entry is its row on the timeline, and deleting it there is its way back. So the word is
	 * short and leaves on its own: no token waits on it.
	 */
	it('says a new entry was saved, briefly and with no undo', async () => {
		vi.useFakeTimers()
		const store = useVehiclesStore()
		store.wrote('v-1', 'trip')
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })
		await flushPromises()

		expect(wrapper.text()).toContain('Saved.')
		expect(button(wrapper, 'Undo')).toBeUndefined()
		vi.advanceTimersByTime(5000)
		await flushPromises()
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	/** A new Entry's word would take a standing way back with it when it leaves, so it gives way. */
	it('leaves a standing undo alone when a new entry is saved', async () => {
		vi.useFakeTimers()
		const store = useVehiclesStore()
		store.upsert(VEHICLE)
		await store.deleteEntry('v-1', 'energy', { uuid: 'e-1', updated_at: 1700000100 })
		store.wrote('v-1', 'trip')
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		vi.advanceTimersByTime(5000)
		await flushPromises()

		expect(wrapper.text()).toContain('The entry was deleted.')
		expect(button(wrapper, 'Undo')).toBeDefined()
	})

	/**
	 * The new record closes the reminder the deleted one closed, so that delete is no longer the
	 * latest change to the reminder, and its undo would find the reminder moved on.
	 */
	it('drops the undo of a deleted record when a new one closes the same reminder', async () => {
		vi.useFakeTimers()
		const store = useVehiclesStore()
		store.upsert(VEHICLE)
		// The delete answers with the reminder the record closed.
		vi.mocked(deleteEntry).mockResolvedValue({ uuid: 'm-1', updated_at: 1700000200, closes: 'r-1' })
		await store.deleteEntry('v-1', 'maintenance', { uuid: 'm-1', updated_at: 1700000100 })
		store.wrote('v-1', 'maintenance', { uuid: 'm-2', updated_at: 1700000300, closes: 'r-1' })
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })
		await flushPromises()

		expect(store.offer?.kind).toBe('save')
		expect(wrapper.text()).toContain('Saved.')
		expect(button(wrapper, 'Undo')).toBeUndefined()
	})

	it('leaves the undo of a deleted record when a new one closes another reminder or none', async () => {
		const store = useVehiclesStore()
		store.upsert(VEHICLE)
		// The delete answers with the reminder the record closed.
		vi.mocked(deleteEntry).mockResolvedValue({ uuid: 'm-1', updated_at: 1700000200, closes: 'r-1' })
		await store.deleteEntry('v-1', 'maintenance', { uuid: 'm-1', updated_at: 1700000100 })
		store.wrote('v-1', 'maintenance', { uuid: 'm-2', updated_at: 1700000300, closes: 'r-2' })
		store.wrote('v-1', 'maintenance', { uuid: 'm-3', updated_at: 1700000300, closes: null })

		expect(store.offer).toEqual({ kind: 'entry', vehicle: 'v-1', type: 'maintenance', entry: expect.objectContaining({ uuid: 'm-1' }) })
	})

	it('leaves the undo of a deleted record that closed nothing when a new one closes nothing', async () => {
		const store = useVehiclesStore()
		store.upsert(VEHICLE)
		vi.mocked(deleteEntry).mockResolvedValue({ uuid: 'm-1', updated_at: 1700000200, closes: null })
		await store.deleteEntry('v-1', 'maintenance', { uuid: 'm-1', updated_at: 1700000100 })
		store.wrote('v-1', 'maintenance', { uuid: 'm-2', updated_at: 1700000300, closes: null })

		expect(store.offer).toEqual({ kind: 'entry', vehicle: 'v-1', type: 'maintenance', entry: expect.objectContaining({ uuid: 'm-1' }) })
	})

	/**
	 * The same for an edit of a record: its undo would close again, or take back, a reminder the
	 * new record has since closed.
	 */
	it.each([
		['found it closing', { closes: 'r-1' }, { closes: null }],
		['left it closing', { closes: null }, { closes: 'r-1' }],
	])('drops the undo of an edit that %s the reminder a new record closes', (_, before, answer) => {
		const store = useVehiclesStore()
		store.wrote('v-1', 'maintenance', { uuid: 'm-1', updated_at: 1700000200, ...answer }, { uuid: 'm-1', title: 'Oil change', ...before })
		store.wrote('v-1', 'maintenance', { uuid: 'm-2', updated_at: 1700000300, closes: 'r-1' })

		expect(store.offer).toEqual({ kind: 'save', vehicle: 'v-1', type: 'maintenance', entry: { uuid: 'm-2', updated_at: 1700000300, closes: 'r-1' }, before: null })
	})

	it('leaves the undo of an edit when a new record closes another reminder, one on another vehicle, or none', () => {
		const store = useVehiclesStore()
		const edit = { vehicle: 'v-1', type: 'maintenance', entry: { uuid: 'm-1', updated_at: 1700000200, closes: 'r-1' }, before: { uuid: 'm-1', closes: 'r-1', title: 'Oil' } }
		store.wrote(edit.vehicle, 'maintenance', edit.entry, edit.before)
		store.wrote('v-1', 'maintenance', { uuid: 'm-2', updated_at: 1700000300, closes: 'r-2' })
		store.wrote('v-2', 'maintenance', { uuid: 'm-3', updated_at: 1700000300, closes: 'r-1' })
		store.wrote('v-1', 'maintenance', { uuid: 'm-4', updated_at: 1700000300, closes: null })

		expect(store.offer).toEqual({ kind: 'save', ...edit })
	})

	/** A new record's "Saved." holds no way back, so there is nothing for the second one to drop. */
	it('replaces the "Saved." of a new record with that of a second one that closes a reminder', () => {
		const store = useVehiclesStore()
		store.wrote('v-1', 'maintenance', { uuid: 'm-1', updated_at: 1700000200, closes: null })
		store.wrote('v-1', 'maintenance', { uuid: 'm-2', updated_at: 1700000300, closes: 'r-1' })

		expect(store.offer).toEqual({ kind: 'save', vehicle: 'v-1', type: 'maintenance', entry: { uuid: 'm-2', updated_at: 1700000300, closes: 'r-1' }, before: null })
	})

	/** The edit's offer stays: a way back that leaves on a clock is a time limit on it. */
	it('keeps the offer for an edit until it is answered', async () => {
		vi.useFakeTimers()
		useVehiclesStore().wrote('v-1', 'trip', { uuid: 't-1', updated_at: 1700000300 }, { distance: 82 })
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		vi.advanceTimersByTime(60000)
		await flushPromises()

		expect(button(wrapper, 'Undo')).toBeDefined()
	})
})

/** The work is done, so the vehicle may be Ready; nothing says so but the person (docs/ui.md#the-entry-sheet-in-detail). */
describe('the toast after a new maintenance record on a vehicle out of use', () => {
	/** @type {any} */
	const STATUS = { outage: 'o-1', value: 'workshop', started_at: 1700000000, started_at_off: 0, started_at_tz: null, expected_back: null, workshop: null, note: null, updated_at: 1700000100 }
	const OUT = { ...VEHICLE, may: ['view', 'log', 'edit'], status: STATUS }
	const RECORD = { uuid: 'm-1', updated_at: 1700000300, closes: null }
	const CHANGED = 'The status of B-XY 123 was changed somewhere else meanwhile. The vehicle page shows it as it is now.'

	/**
	 * The toast as the entry sheet leaves it.
	 *
	 * @param {any} [vehicle] - the vehicle worked on
	 * @return {import('@vue/test-utils').VueWrapper} the mounted toast
	 */
	function serviced(vehicle = OUT) {
		const store = useVehiclesStore()
		store.upsert(vehicle)
		store.wrote('v-1', 'maintenance', RECORD)
		store.offerReady('v-1')

		return shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })
	}

	/** @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted toast */
	async function clickReady(wrapper) {
		await button(wrapper, 'Back to Ready').vm.$emit('click')
		await flushPromises()
	}

	beforeEach(() => {
		vi.useFakeTimers()
		vi.mocked(endOutage).mockResolvedValue(/** @type {any} */ ({ uuid: 'o-1' }))
		vi.mocked(getVehicle).mockResolvedValue({ ...OUT, status: null })
	})
	afterEach(() => {
		vi.useRealTimers()
	})

	it('ends the outage from now on, and says "Saved." for a moment longer', async () => {
		const wrapper = serviced()
		expect(wrapper.text()).toContain('Saved. B-XY 123 is still out of use.')
		expect(button(wrapper, 'Undo')).toBeUndefined()

		await clickReady(wrapper)

		expect(endOutage).toHaveBeenCalledExactlyOnceWith('v-1', { uuid: 'o-1', updated_at: 1700000100 }, { ended_at_off: expect.any(Number), ended_at_tz: expect.any(String) })
		expect(useVehiclesStore().byUuid.get('v-1')?.status).toBeNull()
		expect(button(wrapper, 'Back to Ready')).toBeUndefined()
		expect(wrapper.text()).toContain('Saved.')
		vi.advanceTimersByTime(5000)
		await flushPromises()
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	it('waits for an answer, and changes nothing when it is dismissed', async () => {
		const wrapper = serviced()
		vi.advanceTimersByTime(60000)
		await flushPromises()
		expect(button(wrapper, 'Back to Ready')).toBeDefined()

		await button(wrapper, 'Dismiss').vm.$emit('click')

		expect(wrapper.find('.toast').exists()).toBe(false)
		expect(endOutage).not.toHaveBeenCalled()
	})

	it.each([
		['somebody who may not edit it', { ...OUT, may: ['view', 'log'] }],
		['a vehicle that is Ready', { ...OUT, status: null }],
	])('offers nothing to or for %s', async (_, vehicle) => {
		const wrapper = serviced(vehicle)

		expect(wrapper.text()).toContain('Saved.')
		expect(button(wrapper, 'Back to Ready')).toBeUndefined()
		vi.advanceTimersByTime(5000)
		await flushPromises()
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	it('stands beside an undo, and each is answered on its own', async () => {
		const store = useVehiclesStore()
		store.upsert(OUT)
		await store.deleteEntry('v-1', 'expense', { uuid: 'x-1', updated_at: 1700000100 })
		const wrapper = serviced()
		expect(wrapper.text()).toContain('The entry was deleted. B-XY 123 is still out of use.')

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(restoreEntry).toHaveBeenCalledTimes(1)
		expect(wrapper.text()).not.toContain('The entry was deleted.')
		expect(button(wrapper, 'Undo')).toBeUndefined()
		await clickReady(wrapper)
		expect(endOutage).toHaveBeenCalledTimes(1)
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	it('leaves the undo standing when the vehicle is Ready again', async () => {
		const store = useVehiclesStore()
		store.upsert(OUT)
		await store.deleteEntry('v-1', 'expense', { uuid: 'x-1', updated_at: 1700000100 })
		const wrapper = serviced()

		await clickReady(wrapper)

		expect(wrapper.text()).toContain('The entry was deleted.')
		expect(button(wrapper, 'Undo')).toBeDefined()
	})

	it('stays when another new entry is saved, and goes with the next change that has an undo', async () => {
		const wrapper = serviced()
		const store = useVehiclesStore()

		store.wrote('v-1', 'expense', { uuid: 'x-1', updated_at: 1700000400 })
		await flushPromises()
		expect(button(wrapper, 'Back to Ready')).toBeDefined()

		store.wrote('v-1', 'maintenance', RECORD, { title: 'Oil' })
		await flushPromises()
		expect(button(wrapper, 'Undo')).toBeDefined()
		expect(button(wrapper, 'Back to Ready')).toBeUndefined()
	})

	it('goes once the vehicle is Ready by another way', async () => {
		const wrapper = serviced()

		useVehiclesStore().upsert({ ...OUT, status: null })
		await flushPromises()
		expect(button(wrapper, 'Back to Ready')).toBeUndefined()
		vi.advanceTimersByTime(5000)
		await flushPromises()

		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	it('sends one click, however often it is made', async () => {
		vi.mocked(endOutage).mockReturnValue(new Promise(() => {}))
		const wrapper = serviced()

		await clickReady(wrapper)
		await clickReady(wrapper)

		expect(endOutage).toHaveBeenCalledTimes(1)
		expect(button(wrapper, 'Back to Ready').props('disabled')).toBe(true)
	})

	it.each([
		['ended', null],
		['switched', { ...STATUS, outage: 'o-2', value: 'defective' }],
	])('says that somebody else %s the status meanwhile, until it is dismissed', async (_, status) => {
		vi.mocked(endOutage).mockRejectedValue(new ConflictError('Changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue({ ...OUT, status })
		const wrapper = serviced()

		await clickReady(wrapper)
		vi.advanceTimersByTime(60000)
		await flushPromises()

		expect(wrapper.text()).toContain(CHANGED)
		expect(wrapper.text()).not.toContain('still out of use')
		expect(button(wrapper, 'Back to Ready')).toBeUndefined()
		await button(wrapper, 'Dismiss').vm.$emit('click')
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	it('says that the status was changed, and ends it as it is now on the next click', async () => {
		vi.mocked(endOutage).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValueOnce({ ...OUT, status: { ...STATUS, note: 'Clutch', updated_at: 1700000900 } })
		const wrapper = serviced()

		await clickReady(wrapper)
		expect(wrapper.text()).toContain(CHANGED)
		await clickReady(wrapper)

		expect(endOutage).toHaveBeenLastCalledWith('v-1', { uuid: 'o-1', updated_at: 1700000900 }, expect.anything())
		expect(wrapper.text()).not.toContain(CHANGED)
	})

	it('counts a lost answer as done when the vehicle reads as Ready', async () => {
		vi.mocked(endOutage).mockRejectedValue(new UnansweredError('The server answered 502'))
		const wrapper = serviced()

		await clickReady(wrapper)

		expect(button(wrapper, 'Back to Ready')).toBeUndefined()
		expect(wrapper.text()).not.toContain('did not answer')
	})

	it('offers it again after a lost answer, and takes the refusal of a landed one as done', async () => {
		vi.mocked(endOutage).mockRejectedValueOnce(new OfflineError('No connection. Try again.')).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		vi.mocked(getVehicle).mockRejectedValueOnce(new OfflineError('No connection. Try again.'))
		const wrapper = serviced()

		await clickReady(wrapper)
		expect(wrapper.text()).toContain('B-XY 123 could not be set to Ready: No connection. Try again.')
		await clickReady(wrapper)

		expect(endOutage).toHaveBeenCalledTimes(2)
		expect(button(wrapper, 'Back to Ready')).toBeUndefined()
		expect(wrapper.text()).not.toContain(CHANGED)
	})

	/** The offer went with the delete, but the status is as it was: nobody else changed it. */
	it('names the failure of a click a newer offer came after', async () => {
		/** @type {(error: Error) => void} */
		let refuse = () => {}
		vi.mocked(endOutage).mockReturnValue(new Promise((resolve, reject) => { refuse = reject }))
		vi.mocked(getVehicle).mockResolvedValue(OUT)
		const wrapper = serviced()

		await clickReady(wrapper)
		await useVehiclesStore().deleteEntry('v-1', 'expense', { uuid: 'x-1', updated_at: 1700000100 })
		refuse(new UnansweredError('The server answered 502'))
		await flushPromises()

		expect(wrapper.text()).toContain('The entry was deleted. B-XY 123 could not be set to Ready: The server did not answer.')
		expect(button(wrapper, 'Undo')).toBeDefined()
	})

	/** The button is the second vehicle's, so its own words stand beside it. */
	it('never lets the failure of one vehicle stand for the button of another', async () => {
		vi.mocked(endOutage).mockRejectedValue(new OfflineError('No connection. Try again.'))
		vi.mocked(getVehicle).mockResolvedValue(OUT)
		const store = useVehiclesStore()
		store.upsert(OUT)
		store.upsert({ ...OUT, uuid: 'v-2', plate: 'M-EV 7', status: { ...STATUS, outage: 'o-2' } })
		await store.deleteEntry('v-1', 'expense', { uuid: 'x-1', updated_at: 1700000100 })
		const wrapper = serviced()
		await clickReady(wrapper)

		store.wrote('v-2', 'maintenance', { ...RECORD, uuid: 'm-2' })
		store.offerReady('v-2')
		await flushPromises()

		expect(wrapper.text()).toContain('B-XY 123 could not be set to Ready: No connection. Try again. M-EV 7 is still out of use.')
	})

	it('shows the vehicle as Ready though the read after the click failed', async () => {
		vi.mocked(getVehicle).mockRejectedValue(new OfflineError('No connection. Try again.'))
		const wrapper = serviced()

		await clickReady(wrapper)

		expect(useVehiclesStore().byUuid.get('v-1')?.status).toBeNull()
		expect(button(wrapper, 'Back to Ready')).toBeUndefined()
	})

	it('stays when a record whose answer was lost takes the undo beside it', async () => {
		vi.mocked(deleteEntry).mockResolvedValue({ uuid: 'm-0', updated_at: 1700000200, closes: 'r-1' })
		vi.mocked(recordMaintenance).mockRejectedValue(new UnansweredError('The server answered 502'))
		vi.mocked(getVehicle).mockResolvedValue(OUT)
		const store = useVehiclesStore()
		store.upsert(OUT)
		await store.deleteEntry('v-1', 'maintenance', { uuid: 'm-0', updated_at: 1700000100 })
		const wrapper = serviced()

		await store.createMaintenance('v-1', { title: 'Oil', closes: 'r-1' }).catch(() => {})
		await flushPromises()

		expect(button(wrapper, 'Undo')).toBeUndefined()
		expect(button(wrapper, 'Back to Ready')).toBeDefined()
	})

	it('promises no current page when the read after a refusal failed too', async () => {
		vi.mocked(endOutage).mockRejectedValue(new ConflictError('Changed since you read it'))
		vi.mocked(getVehicle).mockRejectedValue(new OfflineError('No connection. Try again.'))
		const wrapper = serviced()

		await clickReady(wrapper)

		expect(wrapper.text()).toContain('B-XY 123 could not be set to Ready: This was changed somewhere else meanwhile.')
		expect(button(wrapper, 'Back to Ready')).toBeDefined()
	})

	it('lets a vehicle go that is out of reach by now', async () => {
		vi.mocked(endOutage).mockRejectedValue(new NotFoundError('No such vehicle'))
		vi.mocked(getVehicle).mockRejectedValue(new NotFoundError('No such vehicle'))
		const wrapper = serviced()

		await clickReady(wrapper)

		expect(useVehiclesStore().list).toEqual([])
		expect(wrapper.text()).toContain('B-XY 123 could not be set to Ready: This is no longer there')
		expect(button(wrapper, 'Back to Ready')).toBeUndefined()
	})

	it('keeps saying why it failed when the undo beside it is answered', async () => {
		vi.mocked(endOutage).mockRejectedValue(new ConflictError('Changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue({ ...OUT, status: { ...STATUS, outage: 'o-2', value: 'defective' } })
		const store = useVehiclesStore()
		store.upsert(OUT)
		await store.deleteEntry('v-1', 'expense', { uuid: 'x-1', updated_at: 1700000100 })
		const wrapper = serviced()
		await clickReady(wrapper)

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(wrapper.text()).toContain(CHANGED)
	})

	it('knows its own lost click after a second record for the same outage', async () => {
		vi.mocked(endOutage).mockRejectedValueOnce(new UnansweredError('The server answered 502')).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValueOnce(OUT)
		const wrapper = serviced()
		await clickReady(wrapper)

		const store = useVehiclesStore()
		store.wrote('v-1', 'maintenance', { ...RECORD, uuid: 'm-2' })
		store.offerReady('v-1')
		await flushPromises()
		await clickReady(wrapper)

		expect(endOutage).toHaveBeenCalledTimes(2)
		expect(wrapper.text()).not.toContain(CHANGED)
		expect(button(wrapper, 'Back to Ready')).toBeUndefined()
	})

	it('says that the access no longer covers it', async () => {
		vi.mocked(endOutage).mockRejectedValue(new ForbiddenError('No'))
		vi.mocked(getVehicle).mockResolvedValue({ ...OUT, may: ['view', 'log'] })
		const wrapper = serviced()

		await clickReady(wrapper)

		expect(wrapper.text()).toContain('B-XY 123 could not be set to Ready: Your access to this vehicle does not cover this.')
		expect(button(wrapper, 'Back to Ready')).toBeUndefined()
	})
})

describe('the undo toast', () => {
	it('says nothing until a vehicle is deleted', () => {
		const wrapper = shallowMount(UndoToast)

		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	/**
	 * Nothing asks "are you sure?" (docs/ui.md#the-entry-sheet-in-detail), so what is deleted is
	 * named afterwards, by the name the rest of the app uses (src/utils/words.js).
	 */
	it('names the vehicle it can take back', async () => {
		const wrapper = await toast()

		expect(wrapper.text()).toContain('B-XY 123 was deleted.')
		expect(button(wrapper, 'Undo')).toBeDefined()
	})

	/** Not the token the screen had (docs/architecture.md#concurrency). */
	it('brings the vehicle back under the token the delete answered with', async () => {
		const wrapper = await toast()

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(restoreVehicle).toHaveBeenCalledWith(expect.objectContaining({ updated_at: 1700000800 }))
		expect(useVehiclesStore().list.map((one) => one.uuid)).toEqual(['v-1'])
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	it('says the way back is gone when the undo is refused', async () => {
		vi.mocked(restoreVehicle).mockRejectedValue(new Error('Changed since you read it'))
		const wrapper = await toast()

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(wrapper.text()).toContain('B-XY 123 could not be brought back: Changed since you read it')
		expect(button(wrapper, 'Undo')).toBeUndefined()
		expect(useVehiclesStore().list).toEqual([])
	})

	it('makes a fresh offer for the next vehicle after a refused undo', async () => {
		vi.mocked(restoreVehicle).mockRejectedValueOnce(new Error('Changed since you read it'))
		const wrapper = await toast()
		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		const store = useVehiclesStore()
		const second = { ...VEHICLE, uuid: 'v-2', plate: 'M-EV 7' }
		store.upsert(second)
		vi.mocked(deleteVehicle).mockResolvedValue({ ...second, updated_at: 1700000900 })
		await store.remove(second)
		await flushPromises()

		expect(wrapper.text()).toContain('M-EV 7 was deleted.')
		expect(button(wrapper, 'Undo')).toBeDefined()
	})

	/** A second, refused restore would make an undo that worked say it did not. */
	it('asks once while the first undo is still in flight', async () => {
		vi.mocked(restoreVehicle).mockReturnValue(new Promise(() => {}))
		const wrapper = await toast()

		await button(wrapper, 'Undo').vm.$emit('click')
		await button(wrapper, 'Undo').vm.$emit('click')

		expect(restoreVehicle).toHaveBeenCalledTimes(1)
	})

	/** The refusal is the unit change's; the delete made meanwhile was never asked back. */
	it('leaves a newer offer as it came when the undo in flight is refused', async () => {
		/** @type {(error: Error) => void} */
		let refuse = () => {}
		vi.mocked(changeUnits).mockResolvedValue({ vehicle: { ...VEHICLE, odo_unit: 'mi', updated_at: 1700000500 }, change: 41 })
		vi.mocked(undoUnits).mockReturnValue(new Promise((resolve, reject) => { refuse = reject }))
		const store = useVehiclesStore()
		store.upsert(VEHICLE)
		await store.changeUnits('v-1', { odo_unit: 'mi', convert: ['odo_unit'] })
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		await button(wrapper, 'Undo').vm.$emit('click')
		await store.deleteEntry('v-1', 'expense', { uuid: 'x-1', updated_at: 1700000100 })
		await flushPromises()
		expect(button(wrapper, 'Undo').props('disabled')).toBe(false)
		refuse(new ConflictError('Changed since you read it'))
		await flushPromises()

		expect(wrapper.text()).toContain('The entry was deleted.')
		expect(button(wrapper, 'Undo').props('disabled')).toBe(false)
	})

	it('keeps the region it announces itself in', () => {
		const wrapper = shallowMount(UndoToast)

		expect(wrapper.find('[role="status"]').exists()).toBe(true)
	})

	/** Its row is gone with it, so the toast says what kind of thing went rather than naming it. */
	it('offers an Entry back under the token its delete answered with', async () => {
		const store = useVehiclesStore()
		store.upsert(VEHICLE)
		await store.deleteEntry('v-1', 'energy', { uuid: 'e-1', updated_at: 1700000100 })
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		expect(deleteEntry).toHaveBeenCalledWith('v-1', 'energy', { uuid: 'e-1', updated_at: 1700000100 })
		expect(wrapper.text()).toContain('The entry was deleted.')

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(restoreEntry).toHaveBeenCalledWith('v-1', 'energy', expect.objectContaining({ updated_at: 1700000200 }))
		// The timeline reads itself again off this: the row it lost is back.
		expect(store.restored).toBe(1)
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	/** A reminder moves no counter, so the vehicle is not read again. */
	it('offers a reminder back, and says it is one', async () => {
		const store = useVehiclesStore()
		store.upsert(VEHICLE)
		await store.deleteEntry('v-1', 'reminder', { uuid: 'r-1', updated_at: 1700000100 })
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		expect(getVehicle).not.toHaveBeenCalled()
		expect(wrapper.text()).toContain('The reminder was deleted.')

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(restoreEntry).toHaveBeenCalledWith('v-1', 'reminder', expect.objectContaining({ updated_at: 1700000200 }))
		expect(getVehicle).not.toHaveBeenCalled()
		expect(store.restored).toBe(1)
	})

	/** The papers section is not the toast's, so the list the restore answered is held for it. */
	it('offers a removed paper back, and hands on the list it answered', async () => {
		vi.mocked(detachDocument).mockResolvedValue([])
		vi.mocked(restoreDocument).mockResolvedValue([PAPER])
		const store = useVehiclesStore()
		await store.detach('v-1', PAPER)
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		expect(detachDocument).toHaveBeenCalledWith('v-1', 'd-1')
		expect(wrapper.text()).toContain('The document was removed.')

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(restoreDocument).toHaveBeenCalledWith('v-1', 'd-1')
		expect(store.refiled).toEqual({ vehicle: 'v-1', list: [PAPER] })
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	it('says when a removed paper could not be brought back', async () => {
		vi.mocked(detachDocument).mockResolvedValue([])
		vi.mocked(restoreDocument).mockRejectedValue(new Error('Not yours'))
		const store = useVehiclesStore()
		await store.detach('v-1', PAPER)
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(wrapper.text()).toContain('The document could not be brought back: Not yours')
		expect(store.refiled).toBeNull()
	})

	it('says a trip under Logbook Mode was voided', async () => {
		vi.mocked(getVehicle).mockResolvedValue({ ...VEHICLE, logbook_mode: true })
		const store = useVehiclesStore()
		await store.deleteEntry('v-1', 'trip', { uuid: 't-1', updated_at: 1700000100 })
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		expect(wrapper.text()).toContain('The trip was voided.')
	})

	/** One offer at a time: the next delete, of either kind, takes the place of the last. */
	it('keeps only the latest offer', async () => {
		const store = useVehiclesStore()
		await store.deleteEntry('v-1', 'energy', { uuid: 'e-1', updated_at: 1700000100 })
		store.upsert(VEHICLE)
		await store.remove(VEHICLE)

		expect(store.offer?.kind).toBe('vehicle')
	})

	it('says what an import created and takes all of it back', async () => {
		const store = useVehiclesStore()
		vi.mocked(runImport).mockResolvedValue({ counts: { new: 12, duplicate: 3, unreadable: 1, creates: 12 }, created: CREATED })
		vi.mocked(undoImport).mockResolvedValue({ undone: 2 })
		await store.runImport('v-1', /** @type {any} */ ({ etag: 'e-1' }))
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		expect(wrapper.text()).toContain('Entries imported: 12. Rows already there, skipped: 3. Rows not readable: 1.')

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(undoImport).toHaveBeenCalledWith('v-1', CREATED)
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	/** After that, its entries are deleted one by one like any other (docs/architecture.md#import). */
	it('says an import changed since is no longer undone as a whole', async () => {
		const store = useVehiclesStore()
		vi.mocked(runImport).mockResolvedValue({ counts: { new: 2, duplicate: 0, unreadable: 0, creates: 2 }, created: CREATED })
		vi.mocked(undoImport).mockRejectedValue(new ChangedError('energy e-1 is not a live entry'))
		await store.runImport('v-1', /** @type {any} */ ({ etag: 'e-1' }))
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(wrapper.text()).toContain('This import can no longer be undone as a whole, because some of its entries were deleted since. Delete the rest one by one instead.')
		expect(button(wrapper, 'Undo')).toBeUndefined()
	})

	/** A write that raced the undo left everything in place; the undo names no token, so it may go again. */
	it('offers the undo of an import again after a write raced it', async () => {
		const store = useVehiclesStore()
		vi.mocked(runImport).mockResolvedValue({ counts: { new: 2, duplicate: 0, unreadable: 0, creates: 2 }, created: CREATED })
		vi.mocked(undoImport).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		await store.runImport('v-1', /** @type {any} */ ({ etag: 'e-1' }))
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(wrapper.text()).toContain('The import could not be undone: another write to this vehicle came at the same moment. Nothing was deleted. Try again.')
		expect(button(wrapper, 'Undo')).toBeDefined()
	})

	/** Rows entered since the preview are duplicates under the hold, so an import may create none. */
	it('offers no undo of an import that created nothing', async () => {
		const store = useVehiclesStore()
		vi.mocked(runImport).mockResolvedValue({ counts: { new: 0, duplicate: 2, unreadable: 0, creates: 0 }, created: [] })
		await store.runImport('v-1', /** @type {any} */ ({ etag: 'e-1' }))
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		expect(wrapper.text()).toContain('Entries imported: 0. Rows already there, skipped: 2.')
		expect(button(wrapper, 'Undo')).toBeUndefined()
		expect(button(wrapper, 'Dismiss')).toBeDefined()
	})

	it('goes when it is dismissed, and takes nothing back', async () => {
		const wrapper = await toast()

		await button(wrapper, 'Dismiss').vm.$emit('click')

		expect(wrapper.find('.toast').exists()).toBe(false)
		expect(restoreVehicle).not.toHaveBeenCalled()
	})

	it('says the units were changed and changes them back', async () => {
		const store = useVehiclesStore()
		store.upsert(VEHICLE)
		vi.mocked(changeUnits).mockResolvedValue({ vehicle: { ...VEHICLE, odo_unit: 'mi', updated_at: 1700000900 }, change: 41 })
		vi.mocked(undoUnits).mockResolvedValue({ ...VEHICLE, odo_unit: 'km', updated_at: 1700000901 })
		await store.changeUnits('v-1', { odo_unit: 'mi', convert: [] })
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		expect(wrapper.text()).toContain('The units of B-XY 123 were changed.')

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(undoUnits).toHaveBeenCalledWith(expect.objectContaining({ updated_at: 1700000900 }), 41)
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	/**
	 * The store read the vehicle again (store.undo()), so the same click now carries its token. It
	 * still names the change the toast offered, so a unit change made meanwhile is not taken back
	 * in its place: the server refuses that as `ended: vehicle`.
	 */
	it('says in words that the vehicle moved on, and offers the undo of the same change again', async () => {
		const store = useVehiclesStore()
		store.upsert(VEHICLE)
		vi.mocked(changeUnits).mockResolvedValue({ vehicle: { ...VEHICLE, updated_at: 1700000900 }, change: 41 })
		vi.mocked(undoUnits).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue({ ...VEHICLE, updated_at: 1700000950 })
		await store.changeUnits('v-1', { odo_unit: 'mi', convert: [] })
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(wrapper.text()).toContain('The unit change could not be undone: the vehicle was changed somewhere else meanwhile. Try again.')
		expect(wrapper.text()).not.toContain('Changed since you read it')
		vi.mocked(undoUnits).mockResolvedValue({ ...VEHICLE, updated_at: 1700000951 })
		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(undoUnits).toHaveBeenLastCalledWith(expect.objectContaining({ updated_at: 1700000950 }), 41)
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	/**
	 * The undo names its change, and the server answers a change undone already with the vehicle
	 * (docs/api.md#the-unit-change), so the same click is safe once the token is read anew.
	 */
	it.each([
		['found no network', new OfflineError('No connection. Try again.')],
		['got no answer', new UnansweredError('The server answered 502')],
	])('offers the undo of a unit change again after it %s, on the token read anew', async (_, lost) => {
		const store = useVehiclesStore()
		store.upsert(VEHICLE)
		vi.mocked(changeUnits).mockResolvedValue({ vehicle: { ...VEHICLE, updated_at: 1700000900 }, change: 41 })
		vi.mocked(undoUnits).mockRejectedValueOnce(lost)
		vi.mocked(getVehicle).mockResolvedValue({ ...VEHICLE, updated_at: 1700000950 })
		await store.changeUnits('v-1', { odo_unit: 'mi', convert: [] })
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()
		vi.mocked(undoUnits).mockResolvedValue({ ...VEHICLE, updated_at: 1700000951 })
		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(undoUnits).toHaveBeenLastCalledWith(expect.objectContaining({ updated_at: 1700000950 }), 41)
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	/** A value in a unit changed since ends the undo, and the toast names which (docs/api.md#the-unit-change). */
	it.each([
		['entry', 'The unit change can no longer be undone: a new entry holds a value in the new units. Change the units again instead.'],
		['edit', 'The unit change can no longer be undone: a value in the new units was changed after it. Change the units again instead.'],
		['vehicle', 'The unit change can no longer be undone: the units or the tank size of the vehicle were changed after it. Change the units again instead.'],
		[null, 'The unit change can no longer be undone. Change the units again instead.'],
	])('says what ended the undo of a unit change: %s', async (ended, message) => {
		const store = useVehiclesStore()
		store.upsert(VEHICLE)
		vi.mocked(changeUnits).mockResolvedValue({ vehicle: { ...VEHICLE, updated_at: 1700000900 }, change: 41 })
		vi.mocked(undoUnits).mockRejectedValue(new RefusedError('later', 'not_undoable', /** @type {'entry'|'edit'|'vehicle'|null} */ (ended)))
		await store.changeUnits('v-1', { odo_unit: 'mi', convert: [] })
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(wrapper.text()).toContain(message)
		expect(button(wrapper, 'Undo')).toBeUndefined()
	})
})

/**
 * A lost answer may hide an undo that landed, and the same click would then be refused by the
 * token the undo spent. So the store finds out first, and the toast keeps *Undo* only while the
 * undo may still be made (docs/ui.md#the-entry-sheet-in-detail).
 */
describe('an undo whose answer was lost', () => {
	/** @type {[string, Error][]} */
	const LOST = [
		['found no network', new OfflineError('No connection. Try again.')],
		['got no answer', new UnansweredError('The server answered 502')],
	]

	/**
	 * @return {Promise<import('@vue/test-utils').VueWrapper>} the toast after a fill-up was deleted
	 */
	async function entryToast() {
		const store = useVehiclesStore()
		store.upsert(VEHICLE)
		await store.deleteEntry('v-1', 'energy', { uuid: 'e-1', updated_at: 1700000100 })

		return shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })
	}

	it.each(LOST)('counts an Entry back that is back after the undo %s', async (_, lost) => {
		vi.mocked(restoreEntry).mockRejectedValue(lost)
		vi.mocked(readEntry).mockResolvedValue(/** @type {any} */ ({ type: 'energy', energy: { uuid: 'e-1', updated_at: 1700000300 } }))
		const wrapper = await entryToast()

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(readEntry).toHaveBeenCalledWith('v-1', 'energy', 'e-1')
		expect(useVehiclesStore().restored).toBe(1)
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	it.each(LOST)('offers the undo again when the Entry is still deleted after it %s', async (_, lost) => {
		vi.mocked(restoreEntry).mockRejectedValueOnce(lost)
		vi.mocked(readEntry).mockRejectedValue(new NotFoundError('No such entry'))
		const wrapper = await entryToast()

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(wrapper.text()).toContain(failureReason(lost))
		expect(button(wrapper, 'Undo')).toBeDefined()
		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(restoreEntry).toHaveBeenCalledTimes(2)
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	/** Still offline: the next click finds out before it sends the undo again. */
	it('reads the Entry before the next try when the first read failed too', async () => {
		vi.mocked(restoreEntry).mockRejectedValue(new OfflineError('No connection. Try again.'))
		vi.mocked(readEntry).mockRejectedValueOnce(new OfflineError('No connection. Try again.'))
		const wrapper = await entryToast()

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(button(wrapper, 'Undo')).toBeDefined()
		vi.mocked(readEntry).mockResolvedValue(/** @type {any} */ ({ type: 'energy', energy: { uuid: 'e-1', updated_at: 1700000300 } }))
		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(restoreEntry).toHaveBeenCalledTimes(1)
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	it('counts a reminder back that its vehicle lists again', async () => {
		vi.mocked(restoreEntry).mockRejectedValue(new UnansweredError('The server answered 502'))
		vi.mocked(listReminders).mockResolvedValue(/** @type {any} */ ([{ uuid: 'r-1' }]))
		const store = useVehiclesStore()
		await store.deleteEntry('v-1', 'reminder', { uuid: 'r-1', updated_at: 1700000100 })
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(listReminders).toHaveBeenCalledWith('v-1')
		expect(store.restored).toBe(1)
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	it('counts a vehicle back that reads again, and lists it', async () => {
		vi.mocked(restoreVehicle).mockRejectedValue(new UnansweredError('The server answered 502'))
		vi.mocked(getVehicle).mockResolvedValue({ ...VEHICLE, updated_at: 1700000801 })
		const wrapper = await toast()

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(getVehicle).toHaveBeenCalledWith('v-1')
		expect(useVehiclesStore().list.map((one) => one.updated_at)).toEqual([1700000801])
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	it('offers the undo of a vehicle again while it still reads as deleted', async () => {
		vi.mocked(restoreVehicle).mockRejectedValueOnce(new UnansweredError('The server answered 502'))
		vi.mocked(getVehicle).mockRejectedValue(new NotFoundError('No such vehicle'))
		const wrapper = await toast()

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(button(wrapper, 'Undo')).toBeDefined()
		expect(useVehiclesStore().list).toEqual([])
	})

	/**
	 * The edit's token moved, and the Entry does not hold what the undo writes back: another change
	 * came, before the undo or after it, which the same click would not take back either. The
	 * toast says both and the timeline reads the Entry as it stands.
	 */
	it('says the undo of an edit may have landed once the Entry\'s token moved', async () => {
		vi.mocked(updateEntry).mockRejectedValue(new OfflineError('No connection. Try again.'))
		vi.mocked(readEntry).mockResolvedValue(/** @type {any} */ ({ type: 'energy', energy: { uuid: 'e-1', updated_at: 1700000400 } }))
		const store = useVehiclesStore()
		store.wrote('v-1', 'energy', { uuid: 'e-1', updated_at: 1700000300 }, { amount: 48200 })
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(store.restored).toBe(1)
		expect(wrapper.text()).toContain('The change may have been undone already, or the entry was changed somewhere else meanwhile. The timeline shows it as it is now.')
		expect(button(wrapper, 'Undo')).toBeUndefined()
		expect(updateEntry).toHaveBeenCalledTimes(1)
	})

	/** The Entry holds what the undo wrote back, so the undo landed (docs/ui.md#the-entry-sheet-in-detail). */
	it('counts the undo of an edit as done once the Entry reads back as it was before the edit', async () => {
		vi.mocked(updateEntry).mockRejectedValue(new OfflineError('No connection. Try again.'))
		vi.mocked(readEntry).mockResolvedValue(/** @type {any} */ ({ type: 'energy', energy: { uuid: 'e-1', amount: 48200, updated_at: 1700000400 } }))
		const store = useVehiclesStore()
		store.wrote('v-1', 'energy', { uuid: 'e-1', updated_at: 1700000300 }, { amount: 48200, units: { volume_unit: 'l' } })
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(store.restored).toBe(1)
		expect(store.offer).toBeNull()
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	it('offers the undo of an edit again while the Entry keeps the edit\'s token', async () => {
		vi.mocked(updateEntry).mockRejectedValueOnce(new OfflineError('No connection. Try again.'))
		vi.mocked(readEntry).mockResolvedValue(/** @type {any} */ ({ type: 'energy', energy: { uuid: 'e-1', updated_at: 1700000300 } }))
		const store = useVehiclesStore()
		store.wrote('v-1', 'energy', { uuid: 'e-1', updated_at: 1700000300 }, { amount: 48200 })
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(button(wrapper, 'Undo')).toBeDefined()
		expect(store.restored).toBe(0)
	})

	/** The undo of an import, and of a paper, answers a retry as the undo it repeats. */
	it.each(LOST)('offers the undo of an import again after it %s', async (_, lost) => {
		const store = useVehiclesStore()
		vi.mocked(runImport).mockResolvedValue({ counts: { new: 2, duplicate: 0, unreadable: 0, creates: 2 }, created: CREATED })
		vi.mocked(undoImport).mockRejectedValueOnce(lost).mockResolvedValue({ undone: 2 })
		await store.runImport('v-1', /** @type {any} */ ({ etag: 'e-1' }))
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()
		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(undoImport).toHaveBeenCalledTimes(2)
		expect(wrapper.find('.toast').exists()).toBe(false)
	})

	it.each(LOST)('offers the undo of a paper again after it %s', async (_, lost) => {
		vi.mocked(detachDocument).mockResolvedValue([])
		vi.mocked(restoreDocument).mockRejectedValueOnce(lost)
		await useVehiclesStore().detach('v-1', PAPER)
		const wrapper = shallowMount(UndoToast, { global: { renderStubDefaultSlot: true } })

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(button(wrapper, 'Undo')).toBeDefined()
	})

	/** The rate limit took nothing (docs/api.md#rate-limits), and its words say to try again. */
	it('offers the undo again after the rate limit, and finds nothing out', async () => {
		vi.mocked(restoreEntry).mockRejectedValueOnce(new TooManyError('The server answered 429'))
		const wrapper = await entryToast()

		await button(wrapper, 'Undo').vm.$emit('click')
		await flushPromises()

		expect(wrapper.text()).toContain('Try again in a minute.')
		expect(button(wrapper, 'Undo')).toBeDefined()
		expect(readEntry).not.toHaveBeenCalled()
	})
})
