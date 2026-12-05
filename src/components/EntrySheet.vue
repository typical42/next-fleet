<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, ref, shallowRef, useId, watch } from 'vue'

import { BookingConflictError, ConflictError, RefusedError, UnitsChangedError, energyPrefill, expensePrefill, listBookings, listCostCentres, listReminders, maintenancePrefill, readEntry, tripPrefill } from '../services/api.js'
import { useVehiclesStore } from '../store/index.js'
import { may } from '../utils/access.js'
import { centreOptions } from '../utils/costCentres.js'
import { CATEGORIES, EXPENSE_CATEGORIES, MAINTENANCE_TYPES, amountWord, categoryWord, counterUnitWord, decimalComplaint, energyWord, expenseWord, formatCount, formatDecimal, maintenanceWord, moneyComplaint, moneySaved, parseDecimal, parseMoney, parseWhole, tripCounterWords, unitPriceWord } from '../utils/format.js'
import { closedByDefault, openByUrgency, reminderTitle, workOf } from '../utils/reminders.js'
import { t } from '../utils/l10n.js'
import { newUuid } from '../utils/uuid.js'
import { placeDropdown } from '../utils/dropdown.js'
import { shownUnits } from '../utils/units.js'

const props = defineProps({
	/** @type {import('vue').PropType<import('../services/api.js').Vehicle>} */
	vehicle: { type: Object, required: true },
	/**
	 * The timeline row the sheet edits, or null for a new entry. Read once, when the sheet opens.
	 *
	 * @type {import('vue').PropType<import('../services/api.js').Entry|null>}
	 */
	entry: { type: Object, default: null },
	/** The uuid of a reminder a new Maintenance Record is to close: "Done" in the due banner. */
	closes: { type: String, default: null },
	/**
	 * A returned booking whose trip this is: the sheet opens on its `trip_draft` and ties the trip
	 * to it (docs/ui.md, the Bookings section).
	 *
	 * @type {import('vue').PropType<import('../services/api.js').Booking|null>}
	 */
	booking: { type: Object, default: null },
	/**
	 * A file from the inbox this new cost is logged from: the sheet opens on that kind, dated when
	 * the file was saved, and stays it, since only a cost takes a receipt (docs/ui.md, the Inbox).
	 *
	 * @type {import('vue').PropType<{kind: 'energy'|'maintenance'|'expense', at: number}|null>}
	 */
	receipt: { type: Object, default: null },
})

// `saved` is what happened to the vehicle, `close` what happened to the sheet; a cancel is only
// the second (src/views/VehicleView.vue).
const emit = defineEmits(['close', 'saved'])

const store = useVehiclesStore()

// A trip is what a driver enters daily (docs/ui.md#the-entry-sheet-in-detail). An Entry opened
// from its row keeps its kind.
const kind = ref(props.entry?.type ?? props.receipt?.kind ?? (props.closes === null ? 'trip' : 'maintenance'))

/**
 * The Entry as last read, whose token the next write is checked against; null for a new one.
 *
 * @type {import('vue').Ref<any>}
 */
const held = ref(props.entry === null ? null : props.entry[props.entry.type])
const editing = props.entry !== null

/** Which write the server last refused because the Entry moved on, if one was. */
const refused = ref(/** @type {'save'|'delete'|null} */ (null))

/**
 * The vehicle as the sheet opened on it, whose units go with the write: the store may swap the
 * prop meanwhile. Replaced only by the read after the server said the units changed.
 */
const shown = shallowRef(props.vehicle)
/** The server refused the numbers because the vehicle's units changed since they were shown. */
const unitsMoved = ref(false)

// A fill-up is only of the vehicle's `energy_types` (docs/architecture.md#data-model).
const energies = computed(() => (props.vehicle.energy_types ?? [])
	.map((/** @type {string} */ id) => ({ id, label: energyWord(id) })))

// The end counter or the distance, whichever the driver knows; never both, as either states the
// end of the journey (docs/architecture.md#odometer-rules).
const knows = ref('counter')
const tripCounters = computed(() => tripCounterWords(props.vehicle.odo_unit))
// Hours are read off a counter, kilometres off the odometer, as in the trip's labels.
const consumptionNeeds = computed(() => (props.vehicle.odo_unit === 'h'
	? t('nextfleet', 'Consumption needs the counter reading.')
	: t('nextfleet', 'Consumption needs the odometer reading.')))

// Which chain an Odometer Entry reads, asked only of a vehicle that keeps two
// (docs/architecture.md#odometer-rules, rule 4).
const reads = ref('main')
const twoCounters = computed(() => Boolean(props.vehicle.second_unit))

// Prefilled, because a driver reads the last three digits off the dashboard, not the whole number.
// Strings throughout, so a refused save keeps what was typed.
const counter = ref(standing('main'))
// Not prefilled: `start_odo` is the driver's claim, and the vehicle's counter would answer the
// question gap detection exists to ask (docs/ui.md#the-entry-sheet-in-detail).
const startOdo = ref('')
const endOdo = ref('')
const distance = ref('')
// Now, because a trip is logged when it is over; the offset travels with the moment
// (docs/architecture.md#time).
const departure = ref(new Date())
const arrival = ref(new Date())
const fromLabel = ref('')
const toLabel = ref('')
const purpose = ref('')
const partner = ref('')
/** @type {import('vue').Ref<import('../services/api.js').TripPrefill>} */
const tripWords = ref({ places: [], purposes: [], partners: [] })
const placeList = useId()
const purposeList = useId()
const partnerList = useId()

// What the costs share, kept across a switch between them: the moment (now, as each is logged
// where it happens), the VAT rate and the counters. The counters are never prefilled: consumption
// is measured against the counter at the pump, not the vehicle's cached one
// (docs/architecture.md#odometer-rules). A receipt's file was saved where the money was paid.
const costAt = ref(props.receipt === null ? new Date() : new Date(props.receipt.at * 1000))
const vatRate = ref('')
const entryOdo = ref('')
const entrySecond = ref('')

// A fill-up. The first energy, so a single-energy vehicle has nothing to choose.
const energy = ref(energies.value[0] ?? null)
const amount = ref('')
const total = ref('')
const unitPrice = ref('')
// On, because it usually is and consumption is measured full to full
// (docs/architecture.md#numbers-consumption-cost-emissions).
const fullTank = ref(true)
const missedPrevious = ref(false)
const station = ref('')
// Not guessed: a wall box and a public charger cost differently.
const where = ref('')
const isDc = ref(false)

// What the server offered, and the two values taken from it. A field still holding its prefill is
// the server's guess, not the driver's word: a later prefill may overwrite it, and a unit price
// is then not sent beside a total.
/** @type {import('vue').Ref<import('../services/api.js').EnergyPrefill>} */
const prefilled = ref({ vat_rate: null, stations: [] })
const prefilledVat = ref('')
const prefilledPrice = ref('')

