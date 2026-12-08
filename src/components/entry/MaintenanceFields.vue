<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import { placeDropdown } from '../../utils/dropdown.js'
import { t } from '../../utils/l10n.js'
import { keepPicker } from './fields.js'
import { moneySaved } from '../../utils/numbers.js'
import { reminderTitle } from '../../utils/reminders.js'

const props = defineProps({
	/** @type {import('vue').PropType<ReturnType<typeof import('./useMaintenanceFields.js').useMaintenanceFields>>} */
	fields: { type: Object, required: true },
	/** @type {import('vue').PropType<ReturnType<typeof import('./useCostFields.js').useCostFields>>} */
	costs: { type: Object, required: true },
	/** @type {import('vue').PropType<import('../../services/api.types.js').Vehicle>} */
	vehicle: { type: Object, required: true },
	saving: { type: Boolean, required: true },
})

// Taken apart once: the refs stay the sheet's, and each binds by its own name.
const { title, cost, workType, workTypes, vendor, vendors, vendorList, closable, closing, closesLabel, pick } = props.fields
const { costAt, vatRate, entryOdo, entrySecond, twoCounters, notes } = props.costs
</script>

<template>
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

<style scoped>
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
</style>
