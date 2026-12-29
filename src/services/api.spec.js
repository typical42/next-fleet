/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterEach, describe, expect, it, vi } from 'vitest'
import { addBookingRecipient, createBudget, deleteBudget, listBudgets, updateBudget, createCostCentre, deleteCostCentre, listCostCentres, updateCostCentre, addGrant, addRecipient, attachDocument, BookingConflictError, cancelBooking, ChangedError, changeBooking, changeGrant, changeOutage, checkIn, checkOut, closeGap, createBooking, endOutage, ImportRefusedError, listBookers, listBookings, listOutages, OutageConflictError, setStatus, ConflictError, previewImport, runImport, undoImport, createReminder, createVehicle, csvUrl, deleteEntry, deleteOutage, deletePartner, deleteVehicle, detachDocument, dismissReminder, documentUrl, energyPrefill, expensePrefill, fetchDocument, ForbiddenError, getPreferences, getVehicle, leaveVehicle, LockedError, maintenancePrefill, readHeld, recordEnergy, recordExpense, recordMaintenance, tripPrefill, restoreDocument, listDocuments, listFleetReminders, listGrants, listRecipients, listReminders, listPartners, listVehicles, logbookUrl, mergePartner, partnerCsvUrl, readPartnerTrips, updatePartner, mileageClaimUrl, NotFoundError, OfflineError, readEntry, readGaps, readInbox, readKpis, readStatistics, readTimeline, recordReading, recordTrip, RefusedError, reminderTemplates, removeBookingRecipient, removeRecipient, resetReading, restoreEntry, restoreOutage, revokeGrant, searchGrantees, searchUsers, restoreVehicle, savePreferences, SessionError, TooManyError, snoozeReminder, stickerUrl, thumbnailUrl, UnansweredError, UnitsChangedError, updateEntry, updateVehicle } from './api.js'

vi.mock('@nextcloud/router', () => ({
	generateUrl: (/** @type {string} */ path) => `/index.php${path}`,
	generateOcsUrl: (/** @type {string} */ path) => `/ocs/v2.php/${path}`,
	imagePath: (/** @type {string} */ app, /** @type {string} */ file) => `/${app}/img/${file}.svg`,
}))
vi.mock('@nextcloud/auth', () => ({ getRequestToken: () => 'a-request-token' }))

/**
 * One answer from the server, as fetch hands it over.
 *
 * @param {number} status - the HTTP status
 * @param {unknown} body - the parsed JSON body
 */
function answers(status, body) {
	const fetch = vi.fn().mockResolvedValue({
		ok: status >= 200 && status < 300,
		status,
		json: async () => body,
	})
	vi.stubGlobal('fetch', fetch)

	return fetch
}

const vehicle = { uuid: '0195e2f1-0000-4000-8000-000000000001', plate: 'B-XY 123', updated_at: 1750000000 }

afterEach(() => {
	vi.unstubAllGlobals()
})

describe('listVehicles', () => {
	/** A read carries no body: `fetch` sends `undefined` as no body at all, `"null"` as a broken one. */
	it('asks for the fleet without inventing a body', async () => {
		const fetch = answers(200, [vehicle])

		const fleet = await listVehicles()

		const [url, options] = fetch.mock.calls[0]
		expect(url).toContain('/apps/nextfleet/api/vehicles')
		expect(options.method).toBe('GET')
		expect(options.body).toBeUndefined()
		expect(fleet).toEqual([vehicle])
	})
})

describe('a request that never reached the server', () => {
	/** Offline, fetch throws a TypeError worded per browser ("Failed to fetch", "Load failed"). */
	it('says there is no connection, whatever the browser called it', async () => {
		vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Load failed')))

		const asked = recordTrip(vehicle.uuid, { distance: 82 })

		await expect(asked).rejects.toBeInstanceOf(OfflineError)
		await expect(asked).rejects.toThrow('No connection to the server. Everything you typed is still here — try again when you have signal.')
	})

	/** Only the network's own failure: anything else is somebody's bug and keeps its words. */
	it('lets any other failure through as it was', async () => {
		vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new RangeError('a bug')))

		await expect(listVehicles()).rejects.toThrow('a bug')
	})
})

describe('a request whose answer is lost', () => {
	/** A failed server or a gateway's page may come after the write landed, so neither proves a refusal. */
	it.each([
		['a server that failed', 500, { message: 'Internal Server Error' }, 'Internal Server Error'],
		['a gateway\'s page', 502, null, 'The server answered 502'],
		['a page that is not the server\'s answer', 400, null, 'The server answered 400'],
	])('cannot tell whether the write landed after %s', async (_, status, body, message) => {
		vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
			ok: false,
			status,
			json: body === null ? async () => { throw new SyntaxError('Unexpected token <') } : async () => body,
		}))

		const asked = recordMaintenance(vehicle.uuid, { title: 'Oil change' })

		await expect(asked).rejects.toBeInstanceOf(UnansweredError)
		await expect(asked).rejects.toThrow(message)
	})

	/** A refusal the server words itself is an answer: the write did not land. */
	it('knows a worded refusal is an answer', async () => {
		answers(403, { message: 'Not yours' })

		await expect(recordMaintenance(vehicle.uuid, { title: 'Oil change' })).rejects.not.toBeInstanceOf(UnansweredError)
	})
})

describe('createVehicle', () => {
	it('sends what the sheet asked for and keeps what the server made of it', async () => {
		const fetch = answers(201, vehicle)

		const created = await createVehicle({ plate: 'B-XY 123' })

		const [, options] = fetch.mock.calls[0]
		expect(options.method).toBe('POST')
		expect(JSON.parse(options.body)).toEqual({ plate: 'B-XY 123' })
		expect(created.uuid).toBe(vehicle.uuid)
	})
})

describe('recordReading', () => {
	it('posts to the vehicle the reading belongs to', async () => {
		const fetch = answers(201, { uuid: 'r1', value: 148320, origin: 'observed', flagged: false })

		const reading = await recordReading(vehicle.uuid, { value: 148320, read_at_off: 120 })

		const [url, options] = fetch.mock.calls[0]
		expect(url).toContain(`/apps/nextfleet/api/vehicles/${vehicle.uuid}/readings`)
		expect(options.method).toBe('POST')
		expect(reading.origin).toBe('observed')
	})
})

describe('recordTrip', () => {
	/** `reconciled` is the server's to set: the answer is the row it wrote, not what was sent. */
	it('posts to the vehicle the trip belongs to and answers with the row the server wrote', async () => {
		const fetch = answers(201, { uuid: 't1', end_odo: 148402, distance: null, reconciled: false })

		const trip = await recordTrip(vehicle.uuid, { ended_at: 1750000000, end_odo: 148402 })

		const [url, options] = fetch.mock.calls[0]
		expect(url).toContain(`/apps/nextfleet/api/vehicles/${vehicle.uuid}/trips`)
		expect(options.method).toBe('POST')
		expect(JSON.parse(options.body)).toEqual({ ended_at: 1750000000, end_odo: 148402 })
		expect(trip.reconciled).toBe(false)
	})
})