const electric = computed(() => energy.value?.id === 'electric')
// What the amount and the price count in, by the energy and the vehicle's units.
const amountLabel = computed(() => (electric.value
	? t('nextfleet', 'Amount (kWh)')
	: t('nextfleet', 'Amount ({unit})', { unit: amountWord(energy.value?.id ?? '', props.vehicle) })))
const priceLabel = computed(() => unitPriceWord(energy.value?.id ?? '', props.vehicle))
const stationList = useId()
const stations = computed(() => [...new Set(prefilled.value.stations.map((one) => one.station))])

// A Maintenance Record. No type until one is picked: the column is nullable, and "service" is one
// kind of work, not the default of all of it (CONTEXT.md).
const title = ref('')
const cost = ref('')
const workType = ref(null)
const workTypes = computed(() => MAINTENANCE_TYPES.map((id) => ({ id, label: maintenanceWord(id) })))
const vendor = ref('')
/** @type {import('vue').Ref<string[]>} */
const vendors = ref([])
const vendorList = useId()

// The reminder a Maintenance Record closes (docs/architecture.md#reminder-engine). What the record
// closes or the banner asked for is somebody's word; until then the most urgent reminder is picked
// when the work is its kind.
/** @type {import('vue').Ref<import('../services/api.js').Reminder[]>} */
const reminders = ref([])
const closing = ref(props.entry?.closes ?? props.closes)
const picked = ref(editing || props.closes !== null)
const closesLabel = useId()
// The open ones, and the one the record closes although its occurrence is over.
const closable = computed(() => {
	const open = openByUrgency(reminders.value)
	const held = reminders.value.find((one) => one.uuid === closing.value)

	return held === undefined || open.includes(held) ? open : [held, ...open]
})

/**
 * @param {string} uuid - the reminder a chip stands for
 * @param {boolean} on - whether it was tapped on or off
 */
function pick(uuid, on) {
	picked.value = true
	closing.value = on ? uuid : null
}

let listed = false
// Read once the sheet is on a Maintenance Record. Without the list the record saves as it would
// without a reminder, so a failure is not reported.
watch(kind, async (now) => {
	if (now !== 'maintenance' || listed) {
		return
	}
	listed = true
	try {
		reminders.value = await listReminders(props.vehicle.uuid)
	} catch {
		listed = false
	}
}, { immediate: true })

/**
 * How the vehicle's last trip ended, offered on a new trip only: not on an edit, and not on a
 * booking's, whose handover states it.
 *
 * @type {import('vue').Ref<import('../services/api.js').TripPrefill['last']>}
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
 * @param {import('../services/api.js').TripPrefill} answer - the prefill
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

watch([reminders, workType], ([listed, type]) => {
	if (!picked.value) {
		closing.value = closedByDefault(listed, type?.id ?? null)
	}
})

// *Done* in the due banner names the work, so the record opens saying what it is, once the list
// has the reminder. A word the driver typed meanwhile stays.
watch(reminders, (listed) => {
	const done = listed.find((one) => one.uuid === props.closes)
	if (editing || done === undefined) {
		return
	}
	if (title.value === '') {
		title.value = reminderTitle(done)
	}
	if (workType.value === null) {
		workType.value = workTypes.value.find((one) => one.id === workOf(done)) ?? null
	}
})

// The cost centre a trip or a cost counts to, of the vehicle owner's list (docs/api.md#cost-centres).
// Asked only where the owner uses cost centres, and kept across a switch of kind like the moment. A
// new entry starts on the vehicle's default, a booking's trip on its draft's.
const usesCentres = props.vehicle.uses_cost_centres === true
const offersCentres = computed(() => usesCentres && kind.value !== 'odometer')
const costCentre = ref(props.booking?.trip_draft?.cost_centre_uuid ?? props.vehicle.cost_centre_uuid ?? null)
/** Every cost-centre list the session reads; null until read. @type {import('vue').Ref<import('../services/api.js').CostCentre[]|null>} */
const centres = ref(null)
// An edit keeps the entry's own on offer, archived or not; a new entry is offered live ones only.
const centreChoices = computed(() => centreOptions(centres.value ?? [], props.vehicle.user_id, editing ? held.value?.cost_centre_uuid ?? null : null))
const centreChoice = computed(() => centreChoices.value.find((one) => one.id === costCentre.value) ?? null)
/** Whether somebody picked or cleared it; until then a new entry leaves it to the server. */
const centrePicked = ref(false)

/** @param {{id: string}|null} option - what the dropdown now holds */
function pickCentre(option) {
	costCentre.value = option?.id ?? null
	centrePicked.value = true
}

if (usesCentres) {
	listCostCentres()
		.then((read) => {
			centres.value = read
		})
		// Without the list the field stays empty, and nobody can pick.
		.catch(() => {})
}

/**
 * The cost centre as the write of a trip or a cost takes it. An edit sends the entry's own back
 * unless somebody picked another. A new entry sends one only when somebody picked: what the field
 * starts on is the vehicle's default as this sheet read it, and the server applies the default it
 * holds when the entry arrives.
 *
 * @return {{cost_centre_uuid?: string|null}} the field, or nothing
 */
function centred() {
	if (!usesCentres || (editing ? held.value?.cost_centre_uuid === undefined : !centrePicked.value)) {
		return {}
	}

	return { cost_centre_uuid: costCentre.value }
}

// An Expense. No category until one is picked, for the reason a Maintenance Record has no type.
const spent = ref('')
const spentOn = ref(null)
const spentOns = computed(() => EXPENSE_CATEGORIES.map((id) => ({ id, label: expenseWord(id) })))

// A Maintenance Record's and an Expense's, kept across a switch between the two like the moment.
const notes = ref('')

const saving = ref(false)
const failure = ref('')

// Looked up on render: the catalogue is registered by the page, not by this module
// (docs/ui.md#languages).
const categories = computed(() => CATEGORIES.map((id) => ({ id, label: categoryWord(id) })))

// None until the prefill names this person's last one or the driver picks, a booking's trip too:
// calling a trip business is the claim, and the app does not make it for them.
/** @type {import('vue').Ref<{id: string, label: string}|null>} */
const category = ref(null)

// Under Logbook Mode a trip is voided rather than deleted (docs/architecture.md#logbook-mode).
const removal = computed(() => (kind.value === 'trip' && props.vehicle.logbook_mode === true
	? t('nextfleet', 'Void trip')
	: t('nextfleet', 'Delete')))

// A button says what the click does, not what went wrong: while the token is stale this click
// overwrites somebody's change (src/components/VehicleSheet.vue).
const action = computed(() => {
	if (refused.value !== null) {
		return t('nextfleet', 'Save anyway')
	}

	return failure.value ? t('nextfleet', 'Try again') : t('nextfleet', 'Save')
})

