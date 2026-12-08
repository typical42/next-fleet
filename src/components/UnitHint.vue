<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { computed, ref } from 'vue'

import { usePreferencesStore } from '../store/preferences.js'
import { may } from '../utils/access.js'
import { unitInSentence } from '../utils/unitWords.js'
import { t } from '../utils/l10n.js'
import { unitsInQuestion } from '../utils/units.js'
import { failureWords } from '../utils/failures.js'

const props = defineProps({
	/** @type {import('vue').PropType<import('../services/api.types.js').Vehicle>} */
	vehicle: { type: Object, required: true },
})

defineEmits(['change'])

const preferences = usePreferencesStore()

/** Why "Keep" did not stick, if it did not. */
const failure = ref('')

/**
 * The units worth asking about. A vehicle created before vehicles named their units took
 * kilometres and litres whatever its owner measured in, so only such a vehicle is asked about
 * (docs/ui.md#changing-units). Empty until the preferences arrive: an unread dismissal is not
 * an absent one.
 */
const asked = computed(() => {
	const since = preferences.unitsSince
	if (!preferences.loaded || since === null || !may(props.vehicle, 'own')
		|| (props.vehicle.created_at ?? since) >= since || preferences.isUnitsDismissed(props.vehicle.uuid)) {
		return []
	}

	return unitsInQuestion(props.vehicle, preferences.unitDefaults)
})

const words = computed(() => asked.value
	.map((one) => t('nextfleet', '{from} instead of {to}', { from: unitInSentence(one.from), to: unitInSentence(one.to) }))
	.join(', '))

/** "Keep" answers the question for good, on every machine. */
async function keep() {
	failure.value = ''
	try {
		await preferences.dismissUnits(props.vehicle.uuid)
	} catch (error) {
		// The hint stays: a dismissal the server never took would be back on the next load.
		failure.value = failureWords(error)
	}
}
</script>

<template>
	<div v-if="asked.length > 0" class="unit-hint">
		<NcNoteCard v-if="failure" type="error" :text="failure" />
		<NcNoteCard type="info" :heading="t('nextfleet', 'Are these the units you measure in?')">
			<p>
				{{ t('nextfleet', 'This vehicle uses {units}. It was created before vehicles had their own units.', { units: words }) }}
			</p>
			<div class="unit-hint__actions">
				<NcButton variant="secondary" @click="$emit('change')">
					{{ t('nextfleet', 'Change units') }}
				</NcButton>
				<NcButton variant="tertiary" @click="keep">
					{{ t('nextfleet', 'Keep') }}
				</NcButton>
			</div>
		</NcNoteCard>
	</div>
</template>

<style scoped>
.unit-hint__actions {
	display: flex;
	flex-wrap: wrap;
	gap: var(--default-grid-baseline);
	margin-top: var(--default-grid-baseline);
}
</style>