describe('the calls that only name their route', () => {
	const at = 'at=1750000000&off=120'
	it.each([
		['getVehicle', () => getVehicle(vehicle.uuid), 'GET', '', undefined],
		['tripPrefill', () => tripPrefill(vehicle.uuid), 'GET', '/trips/prefill', undefined],
		['recordEnergy', () => recordEnergy(vehicle.uuid, { amount: 42000 }), 'POST', '/energy', { amount: 42000 }],
		['energyPrefill', () => energyPrefill(vehicle.uuid, 1750000000, 120), 'GET', `/energy/prefill?${at}`, undefined],
		['recordMaintenance', () => recordMaintenance(vehicle.uuid, { title: 'Oil' }), 'POST', '/maintenance', { title: 'Oil' }],
		['maintenancePrefill', () => maintenancePrefill(vehicle.uuid, 1750000000, 120), 'GET', `/maintenance/prefill?${at}`, undefined],
		['recordExpense', () => recordExpense(vehicle.uuid, { amount: 300 }), 'POST', '/expenses', { amount: 300 }],
		['expensePrefill', () => expensePrefill(vehicle.uuid, 1750000000, 120), 'GET', `/expenses/prefill?${at}`, undefined],
		['expensePrefill with a category', () => expensePrefill(vehicle.uuid, 1750000000, 120, 'tax'), 'GET', `/expenses/prefill?${at}&category=tax`, undefined],
		['readHeld', () => readHeld(vehicle.uuid), 'GET', '/access', undefined],
		['leaveVehicle', () => leaveVehicle(vehicle.uuid), 'DELETE', '/access', undefined],
	])('%s asks its route and answers what the server said', async (_, call, method, path, body) => {
		const fetch = answers(200, { answered: true })

		expect(await call()).toEqual({ answered: true })

		const [url, options] = fetch.mock.calls[0]
		expect(url).toBe(`/index.php/apps/nextfleet/api/vehicles/${vehicle.uuid}${path}`)
		expect(options.method).toBe(method)
		expect(options.body === undefined ? undefined : JSON.parse(options.body)).toEqual(body)
	})
})

describe('readTimeline', () => {
	const page = { rows: [{ type: 'trip', occurred_at: 1750000000, occurred_at_off: 120 }], next: null }

	it('asks for the newest rows of every kind when nothing narrows it', async () => {
		const fetch = answers(200, page)

		const answered = await readTimeline(vehicle.uuid, {})

		const [url, options] = fetch.mock.calls[0]
		expect(url).toBe(`/index.php/apps/nextfleet/api/vehicles/${vehicle.uuid}/timeline`)
		expect(options.method).toBe('GET')
		expect(options.body).toBeUndefined()
		expect(answered.rows).toHaveLength(1)
	})

	/** The server's cursor, `:` and all, travels as given (docs/architecture.md#the-timeline). */
	it('sends the chip and the cursor it was handed', async () => {
		const fetch = answers(200, page)

		await readTimeline(vehicle.uuid, { type: 'trip', cursor: '1750000000:trip:42' })

		const [url] = fetch.mock.calls[0]
		expect(url).toContain('type=trip')
		expect(url).toContain(`cursor=${encodeURIComponent('1750000000:trip:42')}`)
	})

	it('leaves out what was not narrowed', async () => {
		const fetch = answers(200, page)

		await readTimeline(vehicle.uuid, { type: '', cursor: null })

		expect(fetch.mock.calls[0][0]).not.toContain('?')
	})
})

describe('closeGap', () => {
	it('posts what the driver confirmed and answers with the trip that closed it', async () => {
		const fetch = answers(201, { uuid: 't-9', category: 'private', distance: 40, reconciled: true })

		const trip = await closeGap(vehicle.uuid, { trip: 't-1', distance: 40, from_at: 1750000000, from_at_off: 120, to_at: 1750100000, to_at_off: 120 })

		const [url, options] = fetch.mock.calls[0]
		expect(url).toBe(`/index.php/apps/nextfleet/api/vehicles/${vehicle.uuid}/gaps/t-1/close`)
		expect(options.method).toBe('POST')
		expect(JSON.parse(options.body)).toEqual({ distance: 40, from_at: 1750000000, to_at: 1750100000 })
		expect(trip.reconciled).toBe(true)
	})

	/** A Gap that moved since it was read is a conflict, which the screen answers by reading again. */
	it('throws a conflict when the Gap has moved', async () => {
		answers(412, { message: 'Changed since you read it', conflict: true })

		await expect(closeGap(vehicle.uuid, { trip: 't-1', distance: 40, from_at: 1, from_at_off: 0, to_at: 2, to_at_off: 0 }))
			.rejects.toBeInstanceOf(ConflictError)
	})
})

describe('readKpis', () => {
	it('asks for one period and says whether VAT is reclaimed', async () => {
		const fetch = answers(200, { consumption: [], wall_side: null, cost: {}, hours: null })

		await readKpis(vehicle.uuid, { from: 1749900000, to: 1750200000, net: true })

		const [url, options] = fetch.mock.calls[0]
		expect(url).toBe(`/index.php/apps/nextfleet/api/vehicles/${vehicle.uuid}/kpis?from=1749900000&to=1750200000&net=true`)
		expect(options.method).toBe('GET')
	})
})

describe('readStatistics', () => {
	it('asks for one vehicle\'s range in the zone it names, and says whether VAT is reclaimed and in which units', async () => {
		const fetch = answers(200, { bucket: 'month', buckets: [], vehicles: [], costs: [], co2: null })

		await readStatistics({ vehicle: vehicle.uuid, from: '2026-01-01', to: '2027-01-01', tz: 'Europe/Berlin', net: false, units: 'mine' })

		const [url, options] = fetch.mock.calls[0]
		expect(url).toBe(`/index.php/apps/nextfleet/api/statistics?vehicle=${vehicle.uuid}&from=2026-01-01&to=2027-01-01&tz=Europe%2FBerlin&net=false&units=mine`)
		expect(options.method).toBe('GET')
	})

	it('names no vehicle and no days for all of every vehicle', async () => {
		const fetch = answers(200, { bucket: 'year', buckets: [], vehicles: [], costs: [], co2: null })

		await readStatistics({ vehicle: '', tz: 'UTC', net: true, units: 'vehicle' })

		expect(fetch.mock.calls[0][0]).toBe('/index.php/apps/nextfleet/api/statistics?tz=UTC&net=true&units=vehicle')
	})
})

