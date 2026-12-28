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
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, onMounted, ref } from 'vue'

import StatusWarning from './StatusWarning.vue'
import { BookingConflictError, changeBooking, ConflictError, createBooking, listBookers, listBookings } from '../services/api.js'
import { may } from '../utils/access.js'
import { formatSpan, formatWhen, fromPicker, toPicker } from '../utils/dates.js'
import { t } from '../utils/l10n.js'
import { refusalWords, spanFault, waiting } from '../utils/pool.js'
import { placeDropdown } from '../utils/dropdown.js'
import { retriedCreate, retriedEdit } from '../utils/retried.js'
import { failureReason, failureWords } from '../utils/failures.js'
import { affects } from '../utils/status.js'

const props = defineProps({
	/** @type {import('vue').PropType<import('../services/api.types.js').Vehicle>} */
	vehicle: { type: Object, required: true },
	/**
	 * The booking to change, or null to book.
	 *
	 * @type {import('vue').PropType<import('../services/api.types.js').Booking|null>}
	 */
	booking: { type: Object, default: null },
})

const emit = defineEmits(['close', 'saved'])

const HOUR = 3600 * 1000

const editing = computed(() => props.booking !== null)

/** Nobody books the minute they are in: a new booking starts at the next full hour, for two. */
const soon = new Date()
soon.setMinutes(60, 0, 0)

// A change shows each end at the offset it was planned at, and moves it in its zone (fromPicker()).
const heldStart = props.booking === null ? null : { at: props.booking.starts_at, off: props.booking.starts_at_off, tz: props.booking.starts_at_tz ?? null }
const heldEnd = props.booking === null ? null : { at: props.booking.ends_at, off: props.booking.ends_at_off, tz: props.booking.ends_at_tz ?? null }
const start = ref(heldStart === null ? soon : toPicker(heldStart.at, heldStart.off))
const end = ref(heldEnd === null ? new Date(soon.getTime() + 2 * HOUR) : toPicker(heldEnd.at, heldEnd.off))
/** Read off the picker with each change, as the save reads it: the day is the booking's own. */
const affected = computed(() => {
	// A year below 1000 is one still being typed.
	const typed = isMoment(start.value) && start.value.getFullYear() >= 1000

	return affects(props.vehicle.status, typed ? fromPicker(start.value, heldStart) : null)
})
const purpose = ref(props.booking?.purpose ?? '')

const saving = ref(false)
const failure = ref('')
/**
 * The booking that holds part of the span, as the refusal named it, or null.
 *
 * @type {import('vue').Ref<import('../services/api.types.js').BookingHeld|null>}
 */
const clash = ref(null)
/** The save was refused because the booking moved on; the next one reads it back first. */
const stale = ref(false)
/** The booking the next write is checked against: the prop, until a refused write reads a newer one. */
const held = ref(props.booking)

/**
 * Whom the booking is for, asked only of an approver booking a car that is shared: their
 * booking for somebody stands at once (docs/architecture.md#booking-for-a-driver).
 */
const asksWhom = !editing.value && props.vehicle.ever_granted === true && may(props.vehicle, 'edit')
// TRANSLATORS: the label of the field that says whom a booking is for.
const forLabel = t('nextfleet', 'For')
// TRANSLATORS: the first choice under "For": the booking is your own.
const ME = { id: '', label: t('nextfleet', 'Me') }
/** @type {import('vue').Ref<{id: string, label: string}[]>} */
const whoms = ref([ME])
const whom = ref(ME)
const whomsFailure = ref('')

/** The new booking, one uuid however often it is sent (docs/api.md#retried-creates). */
const creation = retriedCreate()
/** The change of a booking, which knows its own try whose answer was lost (retriedEdit()). */
const edition = retriedEdit()

/**
 * Whom the booking is for, as the field sets it. A change keeps the booker, so the one a lost try
 * named stays until a save goes through.
 *
 * @param {{id: string, label: string}} chosen - the person picked
 */
function chooseWhom(chosen) {
	if (!creation.unsure.value) {
		whom.value = chosen
	}
}

