<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationList from '@nextcloud/vue/components/NcAppNavigationList'
import NcAppNavigationNew from '@nextcloud/vue/components/NcAppNavigationNew'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { computed, onMounted, ref, watch } from 'vue'

import UndoToast from './components/UndoToast.vue'
import VehicleList from './components/VehicleList.vue'
import VehicleSheet from './components/VehicleSheet.vue'
import { listPartners, settingsUrl } from './services/api.js'
import { useInboxStore } from './store/inbox.js'
import { useVehiclesStore } from './store/index.js'
import { usePreferencesStore } from './store/preferences.js'
import { failureWords } from './utils/failures.js'
import InboxView from './views/InboxView.vue'
import OverviewView from './views/OverviewView.vue'
import PartnersView from './views/PartnersView.vue'
import ReportsView from './views/ReportsView.vue'
import StatisticsView from './views/StatisticsView.vue'
import VehicleView from './views/VehicleView.vue'
import { may } from './utils/access.js'
import { t } from './utils/l10n.js'

const store = useVehiclesStore()
const preferences = usePreferencesStore()
const inbox = useInboxStore()

/**
 * The vehicle the content area shows; empty means the overview (docs/ui.md#screens). A reminder
 * notification opens the app on its vehicle with `?vehicle=`.
 */
const landing = new URLSearchParams(window.location.search)
const selected = ref(landing.get('vehicle') ?? '')
/** Whether the vehicle's screen opens with the entry sheet up (docs/ui.md#the-qr-shortcut). */
const arrivedToEnter = ref(landing.get('entry') === 'new')
if (arrivedToEnter.value) {
	landing.delete('entry')
	const rest = landing.toString()
	window.history.replaceState(window.history.state, '', `${window.location.pathname}${rest === '' ? '' : `?${rest}`}`)
}
/** Whether the content area shows the reports instead, which belong to no one vehicle. */
const reporting = ref(false)
/** Whether it shows the inbox, whose files belong to no vehicle yet. */
const sorting = ref(false)
/** Whether it shows the statistics, which read one vehicle or all of them. */
const counting = ref(false)
/** Whether it shows the partner list, which belongs to the owner and to no one vehicle. */
const partnering = ref(false)
/** Counts the clicks on the entry: each one opens the list anew, also from one partner opened. */
const partnerVisit = ref(0)
/** The vehicle the statistics open on; empty for every vehicle. */
const counted = ref('')
const creating = ref(false)
const failure = ref('')
/** Until the fleet is read, an empty store is no empty fleet, and the overview would say it is. */
const loading = ref(true)

/** Whether the selected vehicle was opened from the overview's list of disposed ones. */
const openedDisposed = ref(false)
// A vehicle disposed of in the edit sheet leaves the navigation, and its screen goes with it. One
// opened from the disposed list stays open, or a sale recorded by mistake could never be set back.
const vehicle = computed(() => store.visible.find((one) => one.uuid === selected.value)
	?? (openedDisposed.value ? store.list.find((one) => one.uuid === selected.value) : undefined))
const disposed = computed(() => store.list.filter((one) => one.lifecycle === 'disposed'))
// Set back to active, it is an ordinary vehicle again whose screen goes when disposed of.
watch(() => store.visible.some((one) => one.uuid === selected.value), (listed) => {
	if (listed) {
		openedDisposed.value = false
	}
})
// Read off what the content area shows, not off `selected`: a vehicle that left the fleet falls
// back to the overview with its uuid still selected.
const overview = computed(() => !reporting.value && !sorting.value && !counting.value && !partnering.value && !vehicle.value)
// The list is the vehicle owner's (ADR 0013): a driver of somebody else's car has none to keep.
const owner = computed(() => store.list.some((one) => may(one, 'own')))
/** Whether the entry shows without `owner` (docs/ui.md#screens-follow-the-role). */
const keepsPartners = ref(false)
// Not read again: a trip since the start may have added partners, and a reload is what drops them.
watch(owner, (now, before) => {
	if (before && !now) {
		keepsPartners.value = true
	}
})

onMounted(load)

/** Reading the fleet is the one request the shell makes on its own, so it reports its own failure. */
async function load() {
	failure.value = ''
	loading.value = true
	try {
		await store.load()
	} catch (error) {
		failure.value = failureWords(error)
	} finally {
		loading.value = false
	}

	// Read here, not by the screen that asks, which would ask on every navigation. Silent: missing
	// preferences cost a hint (CompleteHint.vue), a red card would cover a working screen.
	try {
		await preferences.load()
	} catch {
		// The hint asks nothing until it knows what was already answered.
	}

	// For the count in the navigation; silent for the same reason. The screen reads it again.
	if (preferences.inboxFolder !== null) {
		try {
			await inbox.load()
		} catch {
			// The entry shows without a count.
		}
	}

	// For the entry only; silent for the same reason. The screen reads the list again.
	if (!owner.value) {
		try {
			keepsPartners.value = (await listPartners()).length > 0
		} catch {
			// The entry shows from the next load on.
		}
	}
}

/**
 * @param {import('./services/api.types.js').Vehicle} created - the vehicle the sheet just added
 */