describe('readGaps', () => {
	it('reads the Gaps of the vehicle it names', async () => {
		const fetch = answers(200, [{ trip: 't-1', distance: 40 }])

		const answered = await readGaps(vehicle.uuid)

		const [url, options] = fetch.mock.calls[0]
		expect(url).toBe(`/index.php/apps/nextfleet/api/vehicles/${vehicle.uuid}/gaps`)
		expect(options.method).toBe('GET')
		expect(answered).toHaveLength(1)
	})
})

describe('updateVehicle', () => {

	/** Nextcloud refuses a session write without the request token, so it travels too. */
	it('sends the identity and the token the server checks', async () => {
		const fetch = answers(200, { ...vehicle, plate: 'B-ZZ 9', updated_at: 1750000001 })

		const saved = await updateVehicle({ ...vehicle, plate: 'B-ZZ 9' })

		const [url, options] = fetch.mock.calls[0]
		expect(url).toContain(`/apps/nextfleet/api/vehicles/${vehicle.uuid}`)
		expect(options.method).toBe('PUT')
		expect(JSON.parse(options.body).updated_at).toBe(1750000000)
		expect(options.headers.requesttoken).toBe('a-request-token')
		expect(saved.updated_at).toBe(1750000001)
	})

	it('raises the conflict rather than swallowing it', async () => {
		answers(412, { message: 'Changed since you read it', conflict: true })

		await expect(updateVehicle(vehicle)).rejects.toBeInstanceOf(ConflictError)
	})

	/** A failed CSRF check is a 412 too; offering a retry there would loop. */
	it('does not read a failed CSRF check as a conflict', async () => {
		answers(412, { message: 'CSRF check failed' })

		const failure = await updateVehicle(vehicle).catch((error) => error)

		expect(failure).toBeInstanceOf(SessionError)
		expect(failure).not.toBeInstanceOf(ConflictError)
	})

	/** Every refusal is one of api.js's classes, so a screen can put each into words. */
	it.each([
		['a session that ended', 401, { message: 'Current user is not logged in' }, SessionError],
		['a role taken away', 403, { message: 'Not yours' }, ForbiddenError],
		['a field refused without a reason word', 400, { message: 'plate is too long' }, RefusedError],
		['any other refusal', 405, { message: 'Method not allowed' }, RefusedError],
		// Nextcloud's rate limit answers `[]`: the same click works a moment later.
		['too many calls', 429, [], TooManyError],
	])('names %s by its class', async (_, status, body, kind) => {
		answers(status, body)

		const failure = await updateVehicle(vehicle).catch((error) => error)

		expect(failure).toBeInstanceOf(kind)
		expect(failure.message).toBe(/** @type {any} */ (body).message ?? `The server answered ${status}`)
	})

	it('names a refusal of a picker search by its class', async () => {
		answers(401, { message: 'Current user is not logged in' })

		await expect(searchUsers('an')).rejects.toBeInstanceOf(SessionError)
	})

	it.each([
		['a picker search', () => searchUsers('an')],
		['a paper\'s file', () => fetchDocument(vehicle.uuid, 'd-1')],
	])('says %s without a network is offline', async (_, call) => {
		vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')))

		await expect(call()).rejects.toBeInstanceOf(OfflineError)
	})

	/** A 400 that names its reason carries it, so the sheet can say it in the reader's words. */
	it('carries the reason a refused field names', async () => {
		answers(400, { message: 'currency stays', reason: 'currency_in_use' })

		const failure = await updateVehicle({ ...vehicle, currency: 'CHF' }).catch((error) => error)

		expect(failure).toBeInstanceOf(RefusedError)
		expect([failure.message, failure.reason]).toEqual(['currency stays', 'currency_in_use'])
	})

	/** A refused unit undo names what ended it (docs/api.md#the-unit-change). */
	it('carries what ended an undo', async () => {
		answers(400, { message: 'a new fill-up', reason: 'not_undoable', ended: 'entry' })

		const failure = await updateVehicle(vehicle).catch((error) => error)

		expect([failure.reason, failure.ended]).toEqual(['not_undoable', 'entry'])
	})
})

describe('deleteVehicle', () => {
	it('sends the token in the query string and answers with the one the undo needs', async () => {
		const fetch = answers(200, { ...vehicle, updated_at: 1750000002 })

		const deleted = await deleteVehicle(vehicle)

		const [url, options] = fetch.mock.calls[0]
		expect(url).toContain(`/apps/nextfleet/api/vehicles/${vehicle.uuid}?updated_at=1750000000`)
		expect(options.method).toBe('DELETE')
		expect(options.body).toBeUndefined()
		expect(deleted.updated_at).toBe(1750000002)
	})
})

describe('restoreVehicle', () => {
	it('posts the token the delete answered with', async () => {
		const deleted = { ...vehicle, updated_at: 1750000002 }
		const fetch = answers(200, deleted)

		const back = await restoreVehicle(deleted)

		const [url, options] = fetch.mock.calls[0]
		expect(url).toContain(`/apps/nextfleet/api/vehicles/${vehicle.uuid}/restore`)
		expect(options.method).toBe('POST')
		expect(JSON.parse(options.body)).toEqual({ updated_at: 1750000002 })
		expect(back.uuid).toBe(vehicle.uuid)
	})

	/** The toast has to say the way back is gone rather than claim the vehicle is here. */
	it('raises the conflict when the token no longer matches', async () => {
		answers(412, { message: 'Changed since you read it', conflict: true })

		await expect(restoreVehicle(vehicle)).rejects.toBeInstanceOf(ConflictError)
	})
})

describe('resetReading', () => {
	it('posts the token the reading was read with', async () => {
		const reading = { uuid: 'r-1', updated_at: 1750000005 }
		const fetch = answers(200, { ...reading, kind: 'reset', flagged: false })

		const answered = await resetReading(vehicle.uuid, reading)

		const [url, options] = fetch.mock.calls[0]
		expect(url).toContain(`/apps/nextfleet/api/vehicles/${vehicle.uuid}/readings/r-1/reset`)
		expect(options.method).toBe('POST')
		expect(JSON.parse(options.body)).toEqual({ updated_at: 1750000005 })
		expect(answered.kind).toBe('reset')
	})
})

const settings = {
	preferences: { jurisdiction: 'de' },
	jurisdictions: [{ key: 'de', name: 'Germany' }, { key: 'generic', name: 'Generic' }],
}

describe('getPreferences', () => {
	it('asks for the settings of whoever is logged in', async () => {
		const fetch = answers(200, settings)

		const state = await getPreferences()

		const [url, options] = fetch.mock.calls[0]
		expect(url).toContain('/apps/nextfleet/api/preferences')
		expect(options.method).toBe('GET')
		expect(state.jurisdictions.map((one) => one.key)).toEqual(['de', 'generic'])
	})
})

