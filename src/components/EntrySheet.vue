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
import { BookingConflictError, ConflictError, RefusedError, UnitsChangedError, listBookings, listCostCentres, readEntry } from '../services/api.js'
import { useVehiclesStore } from '../store/index.js'
import { may } from '../utils/access.js'
import { centreOptions } from '../utils/costCentres.js'
import { t } from '../utils/l10n.js'
import { newUuid } from '../utils/uuid.js'
import { placeDropdown } from '../utils/dropdown.js'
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
 * The vehicle as the sheet opened on it, whose units go with the write: the store may swap the
 * prop meanwhile. Replaced only by the read after the server said the units changed.
 */
const shown = shallowRef(props.vehicle)
/** The server refused the numbers because the vehicle's units changed since they were shown. */
const unitsMoved = ref(false)

/**
 * What each kind's fields that count in a unit held as the sheet filled them in, by name; taken
 * when the sheet has opened (see the start-up below), and kept by refill().
 *
 * @type {import('./entry/fields.js').Filled}
 */
const filled = {}

// Each kind keeps its own fields. The costs share theirs, so a switch between two costs keeps
// what they have in common. Every kind is built at once: what was typed survives a switch of kind.
const twoCounters = computed(() => Boolean(props.vehicle.second_unit))
const costs = useCostFields({ props, editing, twoCounters })
const maintenance = useMaintenanceFields({ props, kind, editing, costs })
const trip = useTripFields({ props, kind, editing, filled })
const odometer = useOdometerFields({ props, editing, held, filled, twoCounters })
const energy = useEnergyFields({ props, editing, costs })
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
const CREATES = { trip: store.createTrip, energy: store.createEnergy, maintenance: store.createMaintenance, odometer: store.createReading, expense: store.createExpense }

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
 * What the sheet holds, as the write of its kind takes it. An Odometer Entry counts to no cost
 * centre.
 *
 * @return {Record<string, unknown>} the fields
 * @throws {Error} when a field cannot be read
 */
function fieldsOfKind() {
	const typed = KINDS[kind.value].fields()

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
			refill(KINDS[kind.value].measuresOf(held.value))
		} else if (draft) {
			const booking = (await listBookings(props.vehicle.uuid, { from: draft.started_at }))
				.find((one) => one.uuid === props.booking.uuid)
			refill({ startOdo: text(booking?.trip_draft?.start_odo), endOdo: text(booking?.trip_draft?.end_odo) })
		} else {
			refill(odometer.measuresOn(shown.value))
			refill(await trip.lastAgain())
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

/** Asks the server what to prefill the cost the sheet is on with (useCostFields()). */
function prefill() {
	return costs.prefill(COSTS[kind.value]?.prefill)
}

// An expense's category is asked about too: some carry no VAT. At once as well, for a sheet that
// opens on a cost: from a receipt, or closing a reminder.
watch([kind, costs.costAt, expense.spentOn], prefill, { immediate: true })

/**
 * The fields, as the Entry the sheet was opened on states them - each as a field holds it, so a
 * save that changed nothing writes back what was read.
 *
 * @param {import('../services/api.types.js').Entry} entry - the timeline row
 */
function seed(entry) {
	const row = /** @type {any} */ (entry)[entry.type]
	KINDS[entry.type].seed(row, new Date(entry.occurred_at * 1000))
	if (entry.type !== 'odometer') {
		costCentre.value = row.cost_centre_uuid ?? null
	}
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
				v-model="kind"
				class="sheet__wide"
				:label="t('nextfleet', 'Entry type')"
				:description="energy.energies.value.length > 0 ? undefined : t('nextfleet', 'Choose the energy this vehicle takes under Edit vehicle first.')">
				<NcRadioGroupButton value="trip"
					:label="t('nextfleet', 'Trip')"
					:disabled="saving" />
				<!-- Shown though it cannot be taken, so the way to a first fill-up is on screen. -->
				<NcRadioGroupButton value="energy"
					:label="t('nextfleet', 'Energy')"
					:disabled="saving || energy.energies.value.length === 0" />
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
				:vehicle="vehicle"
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
