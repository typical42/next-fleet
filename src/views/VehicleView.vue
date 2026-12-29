<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcButton from '@nextcloud/vue/components/NcButton'
import { useHotKey } from '@nextcloud/vue/composables/useHotKey'
import { computed, ref, watch } from 'vue'

import DueBanner from '../components/DueBanner.vue'
import EntrySheet from '../components/EntrySheet.vue'
import ImportSheet from '../components/ImportSheet.vue'
import KpiHeader from '../components/KpiHeader.vue'
import LeaveVehicle from '../components/LeaveVehicle.vue'
import StatusSheet from '../components/StatusSheet.vue'
import Timeline from '../components/Timeline.vue'
import UnitHint from '../components/UnitHint.vue'
import UnitSheet from '../components/UnitSheet.vue'
import VehicleBookings from '../components/VehicleBookings.vue'
import VehicleDocuments from '../components/VehicleDocuments.vue'
import VehicleOutages from '../components/VehicleOutages.vue'
import VehicleSheet from '../components/VehicleSheet.vue'
import VehicleSticker from '../components/VehicleSticker.vue'
import { useVehiclesStore } from '../store/index.js'
import { may } from '../utils/access.js'
import { nameOf, subtitleOf } from '../utils/words.js'
import { fullMoment } from '../utils/dates.js'
import { holderWords, nextBookingWords } from '../utils/pool.js'
import { statusWords } from '../utils/status.js'
import { t } from '../utils/l10n.js'

const props = defineProps({
	/** @type {import('vue').PropType<import('../services/api.types.js').Vehicle>} */
	vehicle: { type: Object, required: true },
	/** Whether the screen opens with the entry sheet up, as the QR sticker's link asks. */
	enter: { type: Boolean, default: false },
})

defineEmits(['costs'])

const store = useVehiclesStore()
const logs = computed(() => may(props.vehicle, 'log'))
// Overdue is read off the clock only when the vehicle is read again.
const holder = computed(() => holderWords(props.vehicle))
const status = computed(() => statusWords(props.vehicle))
/** Since when, and at which workshop; the overview has room for the status alone. */
const outage = computed(() => {
	const open = props.vehicle.status ?? null
	if (open === null) {
		return ''
	}
	const since = t('nextfleet', 'Since {when}', { when: fullMoment(open.started_at, open.started_at_off) })

	return open.workshop ? `${since} · ${t('nextfleet', 'Workshop: {name}', { name: open.workshop })}` : since
})
const restating = ref(false)
const heading = ref(/** @type {HTMLElement|null} */ (null))

/** @param {boolean} written - whether the status may have changed, by the sheet or before its save */
function restated(written) {
	restating.value = false
	if (written) {
		store.refresh(props.vehicle.uuid)
	}
}

// Read once: the sticker asks for one sheet on arrival. A viewer who scanned it gets none.
const entering = ref(props.enter && logs.value)
const editing = ref(false)
const importing = ref(false)
/** Where the unit sheet was opened from, or false while it is closed. */
const reuniting = ref(/** @type {false|'hint'|'sheet'} */ (false))
/**
 * The timeline row the sheet is open on, or null.
 *
 * @type {import('vue').Ref<import('../services/api.types.js').Entry|null>}
 */
const opened = ref(null)
/**
 * The reminder a new Maintenance Record is to close, from "Done" in the due banner, or null.
 *
 * @type {import('vue').Ref<string|null>}
 */
const closing = ref(null)
/**
 * The returned booking whose trip is being logged, from the Bookings section, or null.
 *
 * @type {import('vue').Ref<import('../services/api.types.js').Booking|null>}
 */
const logging = ref(null)
/**
 * The vehicle's documents as its section last read them; the timeline shows the linked ones.
 *
 * @type {import('vue').Ref<import('../services/api.types.js').Document[]>}
 */
const papers = ref([])

// Each section keeps its own state; the screen only tells them a write happened.
const timeline = ref(null)
const kpis = ref(null)
const bookings = ref(null)
const documents = ref(null)

