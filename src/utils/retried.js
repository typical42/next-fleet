/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { computed, ref } from 'vue'

import { ConflictError, NotFoundError, UnitsChangedError } from '../services/api.js'
import { failureKind } from './failures.js'
import { storedText } from './pool.js'
import { newUuid } from './uuid.js'

/**
 * @typedef {object} RetriedCreate
 * @property {string} uuid - the uuid the row gets; a new one once the row a lost try wrote was deleted
 * @property {import('vue').ComputedRef<boolean>} unsure - whether an answer was lost since the last one came
 * @property {import('vue').Ref<boolean>} landed - whether a create was answered, so the row exists
 * @property {import('vue').Ref<boolean>} behind - whether the row stands without what the last try sent, because that try was refused
 * @property {(fields: Record<string, unknown>, create: (fields: Record<string, unknown>) => Promise<any>, edit: (row: any, fields: Record<string, unknown>) => Promise<any>) => Promise<any>} send - the write
 */

/**
 * One row a sheet creates, sent as often as the person tries. A retry answers the row a lost try
 * wrote and writes nothing (docs/api.md#retried-creates), so what was corrected in between would
 * be lost. The create remembers what each try whose answer was lost sent, and follows an answer
 * with an edit unless every one of them sent what this try sends, and no 412 on an edit since
 * showed the row holds another write.
 *
 * @return {RetriedCreate} the create
 */
export function retriedCreate() {
	let uuid = newUuid()
	/** What each try whose answer was lost sent: any of them may be what the row holds. */
	const lost = ref(/** @type {string[]} */ ([]))
	/** What the row held at the last answer, or null before one. */
	let answered = /** @type {string|null} */ (null)
	/** Whether a create was answered: the row exists, whether the edit after it went through or not. */
	const landed = ref(false)
	/**
	 * Whether the row stands and the last try was refused, so the person is told it is saved already,
	 * without their last changes (docs/ui.md#the-entry-sheet-in-detail). Not after a lost answer to
	 * the edit: that edit may have gone through.
	 */
	const behind = ref(false)
	/**
	 * Whether a 412 on an edit showed the row was written since its answer, so it holds no try's
	 * values and the next try edits whatever it sends. Not `lost`: no answer was lost, and the kind
	 * lock that `unsure` sets would be wrong.
	 */
	let overwritten = false

	/**
	 * @template R
	 * @param {Record<string, unknown>} fields - the create, without its uuid
	 * @param {(fields: Record<string, unknown>) => Promise<R>} create - sends the create, uuid included
	 * @param {(row: R, fields: Record<string, unknown>) => Promise<R>} edit - writes the fields over the row as answered
	 * @return {Promise<R>} the row as the last write left it
	 */
	async function send(fields, create, edit) {
		const sent = canonical(fields)
		let answeredNow = false
		try {
			let row = await create({ ...fields, client_uuid: uuid })
			answeredNow = true
			if (/** @type {any} */ (row)?.deleted_at != null) {
				throw new NotFoundError('The row was deleted since it was created')
			}
			landed.value = true
			// After a lost try that wrote nothing, this create inserted afresh, and the edit writes
			// the values the row holds already: one write more, nothing lost. A trip's edit that
			// changes nothing writes nothing (TripService::update()), so it adds no revision.
			if (overwritten || [...lost.value, answered ?? sent].some((one) => one !== sent)) {
				row = await edit(row, fields)
			}
			answered = sent
			lost.value = []
			behind.value = false
			overwritten = false

			return row
		} catch (error) {
			if (failureKind(error) === 'unsure') {
				lost.value = [...lost.value, sent]
				// The edit may have gone through, so nothing is claimed. A lost create, by contrast,
				// was a retry of a row that landed or of none, and wrote nothing over it.
				if (answeredNow) {
					behind.value = false
				}
			} else if (error instanceof NotFoundError) {
				// Without an answer, the create's route found no vehicle, and the row went with it.
				behind.value = false
				if (answeredNow) {
					// The row was deleted, before the retry or before the edit after it. A retry does
					// not undo a delete, nor would an edit, so the person decides whether to send it
					// again, as a new row.
					uuid = newUuid()
					lost.value = []
					answered = null
					landed.value = false
					overwritten = false
				}
			} else {
				behind.value = landed.value
				// A refused create wrote nothing, so only the edit's refusal says the row moved on.
				if (answeredNow && (error instanceof ConflictError || error instanceof UnitsChangedError)) {
					overwritten = true
				}
			}
			throw error
		}
	}

	// Only an answer clears it: a refusal of this try says nothing about the lost one.
	const unsure = computed(() => lost.value.length > 0)

	return {
		get uuid() {
			return uuid
		},
		unsure,
		landed,
		behind,
		send,
	}
}