describe('savePreferences', () => {
	it('writes the chosen value and keeps the state that comes back', async () => {
		const fetch = answers(200, { ...settings, preferences: { jurisdiction: 'generic' } })

		const saved = await savePreferences({ jurisdiction: 'generic' })

		const [, options] = fetch.mock.calls[0]
		expect(options.method).toBe('PUT')
		expect(JSON.parse(options.body)).toEqual({ jurisdiction: 'generic' })
		expect(saved.preferences.jurisdiction).toBe('generic')
	})
})

describe('logbookUrl', () => {
	it('names one vehicle and one year outside the api', () => {
		expect(logbookUrl(vehicle.uuid, '2025')).toBe(`/index.php/apps/nextfleet/vehicles/${vehicle.uuid}/logbook/2025`)
	})
})

describe('mileageClaimUrl', () => {
	it('names one vehicle and one year outside the api', () => {
		expect(mileageClaimUrl(vehicle.uuid, '2025')).toBe(`/index.php/apps/nextfleet/vehicles/${vehicle.uuid}/mileage/2025`)
	})
})

describe('csvUrl', () => {
	it('names one vehicle, one year and one table outside the api', () => {
		expect(csvUrl(vehicle.uuid, '2025', 'trips')).toBe(`/index.php/apps/nextfleet/vehicles/${vehicle.uuid}/csv/2025/trips`)
	})
})

describe('the documents', () => {
	const base = `/index.php/apps/nextfleet/api/vehicles/${vehicle.uuid}/documents`

	it('lists, attaches and detaches under the vehicle', async () => {
		const fetch = answers(200, [])

		await listDocuments(vehicle.uuid)
		await attachDocument(vehicle.uuid, { file_id: 42, kind: 'receipt', linked_type: 'maintenance', linked_uuid: 'm-1' })
		await detachDocument(vehicle.uuid, 'd-1')
		await restoreDocument(vehicle.uuid, 'd-1')

		expect(fetch.mock.calls[3][0]).toBe(`${base}/d-1/restore`)
		expect(fetch.mock.calls[3][1].method).toBe('POST')
		expect(fetch.mock.calls[0][0]).toBe(base)
		expect(fetch.mock.calls[0][1].method).toBe('GET')
		expect(fetch.mock.calls[1][0]).toBe(base)
		expect(fetch.mock.calls[1][1].method).toBe('POST')
		expect(JSON.parse(fetch.mock.calls[1][1].body)).toEqual({ file_id: 42, kind: 'receipt', linked_type: 'maintenance', linked_uuid: 'm-1', client_uuid: expect.any(String) })
		expect(fetch.mock.calls[2][0]).toBe(`${base}/d-1`)
		expect(fetch.mock.calls[2][1].method).toBe('DELETE')
	})

	/**
	 * A retry answers the paper a lost try attached (docs/api.md#retried-creates), from whichever
	 * screen it is sent again: the documents section, the inbox sheet, or the inbox after a cost.
	 */
	it('attaches a paper again under the uuid of the try whose answer was lost', async () => {
		const fetch = vi.fn()
			.mockResolvedValueOnce({ ok: false, status: 502, json: async () => ({}) })
			.mockResolvedValue({ ok: true, status: 200, json: async () => [] })
		vi.stubGlobal('fetch', fetch)
		const paper = { file_id: 43, kind: 'insurance' }

		await expect(attachDocument(vehicle.uuid, paper)).rejects.toBeInstanceOf(UnansweredError)
		await attachDocument(vehicle.uuid, { ...paper })
		await attachDocument(vehicle.uuid, paper)
		await attachDocument(vehicle.uuid, { ...paper, kind: 'registration' })

		const sent = fetch.mock.calls.map(([, init]) => JSON.parse(init.body).client_uuid)
		expect(sent[0]).toMatch(/^[0-9a-f-]{36}$/)
		expect(sent[1]).toBe(sent[0])
		// Answered, so the next attach is a paper of its own; so is one that says another thing.
		expect(new Set(sent).size).toBe(3)
	})

	/** The rate limit took nothing, so the lost try is still the one to answer. */
	it('keeps the uuid of a lost try across a retry the rate limit refused', async () => {
		const fetch = vi.fn()
			.mockResolvedValueOnce({ ok: false, status: 502, json: async () => ({}) })
			.mockResolvedValueOnce({ ok: false, status: 429, json: async () => ({}) })
			.mockResolvedValue({ ok: true, status: 200, json: async () => [] })
		vi.stubGlobal('fetch', fetch)
		const paper = { file_id: 45, kind: 'insurance' }

		await expect(attachDocument(vehicle.uuid, paper)).rejects.toBeInstanceOf(UnansweredError)
		await expect(attachDocument(vehicle.uuid, paper)).rejects.toBeInstanceOf(TooManyError)
		await attachDocument(vehicle.uuid, paper)

		const sent = fetch.mock.calls.map(([, init]) => JSON.parse(init.body).client_uuid)
		expect(new Set(sent).size).toBe(1)
	})

	/** A retry under the old uuid would answer the list without it (docs/api.md#retried-creates). */
	it('attaches a paper anew once the one a lost try attached is taken off', async () => {
		const fetch = vi.fn()
			.mockResolvedValueOnce({ ok: false, status: 502, json: async () => ({}) })
			.mockResolvedValue({ ok: true, status: 200, json: async () => [] })
		vi.stubGlobal('fetch', fetch)
		const paper = { file_id: 44, kind: 'insurance' }
		await expect(attachDocument(vehicle.uuid, paper)).rejects.toBeInstanceOf(UnansweredError)
		const lost = JSON.parse(fetch.mock.calls[0][1].body).client_uuid

		await detachDocument(vehicle.uuid, lost)
		await attachDocument(vehicle.uuid, paper)

		expect(JSON.parse(fetch.mock.calls[2][1].body).client_uuid).not.toBe(lost)
	})

	it('tells a refusal for something not there apart from the rest', async () => {
		answers(404, { message: 'No such vehicle' })

		const failure = await attachDocument(vehicle.uuid, { file_id: 42, kind: 'receipt' }).catch((error) => error)

		expect(failure).toBeInstanceOf(NotFoundError)
		expect(failure.message).toBe('No such vehicle')
	})

	it('downloads one paper outside the api', () => {
		expect(documentUrl(vehicle.uuid, 'd-1')).toBe(`/index.php/apps/nextfleet/vehicles/${vehicle.uuid}/documents/d-1`)
	})

	it('fetches one paper\'s file from that address', async () => {
		const file = new Blob(['%PDF'])
		const fetch = vi.fn().mockResolvedValue({ ok: true, status: 200, blob: async () => file })
		vi.stubGlobal('fetch', fetch)

		expect(await fetchDocument(vehicle.uuid, 'd-1')).toBe(file)
		expect(fetch.mock.calls[0][0]).toBe(documentUrl(vehicle.uuid, 'd-1'))
	})

	it('tells a paper that is gone, and one being written, from the rest', async () => {
		answers(404, { message: 'No such document' })
		expect(await fetchDocument(vehicle.uuid, 'd-1').catch((error) => error)).toBeInstanceOf(NotFoundError)

		answers(423, { message: 'Being written, try again' })
		expect(await fetchDocument(vehicle.uuid, 'd-1').catch((error) => error)).toBeInstanceOf(LockedError)

		answers(403, { message: 'Not yours' })
		const refused = await fetchDocument(vehicle.uuid, 'd-1').catch((error) => error)
		expect(refused.message).toBe('Not yours')
	})
})