onMounted(async () => {
	if (!asksWhom) {
		return
	}
	try {
		const uid = getCurrentUser()?.uid
		const others = (await listBookers(props.vehicle.uuid)).filter((one) => one.user_id !== uid)
		whoms.value = [ME, ...others.map((one) => ({ id: one.user_id, label: one.display_name }))]
	} catch (error) {
		whomsFailure.value = t('nextfleet', 'The list could not be read: {reason}', { reason: failureReason(error) })
	}
})

/**
 * Asked back, the booker answers by changing the booking (BookingService::change()). Only the
 * booker's change answers, so only the booker is told; of the booking the save is checked
 * against, which an approver may have answered meanwhile.
 */
const asked = computed(() => held.value !== null
	&& held.value.state === 'booked'
	&& held.value.approval === 'asked'
	&& held.value.user_id === getCurrentUser()?.uid)
const question = computed(() => held.value?.approval_comment
	? t('nextfleet', 'Question: {comment}', { comment: held.value.approval_comment })
	: undefined)

const action = computed(() => {
	if (stale.value) {
		return t('nextfleet', 'Save anyway')
	}
	if (failure.value) {
		return t('nextfleet', 'Try again')
	}

	return editing.value ? t('nextfleet', 'Save') : t('nextfleet', 'Book')
})

/** What the note says about the last save, before what a create that landed adds. */
const said = computed(() => {
	if (clash.value !== null) {
		const name = clash.value.user_name
		const span = formatSpan(clash.value.starts_at, clash.value.starts_at_off, clash.value.ends_at, clash.value.ends_at_off)
		let text = waiting(clash.value)
			? t('nextfleet', 'Requested by {name}, {span}', { name, span })
			: t('nextfleet', 'Booked by {name}, {span}', { name, span })
		// A car still out is in somebody's hands, not just on their calendar: say whose, and when it is
		// due back - or, overdue, that it still is out, since "until" a time gone by would be wrong.
		if (clash.value.state === 'out') {
			text = clash.value.ends_at * 1000 > Date.now()
				? t('nextfleet', 'With {name} until {when}', { name, when: formatWhen(clash.value.ends_at, clash.value.ends_at_off) })
				: t('nextfleet', 'Still with {name}, booked {span}', { name, span })
		}

		return { type: 'error', text }
	}
	if (failure.value) {
		return { type: 'error', text: failure.value }
	}
	if (stale.value) {
		return { type: 'warning', text: t('nextfleet', 'This booking was changed somewhere else while you had it open. Saving again writes your values over that change.') }
	}

	return { type: 'error', text: '' }
})

// A refused change after the retry, whatever refused it, leaves the booking the lost try wrote standing.
const note = computed(() => (said.value.text !== '' && !editing.value && creation.behind.value
	? { ...said.value, text: `${said.value.text} ${t('nextfleet', 'This was saved already, without your last changes.')}` }
	: said.value))

/**
 * What the sheet writes. A change states the whole booking, so an emptied purpose travels empty.
 *
 * @return {Record<string, unknown>} the span, each end at its own offset, and the purpose
 */
function fields() {
	const lost = t('nextfleet', 'A booking needs a start and an end.')
	const from = fromPicker(stated(start.value, lost), heldStart)
	const until = fromPicker(stated(end.value, lost), heldEnd)
	const fault = spanFault(new Date(from.at * 1000), new Date(until.at * 1000), props.booking)
	if (fault !== null) {
		throw new Error(fault)
	}

	return {
		starts_at: from.at,
		starts_at_off: from.off,
		starts_at_tz: from.tz,
		ends_at: until.at,
		ends_at_off: until.off,
		ends_at_tz: until.tz,
		purpose: purpose.value,
	}
}

/**
 * One attempt. A refusal leaves the sheet open with every value intact
 * (docs/ui.md#the-entry-sheet-in-detail).
 */
