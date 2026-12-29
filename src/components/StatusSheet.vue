<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { getCurrentUser } from '@nextcloud/auth'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import { computed, onBeforeUnmount, reactive, ref, shallowRef } from 'vue'

import WorkshopField from './WorkshopField.vue'
import { changeOutage, ConflictError, endOutage, getVehicle, listOutages, OutageConflictError, setStatus } from '../services/api.js'
import { formatDay, fromPicker, parseDay, toPicker } from '../utils/dates.js'
import { failureWords } from '../utils/failures.js'
import { t } from '../utils/l10n.js'
import { retriedCreate, retriedEdit } from '../utils/retried.js'
import { outageRefusal, STATUS_WORDS, statedMoment } from '../utils/status.js'

const props = defineProps({
	/** @type {import('vue').PropType<import('../services/api.types.js').Vehicle>} */
	vehicle: { type: Object, required: true },
})

const emit = defineEmits(['close', 'saved'])

/** The status the next write is checked against: the prop's, until a refused write reads a newer one. */
const held = ref(props.vehicle.status ?? null)
/**
 * The outage once a lost try turned out to have ended it: another time picked since changes that end.
 *
 * @type {import('vue').Ref<import('../services/api.types.js').Outage|null>}
 */
const ended = ref(null)
const chosen = ref(held.value?.value ?? 'ready')

/**
 * What each choice says, so a switch starts with empty fields and going back loses nothing. `at` is
 * undefined until the person touches the time, null once they emptied it. Untouched, a new moment is
 * the server's now, since the reader's clock may run ahead of it.
 *
 * @type {Record<string, {at: Date|null|undefined, workshop: string, expectedBack: Date|null, note: string}>}
 */
const drafts = reactive({
	ready: { at: undefined, workshop: '', expectedBack: null, note: '' },
	workshop: { at: undefined, workshop: '', expectedBack: null, note: '' },
	defective: { at: undefined, workshop: '', expectedBack: null, note: '' },
})
if (held.value !== null) {
	Object.assign(drafts[held.value.value], {
		workshop: held.value.workshop ?? '',
		expectedBack: parseDay(held.value.expected_back),
		note: held.value.note ?? '',
	})
}
const draft = computed(() => drafts[chosen.value])

/** The open outage's own start, which only a change under the same status is measured from. */
const heldStart = computed(() => held.value !== null && held.value.value === chosen.value
	? { at: held.value.started_at, off: held.value.started_at_off, tz: held.value.started_at_tz ?? null }
	: null)
/** An untouched new moment is the server's now, so the field shows the time as it goes by. */
const now = ref(new Date())
const ticking = setInterval(() => {
	now.value = new Date()
}, 10_000)
onBeforeUnmount(() => clearInterval(ticking))
const at = computed({
	get: () => {
		if (draft.value.at !== undefined) {
			return draft.value.at
		}

		return heldStart.value === null ? now.value : toPicker(heldStart.value.at, heldStart.value.off)
	},
	set: (/** @type {Date|null} */ picked) => {
		draft.value.at = picked
	},
})

const saving = ref(false)
const failure = ref('')
/** The save was refused because the status moved on; the next one reads it back first. */
const stale = ref(false)
/** Whether a save was tried: what stands may be a try whose answer never came. */
const tried = ref(false)

/** The new outage, one uuid however often it is sent (docs/api.md#retried-creates). */
const creation = shallowRef(retriedCreate())
const edition = retriedEdit()
/** An end says who made it, so the reader's own is told from another's (retriedEdit()). */
const ending = retriedEdit((row, fields) => row.ended_at !== null
	&& row.ended_by === getCurrentUser()?.uid
	&& (fields.ended_at === undefined || row.ended_at === fields.ended_at))

/** The outage a lost try may have started keeps its status, so the choice waits for an answer. */
const locked = computed(() => creation.value.unsure.value || creation.value.landed.value)
const idle = computed(() => chosen.value === 'ready' && held.value === null && !stale.value)

const action = computed(() => {
	if (stale.value) {
		return t('nextfleet', 'Save anyway')
	}

	return failure.value ? t('nextfleet', 'Try again') : t('nextfleet', 'Save')
})

const note = computed(() => {
	const said = stale.value && !failure.value
		? { type: 'warning', text: t('nextfleet', 'The status was changed somewhere else while you had it open. Saving again writes your values over that change.') }
		: { type: 'error', text: failure.value }

	return said.text !== '' && creation.value.behind.value
		? { ...said, text: `${said.text} ${t('nextfleet', 'This was saved already, without your last changes.')}` }
		: said
})

/**
 * The moment the sheet states, with its offset and zone.
 *
 * @return {{at: number|undefined, off: number, tz: string|null}} `at` left out where the server's now is meant
 */
function moment() {
	if (draft.value.at === undefined && heldStart.value === null) {
		return { ...fromPicker(new Date(), null), at: undefined }
	}

	return statedMoment(at.value, heldStart.value, held.value === null ? null : { at: held.value.started_at })
}

/**
 * What the sheet writes of an outage under the chosen status. `at` left out stays out of the body,
 * so a retry sends what the lost try sent.
 *
 * @return {Record<string, unknown>} the start, and the fields the status has
 */
