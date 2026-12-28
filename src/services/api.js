/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getRequestToken } from '@nextcloud/auth'
import { generateOcsUrl, generateUrl, imagePath } from '@nextcloud/router'

import { failureKind } from '../utils/failures.js'
import { t } from '../utils/l10n.js'
import { newUuid } from '../utils/uuid.js'

// The shapes are in api.types.js; callers import them from there.
/** @typedef {import('./api.types.js').Booking} Booking */
/** @typedef {import('./api.types.js').BookingHeld} BookingHeld */
/** @typedef {import('./api.types.js').BookingRecipient} BookingRecipient */
/** @typedef {import('./api.types.js').Budget} Budget */
/** @typedef {import('./api.types.js').CostCentre} CostCentre */
/** @typedef {import('./api.types.js').Days} Days */
/** @typedef {import('./api.types.js').Document} Document */
/** @typedef {import('./api.types.js').EnergyPrefill} EnergyPrefill */
/** @typedef {import('./api.types.js').Entry} Entry */
/** @typedef {import('./api.types.js').Gap} Gap */
/** @typedef {import('./api.types.js').Grant} Grant */
/** @typedef {import('./api.types.js').Handover} Handover */
/** @typedef {import('./api.types.js').Held} Held */
/** @typedef {import('./api.types.js').ImportAsked} ImportAsked */
/** @typedef {import('./api.types.js').ImportPreview} ImportPreview */
/** @typedef {import('./api.types.js').ImportResult} ImportResult */
/** @typedef {import('./api.types.js').Inbox} Inbox */
/** @typedef {import('./api.types.js').Kpis} Kpis */
/** @typedef {import('./api.types.js').MaintenancePrefill} MaintenancePrefill */
/** @typedef {import('./api.types.js').Outage} Outage */
/** @typedef {import('./api.types.js').Partner} Partner */
/** @typedef {import('./api.types.js').PartnerTrips} PartnerTrips */
/** @typedef {import('./api.types.js').Reading} Reading */
/** @typedef {import('./api.types.js').Recipient} Recipient */
/** @typedef {import('./api.types.js').Reminder} Reminder */
/** @typedef {import('./api.types.js').ReminderTemplate} ReminderTemplate */
/** @typedef {import('./api.types.js').Retried} Retried */
/** @typedef {import('./api.types.js').Settings} Settings */
/** @typedef {import('./api.types.js').Statistics} Statistics */
/** @typedef {import('./api.types.js').TimelinePage} TimelinePage */
/** @typedef {import('./api.types.js').Trip} Trip */
/** @typedef {import('./api.types.js').TripPrefill} TripPrefill */
/** @typedef {import('./api.types.js').UnitChange} UnitChange */
/** @typedef {import('./api.types.js').UnitPreview} UnitPreview */
/** @typedef {import('./api.types.js').UnitsAsked} UnitsAsked */
/** @typedef {import('./api.types.js').Vehicle} Vehicle */
/** @typedef {import('./api.types.js').Waiting} Waiting */
/** @typedef {import('./api.types.js').Written} Written */

/**
 * The row moved on since it was read (docs/architecture.md#concurrency). Its own class because the
 * sheet answers it differently: the values are fine, the version is not.
 */
export class ConflictError extends Error {}

/**
 * The vehicle's units changed since the sheet read it, so every number on it may mean something
 * else (docs/api.md#units-the-sheet-showed). Not a ConflictError: here the values are in doubt,
 * and the same values sent again would be wrong.
 */
export class UnitsChangedError extends Error {}

/**
 * Something the request named is not there for this user. Its own class because the server's
 * message is English and names only the kind of record, and attaching a document means something
 * else by it (src/components/VehicleDocuments.vue).
 */
export class NotFoundError extends Error {}

/**
 * The server says this is not the person's to do: a role or a grant changed since the screen read
 * the vehicle, or the screen offered what the role never held.
 */
export class ForbiddenError extends Error {}

/**
 * The session ended (401), or the request token it was sent with went stale: Nextcloud answers
 * its own failed CSRF check with a 412 that claims no conflict. Only a reload helps; a retry would
 * be refused the same way.
 */
export class SessionError extends Error {}

/**
 * Nextcloud's rate limit (docs/api.md#rate-limits): the request was not taken, and the same one
 * goes through a moment later.
 */
export class TooManyError extends Error {}

/**
 * Another live booking holds part of the span, or the booking a trip is logged from is not back or
 * was logged already. It carries that booking, so the sheet says whose it is and when without a
 * second read.
 */
export class BookingConflictError extends Error {

	/**
	 * @param {string} message - the server's words
	 * @param {BookingHeld} booking - the booking in the way
	 */
	constructor(message, booking) {
		super(message)
		this.booking = booking
	}

}

/**
 * Another outage of the vehicle is open, or covers part of the time. It carries that outage, as
 * BookingConflictError does its booking.
 */
export class OutageConflictError extends Error {

	/**
	 * @param {string} message - the server's words
	 * @param {Outage} outage - the outage in the way
	 */
	constructor(message, outage) {
		super(message)
		this.outage = outage
	}

}

/**
 * What a request stood on moved since it was read: an import's file since its preview, or the
 * entries an undo names since their import. Unlike ConflictError there is no token to read anew;
 * the screen previews again, or lets the undo go.
 */
export class ChangedError extends Error {}

/**
 * Somebody's client is writing the file right now; a moment later it serves
 * (DocumentController::download()).
 */
export class LockedError extends Error {}

/**
 * No answer came over the network: no signal, no network at all, or a connection that dropped
 * after the request went out, which may have landed (failureKind(), src/utils/failures.js). Its
 * message is already the person's words, since every screen shows it as a refusal's.
 */
export class OfflineError extends Error {}

/**
 * The server failed, or something between answered in its place. Either can come after the write
 * landed, so neither proves the write was refused (docs/api.md#retried-creates).
 */
export class UnansweredError extends Error {}

/**
 * A request the server refused for a reason it names (`currency_in_use`, `end_below_start`,
 * `ends_in_future`, `not_in_question`, `no_energy`), which the screen puts into words; the message is the
 * server's, English, for a log. Any other refusal too, with the empty reason: a field the screen
 * should have caught, which only the message names.
 */
export class RefusedError extends Error {

	/**
	 * @param {string} message - the server's words
	 * @param {string} reason - the reason word
	 * @param {'entry'|'edit'|'vehicle'|null} [ended] - with `not_undoable`, what came after the unit change
	 */
	constructor(message, reason, ended = null) {
		super(message)
		this.reason = reason
		this.ended = ended
	}

}

/**
 * A file an import will not read at all (docs/security.md). It carries the server's reason word
 * and the row reading stopped at, which the screen puts into words (src/utils/imports.js).
 */
export class ImportRefusedError extends Error {

	/**
	 * @param {string} message - the server's words, English, for a log
	 * @param {string} reason - `too_large`, `binary`, `encoding`, …
	 * @param {number|null} row - where reading stopped, null when no row is to blame
	 */
	constructor(message, reason, row) {
		super(message)
		this.reason = reason
		this.row = row
	}

}

/**
 * Every vehicle the session may see - their own and the ones granted to them
 * (docs/adr/0001-own-access-table.md).
 *
 * @return {Promise<Vehicle[]>} the fleet, as the server ordered it
 */
export async function listVehicles() {
	return request('GET', '/api/vehicles')
}

/**
 * One vehicle as the server now holds it.
 *
 * @param {string} uuid - the vehicle's identity
 * @return {Promise<Vehicle>} the vehicle, with its current token
 */
export async function getVehicle(uuid) {
	return request('GET', `/api/vehicles/${uuid}`)
}