/**
 * Reads back what a write can change. A booking's row names its trip and whether its counter fell
 * below the one at check-out, so only an expense, which moves no counter, leaves the bookings be.
 *
 * @param {unknown} [entry] - what the sheet wrote; not read here
 * @param {string} [kind] - which kind it wrote; none for an import, which moves the counter
 */
function written(entry, kind) {
	timeline.value?.reload()
	kpis.value?.reload()
	if (kind !== 'expense') {
		bookings.value?.reload()
	}
}

/** A leave the vehicle stayed through changed the role; each list's rows carry what it may do. */
function regranted() {
	timeline.value?.reload()
	bookings.value?.reload()
	documents.value?.reload()
}

// The shell keeps one vehicle screen and swaps the vehicle under it (src/App.vue); a sheet on the
// last one's booking or status would write it onto this one.
watch(() => props.vehicle.uuid, () => {
	logging.value = null
	restating.value = false
})

// `n` starts the screen's primary action (docs/ui.md#details-that-decide-whether-it-feels-easy).
// The shell mounts one screen at a time, so the key belongs here. useHotKey skips a keystroke
// typed into a field or an open sheet.
useHotKey('n', () => {
	if (logs.value) {
		entering.value = true
	}
})
</script>

<template>
	<div class="vehicle">
		<!-- One primary button per screen; here it is the entry
		     (docs/ui.md#details-that-decide-whether-it-feels-easy). -->
		<div class="vehicle__header">
			<div>
				<h2 ref="heading" tabindex="-1">
					{{ nameOf(vehicle) }}
				</h2>
				<p class="vehicle__subtitle">
					{{ subtitleOf(vehicle) }}
				</p>
				<template v-if="status">
					<p class="vehicle__status" :class="`vehicle__status--${status.tone}`">
						{{ status.words }}
					</p>
					<p v-if="outage" class="vehicle__outage">
						{{ outage }}
					</p>
					<p v-if="vehicle.status?.note" class="vehicle__note">
						{{ vehicle.status.note }}
					</p>
				</template>
				<p v-if="holder" class="vehicle__holder" :class="{ 'vehicle__holder--overdue': holder.overdue }">
					{{ holder.words }}
				</p>
				<p v-if="nextBookingWords(vehicle)" class="vehicle__next">
					{{ nextBookingWords(vehicle) }}
				</p>
				<!-- Under the name rather than among the actions: it is about whose car this is. -->
				<LeaveVehicle :vehicle="vehicle" @kept="regranted" />
			</div>
			<div class="vehicle__actions">
				<NcButton v-if="logs" variant="primary" @click="entering = true">
					{{ t('nextfleet', 'New entry') }}
				</NcButton>
				<NcButton v-if="status && may(vehicle, 'edit')" @click="restating = true">
					{{ t('nextfleet', 'Change status') }}
				</NcButton>
				<!-- The shell swaps the screen (src/App.vue). -->
				<NcButton v-if="may(vehicle, 'costs')" @click="$emit('costs')">
					{{ t('nextfleet', 'Costs') }}
				</NcButton>
				<NcButton v-if="may(vehicle, 'edit')" @click="editing = true">
					{{ t('nextfleet', 'Edit vehicle') }}
				</NcButton>
				<!-- The sticker's link opens the entry sheet, which is no use to somebody who adds nothing. -->
				<VehicleSticker v-if="logs" :vehicle="vehicle" />
			</div>
		</div>

		<!-- Above the figures, which it may change. -->
		<UnitHint :vehicle="vehicle" @change="reuniting = 'hint'" />

		<KpiHeader ref="kpis" :vehicle="vehicle" />

		<DueBanner :vehicle="vehicle" @done="closing = $event" />

		<!-- A booking keeps others off the car: on one nobody else has or had access to, there are none. -->
		<VehicleBookings v-if="vehicle.ever_granted"
			ref="bookings"
			:vehicle="vehicle"
			:papers="papers"
			@changed="store.refresh(vehicle.uuid)"
			@log="logging = $event"
			@open="opened = $event" />

		<!-- Above the timeline, which scrolls on without end. -->
		<VehicleDocuments ref="documents" :vehicle="vehicle" @listed="papers = $event" />

		<!-- Its own list: the timeline holds Entries. -->
		<VehicleOutages :vehicle="vehicle" @restate="restating = true" @emptied="heading?.focus()" />

		<!-- One timeline of everything that happened to this vehicle
		     (docs/ui.md#one-timeline-not-a-tab-per-table). -->
		<Timeline ref="timeline"
			:vehicle="vehicle"
			:papers="papers"
			@open="opened = $event"
			@new="entering = true"
			@import="importing = true" />

		<EntrySheet v-if="entering"
			:vehicle="vehicle"
			@close="entering = false"
			@saved="written" />
		<EntrySheet v-if="closing"
			:vehicle="vehicle"
			:closes="closing"
			@close="closing = null"
			@saved="written" />
		<EntrySheet v-if="logging"
			:vehicle="vehicle"
			:booking="logging"
			@close="logging = null"
			@saved="written" />
		<EntrySheet v-if="opened"
			:vehicle="vehicle"
			:entry="opened"
			@close="opened = null"
			@saved="written" />
		<StatusSheet v-if="restating"
			:vehicle="vehicle"
			@close="restated($event)"
			@saved="restated(true)" />
		<!-- A save closes the sheet: the screen reads the saved vehicle from the store. Approval
		     switched off answers the bookings that wait, so their list is read again. -->
		<VehicleSheet v-if="editing"
			:vehicle="vehicle"
			@close="editing = false"
			@import="editing = false; importing = true"
			@units="editing = false; reuniting = 'sheet'"
			@saved="editing = false; bookings?.reload()" />
		<!-- Replaces the vehicle sheet: one dialog, one way out.
		     Result and undo go to the toast. -->
		<ImportSheet v-if="importing"
			:vehicle="vehicle"
			@close="importing = false"
			@imported="importing = false; written()" />
		<!-- Replaces the vehicle sheet too. The undo goes to the toast. -->
		<UnitSheet v-if="reuniting"
			:vehicle="vehicle"
			:from-hint="reuniting === 'hint'"
			@close="reuniting = false"
			@changed="reuniting = false; written()" />
	</div>
</template>

<style scoped>
.vehicle {
	padding: calc(var(--default-grid-baseline) * 4);
}

.vehicle__header {
	display: flex;
	/* The buttons go under the name when both do not fit, rather than squeezing it to a word a line. */
	flex-wrap: wrap;
	align-items: start;
	justify-content: space-between;
	gap: calc(var(--default-grid-baseline) * 2);
}

.vehicle__actions {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
}

.vehicle__subtitle {
	color: var(--color-text-maxcontrast);
}

/* The dot and its colours are the overview's (OverviewView.vue says why). */
.vehicle__status--amber,
.vehicle__status--red {
	font-weight: bold;
}

.vehicle__status--amber::before,
.vehicle__status--red::before {
	content: '';
	display: inline-block;
	inline-size: 0.75em;
	block-size: 0.75em;
	border-radius: 50%;
	background-color: currentColor;
	margin-inline-end: var(--default-grid-baseline);
}

.vehicle__status--amber::before {
	color: var(--color-element-warning, var(--color-warning));
}

.vehicle__status--red::before {
	color: var(--color-element-error, var(--color-error));
}

.vehicle__outage {
	color: var(--color-text-maxcontrast);
	/* A workshop's name may be one long word. */
	overflow-wrap: anywhere;
}

.vehicle__note {
	white-space: pre-line;
	overflow-wrap: anywhere;
}

/* Text, so the text token, as on the overview. */
.vehicle__holder--overdue {
	color: var(--color-warning-text);
	font-weight: bold;
}
</style>