function open(created) {
	creating.value = false
	show(created.uuid)
}

/**
 * @param {string} uuid - the vehicle whose screen to show
 */
function show(uuid) {
	reporting.value = false
	sorting.value = false
	counting.value = false
	partnering.value = false
	arrivedToEnter.value = false
	openedDisposed.value = disposed.value.some((one) => one.uuid === uuid)
	selected.value = uuid
}

/** No vehicle stays selected: a report picks its own, sold ones included. */
function report() {
	selected.value = ''
	sorting.value = false
	counting.value = false
	partnering.value = false
	reporting.value = true
}

/** No vehicle stays selected: the sheet picks one per file. */
function sort() {
	selected.value = ''
	reporting.value = false
	counting.value = false
	partnering.value = false
	sorting.value = true
}

/**
 * No vehicle stays selected: the screen has its own filter, sold ones included.
 *
 * @param {string} uuid - the vehicle to open on; empty for every vehicle
 */
function count(uuid) {
	selected.value = ''
	reporting.value = false
	sorting.value = false
	partnering.value = false
	arrivedToEnter.value = false
	counted.value = uuid
	counting.value = true
}

/** No vehicle stays selected: all of the owner's vehicles share the list. */
function partners() {
	selected.value = ''
	reporting.value = false
	sorting.value = false
	counting.value = false
	arrivedToEnter.value = false
	partnerVisit.value++
	partnering.value = true
}
</script>

<template>
	<NcContent app-name="nextfleet">
		<NcAppNavigation :aria-label="t('nextfleet', 'Vehicles')">
			<template #default>
				<NcAppNavigationNew :text="t('nextfleet', 'New vehicle')" @click="creating = true" />
			</template>
			<template #list>
				<NcAppNavigationItem :name="t('nextfleet', 'Overview')"
					:active="overview"
					@click="show('')" />
				<NcAppNavigationItem v-if="preferences.inboxFolder !== null"
					:name="t('nextfleet', 'Inbox')"
					:active="sorting"
					@click="sort">
					<template #counter>
						<NcCounterBubble v-if="inbox.count > 0" :count="inbox.count" />
					</template>
				</NcAppNavigationItem>
				<VehicleList :vehicles="store.visible"
					:selected="selected"
					@select="show" />
			</template>
			<template #footer>
				<NcAppNavigationList class="app__footer">
					<NcAppNavigationItem :name="t('nextfleet', 'Statistics')"
						:active="counting"
						@click="count('')" />
					<NcAppNavigationItem v-if="owner || keepsPartners"
						:name="t('nextfleet', 'Partners')"
						:active="partnering"
						@click="partners" />
					<NcAppNavigationItem :name="t('nextfleet', 'Reports')"
						:active="reporting"
						@click="report" />
					<NcAppNavigationItem :name="t('nextfleet', 'Settings')" :href="settingsUrl()" />
				</NcAppNavigationList>
			</template>
		</NcAppNavigation>
		<NcAppContent>
			<NcLoadingIcon v-if="loading"
				class="app__loading"
				:size="64"
				:name="t('nextfleet', 'Loading…')" />
			<!-- A fleet that did not arrive is not an empty fleet: offering to create the first
			     vehicle there teaches the wrong thing and hides the retry. -->
			<NcEmptyContent v-else-if="failure"
				:name="t('nextfleet', 'The fleet could not be loaded')"
				:description="failure">
				<template #action>
					<NcButton variant="primary" @click="load">
						{{ t('nextfleet', 'Try again') }}
					</NcButton>
				</template>
			</NcEmptyContent>
			<!-- The whole fleet rather than the visible one: a sold vehicle's logbook is still kept
			     (docs/architecture.md#logbook-mode). -->
			<ReportsView v-else-if="reporting" :vehicles="store.list" />
			<InboxView v-else-if="sorting" :vehicles="store.visible" />
			<!-- The whole fleet rather than the visible one: a sold vehicle's years still
			     count. -->
			<StatisticsView v-else-if="counting" :vehicles="store.list" :vehicle="counted" />
			<!-- The whole fleet, to name the vehicle of each trip, sold ones included. -->
			<PartnersView v-else-if="partnering" :key="partnerVisit" :vehicles="store.list" />
			<VehicleView v-else-if="vehicle"
				:vehicle="vehicle"
				:enter="arrivedToEnter"
				@costs="count(vehicle.uuid)" />
			<OverviewView v-else
				:vehicles="store.visible"
				:disposed="disposed"
				@new="creating = true"
				@select="show" />
		</NcAppContent>
		<VehicleSheet v-if="creating" @close="creating = false" @created="open" />
		<!-- Outside the screens: a delete takes the screen that asked for it with the vehicle, and
		     the way back has to outlive both. -->
		<UndoToast />
	</NcContent>
</template>

<style scoped>
/* Where the overview's first line would start, so the screen does not jump when it arrives. */
.app__loading {
	margin-block-start: calc(var(--default-grid-baseline) * 16);
}

/* Both navigation lists shrink by default, which cuts the footer's last link off on a short
   screen. The vehicle list scrolls; the footer's links stay whole. */
.app__footer {
	flex-shrink: 0;
}
</style>
