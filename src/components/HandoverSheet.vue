<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { getCurrentUser } from '@nextcloud/auth'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, nextTick, ref, shallowRef, watch } from 'vue'

import StatusWarning from './StatusWarning.vue'
import { BookingConflictError, changeBooking, checkIn, checkOut, ConflictError, createBooking, listBookings, RefusedError, UnitsChangedError } from '../services/api.js'
import { useVehiclesStore } from '../store/index.js'
import { may } from '../utils/access.js'
import { formatSpan, fromPicker } from '../utils/dates.js'
import { parseWhole } from '../utils/numbers.js'
import { counterUnitSymbol, formatCounter } from '../utils/unitWords.js'
import { t } from '../utils/l10n.js'
import { cameBackAt, refusalWords, spanFault, waiting } from '../utils/pool.js'
import { retriedCreate, retriedEdit } from '../utils/retried.js'
import { shownUnits } from '../utils/units.js'
import { failureWords } from '../utils/failures.js'

const props = defineProps({
	/** @type {import('vue').PropType<import('../services/api.types.js').Vehicle>} */
	vehicle: { type: Object, required: true },
	/**
	 * The booking the car is taken or given back under, or null to take it now: the sheet then
	 * books from now to the end it asks for, and takes the car under that.
	 *
	 * @type {import('vue').PropType<import('../services/api.types.js').Booking|null>}
	 */
	booking: { type: Object, default: null },
	/**
	 * The counter the car last came back at, or null. No Reading holds it until somebody logs that
	 * trip, so the vehicle's counter can be behind it.
	 */
	lastIn: { type: Number, default: null },
})

const emit = defineEmits(['close', 'saved'])

const store = useVehiclesStore()

const HOUR = 3600 * 1000

/** The server's bound on a note, Field::TEXT. */
const NOTES = 10000

/** A booking that is out is given back; any other the sheet is offered on is taken. */
const returning = computed(() => props.booking?.state === 'out')

/** On someone else's booking the owner or a manager is not the one who drives: the car goes to its booker. */
const taking = computed(() => props.booking === null || props.booking.user_id === getCurrentUser()?.uid
	? t('nextfleet', 'Take the car')
	: t('nextfleet', 'Hand over to {name}', { name: props.booking.user_name }))

/** Taken now, the car is booked until the end a new booking defaults to (BookingSheet.vue). */
const soon = new Date()
soon.setMinutes(60, 0, 0)
const end = ref(new Date(soon.getTime() + 2 * HOUR))

/**
 * Taking it, the furthest counter known is the best guess and the dashboard corrects it - the one
 * BookingService's `odo_below` measures against. Giving it back, a prefilled counter would be saved
 * unread, so the field starts empty.
 *
 * @param {import('../services/api.types.js').Vehicle} vehicle - as read
 * @param {number|null} lastIn - the counter the car last came back at
 * @return {string} what the counter field starts as
 */
function prefilled(vehicle, lastIn) {
	const known = [vehicle.odo_value, lastIn].filter((one) => one !== null && one !== undefined)

	return returning.value || known.length === 0 ? '' : String(Math.max(...known))
}

const odo = ref(prefilled(props.vehicle, props.lastIn))
/** What the sheet filled the counter with: while the field holds it, nobody typed it. */
let filled = odo.value
const level = ref('')
const notes = ref('')

const saving = ref(false)
const failure = ref('')
/**
 * The vehicle as the sheet opened on it, whose counter unit goes with the handover: the store may
 * swap the prop meanwhile. Replaced only by the read after the server said the units changed.
 */
const shown = shallowRef(props.vehicle)
/** The server refused the counter because the vehicle's units changed since it was shown. */
const unitsMoved = ref(false)
/** The units changed while the sheet was open, so the booking it opened on counts in the old ones. */
const outdated = ref(false)
/**
 * The booking in the way, as the refusal named it, or null.
 *
 * @type {import('vue').Ref<import('../services/api.types.js').BookingHeld|null>}
 */
const clash = ref(null)
/**
 * The booking the car is taken or given back under: the prop, or the one taking it now made, as
 * last read. Kept across a failed check-out, so trying again does not book twice.
 */
