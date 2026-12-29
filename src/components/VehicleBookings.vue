<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { mdiPaperclip } from '@mdi/js'
import { getCurrentUser } from '@nextcloud/auth'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import { computed, nextTick, ref, watch } from 'vue'

import BookingSheet from './BookingSheet.vue'
import HandoverSheet from './HandoverSheet.vue'
import { answerBooking, cancelBooking, ConflictError, documentUrl, listBookings, readEntry } from '../services/api.js'
import { useVehiclesStore } from '../store/index.js'
import { may } from '../utils/access.js'
import { formatSpan } from '../utils/dates.js'
import { t } from '../utils/l10n.js'
import { savePaper } from '../utils/papers.js'
import { cameBackAt, refusalWords, storedText } from '../utils/pool.js'
import { failureKind, failureReason, failureWords } from '../utils/failures.js'

const props = defineProps({
	/** @type {import('vue').PropType<import('../services/api.types.js').Vehicle>} */
	vehicle: { type: Object, required: true },
	/**
	 * The vehicle's papers, as the documents section read them (src/views/VehicleView.vue). Those
	 * linked to a booking are its handover photos; they are added in that section.
	 *
	 * @type {import('vue').PropType<import('../services/api.types.js').Document[]>}
	 */
	papers: { type: Array, default: () => [] },
})

/** Each booking's papers, by its uuid. */
const papersOf = computed(() => {
	/** @type {Map<string, import('../services/api.types.js').Document[]>} */
	const linked = new Map()
	for (const paper of props.papers) {
		if (paper.linked_type === 'booking' && paper.linked_uuid !== null) {
			linked.set(paper.linked_uuid, [...(linked.get(paper.linked_uuid) ?? []), paper])
		}
	}

	return linked
})

// The entry sheet is the vehicle screen's, as it is for the timeline: `log` asks for the trip of a
// returned booking, `open` hands over the trip a booking became, as a timeline row. `changed` says
// a write may have moved who has the car, which the screen's header reads off the vehicle.
const emit = defineEmits(['log', 'open', 'changed'])

/**
 * The list as the server last answered: from a week ago on, by start. Null until it is read.
 *
 * @type {import('vue').Ref<import('../services/api.types.js').Booking[]|null>}
 */
const bookings = ref(null)
const failure = ref('')
/** Why the last cancel did not happen; kept across the read that follows it. */
const refusal = ref('')
/** The vehicle's `book` (lib/Db/Vehicle.php); each row's own `may` decides the rest. */
const books = computed(() => may(props.vehicle, 'book'))

/**
 * The sheet: `true` to book, a booking to change it, or null when none is open.
 *
 * @type {import('vue').Ref<import('../services/api.types.js').Booking|true|null>}
 */
const sheet = ref(null)
/**
 * The handover sheet: a booking to take or give the car back under, `true` to take it now, or
 * null when none is open.
 *
 * @type {import('vue').Ref<import('../services/api.types.js').Booking|true|null>}
 */
const handover = ref(null)
/**
 * Why a booking's paper was not saved, by the booking's uuid, as TimelineRow says it on its row.
 *
 * @type {import('vue').Ref<Record<string, string>>}
 */
const unsaved = ref({})
/** The booking whose cancel is being asked about, by uuid. */
const asking = ref('')
const cancelling = ref(false)
/** The booking whose answers are open, by uuid, and the comment that goes with the answer. */
const answering = ref('')
const comment = ref('')
const sending = ref(false)
/** @type {import('vue').Ref<HTMLElement|null>} */
const root = ref(null)

/**
 * Opens or closes a row's cancel question, and moves focus to its first answer or back to the button
 * that asked it, where the row still has one: the buttons are swapped out from under a keyboard or
 * screen reader user otherwise.
 *
 * @param {string} uuid - the booking asked about, or empty to close the question
 * @param {string} [back] - the booking whose Cancel button takes focus back
 */
async function ask(uuid, back = '') {
	asking.value = uuid
	await nextTick()
	const at = uuid !== '' ? `[data-booking="${uuid}"] .bookings__question button` : `[data-booking="${back}"] .bookings__cancel`
	// A cancelled booking keeps its row but no button, and a row the list no longer holds leaves the
	// heading: focus stays near rather than falling to the page.
	const target = root.value?.querySelector(at) ?? root.value?.querySelector(`[data-booking="${back}"]`) ?? root.value?.querySelector('h3')
	target?.focus()
}

