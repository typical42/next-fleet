<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import { placeDropdown } from '../../utils/dropdown.js'
import { t } from '../../utils/l10n.js'
import { keepPicker } from './fields.js'
import { formatCount } from '../../utils/numbers.js'

const props = defineProps({
	/** @type {import('vue').PropType<ReturnType<typeof import('./useTripFields.js').useTripFields>>} */
	fields: { type: Object, required: true },
	saving: { type: Boolean, required: true },
})

// Taken apart once: the refs stay the sheet's, and each binds by its own name.
const {
	departure, arrival, knows, startOdo, endOdo, distance, tripCounters, ownNewTrip, last,
	startWhereLastEnded, category, categories, purpose, purposeList, fromLabel, toLabel, placeList,
	partner, partnerList, tripWords,
} = props.fields
</script>

<template>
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

	<!-- Whole kilometres or hours: a comma or a point groups thousands, as the app writes them
	     (docs/ui.md#languages). -->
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

<style scoped>
.sheet__last {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: var(--default-grid-baseline);
	color: var(--color-text-maxcontrast);
}
</style>