const held = ref(props.booking)
/** The booking taking it now makes, one uuid however often it is sent (docs/api.md#retried-creates). */
const creation = retriedCreate()
/**
 * Each side's handover, which knows its own try whose answer was lost: the booking read back
 * stands handed over under the reader's name (docs/ui.md#the-bookings-section). Not by its values,
 * which a unit change between the tries converts.
 */
const editions = {
	out: retriedEdit((row) => row?.state === 'out' && row.out_by === getCurrentUser()?.uid),
	in: retriedEdit((row) => row?.state === 'returned' && row.in_by === getCurrentUser()?.uid),
}

/** The owner blocked the user's take-now, back by midnight or not. */
const blocked = computed(() => !may(props.vehicle, 'take_now'))

/**
 * On a vehicle that wants answers, a take-now is a request when it is blocked or kept past
 * midnight, unless the user answers requests: the rules of BookingService::takesNow() and
 * approvalFor(). The server takes midnight in the user's Nextcloud time zone, which is the
 * browser's unless they travel.
 */
const asks = computed(() => {
	if (props.booking !== null || props.vehicle.booking_approval !== true || may(props.vehicle, 'edit')) {
		return false
	}
	const midnight = new Date()
	midnight.setHours(24, 0, 0, 0)

	return blocked.value || (end.value instanceof Date && end.value.getTime() > midnight.getTime())
})

/** The take-now came back a request: it stands booked, and the sheet stays open to say so. */
const requested = ref(false)

/** The sheet's first button: Cancel, or Close once the take-now is a request. */
const closer = ref(null)

// The button pressed goes with the request, so focus would fall out of the sheet. Close is
// enabled only once the save is over, after the next render.
watch(requested, async (now) => {
	if (now) {
		await nextTick()
		closer.value?.$el?.focus()
	}
})

/** A request the sheet foresaw came back approved: it stands booked, and the car is still to take. */
const freed = ref(false)

/** A request takes no car, so it asks for nothing the car is handed over with. */
const stating = computed(() => !requested.value && !(asks.value && held.value === null))

const action = computed(() => {
	if (!stating.value) {
		return t('nextfleet', 'Request')
	}
	if (failure.value) {
		return t('nextfleet', 'Try again')
	}

	return returning.value ? t('nextfleet', 'Return the car') : taking.value
})

const taken = computed(() => returning.value && !outdated.value
	? t('nextfleet', 'Taken at {counter}', { counter: formatCounter(props.booking?.out_odo ?? 0, shown.value.odo_unit) })
	: '')

/** What the note says about the last save, before what a create that landed adds. */
const said = computed(() => {
	if (clash.value !== null) {
		const name = clash.value.user_name
		const span = formatSpan(clash.value.starts_at, clash.value.starts_at_off, clash.value.ends_at, clash.value.ends_at_off)

		if (clash.value.state === 'out') {
			return t('nextfleet', 'Still with {name}, booked {span}', { name, span })
		}

		return waiting(clash.value)
			? t('nextfleet', 'Requested by {name}, {span}', { name, span })
			: t('nextfleet', 'Booked by {name}, {span}', { name, span })
	}

	return failure.value
})

// A refused change after the retry, whatever refused it, leaves the booking the lost try made standing.
const note = computed(() => (said.value !== '' && held.value === null && creation.behind.value
	? `${said.value} ${t('nextfleet', 'This was saved already, without your last changes.')}`
	: said.value))

/**
 * What the sheet states about the car. An empty level or note is left out: not stated is not zero.
 *
 * @return {import('../services/api.types.js').Handover} the handover
 */
function handover() {
	const counter = parseWhole(odo.value)
	if (counter === null) {
		throw new Error(t('nextfleet', 'That is not a counter reading.'))
	}
	// The server takes the moment; the sheet says where it is, as for any new moment.
	const here = fromPicker(new Date(), null)
	/** @type {import('../services/api.types.js').Handover} */
	const stated = { odo: counter, at_off: here.off, at_tz: here.tz, ...shownUnits(shown.value, ['odo_unit']) }
	if (level.value.trim() !== '') {
		const percent = parseWhole(level.value)
		if (percent === null || percent > 100) {
			throw new Error(t('nextfleet', 'The tank or battery is a percentage, 0 to 100.'))
		}
		stated.level = percent
	}
	if (notes.value.trim() !== '') {
		// Checked here, not left to the check-out: a take-now would be booked, and the list told it
		// was taken, first. Trimmed and counted in code points, as the server counts; thrown in
		// the server's words, which save() turns into the user's as it does the server's refusal.
		if ([...notes.value.trim()].length > NOTES) {
			throw new Error(`notes is longer than ${NOTES} characters`)
		}
		stated.notes = notes.value
	}

	return stated
}