/**
 * Add a vehicle. What the sheet leaves out the server decides, so the answer is what the client
 * keeps rather than what it sent.
 *
 * @param {Partial<Vehicle> & Retried} fields - the four the create sheet asks for (docs/ui.md#details-that-decide-whether-it-feels-easy)
 * @return {Promise<Vehicle>} the vehicle as the server made it, identity and token included
 */
export async function createVehicle(fields) {
	return request('POST', '/api/vehicles', fields)
}

/**
 * Write a vehicle back, checked against the `updated_at` it was read with.
 *
 * @param {Vehicle} vehicle - the vehicle as the sheet has it, `uuid` and `updated_at` included
 * @return {Promise<Vehicle>} the vehicle as the server now holds it, with its next token
 * @throws {ConflictError} when another writer got there first
 */
export async function updateVehicle(vehicle) {
	return request('PUT', `/api/vehicles/${vehicle.uuid}`, vehicle)
}

/**
 * Delete a vehicle. Soft, so it is undone rather than confirmed
 * (docs/ui.md#the-entry-sheet-in-detail); the answer's token is the only one `restoreVehicle`
 * accepts.
 *
 * @param {Vehicle} vehicle - the vehicle as it was read, `uuid` and `updated_at` included
 * @return {Promise<Vehicle>} the vehicle as the delete left it
 * @throws {ConflictError} when it moved on since it was read
 */
export async function deleteVehicle(vehicle) {
	// No body on a DELETE, so the token travels in the query (docs/architecture.md#concurrency).
	return request('DELETE', `/api/vehicles/${vehicle.uuid}?updated_at=${vehicle.updated_at}`)
}

/**
 * Undo a delete, checked against the token the delete answered with. The answer carries the token
 * the next edit needs.
 *
 * @param {Vehicle} vehicle - the vehicle as the delete answered with it
 * @return {Promise<Vehicle>} the vehicle, back in the fleet, under its new token
 * @throws {ConflictError} when it moved on since, or was never deleted
 */
export async function restoreVehicle(vehicle) {
	return request('POST', `/api/vehicles/${vehicle.uuid}/restore`, { updated_at: vehicle.updated_at })
}

/**
 * Record one reading of a vehicle's counter. A new Reading carries no token: nothing was read that
 * it could lose a race against (docs/architecture.md#concurrency). Its edits do (updateEntry()).
 *
 * @param {string} uuid - the vehicle the counter belongs to
 * @param {object} entry - `value` or `distance`, never both, plus `read_at_off`, and `counter`
 *   (`main` by default, `second` for engine hours)
 * @return {Promise<Reading>} the reading as the server judged it, `origin` and `flagged` included
 */
export async function recordReading(uuid, entry) {
	return request('POST', `/api/vehicles/${uuid}/readings`, entry)
}

/**
 * Answer a Reading in question with "the counter was replaced": it becomes a `reset` and starts a
 * new segment (docs/architecture.md#odometer-rules, rule 3). Any Entry's Reading.
 *
 * @param {string} uuid - the vehicle the counter belongs to
 * @param {{uuid: string, updated_at: number}} reading - the Reading as it was read
 * @return {Promise<Reading>} the Reading as a reset, under its new token
 * @throws {ConflictError} when it moved on since it was read
 * @throws {RefusedError} `not_in_question` when the chain no longer questions it
 */
export async function resetReading(uuid, reading) {
	return request('POST', `/api/vehicles/${uuid}/readings/${reading.uuid}/reset`, { updated_at: reading.updated_at })
}

/**
 * Record one trip. No token, as with a Reading (docs/architecture.md#concurrency).
 *
 * @param {string} uuid - the vehicle that drove it
 * @param {object} trip - what the sheet holds: the two instants with their offsets, the category,
 *   an end counter or a distance, whatever of the route the driver typed, and `booking_uuid` when
 *   it is a returned booking's trip
 * @return {Promise<Trip>} the trip as the server wrote it
 * @throws {BookingConflictError} when that booking is not back yet, or was logged already
 */
export async function recordTrip(uuid, trip) {
	return request('POST', `/api/vehicles/${uuid}/trips`, trip)
}

/**
 * What the entry sheet completes a trip's route, purpose and partner from
 * (docs/ui.md#the-entry-sheet-in-detail).
 *
 * @param {string} uuid - the vehicle the trip is for
 * @return {Promise<TripPrefill>} the words of this vehicle's own trips, and the owner's partners
 */
export async function tripPrefill(uuid) {
	return request('GET', `/api/vehicles/${uuid}/trips/prefill`)
}

/**
 * Record one fill-up or charging session, and a Reading per counter it carries
 * (docs/architecture.md#odometer-rules). No token, as with a trip.
 *
 * @param {string} uuid - the vehicle that took it
 * @param {object} fill - what the sheet holds: the moment with its offset, the energy and amount,
 *   and whatever of price, VAT, counters and station the driver gave
 * @return {Promise<object>} the fill-up as the server wrote it, its `flags` included
 */
export async function recordEnergy(uuid, fill) {
	return request('POST', `/api/vehicles/${uuid}/energy`, fill)
}

/**
 * What the entry sheet prefills a fill-up with (docs/ui.md#the-entry-sheet-in-detail).
 *
 * @param {string} uuid - the vehicle the fill-up is for
 * @param {number} at - the moment the sheet is on, seconds
 * @param {number} off - the UTC offset of that moment, minutes
 * @return {Promise<EnergyPrefill>} the rate on that day and this vehicle's stations
 */
export async function energyPrefill(uuid, at, off) {
	return request('GET', `/api/vehicles/${uuid}/energy/prefill?${new URLSearchParams({ at: String(at), off: String(off) })}`)
}

/**
 * Record one Maintenance Record, and a Reading per counter it carries, as a fill-up does.
 *
 * @param {string} uuid - the vehicle the work was done on
 * @param {object} work - what the sheet holds: the moment with its offset, the title, and whatever
 *   of type, vendor, cost, VAT, notes and counters the person gave
 * @return {Promise<object>} the record as the server wrote it
 */
export async function recordMaintenance(uuid, work) {
	return request('POST', `/api/vehicles/${uuid}/maintenance`, work)
}

/**
 * What the entry sheet prefills a Maintenance Record with (docs/ui.md#the-entry-sheet-in-detail).
 *
 * @param {string} uuid - the vehicle the work is for
 * @param {number} at - the moment the sheet is on, seconds
 * @param {number} off - the UTC offset of that moment, minutes
 * @return {Promise<MaintenancePrefill>} the rate on that day and this vehicle's vendors
 */
export async function maintenancePrefill(uuid, at, off) {
	return request('GET', `/api/vehicles/${uuid}/maintenance/prefill?${new URLSearchParams({ at: String(at), off: String(off) })}`)
}

/**
 * Record one Expense. It carries no counter, so it writes no Reading.
 *
 * @param {string} uuid - the vehicle the money was spent on
 * @param {object} expense - what the sheet holds: the moment with its offset, the amount, and
 *   whatever of category, VAT and notes the person gave
 * @return {Promise<object>} the expense as the server wrote it
 */
export async function recordExpense(uuid, expense) {
	return request('POST', `/api/vehicles/${uuid}/expenses`, expense)
}

/**
 * What the entry sheet prefills an Expense with (docs/ui.md#the-entry-sheet-in-detail).
 *
 * @param {string} uuid - the vehicle the money is spent on
 * @param {number} at - the moment the sheet is on, seconds
 * @param {number} off - the UTC offset of that moment, minutes
 * @param {string|null} [category] - the category picked, since some carry no VAT
 * @return {Promise<{vat_rate: number|null}>} the rate on that day, as in EnergyPrefill
 */