// The server's words are English and name a column; this says what the click about to be
// repeated now does, which is not the same sentence for a save as for a delete.
const note = computed(() => {
	if (failure.value) {
		return { type: 'error', text: failure.value }
	}
	if (refused.value === 'save') {
		return { type: 'warning', text: t('nextfleet', 'This entry was changed somewhere else while you had it open. Saving again writes your values over that change.') }
	}
	if (refused.value === 'delete') {
		return { type: 'warning', text: t('nextfleet', 'This entry was changed somewhere else while you had it open. Deleting again removes it as it now stands.') }
	}
	if (unitsMoved.value) {
		return { type: 'warning', text: t('nextfleet', 'The units of this vehicle changed while you had this open. Check the numbers before you save again.') }
	}

	return null
})

/** What each kind's create is in the store; an edit is one write for every kind. */
const CREATES = { trip: store.log, energy: store.fill, maintenance: store.maintain, odometer: store.record, expense: store.spend }

// Named before it is sent, so a retry after a lost answer is that Entry again, not a second one
// (docs/api.md#retried-creates). Each kind is its own table, so a switch of kind keeps it.
const clientUuid = newUuid()

/**
 * Records what the sheet is on, or rewrites the Entry it was opened on.
 */
function save() {
	return attempt(async () => {
		const typed = fieldsOfKind()
		const measured = measuredIn(typed)
		const fields = { ...typed, ...shownUnits(shown.value, measured) }
		if (editing) {
			const written = await store.revise(props.vehicle.uuid, kind.value, await current(), fields)
			// The way back counts in the units it was read in, so a unit change since refuses it.
			store.wrote(props.vehicle.uuid, kind.value, written, before && { ...before, ...shownUnits(shown.value, measuredIn(before)) })
			return undefined
		}

		const created = await CREATES[kind.value](props.vehicle.uuid, { ...fields, client_uuid: clientUuid })
		// Closing a reminder moves its due, though no counter was typed.
		store.wrote(props.vehicle.uuid, kind.value, created, null, measured.length > 0 || typed.closes !== undefined)
		return created
	}, 'save')
}

/**
 * @return {Record<string, unknown>} what the sheet holds, as the write of its kind takes it
 * @throws {Error} when a field cannot be read
 */
function fieldsOfKind() {
	return ({ trip, energy: fillUp, maintenance: work, odometer: reading, expense: spending })[kind.value]()
}

/**
 * The unit columns a write's numbers count in: the counter's, where one is stated on the main
 * chain, and a fill-up's amount by its energy. Engine hours and kilowatt-hours have no other unit.
 *
 * @param {Record<string, unknown>} fields - the write, as fieldsOfKind() made it
 * @return {('odo_unit'|'volume_unit'|'gas_unit')[]} the columns, for shownUnits()
 */
function measuredIn(fields) {
	/** @type {('odo_unit'|'volume_unit'|'gas_unit')[]} */
	const columns = []
	if (kind.value === 'trip' || (kind.value === 'odometer' && fields.counter !== 'second') || fields.odo !== undefined) {
		columns.push('odo_unit')
	}
	if (kind.value === 'energy' && fields.energy !== 'electric') {
		columns.push(fields.energy === 'cng' ? 'gas_unit' : 'volume_unit')
	}

	return columns
}

/** Nothing asks "are you sure?": the way back is the undo toast (docs/ui.md). */
function remove() {
	return attempt(async () => {
		await store.strike(props.vehicle.uuid, kind.value, await current())
	}, 'delete')
}

/** What each reason a write is refused for (TripService) reads as. */
const REFUSALS = {
	end_below_start: t('nextfleet', 'The counter at the end is below the start.'),
	ends_in_future: t('nextfleet', 'The arrival is more than a day in the future.'),
}

/**
 * One attempt at a write. A refusal leaves the sheet open with every value intact: the open sheet
 * is the queue (docs/ui.md#the-entry-sheet-in-detail).
 *
 * @param {() => Promise<unknown>} work - the write to try; a create answers the Entry it wrote
 * @param {'save'|'delete'} which - which write it is, for the message a refusal gets
 */
async function attempt(work, which) {
	saving.value = true
	failure.value = ''
	unitsMoved.value = false
	try {
		// A new Entry goes with `saved`: the Inbox screen files the receipt on it. The kind tells the
		// vehicle screen what the write can have changed.
		emit('saved', await work(), kind.value)
		emit('close')
	} catch (error) {
		if (error instanceof ConflictError) {
			refused.value = which
		} else if (error instanceof UnitsChangedError) {
			unitsMoved.value = true
			await reread()
		} else if (error instanceof BookingConflictError && error.booking.state === 'returned') {
			// The row offered the trip, so it was logged meanwhile, in another tab or by a manager.
			failure.value = t('nextfleet', 'This booking was logged as a trip already.')
		} else if (error instanceof RefusedError && REFUSALS[error.reason]) {
			failure.value = REFUSALS[error.reason]
		} else {
			failure.value = error.message
		}
	} finally {
		saving.value = false
	}
}

/**
 * Everything the sheet read in the units the vehicle no longer has, read again. The values typed
 * stay for the driver to check; a number the sheet filled in and nobody changed is taken from the
 * server again (refill()). The labels follow the vehicle read. A conversion moved the Entry's
 * token too. What the edit opened on is in the old units, so it is no way back any more.
 * A read that fails leaves the old copy, and the next save is refused for it again.
 */
async function reread() {
	before = null
	await store.refresh(props.vehicle.uuid)
	shown.value = store.byUuid.get(props.vehicle.uuid) ?? shown.value
	await prefill()
	try {
		if (editing) {
			held.value = (await readEntry(props.vehicle.uuid, kind.value, held.value.uuid))[kind.value]
			refill(measuresOf(held.value))
		} else if (draft) {
			const booking = (await listBookings(props.vehicle.uuid, { from: draft.started_at }))
				.find((one) => one.uuid === props.booking.uuid)
			refill({ startOdo: text(booking?.trip_draft?.start_odo), endOdo: text(booking?.trip_draft?.end_odo) })
		} else {
			refill({ counter: standing(reads.value, shown.value) })
			if (kind.value === 'trip' && ownNewTrip) {
				last.value = (await tripPrefill(props.vehicle.uuid)).last ?? null
				if (filled.startOdo !== '') {
					refill({ startOdo: text(last.value?.end_odo) })
				}
			}
		}
	} catch {
		// See above.
	}
}

/**
 * The Entry the next write is checked against. After a refused one it is read back first, so what
 * is on screen goes out under the current token (docs/ui.md#the-entry-sheet-in-detail).
 *
 * @return {Promise<{uuid: string, updated_at: number}>} the Entry as the server now holds it
 */
async function current() {
	if (refused.value !== null) {
		held.value = (await readEntry(props.vehicle.uuid, kind.value, held.value.uuid))[kind.value]
		refused.value = null
	}

	return held.value
}