/**
 * Books from now to the end the sheet asks for. The start is the second the sheet is saved in,
 * which the server's "ends after now" and the check-out's "now before the end" both accept.
 *
 * @return {Promise<import('../services/api.types.js').Booking>} the booking the car is taken under
 */
async function bookNow() {
	const until = end.value
	if (!(until instanceof Date) || Number.isNaN(until.getTime())) {
		throw new Error(t('nextfleet', 'When will the car be back?'))
	}
	const now = new Date()
	const fault = spanFault(now, until)
	if (fault !== null) {
		throw new Error(fault)
	}

	// The start is each try's own moment, so it is not compared: a retry of a booking that landed
	// keeps the start it was made with, which a change takes though it lies behind. Nor are the
	// zones, which the server keeps only where it knows them.
	const from = fromPicker(now, null)
	const back = fromPicker(until, null)
	return creation.send(
		{ ends_at: back.at, ends_at_off: back.off },
		(sent) => createBooking(props.vehicle.uuid, { starts_at: from.at, starts_at_off: from.off, starts_at_tz: from.tz, ends_at_tz: back.tz, ...sent }),
		(row, corrected) => changeBooking(props.vehicle.uuid, row, { starts_at: row.starts_at, starts_at_off: row.starts_at_off, ...corrected }),
	)
}

/**
 * The car taken or given back under the booking, under its token. After a lost answer, the
 * retry's 412, or the refusal by the state the lost try left, reads the booking back to see
 * whether that try landed (retriedEdit()).
 *
 * @param {'in'|'out'} side - given back or taken
 * @param {import('../services/api.types.js').Booking} booking - the booking it is handed over under, as last read
 * @param {import('../services/api.types.js').Handover} stated - what this try states
 * @return {Promise<import('../services/api.types.js').Booking>} the booking as handed over
 */
async function hand(side, booking, stated) {
	return editions[side].send(
		stated,
		booking,
		(row, sent) => (side === 'in' ? checkIn : checkOut)(props.vehicle.uuid, row, sent),
		() => readBack(booking),
		(error) => error instanceof RefusedError,
	)
}

/**
 * The booking as stored now. The list starts a week back by default, and a booking that runs
 * longer started before that.
 *
 * @param {import('../services/api.types.js').Booking} booking - as last read
 * @return {Promise<import('../services/api.types.js').Booking|null>} the booking, or null when it is not listed
 */
async function readBack(booking) {
	return (await listBookings(props.vehicle.uuid, { from: booking.starts_at })).find((one) => one.uuid === booking.uuid) ?? null
}

/**
 * The booking read again after a 412, so the next try goes under the token that is current. A read
 * that fails keeps the old one, and the next try hears 412 again.
 */
async function readHeld() {
	if (held.value === null) {
		return
	}
	held.value = await readBack(held.value).catch(() => null) ?? held.value
}

/**
 * One attempt. A refusal leaves the sheet open with every value intact
 * (docs/ui.md#the-entry-sheet-in-detail).
 */
async function save() {
	saving.value = true
	failure.value = ''
	clash.value = null
	freed.value = false
	unitsMoved.value = false
	try {
		if (returning.value) {
			const returned = await hand('in', held.value, handover())
			store.measured(props.vehicle.uuid)
			emit('saved', returned)
			return
		}
		const stated = stating.value ? handover() : null
		held.value ??= await bookNow()
		// The server has the last word on a request (BookingService::takesNow()), either way round.
		if (waiting(held.value)) {
			requested.value = true
			return
		}
		if (stated === null) {
			freed.value = true
			return
		}
		const out = await hand('out', held.value, stated)
		store.measured(props.vehicle.uuid)
		emit('saved', out)
	} catch (error) {
		if (error instanceof BookingConflictError) {
			clash.value = error.booking
		} else if (error instanceof UnitsChangedError) {
			unitsMoved.value = true
			await reread()
		} else if (error instanceof ConflictError) {
			failure.value = failureWords(error)
			await readHeld()
		} else {
			failure.value = refusalWords(error.message) ?? failureWords(error)
		}
	} finally {
		saving.value = false
	}
}