describe('the import calls', () => {
	const base = `/index.php/apps/nextfleet/api/vehicles/${vehicle.uuid}/import`
	const body = { file_id: 42, importer: 'lubelogger', record_type: 'fuel', units: { distance: 'km', volume: 'l' }, tz: 'Europe/Berlin' }

	it('previews, imports and undoes under the vehicle', async () => {
		const fetch = answers(200, {})

		await previewImport(vehicle.uuid, body)
		await runImport(vehicle.uuid, { ...body, etag: 'e-1' })
		await undoImport(vehicle.uuid, [{ type: 'energy', uuid: 'e-1' }])

		expect(fetch.mock.calls.map(([url, options]) => [url, options.method])).toEqual([
			[`${base}/preview`, 'POST'],
			[base, 'POST'],
			[`${base}/undo`, 'POST'],
		])
		expect(JSON.parse(fetch.mock.calls[1][1].body)).toEqual({ ...body, etag: 'e-1' })
		expect(JSON.parse(fetch.mock.calls[2][1].body)).toEqual({ created: [{ type: 'energy', uuid: 'e-1' }] })
	})

	it('tells a 409 that is no booking apart from the rest', async () => {
		answers(409, { message: 'The file changed since the preview' })

		const failure = await runImport(vehicle.uuid, { ...body, etag: 'e-1' }).catch((error) => error)

		expect(failure).toBeInstanceOf(ChangedError)
		expect(failure.message).toBe('The file changed since the preview')
	})

	it('carries why a file is not read', async () => {
		answers(422, { message: 'Not a file an import reads: binary', reason: 'binary', row: 3 })

		const failure = await previewImport(vehicle.uuid, body).catch((error) => error)

		expect(failure).toBeInstanceOf(ImportRefusedError)
		expect(failure.reason).toBe('binary')
		expect(failure.row).toBe(3)
	})
})

describe('the inbox', () => {
	it('reads the waiting files outside any vehicle', async () => {
		const inbox = { folder: { file_id: 7, path: '/Belege' }, files: [], count: 0 }
		const fetch = answers(200, inbox)

		expect(await readInbox()).toEqual(inbox)
		expect(fetch.mock.calls[0][0]).toBe('/index.php/apps/nextfleet/api/inbox')
		expect(fetch.mock.calls[0][1].method).toBe('GET')
	})

	it('shows a thumbnail by core\'s preview, and a PDF by its icon', () => {
		expect(thumbnailUrl({ file_id: 42, mime: 'image/jpeg' })).toBe('/index.php/core/preview?fileId=42&x=256&y=256&a=1&mimeFallback=true')
		expect(thumbnailUrl({ file_id: 43, mime: 'application/pdf' })).toBe('/core/img/filetypes/application-pdf.svg')
	})
})

describe('stickerUrl', () => {
	it('is an absolute address that opens the entry sheet on the vehicle', () => {
		expect(stickerUrl(vehicle.uuid)).toBe(`${window.location.origin}/index.php/apps/nextfleet/?vehicle=${vehicle.uuid}&entry=new`)
	})
})

describe('the Entry writes', () => {
	const entry = { uuid: 'e-1', updated_at: 1750000100 }

	it('puts an edit where its kind lives, token and all', async () => {
		const fetch = answers(200, entry)

		await updateEntry(vehicle.uuid, 'odometer', entry, { value: 148400 })

		const [url, options] = fetch.mock.calls[0]
		expect(url).toBe(`/index.php/apps/nextfleet/api/vehicles/${vehicle.uuid}/readings/e-1`)
		expect(options.method).toBe('PUT')
		expect(JSON.parse(options.body)).toEqual({ value: 148400, updated_at: 1750000100 })
	})

	it('deletes with the token in the query string, and restores with the one it answered', async () => {
		const fetch = answers(200, entry)

		await deleteEntry(vehicle.uuid, 'expense', entry)
		await restoreEntry(vehicle.uuid, 'trip', entry)

		expect(fetch.mock.calls[0][0]).toBe(`/index.php/apps/nextfleet/api/vehicles/${vehicle.uuid}/expenses/e-1?updated_at=1750000100`)
		expect(fetch.mock.calls[0][1].method).toBe('DELETE')
		expect(fetch.mock.calls[1][0]).toBe(`/index.php/apps/nextfleet/api/vehicles/${vehicle.uuid}/trips/e-1/restore`)
		expect(JSON.parse(fetch.mock.calls[1][1].body)).toEqual({ updated_at: 1750000100 })
	})

	it('reads one Entry back as its timeline row', async () => {
		const fetch = answers(200, { type: 'energy', energy: entry })

		await readEntry(vehicle.uuid, 'energy', 'e-1')

		expect(fetch.mock.calls[0][0]).toBe(`/index.php/apps/nextfleet/api/vehicles/${vehicle.uuid}/timeline/energy/e-1`)
	})
})