/**
 * The escape hatch: one number, at the moment it was read. A correction keeps that moment.
 *
 * @return {Record<string, unknown>} the fields
 */
function reading() {
	const complaint = t('nextfleet', 'That is not a counter reading.')
	// An Odometer Entry is the number and nothing else (CONTEXT.md), so an empty field is nothing
	// to record, not a question for the timeline.
	const value = whole(counter, complaint)
	if (value === null) {
		throw new Error(complaint)
	}

	return {
		value,
		...(twoCounters.value ? { counter: reads.value } : {}),
		// The reader's clock and offset, not when the server heard of it
		// (docs/architecture.md#time).
		read_at: editing ? held.value.read_at : Math.floor(Date.now() / 1000),
		read_at_off: editing ? held.value.read_at_off : -new Date().getTimezoneOffset(),
	}
}

/**
 * One fill-up. The amount is the one field it requires (docs/ui.md); everything else left empty is
 * left out, and what that costs the numbers is the server's to flag.
 *
 * @return {Record<string, unknown>} the fields
 */
function fillUp() {
	const complaint = t('nextfleet', 'That is not an amount.')
	const thousandths = decimal(amount, 3, complaint)
	if (thousandths === null) {
		throw new Error(complaint)
	}
	const moment = stated(costAt.value, t('nextfleet', 'A fill-up needs a date.'))
	const price = t('nextfleet', 'That is not a price.')
	const paid = money(total, price, 'total')

	return {
		filled_at: seconds(moment),
		filled_at_off: offset(moment),
		energy: energy.value?.id ?? '',
		full_tank: fullTank.value,
		missed_previous: missedPrevious.value,
		...omitted({
			amount: thousandths,
			total: paid,
			// A price the station last charged is a guess the total answers better, so it is sent
			// only when the driver typed it or there is no total to derive it from.
			unit_price: paid === null || unitPrice.value !== prefilledPrice.value
				? decimal(unitPrice, 3, price)
				: null,
			...stateCosts(),
		}),
		...(station.value.trim() === '' ? {} : { station: station.value.trim() }),
		...(electric.value && where.value !== '' ? { location_kind: where.value } : {}),
		...(electric.value && where.value === 'public' ? { is_dc: isDc.value } : {}),
		...centred(),
	}
}

/**
 * One Maintenance Record. The title is the one field it requires (docs/ui.md); everything else left
 * empty is left out, as on a fill-up.
 *
 * @return {Record<string, unknown>} the fields
 */
function work() {
	const complaint = t('nextfleet', 'A maintenance record needs a title.')
	if (title.value.trim() === '') {
		throw new Error(complaint)
	}
	const moment = stated(costAt.value, t('nextfleet', 'A maintenance record needs a date.'))

	return {
		done_at: seconds(moment),
		done_at_off: offset(moment),
		title: title.value.trim(),
		...omitted({
			type: workType.value?.id ?? null,
			vendor: vendor.value.trim() || null,
			notes: notes.value.trim() || null,
			// An edit is a full replace, so a record sent without it closes nothing any more.
			closes: closing.value,
		}),
		...omitted({
			cost: money(cost, t('nextfleet', 'That is not a price.'), 'cost'),
			...stateCosts(),
		}),
		...centred(),
	}
}

/**
 * One Expense. The amount is the one field it requires (docs/ui.md); it knows no counter.
 *
 * @return {Record<string, unknown>} the fields
 */
function spending() {
	const complaint = t('nextfleet', 'That is not an amount.')
	const cents = money(spent, complaint, 'amount')
	if (cents === null) {
		throw new Error(complaint)
	}
	const moment = stated(costAt.value, t('nextfleet', 'An expense needs a date.'))

	return {
		spent_at: seconds(moment),
		spent_at_off: offset(moment),
		amount: cents,
		...omitted({
			category: spentOn.value?.id ?? null,
			vat_rate: decimal(vatRate, 2, t('nextfleet', 'That is not a VAT rate.')),
			notes: notes.value.trim() || null,
		}),
		...centred(),
	}
}

/**
 * What a fill-up and a Maintenance Record send alike: the VAT rate and the counters, each null
 * where the field was left empty.
 *
 * @return {Record<string, number|null>} the fields, for omitted()
 */
function stateCosts() {
	const complaint = t('nextfleet', 'That is not a counter reading.')

	return {
		vat_rate: decimal(vatRate, 2, t('nextfleet', 'That is not a VAT rate.')),
		odo: whole(entryOdo, complaint),
		second_odo: twoCounters.value ? whole(entrySecond, complaint) : null,
	}
}

/**
 * What the server prefills a cost with, for the moment the sheet is on: the VAT rate changes on a
 * day (lib/Jurisdiction/De/RateProvider.php), so an entry dated back is asked about again. A rate
 * the person typed or cleared stays. A prefill that fails leaves the fields as they were.
 */
async function prefill() {
	const moment = costAt.value
	const ask = {
		energy: energyPrefill,
		maintenance: maintenancePrefill,
		expense: (uuid, at, off) => expensePrefill(uuid, at, off, spentOn.value?.id ?? null),
	}[kind.value]
	if (ask === undefined || !(moment instanceof Date) || Number.isNaN(moment.getTime())) {
		return
	}

	// A date typed digit by digit asks once per digit, and only the last question counts.
	const question = ++asked
	let answer
	try {
		answer = await ask(props.vehicle.uuid, seconds(moment), offset(moment))
		if (question !== asked) {
			return
		}
	} catch {
		return
	}
	if ('stations' in answer) {
		prefilled.value = answer
	} else if ('vendors' in answer) {
		vendors.value = answer.vendors
	}

	// The rate an Entry was saved with is the person's word, stated or not - an edit is asked for
	// the completions only.
	const rate = answer.vat_rate === null ? '' : formatDecimal(answer.vat_rate, 2)
	if (!editing && vatRate.value === prefilledVat.value) {
		vatRate.value = rate
	}
	prefilledVat.value = rate
}

let asked = 0
// An expense's category is asked about too: some carry no VAT (IRateProvider::vatFreeCategories()).
// At once as well, for a sheet that opens on a cost: from a receipt, or closing a reminder.
watch([kind, costAt, spentOn], prefill, { immediate: true })

/**
 * A known station prefills the price it last charged for this energy. The guess follows both, and
 * where there is none the field empties rather than carry another station's price. A price the
 * driver typed stays.
 */
function reprice() {
	// An edit opens on the price the fill-up was saved with, which is no station's guess.
	if (editing || unitPrice.value !== prefilledPrice.value) {
		return
	}

	const last = prefilled.value.stations
		.find((one) => one.station === station.value.trim() && one.energy === energy.value?.id)
	unitPrice.value = last === undefined || last.unit_price === null ? '' : formatDecimal(last.unit_price, 3)
	prefilledPrice.value = unitPrice.value
}