/**
 * The vehicle read again after the server said its units changed, and the last return, whose
 * counter the conversion moved too. A counter typed stays for the driver to check; the one the
 * sheet filled in and nobody changed takes the counter read again. The label follows the vehicle
 * read. A read that fails leaves the old units, so the next save is refused for them again.
 * A car out has its counter converted too, which moved the booking's token: it is read again.
 */
async function reread() {
	const vehicle = await store.refresh(props.vehicle.uuid)
	if (vehicle === null) {
		return
	}
	if (returning.value) {
		await readHeld()
	}
	try {
		const again = prefilled(vehicle, returning.value ? null : cameBackAt(await listBookings(props.vehicle.uuid)))
		if (odo.value === filled) {
			odo.value = again
		}
		filled = again
		shown.value = vehicle
		outdated.value = true
	} catch {
		// See above.
	}
}

/** Esc in a date field belongs to the picker the browser opened (VehicleSheet.vue says why). */
function keepPicker() {}

/** A sheet that is mid-save has values nobody has an answer for yet, so it does not close. */
function requestClose() {
	if (!saving.value) {
		emit('close')
	}
}
</script>

<template>
	<NcDialog :name="returning ? t('nextfleet', 'Return the car') : taking"
		:open="true"
		size="small"
		@update:open="requestClose">
		<div class="sheet" @keydown.esc.stop="requestClose">
			<NcNoteCard v-if="note" type="error" :text="note" />
			<NcNoteCard v-if="unitsMoved"
				type="warning"
				:text="t('nextfleet', 'The units of this vehicle changed while you had this open. Check the numbers before you save again.')" />
			<NcNoteCard v-if="!stating"
				type="info"
				:show-alert="requested"
				:heading="requested
					? t('nextfleet', 'The booking waits for approval.')
					: blocked
						? t('nextfleet', 'This is a request that waits for approval.')
						: t('nextfleet', 'Kept past midnight, this is a request that waits for approval.')"
				:text="t('nextfleet', 'You state the counter, the tank and the notes when you take the car.')" />
			<NcNoteCard v-if="freed"
				type="info"
				show-alert
				:text="t('nextfleet', 'No approval needed after all. State the counter and take the car.')" />

			<!-- By no day: whoever takes the car now takes it as it is now. The words hold for a
				request and for a car handed to somebody else too. -->
			<StatusWarning v-if="!returning"
				:vehicle="vehicle"
				:shown="Boolean(vehicle.status)"
				:advice="t('nextfleet', 'Check that the vehicle is fit to drive before it leaves.')" />

			<NcDateTimePickerNative v-if="booking === null"
				v-model="end"
				type="datetime-local"
				:label="t('nextfleet', 'Back by')"
				:disabled="saving || held !== null"
				@keydown.esc.stop="keepPicker" />
			<template v-if="stating">
				<NcTextField v-model="odo"
					:label="t('nextfleet', 'Counter reading ({unit})', { unit: counterUnitSymbol(shown.odo_unit) })"
					:helper-text="taken"
					:disabled="saving"
					inputmode="numeric" />
				<NcTextField v-model="level"
					:label="t('nextfleet', 'Tank or battery (%)')"
					:disabled="saving"
					inputmode="numeric" />
				<NcTextArea v-model="notes"
					:label="t('nextfleet', 'Notes')"
					:disabled="saving" />
			</template>
		</div>

		<template #actions>
			<NcButton ref="closer" :disabled="saving" @click="requestClose">
				{{ requested ? t('nextfleet', 'Close') : t('nextfleet', 'Cancel') }}
			</NcButton>
			<NcButton v-if="!requested"
				variant="primary"
				:disabled="saving"
				@click="save">
				{{ action }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<style scoped>
.sheet {
	display: grid;
	gap: calc(var(--default-grid-baseline) * 2);
}
</style>
