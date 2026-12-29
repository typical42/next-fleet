/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { changeUnits, ConflictError, createVehicle, deleteEntry, deleteOutage, deleteVehicle, detachDocument, ForbiddenError, getVehicle, leaveVehicle, listOutages, listVehicles, NotFoundError, OfflineError, readInbox, recordMaintenance, recordReading, recordTrip, RefusedError, restoreDocument, restoreEntry, restoreOutage, restoreVehicle, runImport, UnansweredError, undoImport, undoUnits, updateEntry, updateVehicle } from '../services/api.js'
import { useInboxStore } from './inbox.js'
import { useVehiclesStore } from './index.js'

// The network is the api client's own seam (api.spec.js); what is under test here is what the
// store does with the two answers it can get.
vi.mock('../services/api.js', async (original) => ({
	...await original(),
	changeUnits: vi.fn(),
	createVehicle: vi.fn(),
	deleteEntry: vi.fn(),
	deleteOutage: vi.fn(),
	deleteVehicle: vi.fn(),
	detachDocument: vi.fn(),
	getVehicle: vi.fn(),
	leaveVehicle: vi.fn(),
	listOutages: vi.fn(),
	listVehicles: vi.fn(),
	readInbox: vi.fn(),
	recordMaintenance: vi.fn(),
	recordReading: vi.fn(),
	recordTrip: vi.fn(),
	restoreDocument: vi.fn(),
	restoreEntry: vi.fn(),
	restoreOutage: vi.fn(),
	restoreVehicle: vi.fn(),
	runImport: vi.fn(),
	undoImport: vi.fn(),
	undoUnits: vi.fn(),
	updateEntry: vi.fn(),
	updateVehicle: vi.fn(),
}))

/**
 * A vehicle as the server hands it over, with only the fields a test cares about spelled out.
 *
 * @param {Partial<import('../services/api.types.js').Vehicle>} fields - what this one differs in
 * @return {import('../services/api.types.js').Vehicle} the vehicle
 */
function vehicle(fields) {
	return { uuid: 'a', updated_at: 1750000000, lifecycle: 'active', odo_unit: 'km', ...fields }
}

/**
 * @param {Partial<import('../services/api.types.js').Vehicle>} fields - as vehicle() takes them
 * @return {import('../services/api.types.js').UnitChange} a unit change's answer, its id 41
 */
function unitChange(fields) {
	return { vehicle: vehicle(fields), change: 41 }
}