describe('the reminder calls', () => {
	const reminder = { uuid: 'r-1', updated_at: 1750000200 }
	const base = `/index.php/apps/nextfleet/api/vehicles/${vehicle.uuid}`

	it('reads the list and the templates of the vehicle they hang off', async () => {
		const fetch = answers(200, [])

		await listReminders(vehicle.uuid)
		await reminderTemplates(vehicle.uuid)

		expect(fetch.mock.calls[0][0]).toBe(`${base}/reminders`)
		expect(fetch.mock.calls[1][0]).toBe(`${base}/reminder-templates`)
	})

	it('reads the whole fleet\'s in one request', async () => {
		const fetch = answers(200, [])

		await listFleetReminders()

		expect(fetch.mock.calls[0][0]).toBe('/index.php/apps/nextfleet/api/reminders')
	})

	it('creates without a token and snoozes and dismisses with one', async () => {
		const fetch = answers(200, reminder)

		await createReminder(vehicle.uuid, { template_key: 'hu_au', due_date: '2027-05-31' })
		await snoozeReminder(vehicle.uuid, reminder, '2026-10-01')
		await dismissReminder(vehicle.uuid, reminder)

		expect(fetch.mock.calls[0][0]).toBe(`${base}/reminders`)
		expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ template_key: 'hu_au', due_date: '2027-05-31' })
		expect(fetch.mock.calls[1][0]).toBe(`${base}/reminders/r-1/snooze`)
		// The offset `until` starts at where the person picked it. `0 -` keeps UTC's 0 from being -0,
		// which JSON writes as 0.
		expect(JSON.parse(fetch.mock.calls[1][1].body)).toEqual({ until: '2026-10-01', off: 0 - new Date('2026-10-01T00:00').getTimezoneOffset(), updated_at: 1750000200 })
		expect(fetch.mock.calls[2][0]).toBe(`${base}/reminders/r-1/dismiss`)
		expect(JSON.parse(fetch.mock.calls[2][1].body)).toEqual({ updated_at: 1750000200 })
	})

	/**
	 * The snooze ends where the chosen day starts here, so the offset is the one at that start: in
	 * Berlin, a week from 25 March is in summer time. In Santiago summer time starts at midnight, so
	 * that day starts at 01:00 −03, which is 00:00 −04.
	 */
	it.each([
		['Europe/Berlin', '2027-03-25T10:00:00Z', '2027-04-01', 120],
		['America/Santiago', '2027-09-01T15:00:00Z', '2027-09-05', -240],
	])('snoozes in %s with the offset the chosen day starts at', async (zone, now, until, off) => {
		const fetch = answers(200, reminder)
		const was = process.env.TZ
		process.env.TZ = zone
		vi.useFakeTimers({ toFake: ['Date'] })
		vi.setSystemTime(new Date(now))
		try {
			await snoozeReminder(vehicle.uuid, reminder, until)
		} finally {
			vi.useRealTimers()
			if (was === undefined) {
				delete process.env.TZ
			} else {
				process.env.TZ = was
			}
		}

		expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ until, off, updated_at: 1750000200 })
	})

	/** An edit, a delete and its undo are reached the way an Entry's are, so they share its calls. */
	it('edits, deletes and restores under the reminders collection', async () => {
		const fetch = answers(200, reminder)

		await updateEntry(vehicle.uuid, 'reminder', reminder, { mode: 'date' })
		await deleteEntry(vehicle.uuid, 'reminder', reminder)
		await restoreEntry(vehicle.uuid, 'reminder', reminder)

		expect(fetch.mock.calls[0][0]).toBe(`${base}/reminders/r-1`)
		expect(fetch.mock.calls[1][0]).toBe(`${base}/reminders/r-1?updated_at=1750000200`)
		expect(fetch.mock.calls[2][0]).toBe(`${base}/reminders/r-1/restore`)
	})
})

describe('the recipient calls', () => {
	const base = `/index.php/apps/nextfleet/api/vehicles/${vehicle.uuid}/recipients`

	// An account name may hold a space or an at sign, and it travels in the path of a remove.
	it('reads, adds and removes by account without a token', async () => {
		const fetch = answers(200, [])

		await listRecipients(vehicle.uuid)
		await addRecipient(vehicle.uuid, 'jane doe@example.org')
		await removeRecipient(vehicle.uuid, 'jane doe@example.org')

		expect(fetch.mock.calls[0][0]).toBe(base)
		expect(fetch.mock.calls[1][0]).toBe(base)
		expect(fetch.mock.calls[1][1].method).toBe('POST')
		expect(JSON.parse(fetch.mock.calls[1][1].body)).toEqual({ user_id: 'jane doe@example.org' })
		expect(fetch.mock.calls[2][0]).toBe(`${base}/jane%20doe%40example.org`)
		expect(fetch.mock.calls[2][1].method).toBe('DELETE')
	})

	it('adds a booking recipient with the events it hears, or without', async () => {
		const fetch = answers(200, [])

		await addBookingRecipient(vehicle.uuid, { recipient: 'crew', recipient_type: 'group', events: ['taken'] })
		await addBookingRecipient(vehicle.uuid, { recipient: 'ben', recipient_type: 'user' })

		expect(fetch.mock.calls[0][0]).toBe(`/index.php/apps/nextfleet/api/vehicles/${vehicle.uuid}/booking-recipients`)
		expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ recipient: 'crew', recipient_type: 'group', events: ['taken'] })
		expect(JSON.parse(fetch.mock.calls[1][1].body)).toEqual({ recipient: 'ben', recipient_type: 'user' })
	})

	// A web server refuses an encoded slash in a path by default, and the route takes a plain one.
	it('removes a booking recipient whose group id holds a slash with the slash as it is', async () => {
		const fetch = answers(200, [])

		await removeBookingRecipient(vehicle.uuid, { recipient: 'pool/north west', recipient_type: 'group' })

		expect(fetch.mock.calls[0][0]).toBe(`/index.php/apps/nextfleet/api/vehicles/${vehicle.uuid}/booking-recipients/group/pool/north%20west`)
		expect(fetch.mock.calls[0][1].method).toBe('DELETE')
	})

	it('searches accounts through the core autocomplete and hands back id and name', async () => {
		const fetch = answers(200, { ocs: { data: [{ id: 'jane', label: 'Jane Doe', source: 'users' }] } })

		const found = await searchUsers('ja ne')

		const url = new URL(fetch.mock.calls[0][0], 'https://cloud.example')
		expect(url.pathname).toBe('/ocs/v2.php/core/autocomplete/get')
		expect(url.searchParams.get('search')).toBe('ja ne')
		expect(url.searchParams.getAll('shareTypes[]')).toEqual(['0'])
		expect(fetch.mock.calls[0][1].headers['OCS-APIRequest']).toBe('true')
		expect(found).toEqual([{ user_id: 'jane', display_name: 'Jane Doe' }])
	})
})