/**
 * Whether a booking is behind the reader: over, and not a car still out past its end, which has not
 * been given back and is what anyone waiting for it plans around.
 *
 * @param {import('../services/api.types.js').Booking} booking - as listed
 * @return {boolean} it belongs under the last week's
 */
function past(booking) {
	return booking.state !== 'out' && booking.ends_at * 1000 <= Date.now()
}

/**
 * The coming ones first, which are what a driver plans around. The past ones are the last week's
 * and any return still waiting for its trip, however old.
 */
const groups = computed(() => [
	{ key: 'coming', title: t('nextfleet', 'Coming'), list: (bookings.value ?? []).filter((one) => !past(one)) },
	{ key: 'past', title: t('nextfleet', 'Earlier'), list: (bookings.value ?? []).filter(past) },
].filter((group) => group.list.length > 0))

const lastIn = computed(() => cameBackAt(bookings.value ?? []))

/**
 * Whether *Take it now* is offered: nobody holds the car this minute, none out, none booked across
 * now. Whether the hours ahead are free is the server's to answer, and the sheet names who holds them.
 */
const free = computed(() => bookings.value !== null && !bookings.value.some((one) => one.state === 'out'
	|| (one.state === 'booked' && one.starts_at * 1000 <= Date.now() && Date.now() < one.ends_at * 1000)))

/** What each of BookingService's flags reads as. */
const FLAG_WORDS = {
	odo_below: t('nextfleet', 'Counter below the one before'),
	late: t('nextfleet', 'Returned after the end'),
}

/** Bumped by each read, so an answer for a vehicle the screen has left is dropped. */
let asked = 0

/** @return {Promise<void>} when the list is in, or the refusal is on screen */
async function load() {
	const question = ++asked
	failure.value = ''
	try {
		const list = await listBookings(props.vehicle.uuid)
		if (question === asked) {
			bookings.value = list
		}
	} catch (error) {
		if (question === asked) {
			failure.value = failureWords(error)
		}
	}
}

/**
 * The screen reads the list again after a write elsewhere: a trip saved, so the row links it, or
 * the vehicle saved, whose approval switch may have answered the bookings that waited. A refusal
 * and the answers open on such a booking are about the list as it was.
 *
 * @return {Promise<void>} when the list is in, or the failure is on screen
 */
async function reload() {
	refusal.value = ''
	await load()
	if (!bookings.value?.find((one) => one.uuid === answering.value)?.may.includes('decline')) {
		answering.value = ''
	}
}

defineExpose({ reload })

// The undo toast has no vehicle screen to tell; a trip it brings back is linked on its row again.
const store = useVehiclesStore()
watch(() => store.restored, load)

// The status may have been set since the page was opened, and both sheets warn by it. Giving the
// car back warns of nothing.
watch([sheet, handover], ([booking, handed]) => {
	if (booking !== null || (handed !== null && (handed === true || handed.state !== 'out'))) {
		store.refresh(props.vehicle.uuid)
	}
})

// The shell keeps one vehicle screen and swaps the vehicle under it (src/App.vue).
watch(() => props.vehicle.uuid, () => {
	bookings.value = null
	refusal.value = ''
	asking.value = ''
	answering.value = ''
	sheet.value = null
	handover.value = null
	load()
}, { immediate: true })

/**
 * A sheet wrote; the list, ordered and with every `may`, is the server's to answer again. The
 * handover sheet may have written even when closed unsaved: taking it now books before it checks out.
 * A car just given back asks for its trip, prefilled from the handover.
 *
 * @param {import('../services/api.types.js').Booking} [booking] - what the sheet wrote, when it says
 */
function saved(booking) {
	sheet.value = null
	handover.value = null
	refusal.value = ''
	load()
	emit('changed')
	if (booking !== undefined && may(booking, 'log_trip')) {
		emit('log', booking)
	}
}

/**
 * Dropped once the screen moved to another vehicle, or the sheet would open this trip over that one.
 *
 * @param {string} tripUuid - the trip a booking became
 * @return {Promise<void>} when it is handed over, or the refusal is on screen
 */
