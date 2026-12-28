<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import { computed, ref } from 'vue'

import WorkshopField from './WorkshopField.vue'
import { changeOutage, ConflictError, listOutages, NotFoundError } from '../services/api.js'
import { toPicker } from '../utils/dates.js'
import { failureWords } from '../utils/failures.js'
import { t } from '../utils/l10n.js'
import { retriedEdit } from '../utils/retried.js'
import { outageRefusal, STATUS_WORDS, statedMoment } from '../utils/status.js'

/**
 * Corrects an outage that is over. The open one is the vehicle's status, which StatusSheet changes.
 */
const props = defineProps({
	/** The vehicle's uuid. */
	vehicle: { type: String, required: true },
	/** @type {import('vue').PropType<import('../services/api.types.js').Outage>} */
	outage: { type: Object, required: true },
})

const emit = defineEmits(['close', 'saved'])

/** The row the next write is checked against: the prop's, until a refused write reads a newer one. */
const held = ref(props.outage)
/** The moments as the pickers were opened on them, which an untouched one goes back as. */
const start = { at: props.outage.started_at, off: props.outage.started_at_off, tz: props.outage.started_at_tz }
const end = { at: /** @type {number} */ (props.outage.ended_at), off: props.outage.ended_at_off ?? 0, tz: props.outage.ended_at_tz }

const from = ref(/** @type {Date|null} */ (toPicker(start.at, start.off)))
const until = ref(/** @type {Date|null} */ (toPicker(end.at, end.off)))
const workshop = ref(props.outage.workshop ?? '')
const note = ref(props.outage.note ?? '')

const saving = ref(false)
const failure = ref('')
/** The save was refused because the outage moved on; the next one reads it back first. */
const stale = ref(false)
/** Whether a save was tried: what stands may be a try whose answer never came. */
const tried = ref(false)
const edition = retriedEdit()

const action = computed(() => {
	if (stale.value) {
		return t('nextfleet', 'Save anyway')
	}

	return failure.value ? t('nextfleet', 'Try again') : t('nextfleet', 'Save')
})

/** @return {Record<string, unknown>} what the sheet writes; the expected day says nothing once it is over */
function fields() {
	const began = statedMoment(from.value, start)
	const ended = statedMoment(until.value, end, began)

	return {
		started_at: began.at,
		started_at_off: began.off,
		started_at_tz: began.tz,
		ended_at: ended.at,
		ended_at_off: ended.off,
		ended_at_tz: ended.tz,
		...(props.outage.status === 'workshop' ? { workshop: workshop.value } : {}),
		note: note.value,
	}
}

/** @return {Promise<import('../services/api.types.js').Outage|null>} the outage as stored now, null when it is gone */
async function reread() {
	return (await listOutages(props.vehicle)).find((one) => one.uuid === props.outage.uuid) ?? null
}

/**
 * One attempt. A refusal leaves the sheet open with every value intact
 * (docs/ui.md#the-entry-sheet-in-detail).
 */
async function save() {
	saving.value = true
	tried.value = true
	failure.value = ''
	try {
		if (stale.value) {
			const read = await reread()
			if (read === null) {
				throw new NotFoundError('The outage was deleted since it was read')
			}
			held.value = read
			stale.value = false
		}
		await edition.send(fields(), held.value, (row, sent) => changeOutage(props.vehicle, row, sent), reread)
		emit('saved')
	} catch (error) {
		if (error instanceof ConflictError) {
			stale.value = true
		} else {
			failure.value = outageRefusal(error) ?? failureWords(error)
		}
	} finally {
		saving.value = false
	}
}

/** Esc in a date field belongs to the picker the browser opened (VehicleSheet.vue says why). */
function keepPicker() {}

/** A sheet that is mid-save has values nobody has an answer for yet, so it does not close. */
function requestClose() {
	if (!saving.value) {
		emit('close', tried.value)
	}
}
</script>

<template>
	<NcDialog :name="t('nextfleet', 'Change past status')"
		:open="true"
		size="small"
		@update:open="requestClose">
		<div class="sheet" @keydown.esc.stop="requestClose">
			<NcNoteCard v-if="failure" type="error" :text="failure" />
			<NcNoteCard v-else-if="stale"
				type="warning"
				:text="t('nextfleet', 'The status was changed somewhere else while you had it open. Saving again writes your values over that change.')" />

			<p class="sheet__status">
				{{ STATUS_WORDS[outage.status]() }}
			</p>
			<NcDateTimePickerNative v-model="from"
				type="datetime-local"
				:label="t('nextfleet', 'Since')"
				:disabled="saving"
				@keydown.esc.stop="keepPicker" />
			<NcDateTimePickerNative v-model="until"
				type="datetime-local"
				:label="t('nextfleet', 'Until')"
				:disabled="saving"
				@keydown.esc.stop="keepPicker" />
			<WorkshopField v-if="outage.status === 'workshop'"
				v-model="workshop"
				:vehicle="vehicle"
				:disabled="saving" />
			<NcTextArea v-model="note"
				:label="t('nextfleet', 'Note')"
				:disabled="saving" />
		</div>

		<template #actions>
			<NcButton :disabled="saving" @click="requestClose">
				{{ t('nextfleet', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary" :disabled="saving" @click="save">
				{{ action }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<style scoped>
.sheet {
	display: grid;
	gap: calc(var(--default-grid-baseline) * 2);
}

.sheet__status {
	font-weight: bold;
}
</style>
