<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, onMounted, ref } from 'vue'

import { getPreferences, logbookUrl, mileageClaimUrl } from '../services/api.js'
import { may } from '../utils/access.js'
import { nameOf } from '../utils/words.js'
import { t } from '../utils/l10n.js'
import { DISTANCE, hasFactor } from '../utils/units.js'
import { placeDropdown } from '../utils/dropdown.js'
import { failureWords } from '../utils/failures.js'

const props = defineProps({
	/**
	 * The whole fleet, sold vehicles included: a logbook is kept for years after its vehicle is
	 * gone (docs/architecture.md#logbook-mode).
	 *
	 * @type {import('vue').PropType<import('../services/api.types.js').Vehicle[]>}
	 */
	vehicles: { type: Array, required: true },
})

/** The keys of the countries that print a logbook. @type {import('vue').Ref<string[]>} */
const printing = ref([])
/** The keys of the countries that print a mileage claim. @type {import('vue').Ref<string[]>} */
const claiming = ref([])
const loaded = ref(false)
const failure = ref('')

/**
 * Whether the vehicle's country prints a logbook, and whether a claim: each route answers 404
 * where there is none, and the claim also for a vehicle counting hours, which no rate per
 * distance values. The claim puts money on the trips, so it needs the costs.
 *
 * @param {import('../services/api.types.js').Vehicle} vehicle - one of the fleet
 * @return {{ logbook: boolean, claim: boolean }} which pages it has
 */
function pagesOf(vehicle) {
	const country = vehicle.jurisdiction ?? ''
	return {
		logbook: printing.value.includes(country),
		claim: claiming.value.includes(country) && hasFactor(DISTANCE, vehicle.odo_unit) && may(vehicle, 'costs'),
	}
}

// A vehicle with neither page would open only 404s, so it is not offered.
const options = computed(() => props.vehicles
	.map((vehicle) => ({ id: vehicle.uuid, label: nameOf(vehicle), ...pagesOf(vehicle) }))
	.filter((one) => one.logbook || one.claim))

/** The uuid chosen; until somebody chooses, the first vehicle on offer is. */
const chosen = ref('')
const selected = computed(() => options.value.find((one) => one.id === chosen.value) ?? options.value[0] ?? null)

// The reader's own year: the export sorts trips by the date the driver saw
// (docs/architecture.md#the-fahrtenbuch-export). Last year's until the end of February, when the
// reports printed are the tax return's.
const today = new Date()
const year = ref(String(today.getFullYear() - (today.getMonth() < 2 ? 1 : 0)))
// The route answers anything but four digits with a 400.
const valid = computed(() => /^\d{4}$/.test(year.value.trim()))

const logbookHref = computed(() => selected.value && valid.value
	? logbookUrl(selected.value.id, year.value.trim())
	: undefined)
const claimHref = computed(() => selected.value && valid.value
	? mileageClaimUrl(selected.value.id, year.value.trim())
	: undefined)

onMounted(async () => {
	try {
		const settings = await getPreferences()
		printing.value = settings.jurisdictions.filter((one) => one.logbook_export).map((one) => one.key)
		claiming.value = settings.jurisdictions.filter((one) => one.mileage_claim).map((one) => one.key)
		loaded.value = true
	} catch (error) {
		failure.value = failureWords(error)
	}
})
</script>

<template>
	<div class="reports">
		<h2>{{ t('nextfleet', 'Reports') }}</h2>
		<NcNoteCard v-if="failure" type="error" :text="failure" />
		<template v-else-if="loaded">
			<NcEmptyContent v-if="options.length === 0"
				:name="t('nextfleet', 'No logbook to print')"
				:description="t('nextfleet', 'The logbook of each vehicle prints here, once there is a vehicle.')" />
			<section v-else class="reports__logbook">
				<h3>{{ t('nextfleet', 'Logbook') }}</h3>
				<p>{{ t('nextfleet', 'The trips of one vehicle in one year, on a page your browser prints.') }} {{ t('nextfleet', 'Not reviewed by a lawyer.') }}</p>
				<NcSelect :model-value="selected"
					:options="options"
					:input-label="t('nextfleet', 'Vehicle')"
					:clearable="false"
					label="label"
					searchable
					:calculate-position="placeDropdown"
					@update:model-value="chosen = $event?.id ?? chosen" />
				<NcTextField v-model="year"
					:label="t('nextfleet', 'Year')"
					inputmode="numeric"
					:error="!valid"
					:helper-text="valid ? '' : t('nextfleet', 'A year is four digits')" />
				<!-- Links to pages in a tab of their own, not requests: each is a page the browser
				     prints, and the app stays where it was. -->
				<div class="reports__actions">
					<NcButton v-if="selected?.logbook"
						class="reports__open-logbook"
						:href="logbookHref"
						:disabled="logbookHref === undefined"
						target="_blank"
						variant="primary">
						{{ t('nextfleet', 'Open logbook') }}
					</NcButton>
					<NcButton v-if="selected?.claim"
						class="reports__open-claim"
						:href="claimHref"
						:disabled="claimHref === undefined"
						target="_blank">
						{{ t('nextfleet', 'Open mileage claim') }}
					</NcButton>
				</div>
				<p v-if="selected?.claim" class="reports__hint">
					{{ t('nextfleet', 'The mileage claim values the business trips at the rate set by the country the vehicle is kept under. Commutes are not on it.') }}
				</p>
				<p v-if="selected?.claim" class="reports__hint">
					{{ t('nextfleet', 'The flat rate applies only to vehicles that are not business assets.') }}
				</p>
			</section>
		</template>
	</div>
</template>

<style scoped>
.reports {
	padding: calc(var(--default-grid-baseline) * 4);
}

.reports__logbook {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	gap: calc(var(--default-grid-baseline) * 3);
	max-width: 400px;
}

.reports__logbook > :deep(.select),
.reports__logbook > :deep(.input-field) {
	width: 100%;
}

.reports__actions {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
}

.reports__hint {
	color: var(--color-text-maxcontrast);
}
</style>
