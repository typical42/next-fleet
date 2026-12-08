/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getCurrentUser } from '@nextcloud/auth'

import { formatSpan, formatWhen } from './dates.js'
import { formatCount } from './numbers.js'
import { t } from './l10n.js'

/**
 * Who has the car, as the overview row and the vehicle header say it
 * (docs/ui.md#the-bookings-section), or null while it is not out. Past its end it is overdue:
 * nobody has given it back.
 *
 * @param {import('../services/api.types.js').Vehicle} vehicle - as listed, with `out_with`
 * @return {{words: string, overdue: boolean}|null} the line, and whether it is a warning
 */
export function holderWords(vehicle) {
	const out = vehicle.out_with
	if (!out) {
		return null
	}
	const when = formatWhen(out.ends_at, out.ends_at_off)
	const name = out.user_name
	const overdue = out.ends_at * 1000 <= Date.now()
	const yours = out.user_id === getCurrentUser()?.uid
	let words
	if (overdue) {
		words = yours
			? t('nextfleet', 'With you, overdue since {when}', { when })
			: t('nextfleet', 'With {name}, overdue since {when}', { name, when })
	} else {
		words = yours
			? t('nextfleet', 'With you until {when}', { when })
			: t('nextfleet', 'With {name} until {when}', { name, when })
	}

	return { words, overdue }
}

/**
 * The reader's own next booking of the car within a week, or null.
 *
 * @param {import('../services/api.types.js').Vehicle} vehicle - as listed, with `my_next_booking`
 * @return {string|null} the line
 */
export function nextBookingWords(vehicle) {
	const next = vehicle.my_next_booking
	if (!next) {
		return null
	}
	const span = formatSpan(next.starts_at, next.starts_at_off, next.ends_at, next.ends_at_off)

	if (next.approval === 'asked') {
		return t('nextfleet', 'Your booking, asked back: {span}', { span })
	}

	return waiting(next)
		? t('nextfleet', 'Your booking, waiting for approval: {span}', { span })
		: t('nextfleet', 'Your booking: {span}', { span })
}

/** The span's rules, worded once for the sheets' own check and for the server's answer. */
const AFTER_START = () => t('nextfleet', 'The end of a booking comes after its start.')
const STILL_TO_COME = () => t('nextfleet', 'A booking ends in the future. A drive that is over is logged as a trip.')
const LONGEST = () => t('nextfleet', 'A booking lasts 90 days at most.')
const AHEAD = () => t('nextfleet', 'A booking ends no more than a year from now.')

const DAY = 86400 * 1000

/**
 * A cancel keeps the approval it stood at, so the state is read with it. The vehicle's
 * `my_next_booking` carries no state: it is booked by what it is.
 *
 * @param {{state?: string, approval?: string|null}} booking - as listed, or as a 409 names it
 * @return {boolean} it waits for an answer (docs/api.md#booking-approval), holding its span meanwhile
 */
export function waiting(booking) {
	return (booking.state ?? 'booked') === 'booked' && (booking.approval === 'requested' || booking.approval === 'asked')
}

/**
 * The counter the car last came back at, which the handover sheet prefills: the newest return's
 * whose trip is not logged yet, which no Reading holds - a logged trip is the record.
 *
 * @param {import('../services/api.types.js').Booking[]} bookings - as listed
 * @return {number|null} the counter, or null
 */
export function cameBackAt(bookings) {
	/** @type {{at: number, odo: number}|null} */
	let newest = null
	for (const one of bookings) {
		if (one.state === 'returned' && one.trip_uuid === null && one.in_odo !== null && one.in_at !== null
			&& (newest === null || one.in_at > newest.at)) {
			newest = { at: one.in_at, odo: one.in_odo }
		}
	}

	return newest?.odo ?? null
}

/**
 * What is wrong with a span before it is sent, as BookingService::apply() would refuse it.
 *
 * @param {Date} start - when it starts
 * @param {Date} end - when it ends
 * @param {{starts_at: number, ends_at: number}|null} [was] - the booking an edit started from
 * @return {string|null} why it cannot be booked, or null
 */