watch([station, energy, prefilled], reprice)

/**
 * A decimal as somebody typed it, as the integer its column holds - what whole() is for a counter.
 *
 * @param {import('vue').Ref<string>} input - the field
 * @param {number} places - how many decimals the column keeps
 * @param {string} complaint - what to say when it cannot be read
 * @return {number|null} the number, or null for an empty field
 * @throws {Error} when the field says something that is not a number
 */
function decimal(input, places, complaint) {
	return readField(input, (text) => parseDecimal(text, places), (text) => decimalComplaint(text, complaint))
}

/**
 * Money as somebody typed it, in the decimals of the vehicle's currency, as the hundredths its
 * column holds. A field still showing what the Entry was opened with saves that, whatever the
 * currency's decimals make of it (parseMoney()).
 *
 * @param {import('vue').Ref<string>} input - the field
 * @param {string} complaint - what to say when it cannot be read
 * @param {string} column - the column the field edits
 * @return {number|null} the hundredths, or null for an empty field
 * @throws {Error} when the field says something that is not a number
 */
function money(input, complaint, column) {
	const currency = props.vehicle.currency
	const stored = props.entry === null ? null : /** @type {any} */ (props.entry)[props.entry.type][column] ?? null

	return readField(input, (text) => parseMoney(text, currency, stored), (text) => moneyComplaint(text, currency, complaint))
}

/**
 * @param {import('vue').Ref<string>} input - the field
 * @param {(text: string) => number|null} parse - what reads it
 * @param {(text: string) => string} complain - what to say when it cannot be read
 * @return {number|null} the number, or null for an empty field
 * @throws {Error} when the field says something that is not a number
 */
function readField(input, parse, complain) {
	if (input.value.trim() === '') {
		return null
	}

	const number = parse(input.value)
	if (number === null) {
		throw new Error(complain(input.value))
	}

	return number
}

/**
 * One journey. What it did to the counter is the server's to work out, so the sheet sends what the
 * driver typed and nothing computed from it (docs/architecture.md#odometer-rules).
 *
 * @return {Record<string, unknown>} the fields
 */
function trip() {
	const lost = t('nextfleet', 'A trip needs a departure and an arrival.')
	const setOff = stated(departure.value, lost)
	const arrived = stated(arrival.value, lost)
	if (arrived < setOff) {
		throw new Error(t('nextfleet', 'The arrival comes after the departure.'))
	}
	if (category.value === null) {
		throw new Error(t('nextfleet', 'Choose a category for the trip.'))
	}

	return {
		started_at: seconds(setOff),
		started_at_off: offset(setOff),
		ended_at: seconds(arrived),
		ended_at_off: offset(arrived),
		category: category.value.id,
		from_label: fromLabel.value,
		to_label: toLabel.value,
		purpose: purpose.value,
		partner: partner.value,
		...counted(),
		...(props.booking === null ? {} : { booking_uuid: props.booking.uuid }),
		...centred(),
	}
}

/**
 * The kilometres, as the toggle asks for them. A distance leaves the start counter unsaid: that is
 * a claim, not a distance (docs/architecture.md#odometer-rules). One of the two is required, since
 * no sum can use a trip without a stated distance.
 *
 * @return {Record<string, number>} the fields that state what the journey covered
 */
function counted() {
	const unsaid = t('nextfleet', 'Enter the counter at the end, or the distance.')
	if (knows.value === 'distance') {
		const covered = whole(distance, t('nextfleet', 'That is not a distance.'))
		if (covered === null) {
			throw new Error(unsaid)
		}
		return { distance: covered }
	}

	const start = whole(startOdo, t('nextfleet', 'That is not a counter reading.'))
	const end = whole(endOdo, t('nextfleet', 'That is not a counter reading.'))
	if (end === null) {
		throw new Error(unsaid)
	}
	if (start !== null && end < start) {
		throw new Error(t('nextfleet', 'The counter at the end is below the start.'))
	}

	return omitted({ start_odo: start, end_odo: end })
}

/**
 * A number as somebody typed it. One nobody can read is asked about here, saving a round trip that
 * would come back in the server's words. What an empty field means is the caller's to decide.
 *
 * @param {import('vue').Ref<string>} input - the field
 * @param {string} complaint - what to say when it cannot be read
 * @return {number|null} the number, or null for an empty field
 * @throws {Error} when the field says something that is not a number
 */
function whole(input, complaint) {
	if (input.value.trim() === '') {
		return null
	}

	const number = parseWhole(input.value)
	if (number === null) {
		throw new Error(complaint)
	}

	return number
}

/**
 * @template T
 * @param {Record<string, T|null>} fields - the values, as far as they were typed
 * @return {Record<string, T>} the ones that were - an absent field and an empty one are the
 *   same fact to the server, and leaving it out says so without the client asserting a null
 */
function omitted(fields) {
	return Object.fromEntries(Object.entries(fields).filter(([, value]) => value !== null))
}

/**
 * One moment of an entry. A cleared or half-typed date field leaves the picker holding null or an
 * invalid date, and an entry no timeline can place is said in the sheet's own words.
 *
 * @param {Date|null} moment - what a picker holds
 * @param {string} complaint - what to say when it holds none
 * @return {Date} that moment
 * @throws {Error} when the field holds no moment at all
 */
function stated(moment, complaint) {
	if (!(moment instanceof Date) || Number.isNaN(moment.getTime())) {
		throw new Error(complaint)
	}

	return moment
}

/**
 * @param {Date} moment - what a picker holds
 * @return {number} the instant, in seconds
 */
function seconds(moment) {
	return Math.floor(moment.getTime() / 1000)
}

/**
 * @param {Date} moment - what a picker holds
 * @return {number} the UTC offset that moment is at, in minutes - the offset of the moment itself
 *   and not of now, so a trip entered in July and dated in January is stated as it was driven
 */
function offset(moment) {
	return -moment.getTimezoneOffset()
}

/**
 * @param {'main'|'second'} chain - the kilometres, or the engine hours beside them
 * @param {Record<string, any>} [vehicle] - the vehicle as read; the prop unless one was read since
 * @return {string} that counter as a field holds it, or nothing when it was never read
 */
function standing(chain, vehicle = props.vehicle) {
	const value = chain === 'second' ? vehicle.second_value : vehicle.odo_value

	return value === null || value === undefined ? '' : String(value)
}

/**
 * The other chain, prefilled as it stands. What was typed for the first is a number on the wrong
 * counter, so it goes - unless the Entry is being corrected, where moving it is the correction.
 *
 * @param {'main'|'second'} chain - the counter the person now says they read
 */
function readOther(chain) {
	reads.value = chain
	if (!editing) {
		counter.value = filled.counter = standing(chain)
	}
}

