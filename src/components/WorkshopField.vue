<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { onMounted, ref, useId } from 'vue'

import { listOutages, maintenancePrefill } from '../services/api.js'
import { t } from '../utils/l10n.js'

const props = defineProps({
	/** The vehicle's uuid: a workshop is suggested on the vehicle that was there. */
	vehicle: { type: String, required: true },
	disabled: { type: Boolean, default: false },
})

const name = defineModel({ type: String, required: true })

const listId = useId()
const suggestions = ref(/** @type {string[]} */ ([]))

// Not awaited by the sheet: a list that cannot be read is no reason to keep the name from being typed.
onMounted(async () => {
	const now = new Date()
	const [outages, vendors] = await Promise.all([
		listOutages(props.vehicle).then((list) => list.map((one) => one.workshop)).catch(() => []),
		maintenancePrefill(props.vehicle, Math.floor(now.getTime() / 1000), -now.getTimezoneOffset()).then((answer) => answer.vendors).catch(() => []),
	])
	suggestions.value = [...new Set([...outages, ...vendors])].filter((one) => one !== null)
})
</script>

<template>
	<!-- One root, so a sheet lays the two out as one field. -->
	<div>
		<NcTextField v-model="name"
			:label="t('nextfleet', 'Workshop')"
			:maxlength="255"
			:disabled="disabled"
			:list="listId" />
		<datalist :id="listId">
			<option v-for="one in suggestions" :key="one" :value="one" />
		</datalist>
	</div>
</template>