describe('the booking calls', () => {
	const base = `/index.php/apps/nextfleet/api/vehicles/${vehicle.uuid}/bookings`
	const booking = { uuid: 'b-1', updated_at: 1750000300 }
	const span = { starts_at: 1790000000, starts_at_off: 120, ends_at: 1790007200, ends_at_off: 120, purpose: 'Client' }

	it('lists, books, changes and cancels under the vehicle', async () => {
		const fetch = answers(200, booking)

		await listBookings(vehicle.uuid)
		await createBooking(vehicle.uuid, span)
		await changeBooking(vehicle.uuid, booking, span)
		await cancelBooking(vehicle.uuid, booking)

		expect(fetch.mock.calls[0][0]).toBe(base)
		expect(fetch.mock.calls[0][1].method).toBe('GET')
		expect(fetch.mock.calls[1][0]).toBe(base)
		expect(fetch.mock.calls[1][1].method).toBe('POST')
		expect(JSON.parse(fetch.mock.calls[1][1].body)).toEqual(span)
		expect(fetch.mock.calls[2][0]).toBe(`${base}/b-1`)
		expect(fetch.mock.calls[2][1].method).toBe('PUT')
		expect(JSON.parse(fetch.mock.calls[2][1].body)).toEqual({ ...span, updated_at: 1750000300 })
		expect(fetch.mock.calls[3][0]).toBe(`${base}/b-1?updated_at=1750000300`)
		expect(fetch.mock.calls[3][1].method).toBe('DELETE')
	})

	it('reads whom an approver may book for', async () => {
		const fetch = answers(200, [{ user_id: 'ben', display_name: 'Ben' }])

		expect(await listBookers(vehicle.uuid)).toEqual([{ user_id: 'ben', display_name: 'Ben' }])
		expect(fetch.mock.calls[0][0]).toBe(`/index.php/apps/nextfleet/api/vehicles/${vehicle.uuid}/bookers`)
		expect(fetch.mock.calls[0][1].method).toBe('GET')
	})

	it('hands over the booking that holds the span', async () => {
		const held = { uuid: 'b-2', user_id: 'anna', user_name: 'Anna', starts_at: 1790000000, starts_at_off: 120, ends_at: 1790014400, ends_at_off: 120 }
		answers(409, { message: 'the vehicle is booked then', booking: held })

		const failure = await createBooking(vehicle.uuid, span).catch((error) => error)

		expect(failure).toBeInstanceOf(BookingConflictError)
		expect(failure.booking).toEqual(held)
	})

	it('checks out and in under the booking, with the handover and the token it was read with', async () => {
		const fetch = answers(200, booking)
		const handover = { odo: 52000, level: 80, notes: 'Scratch on the left door', at_off: 120 }

		await checkOut(vehicle.uuid, booking, handover)
		await checkIn(vehicle.uuid, booking, handover)

		expect(fetch.mock.calls[0][0]).toBe(`${base}/b-1/check-out`)
		expect(fetch.mock.calls[0][1].method).toBe('POST')
		expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ ...handover, updated_at: booking.updated_at })
		expect(fetch.mock.calls[1][0]).toBe(`${base}/b-1/check-in`)
		expect(fetch.mock.calls[1][1].method).toBe('POST')
		expect(JSON.parse(fetch.mock.calls[1][1].body)).toEqual({ ...handover, updated_at: booking.updated_at })
	})

	/**
	 * The values are wrong this time, not the version: a sheet that offered "Save anyway" here
	 * would store them in a unit nobody typed (docs/api.md#units-the-sheet-showed).
	 */
	it('tells a change of units apart from a conflict', async () => {
		answers(412, { message: 'The units of the vehicle changed since you read it', conflict: true, reason: 'units_changed' })

		const failure = await checkIn(vehicle.uuid, booking, { odo: 52150, at_off: 120, units: { odo_unit: 'km' } }).catch((error) => error)

		expect(failure).toBeInstanceOf(UnitsChangedError)
		expect(failure).not.toBeInstanceOf(ConflictError)
	})
})

describe('the grant calls', () => {
	const base = `/index.php/apps/nextfleet/api/vehicles/${vehicle.uuid}/grants`

	it('lists, grants, changes and revokes without a token', async () => {
		const fetch = answers(200, [])

		await listGrants(vehicle.uuid)
		await addGrant(vehicle.uuid, { grantee: 'crew', grantee_type: 'group' }, 'driver')
		await changeGrant(vehicle.uuid, 'g-1', 'manager')
		await revokeGrant(vehicle.uuid, 'g-1')

		expect(fetch.mock.calls[0][0]).toBe(base)
		expect(fetch.mock.calls[1][1].method).toBe('POST')
		expect(JSON.parse(fetch.mock.calls[1][1].body)).toEqual({ grantee: 'crew', grantee_type: 'group', role: 'driver' })
		expect(fetch.mock.calls[2][0]).toBe(`${base}/g-1`)
		expect(fetch.mock.calls[2][1].method).toBe('PUT')
		expect(JSON.parse(fetch.mock.calls[2][1].body)).toEqual({ role: 'manager' })
		expect(fetch.mock.calls[3][0]).toBe(`${base}/g-1`)
		expect(fetch.mock.calls[3][1].method).toBe('DELETE')
	})

	it('grants under the client_uuid given', async () => {
		const fetch = answers(200, [])

		await addGrant(vehicle.uuid, { grantee: 'crew', grantee_type: 'group' }, 'driver', 'c-1')

		expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ grantee: 'crew', grantee_type: 'group', role: 'driver', client_uuid: 'c-1' })
	})

	/** Users and groups both, and a group keeps its type: a gid may also be somebody's uid. */
	it('searches accounts and groups through the core autocomplete', async () => {
		const fetch = answers(200, {
			ocs: {
				data: [
					{ id: 'jane', label: 'Jane Doe', source: 'users' },
					{ id: 'crew', label: 'The Crew', source: 'groups' },
				],
			},
		})

		const found = await searchGrantees('cr')

		const url = new URL(fetch.mock.calls[0][0], 'https://cloud.example')
		expect(url.pathname).toBe('/ocs/v2.php/core/autocomplete/get')
		expect(url.searchParams.get('search')).toBe('cr')
		expect(url.searchParams.getAll('shareTypes[]')).toEqual(['0', '1'])
		expect(found).toEqual([
			{ grantee: 'jane', grantee_type: 'user', display_name: 'Jane Doe' },
			{ grantee: 'crew', grantee_type: 'group', display_name: 'The Crew' },
		])
	})
})

