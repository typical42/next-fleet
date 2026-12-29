/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { OutageConflictError, RefusedError } from '../services/api.js'
import { formatDay, fromPicker, fullMoment, isoInstant, toPicker } from './dates.js'
import { t } from './l10n.js'
import { dayWords } from './reminders.js'

/**
 * A status by its name on screen. Ready is no outage, so the server never sends it.
 *
 * @type {Record<string, () => string>}
 */
export const STATUS_WORDS = {
	// TRANSLATORS: the status of a vehicle that can be used, beside "In the workshop" and "Defective".
	ready: () => t('nextfleet', 'Ready'),
	workshop: () => t('nextfleet', 'In the workshop'),
	defective: () => t('nextfleet', 'Defective'),
}

/**
 * Whether the vehicle can be used now, as the overview row and the vehicle header say it. The
 * colour repeats the words, never replaces them.
 *
 * @param {import('../services/api.types.js').Vehicle} vehicle - as listed, with `status`
 * @return {{words: string, tone: 'ready'|'amber'|'red'}|null} the line and its colour, or null for a
 *   vehicle disposed of, which has no status
 */
export function statusWords(vehicle) {
	if (vehicle.lifecycle === 'disposed') {
		return null
	}
	const status = vehicle.status ?? null
	if (status === null) {
		return { words: STATUS_WORDS.ready(), tone: 'ready' }
	}
	if (status.value === 'defective') {
		return { words: STATUS_WORDS.defective(), tone: 'red' }
	}
	if (status.expected_back === null) {
		return { words: STATUS_WORDS.workshop(), tone: 'amber' }
	}
	const day = dayWords(status.expected_back)

	return overdue(status.expected_back)
		? { words: t('nextfleet', 'In the workshop, overdue: expected back on {day}', { day }), tone: 'red' }
		: { words: t('nextfleet', 'In the workshop, expected back on {day}', { day }), tone: 'amber' }
}

/**
 * @param {string} day - the day a vehicle is expected back, `YYYY-MM-DD`
 * @return {boolean} it is over by the reader's day
 */
function overdue(day) {
	return day < formatDay(new Date())
}

/**
 * Whether a booking may find the vehicle out of use (docs/architecture.md#data-model). An overdue
 * day says nothing any more, so it counts as none. The start is on the day of its own offset.
 *
 * @param {import('../services/api.types.js').VehicleStatus|null|undefined} status - the vehicle's
 * @param {{at: number, off: number}|null} start - when the booking starts, or null while it states none
 * @return {boolean} the vehicle is not expected back before that day
 */
export function affects(status, start) {
	if (!status) {
		return false
	}
	if (status.expected_back === null || overdue(status.expected_back)) {
		return true
	}

	return start !== null && isoInstant(start.at, start.off).slice(0, 10) <= status.expected_back
}

/**
 * An outage as a refusal names the one in the way.
 *
 * @param {import('../services/api.types.js').Outage} outage - as the refusal carried it
 * @return {string} its status, and from when to when
 */
export function outageWords(outage) {
	const status = STATUS_WORDS[outage.status]()
	const from = fullMoment(outage.started_at, outage.started_at_off)

	return outage.ended_at === null
		? t('nextfleet', '{status} since {when}', { status, when: from })
		: t('nextfleet', '{status}, {from} – {to}', { status, from, to: fullMoment(outage.ended_at, outage.ended_at_off ?? 0) })
}

/**
 * The refusals a person can run into (OutageService), by their reason word.
 *
 * @type {Record<string, () => string>}
 */
const REFUSALS = {
	disposed: () => t('nextfleet', 'This vehicle is disposed of, so it takes no status.'),
	in_future: () => t('nextfleet', 'This time is still to come. A status starts and ends now or in the past.'),
	ends_before_start: () => t('nextfleet', 'The vehicle cannot be ready again before the status began.'),
}

/**
 * @param {unknown} error - what a write of an outage was refused with
 * @return {string|null} the words, or null for a failure any write can meet
 */
export function outageRefusal(error) {
	if (error instanceof OutageConflictError) {
		return t('nextfleet', 'The vehicle already has a status for this time: {outage}', { outage: outageWords(error.outage) })
	}

	return error instanceof RefusedError ? REFUSALS[error.reason ?? '']?.() ?? null : null
}

/**
 * @param {Date} picked - what a picker holds
 * @param {{at: number, off: number}} moment - a stored one
 * @return {boolean} a picker shows both alike
 */
function sameMinute(picked, moment) {
	return Math.floor(picked.getTime() / 60_000) === Math.floor(toPicker(moment.at, moment.off).getTime() / 60_000)
}

/**
 * One end of an outage as its picker states it. The one stored was the server's now, which the
 * reader's clock may run behind, so only a moved one is refused as still to come.
 *
 * @param {Date|null|undefined} picked - what the picker holds
 * @param {{at: number, off: number, tz: string|null}|null} held - the stored moment the picker was opened on, or null for a new one
 * @param {{at: number}|null} [began] - the start it may not come before, where the sheet knows one
 * @return {{at: number, off: number, tz: string|null}} the moment, its offset and its zone
 * @throws {Error} in the person's words, when there is none or it is in the future
 */
export function statedMoment(picked, held, began = null) {
	if (!(picked instanceof Date) || Number.isNaN(picked.getTime())) {
		throw new Error(t('nextfleet', 'A status needs the time it began or ended.'))
	}
	// The picker holds no seconds: a pick at the minute shown is the moment shown.
	if (held !== null && sameMinute(picked, held)) {
		return { ...held }
	}
	const stated = fromPicker(picked, held)
	// As instants: the start may have been stated by another clock than the picker's.
	if (began !== null && stated.at < began.at && Math.floor(stated.at / 60) === Math.floor(began.at / 60)) {
		return { ...stated, at: began.at }
	}
	if (stated.at !== held?.at && stated.at * 1000 > Date.now()) {
		throw new Error(REFUSALS.in_future())
	}

	return stated
}