export async function expensePrefill(uuid, at, off, category = null) {
	const query = new URLSearchParams({ at: String(at), off: String(off), ...(category === null ? {} : { category }) })
	return request('GET', `/api/vehicles/${uuid}/expenses/prefill?${query}`)
}

const COLLECTIONS = { trip: 'trips', odometer: 'readings', energy: 'energy', maintenance: 'maintenance', expense: 'expenses', reminder: 'reminders' }

/**
 * One Entry as its timeline row, read back after an edit lost a race: its token is the one the
 * next write is checked against (docs/ui.md#the-entry-sheet-in-detail).
 *
 * @param {string} uuid - the vehicle it hangs off
 * @param {Entry['type']} type - which kind of Entry it is
 * @param {string} entryUuid - the Entry's own identity
 * @return {Promise<Entry>} the row as it now stands
 */
export async function readEntry(uuid, type, entryUuid) {
	return request('GET', `/api/vehicles/${uuid}/timeline/${type}/${entryUuid}`)
}

/**
 * Rewrite one Entry or Reminder, checked against the `updated_at` it was read with. The fields are
 * the whole row, as its create takes them: one left out is one the person emptied.
 *
 * @param {string} uuid - the vehicle it hangs off
 * @param {Written} type - which kind it is
 * @param {{uuid: string, updated_at: number}} entry - the Entry as it was read
 * @param {object} fields - what the sheet holds
 * @return {Promise<object>} the Entry as the server now holds it
 * @throws {ConflictError} when it moved on since it was read
 */
export async function updateEntry(uuid, type, entry, fields) {
	return request('PUT', `/api/vehicles/${uuid}/${COLLECTIONS[type]}/${entry.uuid}`, { ...fields, updated_at: entry.updated_at })
}

/**
 * Delete one Entry or Reminder - a trip under Logbook Mode is voided
 * (docs/architecture.md#logbook-mode). The answer carries the token the undo is checked against, as a
 * vehicle's does.
 *
 * @param {string} uuid - the vehicle it hangs off
 * @param {Written} type - which kind it is
 * @param {{uuid: string, updated_at: number}} entry - the Entry as it was read
 * @return {Promise<{uuid: string, updated_at: number, closes?: string|null}>} the Entry as the delete left it
 * @throws {ConflictError} when it moved on since it was read
 */
export async function deleteEntry(uuid, type, entry) {
	return request('DELETE', `/api/vehicles/${uuid}/${COLLECTIONS[type]}/${entry.uuid}?updated_at=${entry.updated_at}`)
}

/**
 * Undo a delete, on the token the delete answered with.
 *
 * @param {string} uuid - the vehicle it hangs off
 * @param {Written} type - which kind it is
 * @param {{uuid: string, updated_at: number}} entry - the row as the delete answered with it
 * @return {Promise<object>} the row, back
 * @throws {ConflictError} when it moved on since, or was never deleted
 */
export async function restoreEntry(uuid, type, entry) {
	return request('POST', `/api/vehicles/${uuid}/${COLLECTIONS[type]}/${entry.uuid}/restore`, { updated_at: entry.updated_at })
}

/**
 * One vehicle's reminders, live ones only, in the server's order (src/utils/reminders.js sorts
 * them). The state is where each stands today, and only this read carries the estimate, so a
 * screen reads it again after a write.
 *
 * @param {string} uuid - the vehicle they hang off
 * @return {Promise<Reminder[]>} the reminders
 */
export async function listReminders(uuid) {
	return request('GET', `/api/vehicles/${uuid}/reminders`)
}

/**
 * Every reminder on the vehicles the overview lists, as `listReminders` answers each.
 *
 * @return {Promise<Array<Reminder & {vehicle: string}>>} each naming the vehicle's uuid
 */
export async function listFleetReminders() {
	return request('GET', '/api/reminders')
}

/**
 * What the reminder sheet may start from on this vehicle, and what each fills in.
 *
 * @param {string} uuid - the vehicle
 * @return {Promise<ReminderTemplate[]>} the service intervals, then the inspection where there is one
 */
export async function reminderTemplates(uuid) {
	return request('GET', `/api/vehicles/${uuid}/reminder-templates`)
}

/**
 * Add a reminder. No token, as with a Reading.
 *
 * @param {string} uuid - the vehicle it hangs off
 * @param {object} fields - what the sheet holds: a template key or a title, the mode and what it reads
 * @return {Promise<Reminder>} the reminder as the server wrote it
 */
export async function createReminder(uuid, fields) {
	return request('POST', `/api/vehicles/${uuid}/reminders`, fields)
}

/**
 * Silence a reminder until a day; its due date stays (docs/architecture.md#reminder-engine).
 *
 * @param {string} uuid - the vehicle it hangs off
 * @param {{uuid: string, updated_at: number}} reminder - as it was read
 * @param {string} until - a plain day still to come here, `YYYY-MM-DD`
 * @return {Promise<Reminder>} the reminder as it now stands
 * @throws {ConflictError} when it moved on since it was read
 */
export async function snoozeReminder(uuid, reminder, until) {
	// The snooze ends where `until` starts here. The offset comes from that instant, not from its
	// clock reading: where summer time starts at midnight, the day starts at 01:00.
	const off = (Date.parse(`${until}T00:00Z`) - new Date(`${until}T00:00`).getTime()) / 60000
	return request('POST', `/api/vehicles/${uuid}/reminders/${reminder.uuid}/snooze`, { until, off, updated_at: reminder.updated_at })
}

/**
 * Skip this occurrence; a recurring reminder moves on to its next one.
 *
 * @param {string} uuid - the vehicle it hangs off
 * @param {{uuid: string, updated_at: number}} reminder - as it was read
 * @return {Promise<Reminder>} the reminder as it now stands
 * @throws {ConflictError} when it moved on since it was read
 */
export async function dismissReminder(uuid, reminder) {
	return request('POST', `/api/vehicles/${uuid}/reminders/${reminder.uuid}/dismiss`, { updated_at: reminder.updated_at })
}

/**
 * Who the vehicle's reminders go to. Only someone who may edit the vehicle reads it; anyone else
 * is refused.
 *
 * @param {string} uuid - the vehicle
 * @return {Promise<Recipient[]>} the list, in the order it was added to
 */
export async function listRecipients(uuid) {
	return request('GET', `/api/vehicles/${uuid}/recipients`)
}

/**
 * Put an account on the list. No token: adding and removing one person commute.
 *
 * @param {string} uuid - the vehicle
 * @param {string} userId - the account
 * @return {Promise<Recipient[]>} the list as it now stands
 */
export async function addRecipient(uuid, userId) {
	return request('POST', `/api/vehicles/${uuid}/recipients`, { user_id: userId })
}

/**
 * Take an account off the list, the owner's included.
 *
 * @param {string} uuid - the vehicle
 * @param {string} userId - the account
 * @return {Promise<Recipient[]>} the list as it now stands
 */
export async function removeRecipient(uuid, userId) {
	return request('DELETE', `/api/vehicles/${uuid}/recipients/${encodeURIComponent(userId)}`)
}

/**
 * Who hears of the vehicle's bookings; empty means the owner. The owner and managers read it.
 *
 * @param {string} uuid - the vehicle
 * @return {Promise<BookingRecipient[]>} the list, in the order it was added to
 */
export async function listBookingRecipients(uuid) {
	return request('GET', `/api/vehicles/${uuid}/booking-recipients`)
}

/**
 * Put an account or a group on the list, or set the events of one on it; the owner's alone. No
 * token, as addRecipient() sends none. Without events, a new one hears the vehicle's and one on
 * the list keeps its own.
 *
 * @param {string} uuid - the vehicle
 * @param {{ recipient: string, recipient_type: 'user'|'group', events?: string[] }} whom - the account or the group
 * @return {Promise<BookingRecipient[]>} the list as it now stands
 */