/**
 * The fields, as the Entry the sheet was opened on states them - each as a field holds it, so a
 * save that changed nothing writes back what was read.
 *
 * @param {import('../services/api.js').Entry} entry - the timeline row
 */
function seed(entry) {
	const row = /** @type {any} */ (entry)[entry.type]
	const at = new Date(entry.occurred_at * 1000)

	if (entry.type === 'trip') {
		departure.value = at
		arrival.value = new Date(row.ended_at * 1000)
		knows.value = row.distance === null ? 'counter' : 'distance'
		startOdo.value = text(row.start_odo)
		endOdo.value = text(row.end_odo)
		distance.value = text(row.distance)
		fromLabel.value = text(row.from_label)
		toLabel.value = text(row.to_label)
		purpose.value = text(row.purpose)
		partner.value = text(row.partner)
		costCentre.value = row.cost_centre_uuid ?? null
		category.value = categories.value.find((one) => one.id === row.category) ?? category.value
		return
	}
	if (entry.type === 'odometer') {
		reads.value = row.counter
		counter.value = String(row.value)
		return
	}

	costAt.value = at
	vatRate.value = decimalText(row.vat_rate, 2)
	entryOdo.value = text(row.odo)
	entrySecond.value = text(row.second_odo)
	notes.value = text(row.notes)
	costCentre.value = row.cost_centre_uuid ?? null
	if (entry.type === 'energy') {
		// An energy the vehicle no longer names is still what was filled (the row is flagged for
		// it), so it is kept rather than swapped for one the dropdown offers.
		energy.value = energies.value.find((one) => one.id === row.energy) ?? { id: row.energy, label: energyWord(row.energy) }
		amount.value = decimalText(row.amount, 3)
		total.value = decimalText(row.total, 2)
		// Held as if prefilled, so it is sent only when changed: a price the server derived from
		// the total is derived again from a corrected one rather than contradicting it.
		unitPrice.value = prefilledPrice.value = decimalText(row.unit_price, 3)
		fullTank.value = row.full_tank
		missedPrevious.value = row.missed_previous
		station.value = text(row.station)
		where.value = text(row.location_kind)
		isDc.value = row.is_dc
	} else if (entry.type === 'maintenance') {
		title.value = row.title
		cost.value = decimalText(row.cost, 2)
		workType.value = workTypes.value.find((one) => one.id === row.type) ?? null
		vendor.value = text(row.vendor)
	} else {
		spent.value = decimalText(row.amount, 2)
		spentOn.value = spentOns.value.find((one) => one.id === row.category) ?? null
	}
}

// Seeding a cost's moment is a change the prefill watch sees, so an edit is asked for its
// completions - stations, vendors - like a new entry is.
if (props.entry !== null) {
	seed(props.entry)
}

/**
 * The Entry as the sheet opened on it, as its update takes it: what the toast's undo writes back
 * (store.wrote()). A fill-up's price goes too, which an edit leaves the server to derive. None for
 * an Entry stored in a shape the sheet would refuse to send - a trip with neither counter nor
 * distance - so its save offers no way back rather than one that fails.
 *
 * @return {Record<string, unknown>|null} the fields, or none
 */
function asOpened() {
	try {
		const fields = fieldsOfKind()
		return kind.value === 'energy' && held.value.unit_price !== null ? { ...fields, unit_price: held.value.unit_price } : fields
	} catch {
		return null
	}
}
let before = editing ? asOpened() : null

// The handover's counters are the claim gap detection measures, made by the driver at the car, so
// a booking's trip is the one new trip that opens with them filled in.
const draft = props.booking?.trip_draft
if (draft) {
	departure.value = new Date(draft.started_at * 1000)
	arrival.value = new Date(draft.ended_at * 1000)
	startOdo.value = text(draft.start_odo)
	endOdo.value = text(draft.end_odo)
	purpose.value = text(draft.purpose)
}

/** The fields that hold a number in one of the vehicle's units. */
const MEASURES = { startOdo, endOdo, distance, counter, entryOdo, amount, unitPrice }
/**
 * What each of MEASURES holds as the sheet filled it in. A field that still holds it is no number
 * anyone typed, so after a unit change refill() puts the server's new number in its place.
 *
 * @type {Record<string, string>}
 */
const filled = Object.fromEntries(Object.entries(MEASURES).map(([name, input]) => [name, input.value]))

/**
 * @param {Record<string, string>} now - the fields, as the server now states them
 */
function refill(now) {
	for (const [name, value] of Object.entries(now)) {
		if (MEASURES[name].value === filled[name]) {
			MEASURES[name].value = value
			if (name === 'unitPrice') {
				prefilledPrice.value = value
			}
		}
		filled[name] = value
	}
}

/**
 * @param {Record<string, any>} row - the Entry, as the server now holds it
 * @return {Record<string, string>} its numbers in a unit, as seed() puts them in the fields
 */
function measuresOf(row) {
	return {
		trip: () => ({ startOdo: text(row.start_odo), endOdo: text(row.end_odo), distance: text(row.distance) }),
		odometer: () => ({ counter: String(row.value) }),
		energy: () => ({ entryOdo: text(row.odo), amount: decimalText(row.amount, 3), unitPrice: decimalText(row.unit_price, 3) }),
		maintenance: () => ({ entryOdo: text(row.odo) }),
		expense: () => ({}),
	}[kind.value]()
}

/**
 * @param {unknown} value - a column as the API stated it
 * @return {string} it as a field holds it; an absent column is an empty field
 */
function text(value) {
	return value === null || value === undefined ? '' : String(value)
}

/**
 * @param {number|null|undefined} value - an integer column
 * @param {number} places - how many decimals the column keeps
 * @return {string} it as a decimal field holds it, or nothing
 */
function decimalText(value, places) {
	return value === null || value === undefined ? '' : formatDecimal(value, places)
}

/**
 * Carries the `.stop` for the Escape that dismisses a native date picker. The browser closes the
 * picker but still delivers the keydown to the input, which would close the sheet over everything
 * typed (src/components/VehicleSheet.vue).
 */
function keepPicker() {}

/** A sheet that is mid-save has values nobody has an answer for yet, so it does not close. */
function requestClose() {
	if (!saving.value) {
		emit('close')
	}
}
</script>

