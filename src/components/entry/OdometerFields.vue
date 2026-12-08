<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcRadioGroup from '@nextcloud/vue/components/NcRadioGroup'
import NcRadioGroupButton from '@nextcloud/vue/components/NcRadioGroupButton'
import NcTextField from '@nextcloud/vue/components/NcTextField'

import { t } from '../../utils/l10n.js'
import { counterUnitName } from '../../utils/unitWords.js'

const props = defineProps({
	/** @type {import('vue').PropType<ReturnType<typeof import('./useOdometerFields.js').useOdometerFields>>} */
	fields: { type: Object, required: true },
	/** @type {import('vue').PropType<import('../../services/api.types.js').Vehicle>} */
	vehicle: { type: Object, required: true },
	saving: { type: Boolean, required: true },
})

// Taken apart once: the refs stay the sheet's, and each binds by its own name.
const { twoCounters, reads, readOther, counter } = props.fields
</script>

<template>
	<NcRadioGroup v-if="twoCounters"
		:model-value="reads"
		:label="t('nextfleet', 'Which counter')"
		@update:model-value="readOther">
		<NcRadioGroupButton value="main"
			:label="counterUnitName(vehicle.odo_unit)"
			:disabled="saving" />
		<NcRadioGroupButton value="second"
			:label="t('nextfleet', 'Engine hours')"
			:disabled="saving" />
	</NcRadioGroup>
	<!-- An hour Reading kept after hours were switched off is still hours, and no chooser says so. -->
	<NcTextField v-model="counter"
		:label="!twoCounters && reads === 'second' ? t('nextfleet', 'Engine hours') : t('nextfleet', 'Counter reading')"
		:disabled="saving"
		inputmode="numeric"
		autofocus />
</template>
