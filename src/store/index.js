/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { defineStore } from 'pinia'
import { computed, ref, shallowRef } from 'vue'

// A namespace, so an action may share its name with the call beneath it: `deleteEntry` here calls
// `api.deleteEntry`. The creates do not: `createTrip` calls `api.recordTrip`.
import * as api from '../services/api.js'
import { may } from '../utils/access.js'
import { fromPicker } from '../utils/dates.js'
import { failureKind } from '../utils/failures.js'
import { rewrite } from '../utils/reminders.js'
import { holds, retriedEdit } from '../utils/retried.js'
import { useInboxStore } from './inbox.js'

/** @typedef {import('../services/api.types.js').Vehicle} Vehicle */
/** @typedef {import('../services/api.types.js').Reading} Reading */
/** @typedef {import('../services/api.types.js').Reminder} Reminder */
/** @typedef {import('../services/api.types.js').Written} Written */
/** @typedef {{uuid: string, updated_at: number, closes?: string|null}} Answered */

/**
 * The way back the toast offers, by what it takes back:
 * - `vehicle`: a deleted vehicle. `deleted` is the delete's answer, the only holder of the token the
 *   undo takes.
 * - `entry`: a deleted Entry or Reminder, and the delete's answer.
 * - `import`: what an import created, which is all its undo names (docs/architecture.md#import).
 * - `paper`: a paper taken off. No token: nothing edits a document (docs/architecture.md#documents).
 * - `outage`: a deleted outage, and the delete's answer.
 * - `units`: a unit change, by the id it answered with, so the undo takes back this change and
 *   never one made since (docs/architecture.md#the-unit-change).
 * - `save`: the entry sheet's last save, for the toast's "Saved.". An edit carries its new token and
 *   the fields it replaced. A new Entry carries its answer and no fields, so it offers nothing
 *   back; the timeline deletes it.
 *
 * @typedef {{kind: 'vehicle', vehicle: string, deleted: Vehicle}
 *   | {kind: 'entry', vehicle: string, type: Written, entry: Answered}
 *   | {kind: 'import', vehicle: string, counts: import('../services/api.types.js').ImportCounts, created: {type: string, uuid: string}[]}
 *   | {kind: 'paper', vehicle: string, document: string}
 *   | {kind: 'outage', vehicle: string, outage: Answered}
 *   | {kind: 'units', vehicle: string, change: number}
 *   | {kind: 'save', vehicle: string, type: Written, entry: Answered|null, before: object|null}} Offer
 */

/**
 * A sold vehicle leaves the overview and a laid-up one sinks below the driven ones
 * (docs/ui.md#screens). Array#sort is stable, so the navigation keeps the server's order within a
 * rank; the overview reorders by urgency (`fleetByUrgency`, src/utils/reminders.js).
 */
/** @type {Record<string, number>} */
const RANK = { active: 0, laid_up: 1 }

/**
 * An edit's undo whose answer was lost, on an Entry whose token moved since: the undo landed, or
 * another change came first. The store cannot tell which (undo()).
 */
export class UnsettledUndoError extends Error {}

