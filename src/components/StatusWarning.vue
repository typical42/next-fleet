<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { computed } from 'vue'

import { t } from '../utils/l10n.js'
import { statusWords } from '../utils/status.js'

const props = defineProps({
	/** @type {import('vue').PropType<import('../services/api.types.js').Vehicle>} */
	vehicle: { type: Object, required: true },
	/** Whether the sheet warns: each has its own rule. */
	shown: { type: Boolean, required: true },
	/** What the reader makes of the status in this sheet. It never keeps them from going on. */
	advice: { type: String, required: true },
})

const words = computed(() => statusWords(props.vehicle)?.words)
</script>

<template>
	<!-- Always there, so a screen reader says the warning when a changed date brings it. -->
	<div class="status-warning" role="status">
		<NcNoteCard v-if="shown" type="warning" :heading="words">
			<p>{{ advice }}</p>
			<p v-if="vehicle.status?.note" class="status-warning__note">
				{{ t('nextfleet', 'Note: {note}', { note: vehicle.status.note }) }}
			</p>
		</NcNoteCard>
	</div>
</template>

<style scoped>
/* Out of the sheet's grid while empty, so it takes no gap there. Without a box of its own
   (display: none or contents) a screen reader would not know the region. */
.status-warning:empty {
	position: absolute;
}

.status-warning__note {
	overflow-wrap: anywhere;
	white-space: pre-line;
}
</style>