export async function addBookingRecipient(uuid, whom) {
	return request('POST', `/api/vehicles/${uuid}/booking-recipients`, {
		recipient: whom.recipient,
		recipient_type: whom.recipient_type,
		...(whom.events === undefined ? {} : { events: whom.events }),
	})
}

/**
 * @param {string} uuid - the vehicle
 * @param {{ recipient: string, recipient_type: 'user'|'group' }} whom - the account or the group
 * @return {Promise<BookingRecipient[]>} the list as it now stands
 */
export async function removeBookingRecipient(uuid, whom) {
	// A group id may hold a slash. Sent encoded, a web server refuses it by default; the route
	// takes the rest of the path as the name.
	const name = whom.recipient.split('/').map(encodeURIComponent).join('/')
	return request('DELETE', `/api/vehicles/${uuid}/booking-recipients/${whom.recipient_type}/${name}`)
}

/**
 * @param {string} uuid - the vehicle
 * @return {Promise<Held>} what the session holds on it
 */
export async function readHeld(uuid) {
	return request('GET', `/api/vehicles/${uuid}/access`)
}

/**
 * Give back the session's own grant. A group's grant stays: only the owner changes that.
 *
 * @param {string} uuid - the vehicle
 * @return {Promise<Held>} what the session still holds on it
 */
export async function leaveVehicle(uuid) {
	return request('DELETE', `/api/vehicles/${uuid}/access`)
}

/** Core's share types, as its autocomplete takes them. */
const USERS = '0'
const GROUPS = '1'

/**
 * Accounts matching what was typed, for the recipient picker. Core's search, because it applies
 * the instance's rules on who may find whom.
 *
 * @param {string} term - what was typed
 * @return {Promise<Recipient[]>} at most ten accounts
 */
export async function searchUsers(term) {
	// Accounts only: groups, mail addresses and remote accounts are nobody the job can notify.
	return (await autocomplete(term, [USERS]))
		.map((one) => ({ user_id: one.id, display_name: one.label }))
}

/**
 * @param {string} uuid - the vehicle
 * @return {Promise<Grant[]>} its grants, in the order they were given; the owner alone reads them
 */
export async function listGrants(uuid) {
	return request('GET', `/api/vehicles/${uuid}/grants`)
}

/**
 * Give a user or a group access. Granting to one that already has it changes its role.
 *
 * @param {string} uuid - the vehicle
 * @param {{ grantee: string, grantee_type: 'user'|'group' }} whom - the user or the group
 * @param {string} role - viewer, driver or manager
 * @param {string} [clientUuid] - the uuid a new grant gets; a retry under it writes nothing (docs/api.md#retried-creates)
 * @return {Promise<Grant[]>} the list as it now stands
 */
export async function addGrant(uuid, whom, role, clientUuid) {
	return request('POST', `/api/vehicles/${uuid}/grants`, { grantee: whom.grantee, grantee_type: whom.grantee_type, role, client_uuid: clientUuid })
}

/**
 * @param {string} uuid - the vehicle
 * @param {string} grant - the grant's uuid
 * @param {string} role - its new role
 * @param {boolean} [takeNow] - whether its Take it now skips approval; kept as it is unless given
 * @return {Promise<Grant[]>} the list as it now stands
 */
export async function changeGrant(uuid, grant, role, takeNow) {
	return request('PUT', `/api/vehicles/${uuid}/grants/${grant}`, takeNow === undefined ? { role } : { role, take_now: takeNow })
}

/**
 * Take a grant back. Whoever no longer sees the vehicle leaves its reminder recipients with it.
 *
 * @param {string} uuid - the vehicle
 * @param {string} grant - the grant's uuid
 * @return {Promise<Grant[]>} the list as it now stands
 */
export async function revokeGrant(uuid, grant) {
	return request('DELETE', `/api/vehicles/${uuid}/grants/${grant}`)
}

/**
 * Accounts and groups matching what was typed, for the Access section, by the same core search as
 * searchUsers().
 *
 * @param {string} term - what was typed
 * @return {Promise<{ grantee: string, grantee_type: 'user'|'group', display_name: string }[]>} at
 *   most ten of each
 */
export async function searchGrantees(term) {
	return (await autocomplete(term, [USERS, GROUPS]))
		.map((one) => ({ grantee: one.id, grantee_type: one.source === 'groups' ? 'group' : 'user', display_name: one.label }))
}

/**
 * @param {string} term - what was typed
 * @param {string[]} types - the share types to search
 * @return {Promise<{ id: string, label: string, source: string }[]>} core's matches
 */
async function autocomplete(term, types) {
	const query = new URLSearchParams({ search: term, itemType: 'nextfleet', itemId: '', limit: '10' })
	for (const type of types) {
		query.append('shareTypes[]', type)
	}
	const response = await reach(`${generateOcsUrl('core/autocomplete/get')}?${query}`, {
		headers: {
			Accept: 'application/json',
			'OCS-APIRequest': 'true',
			requesttoken: getRequestToken() ?? '',
		},
	})
	const answer = await parse(response)
	if (!response.ok) {
		throw refusal(response, answer?.ocs?.meta ?? answer)
	}

	return answer?.ocs?.data ?? []
}

/**
 * One page of one vehicle's timeline, newest first; the server merges the tables
 * (docs/architecture.md#the-timeline).
 *
 * @param {string} uuid - the vehicle whose timeline to read
 * @param {object} at - where in it to read
 * @param {string|null} [at.type] - the chip: one kind of Entry, or nothing for all of them
 * @param {string|null} [at.cursor] - what the last page answered with, or nothing for the newest
 * @return {Promise<TimelinePage>} the rows and the cursor the next page starts at
 */
export async function readTimeline(uuid, { type, cursor }) {
	// An empty filter is left out: the server refuses it rather than read it as "everything".
	return request('GET', `/api/vehicles/${uuid}/timeline${queryOf({ type, cursor })}`)
}

/**
 * The vehicle header's figures for one period (lib/Service/Figures/KpiService.php). The period is the
 * browser's to name, since a year starts at the person's midnight (src/utils/period.js).
 *
 * @param {string} uuid - the vehicle whose figures to read
 * @param {object} period - what to read them for
 * @param {number} period.from - its first second, unix
 * @param {number} period.to - the second after its last
 * @param {boolean} period.net - whether the person reclaims VAT
 * @return {Promise<Kpis>} the figures
 */
export async function readKpis(uuid, { from, to, net }) {
	const query = new URLSearchParams({ from: String(from), to: String(to), net: String(net) })

	return request('GET', `/api/vehicles/${uuid}/kpis?${query}`)
}

/**
 * The Statistics screen's range (docs/api.md#statistics). The reader names the days and the zone,
 * and the server cuts the buckets at its midnight.
 *
 * @param {object} asked - what to read
 * @param {string} asked.vehicle - a vehicle's uuid; empty for every vehicle
 * @param {string} [asked.from] - the first day, YYYY-MM-DD; with neither end, all of it
 * @param {string} [asked.to] - the day after the last
 * @param {string} asked.tz - the reader's IANA zone
 * @param {boolean} asked.net - whether the person reclaims VAT
 * @param {'mine'|'vehicle'} asked.units - the reader's default units, or each vehicle's own
 * @return {Promise<Statistics>} the range
 */
export async function readStatistics({ vehicle, from, to, tz, net, units }) {
	return request('GET', `/api/statistics${queryOf({ vehicle, from, to, tz, net: String(net), units })}`)
}