async function showTrip(tripUuid) {
	const uuid = props.vehicle.uuid
	refusal.value = ''
	try {
		const trip = await readEntry(uuid, 'trip', tripUuid)
		if (uuid === props.vehicle.uuid) {
			emit('open', trip)
		}
	} catch (error) {
		if (uuid === props.vehicle.uuid) {
			refusal.value = failureWords(error)
		}
	}
}

/**
 * @param {import('../services/api.types.js').Booking} booking - the row the paper hangs on
 * @param {import('../services/api.types.js').Document} paper - one whose file is listed
 * @return {Promise<void>} when it is saved, or the reason is on the row
 */
async function save(booking, paper) {
	unsaved.value = { ...unsaved.value, [booking.uuid]: '' }
	unsaved.value = { ...unsaved.value, [booking.uuid]: await savePaper(props.vehicle.uuid, paper) }
}

/**
 * @param {import('../services/api.types.js').Booking} booking - the one to cancel, as read
 * @return {Promise<void>} when it is cancelled, or the refusal is on screen
 */
async function cancel(booking) {
	cancelling.value = true
	refusal.value = ''
	let failed = null
	try {
		await cancelBooking(props.vehicle.uuid, booking)
	} catch (error) {
		failed = error
	} finally {
		cancelling.value = false
		asking.value = ''
	}
	emit('changed')
	await load()
	if (failed !== null && !stands(failed, booking, (row) => row.state === 'cancelled')) {
		refusal.value = failed instanceof ConflictError
			? t('nextfleet', 'This booking was changed somewhere else. It is shown as it now stands.')
			: refusalWords(failed.message) ?? t('nextfleet', 'The booking was not cancelled: {reason}', { reason: failureReason(failed) })
	}
	// A refused cancel leaves the row and its button; a done one leaves neither.
	await ask('', booking.uuid)
}

/**
 * Whether a write whose answer was lost went through, as far as the list read after it tells: the
 * booking changed since it was read, to what the write makes it. Somebody else's write of the same
 * would read the same, and "not saved" would be as false then (docs/ui.md#the-bookings-section).
 *
 * @param {unknown} error - why the write failed
 * @param {import('../services/api.types.js').Booking} booking - as read before the write
 * @param {(row: import('../services/api.types.js').Booking) => boolean} done - whether a row stands as written
 * @return {boolean} true when it went through
 */
function stands(error, booking, done) {
	if (failureKind(error) !== 'unsure') {
		return false
	}
	const row = bookings.value?.find((one) => one.uuid === booking.uuid)

	return row !== undefined && row.updated_at !== booking.updated_at && done(row)
}

/**
 * @param {import('../services/api.types.js').Booking} booking - as listed
 * @return {string} when it is, as its row says it
 */
function spanOf(booking) {
	return formatSpan(booking.starts_at, booking.starts_at_off, booking.ends_at, booking.ends_at_off)
}

/**
 * @param {import('../services/api.types.js').Booking} booking - as listed
 * @return {boolean} the reader booked it
 */
function mine(booking) {
	return booking.user_id === getCurrentUser()?.uid
}

/**
 * Who made a booking that an approver made for its booker, as that booker reads it; whether its
 * booker has seen it yet, as an approver reads it while the car is still to be taken. Nothing
 * waits on it either way (docs/architecture.md#booking-for-a-driver).
 *
 * @param {import('../services/api.types.js').Booking} booking - as listed
 * @return {string} the words, or empty for a booking its booker made
 */
function madeFor(booking) {
	if (booking.created_by === booking.user_id) {
		return ''
	}
	if (mine(booking)) {
		return t('nextfleet', 'Booked for you by {name}', { name: booking.created_by_name })
	}
	if (booking.state === 'booked' && booking.seen_at === null && may(props.vehicle, 'edit')) {
		return t('nextfleet', 'Not seen yet by {name}', { name: booking.user_name })
	}

	return ''
}

/**
 * @param {import('../services/api.types.js').Booking} booking - as listed
 * @return {string} where it stands, in words
 */