describe('vehicles store', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.resetAllMocks()
	})

	/** A paper taken off puts its file back in the inbox, and its undo takes it out again. */
	it('reads the inbox count again after a paper is detached and after it is restored', async () => {
		const PAPER = /** @type {any} */ ({ uuid: 'd-1', file_id: 42 })
		vi.mocked(readInbox).mockResolvedValueOnce({ folder: { file_id: 7, path: '/Belege' }, files: [], count: 0 })
		vi.mocked(readInbox).mockResolvedValueOnce({ folder: { file_id: 7, path: '/Belege' }, files: [], count: 1 })
		vi.mocked(readInbox).mockResolvedValueOnce({ folder: { file_id: 7, path: '/Belege' }, files: [], count: 0 })
		vi.mocked(detachDocument).mockResolvedValue([])
		vi.mocked(restoreDocument).mockResolvedValue([PAPER])
		const inbox = useInboxStore()
		await inbox.load()
		const store = useVehiclesStore()

		await store.detach('a', PAPER)
		await flushPromises()
		expect(inbox.count).toBe(1)

		await store.undo()
		await flushPromises()
		expect(inbox.count).toBe(0)
	})

	/** The list is the answer; the count beside the menu is no reason to keep a removed paper on screen. */
	it('takes a paper off without waiting for the inbox', async () => {
		vi.mocked(readInbox).mockResolvedValueOnce({ folder: { file_id: 7, path: '/Belege' }, files: [], count: 0 })
		vi.mocked(readInbox).mockReturnValueOnce(new Promise(() => {}))
		vi.mocked(detachDocument).mockResolvedValue([])
		await useInboxStore().load()

		await expect(useVehiclesStore().detach('a', /** @type {any} */ ({ uuid: 'd-1' }))).resolves.toEqual([])
	})

	it('identifies a vehicle by uuid, not by plate', () => {
		const store = useVehiclesStore()

		store.upsert(vehicle({ uuid: 'a', plate: 'M-AB 123' }))
		store.upsert(vehicle({ uuid: 'a', plate: 'M-XY 789', updated_at: 1750000001 }))

		expect(store.list.map((v) => v.plate)).toEqual(['M-XY 789'])
	})

	describe('a deleted outage', () => {
		const OUTAGE = /** @type {any} */ ({ uuid: 'o-1', updated_at: 1 })
		const DELETED = { ...OUTAGE, updated_at: 2 }

		beforeEach(() => {
			vi.mocked(deleteOutage).mockResolvedValue(DELETED)
		})

		/** The open one is the vehicle's status, so the vehicle says it is ready, and out of use again. */
		it('reads the vehicle again after the delete and after its undo', async () => {
			const out = vehicle({ status: /** @type {any} */ ({ outage: 'o-1' }) })
			vi.mocked(getVehicle).mockResolvedValueOnce(vehicle({ status: null })).mockResolvedValueOnce(out)
			const store = useVehiclesStore()
			store.upsert(out)

			await store.deleteOutage('a', OUTAGE)
			expect(store.byUuid.get('a')?.status).toBeNull()

			await store.undo()
			expect(restoreOutage).toHaveBeenCalledWith('a', DELETED)
			expect(store.byUuid.get('a')?.status).toEqual({ outage: 'o-1' })
			expect(store.offer).toBeNull()
			expect(store.restored).toBe(1)
		})

		/** Another set a status since, which the refusal names and the header has to show. */
		it('reads the vehicle again when the undo is refused', async () => {
			vi.mocked(getVehicle).mockResolvedValue(vehicle({}))
			const store = useVehiclesStore()
			await store.deleteOutage('a', OUTAGE)
			vi.mocked(restoreOutage).mockRejectedValue(new RefusedError('another outage', 'disposed'))
			vi.mocked(getVehicle).mockResolvedValue(vehicle(/** @type {any} */ ({ status: { outage: 'o-2' } })))

			await expect(store.undo()).rejects.toThrow('another outage')

			expect(store.byUuid.get('a')?.status).toEqual({ outage: 'o-2' })
			expect(store.offer?.kind).toBe('outage')
		})

		it.each([[[OUTAGE], null], [[], 'outage']])('counts a lost undo as done only when the list shows it: %j', async (list, kind) => {
			vi.mocked(getVehicle).mockResolvedValue(vehicle({}))
			vi.mocked(restoreOutage).mockRejectedValue(new OfflineError('offline'))
			vi.mocked(listOutages).mockResolvedValue(list)
			const store = useVehiclesStore()
			await store.deleteOutage('a', OUTAGE)

			await store.undo().catch(() => {})

			expect(store.offer?.kind ?? null).toBe(kind)
		})
	})

	describe('visible', () => {
		it('drops disposed vehicles and sinks laid-up ones', () => {
			const store = useVehiclesStore()

			store.upsert(vehicle({ uuid: 'laid', lifecycle: 'laid_up' }))
			store.upsert(vehicle({ uuid: 'gone', lifecycle: 'disposed' }))
			store.upsert(vehicle({ uuid: 'driven', lifecycle: 'active' }))

			expect(store.visible.map((v) => v.uuid)).toEqual(['driven', 'laid'])
		})
	})

	describe('load', () => {
		/** A vehicle deleted in another tab disappears here. */
		it('holds the fleet the server sent and nothing else', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'stale' }))
			vi.mocked(listVehicles).mockResolvedValue([vehicle({ uuid: 'fresh' })])

			await store.load()

			expect(store.list.map((v) => v.uuid)).toEqual(['fresh'])
		})
	})

	describe('create', () => {
		it('keeps what the server made of the five fields', async () => {
			const store = useVehiclesStore()
			vi.mocked(createVehicle).mockResolvedValue(vehicle({ uuid: 'new', odo_unit: 'h' }))

			const created = await store.create({ plate: 'M-EV 7' })

			expect(created.uuid).toBe('new')
			expect(store.list.map((v) => v.odo_unit)).toEqual(['h'])
		})

		/** A retry answers a vehicle trashed since with its deletion (docs/api.md#retried-creates). */
		it('holds no vehicle a retry answers as deleted', async () => {
			const store = useVehiclesStore()
			vi.mocked(createVehicle).mockResolvedValue(vehicle({ uuid: 'new', deleted_at: 9 }))

			await store.create({ plate: 'M-EV 7' })

			expect(store.list).toEqual([])
		})
	})

	describe('createReading', () => {
		it('re-reads the vehicle instead of counting the new value itself', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', odo_value: 148000 }))
			vi.mocked(recordReading).mockResolvedValue({ uuid: 'r1', value: 148320, origin: 'observed', flagged: false, kind: 'reading', read_at: 1750000000, read_at_off: 120, counter: 'main', updated_at: 1750000000 })
			vi.mocked(getVehicle).mockResolvedValue(vehicle({ uuid: 'a', odo_value: 148320 }))

			const reading = await store.createReading('a', { value: 148320, read_at_off: 120 })

			expect(reading.value).toBe(148320)
			expect(getVehicle).toHaveBeenCalledWith('a')
			expect(store.list[0].odo_value).toBe(148320)
		})

		it('does not report a written reading as failed because the vehicle would not come back', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', odo_value: 148000 }))
			vi.mocked(recordReading).mockResolvedValue({ uuid: 'r1', value: 148320, origin: 'observed', flagged: false, kind: 'reading', read_at: 1750000000, read_at_off: 120, counter: 'main', updated_at: 1750000000 })
			vi.mocked(getVehicle).mockRejectedValue(new Error('The server answered 503'))

			const reading = await store.createReading('a', { value: 148320, read_at_off: 120 })

			expect(reading.uuid).toBe('r1')
			expect(store.list[0].odo_value).toBe(148000)
		})

		it('lets a refused reading through and leaves the vehicle alone', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', odo_value: 148000 }))
			const refusal = new Error('value is a whole number, never negative')
			vi.mocked(recordReading).mockRejectedValue(refusal)

			await expect(store.createReading('a', { value: -1, read_at_off: 120 })).rejects.toBe(refusal)

			expect(getVehicle).not.toHaveBeenCalled()
			expect(store.list[0].odo_value).toBe(148000)
		})
	})

	describe('createTrip', () => {
		it('re-reads the vehicle the trip moved', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', odo_value: 148320 }))
			vi.mocked(recordTrip).mockResolvedValue(/** @type {any} */ ({ uuid: 't1', end_odo: 148402 }))
			vi.mocked(getVehicle).mockResolvedValue(vehicle({ uuid: 'a', odo_value: 148402 }))

			const trip = await store.createTrip('a', { ended_at: 1750000000, end_odo: 148402 })

			expect(trip.uuid).toBe('t1')
			expect(getVehicle).toHaveBeenCalledWith('a')
			expect(store.list[0].odo_value).toBe(148402)
		})

		it('does not report a written trip as failed because the vehicle would not come back', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', odo_value: 148320 }))
			vi.mocked(recordTrip).mockResolvedValue(/** @type {any} */ ({ uuid: 't1', end_odo: 148402 }))
			vi.mocked(getVehicle).mockRejectedValue(new Error('The server answered 503'))

			const trip = await store.createTrip('a', { ended_at: 1750000000, end_odo: 148402 })

			expect(trip.uuid).toBe('t1')
			expect(store.list[0].odo_value).toBe(148320)
		})

		it('lets a refused trip through and leaves the vehicle alone', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', odo_value: 148320 }))
			const refusal = new Error('a trip carries end_odo or distance')
			vi.mocked(recordTrip).mockRejectedValue(refusal)

			await expect(store.createTrip('a', { ended_at: 1750000000 })).rejects.toBe(refusal)

			expect(getVehicle).not.toHaveBeenCalled()
			expect(store.list[0].odo_value).toBe(148320)
		})
	})

	describe('save', () => {
		it('replaces its copy with what the server saved', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ plate: 'M-AB 123' }))
			vi.mocked(updateVehicle).mockResolvedValue(vehicle({ plate: 'M-XY 789', updated_at: 1750000001 }))

			await store.save(vehicle({ plate: 'M-XY 789' }))

			expect(store.list.map((v) => v.plate)).toEqual(['M-XY 789'])
		})

		it('lets a refused write through and keeps the row it holds', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ plate: 'M-AB 123' }))
			const refusal = new Error('Changed since you read it')
			vi.mocked(updateVehicle).mockRejectedValue(refusal)

			await expect(store.save(vehicle({ plate: 'M-XY 789' }))).rejects.toBe(refusal)

			expect(store.list.map((v) => v.plate)).toEqual(['M-AB 123'])
		})
	})

	describe('remove', () => {
		it('drops the vehicle and keeps the token the undo is checked against', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a' }))
			store.upsert(vehicle({ uuid: 'b' }))
			vi.mocked(deleteVehicle).mockResolvedValue(vehicle({ uuid: 'a', updated_at: 1750000002 }))

			await store.remove(vehicle({ uuid: 'a' }))

			expect(store.list.map((v) => v.uuid)).toEqual(['b'])
			expect(store.offer).toMatchObject({ kind: 'vehicle', deleted: { updated_at: 1750000002 } })
		})

		it('lets a refused delete through and keeps the vehicle', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a' }))
			const refusal = new Error('Changed since you read it')
			vi.mocked(deleteVehicle).mockRejectedValue(refusal)

			await expect(store.remove(vehicle({ uuid: 'a' }))).rejects.toBe(refusal)

			expect(store.list.map((v) => v.uuid)).toEqual(['a'])
			expect(store.offer).toBeNull()
		})
	})

	describe('leave', () => {
		it('drops the vehicle when no group still reaches it', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a' }))
			store.upsert(vehicle({ uuid: 'b' }))
			vi.mocked(leaveVehicle).mockResolvedValue({ role: null, groups: [] })

			expect(await store.leave('a')).toEqual({ role: null, groups: [] })

			expect(leaveVehicle).toHaveBeenCalledWith('a')
			expect(store.list.map((v) => v.uuid)).toEqual(['b'])
			expect(store.offer).toBeNull()
		})

		/** Its way back would carry a token the store no longer holds, and nothing would answer it. */
		it('lets go of the way back on the vehicle it drops, and only on it', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', updated_at: 1 }))
			store.upsert(vehicle({ uuid: 'b', updated_at: 1 }))
			vi.mocked(changeUnits).mockResolvedValue(unitChange({ uuid: 'a', updated_at: 2 }))
			vi.mocked(leaveVehicle).mockResolvedValue({ role: null, groups: [] })
			await store.changeUnits('a', { odo_unit: 'mi', convert: ['odo_unit'] })

			await store.leave('b')
			expect(store.offer).toEqual({ kind: 'units', vehicle: 'a', change: 41 })
			await store.leave('a')

			expect(store.offer).toBeNull()
		})

		/** A group still reaches it, so the server answers the undo either way. */
		it('keeps the way back on a vehicle a group still reaches', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', updated_at: 1 }))
			vi.mocked(changeUnits).mockResolvedValue(unitChange({ uuid: 'a', updated_at: 2 }))
			vi.mocked(leaveVehicle).mockResolvedValue({ role: null, groups: [{ grantee: 'crew', display_name: 'The Crew', role: 'manager' }] })
			vi.mocked(getVehicle).mockResolvedValue(vehicle({ uuid: 'a', updated_at: 2 }))
			await store.changeUnits('a', { odo_unit: 'mi', convert: ['odo_unit'] })

			await store.leave('a')

			expect(store.offer).toEqual({ kind: 'units', vehicle: 'a', change: 41 })
		})

		it('reads the vehicle again when a group still reaches it', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', may: ['view', 'log'] }))
			const held = { role: null, groups: [{ grantee: 'crew', display_name: 'The Crew', role: 'viewer' }] }
			vi.mocked(leaveVehicle).mockResolvedValue(held)
			vi.mocked(getVehicle).mockResolvedValue(vehicle({ uuid: 'a', may: ['view'] }))

			expect(await store.leave('a')).toEqual(held)

			expect(store.byUuid.get('a')?.may).toEqual(['view'])
		})

		it('lets a refused leave through and keeps the vehicle', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a' }))
			const refusal = new Error('No such vehicle')
			vi.mocked(leaveVehicle).mockRejectedValue(refusal)

			await expect(store.leave('a')).rejects.toBe(refusal)

			expect(store.list.map((v) => v.uuid)).toEqual(['a'])
		})

		/** A retry after a lost answer finds the grant given back already, so the screen reads again what is left. */
		it('drops the vehicle when a leave refused as out of reach finds it so', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a' }))
			store.upsert(vehicle({ uuid: 'b' }))
			const refusal = new ForbiddenError('Access denied')
			vi.mocked(leaveVehicle).mockRejectedValue(refusal)
			vi.mocked(getVehicle).mockRejectedValue(new ForbiddenError('Access denied'))

			await expect(store.leave('a')).rejects.toBe(refusal)

			expect(getVehicle).toHaveBeenCalledWith('a')
			expect(store.list.map((v) => v.uuid)).toEqual(['b'])
		})

		it('reads the vehicle again when a refused leave finds no grant of their own and a group still reaches it', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', may: ['view', 'log'] }))
			const refusal = new NotFoundError('No grant of your own')
			vi.mocked(leaveVehicle).mockRejectedValue(refusal)
			vi.mocked(getVehicle).mockResolvedValue(vehicle({ uuid: 'a', may: ['view'] }))

			await expect(store.leave('a')).rejects.toBe(refusal)

			expect(store.byUuid.get('a')?.may).toEqual(['view'])
		})
	})

	describe('undo', () => {
		/** The restore answers with a new token, which the store keeps for the next edit. */
		it('puts back the vehicle the last delete took, under the token it answered with', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', plate: 'M-AB 123' }))
			vi.mocked(deleteVehicle).mockResolvedValue(vehicle({ uuid: 'a', updated_at: 1750000002 }))
			vi.mocked(restoreVehicle).mockResolvedValue(vehicle({ uuid: 'a', plate: 'M-AB 123', updated_at: 1750000003 }))
			await store.remove(vehicle({ uuid: 'a' }))

			await store.undo()

			expect(restoreVehicle).toHaveBeenCalledWith(expect.objectContaining({ updated_at: 1750000002 }))
			expect(store.list.map((v) => [v.plate, v.updated_at])).toEqual([['M-AB 123', 1750000003]])
			expect(store.offer).toBeNull()
		})

		/** The overview stays mounted under a vehicle's undo, and reads the fleet's reminders on `restored`. */
		it('says a vehicle came back, as after any undo', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a' }))
			vi.mocked(deleteVehicle).mockResolvedValue(vehicle({ uuid: 'a', updated_at: 1750000002 }))
			vi.mocked(restoreVehicle).mockResolvedValue(vehicle({ uuid: 'a', updated_at: 1750000003 }))
			await store.remove(vehicle({ uuid: 'a' }))

			await store.undo()

			expect(store.restored).toBe(1)
		})

		/** Still deleted, so no row comes back; the offer stays for a second attempt. */
		it('lets a refused undo through and puts nothing back', async () => {
			const store = useVehiclesStore()
			const refusal = new Error('Changed since you read it')
			vi.mocked(deleteVehicle).mockResolvedValue(vehicle({ uuid: 'a', updated_at: 1750000002 }))
			vi.mocked(restoreVehicle).mockRejectedValue(refusal)
			store.upsert(vehicle({ uuid: 'a' }))
			await store.remove(vehicle({ uuid: 'a' }))

			await expect(store.undo()).rejects.toBe(refusal)

			expect(store.list).toEqual([])
			expect(store.offer).toMatchObject({ kind: 'vehicle', deleted: { uuid: 'a' } })
		})

		it('asks for nothing when there is nothing to undo', async () => {
			const store = useVehiclesStore()

			await store.undo()

			expect(restoreVehicle).not.toHaveBeenCalled()
		})

		/** A delete made while the undo was in flight is another row, with its own way back. */
		it('keeps a newer offer of the same kind made while it was in flight', async () => {
			const store = useVehiclesStore()
			/** @type {(value: any) => void} */
			let answer = () => {}
			vi.mocked(deleteEntry).mockResolvedValueOnce({ uuid: 'x-1', updated_at: 2 }).mockResolvedValueOnce({ uuid: 'x-2', updated_at: 2 })
			vi.mocked(restoreEntry).mockReturnValue(new Promise((resolve) => { answer = resolve }))
			await store.deleteEntry('a', 'expense', { uuid: 'x-1', updated_at: 1 })

			const undone = store.undo()
			await store.deleteEntry('a', 'expense', { uuid: 'x-2', updated_at: 1 })
			answer({ uuid: 'x-1', updated_at: 3 })
			await undone

			expect(store.offer).toMatchObject({ kind: 'entry', entry: { uuid: 'x-2' } })
		})
	})

	describe('a maintenance record', () => {
		/**
		 * Each write may close a reminder or reopen it (docs/architecture.md#reminder-engine); a
		 * fill-up closes none.
		 */
		it('tells whoever lists reminders each time it is written', async () => {
			const store = useVehiclesStore()
			vi.mocked(getVehicle).mockResolvedValue(vehicle({}))
			vi.mocked(recordMaintenance).mockResolvedValue({ uuid: 'm-1' })
			vi.mocked(updateEntry).mockResolvedValue({ uuid: 'm-1' })
			vi.mocked(deleteEntry).mockResolvedValue({ uuid: 'm-1', updated_at: 2 })
			vi.mocked(restoreEntry).mockResolvedValue({ uuid: 'm-1' })
			const entry = { uuid: 'm-1', updated_at: 1 }

			await store.createMaintenance('a', {})
			await store.revise('a', 'maintenance', entry, {})
			await store.deleteEntry('a', 'maintenance', entry)
			await store.undo()
			expect(store.reminded).toBe(4)

			await store.revise('a', 'energy', entry, {})
			expect(store.reminded).toBe(4)
		})

		/**
		 * The write may have landed and closed the reminder again, and then the delete's undo is no
		 * longer the latest change to it, as when the answer arrives (wrote()). No "Saved." either:
		 * nobody knows it was.
		 */
		it.each([
			['no connection', new OfflineError('No connection')],
			['a failed server', new UnansweredError('The server answered 502')],
		])('lets go of the undo of a deleted record when a new one closing the same reminder meets %s', async (_, lost) => {
			const store = useVehiclesStore()
			vi.mocked(getVehicle).mockResolvedValue(vehicle({}))
			vi.mocked(deleteEntry).mockResolvedValue({ uuid: 'm-1', updated_at: 2, closes: 'r-1' })
			vi.mocked(recordMaintenance).mockRejectedValue(lost)
			await store.deleteEntry('a', 'maintenance', { uuid: 'm-1', updated_at: 1 })

			await expect(store.createMaintenance('a', { title: 'Oil change', closes: 'r-1' })).rejects.toBe(lost)

			expect(store.offer).toBeNull()
		})

		it('lets go of the undo of a deleted record when an edit closing the same reminder loses its answer', async () => {
			const store = useVehiclesStore()
			vi.mocked(getVehicle).mockResolvedValue(vehicle({}))
			vi.mocked(deleteEntry).mockResolvedValue({ uuid: 'm-1', updated_at: 2, closes: 'r-1' })
			vi.mocked(updateEntry).mockRejectedValue(new OfflineError('No connection'))
			await store.deleteEntry('a', 'maintenance', { uuid: 'm-1', updated_at: 1 })

			await expect(store.revise('a', 'maintenance', { uuid: 'm-2', updated_at: 1 }, { title: 'Oil change', closes: 'r-1' })).rejects.toThrow('No connection')

			expect(store.offer).toBeNull()
		})

		/** Landed, the edit took its close of that reminder back, which changes the reminder too. */
		it('lets go of the undo of a deleted record when an edit moving off the same reminder loses its answer', async () => {
			const store = useVehiclesStore()
			vi.mocked(getVehicle).mockResolvedValue(vehicle({}))
			vi.mocked(deleteEntry).mockResolvedValue({ uuid: 'm-1', updated_at: 2, closes: 'r-1' })
			vi.mocked(updateEntry).mockRejectedValue(new OfflineError('No connection'))
			await store.deleteEntry('a', 'maintenance', { uuid: 'm-1', updated_at: 1 })

			await expect(store.revise('a', 'maintenance', { uuid: 'm-2', updated_at: 1, closes: 'r-1' }, { title: 'Oil change' })).rejects.toThrow('No connection')

			expect(store.offer).toBeNull()
		})

		/** A refusal is an answer: nothing landed, so the undo is still the latest change. */
		it.each([
			['a refusal', new RefusedError('in English', 'ends_in_future'), 'r-1'],
			['a conflict', new ConflictError('Changed since you read it'), 'r-1'],
			['a lost answer for another reminder', new OfflineError('No connection'), 'r-2'],
		])('keeps the undo of a deleted record after %s', async (_, failure, closes) => {
			const store = useVehiclesStore()
			vi.mocked(getVehicle).mockResolvedValue(vehicle({}))
			vi.mocked(deleteEntry).mockResolvedValue({ uuid: 'm-1', updated_at: 2, closes: 'r-1' })
			vi.mocked(recordMaintenance).mockRejectedValue(failure)
			await store.deleteEntry('a', 'maintenance', { uuid: 'm-1', updated_at: 1 })

			await expect(store.createMaintenance('a', { title: 'Oil change', closes })).rejects.toBe(failure)

			expect(store.offer).toMatchObject({ kind: 'entry', entry: { uuid: 'm-1' } })
		})
	})

	describe('an import', () => {
		const ASKED = /** @type {any} */ ({ file_id: 42, importer: 'lubelogger', record_type: 'fuel', etag: 'e-1' })
		const CREATED = [{ type: 'energy', uuid: 'e-1' }, { type: 'energy', uuid: 'e-2' }]
		const COUNTS = { new: 2, duplicate: 1, unreadable: 0, creates: 2 }

		/** Its fill-ups are Readings, so the counter moved; its list is the undo's only key. */
		it('re-reads the vehicle and holds the list the undo names', async () => {
			const store = useVehiclesStore()
			vi.mocked(runImport).mockResolvedValue({ counts: COUNTS, created: CREATED })
			vi.mocked(getVehicle).mockResolvedValue(vehicle({ uuid: 'a', odo_value: 1200 }))

			const result = await store.runImport('a', ASKED)

			expect(runImport).toHaveBeenCalledWith('a', ASKED)
			expect(result.counts).toEqual(COUNTS)
			expect(store.byUuid.get('a')?.odo_value).toBe(1200)
			expect(store.offer).toEqual({ kind: 'import', vehicle: 'a', counts: COUNTS, created: CREATED })
		})

		/** One offer at a time: the import's undo is the toast's, as a delete's is. */
		it('takes the place of the last delete\'s way back, and gives it up to the next', async () => {
			const store = useVehiclesStore()
			vi.mocked(getVehicle).mockResolvedValue(vehicle({}))
			vi.mocked(deleteEntry).mockResolvedValue({ uuid: 'm-1', updated_at: 2 })
			vi.mocked(runImport).mockResolvedValue({ counts: COUNTS, created: CREATED })
			await store.deleteEntry('a', 'expense', { uuid: 'x-1', updated_at: 1 })

			await store.runImport('a', ASKED)
			expect(store.offer?.kind).toBe('import')

			await store.deleteEntry('a', 'expense', { uuid: 'x-1', updated_at: 1 })
			expect(store.offer?.kind).toBe('entry')
		})

		/** The timeline, the header and the banner read again on `restored`, as after any undo. */
		it('is undone as the list it created, all of it', async () => {
			const store = useVehiclesStore()
			vi.mocked(runImport).mockResolvedValue({ counts: COUNTS, created: CREATED })
			vi.mocked(undoImport).mockResolvedValue({ undone: 2 })
			vi.mocked(getVehicle).mockResolvedValue(vehicle({}))
			await store.runImport('a', ASKED)

			await store.undo()

			expect(undoImport).toHaveBeenCalledWith('a', CREATED)
			expect(store.offer).toBeNull()
			expect(store.restored).toBe(1)
			expect(getVehicle).toHaveBeenCalledTimes(2)
		})

		/** The toast says it can no longer be undone as a whole; the offer is its to drop. */
		it('lets a refused undo through and keeps the offer', async () => {
			const store = useVehiclesStore()
			const refusal = new Error('Changed')
			vi.mocked(runImport).mockResolvedValue({ counts: COUNTS, created: CREATED })
			vi.mocked(undoImport).mockRejectedValue(refusal)
			vi.mocked(getVehicle).mockResolvedValue(vehicle({}))
			await store.runImport('a', ASKED)

			await expect(store.undo()).rejects.toBe(refusal)

			expect(store.offer).toEqual(expect.objectContaining({ kind: 'import', created: CREATED }))
			expect(store.restored).toBe(0)
		})

		it('is let go of like a delete', async () => {
			const store = useVehiclesStore()
			vi.mocked(runImport).mockResolvedValue({ counts: COUNTS, created: CREATED })
			vi.mocked(getVehicle).mockResolvedValue(vehicle({}))
			await store.runImport('a', ASKED)

			store.forget()

			expect(store.offer).toBeNull()
		})
	})

	describe('a unit change', () => {
		const ASKED = { odo_unit: 'mi', convert: ['odo_unit'] }

		/** The vehicle's answer carries the new units and token; the undo is the toast's. */
		it('holds the changed vehicle and offers the way back', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', updated_at: 1 }))
			vi.mocked(changeUnits).mockResolvedValue(unitChange({ uuid: 'a', odo_unit: 'mi', updated_at: 2 }))

			await store.changeUnits('a', ASKED)

			expect(changeUnits).toHaveBeenCalledWith(expect.objectContaining({ uuid: 'a', updated_at: 1 }), ASKED)
			expect(store.byUuid.get('a')?.odo_unit).toBe('mi')
			expect(store.offer).toEqual({ kind: 'units', vehicle: 'a', change: 41 })
			expect(store.restored).toBe(1)
		})

		it('is undone on the token the change answered with, naming the change', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', updated_at: 1 }))
			vi.mocked(changeUnits).mockResolvedValue(unitChange({ uuid: 'a', odo_unit: 'mi', updated_at: 2 }))
			vi.mocked(undoUnits).mockResolvedValue(vehicle({ uuid: 'a', odo_unit: 'km', updated_at: 3 }))
			await store.changeUnits('a', ASKED)

			await store.undo()

			expect(undoUnits).toHaveBeenCalledWith(expect.objectContaining({ updated_at: 2 }), 41)
			expect(store.byUuid.get('a')?.odo_unit).toBe('km')
			expect(store.offer).toBeNull()
			expect(store.restored).toBe(2)
		})

		/** Once a value in a unit changed the undo is refused; the toast says so and the offer is its to drop. */
		it('keeps the offer when the undo is refused', async () => {
			const store = useVehiclesStore()
			const refusal = new RefusedError('later', 'not_undoable')
			store.upsert(vehicle({ uuid: 'a', updated_at: 1 }))
			vi.mocked(changeUnits).mockResolvedValue(unitChange({ uuid: 'a', updated_at: 2 }))
			vi.mocked(undoUnits).mockRejectedValue(refusal)
			await store.changeUnits('a', ASKED)

			await expect(store.undo()).rejects.toBe(refusal)

			expect(store.offer).toEqual({ kind: 'units', vehicle: 'a', change: 41 })
		})

		/** The sheet says "open it again", which reads the store: the next try must carry the new token. */
		it('reads the vehicle again when the change is refused for a stale token', async () => {
			const store = useVehiclesStore()
			const refusal = new ConflictError('moved on')
			store.upsert(vehicle({ uuid: 'a', updated_at: 1 }))
			vi.mocked(changeUnits).mockRejectedValue(refusal)
			vi.mocked(getVehicle).mockResolvedValue(vehicle({ uuid: 'a', updated_at: 5 }))

			await expect(store.changeUnits('a', ASKED)).rejects.toBe(refusal)

			expect(store.byUuid.get('a')?.updated_at).toBe(5)
			expect(store.offer).toBeNull()
		})

		/** The read names the newest change: a new one in the units sent is this change, and its id is the undo's. */
		it('counts a change whose answer was lost as made when the vehicle read again shows it', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', updated_at: 1, unit_change: 30 }))
			vi.mocked(changeUnits).mockRejectedValue(new UnansweredError('The server answered 502'))
			vi.mocked(getVehicle).mockResolvedValue(vehicle({ uuid: 'a', odo_unit: 'mi', updated_at: 2, unit_change: 41 }))

			const changed = await store.changeUnits('a', ASKED)

			expect(changed.odo_unit).toBe('mi')
			expect(store.byUuid.get('a')?.updated_at).toBe(2)
			expect(store.offer).toEqual({ kind: 'units', vehicle: 'a', change: 41 })
			expect(store.restored).toBe(1)
		})

		it('leaves a lost answer unknown when the vehicle read again still has the units it had', async () => {
			const store = useVehiclesStore()
			const lost = new UnansweredError('The server answered 502')
			store.upsert(vehicle({ uuid: 'a', updated_at: 1, unit_change: 30 }))
			vi.mocked(changeUnits).mockRejectedValue(lost)
			vi.mocked(getVehicle).mockResolvedValue(vehicle({ uuid: 'a', updated_at: 1, unit_change: 30 }))

			await expect(store.changeUnits('a', ASKED)).rejects.toBe(lost)

			expect(store.offer).toBeNull()
		})

		/** The retry carries the token its own change spent; the 412 is no other writer's. */
		it('counts the retry\'s 412 as the lost try made when the read shows its change', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', updated_at: 1, unit_change: null }))
			vi.mocked(changeUnits).mockRejectedValueOnce(new OfflineError('No connection')).mockRejectedValueOnce(new ConflictError('moved on'))
			vi.mocked(getVehicle).mockRejectedValueOnce(new OfflineError('No connection'))
				.mockResolvedValueOnce(vehicle({ uuid: 'a', odo_unit: 'mi', updated_at: 2, unit_change: 41 }))
			await expect(store.changeUnits('a', ASKED)).rejects.toBeInstanceOf(OfflineError)

			await store.changeUnits('a', ASKED)

			expect(store.offer).toEqual({ kind: 'units', vehicle: 'a', change: 41 })
		})

		/** The newest change then is another's, and its undo would take back the wrong one. */
		it('leaves a lost answer unknown when the read shows a unit changed that was not asked', async () => {
			const store = useVehiclesStore()
			const lost = new UnansweredError('The server answered 502')
			store.upsert(vehicle({ uuid: 'a', updated_at: 1, volume_unit: 'l', unit_change: null }))
			vi.mocked(changeUnits).mockRejectedValue(lost)
			vi.mocked(getVehicle).mockResolvedValue(vehicle({ uuid: 'a', odo_unit: 'mi', volume_unit: 'us_gal', updated_at: 3, unit_change: 42 }))

			await expect(store.changeUnits('a', ASKED)).rejects.toBe(lost)

			expect(store.offer).toBeNull()
		})

		/** Sent again, it would change no unit and be refused for that. */
		it('sends no retry when another read brought the lost try\'s change in meanwhile', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', updated_at: 1, unit_change: null }))
			vi.mocked(changeUnits).mockRejectedValueOnce(new OfflineError('No connection'))
			vi.mocked(getVehicle).mockRejectedValueOnce(new OfflineError('No connection'))
			await expect(store.changeUnits('a', ASKED)).rejects.toBeInstanceOf(OfflineError)
			store.upsert(vehicle({ uuid: 'a', odo_unit: 'mi', updated_at: 2, unit_change: 41 }))

			await store.changeUnits('a', ASKED)

			expect(changeUnits).toHaveBeenCalledTimes(1)
			expect(store.offer).toEqual({ kind: 'units', vehicle: 'a', change: 41 })
		})

		/** With no try of its own lost, a change in those units is another tab's. */
		it('leaves a 412 refused when no try lost its answer, though the read shows the units sent', async () => {
			const store = useVehiclesStore()
			const refusal = new ConflictError('moved on')
			store.upsert(vehicle({ uuid: 'a', updated_at: 1, unit_change: null }))
			vi.mocked(changeUnits).mockRejectedValue(refusal)
			vi.mocked(getVehicle).mockResolvedValue(vehicle({ uuid: 'a', odo_unit: 'mi', updated_at: 2, unit_change: 41 }))

			await expect(store.changeUnits('a', ASKED)).rejects.toBe(refusal)

			expect(store.offer).toBeNull()
		})

		/** The token read again says nothing of a unit change made since: the id keeps it from being taken back. */
		it('reads the vehicle again when the undo is refused for a stale token, and retries naming the same change', async () => {
			const store = useVehiclesStore()
			const refusal = new ConflictError('moved on')
			store.upsert(vehicle({ uuid: 'a', updated_at: 1 }))
			vi.mocked(changeUnits).mockResolvedValue(unitChange({ uuid: 'a', updated_at: 2 }))
			vi.mocked(undoUnits).mockRejectedValueOnce(refusal).mockResolvedValueOnce(vehicle({ uuid: 'a', updated_at: 6 }))
			vi.mocked(getVehicle).mockResolvedValue(vehicle({ uuid: 'a', updated_at: 5 }))
			await store.changeUnits('a', ASKED)

			await expect(store.undo()).rejects.toBe(refusal)
			expect(store.offer).toEqual({ kind: 'units', vehicle: 'a', change: 41 })
			await store.undo()

			expect(undoUnits).toHaveBeenLastCalledWith(expect.objectContaining({ updated_at: 5 }), 41)
		})

		/** An entry with a value in a unit ends the undo on the server, so the offer goes with it. */
		it('is spent once an entry with a value in a unit is written to its vehicle', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', updated_at: 1 }))
			vi.mocked(changeUnits).mockResolvedValue(unitChange({ uuid: 'a', updated_at: 2 }))
			await store.changeUnits('a', ASKED)

			store.wrote('a', 'odometer', { uuid: 'r-1', updated_at: 3 })

			expect(store.offer?.kind).toBe('save')
		})

		/** A value in a unit written another way, a reminder or a handover, ends it too. */
		it('is spent on that vehicle only once a value in a unit is written', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', updated_at: 1 }))
			vi.mocked(changeUnits).mockResolvedValue(unitChange({ uuid: 'a', updated_at: 2 }))
			await store.changeUnits('a', ASKED)

			store.measured('b')
			expect(store.offer).toEqual({ kind: 'units', vehicle: 'a', change: 41 })
			store.measured('a')
			expect(store.offer).toBeNull()
		})

		/**
		 * A reminder by the counter or a handover freezes the counter unit, and its write reads no
		 * vehicle back: the edit sheet would offer the unit as free.
		 */
		it('reads the vehicle again whose counter a value written another way may have frozen', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', units_frozen: { odo_unit: false, volume_unit: false, gas_unit: false } }))
			store.upsert(vehicle({ uuid: 'b', units_frozen: { odo_unit: true, volume_unit: false, gas_unit: false } }))
			vi.mocked(getVehicle).mockResolvedValue(vehicle({ uuid: 'a', units_frozen: { odo_unit: true, volume_unit: false, gas_unit: false } }))

			await store.measured('b')
			expect(getVehicle).not.toHaveBeenCalled()
			await store.measured('a')

			expect(getVehicle).toHaveBeenCalledWith('a')
			expect(store.byUuid.get('a')?.units_frozen?.odo_unit).toBe(true)
		})

		/** One without, such as an expense, leaves it open there, so the offer stands. */
		it('stands after an entry with no value in a unit', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', updated_at: 1 }))
			vi.mocked(changeUnits).mockResolvedValue(unitChange({ uuid: 'a', updated_at: 2 }))
			await store.changeUnits('a', ASKED)

			store.wrote('a', 'expense', { uuid: 'x-1', updated_at: 3 }, null, false)

			expect(store.offer).toEqual({ kind: 'units', vehicle: 'a', change: 41 })
		})

		it('gives way to the next offer', async () => {
			const store = useVehiclesStore()
			store.upsert(vehicle({ uuid: 'a', updated_at: 1 }))
			vi.mocked(changeUnits).mockResolvedValue(unitChange({ uuid: 'a', updated_at: 2 }))
			vi.mocked(deleteEntry).mockResolvedValue({ uuid: 'x-1', updated_at: 2 })
			vi.mocked(getVehicle).mockResolvedValue(vehicle({ uuid: 'a', updated_at: 2 }))
			await store.changeUnits('a', ASKED)

			await store.deleteEntry('a', 'expense', { uuid: 'x-1', updated_at: 1 })

			expect(store.offer?.kind).toBe('entry')
		})
	})

	describe('forget', () => {
		it('lets go of the deleted vehicle', async () => {
			const store = useVehiclesStore()
			vi.mocked(deleteVehicle).mockResolvedValue(vehicle({ uuid: 'a', updated_at: 1750000002 }))
			store.upsert(vehicle({ uuid: 'a' }))
			await store.remove(vehicle({ uuid: 'a' }))

			store.forget()

			expect(store.offer).toBeNull()
		})
	})
})

describe('reading one vehicle again', () => {
	beforeEach(() => {
		setActivePinia(createPinia())
		vi.resetAllMocks()
	})

	/** Opening a sheet reads the vehicle and so does its save; the first answer may come last. */
	it('drops an answer that comes after a later read\'s', async () => {
		const store = useVehiclesStore()
		/** @type {(vehicle: any) => void} */
		let late = () => {}
		vi.mocked(getVehicle)
			.mockReturnValueOnce(new Promise((resolve) => { late = resolve }))
			.mockResolvedValueOnce(/** @type {any} */ ({ uuid: 'v-1', updated_at: 2 }))

		const first = store.refresh('v-1')
		await store.refresh('v-1')
		late({ uuid: 'v-1', updated_at: 1 })

		expect(await first).toEqual({ uuid: 'v-1', updated_at: 2 })
		expect(store.byUuid.get('v-1')).toEqual({ uuid: 'v-1', updated_at: 2 })
	})
})