export function spanFault(start, end, was = null) {
	// An end gone by first: taking the car now, the start is the sheet's, not the reader's.
	if (end.getTime() <= Date.now()) {
		return STILL_TO_COME()
	}

	if (end.getTime() <= start.getTime()) {
		return AFTER_START()
	}
	// A span kept as it was is not measured against bounds it predates, as on the server.
	if (was !== null && start.getTime() === was.starts_at * 1000 && end.getTime() === was.ends_at * 1000) {
		return null
	}
	// BookingService::LONGEST and ::AHEAD.
	if (end.getTime() - start.getTime() > 90 * DAY) {
		return LONGEST()
	}

	// A start gone by is left to the server: it lets a booking keep the start it was made with.
	return end.getTime() > Date.now() + 365 * DAY ? AHEAD() : null
}

/**
 * A handover's note or an answer's comment as the server stores it (Field::read()), to tell
 * whether a write whose answer was lost stands. PHP's trim() strips only ASCII whitespace and NUL,
 * where String.prototype.trim() strips every Unicode space.
 *
 * @param {string|null|undefined} text - as sent
 * @return {string|null} as stored, null for none
 */
export function storedText(text) {
	const kept = (text ?? '').replace(/^[ \t\n\r\0\v]+|[ \t\n\r\0\v]+$/g, '')

	return kept === '' ? null : kept
}

/**
 * A booking refusal in the reader's words. BookingService answers in English that names columns,
 * so the refusals a person can run into are matched by those words; the caller shows the rest.
 *
 * @param {string} message - the server's words
 * @return {string|null} a sentence, or null for a refusal this bundle does not know
 */
export function refusalWords(message) {
	/** @type {Record<string, () => string>} */
	const words = {
		'ends_at is after starts_at': AFTER_START,
		'ends_at is still to come': STILL_TO_COME,
		'a booking spans 90 days at most': LONGEST,
		'ends_at is a year ahead at most': AHEAD,
		'starts_at is in the past': () => t('nextfleet', 'A booking does not start in the past.'),
		'the vehicle is not in service, so it takes no booking': () => t('nextfleet', 'The vehicle is not in service, so it takes no booking.'),
		'the booking is over, so the car is no longer taken under it': () => t('nextfleet', 'The booking is over, so the car is no longer taken under it.'),
		'only a booking not yet taken changes, is cancelled or is checked out': () => t('nextfleet', 'This booking was taken, returned or cancelled meanwhile.'),
		'only a booking whose car is out is checked in': () => t('nextfleet', 'The car is not out under this booking, so it is not given back under it.'),
		'the booking is over, so it is answered no more': () => t('nextfleet', 'The booking is over, so it is answered no more.'),
		'only a booking waiting for an answer is answered': () => t('nextfleet', 'This booking was answered or changed meanwhile.'),
		'the booking waits for an answer, so the car is not taken under it yet': () => t('nextfleet', 'The booking is not approved yet, so the car is not taken under it.'),
		'comment is longer than 10000 characters': () => t('nextfleet', 'The comment is longer than {max} characters.', { max: formatCount(10000) }),
		'notes is longer than 10000 characters': () => t('nextfleet', 'The note is longer than {max} characters.', { max: formatCount(10000) }),
		'level is 100 at most': () => t('nextfleet', 'The tank or battery is a percentage, 0 to 100.'),
		'purpose is longer than 255 characters': () => t('nextfleet', 'The purpose is longer than 255 characters.'),
		'user_id names nobody who may book this vehicle': () => t('nextfleet', 'This person may no longer book this vehicle.'),
		'the booker may no longer book this vehicle': () => t('nextfleet', 'The booker may no longer book this vehicle, so the request cannot be approved.'),
		'the booker may no longer book this vehicle, so the booking is only cancelled': () => t('nextfleet', 'The booker may no longer book this vehicle, so the booking can only be cancelled.'),
	}

	return words[message]?.() ?? null
}