function stateWord(booking) {
	// The answer says more than `booked` or `cancelled` while there is one (docs/api.md#booking-approval).
	if (booking.state === 'booked' && booking.approval === 'requested') {
		return mine(booking) ? t('nextfleet', 'Waiting for approval') : t('nextfleet', 'Requested')
	}
	if (booking.state === 'booked' && booking.approval === 'asked') {
		return t('nextfleet', 'Asked back')
	}
	if (booking.state === 'cancelled' && booking.approval === 'declined') {
		return t('nextfleet', 'Declined')
	}
	/** @type {Record<string, string>} */
	const words = {
		booked: t('nextfleet', 'Booked'),
		out: t('nextfleet', 'Out'),
		returned: t('nextfleet', 'Returned'),
		cancelled: t('nextfleet', 'Cancelled'),
	}

	return words[booking.state] ?? booking.state
}

/**
 * Opens or closes a row's answers, and moves focus to the first or back to the button that
 * opened them: the buttons are swapped out from under a keyboard or screen reader user otherwise.
 *
 * @param {string} uuid - the booking to answer, or empty to close
 * @param {string} [back] - the booking whose Answer button takes focus back
 */
async function openAnswer(uuid, back = '') {
	answering.value = uuid
	comment.value = ''
	await nextTick()
	const at = uuid !== '' ? `[data-booking="${uuid}"] .bookings__answer textarea` : `[data-booking="${back}"] .bookings__answer-open`
	const target = root.value?.querySelector(at) ?? root.value?.querySelector(`[data-booking="${back}"]`) ?? root.value?.querySelector('h3')
	target?.focus()
}

/**
 * @param {import('../services/api.types.js').Booking} booking - the one to answer, as read
 * @param {'approve'|'ask'|'decline'} answer - which of the three
 * @return {Promise<void>} when it is answered, or the refusal is on screen
 */
async function sendAnswer(booking, answer) {
	sending.value = true
	refusal.value = ''
	const said = comment.value
	let answered = false
	let failed = null
	try {
		await answerBooking(props.vehicle.uuid, booking, answer, said)
		answered = true
	} catch (error) {
		failed = error
	} finally {
		sending.value = false
	}
	// A decline frees the span the header may be counting on.
	emit('changed')
	await load()
	const given = { approve: 'approved', ask: 'asked', decline: 'declined' }[answer]
	if (stands(failed, booking, (row) => row.approval === given && row.approval_by === getCurrentUser()?.uid && row.approval_comment === storedText(said))) {
		answered = true
	} else if (failed !== null) {
		refusal.value = failed instanceof ConflictError
			? t('nextfleet', 'This booking was changed somewhere else. It is shown as it now stands.')
			: refusalWords(failed.message) ?? t('nextfleet', 'The answer was not saved: {reason}', { reason: failureReason(failed) })
	}
	// A refused answer keeps the comment typed for it, to send again.
	if (answered) {
		await openAnswer('', booking.uuid)
	}
}
</script>

