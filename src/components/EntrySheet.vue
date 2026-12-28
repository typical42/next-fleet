<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { computed, ref, shallowRef, watch } from 'vue'

import EnergyFields from './entry/EnergyFields.vue'
import ExpenseFields from './entry/ExpenseFields.vue'
import MaintenanceFields from './entry/MaintenanceFields.vue'
import OdometerFields from './entry/OdometerFields.vue'
import TripFields from './entry/TripFields.vue'
import { text } from './entry/fields.js'
import { useCostFields } from './entry/useCostFields.js'
import { useEnergyFields } from './entry/useEnergyFields.js'
import { useExpenseFields } from './entry/useExpenseFields.js'
import { useMaintenanceFields } from './entry/useMaintenanceFields.js'
import { useOdometerFields } from './entry/useOdometerFields.js'
import { useTripFields } from './entry/useTripFields.js'
import { BookingConflictError, ConflictError, NotFoundError, RefusedError, UnitsChangedError, listBookings, listCostCentres, readEntry } from '../services/api.js'
import { useVehiclesStore } from '../store/index.js'
import { may } from '../utils/access.js'
import { centreOptions } from '../utils/costCentres.js'
import { failureWords } from '../utils/failures.js'
import { t } from '../utils/l10n.js'
import { placeDropdown } from '../utils/dropdown.js'
import { retriedCreate, retriedEdit } from '../utils/retried.js'
import { shownUnits } from '../utils/units.js'