/** Vehicles held by uuid: a plate is a label the user may change. */
export const useVehiclesStore = defineStore('vehicles', () => {
	/** @type {import('vue').Ref<Map<string, Vehicle>>} */
	const byUuid = ref(new Map())

	/**
	 * The way back, one offer at a time (docs/architecture.md#concurrency): each new one takes the
	 * place of the last. State rather than a return value, because a delete unmounts the screen
	 * that asked.
	 *
	 * @type {import('vue').Ref<Offer|null>}
	 */
	const offer = ref(null)

	/**
	 * The outage a new Maintenance Record may have been the end of. Beside the offer, not one of its
	 * kinds: it stands with an undo and does not take its place.
	 *
	 * @type {import('vue').ShallowRef<{vehicle: string, outage: string}|null>}
	 */
	const mended = shallowRef(null)

	/**
	 * The vehicle the toast offers *Back to Ready* for: while that outage is its status and the
	 * session may end it.
	 */
	const ready = computed(() => {
		const vehicle = byUuid.value.get(mended.value?.vehicle ?? '')

		return vehicle?.status && vehicle.status.outage === mended.value?.outage && may(vehicle, 'edit') ? vehicle : null
	})

	/**
	 * The list the last paper's undo answered, for the papers section to show: the toast that makes
	 * the undo knows no section, as with `restored`.
	 *
	 * @type {import('vue').Ref<{vehicle: string, list: import('../services/api.types.js').Document[]}|null>}
	 */
	const refiled = ref(null)

	/**
	 * Counts undos that changed a timeline. The toast that makes them lives in the app shell and
	 * knows no timeline; a timeline watches this and reads itself again.
	 */
	const restored = ref(0)

	/**
	 * Counts writes that moved a reminder behind the due banner's back: `createReminder()`, and every write
	 * to a Maintenance Record, which may close one. The banner watches this and reads itself again.
	 */
	const reminded = ref(0)

	const list = computed(() => [...byUuid.value.values()])

	const visible = computed(() => list.value
		.filter((vehicle) => vehicle.lifecycle !== 'disposed')
		.sort((a, b) => (RANK[a.lifecycle ?? 'active'] ?? 0) - (RANK[b.lifecycle ?? 'active'] ?? 0)))

	/**
	 * Put a way back in the toast. What stood there goes, *Back to Ready* included.
	 *
	 * @param {Offer} next - the way back
	 */
	function propose(next) {
		offer.value = next
		mended.value = null
	}

	/**
	 * @param {Vehicle} vehicle - the vehicle to add or replace
	 */
	function upsert(vehicle) {
		byUuid.value.set(vehicle.uuid, vehicle)
	}

	/**
	 * Read the fleet. The answer is the whole truth, so what it leaves out is dropped rather than
	 * kept as a row nothing can write to.
	 *
	 * @return {Promise<void>} when the store holds the fleet
	 */
	async function load() {
		const fleet = await api.listVehicles()

		byUuid.value = new Map(fleet.map((vehicle) => [vehicle.uuid, vehicle]))
	}

	/**
	 * Add a vehicle and hold what the server made of it, identity and defaults included.
	 *
	 * @param {Partial<Vehicle> & import('../services/api.types.js').Retried} fields - the ones the create sheet asks for (docs/ui.md#details-that-decide-whether-it-feels-easy)
	 * @return {Promise<Vehicle>} the vehicle as the server made it
	 */
	async function create(fields) {
		const vehicle = await api.createVehicle(fields)
		// A retry answers a vehicle trashed since (docs/api.md#retried-creates); the fleet holds none.
		if (vehicle.deleted_at == null) {
			upsert(vehicle)
		}

		return vehicle
	}

	/**
	 * Write a vehicle back and hold what the server saved, token included. A refusal is not caught:
	 * the sheet must stay open and offer the retry (docs/ui.md#the-entry-sheet-in-detail).
	 *
	 * @param {Vehicle} vehicle - the vehicle as edited, carrying the `updated_at` it was read with
	 * @return {Promise<Vehicle>} the vehicle as the server now holds it
	 */
	async function save(vehicle) {
		const saved = await api.updateVehicle(vehicle)
		upsert(saved)

		return saved
	}

	/**
	 * Delete a vehicle and drop it from the fleet: `visible` hides only disposed ones, so a kept
	 * row would still be listed. The answer is held as the offer. A refusal is not caught, as with
	 * `save()`.
	 *
	 * @param {Vehicle} vehicle - the vehicle as it was read, carrying the `updated_at` it was read with
	 * @return {Promise<void>} when it is out of the fleet and the way back is held
	 */
	async function remove(vehicle) {
		propose({ kind: 'vehicle', vehicle: vehicle.uuid, deleted: await api.deleteVehicle(vehicle) })
		byUuid.value.delete(vehicle.uuid)
	}

	/**
	 * Give back the session's own grant. With no group still reaching the vehicle it leaves the
	 * fleet, with no way back: only the owner grants again. An offer on it goes too: the session
	 * may no longer write there, and a unit change's undo carries a token the store no longer
	 * holds. Otherwise it is read again for what the group allows; a failed read leaves it stale,
	 * as in refresh(), and the server refuses the rest. A refused leave is not caught, as with
	 * `save()`. A 403 or 404 may be the retry of a leave whose answer was lost, so the vehicle is
	 * read again first, and dropped when that read is refused the same way.
	 *
	 * @param {string} uuid - the vehicle
	 * @return {Promise<import('../services/api.types.js').Held>} what the session still holds on it
	 */
	async function leave(uuid) {
		let held
		try {
			held = await api.leaveVehicle(uuid)
		} catch (error) {
			if (error instanceof api.ForbiddenError || error instanceof api.NotFoundError) {
				await stillReached(uuid)
			}
			throw error
		}
		if (held.groups.length === 0) {
			drop(uuid)
			return held
		}
		await stillReached(uuid)

		return held
	}

	/**
	 * Takes a vehicle the session no longer reaches out of the fleet, and the offer on it: an undo
	 * there would be refused.
	 *
	 * @param {string} uuid - the vehicle
	 */
	function drop(uuid) {
		byUuid.value.delete(uuid)
		if (offer.value?.vehicle === uuid) {
			offer.value = null
		}
	}

	/**
	 * Reads a vehicle again after a leave, and drops it when the read is refused as out of reach.
	 * Any other failure leaves it stale (refresh()).
	 *
	 * @param {string} uuid - the vehicle
	 */
	async function stillReached(uuid) {
		try {
			upsert(await api.getVehicle(uuid))
		} catch (error) {
			if (error instanceof api.ForbiddenError || error instanceof api.NotFoundError) {
				drop(uuid)
			}
		}
	}

	/**
	 * Delete one Entry or Reminder - a trip under Logbook Mode is voided - and hold the way back,
	 * one offer at a time. A refusal is not caught, as with `save()`.
	 *
	 * @param {string} uuid - the vehicle it hangs off
	 * @param {import('../services/api.types.js').Written} type - which kind it is
	 * @param {{uuid: string, updated_at: number}} entry - the Entry as it was read
	 * @return {Promise<void>} when it is gone and the way back is held
	 */
	async function deleteEntry(uuid, type, entry) {
		const left = await moving(uuid, type, () => api.deleteEntry(uuid, type, entry))
		propose({ kind: 'entry', vehicle: uuid, type, entry: left })
	}

	/**
	 * Take a paper off a vehicle and hold the way back, one offer at a time. A refusal is not
	 * caught, as with `save()`.
	 *
	 * @param {string} uuid - the vehicle
	 * @param {import('../services/api.types.js').Document} paper - the one to take off
	 * @return {Promise<import('../services/api.types.js').Document[]>} the list as it now stands
	 */
	async function detach(uuid, paper) {
		const list = await api.detachDocument(uuid, paper.uuid)
		propose({ kind: 'paper', vehicle: uuid, document: paper.uuid })
		// The file may wait in the inbox folder again. Not awaited: the list is the answer.
		useInboxStore().refresh()

		return list
	}

	/**
	 * Delete an outage and hold the way back, one offer at a time. It may have been the vehicle's
	 * status, so the vehicle is read again. A refusal is not caught, as with `save()`.
	 *
	 * @param {string} uuid - the vehicle
	 * @param {Answered} outage - as it was read
	 * @return {Promise<void>} when it is gone and the way back is held
	 */
	async function deleteOutage(uuid, outage) {
		propose({ kind: 'outage', vehicle: uuid, outage: await api.deleteOutage(uuid, outage) })
		await refresh(uuid)
	}

	/**
	 * Import a file: every row the preview with the same answers counted, in one write, and the
	 * way back held as a delete's is. Its fill-ups and records are Readings, so the vehicle is
	 * read back. A refusal is not caught, as with `save()`.
	 *
	 * @param {string} uuid - the vehicle
	 * @param {import('../services/api.types.js').ImportAsked & {etag: string}} asked - the preview's request and its etag
	 * @return {Promise<import('../services/api.types.js').ImportResult>} what the import answered
	 */
	async function runImport(uuid, asked) {
		const result = await counted(uuid, () => api.runImport(uuid, asked))
		propose({ kind: 'import', vehicle: uuid, counts: result.counts, created: result.created })

		return result
	}

	/**
	 * Change a vehicle's units, and hold the way back, one offer at a time. Every row of the
	 * vehicle may have changed, so the timelines read themselves again on `restored`. A refusal is
	 * not caught, as with `save()`.
	 *
	 * A try whose answer was lost counts as made once the vehicle, read again, shows the change
	 * (madeBy()): read at once, or by a retry's 412, or by any read before the retry. The way back
	 * is then offered as after an answer (docs/api.md#the-unit-change).
	 *
	 * @param {string} uuid - the vehicle, as the store holds it
	 * @param {import('../services/api.types.js').UnitsAsked} asked - the units and what converts
	 * @return {Promise<Vehicle>} the vehicle in its new units
	 */
	async function changeUnits(uuid, asked) {
		const held = /** @type {Vehicle} */ (byUuid.value.get(uuid))
		const lostBefore = lostUnits.has(uuid)
		const before = lostUnits.get(uuid) ?? { change: held.unit_change ?? null, units: unitsOf(held) }
		let answer = lostBefore && madeBy(held, before, asked) ? { vehicle: held, change: /** @type {number} */ (held.unit_change) } : null
		try {
			answer ??= await api.changeUnits(held, asked)
		} catch (error) {
			const lost = failureKind(error) === 'unsure'
			if (lost) {
				lostUnits.set(uuid, before)
			}
			// A 412 after a lost try is that try's own change, when the read shows it.
			const mine = lost || (error instanceof api.ConflictError && lostBefore)
			const read = error instanceof api.ConflictError || mine ? await refresh(uuid) : null
			if (!mine || read === null || !madeBy(read, before, asked)) {
				throw error
			}
			answer = { vehicle: read, change: /** @type {number} */ (read.unit_change) }
		}
		lostUnits.delete(uuid)
		const { vehicle, change } = answer
		upsert(vehicle)
		propose({ kind: 'units', vehicle: uuid, change })
		restored.value++

		return vehicle
	}

	/**
	 * Each vehicle as a try whose answer was lost found it: its newest unit change and its units.
	 *
	 * @typedef {{change: number|null, units: Record<UnitColumn, string|undefined>}} UnitsBefore
	 * @typedef {'odo_unit'|'volume_unit'|'gas_unit'} UnitColumn
	 * @type {Map<string, UnitsBefore>}
	 */
	const lostUnits = new Map()

	/** @type {UnitColumn[]} */
	const UNIT_COLUMNS = ['odo_unit', 'volume_unit', 'gas_unit']

	/**
	 * @param {Vehicle} held - a vehicle
	 * @return {Record<UnitColumn, string|undefined>} its units
	 */
	function unitsOf(held) {
		return { odo_unit: held.odo_unit, volume_unit: held.volume_unit, gas_unit: held.gas_unit }
	}

	/**
	 * Whether the vehicle as read shows a change made as `asked`: a newer change than before, and
	 * its units those it had with the asked ones put in. A change of another unit since, or an undo
	 * (`unit_change` null), makes the newest change another's, whose undo would take back the
	 * wrong one. Another tab's change to the same units is told apart by nothing; its undo is as
	 * good.
	 *
	 * @param {Vehicle} read - the vehicle read again
	 * @param {UnitsBefore} before - as the lost try found it
	 * @param {import('../services/api.types.js').UnitsAsked} asked - the units sent
	 * @return {boolean} whether the change landed
	 */
	function madeBy(read, before, asked) {
		return read.unit_change != null && read.unit_change !== before.change
			&& UNIT_COLUMNS.every((column) => read[column] === (asked[column] || before.units[column]))
	}

	/**
	 * Offers whose undo lost its answer. It may have landed, and then the same undo is refused by
	 * the token it spent, so the next try finds out first (landed()).
	 *
	 * @type {WeakSet<Offer>}
	 */
	const unsure = new WeakSet()

	/**
	 * Take back the standing offer: a delete on the token it answered with, an import as the list
	 * it created, an edit by writing back what it replaced (docs/architecture.md#concurrency). A
	 * refusal leaves the offer standing; it is the only way back. An undo whose answer was lost
	 * counts as done when a read shows it landed (docs/ui.md#the-entry-sheet-in-detail). With no
	 * offer, as after a page load, it asks for nothing.
	 *
	 * @return {Promise<void>} when the vehicle, the Entry, the paper or the edited Entry is back, or the import's entries gone
	 * @throws {UnsettledUndoError} when an edit's undo lost its answer and the Entry moved on since
	 */
	async function undo() {
		const taken = offer.value
		// A new Entry's "Saved." holds nothing to write back.
		if (taken === null || (taken.kind === 'save' && (!taken.entry || !taken.before))) {
			return
		}

		let found = unsure.has(taken) ? await landed(taken) : 'no'
		if (found === 'no') {
			try {
				await takeBack(taken)
				found = 'yes'
			} catch (error) {
				if (failureKind(error) !== 'unsure') {
					// The refusal may name a status set since, which the header has to show.
					if (taken.kind === 'outage') {
						await refresh(taken.vehicle)
					}
					throw error
				}
				unsure.add(taken)
				// A read that fails leaves it unknown: the next try reads first.
				found = await landed(taken).catch(() => 'no')
				if (found === 'no') {
					throw error
				}
			}
		}
		if (found === 'moved') {
			// The offer stays, for the toast to say so; the timeline shows the Entry as it stands.
			restored.value++
			throw new UnsettledUndoError('The undo may have landed, or the entry changed meanwhile')
		}
		undone(taken)
	}

	/**
	 * The write behind undo(), and what the store holds of its answer.
	 *
	 * @param {Offer} taken - the offer, never a new Entry's "Saved."
	 * @return {Promise<void>} when the server answered
	 */
	async function takeBack(taken) {
		switch (taken.kind) {
		case 'vehicle':
			upsert(await api.restoreVehicle(taken.deleted))
			return
		case 'import':
			await counted(taken.vehicle, () => api.undoImport(taken.vehicle, taken.created))
			return
		case 'units':
			upsert(await reread(taken.vehicle, () => api.undoUnits(/** @type {Vehicle} */ (byUuid.value.get(taken.vehicle)), taken.change)))
			return
		case 'paper':
			refiled.value = { vehicle: taken.vehicle, list: await api.restoreDocument(taken.vehicle, taken.document) }
			return
		case 'outage':
			await api.restoreOutage(taken.vehicle, taken.outage)
			await refresh(taken.vehicle)
			return
		case 'save': {
			const { entry, before } = taken
			await moving(taken.vehicle, taken.type, () => api.updateEntry(taken.vehicle, taken.type, /** @type {Answered} */ (entry), /** @type {object} */ (before)))
			return
		}
		case 'entry':
			await moving(taken.vehicle, taken.type, () => api.restoreEntry(taken.vehicle, taken.type, taken.entry))
		}
	}

	/**
	 * Whether an undo whose answer was lost landed, read where its row is: `yes`, `no`, or for an
	 * edit's undo `moved`. A read that fails throws: still unknown.
	 *
	 * The undo of an import, a paper or a unit change answers a retry as the undo it repeats, so
	 * the same click is safe: `no`, after a unit change's vehicle is read for its token.
	 *
	 * @param {Offer} taken - the offer
	 * @return {Promise<'yes'|'no'|'moved'>} what the read found
	 */
	async function landed(taken) {
		try {
			switch (taken.kind) {
			case 'vehicle':
				upsert(await api.getVehicle(taken.vehicle))
				return 'yes'
			case 'entry': {
				const { type, entry: { uuid } } = taken
				if (type === 'reminder') {
					return (await api.listReminders(taken.vehicle)).some((one) => one.uuid === uuid) ? 'yes' : 'no'
				}
				await moving(taken.vehicle, type, () => api.readEntry(taken.vehicle, type, uuid))
				return 'yes'
			}
			case 'save': {
				const entry = /** @type {Answered} */ (taken.entry)
				// Only the entry sheet saves with an undo, and a reminder is not an Entry.
				const type = /** @type {import('../services/api.types.js').Entry['type']} */ (taken.type)
				const row = /** @type {Answered|undefined} */ ((await moving(taken.vehicle, type, () => api.readEntry(taken.vehicle, type, entry.uuid)))[type])
				if (row?.updated_at === entry.updated_at) {
					return 'no'
				}
				// Moved on and holding what the undo wrote back: it landed. Otherwise a change came
				// first that the undo would not take back.
				return holds(row, /** @type {Record<string, unknown>} */ (taken.before)) ? 'yes' : 'moved'
			}
			case 'outage':
				if (!(await api.listOutages(taken.vehicle)).some((one) => one.uuid === taken.outage.uuid)) {
					return 'no'
				}
				await refresh(taken.vehicle)
				return 'yes'
			case 'units':
				await refresh(taken.vehicle)
				return 'no'
			default:
				return 'no'
			}
		} catch (error) {
			// A live read: a row still deleted is not found.
			if (error instanceof api.NotFoundError) {
				return 'no'
			}
			throw error
		}
	}

	/**
	 * Drop the offer an undo took, and tell whoever shows what it brought back.
	 *
	 * @param {Offer} taken - the offer the undo took
	 */
	function undone(taken) {
		dropTaken(taken)
		if (taken.kind === 'paper') {
			// No timeline shows a paper.
			useInboxStore().refresh()
			return
		}
		restored.value++
	}

	/**
	 * Drop the offer an undo took. A newer offer, made while the undo was in flight, stays: it is
	 * another write, even of the same kind.
	 *
	 * @param {Offer} taken - the offer the undo took
	 */
	function dropTaken(taken) {
		if (offer.value === taken) {
			offer.value = null
		}
	}

	/**
	 * Add a reminder, and tell whoever lists them. One by the counter holds a value in the vehicle's
	 * unit, so it is measured(). A refusal is not caught, as with `save()`.
	 *
	 * @param {string} uuid - the vehicle it hangs off
	 * @param {Record<string, unknown>} fields - what the sheet writes: all the reminder's fields, or a few over a template's
	 * @param {import('../utils/retried.js').RetriedCreate} creation - the reminder's one uuid across retries
	 * @return {Promise<Reminder>} the reminder as the last write left it
	 */
	async function createReminder(uuid, fields, creation) {
		// An edit keeps the template and replaces every other field.
		const corrected = Object.fromEntries(Object.entries(fields).filter(([name]) => name !== 'template_key'))
		/** What this try's create and edit answered. */
		const answer = /** @type {{created: Reminder|null, edited: Reminder|null}} */ ({ created: null, edited: null })
		try {
			return await creation.send(
				fields,
				async (sent) => (answer.created = await api.createReminder(uuid, sent)),
				// What the fields leave out stays as the row holds it, but only what their mode reads:
				// the server refuses a field of a mode the correction left.
				async (row) => (answer.edited = /** @type {Reminder} */ (await api.updateEntry(uuid, 'reminder', row, { ...rewrite({ ...row, ...corrected }), ...corrected }))),
			)
		} finally {
			// Only a try whose create was answered: an earlier one that landed was told already.
			// Also when the correction is refused: the reminder stands all the same.
			const standing = answer.created !== null && creation.landed.value ? answer.edited ?? answer.created : null
			if (standing !== null) {
				reminded.value++
				if (standing.mode !== 'date') {
					measured(uuid)
				}
			}
		}
	}

	/** Let go of the way back, and of the one to Ready, which is what closing the toast means. */
	function forget() {
		offer.value = null
		mended.value = null
	}

	/**
	 * Say the entry sheet's save went through, and for an edit hold the way back, one offer at a time.
	 * A new Entry offers nothing, so it gives way to an offer still standing: its
	 * word leaves on a clock, and would take that way back with it. Not to the delete or the edit of
	 * a record that closed, or now closes, the reminder a new record closes: the undo offered must be
	 * the latest change to that reminder, and that delete or edit no longer is.
	 *
	 * @param {string} uuid - the vehicle
	 * @param {import('../services/api.types.js').Written} type - which kind was saved
	 * @param {{uuid: string, updated_at: number, closes?: string|null}|null} [entry] - what the write answered with
	 * @param {object|null} [before] - the whole Entry as the edit found it, as its update takes it
	 * @param {boolean} [measured] - false when the write holds no value in one of the vehicle's units
	 */
	function wrote(uuid, type, entry = null, before = null, measured = true) {
		if (measured) {
			wroteMeasured(uuid)
		}
		const standing = offer.value !== null && !(offer.value.kind === 'save' && offer.value.before === null)
		if (before === null && standing && !reclosed(uuid, type === 'maintenance' ? entry?.closes ?? null : null)) {
			return
		}
		if (before !== null) {
			propose({ kind: 'save', vehicle: uuid, type, entry, before })
			return
		}
		// Holds no way back, so it takes none away.
		offer.value = { kind: 'save', vehicle: uuid, type, entry, before }
	}

	/**
	 * Offer *Back to Ready* after a new Maintenance Record, when the vehicle is out of use. Nothing
	 * ends the outage but the click: the record may be of other work, or of part of it.
	 *
	 * @param {string} uuid - the vehicle the work was done on
	 */
	function offerReady(uuid) {
		const outage = byUuid.value.get(uuid)?.status?.outage
		// The same offer again keeps what is known of its lost answers.
		if (outage !== undefined && outage !== mended.value?.outage) {
			mended.value = { vehicle: uuid, outage }
		}
	}

	/**
	 * What offerReady() offered for whose end an answer was lost. It may have landed, and then the
	 * next try is refused by the token it spent.
	 *
	 * @type {WeakSet<object>}
	 */
	const unsureReady = new WeakSet()

	/**
	 * End the outage offered, from now on. A refusal is thrown once the vehicle is read again, so the
	 * page shows what came in between and the next click carries the token as it is now; a vehicle out
	 * of reach by then leaves the fleet. After a lost answer, a vehicle that reads as Ready is one the
	 * click made so.
	 *
	 * @return {Promise<void>} when the vehicle is Ready
	 */
	async function backToReady() {
		const taken = mended.value
		const vehicle = ready.value
		if (taken === null || !vehicle?.status) {
			return
		}
		const open = { uuid: vehicle.status.outage, updated_at: vehicle.status.updated_at }
		const { off, tz } = fromPicker(new Date(), null)
		try {
			await api.endOutage(vehicle.uuid, open, { ended_at_off: off, ended_at_tz: tz })
		} catch (error) {
			if (failureKind(error) === 'unsure') {
				unsureReady.add(taken)
			}
			if (error instanceof api.ForbiddenError || error instanceof api.NotFoundError) {
				await stillReached(vehicle.uuid)
			} else {
				await refresh(vehicle.uuid)
			}
			const held = byUuid.value.get(vehicle.uuid)
			if (!unsureReady.has(taken) || held === undefined || held.status) {
				throw error
			}
		}
		await refresh(vehicle.uuid)
		// The end stands though that read failed, and the old status would say it does not.
		const held = byUuid.value.get(vehicle.uuid)
		if (held?.status?.outage === open.uuid) {
			upsert({ ...held, status: null })
		}
		if (mended.value === taken) {
			mended.value = null
		}
	}

	/**
	 * Say a value in one of the vehicle's units was written. That ends a unit change's undo on the
	 * server (docs/architecture.md#the-unit-change), so the offer goes with it.
	 *
	 * @param {string} uuid - the vehicle written on
	 */
	function wroteMeasured(uuid) {
		if (offer.value?.kind === 'units' && offer.value.vehicle === uuid) {
			offer.value = null
		}
	}

	/**
	 * wroteMeasured() for a write that reads no vehicle back, a reminder by the counter or a
	 * handover. It may have frozen the counter unit (`units_frozen`), so the vehicle is read again
	 * unless it is known frozen.
	 *
	 * @param {string} uuid - the vehicle written on
	 * @return {Promise<void>} when it is read, or needs no read
	 */
	async function measured(uuid) {
		wroteMeasured(uuid)
		if (byUuid.value.get(uuid)?.units_frozen?.odo_unit !== true) {
			await refresh(uuid)
		}
	}

	/**
	 * Whether the delete or the edit offered back is of a record that closed, or now closes, the
	 * reminder a write on this vehicle closes.
	 *
	 * @param {string} uuid - the vehicle written on
	 * @param {string|null} closes - the reminder the write closes
	 * @return {boolean} true when that offer is no longer the latest change to the reminder
	 */
	function reclosed(uuid, closes) {
		const standing = offer.value
		if (closes === null || standing === null || standing.vehicle !== uuid) {
			return false
		}
		if (standing.kind === 'entry') {
			return standing.type === 'maintenance' && standing.entry.closes === closes
		}

		return standing.kind === 'save' && standing.type === 'maintenance' && standing.before !== null
			&& (/** @type {{closes?: string|null}} */ (standing.before).closes === closes || standing.entry?.closes === closes)
	}

	/**
	 * Rewrite one Entry or Reminder under the token it was read with. A refusal is not caught, as
	 * with `save()`.
	 *
	 * @param {string} uuid - the vehicle it hangs off
	 * @param {import('../services/api.types.js').Written} type - which kind it is
	 * @param {{uuid: string, updated_at: number, closes?: string|null}} entry - the Entry as it was read
	 * @param {Record<string, unknown>} fields - the whole Entry, as the sheet holds it
	 * @param {import('../utils/retried.js').RetriedEdit} [edition] - the sheet's edits of this row, which know a try whose answer was lost
	 * @return {Promise<object>} the Entry as the server now holds it
	 */
	async function revise(uuid, type, entry, fields, edition = retriedEdit()) {
		// Landed, a record's edit changes both the reminder it closed and the one it closes now.
		const closes = [entry.closes, /** @type {{closes?: string|null}} */ (fields).closes]
		// There is no read of one reminder alone.
		const back = type === 'reminder'
			? async () => (await api.listReminders(uuid)).find((one) => one.uuid === entry.uuid) ?? null
			: async () => /** @type {any} */ (await api.readEntry(uuid, type, entry.uuid))[type] ?? null
		const write = (/** @type {any} */ row, /** @type {Record<string, unknown>} */ sent) => api.updateEntry(uuid, type, row, sent)

		return moving(uuid, type, () => edition.send(fields, entry, write, back), closes)
	}

	/**
	 * A write to an Entry or a Reminder, and the read of the vehicle after it where the write moves
	 * a counter. An Expense moves none (see createExpense()), and neither does a Reminder.
	 *
	 * @template T
	 * @param {string} uuid - the vehicle
	 * @param {import('../services/api.types.js').Written} type - which kind is written
	 * @param {() => Promise<T>} write - the write to make
	 * @param {(string|null|undefined)[]} [closes] - the reminders a Maintenance Record's write changes, as serviced() takes them
	 * @return {Promise<T>} what the write answered with
	 */
	async function moving(uuid, type, write, closes = []) {
		if (type === 'maintenance') {
			return serviced(uuid, write, closes)
		}

		return type === 'expense' || type === 'reminder' ? write() : counted(uuid, write)
	}

	/**
	 * Record one reading of a vehicle's counter.
	 *
	 * @param {string} uuid - the vehicle the counter belongs to
	 * @param {object} entry - what the sheet holds: the value, and the offset it was read at
	 * @return {Promise<Reading>} the reading as the server judged it
	 */
	async function createReading(uuid, entry) {
		return counted(uuid, () => api.recordReading(uuid, entry))
	}

	/**
	 * Record one trip. It writes a Reading of its own — the counter it ended on, or the distance
	 * counted onto the chain (docs/architecture.md#odometer-rules).
	 *
	 * @param {string} uuid - the vehicle that drove it
	 * @param {object} trip - what the sheet holds (src/services/api.js)
	 * @return {Promise<import('../services/api.types.js').Trip>} the trip as the server wrote it
	 */
	async function createTrip(uuid, trip) {
		return counted(uuid, () => api.recordTrip(uuid, trip))
	}

	/**
	 * Record one fill-up. Its counters are Readings too (docs/architecture.md#odometer-rules).
	 *
	 * @param {string} uuid - the vehicle that took it
	 * @param {object} entry - what the sheet holds (src/services/api.js)
	 * @return {Promise<object>} the fill-up as the server wrote it
	 */
	async function createEnergy(uuid, entry) {
		return counted(uuid, () => api.recordEnergy(uuid, entry))
	}

	/**
	 * Record one Maintenance Record. Its counters are Readings too, as a fill-up's are.
	 *
	 * @param {string} uuid - the vehicle the work was done on
	 * @param {object} entry - what the sheet holds (src/services/api.js)
	 * @return {Promise<object>} the record as the server wrote it
	 */
	async function createMaintenance(uuid, entry) {
		const { closes } = /** @type {{closes?: string|null}} */ (entry)

		return serviced(uuid, () => api.recordMaintenance(uuid, entry), [closes])
	}

	/**
	 * A write to a Maintenance Record: counted() for its counters, and a word to whoever lists
	 * reminders, since the reminder it closes moves with it. A write whose answer is lost may have
	 * landed, so it lets go of the way back wrote() would drop; the cost is one undo.
	 *
	 * @template T
	 * @param {string} uuid - the vehicle the work was done on
	 * @param {() => Promise<T>} write - the write to make
	 * @param {(string|null|undefined)[]} [closes] - the reminders the write changes: the one the record closes, and for an edit the one it closed
	 * @return {Promise<T>} what the write answered with
	 */
	async function serviced(uuid, write, closes = []) {
		let written
		try {
			written = await counted(uuid, write)
		} catch (error) {
			if (failureKind(error) === 'unsure' && closes.some((one) => reclosed(uuid, one ?? null))) {
				offer.value = null
			}
			throw error
		}
		reminded.value++

		return written
	}

	/**
	 * Record one Expense. It knows no counter and leaves the vehicle's row as it was, so there is
	 * nothing to read back.
	 *
	 * @param {string} uuid - the vehicle the money was spent on
	 * @param {object} entry - what the sheet holds (src/services/api.js)
	 * @return {Promise<object>} the expense as the server wrote it
	 */
	async function createExpense(uuid, entry) {
		return api.recordExpense(uuid, entry)
	}

	/**
	 * One write that moves a vehicle's counter, then a re-read of the vehicle: `odo_value` is the
	 * server's cache over the whole chain, and counting it here would duplicate the odometer rules
	 * (docs/architecture.md#odometer-rules).
	 *
	 * A failed re-read is swallowed: the write has landed, and a retry would write it twice, which
	 * nothing refuses. A stale counter until the next load is the cheaper wrong. A refused write is
	 * thrown, since the sheet must say so (docs/ui.md#the-entry-sheet-in-detail).
	 *
	 * @template T
	 * @param {string} uuid - the vehicle the counter belongs to
	 * @param {() => Promise<T>} write - the write to make
	 * @return {Promise<T>} what the write answered with
	 */
	async function counted(uuid, write) {
		const written = await write()
		await refresh(uuid)

		return written
	}

	/**
	 * A write checked against the vehicle's token as the store holds it. Refused because the
	 * vehicle moved on, it reads the vehicle again before it throws, so the next try carries the
	 * token as it is now; without the read every retry would be refused the same way until a
	 * reload.
	 *
	 * @template T
	 * @param {string} uuid - the vehicle whose token the write carries
	 * @param {() => Promise<T>} write - the write to make
	 * @return {Promise<T>} what the write answered with
	 */
	async function reread(uuid, write) {
		try {
			return await write()
		} catch (error) {
			if (error instanceof api.ConflictError) {
				await refresh(uuid)
			}
			throw error
		}
	}

	let reads = 0
	/**
	 * The latest read of each vehicle that was answered.
	 *
	 * @type {Map<string, number>}
	 */
	const answered = new Map()

	/**
	 * Read one vehicle again after a write moved what it carries: its counter, or who has it. A
	 * failed read leaves it stale until the next load: the write has landed, and a retry would
	 * write it twice.
	 *
	 * @param {string} uuid - the vehicle
	 * @return {Promise<Vehicle|null>} the vehicle as read, or null when the read failed
	 */
	async function refresh(uuid) {
		const read = ++reads
		try {
			const vehicle = await api.getVehicle(uuid)
			// Two reads may answer in the other order, and the later one asked knows more.
			if (read > (answered.get(uuid) ?? 0)) {
				answered.set(uuid, read)
				upsert(vehicle)
			}
		} catch {
			// See counted(): the write stands, only this view of it is behind.
			return null
		}

		return byUuid.value.get(uuid) ?? null
	}

	return { backToReady, byUuid, changeUnits, create, createEnergy, createExpense, createMaintenance, createReading, createReminder, createTrip, deleteEntry, deleteOutage, detach, forget, leave, list, load, measured, offer, offerReady, ready, refiled, refresh, reminded, remove, restored, revise, runImport, save, undo, upsert, visible, wrote }
})