/**
 * @typedef {object} RetriedEdit
 * @property {(fields: Record<string, unknown>, row: any, write: (row: any, fields: Record<string, unknown>) => Promise<any>, reread: () => Promise<any>, left?: (error: unknown) => boolean) => Promise<any>} send - the write, as send() below
 */

/**
 * One row a sheet edits under the token it read it with. A try whose answer was lost may have
 * landed and moved the token, so its retry is refused as if somebody else wrote. After such a
 * refusal the row is read back: if it holds what this try sends, the lost try landed and that is
 * the answer. If it holds what a lost try sent, this try is a correction after a lost answer and
 * goes out under the token read, as retriedCreate() keeps one. Anything else is somebody else's
 * write, and the refusal stands (docs/ui.md#the-entry-sheet-in-detail).
 *
 * A row that names who wrote it says more than its values: a handover is the reader's own when
 * `out_by` or `in_by` names them, whatever a unit change made of its counter since.
 *
 * @param {(row: any, fields: Record<string, unknown>) => boolean} [mine] - whether the row read back holds the try that sent the fields
 * @return {RetriedEdit} the edit
 */
export function retriedEdit(mine = holds) {
	/** What each try whose answer was lost sent, since the last answer. */
	let lost = /** @type {Record<string, unknown>[]} */ ([])

	/**
	 * @template R
	 * @param {Record<string, unknown>} fields - what this try writes
	 * @param {R} row - the row as last read, whose token the write carries
	 * @param {(row: R, fields: Record<string, unknown>) => Promise<R>} write - writes the fields over the row
	 * @param {() => Promise<R|null>} reread - the row as stored now, null when it is gone
	 * @param {(error: unknown) => boolean} [left] - a refusal by the state a landed try leaves, which the row's state is checked for before its token
	 * @return {Promise<R>} the row as the write left it
	 */
	async function send(fields, row, write, reread, left = () => false) {
		try {
			const written = await write(row, fields)
			lost = []

			return written
		} catch (error) {
			if (failureKind(error) === 'unsure') {
				lost = [...lost, fields]
			}
			if (!(error instanceof ConflictError || left(error)) || lost.length === 0) {
				throw error
			}
			const read = await reread().catch(() => null)
			if (read === null) {
				throw error
			}
			if (mine(read, fields)) {
				lost = []
				return read
			}
			if (!lost.some((one) => mine(read, one))) {
				// The row holds another write, so no lost try stands as sent: none of them explains a
				// later 412 either.
				lost = []
				throw error
			}
			lost = []

			return send(fields, read, write, reread, left)
		}
	}

	return { send }
}

/**
 * retriedEdit() for each row of a list: what a lost try sent to one row says nothing about another.
 *
 * @return {(uuid: string) => RetriedEdit} the edits of the row with that uuid
 */
export function retriedEdits() {
	/** @type {Map<string, RetriedEdit>} */
	const rows = new Map()

	return (uuid) => {
		let edition = rows.get(uuid)
		if (edition === undefined) {
			edition = retriedEdit()
			rows.set(uuid, edition)
		}

		return edition
	}
}

/**
 * Whether a row as read back holds every field a write sent, each as the server stores it: text
 * trimmed, empty as null, an empty list as none, and a zone perhaps as none. `units` names the units the numbers count in, which the server checks
 * before the token, so a plain 412 says they were the vehicle's.
 *
 * @param {any} row - the row as read
 * @param {Record<string, unknown>} fields - the write
 * @return {boolean} whether the row holds them
 */
export function holds(row, fields) {
	return Object.entries(fields).every(([name, sent]) => {
		if (name === 'units' || sent === undefined) {
			return true
		}
		const stored = row?.[name] ?? null
		// A moment's zone is stored as none where the server does not know it or it gives another
		// offset (Field::momentZone()).
		if (name.endsWith('_tz') && stored === null) {
			return true
		}
		// A list sent empty is stored as none (VehicleService::read(), `energy_types`).
		if (Array.isArray(sent) && sent.length === 0 && stored === null) {
			return true
		}
		if (typeof sent === 'string') {
			return (stored === null || typeof stored === 'string') && storedText(stored) === storedText(sent)
		}

		return canonical(stored) === canonical(sent)
	})
}

/**
 * The fields as one string, the same for the same values in any key order.
 *
 * @param {unknown} value - the fields, or one of them
 * @return {string} its JSON with every object's keys sorted
 */
function canonical(value) {
	return JSON.stringify(value, (key, one) => (one !== null && typeof one === 'object' && !Array.isArray(one)
		? Object.fromEntries(Object.keys(one).sort().map((name) => [name, one[name]]))
		: one))
}