<template>
	<NcDialog :name="entry === null ? t('nextfleet', 'New entry') : t('nextfleet', 'Edit entry')"
		:open="true"
		:size="kind === 'odometer' ? 'small' : 'normal'"
		@update:open="requestClose">
		<!-- NcDialog's Escape is a useHotKey, which skips keystrokes aimed at a text field, and the
		     sheet opens with the caret in one. Caught here, the key keeps the mid-save guard. An
		     open NcSelect stops it first, so its dropdown still closes on its own. -->
		<div class="sheet"
			:class="{ 'sheet--roomy': kind !== 'odometer' }"
			@keydown.esc.stop="requestClose">
			<NcNoteCard v-if="note"
				class="sheet__wide"
				:type="note.type"
				:text="note.text" />

			<!-- A fill-up does not become an expense. A booking's is a trip, a receipt's the
			     cost it was logged as. -->
			<NcRadioGroup v-if="entry === null && booking === null && receipt === null"
				v-model="kind"
				class="sheet__wide"
				:label="t('nextfleet', 'Entry type')"
				:description="energies.length > 0 ? undefined : t('nextfleet', 'Choose the energy this vehicle takes under Edit vehicle first.')">
				<NcRadioGroupButton value="trip"
					:label="t('nextfleet', 'Trip')"
					:disabled="saving" />
				<!-- Shown though it cannot be taken, so the way to a first fill-up is on screen. -->
				<NcRadioGroupButton value="energy"
					:label="t('nextfleet', 'Energy')"
					:disabled="saving || energies.length === 0" />
				<NcRadioGroupButton value="maintenance"
					:label="t('nextfleet', 'Maintenance')"
					:disabled="saving" />
				<NcRadioGroupButton value="odometer"
					:label="t('nextfleet', 'Odometer')"
					:disabled="saving" />
				<NcRadioGroupButton value="expense"
					:label="t('nextfleet', 'Expense')"
					:disabled="saving" />
			</NcRadioGroup>

			<template v-if="kind === 'trip'">
				<NcDateTimePickerNative v-model="departure"
					type="datetime-local"
					:label="t('nextfleet', 'Departure')"
					:disabled="saving"
					@keydown.esc.stop="keepPicker" />
				<NcDateTimePickerNative v-model="arrival"
					type="datetime-local"
					:label="t('nextfleet', 'Arrival')"
					:disabled="saving"
					@keydown.esc.stop="keepPicker" />

				<NcRadioGroup v-model="knows"
					class="sheet__wide"
					:label="t('nextfleet', 'Counter or distance')">
					<NcRadioGroupButton value="counter"
						:label="t('nextfleet', 'Counter')"
						:disabled="saving" />
					<NcRadioGroupButton value="distance"
						:label="t('nextfleet', 'Distance')"
						:disabled="saving" />
				</NcRadioGroup>

				<!-- Whole kilometres or hours: a comma or a point groups thousands, as the app
				     writes them (docs/ui.md#languages). -->
				<template v-if="knows === 'counter'">
					<!-- The hint stays with its field in a phone's single column. -->
					<div class="sheet__field">
						<NcTextField v-model="startOdo"
							:label="tripCounters.start_odo"
							:disabled="saving"
							inputmode="numeric" />
						<p v-if="ownNewTrip && typeof last?.end_odo === 'number'" class="sheet__last">
							{{ t('nextfleet', 'Last trip ended at {counter}', { counter: formatCount(last.end_odo) }) }}
							<NcButton variant="tertiary"
								:disabled="saving"
								@click="startWhereLastEnded">
								{{ t('nextfleet', 'Use it') }}
							</NcButton>
						</p>
					</div>
					<NcTextField v-model="endOdo"
						:label="tripCounters.end_odo"
						:disabled="saving"
						inputmode="numeric"
						autofocus />
				</template>
				<NcTextField v-else
					v-model="distance"
					:label="t('nextfleet', 'Distance')"
					:disabled="saving"
					inputmode="numeric"
					autofocus />

				<NcSelect v-model="category"
					:options="categories"
					:input-label="t('nextfleet', 'Category')"
					:disabled="saving"
					:clearable="false"
					:searchable="false"
					:calculate-position="placeDropdown"
					label="label" />
				<NcTextField v-model="purpose"
					:label="t('nextfleet', 'Purpose')"
					:disabled="saving"
					:list="purposeList" />
				<datalist :id="purposeList">
					<option v-for="word in tripWords.purposes" :key="word" :value="word" />
				</datalist>
				<!-- Both ends of the route share one list: where a trip ended is where the next sets off. -->
				<NcTextField v-model="fromLabel"
					:label="t('nextfleet', 'Starting point')"
					:disabled="saving"
					:list="placeList" />
				<NcTextField v-model="toLabel"
					:label="t('nextfleet', 'Destination')"
					:disabled="saving"
					:list="placeList" />
				<datalist :id="placeList">
					<option v-for="place in tripWords.places" :key="place" :value="place" />
				</datalist>
				<NcTextField v-model="partner"
					class="sheet__wide"
					:label="t('nextfleet', 'Business partner')"
					:disabled="saving"
					:list="partnerList" />
				<datalist :id="partnerList">
					<option v-for="word in tripWords.partners" :key="word" :value="word" />
				</datalist>
			</template>

			<template v-else-if="kind === 'energy'">
				<NcSelect v-model="energy"
					:options="energies"
					:input-label="t('nextfleet', 'Energy')"
					:disabled="saving"
					:clearable="false"
					:searchable="false"
					:calculate-position="placeDropdown"
					label="label" />
				<NcDateTimePickerNative v-model="costAt"
					type="datetime-local"
					:label="t('nextfleet', 'Date')"
					:disabled="saving"
					@keydown.esc.stop="keepPicker" />

				<!-- A comma or a point is the decimal mark here, unlike in a counter field
				     (src/utils/format.js). -->
				<NcTextField v-model="amount"
					:label="amountLabel"
					:disabled="saving"
					inputmode="decimal"
					autofocus />
				<NcTextField v-model="total"
					:label="t('nextfleet', 'Total price')"
					:helper-text="moneySaved(total, vehicle.currency)"
					:disabled="saving"
					inputmode="decimal" />
				<!-- After the money: pump and receipt are read first, the dashboard last. -->
				<NcTextField v-model="entryOdo"
					:label="t('nextfleet', 'Counter reading')"
					:helper-text="entryOdo.trim() === '' ? consumptionNeeds : ''"
					:disabled="saving"
					inputmode="numeric" />
				<NcTextField v-if="twoCounters"
					v-model="entrySecond"
					:label="t('nextfleet', 'Engine hours')"
					:disabled="saving"
					inputmode="numeric" />
				<NcTextField v-model="station"
					:label="t('nextfleet', 'Station')"
					:disabled="saving"
					:list="stationList" />
				<datalist :id="stationList">
					<option v-for="name in stations" :key="name" :value="name" />
				</datalist>
				<NcTextField v-model="unitPrice"
					:label="priceLabel"
					:disabled="saving"
					inputmode="decimal" />
				<!-- Clearable to "not stated", which is not zero (docs/architecture.md#data-model). -->
				<NcTextField v-model="vatRate"
					:label="t('nextfleet', 'VAT rate (%)')"
					:disabled="saving"
					inputmode="decimal" />

				<template v-if="electric">
					<NcRadioGroup v-model="where"
						class="sheet__wide"
						:label="t('nextfleet', 'Where')">
						<NcRadioGroupButton value="home"
							:label="t('nextfleet', 'Home')"
							:disabled="saving" />
						<NcRadioGroupButton value="public"
							:label="t('nextfleet', 'Public')"
							:disabled="saving" />
					</NcRadioGroup>
					<!-- Direct current only at a public charger: no wall box delivers it. -->
					<NcFormBoxSwitch v-if="where === 'public'"
						v-model="isDc"
						class="sheet__wide"
						:label="t('nextfleet', 'DC fast charging')"
						:disabled="saving" />
				</template>

				<NcFormBoxSwitch v-model="fullTank"
					class="sheet__wide"
					:label="electric ? t('nextfleet', 'Charged to full') : t('nextfleet', 'Full tank')"
					:disabled="saving" />
				<NcFormBoxSwitch v-model="missedPrevious"
					class="sheet__wide"
					:label="t('nextfleet', 'Missed the previous one')"
					:description="t('nextfleet', 'A fill-up went unrecorded before this one.')"
					:disabled="saving" />
			</template>

			<template v-else-if="kind === 'maintenance'">
				<NcTextField v-model="title"
					:label="t('nextfleet', 'Title')"
					:disabled="saving"
					autofocus />
				<NcTextField v-model="cost"
					:label="t('nextfleet', 'Cost')"
					:helper-text="moneySaved(cost, vehicle.currency)"
					:disabled="saving"
					inputmode="decimal" />
				<NcSelect v-model="workType"
					:options="workTypes"
					:input-label="t('nextfleet', 'Type')"
					:disabled="saving"
					:searchable="false"
					:calculate-position="placeDropdown"
					label="label" />
				<NcDateTimePickerNative v-model="costAt"
					type="datetime-local"
					:label="t('nextfleet', 'Date')"
					:disabled="saving"
					@keydown.esc.stop="keepPicker" />
				<NcTextField v-model="vendor"
					:label="t('nextfleet', 'Vendor')"
					:disabled="saving"
					:list="vendorList" />
				<datalist :id="vendorList">
					<option v-for="name in vendors" :key="name" :value="name" />
				</datalist>
				<!-- Clearable to "not stated", as on a fill-up. -->
				<NcTextField v-model="vatRate"
					:label="t('nextfleet', 'VAT rate (%)')"
					:disabled="saving"
					inputmode="decimal" />
				<NcTextField v-model="entryOdo"
					:label="t('nextfleet', 'Counter reading')"
					:disabled="saving"
					inputmode="numeric" />
				<NcTextField v-if="twoCounters"
					v-model="entrySecond"
					:label="t('nextfleet', 'Engine hours')"
					:disabled="saving"
					inputmode="numeric" />
				<NcTextArea v-model="notes"
					class="sheet__wide"
					:label="t('nextfleet', 'Notes')"
					:disabled="saving" />
				<!-- One reminder or none: a record is one piece of work, and closes one occurrence. -->
				<div v-if="closable.length > 0"
					class="sheet__wide sheet__closes"
					role="group"
					:aria-labelledby="closesLabel">
					<span :id="closesLabel" class="sheet__closes-label">{{ t('nextfleet', 'Closes reminder') }}</span>
					<NcButton v-for="one in closable"
						:key="one.uuid"
						:pressed="closing === one.uuid"
						:disabled="saving"
						@update:pressed="pick(one.uuid, $event)">
						{{ reminderTitle(one) }}
					</NcButton>
				</div>
			</template>

			<template v-else-if="kind === 'expense'">
				<NcTextField v-model="spent"
					:label="t('nextfleet', 'Amount')"
					:helper-text="moneySaved(spent, vehicle.currency)"
					:disabled="saving"
					inputmode="decimal"
					autofocus />
				<NcSelect v-model="spentOn"
					:options="spentOns"
					:input-label="t('nextfleet', 'Category')"
					:disabled="saving"
					:searchable="false"
					:calculate-position="placeDropdown"
					label="label" />
				<NcDateTimePickerNative v-model="costAt"
					type="datetime-local"
					:label="t('nextfleet', 'Date')"
					:disabled="saving"
					@keydown.esc.stop="keepPicker" />
				<!-- Clearable to "not stated", as on a fill-up. -->
				<NcTextField v-model="vatRate"
					:label="t('nextfleet', 'VAT rate (%)')"
					:disabled="saving"
					inputmode="decimal" />
				<NcTextArea v-model="notes"
					class="sheet__wide"
					:label="t('nextfleet', 'Notes')"
					:disabled="saving" />
			</template>

			<template v-else>
				<NcRadioGroup v-if="twoCounters"
					:model-value="reads"
					:label="t('nextfleet', 'Which counter')"
					@update:model-value="readOther">
					<NcRadioGroupButton value="main"
						:label="counterUnitWord(vehicle.odo_unit)"
						:disabled="saving" />
					<NcRadioGroupButton value="second"
						:label="t('nextfleet', 'Engine hours')"
						:disabled="saving" />
				</NcRadioGroup>
				<NcTextField v-model="counter"
					:label="t('nextfleet', 'Counter reading')"
					:disabled="saving"
					inputmode="numeric"
					autofocus />
			</template>

			<!-- Last of a trip's or a cost's fields: most entries keep the vehicle's default. -->
			<NcSelect v-if="offersCentres"
				:model-value="centreChoice"
				class="sheet__wide"
				:options="centreChoices"
				searchable
				:input-label="t('nextfleet', 'Cost centre')"
				:disabled="saving"
				label="label"
				:calculate-position="placeDropdown"
				@update:model-value="pickCentre" />
		</div>

		<template #actions>
			<NcButton v-if="entry !== null && may(entry, 'delete')"
				variant="error"
				:disabled="saving"
				@click="remove">
				{{ removal }}
			</NcButton>
			<NcButton :disabled="saving" @click="requestClose">
				{{ t('nextfleet', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary" :disabled="saving" @click="save">
				{{ action }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<style scoped>
.sheet {
	display: grid;
	/* Not `auto`: that column grows to the widest row, and the sheet then clips its right edge. */
	grid-template-columns: minmax(0, 1fr);
	gap: calc(var(--default-grid-baseline) * 2);
}

/* Five entry types are wider than a phone, and NcRadioGroup's row does not wrap
   (src/components/Timeline.vue). */
.sheet :deep([class*='ncFormBox_row']) {
	flex-wrap: wrap;
}

.sheet__closes {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
}

.sheet__closes-label {
	flex: 1 0 100%;
	color: var(--color-text-maxcontrast);
}

.sheet__last {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: var(--default-grid-baseline);
	color: var(--color-text-maxcontrast);
}

/* One column on a phone; two once there is room, so a trip is not ten screens. */
@media (min-width: 480px) {
	.sheet--roomy {
		grid-template-columns: repeat(2, minmax(0, 1fr));
	}

	.sheet--roomy .sheet__wide {
		grid-column: 1 / -1;
	}
}
</style>