/**
 * Every Gap in one vehicle's logbook, oldest first. Not paged: a month header states the whole
 * month's (docs/architecture.md#the-timeline).
 *
 * @param {string} uuid - the vehicle whose Gaps to read
 * @return {Promise<Gap[]>} the Gaps
 */
export async function readGaps(uuid) {
	return request('GET', `/api/vehicles/${uuid}/gaps`)
}

/**
 * Close one Gap as one private trip the server marks reconciled (docs/architecture.md#logbook-mode). The
 * Gap travels as the driver confirmed it, and the server closes nothing that no longer matches.
 *
 * @param {string} uuid - the vehicle the Gap is in
 * @param {Gap} gap - the Gap as it was read and confirmed
 * @return {Promise<Trip>} the trip that closed it
 * @throws {ConflictError} when the Gap has moved or been closed since it was read
 */
export async function closeGap(uuid, gap) {
	return request('POST', `/api/vehicles/${uuid}/gaps/${gap.trip}/close`, {
		distance: gap.distance,
		from_at: gap.from_at,
		to_at: gap.to_at,
	})
}

/**
 * Where the app's own settings are: on the personal settings page (lib/Settings/).
 *
 * @return {string} the page's address
 */
export function settingsUrl() {
	return generateUrl('/settings/user/additional')
}

/**
 * Where one vehicle's Fahrtenbuch for one year is printed. An address rather than a request: the
 * page is opened by navigating to it, which is why the route asks no request token
 * (docs/architecture.md#the-fahrtenbuch-export).
 *
 * @param {string} uuid - the vehicle whose logbook to print
 * @param {string} year - the year as four digits, which is what the route takes
 * @return {string} the page's address
 */
export function logbookUrl(uuid, year) {
	return generateUrl(`/apps/nextfleet/vehicles/${uuid}/logbook/${year}`)
}

/**
 * Where one vehicle's mileage claim for one year is printed; an address rather than a request: the
 * page is opened by navigating to it (docs/architecture.md#the-mileage-claim).
 *
 * @param {string} uuid - the vehicle whose business trips to value
 * @param {string} year - the year as four digits
 * @return {string} the page's address
 */
export function mileageClaimUrl(uuid, year) {
	return generateUrl(`/apps/nextfleet/vehicles/${uuid}/mileage/${year}`)
}

/**
 * Where one table of one vehicle's year is saved as CSV; an address rather than a request: the
 * browser saves it by navigating to it (docs/architecture.md#csv-export).
 *
 * @param {string} uuid - the vehicle whose rows to export
 * @param {string} year - the year as four digits
 * @param {'trips'|'energy'|'maintenance'|'expenses'} table - which file
 * @return {string} the file's address
 */
export function csvUrl(uuid, year, table) {
	return generateUrl(`/apps/nextfleet/vehicles/${uuid}/csv/${year}/${table}`)
}

/**
 * The caller's own partner list, by name.
 *
 * @return {Promise<Partner[]>} the list
 */
export async function listPartners() {
	return request('GET', '/api/partners')
}

/**
 * Write the whole record back, checked against the token it was read with: a field left out is emptied.
 *
 * @param {Partner} partner - as it was read
 * @param {{name: string, address: string|null, note: string|null}} fields - the record as the form holds it
 * @return {Promise<Partner>} the record under its next token
 * @throws {RefusedError} `name_taken` when another record of the list has the name
 */
export async function updatePartner(partner, fields) {
	return request('PUT', `/api/partners/${partner.uuid}`, { ...fields, updated_at: partner.updated_at })
}

/**
 * Merge a record into another of the list: its trips link the other, their texts stay, and it is gone.
 *
 * @param {Partner} partner - the record that goes, as it was read
 * @param {string} into - the uuid of the record that stays
 * @return {Promise<Partner>} the record that stays
 */
export async function mergePartner(partner, into) {
	return request('POST', `/api/partners/${partner.uuid}/merge`, { into, updated_at: partner.updated_at })
}

/**
 * Delete a record with its address and note. An erasure, so there is no undo; the trip texts stay.
 *
 * @param {Partner} partner - as it was read
 * @return {Promise<{uuid: string, deleted_at: number}>} what is left of it
 */
export async function deletePartner(partner) {
	return request('DELETE', `/api/partners/${partner.uuid}?updated_at=${partner.updated_at}`)
}

/**
 * One partner's trips across the owner's vehicles, as the logbook dates them.
 *
 * @param {string} uuid - the record
 * @param {Days} days - the period
 * @param {'mine'|'vehicle'} units - the reader's default units, or each vehicle's own
 * @return {Promise<PartnerTrips>} the trips and their distance
 */
export async function readPartnerTrips(uuid, days, units) {
	return request('GET', `/api/partners/${uuid}/trips${queryOf({ ...days, units })}`)
}

/**
 * Where those trips are saved as CSV; an address rather than a request: the browser saves it by
 * navigating to it.
 *
 * @param {string} uuid - the record
 * @param {Days} days - the period
 * @param {'mine'|'vehicle'} units - as for readPartnerTrips()
 * @return {string} the file's address
 */
export function partnerCsvUrl(uuid, days, units) {
	return generateUrl(`/apps/nextfleet/partners/${uuid}/csv${queryOf({ ...days, units })}`)
}

/**
 * The caller's own list and the lists of the owners whose vehicles the caller reaches, archived
 * records too. A sheet offers the vehicle owner's.
 *
 * @return {Promise<CostCentre[]>} the records, by owner and name
 */
export async function listCostCentres() {
	return request('GET', '/api/cost-centres')
}

/**
 * Add a record to the caller's own list.
 *
 * @param {{code: string|null, name: string, client_uuid?: string}} fields - the record, and the uuid it gets (docs/api.md#retried-creates)
 * @return {Promise<CostCentre>} the record as stored
 * @throws {RefusedError} `code_taken` or `name_taken` when another record has it
 */
export async function createCostCentre(fields) {
	return request('POST', '/api/cost-centres', fields)
}

/**
 * Write the whole record back, checked against the token it was read with.
 *
 * @param {CostCentre} centre - as it was read
 * @param {{code: string|null, name: string, archived: boolean}} fields - the record as it is to be
 * @return {Promise<CostCentre>} the record under its next token
 * @throws {RefusedError} `code_taken` or `name_taken` when another record has it
 */
export async function updateCostCentre(centre, fields) {
	return request('PUT', `/api/cost-centres/${centre.uuid}`, { ...fields, updated_at: centre.updated_at })
}

/**
 * Delete a record that nothing names.
 *
 * @param {CostCentre} centre - as it was read
 * @return {Promise<{uuid: string, deleted_at: number}>} what is left of it
 * @throws {RefusedError} `in_use` while an entry or a vehicle names it
 */
export async function deleteCostCentre(centre) {
	return request('DELETE', `/api/cost-centres/${centre.uuid}?updated_at=${centre.updated_at}`)
}

/**
 * A vehicle's budgets, by year; none for a reader the costs are kept from.
 *
 * @param {string} uuid - the vehicle
 * @return {Promise<Budget[]>} the budgets
 */
export async function listBudgets(uuid) {
	return request('GET', `/api/vehicles/${uuid}/budgets`)
}

/**
 * Set the budget of a year the vehicle has none for. The owner's alone.
 *
 * @param {string} uuid - the vehicle
 * @param {{year: number, amount: number, net: boolean, client_uuid?: string}} fields - the budget, and the uuid it gets (docs/api.md#retried-creates)
 * @return {Promise<Budget>} the budget as stored
 * @throws {RefusedError} `no_currency` for a vehicle without one, `year_taken` for a year with a budget
 */