<template>
	<section ref="root" class="bookings">
		<div class="bookings__head">
			<h3 tabindex="-1">
				{{ t('nextfleet', 'Bookings') }}
			</h3>
			<NcButton v-if="books" @click="sheet = true">
				{{ t('nextfleet', 'Book') }}
			</NcButton>
			<NcButton v-if="books && free" @click="handover = true">
				{{ t('nextfleet', 'Take it now') }}
			</NcButton>
		</div>

		<NcNoteCard v-if="failure" type="error" :text="failure" />
		<!-- An alert: it shows above the list, away from the row button that was pressed. -->
		<NcNoteCard v-if="refusal"
			type="warning"
			:text="refusal"
			show-alert />
		<NcLoadingIcon v-if="bookings === null && failure === ''" :name="t('nextfleet', 'Loading…')" />
		<p v-else-if="bookings !== null && bookings.length === 0" class="bookings__empty">
			{{ books
				? t('nextfleet', 'No bookings. Book the vehicle before you take it, so nobody else plans on it.')
				: t('nextfleet', 'No bookings.') }}
		</p>

		<div v-for="group in groups" :key="group.key" :class="`bookings__${group.key}`">
			<h4 class="bookings__when">
				{{ group.title }}
			</h4>
			<ul class="bookings__list">
				<li v-for="booking in group.list"
					:key="booking.uuid"
					class="bookings__booking"
					:data-booking="booking.uuid"
					tabindex="-1">
					<div class="bookings__row">
						<span class="bookings__what">
							<span class="bookings__span">{{ spanOf(booking) }}</span>
							<span>{{ booking.user_name }}</span>
							<span v-if="booking.purpose" class="bookings__purpose">{{ booking.purpose }}</span>
							<span class="bookings__state">{{ stateWord(booking) }}</span>
							<span v-if="madeFor(booking)" class="bookings__state">{{ madeFor(booking) }}</span>
							<span v-if="booking.approval_comment" class="bookings__purpose">{{ t('nextfleet', 'Comment: {comment}', { comment: booking.approval_comment }) }}</span>
							<span v-for="flag in booking.flags ?? []" :key="flag" class="bookings__flag">{{ FLAG_WORDS[flag] ?? flag }}</span>
							<span v-if="booking.trip_voided" class="bookings__state">{{ t('nextfleet', 'Trip voided') }}</span>
							<span v-else-if="booking.trip_uuid && !may(booking, 'open_trip')" class="bookings__state">{{ t('nextfleet', 'Trip logged') }}</span>
						</span>
						<!-- Each label names the booking, after the words the button shows: read out of its row,
						     "Change" says not which. -->
						<span v-if="asking !== booking.uuid && answering !== booking.uuid" class="bookings__actions">
							<!-- Decline is offered with every answer, and alone where the booker may no longer book. -->
							<NcButton v-if="may(booking, 'decline')"
								class="bookings__answer-open"
								:aria-label="t('nextfleet', 'Answer the booking {span}', { span: spanOf(booking) })"
								@click="openAnswer(booking.uuid)">
								{{ t('nextfleet', 'Answer') }}
							</NcButton>
							<NcButton v-if="may(booking, 'check_out') && mine(booking)"
								:aria-label="t('nextfleet', 'Take the car, booked {span}', { span: spanOf(booking) })"
								@click="handover = booking">
								{{ t('nextfleet', 'Take the car') }}
							</NcButton>
							<NcButton v-else-if="may(booking, 'check_out')"
								:aria-label="t('nextfleet', 'Hand over to {name}, booked {span}', { name: booking.user_name, span: spanOf(booking) })"
								@click="handover = booking">
								{{ t('nextfleet', 'Hand over to {name}', { name: booking.user_name }) }}
							</NcButton>
							<NcButton v-if="may(booking, 'check_in')"
								:aria-label="t('nextfleet', 'Return the car, booked {span}', { span: spanOf(booking) })"
								@click="handover = booking">
								{{ t('nextfleet', 'Return the car') }}
							</NcButton>
							<NcButton v-if="may(booking, 'log_trip')"
								:aria-label="t('nextfleet', 'Log the trip, booked {span}', { span: spanOf(booking) })"
								@click="emit('log', booking)">
								{{ t('nextfleet', 'Log the trip') }}
							</NcButton>
							<NcButton v-if="may(booking, 'open_trip')"
								variant="tertiary"
								:aria-label="t('nextfleet', 'Show the trip, booked {span}', { span: spanOf(booking) })"
								@click="showTrip(booking.trip_uuid)">
								{{ t('nextfleet', 'Show the trip') }}
							</NcButton>
							<NcButton v-if="may(booking, 'edit')"
								variant="tertiary"
								:aria-label="t('nextfleet', 'Change the booking {span}', { span: spanOf(booking) })"
								@click="sheet = booking">
								{{ t('nextfleet', 'Change') }}
							</NcButton>
							<NcButton v-if="may(booking, 'cancel')"
								class="bookings__cancel"
								variant="tertiary"
								:aria-label="t('nextfleet', 'Cancel booking {span}', { span: spanOf(booking) })"
								@click="ask(booking.uuid)">
								{{ t('nextfleet', 'Cancel booking') }}
							</NcButton>
						</span>
					</div>
					<span v-if="papersOf.has(booking.uuid)" class="bookings__papers">
						<template v-for="paper in papersOf.get(booking.uuid)" :key="paper.uuid">
							<a v-if="paper.name !== null"
								:href="documentUrl(vehicle.uuid, paper.uuid)"
								:aria-label="t('nextfleet', 'Open {name}', { name: paper.name })"
								:title="paper.name"
								@click.prevent="save(booking, paper)">
								<NcIconSvgWrapper :path="mdiPaperclip" :size="20" />
							</a>
							<span v-else class="bookings__flag">{{ t('nextfleet', 'The file is no longer in the Files of whoever attached it') }}</span>
						</template>
						<span v-if="unsaved[booking.uuid]" class="bookings__flag">{{ unsaved[booking.uuid] }}</span>
					</span>
					<!-- Asks once: a cancel has no undo, and someone else's booking may be all they planned on. -->
					<div v-if="asking === booking.uuid" class="bookings__question">
						<span>{{ t('nextfleet', 'Cancel this booking?') }}</span>
						<NcButton :disabled="cancelling" @click="ask('', booking.uuid)">
							{{ t('nextfleet', 'Keep it') }}
						</NcButton>
						<NcButton variant="warning" :disabled="cancelling" @click="cancel(booking)">
							{{ t('nextfleet', 'Yes, cancel it') }}
						</NcButton>
					</div>
					<!-- Each answer goes to the booker with the comment, if any. -->
					<div v-if="answering === booking.uuid" class="bookings__question bookings__answer">
						<NcTextArea v-model="comment"
							:label="t('nextfleet', 'Comment for {name}', { name: booking.user_name })"
							:disabled="sending" />
						<NcButton v-if="may(booking, 'approve')"
							variant="primary"
							:disabled="sending"
							@click="sendAnswer(booking, 'approve')">
							{{ t('nextfleet', 'Approve') }}
						</NcButton>
						<NcButton v-if="may(booking, 'ask')" :disabled="sending" @click="sendAnswer(booking, 'ask')">
							{{ t('nextfleet', 'Ask back') }}
						</NcButton>
						<NcButton v-if="may(booking, 'decline')"
							variant="warning"
							:disabled="sending"
							@click="sendAnswer(booking, 'decline')">
							{{ t('nextfleet', 'Decline') }}
						</NcButton>
						<NcButton variant="tertiary" :disabled="sending" @click="openAnswer('', booking.uuid)">
							{{ t('nextfleet', 'Not now') }}
						</NcButton>
					</div>
				</li>
			</ul>
		</div>

		<BookingSheet v-if="sheet !== null"
			:vehicle="vehicle"
			:booking="sheet === true ? null : sheet"
			@close="sheet = null"
			@saved="saved" />
		<HandoverSheet v-if="handover !== null"
			:vehicle="vehicle"
			:booking="handover === true ? null : handover"
			:last-in="lastIn"
			@close="saved"
			@saved="saved" />
	</section>