describe('the partner calls', () => {
	const base = '/index.php/apps/nextfleet/api/partners'
	const partner = { uuid: 'p-1', user_id: 'owner', name: 'Müller GmbH', address: null, note: null, created_at: 1750000100, updated_at: 1750000200 }

	/** The list belongs to an owner, not to a vehicle, so no vehicle is in the path (ADR 0013). */
	it('reads the list and the trips of one partner outside any vehicle', async () => {
		const fetch = answers(200, [])

		await listPartners()
		await readPartnerTrips('p-1', { from: '2026-01-01', to: '2027-01-01' }, 'mine')
		await readPartnerTrips('p-1', {}, 'vehicle')

		expect(fetch.mock.calls[0][0]).toBe(base)
		expect(fetch.mock.calls[1][0]).toBe(`${base}/p-1/trips?from=2026-01-01&to=2027-01-01&units=mine`)
		expect(fetch.mock.calls[2][0]).toBe(`${base}/p-1/trips?units=vehicle`)
	})

	it('writes the whole record, merges and deletes, each with the token it read', async () => {
		const fetch = answers(200, partner)

		await updatePartner(partner, { name: 'Müller GmbH', address: null, note: 'Gate 3' })
		await mergePartner(partner, 'p-2')
		await deletePartner(partner)

		expect(fetch.mock.calls[0][0]).toBe(`${base}/p-1`)
		expect(fetch.mock.calls[0][1].method).toBe('PUT')
		expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ name: 'Müller GmbH', address: null, note: 'Gate 3', updated_at: 1750000200 })
		expect(fetch.mock.calls[1][0]).toBe(`${base}/p-1/merge`)
		expect(fetch.mock.calls[1][1].method).toBe('POST')
		expect(JSON.parse(fetch.mock.calls[1][1].body)).toEqual({ into: 'p-2', updated_at: 1750000200 })
		expect(fetch.mock.calls[2][0]).toBe(`${base}/p-1?updated_at=1750000200`)
		expect(fetch.mock.calls[2][1].method).toBe('DELETE')
	})

	it('saves the trips of a period as CSV from a download address', () => {
		expect(partnerCsvUrl('p-1', { from: '2026-01-01', to: '2027-01-01' }, 'mine'))
			.toBe('/index.php/apps/nextfleet/partners/p-1/csv?from=2026-01-01&to=2027-01-01&units=mine')
		expect(partnerCsvUrl('p-1', {}, 'vehicle')).toBe('/index.php/apps/nextfleet/partners/p-1/csv?units=vehicle')
	})
})

describe('the cost-centre calls', () => {
	const base = '/index.php/apps/nextfleet/api/cost-centres'
	const centre = { uuid: 'c-1', user_id: 'owner', code: '4711', name: 'Sales', archived: false, created_at: 1750000100, updated_at: 1750000200 }

	it('reads the lists and adds to the own one outside any vehicle', async () => {
		const fetch = answers(200, [])

		await listCostCentres()
		await createCostCentre({ code: null, name: 'Service' })

		expect(fetch.mock.calls[0][0]).toBe(base)
		expect(fetch.mock.calls[1][0]).toBe(base)
		expect(fetch.mock.calls[1][1].method).toBe('POST')
		expect(JSON.parse(fetch.mock.calls[1][1].body)).toEqual({ code: null, name: 'Service' })
	})

	it('writes the whole record and deletes it, each with the token it read', async () => {
		const fetch = answers(200, centre)

		await updateCostCentre(centre, { code: '4711', name: 'Sales', archived: true })
		await deleteCostCentre(centre)

		expect(fetch.mock.calls[0][0]).toBe(`${base}/c-1`)
		expect(fetch.mock.calls[0][1].method).toBe('PUT')
		expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ code: '4711', name: 'Sales', archived: true, updated_at: 1750000200 })
		expect(fetch.mock.calls[1][0]).toBe(`${base}/c-1?updated_at=1750000200`)
		expect(fetch.mock.calls[1][1].method).toBe('DELETE')
	})
})

describe('the outage calls', () => {
	const base = '/index.php/apps/nextfleet/api/vehicles/v-1/outages'
	const outage = { uuid: 'o-1', updated_at: 1750000200 }

	it('reads a vehicle\'s outages and sets a status', async () => {
		const fetch = answers(200, [])

		await listOutages('v-1')
		await setStatus('v-1', { status: 'defective', started_at_off: 60 })

		expect(fetch.mock.calls[0][0]).toBe(base)
		expect(fetch.mock.calls[1][0]).toBe(base)
		expect(fetch.mock.calls[1][1].method).toBe('POST')
		expect(JSON.parse(fetch.mock.calls[1][1].body)).toEqual({ status: 'defective', started_at_off: 60 })
	})

	it('changes and ends one, each with the token it read', async () => {
		const fetch = answers(200, outage)

		await changeOutage('v-1', outage, { note: 'No brakes' })
		await endOutage('v-1', outage, { ended_at_off: 60 })

		expect(fetch.mock.calls[0][0]).toBe(`${base}/o-1`)
		expect(fetch.mock.calls[0][1].method).toBe('PUT')
		expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ note: 'No brakes', updated_at: 1750000200 })
		expect(fetch.mock.calls[1][0]).toBe(`${base}/o-1/end`)
		expect(fetch.mock.calls[1][1].method).toBe('POST')
		expect(JSON.parse(fetch.mock.calls[1][1].body)).toEqual({ ended_at_off: 60, updated_at: 1750000200 })
	})

	it('deletes one and undoes that, each with the token it read', async () => {
		const fetch = answers(200, outage)

		await deleteOutage('v-1', outage)
		await restoreOutage('v-1', { ...outage, updated_at: 1750000300 })

		expect(fetch.mock.calls[0][0]).toBe(`${base}/o-1?updated_at=1750000200`)
		expect(fetch.mock.calls[0][1].method).toBe('DELETE')
		expect(fetch.mock.calls[1][0]).toBe(`${base}/o-1/restore`)
		expect(fetch.mock.calls[1][1].method).toBe('POST')
		expect(JSON.parse(fetch.mock.calls[1][1].body)).toEqual({ updated_at: 1750000300 })
	})

	it('hands over the outage in the way', async () => {
		answers(409, { message: 'another outage', outage })

		const failure = await setStatus('v-1', { status: 'workshop' }).catch((error) => error)

		expect(failure).toBeInstanceOf(OutageConflictError)
		expect(failure.outage).toEqual(outage)
	})
})

describe('the budget calls', () => {
	const base = '/index.php/apps/nextfleet/api/vehicles/v-1/budgets'
	const budget = { uuid: 'b-1', year: 2031, amount: 500000, net: true, created_at: 1750000100, updated_at: 1750000200, deleted_at: null, created_by: 'owner' }

	it('reads a vehicle\'s budgets and sets a year', async () => {
		const fetch = answers(200, [])

		await listBudgets('v-1')
		await createBudget('v-1', { year: 2031, amount: 500000, net: true })

		expect(fetch.mock.calls[0][0]).toBe(base)
		expect(fetch.mock.calls[1][0]).toBe(base)
		expect(fetch.mock.calls[1][1].method).toBe('POST')
		expect(JSON.parse(fetch.mock.calls[1][1].body)).toEqual({ year: 2031, amount: 500000, net: true })
	})

	it('changes the amount and deletes, each with the token it read', async () => {
		const fetch = answers(200, budget)

		await updateBudget('v-1', budget, { amount: 600000, net: false })
		await deleteBudget('v-1', budget)

		expect(fetch.mock.calls[0][0]).toBe(`${base}/b-1`)
		expect(fetch.mock.calls[0][1].method).toBe('PUT')
		expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ amount: 600000, net: false, updated_at: 1750000200 })
		expect(fetch.mock.calls[1][0]).toBe(`${base}/b-1?updated_at=1750000200`)
		expect(fetch.mock.calls[1][1].method).toBe('DELETE')
	})
})