const props = defineProps({
	/** @type {import('vue').PropType<import('../services/api.types.js').Vehicle>} */
	vehicle: { type: Object, required: true },
	/**
	 * The timeline row the sheet edits, or null for a new entry. Read once, when the sheet opens.
	 *
	 * @type {import('vue').PropType<import('../services/api.types.js').Entry|null>}
	 */
	entry: { type: Object, default: null },
	/** The uuid of a reminder a new Maintenance Record is to close: "Done" in the due banner. */
	closes: { type: String, default: null },
	/**
	 * A returned booking whose trip this is: the sheet opens on its `trip_draft` and ties the trip
	 * to it (docs/ui.md#the-bookings-section).
	 *
	 * @type {import('vue').PropType<import('../services/api.types.js').Booking|null>}
	 */
	booking: { type: Object, default: null },
	/**
	 * A file from the inbox this new cost is logged from: the sheet opens on that kind, dated when
	 * the file was saved, and stays it, since only a cost takes a receipt
	 * (docs/ui.md#the-inbox-screen).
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
 * The vehicle as the sheet opened on it, whose units go with the write and name the fields: the
 * store may swap the prop meanwhile. Replaced only by the read after the server said the units
 * changed.
 */
const shown = shallowRef(props.vehicle)
/** The server refused the numbers because the vehicle's units changed since they were shown. */
const unitsMoved = ref(false)

/**
 * What each kind's fields that count in a unit held as the sheet filled them in, by name; taken
 * when the sheet has opened (see the start-up below), and kept by refill(). The kinds write it
 * too, where the sheet fills a field in later: useTripFields' startWhereLastEnded() and
 * useOdometerFields' readOther().
 *
 * @type {import('./entry/fields.js').Filled}
 */
const filled = {}

// Named before it is sent, so a retry after a lost answer is that Entry again, not a second one
// (docs/api.md#retried-creates). Each kind is its own table: after a lost answer the kind stays,
// or a retry would write a second Entry beside the one the lost try may have written.
const creation = retriedCreate()
// And an edit retried after a lost answer is refused by the token its own lost try moved.
const edition = retriedEdit()

// Each kind keeps its own fields. The costs share theirs, so a switch between two costs keeps
// what they have in common. Every kind is built at once: what was typed survives a switch of kind.
const twoCounters = computed(() => Boolean(props.vehicle.second_unit))
const costs = useCostFields({ props, editing, twoCounters })
const maintenance = useMaintenanceFields({ props, kind, editing, costs })
const trip = useTripFields({ props, shown, kind, editing, filled })
const odometer = useOdometerFields({ props, editing, held, filled, twoCounters, unsure: creation.unsure })
const energy = useEnergyFields({ props, shown, editing, held, costs })
const expense = useExpenseFields({ props, costs })
const KINDS = { trip, odometer, energy, maintenance, expense }
const COSTS = { energy, maintenance, expense }

// The cost centre a trip or a cost counts to, of the vehicle owner's list (docs/api.md#cost-centres).
// Asked only where the owner uses cost centres, and kept across a switch of kind like the moment. A
// new entry starts on the vehicle's default, a booking's trip on its draft's.
const usesCentres = props.vehicle.uses_cost_centres === true
const offersCentres = computed(() => usesCentres && kind.value !== 'odometer')
const costCentre = ref(props.booking?.trip_draft?.cost_centre_uuid ?? props.vehicle.cost_centre_uuid ?? null)
/** Every cost-centre list the session reads; null until read. @type {import('vue').Ref<import('../services/api.types.js').CostCentre[]|null>} */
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

const saving = ref(false)
const failure = ref('')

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
const refusal = computed(() => {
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

// A refusal of the edit that carries a correction leaves the row the retry answered standing:
// closing the sheet now leaves that Entry, not nothing.
const note = computed(() => {
	const said = refusal.value
	if (said === null || editing || !creation.behind.value) {
		return said
	}

	return { ...said, text: `${said.text} ${t('nextfleet', 'This entry is saved already, without your last changes.')}` }
})

/** What each kind's create is in the store; an edit is one write for every kind. */
const CREATES = { trip: store.createTrip, energy: store.createEnergy, maintenance: store.createMaintenance, odometer: store.createReading, expense: store.createExpense }

/**
 * The kind, as the chooser sets it. Refused while the lost try's kind is the one its row has.
 *
 * @param {string} chosen - the kind picked
 */
function choose(chosen) {
	if (!creation.unsure.value) {
		kind.value = chosen
	}
}

const kindHeld = computed(() => saving.value || creation.unsure.value)
const kindNote = computed(() => {
	if (creation.unsure.value) {
		return t('nextfleet', 'The last save may have gone through, so the entry type stays until a save succeeds.')
	}

	return energy.energies.value.length > 0 ? undefined : t('nextfleet', 'Choose the energy this vehicle takes under Edit vehicle first.')
})

/**
 * Records what the sheet is on, or rewrites the Entry it was opened on.
 */
function save() {
	return attempt(async () => {
		// First, as a trip's hidden start and a fill-up's price are weighed against the row it is
		// written over.
		const against = await current()
		const typed = fieldsOfKind()
		const measured = measuredIn(typed)
		const fields = { ...typed, ...shownUnits(shown.value, measured) }
		// Closing a reminder moves its due, though no counter was typed. An edit that drops a value in
		// a unit, a fill-up turned electric, changes it as much as one that types it. So may a try
		// whose answer was lost, which may have written one; the cost is one undo.
		const inUnits = measured.length > 0 || typed.closes !== undefined || creation.unsure.value
			|| (editing && measuredIn(stated(held.value)).length > 0)
		if (against !== null) {
			const written = await store.revise(props.vehicle.uuid, kind.value, against, fields, edition)
			// The way back counts in the units it was read in, so a unit change since refuses it.
			store.wrote(props.vehicle.uuid, kind.value, written, before && { ...before, ...shownUnits(shown.value, measuredIn(before)) }, inUnits)
			return undefined
		}

		const created = await creation.send(
			fields,
			(sent) => CREATES[kind.value](props.vehicle.uuid, sent),
			(row, corrected) => store.revise(props.vehicle.uuid, kind.value, row, corrected),
		)
		store.wrote(props.vehicle.uuid, kind.value, created, null, inUnits)
		if (kind.value === 'maintenance') {
			store.offerReady(props.vehicle.uuid)
		}
		return created
	}, 'save')
}

/**
 * What the sheet holds, as the write of its kind takes it. An Odometer Entry counts to no cost
 * centre.
 *
 * @param {boolean} whole - also what an edit leaves to the server where nobody changed it: the
 *   way back names it (useEnergyFields())
 * @return {Record<string, unknown>} the fields
 * @throws {Error} when a field cannot be read
 */
function fieldsOfKind(whole = false) {
	const typed = KINDS[kind.value].fields(whole)

	return kind.value === 'odometer' ? typed : { ...typed, ...centred() }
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

/**
 * A stored row as measuredIn() reads a write: a column it holds nothing in is left out, as a
 * write leaves out a field nobody filled.
 *
 * @param {Record<string, unknown>} row - the Entry as read
 * @return {Record<string, unknown>} its columns that hold a value
 */
function stated(row) {
	return Object.fromEntries(Object.entries(row).filter(([, value]) => value !== null))
}

/**
 * Nothing asks "are you sure?": the way back is the undo toast
 * (docs/ui.md#the-entry-sheet-in-detail).
 */
function remove() {
	return attempt(async () => {
		await store.deleteEntry(props.vehicle.uuid, kind.value, await current())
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
		} else if (error instanceof BookingConflictError) {
			// The row offered the trip, so the booking moved on meanwhile, in another tab or by a manager.
			failure.value = error.booking.state === 'returned'
				? t('nextfleet', 'This booking was logged as a trip already.')
				: t('nextfleet', 'The car is not back under this booking, so its trip cannot be logged yet.')
		} else if (error instanceof RefusedError && REFUSALS[error.reason]) {
			failure.value = REFUSALS[error.reason]
		} else if (error instanceof NotFoundError && editing) {
			// Or its vehicle, which the route names too: rarer, and the timeline shows it on its next read.
			failure.value = t('nextfleet', 'This entry was deleted somewhere else.')
		} else {
			failure.value = failureWords(error)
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
 * A read that fails leaves the old units with the old numbers, so the next save is refused for
 * them again.
 */
async function reread() {
	before = null
	const vehicle = await store.refresh(props.vehicle.uuid)
	if (vehicle === null) {
		return
	}
	try {
		if (editing) {
			held.value = (await readEntry(props.vehicle.uuid, kind.value, held.value.uuid))[kind.value]
			refill(KINDS[kind.value].measuresOf(held.value))
		} else if (draft) {
			const again = (await listBookings(props.vehicle.uuid, { from: draft.started_at }))
				.find((one) => one.uuid === props.booking.uuid)?.trip_draft
			if (!again) {
				// A returned booking loses its draft only to the trip that logs it.
				failure.value = t('nextfleet', 'This booking was logged as a trip already.')
				return
			}
			refill({ startOdo: text(again.start_odo), endOdo: text(again.end_odo) })
		} else {
			const last = await trip.lastAgain()
			refill(odometer.measuresOn(vehicle))
			refill(last)
		}
		shown.value = vehicle
		// It answers in the units read again, and refuses nothing.
		await prefill()
	} catch {
		// See above.
	}
}

/**
 * The Entry the next write is checked against. After a refused one it is read back first, so what
 * is on screen goes out under the current token (docs/ui.md#the-entry-sheet-in-detail).
 *
 * A new Entry has nothing to read back (docs/ui.md#the-entry-sheet-in-detail).
 *
 * @return {Promise<{uuid: string, updated_at: number}|null>} the Entry as the server now holds it, or null for a new one
 */
async function current() {
	if (refused.value !== null && held.value !== null) {
		held.value = (await readEntry(props.vehicle.uuid, kind.value, held.value.uuid))[kind.value]
		// What is on screen goes out as shown; a number the sheet hides is nobody's choice here, so
		// it goes out as read back unless typed before it was hidden. Only a trip hides one it sends.
		if (kind.value === 'trip') {
			refill(trip.hiddenOf(held.value))
		}
	}
	refused.value = null

	return held.value
}

/** Asks the server what to prefill the cost the sheet is on with (useCostFields()). */
function prefill() {
	return costs.prefill(COSTS[kind.value]?.prefill)
}

// The expense's category too, which its prefill asks about (useExpenseFields()). At once as
// well, for a sheet that opens on a cost: from a receipt, or closing a reminder.
watch([kind, costs.costAt, expense.spentOn], prefill, { immediate: true })

/**
 * The fields, as the Entry the sheet was opened on states them - each as a field holds it, so a
 * save that changed nothing writes back what was read.
 *
 * @param {import('../services/api.types.js').Entry} entry - the timeline row
 */
function seed(entry) {
	const row = /** @type {any} */ (entry)[entry.type]
	KINDS[entry.type].seed(row, { at: entry.occurred_at, off: entry.occurred_at_off, tz: entry.occurred_at_tz ?? null })
	if (entry.type !== 'odometer') {
		costCentre.value = row.cost_centre_uuid ?? null
	}
}

/**
 * The Entry as the sheet opened on it, as its update takes it: what the toast's undo writes back
 * (store.wrote()). None for an Entry stored in a shape the sheet would refuse to send - a trip
 * with neither counter nor distance - so its save offers no way back rather than one that fails.
 *
 * @return {Record<string, unknown>|null} the fields, or none
 */
function asOpened() {
	try {
		return fieldsOfKind(true)
	} catch {
		return null
	}
}

/** The fields that hold a number in one of the vehicle's units, by name. */
const MEASURES = { ...trip.measures, ...odometer.measures, ...energy.measures, ...maintenance.measures, ...expense.measures }

/**
 * @param {Record<string, string>} now - the fields, as the server now states them
 */
function refill(now) {
	for (const [name, value] of Object.entries(now)) {
		if (MEASURES[name].value === filled[name]) {
			MEASURES[name].value = value
			if (name === 'unitPrice') {
				energy.prefilledPrice.value = value
			}
		}
		filled[name] = value
	}
}

// The handover's counters, if this is a booking's trip.
const draft = props.booking?.trip_draft

/** The Entry as the sheet opened on it, for the way back; null for a new one or after a reread. */
let before = null

// Start-up, in this order. The watches above have asked once already: seeding a cost's moment is a
// change the prefill watch sees, so an edit is asked for its completions - stations, vendors - like
// a new entry is. The way back is what the seeded fields send. A booking's trip opens on its draft.
// Last, what the fields now hold is what the sheet filled in.
if (props.entry !== null) {
	seed(props.entry)
	before = asOpened()
}
if (draft) {
	trip.openOn(draft)
}
for (const [name, input] of Object.entries(MEASURES)) {
	filled[name] = input.value
}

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
				:model-value="kind"
				class="sheet__wide"
				:label="t('nextfleet', 'Entry type')"
				:description="kindNote"
				@update:model-value="choose">
				<NcRadioGroupButton value="trip"
					:label="t('nextfleet', 'Trip')"
					:disabled="kindHeld" />
				<!-- Shown though it cannot be taken, so the way to a first fill-up is on screen. -->
				<NcRadioGroupButton value="energy"
					:label="t('nextfleet', 'Energy')"
					:disabled="kindHeld || energy.energies.value.length === 0" />
				<NcRadioGroupButton value="maintenance"
					:label="t('nextfleet', 'Maintenance')"
					:disabled="kindHeld" />
				<NcRadioGroupButton value="odometer"
					:label="t('nextfleet', 'Odometer')"
					:disabled="kindHeld" />
				<NcRadioGroupButton value="expense"
					:label="t('nextfleet', 'Expense')"
					:disabled="kindHeld" />
			</NcRadioGroup>

			<TripFields v-if="kind === 'trip'"
				:fields="trip"
				:saving="saving" />
			<EnergyFields v-else-if="kind === 'energy'"
				:fields="energy"
				:costs="costs"
				:vehicle="vehicle"
				:saving="saving" />
			<MaintenanceFields v-else-if="kind === 'maintenance'"
				:fields="maintenance"
				:costs="costs"
				:vehicle="vehicle"
				:saving="saving" />
			<ExpenseFields v-else-if="kind === 'expense'"
				:fields="expense"
				:costs="costs"
				:vehicle="vehicle"
				:saving="saving" />
			<OdometerFields v-else
				:fields="odometer"
				:vehicle="shown"
				:saving="saving" />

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

/* One column on a phone; two once there is room, so a trip is not ten screens. The kinds' fields
   are their own components, so their wide rows are reached through :deep(). */
@media (min-width: 480px) {
	.sheet--roomy {
		grid-template-columns: repeat(2, minmax(0, 1fr));
	}

	.sheet--roomy :deep(.sheet__wide) {
		grid-column: 1 / -1;
	}
}
</style>