export async function createBudget(uuid, fields) {
	return request('POST', `/api/vehicles/${uuid}/budgets`, fields)
}

/**
 * Change the amount and whether it is net, checked against the token it was read with.
 *
 * @param {string} uuid - the vehicle
 * @param {Budget} budget - as it was read
 * @param {{amount: number, net: boolean}} fields - the budget as it is to be
 * @return {Promise<Budget>} the budget under its next token
 */
export async function updateBudget(uuid, budget, fields) {
	return request('PUT', `/api/vehicles/${uuid}/budgets/${budget.uuid}`, { ...fields, updated_at: budget.updated_at })
}

/**
 * Delete a budget. There is no undo: setting the year again is the way back.
 *
 * @param {string} uuid - the vehicle
 * @param {Budget} budget - as it was read
 * @return {Promise<Budget>} the budget as deleted
 */
export async function deleteBudget(uuid, budget) {
	return request('DELETE', `/api/vehicles/${uuid}/budgets/${budget.uuid}?updated_at=${budget.updated_at}`)
}

/**
 * One vehicle's outages, the newest first. The one without an end is its status.
 *
 * @param {string} uuid - the vehicle
 * @return {Promise<Outage[]>} the list
 */
export async function listOutages(uuid) {
	return request('GET', `/api/vehicles/${uuid}/outages`)
}

/**
 * Set a vehicle's status, which starts an outage. A switch names the open one in `replaces`, with
 * its token as `updated_at`, and ends it at the new one's start.
 *
 * @param {string} uuid - the vehicle
 * @param {Record<string, unknown> & Retried} fields - the status, its start and what else the sheet holds
 * @return {Promise<Outage>} the outage as the server wrote it
 * @throws {OutageConflictError} when another outage is open, or covers part of the time
 * @throws {ConflictError} when the outage to replace moved on since it was read
 * @throws {RefusedError} `disposed`, `same_status` or `in_future`
 */
export async function setStatus(uuid, fields) {
	return request('POST', `/api/vehicles/${uuid}/outages`, fields)
}

/**
 * Change an outage under the status it has. A field left out stays; an end is changed only on one
 * that is over.
 *
 * @param {string} uuid - the vehicle
 * @param {{uuid: string, updated_at: number}} outage - as it was read
 * @param {Record<string, unknown>} fields - its start and what else the sheet holds
 * @return {Promise<Outage>} the outage as it now stands
 * @throws {ConflictError} when it moved on since it was read
 * @throws {OutageConflictError} when another outage covers part of the time
 * @throws {RefusedError} `in_future` or `ends_before_start`
 */
export async function changeOutage(uuid, outage, fields) {
	return request('PUT', `/api/vehicles/${uuid}/outages/${outage.uuid}`, { ...fields, updated_at: outage.updated_at })
}

/**
 * End the open outage: the vehicle is ready again.
 *
 * @param {string} uuid - the vehicle
 * @param {{uuid: string, updated_at: number}} outage - as it was read
 * @param {Record<string, unknown>} fields - the end; without `ended_at`, the server's now
 * @return {Promise<Outage>} the outage as it now stands
 * @throws {ConflictError} when it moved on since it was read
 * @throws {RefusedError} `ended`, `in_future` or `ends_before_start`
 */
export async function endOutage(uuid, outage, fields) {
	return request('POST', `/api/vehicles/${uuid}/outages/${outage.uuid}/end`, { ...fields, updated_at: outage.updated_at })
}

/**
 * Delete an outage. Without its open one the vehicle is ready. The answer carries the token the
 * undo is checked against.
 *
 * @param {string} uuid - the vehicle
 * @param {{uuid: string, updated_at: number}} outage - as it was read
 * @return {Promise<Outage>} the outage as the delete left it
 * @throws {ConflictError} when it moved on since it was read
 */
export async function deleteOutage(uuid, outage) {
	return request('DELETE', `/api/vehicles/${uuid}/outages/${outage.uuid}?updated_at=${outage.updated_at}`)
}

/**
 * Undo a delete, on the token the delete answered with.
 *
 * @param {string} uuid - the vehicle
 * @param {{uuid: string, updated_at: number}} outage - as the delete answered with it
 * @return {Promise<Outage>} the outage, back
 * @throws {ConflictError} when it moved on since, or was never deleted
 * @throws {OutageConflictError} when another outage covers part of the time by now
 * @throws {RefusedError} `disposed`, for one without an end
 */
export async function restoreOutage(uuid, outage) {
	return request('POST', `/api/vehicles/${uuid}/outages/${outage.uuid}/restore`, { updated_at: outage.updated_at })
}

/**
 * One vehicle's papers (docs/architecture.md#documents).
 *
 * @param {string} uuid - the vehicle
 * @return {Promise<Document[]>} the list
 */
export async function listDocuments(uuid) {
	return request('GET', `/api/vehicles/${uuid}/documents`)
}

/**
 * The uuid of each paper whose attach got no answer, by what it attached. Kept here, not in a
 * sheet: three screens attach, and the inbox sends again from another than the one that lost the
 * answer.
 *
 * @type {Map<string, string>}
 */
const unanswered = new Map()

/**
 * Attach a file the person picked in Files. No token: nothing edits a document.
 *
 * Sent again after a lost answer, the same file, kind and entry on the same vehicle go under the
 * same `client_uuid`, so a paper is attached once (docs/api.md#retried-creates). Nothing edits a
 * document, so one that says another thing is a paper of its own; the list answered shows both.
 *
 * @param {string} uuid - the vehicle
 * @param {{file_id: number, kind: string, linked_type?: string, linked_uuid?: string}} fields - the
 *   file, what it is, and the entry it belongs to or neither
 * @return {Promise<Document[]>} the list as it now stands
 */
export async function attachDocument(uuid, fields) {
	const key = JSON.stringify([uuid, fields.file_id, fields.kind, fields.linked_type ?? null, fields.linked_uuid ?? null])
	const clientUuid = unanswered.get(key) ?? newUuid()
	try {
		const answered = await request('POST', `/api/vehicles/${uuid}/documents`, { ...fields, client_uuid: clientUuid })
		unanswered.delete(key)
		return answered
	} catch (error) {
		// A refusal wrote nothing; only a lost answer may have. The rate limit took nothing, so an
		// earlier lost try is still the one to answer.
		const kind = failureKind(error)
		if (kind === 'unsure') {
			unanswered.set(key, clientUuid)
		} else if (kind === 'refused') {
			unanswered.delete(key)
		}
		throw error
	}
}

/**
 * Take a paper off the vehicle; the file stays in Files.
 *
 * @param {string} uuid - the vehicle
 * @param {string} document - the paper's uuid
 * @return {Promise<Document[]>} the list as it now stands
 */
export async function detachDocument(uuid, document) {
	const detached = await request('DELETE', `/api/vehicles/${uuid}/documents/${document}`)
	// A lost attach that wrote this paper: sent again under its uuid, it would answer the list
	// without the paper (docs/api.md#retried-creates).
	for (const [key, clientUuid] of unanswered) {
		if (clientUuid === document) {
			unanswered.delete(key)
		}
	}
	return detached
}

/**
 * Put a removed paper back. No token: nothing edits a paper, and the server's hold orders two
 * restores.
 *
 * @param {string} uuid - the vehicle
 * @param {string} document - the paper's uuid
 * @return {Promise<Document[]>} the list as it now stands
 */
export async function restoreDocument(uuid, document) {
	return request('POST', `/api/vehicles/${uuid}/documents/${document}/restore`)
}

/**
 * Where one paper is saved from; an address rather than a request: the browser saves it by
 * navigating to it. Served by us, so a driver reaches the owner's file without a share.
 *
 * @param {string} uuid - the vehicle
 * @param {string} document - the paper's uuid
 * @return {string} the file's address
 */
