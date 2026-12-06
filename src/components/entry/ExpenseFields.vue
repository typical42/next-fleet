<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import { placeDropdown } from '../../utils/dropdown.js'
import { t } from '../../utils/l10n.js'
import { keepPicker } from './fields.js'
import { moneySaved } from '../../utils/numbers.js'

const props = defineProps({
	/** @type {import('vue').PropType<ReturnType<typeof import('./useExpenseFields.js').useExpenseFields>>} */
	fields: { type: Object, required: true },
	/** @type {import('vue').PropType<ReturnType<typeof import('./useCostFields.js').useCostFields>>} */
	costs: { type: Object, required: true },
	/** @type {import('vue').PropType<import('../../services/api.types.js').Vehicle>} */
	vehicle: { type: Object, required: true },
	saving: { type: Boolean, required: true },
})

// Taken apart once: the refs stay the sheet's, and each binds by its own name.
const { spent, spentOn, spentOns } = props.fields
const { costAt, vatRate, notes } = props.costs
</script>

<template>
	<NcTextField v-model="spent"
		:label="t('nextfleet', 'Amount')"
		:helper-text="moneySaved(spent, vehicle.currency)"
		:disabled="saving"
		inputmode="decimal"
		autofocus />
	<NcSelect v-model="spentOn"
		:options="spentOns"
		:input-label="t('nextfleet', 'Category')"
		:disabled="saving"
		:searchable="false"
		:calculate-position="placeDropdown"
		label="label" />
	<NcDateTimePickerNative v-model="costAt"
		type="datetime-local"
		:label="t('nextfleet', 'Date')"
		:disabled="saving"
		@keydown.esc.stop="keepPicker" />
	<!-- Clearable to "not stated", as on a fill-up. -->
	<NcTextField v-model="vatRate"
		:label="t('nextfleet', 'VAT rate (%)')"
		:disabled="saving"
		inputmode="decimal" />
	<NcTextArea v-model="notes"
		class="sheet__wide"
		:label="t('nextfleet', 'Notes')"
		:disabled="saving" />
</template>
