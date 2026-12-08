/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { computed, ref, useId, watch } from 'vue'

import { tripPrefill } from '../../services/api.js'
import { t } from '../../utils/l10n.js'
import { CATEGORIES, categoryWord, tripCounterWords } from '../../utils/words.js'
import { fromPicker, toPicker } from '../../utils/dates.js'
import { omitted, requireMoment, text, whole } from './fields.js'

/**
 * A trip: what a driver enters daily (docs/ui.md#the-entry-sheet-in-detail).
 *
 * @param {object} sheet - the entry sheet this kind is part of
 * @param {import('./fields.js').SheetProps} sheet.props - what it was opened with
 * @param {import('vue').ShallowRef<import('../../services/api.types.js').Vehicle>} sheet.shown - the vehicle
 *   whose units the save sends, which the labels name
 * @param {import('vue').Ref<string>} sheet.kind - the kind it is on
 * @param {boolean} sheet.editing - whether it edits an Entry
 * @param {import('./fields.js').Filled} sheet.filled - what its measures held as it filled them in
 */
export function useTripFields({ props, shown, kind, editing, filled }) {
	// The end counter or the distance, whichever the driver knows; never both, as either states
	// the end of the journey (docs/architecture.md#odometer-rules).
	const knows = ref('counter')
	const tripCounters = computed(() => tripCounterWords(shown.value.odo_unit))

	// Not prefilled: `start_odo` is the driver's claim, and the vehicle's counter would answer the
	// question gap detection exists to ask (docs/ui.md#the-entry-sheet-in-detail).
	const startOdo = ref('')
	// A trip stored by distance keeps the start counter its distance hides; see coveredFields().
	let startHidden = false
	const endOdo = ref('')
	const distance = ref('')
	// Now, because a trip is logged when it is over; the offset travels with the moment
	// (docs/architecture.md#time).
	const departure = ref(/** @type {Date|null} */ (new Date()))
	const arrival = ref(/** @type {Date|null} */ (new Date()))
	/** @type {{at: number, off: number, tz: string|null}|null} The stored departure the sheet opened on: an edit's or a handover's. */
	let heldDeparture = null
	/** @type {{at: number, off: number, tz: string|null}|null} The stored arrival, likewise. */
	let heldArrival = null
	const fromLabel = ref('')
	const toLabel = ref('')
	const purpose = ref('')
	const partner = ref('')
	/** @type {import('vue').Ref<import('../../services/api.types.js').TripPrefill>} */
	const tripWords = ref({ places: [], purposes: [], partners: [], category: null, last: null })
	const placeList = useId()
	const purposeList = useId()
	const partnerList = useId()

	// Looked up on render: the catalogue is registered by the page, not by this module
	// (docs/ui.md#languages).
	const categories = computed(() => CATEGORIES.map((id) => ({ id, label: categoryWord(id) })))

	// None until the prefill names this person's last one or the driver picks, a booking's trip
	// too: calling a trip business is the claim, and the app does not make it for them.
	/** @type {import('vue').Ref<{id: string, label: string}|null>} */
	const category = ref(null)

	/**
	 * How the vehicle's last trip ended, offered on a new trip only: not on an edit, and not on a
	 * booking's, whose handover states it.
	 *
	 * @type {import('vue').Ref<import('../../services/api.types.js').TripPrefill['last']>}
	 */
	const last = ref(null)
	const ownNewTrip = !editing && props.booking === null
	// What the departure opened on, so the prefill moves it only while nobody has.
	const openedDeparture = departure.value

	let worded = false
	// Read once the sheet is on a trip. Without them the fields stay plain, so a failure is not
	// reported either.
	watch(kind, async (now) => {
		if (now !== 'trip' || worded) {
			return
		}
		worded = true
		try {
			tripWords.value = await tripPrefill(props.vehicle.uuid)
		} catch {
			worded = false
			return
		}
		if (ownNewTrip) {
			follow(tripWords.value)
		}
	}, { immediate: true })

	/**
	 * A new trip picks up where this person left off on this vehicle: their last category, and the
	 * departure at the last arrival when that was today (docs/ui.md#the-entry-sheet-in-detail). A
	 * value somebody already set stays.
	 *
	 * @param {import('../../services/api.types.js').TripPrefill} answer - the prefill
	 */
	function follow(answer) {
		last.value = answer.last ?? null
		if (category.value === null) {
			category.value = categories.value.find((one) => one.id === answer.category) ?? null
		}

		const arrived = last.value === null ? null : new Date(last.value.ended_at * 1000)
		if (arrived !== null && departure.value === openedDeparture && arrived <= new Date() && arrived.toDateString() === new Date().toDateString()) {
			departure.value = arrived
		}
	}

	/** Takes the counter the last trip ended at as this one's start: the hint's *Use it*. */
	function startWhereLastEnded() {
		startOdo.value = filled.startOdo = String(last.value?.end_odo)
	}

	/**
	 * One journey. What it did to the counter is the server's to work out, so the sheet sends what
	 * the driver typed and nothing computed from it (docs/architecture.md#odometer-rules).
	 *
	 * @return {Record<string, unknown>} the trip, as its write takes it
	 * @throws {Error} when a field cannot be read
	 */
	function fields() {
		const lost = t('nextfleet', 'A trip needs a departure and an arrival.')
		const setOff = fromPicker(requireMoment(departure.value, lost), heldDeparture)
		const arrived = fromPicker(requireMoment(arrival.value, lost), heldArrival)
		if (arrived.at < setOff.at) {
			throw new Error(t('nextfleet', 'The arrival comes after the departure.'))
		}
		if (category.value === null) {
			throw new Error(t('nextfleet', 'Choose a category for the trip.'))
		}

		return {
			started_at: setOff.at,
			started_at_off: setOff.off,
			started_at_tz: setOff.tz,
			ended_at: arrived.at,
			ended_at_off: arrived.off,
			ended_at_tz: arrived.tz,
			category: category.value.id,
			from_label: fromLabel.value,
			to_label: toLabel.value,
			purpose: purpose.value,
			partner: partner.value,
			...coveredFields(),
			...(props.booking === null ? {} : { booking_uuid: props.booking.uuid }),
		}
	}

	/**
	 * The kilometres, as the toggle asks for them. A distance leaves the start counter unsaid: that
	 * is a claim, not a distance (docs/architecture.md#odometer-rules). A trip that was stored by
	 * distance sends the start counter it holds, which the sheet hid: the server empties what an
	 * edit leaves out. One that the driver switches to a distance drops the claim they saw. One of
	 * the two is required, since no sum can use a trip without a stated distance.
	 *
	 * @return {Record<string, number>} the fields that state what the journey covered
	 */
	function coveredFields() {
		const unsaid = t('nextfleet', 'Enter the counter at the end, or the distance.')
		const notACounter = t('nextfleet', 'That is not a counter reading.')
		if (knows.value === 'distance') {
			const covered = whole(distance, t('nextfleet', 'That is not a distance.'))
			if (covered === null) {
				throw new Error(unsaid)
			}
			return omitted({ distance: covered, start_odo: startHidden ? keptStart() : null })
		}

		const start = whole(startOdo, notACounter)
		const end = whole(endOdo, notACounter)
		if (end === null) {
			throw new Error(unsaid)
		}
		if (start !== null && end < start) {
			throw new Error(t('nextfleet', 'The counter at the end is below the start.'))
		}

		return omitted({ start_odo: start, end_odo: end })
	}

	/**
	 * @return {number|null} the hidden start counter; text the driver typed into it while it showed
	 *   and that reads as no number is no claim, and no reason to refuse a field they cannot see
	 */
	function keptStart() {
		try {
			return whole(startOdo, '')
		} catch {
			return null
		}
	}

	/**
	 * @param {any} row - the trip the sheet was opened on
	 * @param {{at: number, off: number, tz: string|null}} at - when it set off, its offset and zone
	 */
	function seed(row, at) {
		hold(at, { at: row.ended_at, off: row.ended_at_off, tz: row.ended_at_tz ?? null })
		knows.value = row.distance === null ? 'counter' : 'distance'
		startHidden = row.distance !== null
		startOdo.value = text(row.start_odo)
		endOdo.value = text(row.end_odo)
		distance.value = text(row.distance)
		fromLabel.value = text(row.from_label)
		toLabel.value = text(row.to_label)
		purpose.value = text(row.purpose)
		partner.value = text(row.partner)
		category.value = categories.value.find((one) => one.id === row.category) ?? category.value
	}

	/**
	 * Puts stored moments in the pickers, each shown and sent back at its own offset (fromPicker()).
	 *
	 * @param {{at: number, off: number, tz: string|null}} setOff - the departure
	 * @param {{at: number, off: number, tz: string|null}} arrived - the arrival
	 */
	function hold(setOff, arrived) {
		heldDeparture = setOff
		heldArrival = arrived
		departure.value = toPicker(setOff.at, setOff.off)
		arrival.value = toPicker(arrived.at, arrived.off)
	}

	/**
	 * The handover's counters are the claim gap detection measures, made by the driver at the car,
	 * so a booking's trip is the one new trip that opens with them filled in.
	 *
	 * @param {import('../../services/api.types.js').TripDraft} draft - the returned booking's
	 */
	function openOn(draft) {
		// Stated at the car, so they keep their offsets as an edit's moments do.
		hold(
			{ at: draft.started_at, off: draft.started_at_off, tz: draft.started_at_tz ?? null },
			{ at: draft.ended_at, off: draft.ended_at_off, tz: draft.ended_at_tz ?? null },
		)
		startOdo.value = text(draft.start_odo)
		endOdo.value = text(draft.end_odo)
		purpose.value = text(draft.purpose)
	}

	/**
	 * How the last trip ended, read again after a unit change. The start counter follows it only
	 * where the driver took it with *Use it*.
	 *
	 * @return {Promise<Record<string, string>>} the measures to put back
	 */
	async function lastAgain() {
		if (kind.value !== 'trip' || !ownNewTrip) {
			return {}
		}
		last.value = (await tripPrefill(props.vehicle.uuid)).last ?? null

		return filled.startOdo === '' ? {} : { startOdo: text(last.value?.end_odo) }
	}

	return {
		knows,
		tripCounters,
		startOdo,
		endOdo,
		distance,
		departure,
		arrival,
		fromLabel,
		toLabel,
		purpose,
		partner,
		tripWords,
		placeList,
		purposeList,
		partnerList,
		categories,
		category,
		last,
		ownNewTrip,
		startWhereLastEnded,
		fields,
		seed,
		openOn,
		lastAgain,
		measures: { startOdo, endOdo, distance },
		/**
		 * @param {any} row - the trip, as the server now holds it
		 * @return {Record<string, string>} its numbers in a unit, as seed() puts them in the fields
		 */
		measuresOf: (row) => ({ startOdo: text(row.start_odo), endOdo: text(row.end_odo), distance: text(row.distance) }),
		/**
		 * @param {any} row - the trip, as the server now holds it
		 * @return {Record<string, string>} the numbers coveredFields() sends while the sheet hides them
		 */
		hiddenOf: (row) => (startHidden && knows.value === 'distance' ? { startOdo: text(row.start_odo) } : {}),
	}
}