export function documentUrl(uuid, document) {
	return generateUrl(`/apps/nextfleet/vehicles/${uuid}/documents/${document}`)
}

/**
 * One paper's file, fetched from documentUrl() rather than followed: a refusal is JSON, which a
 * followed link would show in place of the app.
 *
 * @param {string} uuid - the vehicle
 * @param {string} document - the paper's uuid
 * @return {Promise<Blob>} the file
 * @throws {NotFoundError} when the paper or its file is gone
 * @throws {LockedError} when somebody is writing the file
 */
export async function fetchDocument(uuid, document) {
	const response = await reach(documentUrl(uuid, document))
	if (!response.ok) {
		throw refusal(response, await parse(response))
	}

	return response.blob()
}

/**
 * What importing a file of the person's own would do, row by row (docs/architecture.md#import).
 * Stateless: nothing is kept between this and runImport().
 *
 * @param {string} uuid - the vehicle
 * @param {ImportAsked} asked - the file, the format and the answers
 * @return {Promise<ImportPreview>} the columns, the open questions, the counts and a sample
 * @throws {ImportRefusedError} when the file is not one an import reads
 * @throws {NotFoundError} when the file is not the person's own
 * @throws {LockedError} when somebody is writing the file
 */
export async function previewImport(uuid, asked) {
	return request('POST', `/api/vehicles/${uuid}/import/preview`, asked)
}

/**
 * Create what the preview with the same answers counted, in one go.
 *
 * @param {string} uuid - the vehicle
 * @param {ImportAsked & {etag: string}} asked - the preview's request and the etag it answered
 * @return {Promise<ImportResult>} the counts, and what was created
 * @throws {ChangedError} when the file changed since the preview
 * @throws {UnitsChangedError} when the vehicle's units changed since the preview
 * @throws {ConflictError} when another write to the vehicle raced it; nothing was written
 * @throws {LockedError} when somebody is writing the file
 */
export async function runImport(uuid, asked) {
	return request('POST', `/api/vehicles/${uuid}/import`, asked)
}

/**
 * Take back exactly what one import created, all of it or nothing.
 *
 * @param {string} uuid - the vehicle
 * @param {{type: string, uuid: string}[]} created - the import's answer's list, as it came
 * @return {Promise<{undone: number}>} how many went
 * @throws {ChangedError} when one of them is no longer as the import left it
 * @throws {ConflictError} when another write to one of them raced it; nothing was deleted
 */
export async function undoImport(uuid, created) {
	return request('POST', `/api/vehicles/${uuid}/import/undo`, { created })
}

/**
 * What changing a vehicle's units would do. Written nowhere.
 *
 * @param {string} uuid - the vehicle
 * @param {UnitsAsked} asked - the units and what converts
 * @return {Promise<UnitPreview>} the preview
 * @throws {RefusedError} `logbook_kept` when a logbook keeps the numbers
 */
export async function previewUnits(uuid, asked) {
	const query = new URLSearchParams()
	for (const column of /** @type {('odo_unit'|'volume_unit'|'gas_unit')[]} */ (['odo_unit', 'volume_unit', 'gas_unit'])) {
		const unit = asked[column]
		if (unit) {
			query.set(column, unit)
		}
	}
	query.set('convert', asked.convert.join(','))

	return request('GET', `/api/vehicles/${uuid}/units/preview?${query}`)
}

/**
 * Change a vehicle's units, all its rows in one go. Only the owner.
 *
 * @param {Vehicle} vehicle - the vehicle as read, carrying its token
 * @param {UnitsAsked} asked - the units and what converts
 * @return {Promise<UnitChange>} the vehicle in its new units, and the change's id
 * @throws {ConflictError} when the vehicle or one of its rows moved on since it was read
 */
export async function changeUnits(vehicle, asked) {
	return request('POST', `/api/vehicles/${vehicle.uuid}/units`, { ...asked, updated_at: vehicle.updated_at })
}

/**
 * Take back a unit change, until a value in one of the vehicle's units changes.
 *
 * @param {Vehicle} vehicle - the vehicle as read, carrying its token
 * @param {number} change - the change's id, as changeUnits() answered it
 * @return {Promise<Vehicle>} the vehicle in its former units
 * @throws {RefusedError} `not_undoable` once such a value changed or another unit change came
 *   after this one, `ended` naming how
 * @throws {ConflictError} when the vehicle moved on since it was read
 */
export async function undoUnits(vehicle, change) {
	return request('POST', `/api/vehicles/${vehicle.uuid}/units/undo`, { updated_at: vehicle.updated_at, change })
}

/**
 * One vehicle's bookings from a week ago on, by start: the coming ones and the last week's.
 *
 * @param {string} uuid - the vehicle
 * @param {object} [since] - how far back instead
 * @param {number} [since.from] - the instant, seconds, the bookings reach past; 0 for all of them
 * @return {Promise<Booking[]>} the list
 */
export async function listBookings(uuid, { from } = {}) {
	return request('GET', `/api/vehicles/${uuid}/bookings${from === undefined ? '' : `?from=${from}`}`)
}

/**
 * Whom the owner or a manager may book the vehicle for: everybody who may book it, the session
 * included, by name. Anyone else is refused.
 *
 * @param {string} uuid - the vehicle
 * @return {Promise<Recipient[]>} the accounts, by display name
 */
export async function listBookers(uuid) {
	return request('GET', `/api/vehicles/${uuid}/bookers`)
}

/**
 * Book the vehicle for the session, or, as the owner or a manager, for `user_id`. No token: nothing
 * was read that it could lose a race against.
 *
 * @param {string} uuid - the vehicle
 * @param {object} fields - the span, each end with its offset, the purpose, and whom it is for
 * @return {Promise<Booking>} the booking as the server wrote it
 * @throws {BookingConflictError} when another live booking holds part of the span
 */
export async function createBooking(uuid, fields) {
	return request('POST', `/api/vehicles/${uuid}/bookings`, fields)
}

/**
 * Move the span or rewrite the purpose. It states the whole booking: an absent purpose is cleared.
 *
 * @param {string} uuid - the vehicle
 * @param {{uuid: string, updated_at: number}} booking - as it was read
 * @param {object} fields - the span and the purpose
 * @return {Promise<Booking>} the booking as it now stands
 * @throws {ConflictError} when it moved on since it was read
 * @throws {BookingConflictError} when another live booking holds part of the new span
 */
export async function changeBooking(uuid, booking, fields) {
	return request('PUT', `/api/vehicles/${uuid}/bookings/${booking.uuid}`, { ...fields, updated_at: booking.updated_at })
}

/**
 * Cancel a booking. The row stays, `cancelled`; a booker who did not cancel it is told.
 *
 * @param {string} uuid - the vehicle
 * @param {{uuid: string, updated_at: number}} booking - as it was read
 * @return {Promise<Booking>} the booking as the cancel left it
 * @throws {ConflictError} when it moved on since it was read
 */
export async function cancelBooking(uuid, booking) {
	return request('DELETE', `/api/vehicles/${uuid}/bookings/${booking.uuid}?updated_at=${booking.updated_at}`)
}

/**
 * Answer a booking that waits for one, as the owner or a manager.
 *
 * @param {string} uuid - the vehicle
 * @param {Booking} booking - the booking as read: its token goes along
 * @param {'approve'|'ask'|'decline'} answer - which of the three
 * @param {string} comment - for the booker; empty for none
 * @return {Promise<Booking>} the booking as answered
 * @throws {ConflictError} when the booking changed since it was read
 */