async function save() {
	saving.value = true
	failure.value = ''
	clash.value = null
	try {
		const booking = await current()
		const written = fields()
		emit('saved', booking === null
			? await creation.send(
				whom.value.id === ME.id ? written : { ...written, user_id: whom.value.id },
				(sent) => createBooking(props.vehicle.uuid, sent),
				(row) => changeBooking(props.vehicle.uuid, row, written),
			)
			: await edition.send(
				written,
				booking,
				(row, sent) => changeBooking(props.vehicle.uuid, row, sent),
				async () => (await listBookings(props.vehicle.uuid, since(booking))).find((one) => one.uuid === booking.uuid) ?? null,
			))
	} catch (error) {
		if (error instanceof BookingConflictError) {
			clash.value = error.booking
		} else if (error instanceof ConflictError) {
			stale.value = true
		} else {
			failure.value = refusalWords(error.message) ?? failureWords(error)
		}
	} finally {
		saving.value = false
	}
}

/**
 * How far back the list is read for a booking being changed: the list starts a week ago by
 * default, and a booking running longer started before that.
 *
 * @param {import('../services/api.types.js').Booking} booking - as last read
 * @return {{from: number}} the instant it reaches past
 */
function since(booking) {
	return { from: booking.starts_at }
}

/**
 * The booking under the token that is current. After a refused write it is read back from the
 * list, since there is no read of one booking alone. A new one has nothing to read back
 * (docs/ui.md#the-entry-sheet-in-detail).
 *
 * @return {Promise<import('../services/api.types.js').Booking|null>} the booking, or null for a new one
 */
async function current() {
	if (stale.value && held.value !== null) {
		const uuid = held.value.uuid
		const found = (await listBookings(props.vehicle.uuid, since(held.value))).find((one) => one.uuid === uuid)
		if (found === undefined) {
			throw new Error(t('nextfleet', 'This booking is no longer listed.'))
		}
		held.value = found
	}
	stale.value = false

	return held.value
}

/**
 * @param {unknown} moment - what a picker holds
 * @param {string} complaint - what to say when it holds nothing
 * @return {Date} the moment
 */
function stated(moment, complaint) {
	if (!isMoment(moment)) {
		throw new Error(complaint)
	}

	return moment
}

/**
 * @param {unknown} moment - what a picker holds
 * @return {moment is Date} it is filled in
 */
function isMoment(moment) {
	return moment instanceof Date && !Number.isNaN(moment.getTime())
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
	<NcDialog :name="editing ? t('nextfleet', 'Change booking') : t('nextfleet', 'Book vehicle')"
		:open="true"
		size="small"
		@update:open="requestClose">
		<div class="sheet" @keydown.esc.stop="requestClose">
			<NcNoteCard v-if="note.text" :type="note.type" :text="note.text" />
			<NcNoteCard v-if="whomsFailure" type="warning" :text="whomsFailure" />

			<NcSelect v-if="whoms.length > 1"
				:model-value="whom"
				:options="whoms"
				:input-label="forLabel"
				:disabled="saving || creation.unsure.value"
				:clearable="false"
				searchable
				:calculate-position="placeDropdown"
				label="label"
				@update:model-value="chooseWhom" />
			<p v-if="whoms.length > 1 && creation.unsure.value" class="sheet__held">
				{{ t('nextfleet', 'The last save may have gone through, so whom it is for stays until a save succeeds.') }}
			</p>

			<NcDateTimePickerNative v-model="start"
				type="datetime-local"
				:label="t('nextfleet', 'Start')"
				:disabled="saving"
				@keydown.esc.stop="keepPicker" />
			<NcDateTimePickerNative v-model="end"
				type="datetime-local"
				:label="t('nextfleet', 'End')"
				:disabled="saving"
				@keydown.esc.stop="keepPicker" />
			<StatusWarning :vehicle="vehicle"
				:shown="affected"
				:advice="t('nextfleet', 'The vehicle may not be ready for this booking. You can book it all the same.')" />
			<NcNoteCard v-if="asked"
				type="info"
				:heading="question"
				:text="t('nextfleet', 'Saving a change answers the question, and the booking waits for approval again.')" />
			<NcTextField v-model="purpose"
				:label="t('nextfleet', 'Purpose')"
				:disabled="saving" />
		</div>

		<template #actions>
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
	gap: calc(var(--default-grid-baseline) * 2);
}

.sheet__held {
	color: var(--color-text-maxcontrast);
}
</style>