</template>

<style scoped>
.bookings {
	margin-top: calc(var(--default-grid-baseline) * 4);
}

.bookings__head {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
}

.bookings__empty,
.bookings__when,
.bookings__purpose {
	color: var(--color-text-maxcontrast);
}

.bookings__when {
	margin: calc(var(--default-grid-baseline) * 2) 0 0;
	font-size: 0.9em;
	text-transform: uppercase;
}

.bookings__list {
	margin: 0;
	padding: 0;
	list-style: none;
}

.bookings__booking {
	border-bottom: 1px solid var(--color-border);
}

.bookings__row {
	display: flex;
	/* At 320 px the buttons go under the words rather than squeezing them to a word a line. */
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: calc(var(--default-grid-baseline) * 2);
}

.bookings__what {
	display: flex;
	flex: 1 1 16em;
	flex-wrap: wrap;
	min-width: 0;
	gap: 0 calc(var(--default-grid-baseline) * 2);
	/* A purpose is free text; at 320 px it breaks rather than pushing the page. */
	overflow-wrap: anywhere;
}

.bookings__span {
	font-weight: bold;
}

.bookings__state {
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}

.bookings__flag {
	font-size: 0.9em;
	color: var(--color-warning-text);
}

.bookings__actions,
.bookings__question {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
}

.bookings__question {
	padding-bottom: calc(var(--default-grid-baseline) * 2);
}

/* The timeline row's paperclips (TimelineRow.vue), so a paper looks the same wherever it hangs. */
.bookings__papers {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
}

.bookings__papers a {
	display: inline-flex;
	/* A finger's worth of target around a small icon. */
	min-width: var(--default-clickable-area);
	min-height: var(--default-clickable-area);
	align-items: center;
	justify-content: center;
	border-radius: var(--border-radius-element, var(--border-radius-large));
}

.bookings__papers a:hover,
.bookings__papers a:focus-visible {
	background-color: var(--color-background-hover);
}
</style>