export async function answerBooking(uuid, booking, answer, comment) {
	return request('POST', `/api/vehicles/${uuid}/bookings/${booking.uuid}/${answer}`, { updated_at: booking.updated_at, comment })
}

/**
 * Take the car under a booking, under the token it was read with, so the retry of a check-out
 * whose answer was lost hears 412 (docs/api.md#writes-and-tokens). The server stamps the moment;
 * the client says only its offset.
 *
 * @param {string} uuid - the vehicle
 * @param {{uuid: string, updated_at: number}} booking - the booking it is taken under, as it was read
 * @param {Handover} handover - what the driver read off the car
 * @return {Promise<Booking>} the booking, now `out`
 * @throws {ConflictError} when it moved on since it was read
 * @throws {BookingConflictError} when the car is still out with someone, or booked until then
 */
export async function checkOut(uuid, booking, handover) {
	return request('POST', `/api/vehicles/${uuid}/bookings/${booking.uuid}/check-out`, { ...handover, updated_at: booking.updated_at })
}

/**
 * Give the car back, under the token as checkOut() is. Writes no Reading: the trip it answers a
 * draft of is the evidence (docs/architecture.md, "A booking is a plan").
 *
 * @param {string} uuid - the vehicle
 * @param {{uuid: string, updated_at: number}} booking - the booking it was taken under, as it was read
 * @param {Handover} handover - what the driver read off the car
 * @return {Promise<Booking>} the booking, now `returned`, its trip as a draft
 * @throws {ConflictError} when it moved on since it was read
 */
export async function checkIn(uuid, booking, handover) {
	return request('POST', `/api/vehicles/${uuid}/bookings/${booking.uuid}/check-in`, { ...handover, updated_at: booking.updated_at })
}

/**
 * The files in the person's inbox folder that no paper references yet (docs/architecture.md#the-inbox).
 *
 * @return {Promise<Inbox>} the folder, the newest of them, and how many wait
 */
export async function readInbox() {
	return request('GET', '/api/inbox')
}

/**
 * Nextcloud's own thumbnail of a file; no preview code of ours. A PDF gets core's icon, since an
 * instance previews PDFs only when its admin enabled that.
 *
 * @param {Pick<Waiting, 'file_id'|'mime'>} file - one waiting in the inbox
 * @return {string} the image's address
 */
export function thumbnailUrl(file) {
	if (file.mime === 'application/pdf') {
		return imagePath('core', 'filetypes/application-pdf')
	}

	return generateUrl(`/core/preview?fileId=${file.file_id}&x=256&y=256&a=1&mimeFallback=true`)
}

/**
 * What the QR sticker carries: the app opened on the vehicle with the entry sheet up
 * (docs/ui.md#the-qr-shortcut). Absolute, because a phone's camera has no page to resolve it
 * against. It names the vehicle and nothing else; opening it still takes a session
 * (docs/security.md).
 *
 * @param {string} uuid - the vehicle
 * @return {string} the address
 */
export function stickerUrl(uuid) {
	const query = new URLSearchParams({ vehicle: uuid, entry: 'new' })
	return new URL(`${generateUrl('/apps/nextfleet/')}?${query}`, window.location.href).href
}

/**
 * This user's settings. No identity in the URL: a session reaches its own and no others
 * (docs/security.md).
 *
 * @return {Promise<Settings>} the choices and the options they are picked from
 */
export async function getPreferences() {
	return request('GET', '/api/preferences')
}

/**
 * Change a preference. It carries no token — a personal setting has one writer, so there is no
 * race to lose (docs/architecture.md#concurrency).
 *
 * @param {Partial<Settings['preferences']>} fields - the preferences to change, the rest untouched
 * @return {Promise<Settings>} the settings as the server now holds them
 */
export async function savePreferences(fields) {
	return request('PUT', '/api/preferences', fields)
}

/**
 * A query string of the values given, in their order. An empty or missing value is left out, and
 * with none left there is no `?` either.
 *
 * @param {Record<string, string|null|undefined>} fields - by parameter name
 * @return {string} `?a=1&b=2`, or nothing
 */
function queryOf(fields) {
	const query = new URLSearchParams()
	for (const [name, value] of Object.entries(fields)) {
		if (value) {
			query.set(name, value)
		}
	}
	const asked = query.toString()

	return asked === '' ? '' : `?${asked}`
}

/**
 * @param {string} method - the HTTP verb
 * @param {string} path - below the app's own route prefix, query string included (queryOf())
 * @param {object} [body] - sent as JSON, which Nextcloud merges into the request parameters
 * @return {Promise<any>} the parsed answer
 */
async function request(method, path, body) {
	const response = await reach(generateUrl(`/apps/nextfleet${path}`), {
		method,
		headers: {
			'Content-Type': 'application/json',
			requesttoken: getRequestToken() ?? '',
		},
		// A read sends no body at all.
		body: body === undefined ? undefined : JSON.stringify(body),
	})

	const answer = await parse(response)
	if (response.ok) {
		return answer
	}

	throw refusal(response, answer)
}

/**
 * fetch(), with a network that is gone thrown as an OfflineError.
 *
 * @param {string} url - where to
 * @param {Parameters<typeof fetch>[1]} [init] - fetch's options
 * @return {Promise<Response>} the answer, whatever its status
 */
async function reach(url, init) {
	try {
		return await fetch(url, init)
	} catch (error) {
		// fetch's one way of saying the network is gone, worded differently by every browser.
		if (error instanceof TypeError) {
			throw new OfflineError(t('nextfleet', 'No connection to the server. Everything you typed is still here — try again when you have signal.'))
		}
		throw error
	}
}

/**
 * The error a refused request is thrown as, by what the server answered.
 *
 * @param {Response} response - the refusal
 * @param {any} answer - its parsed body, or null
 * @return {Error} the error to throw
 */
function refusal(response, answer) {
	// Nextcloud answers its own failed CSRF check with 412 as well, so the conflict is the one
	// the body claims, not the one the status suggests.
	if (response.status === 412 && answer?.conflict === true) {
		return answer.reason === 'units_changed' ? new UnitsChangedError(answer.message) : new ConflictError(answer.message)
	}
	if (response.status === 401 || response.status === 412) {
		return new SessionError(answer?.message ?? `The server answered ${response.status}`)
	}
	if (response.status === 403) {
		return new ForbiddenError(answer?.message ?? 'Forbidden')
	}
	if (response.status === 404) {
		return new NotFoundError(answer?.message ?? 'Not found')
	}
	if (response.status === 409 && answer?.booking) {
		return new BookingConflictError(answer.message, answer.booking)
	}
	if (response.status === 409 && answer?.outage) {
		return new OutageConflictError(answer.message, answer.outage)
	}
	if (response.status === 409) {
		return new ChangedError(answer?.message ?? 'Changed meanwhile')
	}
	if (response.status === 422 && typeof answer?.reason === 'string') {
		return new ImportRefusedError(answer.message, answer.reason, answer.row ?? null)
	}
	if (response.status === 423) {
		return new LockedError(answer?.message ?? 'Locked')
	}
	if (response.status === 429) {
		return new TooManyError(answer?.message ?? `The server answered ${response.status}`)
	}
	if (response.status >= 500 || answer === null) {
		return new UnansweredError(answer?.message ?? `The server answered ${response.status}`)
	}

	return new RefusedError(answer.message ?? `The server answered ${response.status}`, typeof answer.reason === 'string' ? answer.reason : '', answer.ended ?? null)
}

/**
 * @param {Response} response - the answer to read
 * @return {Promise<any>} its JSON body, or null when it carries none
 */
async function parse(response) {
	try {
		return await response.json()
	} catch {
		// A login page after an expired session is not JSON; the status still tells the failure.
		return null
	}
}