function described() {
	const { at: from, off, tz } = moment()

	return {
		...(from === undefined ? {} : { started_at: from }),
		started_at_off: off,
		started_at_tz: tz,
		...(chosen.value === 'workshop'
			? { expected_back: formatDay(draft.value.expectedBack) || null, workshop: draft.value.workshop }
			: {}),
		note: draft.value.note,
	}
}

/**
 * The write the choice stands for: end the open outage, change it, or start one that ends it.
 *
 * @param {import('../services/api.types.js').VehicleStatus|null} status - as last read
 */
async function write(status) {
	const uuid = props.vehicle.uuid
	const open = status === null ? null : { uuid: status.outage, updated_at: status.updated_at }
	const reread = async () => (await listOutages(uuid)).find((one) => one.uuid === open?.uuid) ?? null

	// A retry of a lost start reaches its own outage. One of the same status that another started
	// meanwhile is changed instead: the vehicle has that status, so a second would be refused.
	if (chosen.value !== 'ready' && (chosen.value !== status?.value || status.outage === creation.value.uuid)) {
		const fields = described()
		await creation.value.send(
			fields,
			async (sent) => {
				const row = await setStatus(uuid, {
					...sent,
					status: chosen.value,
					...(open === null ? {} : { replaces: open.uuid, updated_at: open.updated_at }),
				})
				// The lost try's outage, ended by another since: it is no status any more, and only a
				// new outage can be one.
				if (row.ended_at !== null && row.deleted_at == null) {
					creation.value = retriedCreate()
					throw new ConflictError('The outage was ended since it was created')
				}

				return row
			},
			(row) => changeOutage(uuid, row, fields),
		)
	} else if (chosen.value !== 'ready') {
		await edition.send(described(), open, (row, sent) => changeOutage(uuid, row, sent), reread)
	} else if (ended.value !== null || open !== null) {
		const { at: until, off, tz } = moment()
		await ending.send(
			{ ...(until === undefined ? {} : { ended_at: until }), ended_at_off: off, ended_at_tz: tz },
			ended.value ?? open,
			(row, sent) => {
				// Read back after a lost answer: it ended as first sent, and does not end twice.
				if (row.ended_at != null) {
					ended.value = row

					return changeOutage(uuid, row, sent)
				}

				return endOutage(uuid, row, sent)
			},
			reread,
		)
	}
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
			held.value = (await getVehicle(props.vehicle.uuid)).status ?? null
			// A status set since is what Ready ends now, not the outage this sheet ended.
			ended.value = held.value === null && ended.value !== null
				? (await listOutages(props.vehicle.uuid)).find((one) => one.uuid === ended.value?.uuid) ?? null
				: null
			stale.value = false
		}
		await write(held.value)
		emit('saved')
	} catch (error) {
		// An open outage in the way that is not the one on screen was started meanwhile.
		if (error instanceof ConflictError
			|| (error instanceof OutageConflictError && error.outage.ended_at === null && error.outage.uuid !== held.value?.outage)) {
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
	<NcDialog :name="t('nextfleet', 'Change status')"
		:open="true"
		size="small"
		@update:open="requestClose">
		<div class="sheet" @keydown.esc.stop="requestClose">
			<NcNoteCard v-if="note.text" :type="note.type" :text="note.text" />

			<div role="radiogroup" :aria-label="t('nextfleet', 'Status')">
				<NcCheckboxRadioSwitch v-for="(word, value) in STATUS_WORDS"
					:key="value"
					:model-value="chosen"
					type="radio"
					:value="value"
					name="vehicle-status"
					:disabled="saving || locked"
					@update:model-value="chosen = $event">
					{{ word() }}
				</NcCheckboxRadioSwitch>
			</div>
			<p v-if="creation.unsure.value" class="sheet__hint">
				{{ t('nextfleet', 'The last save may have gone through, so the status stays until a save succeeds.') }}
			</p>

			<NcDateTimePickerNative v-if="chosen !== 'ready' || held !== null"
				v-model="at"
				type="datetime-local"
				:label="chosen === 'ready' ? t('nextfleet', 'Ready since') : t('nextfleet', 'Since')"
				:disabled="saving"
				@keydown.esc.stop="keepPicker" />
			<template v-if="chosen === 'workshop'">
				<WorkshopField v-model="draft.workshop"
					:vehicle="vehicle.uuid"
					:disabled="saving" />
				<NcDateTimePickerNative v-model="draft.expectedBack"
					type="date"
					:label="t('nextfleet', 'Expected back on')"
					:disabled="saving"
					@keydown.esc.stop="keepPicker" />
			</template>
			<template v-if="chosen !== 'ready'">
				<NcTextArea v-model="draft.note"
					:label="t('nextfleet', 'Note')"
					:disabled="saving" />
				<p v-if="chosen === 'defective' && draft.note.trim() === ''" class="sheet__hint">
					{{ t('nextfleet', 'A short note helps the others: what is broken, and can the vehicle still be driven?') }}
				</p>
				<p class="sheet__hint">
					{{ t('nextfleet', 'Everyone who can see this vehicle sees its status and the note.') }}
				</p>
			</template>
		</div>

		<template #actions>
			<NcButton :disabled="saving" @click="requestClose">
				{{ t('nextfleet', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary" :disabled="saving || idle" @click="save">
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

.sheet__hint {
	color: var(--color-text-maxcontrast);
}
</style>
