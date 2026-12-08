<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import { placeDropdown } from '../../utils/dropdown.js'
import { t } from '../../utils/l10n.js'
import { keepPicker } from './fields.js'
import { moneySaved } from '../../utils/numbers.js'

const props = defineProps({
	/** @type {import('vue').PropType<ReturnType<typeof import('./useEnergyFields.js').useEnergyFields>>} */
	fields: { type: Object, required: true },
	/** @type {import('vue').PropType<ReturnType<typeof import('./useCostFields.js').useCostFields>>} */
	costs: { type: Object, required: true },
	/** @type {import('vue').PropType<import('../../services/api.types.js').Vehicle>} */
	vehicle: { type: Object, required: true },
	saving: { type: Boolean, required: true },
})

// Taken apart once: the refs stay the sheet's, and each binds by its own name.
const {
	energy, energies, amount, amountLabel, total, station, stationList, stations, unitPrice,
	priceLabel, electric, where, isDc, fullTank, missedPrevious, consumptionNeeds,
} = props.fields
const { costAt, entryOdo, entrySecond, twoCounters, vatRate } = props.costs
</script>

<template>
	<NcSelect v-model="energy"
		:options="energies"
		:input-label="t('nextfleet', 'Energy')"
		:disabled="saving"
		:clearable="false"
		:searchable="false"
		:calculate-position="placeDropdown"
		label="label" />
	<NcDateTimePickerNative v-model="costAt"
		type="datetime-local"
		:label="t('nextfleet', 'Date')"
		:disabled="saving"
		@keydown.esc.stop="keepPicker" />

	<!-- A comma or a point is the decimal mark here, unlike in a counter field
	     (src/utils/numbers.js). -->
	<NcTextField v-model="amount"
		:label="amountLabel"
		:disabled="saving"
		inputmode="decimal"
		autofocus />
	<NcTextField v-model="total"
		:label="t('nextfleet', 'Total price')"
		:helper-text="moneySaved(total, vehicle.currency)"
		:disabled="saving"
		inputmode="decimal" />
	<!-- After the money: pump and receipt are read first, the dashboard last. -->
	<NcTextField v-model="entryOdo"
		:label="t('nextfleet', 'Counter reading')"
		:helper-text="entryOdo.trim() === '' ? consumptionNeeds : ''"
		:disabled="saving"
		inputmode="numeric" />
	<NcTextField v-if="twoCounters"
		v-model="entrySecond"
		:label="t('nextfleet', 'Engine hours')"
		:disabled="saving"
		inputmode="numeric" />
	<NcTextField v-model="station"
		:label="t('nextfleet', 'Station')"
		:disabled="saving"
		:list="stationList" />
	<datalist :id="stationList">
		<option v-for="name in stations" :key="name" :value="name" />
	</datalist>
	<NcTextField v-model="unitPrice"
		:label="priceLabel"
		:disabled="saving"
		inputmode="decimal" />
	<!-- Clearable to "not stated", which is not zero (docs/architecture.md#data-model). -->
	<NcTextField v-model="vatRate"
		:label="t('nextfleet', 'VAT rate (%)')"
		:disabled="saving"
		inputmode="decimal" />

	<template v-if="electric">
		<NcRadioGroup v-model="where"
			class="sheet__wide"
			:label="t('nextfleet', 'Where')">
			<NcRadioGroupButton value="home"
				:label="t('nextfleet', 'Home')"
				:disabled="saving" />
			<NcRadioGroupButton value="public"
				:label="t('nextfleet', 'Public')"
				:disabled="saving" />
		</NcRadioGroup>
		<!-- Direct current only at a public charger: no wall box delivers it. -->
		<NcFormBoxSwitch v-if="where === 'public'"
			v-model="isDc"
			class="sheet__wide"
			:label="t('nextfleet', 'DC fast charging')"
			:disabled="saving" />
	</template>

	<NcFormBoxSwitch v-model="fullTank"
		class="sheet__wide"
		:label="electric ? t('nextfleet', 'Charged to full') : t('nextfleet', 'Full tank')"
		:disabled="saving" />
	<NcFormBoxSwitch v-model="missedPrevious"
		class="sheet__wide"
		:label="t('nextfleet', 'Missed the previous one')"
		:description="t('nextfleet', 'A fill-up went unrecorded before this one.')"
		:disabled="saving" />
</template>
