<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { computed, nextTick, ref, watch } from 'vue'

import OutageSheet from './OutageSheet.vue'
import { ConflictError, listOutages, NotFoundError } from '../services/api.js'
import { useVehiclesStore } from '../store/index.js'
import { may } from '../utils/access.js'
import { failureKind, failureReason, failureWords } from '../utils/failures.js'
import { t } from '../utils/l10n.js'
import { formatCount } from '../utils/numbers.js'
import { outageWords } from '../utils/status.js'

const props = defineProps({
	/** @type {import('vue').PropType<import('../services/api.types.js').Vehicle>} */
	vehicle: { type: Object, required: true },
})

// The open outage is the vehicle's status, whose sheet is the screen's (src/views/VehicleView.vue).
// `emptied` hands the screen the focus: the section goes with its last row.
const emit = defineEmits(['restate', 'emptied'])

const store = useVehiclesStore()

/** What a phone shows without pushing the timeline off the screen. */
const FEW = 5

const outages = ref(/** @type {import('../services/api.types.js').Outage[]} */ ([]))
const expanded = ref(false)
const failure = ref('')
const refusal = ref('')
const deleting = ref(false)
/** The past outage its sheet is open on, or null. */
const changing = ref(/** @type {import('../services/api.types.js').Outage|null} */ (null))
const summary = ref(/** @type {HTMLElement|null} */ (null))

const edits = computed(() => may(props.vehicle, 'edit'))

/** Bumped by each read, so an answer for a vehicle the screen has left is dropped. */
let asked = 0
/** The newest read, which a write of the status behind this section starts on its own. */
let reading = Promise.resolve()

/**
 * @param {import('../services/api.types.js').Outage[]} list - as just read
 * @return {boolean} the vehicle, read earlier, carries the open one of the list, or none
 */
function agrees(list) {
	const open = list.find((one) => one.ended_at === null)

	return open?.uuid === props.vehicle.status?.outage && open?.updated_at === props.vehicle.status?.updated_at
}

/** @return {Promise<void>} when this read is in, or its failure is on screen */
function load() {
	reading = read()

	return reading
}

/** @return {Promise<void>} when no newer read is under way */
async function settled() {
	let seen
	do {
		seen = reading
		await seen
		// A change of the vehicle starts its read with the next tick.
		await nextTick()
	} while (seen !== reading)
}

/** load()'s request. */
async function read() {
	const question = ++asked
	failure.value = ''
	try {
		const list = await listOutages(props.vehicle.uuid)
		if (question !== asked) {
			return
		}
		// Another changed the status since: the header would contradict the list, and the status sheet
		// open on the old one.
		if (!agrees(list)) {
			await store.refresh(props.vehicle.uuid)
			if (question !== asked) {
				return
			}
		}
		// Only when the section appears: later the fold is the reader's.
		if (outages.value.length === 0) {
			expanded.value = list.length <= FEW && list.some((one) => one.ended_at === null)
		}
		outages.value = list
	} catch (error) {
		if (question === asked) {
			failure.value = failureWords(error)
		}
	}
}

// The shell keeps one vehicle screen and swaps the vehicle under it (src/App.vue).
watch(() => props.vehicle.uuid, () => {
	outages.value = []
	refusal.value = ''
	changing.value = null
	load()
}, { immediate: true })

// The status sheet, a disposal and the undo toast each write an outage behind this section's back.
watch([() => props.vehicle.status?.outage, () => props.vehicle.status?.updated_at, () => store.restored], load)

/** @param {import('../services/api.types.js').Outage} outage - the one to change */
function change(outage) {
	refusal.value = ''
	if (outage.ended_at === null) {
		emit('restate')
	} else {
		changing.value = outage
	}
}

/** @param {boolean} written - whether the outage may have changed, by the sheet or before its save */
function changed(written) {
	changing.value = null
	if (written) {
		load()
	}
}

/**
 * After a delete whose answer was lost. Where it landed, the same delete again answers the row as
 * it was left, which the undo needs (docs/api.md#retried-deletes).
 *
 * @param {string} uuid - the vehicle
 * @param {import('../services/api.types.js').Outage} outage - the one to delete
 * @param {unknown} error - what the delete threw
 * @return {Promise<string>} what to say, empty when the outage is gone
 */
async function settle(uuid, outage, error) {
	const reason = failureReason(error)
	try {
		if ((await listOutages(uuid)).some((one) => one.uuid === outage.uuid)) {
			return t('nextfleet', 'The status was not deleted: {reason}', { reason })
		}
		await store.deleteOutage(uuid, outage)

		return ''
	} catch {
		return t('nextfleet', 'The status may be deleted already. Delete it again to be sure: {reason}', { reason })
	}
}

/**
 * @param {import('../services/api.types.js').Outage} outage - the one to delete
 * @return {Promise<void>} when it is gone, or the refusal is on screen
 */
async function remove(outage) {
	const uuid = props.vehicle.uuid
	deleting.value = true
	refusal.value = ''
	let said = ''
	try {
		await store.deleteOutage(uuid, outage)
	} catch (error) {
		if (error instanceof ConflictError) {
			said = t('nextfleet', 'This status was changed somewhere else. It is shown as it now stands.')
		} else if (failureKind(error) === 'unsure') {
			said = await settle(uuid, outage, error)
		} else {
			said = t('nextfleet', 'The status was not deleted: {reason}', { reason: failureReason(error) })
		}
		if (said !== '' && !(error instanceof ConflictError || error instanceof NotFoundError)) {
			refusal.value = uuid === props.vehicle.uuid ? said : ''
			return
		}
	} finally {
		deleting.value = false
	}
	// The section stays when the shell swaps the vehicle under it; the refusal was the last one's.
	if (uuid !== props.vehicle.uuid) {
		return
	}
	refusal.value = said
	if (said !== '') {
		// The delete read nothing back, and the header shows the open outage.
		await store.refresh(uuid)
	}
	load()
	await settled()
	// The row went with its button, and focus would fall to the page. Whoever moved on keeps theirs.
	const focused = document.activeElement
	if (uuid !== props.vehicle.uuid || (focused !== null && focused !== document.body)) {
		return
	}
	if (summary.value === null) {
		emit('emptied')
	} else {
		summary.value.focus()
	}
}
</script>

<template>
	<section v-if="outages.length > 0 || failure || refusal" class="outages">
		<NcNoteCard v-if="failure" type="error" :text="failure" />
		<!-- An alert: it shows above the list, away from the row button that was pressed. -->
		<NcNoteCard v-if="refusal"
			type="warning"
			:text="refusal"
			show-alert />
		<details v-if="outages.length > 0" :open="expanded" @toggle="expanded = $event.target.open">
			<summary ref="summary">
				<h3 class="outages__title">
					{{ t('nextfleet', 'Status history ({count})', { count: formatCount(outages.length) }) }}
				</h3>
			</summary>
			<ul class="outages__list">
				<li v-for="outage in outages" :key="outage.uuid" class="outages__outage">
					<span class="outages__what">
						<span>{{ outageWords(outage) }}</span>
						<span v-if="outage.workshop" class="outages__more">{{ t('nextfleet', 'Workshop: {name}', { name: outage.workshop }) }}</span>
						<span v-if="outage.note" class="outages__more outages__note">{{ outage.note }}</span>
					</span>
					<!-- Each label names the outage, after the words the button shows. -->
					<span v-if="edits" class="outages__actions">
						<NcButton variant="tertiary"
							:aria-label="t('nextfleet', 'Change the status {outage}', { outage: outageWords(outage) })"
							:disabled="deleting"
							@click="change(outage)">
							{{ t('nextfleet', 'Change') }}
						</NcButton>
						<NcButton variant="tertiary"
							:aria-label="t('nextfleet', 'Delete the status {outage}', { outage: outageWords(outage) })"
							:disabled="deleting"
							@click="remove(outage)">
							{{ t('nextfleet', 'Delete') }}
						</NcButton>
					</span>
				</li>
			</ul>
		</details>

		<OutageSheet v-if="changing"
			:vehicle="vehicle.uuid"
			:outage="changing"
			@close="changed($event)"
			@saved="changed(true)" />
	</section>
</template>

<style scoped>
.outages {
	margin-top: calc(var(--default-grid-baseline) * 4);
}

/* Beside the fold's triangle, not on a line under it. */
.outages__title {
	display: inline;
}

.outages__list {
	margin: 0;
	padding: 0;
	list-style: none;
}

.outages__outage {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 0 calc(var(--default-grid-baseline) * 2);
	padding-block: var(--default-grid-baseline);
	border-bottom: 1px solid var(--color-border);
}

.outages__what {
	display: grid;
	/* A workshop's name is one word as long as it likes; at 320 px it breaks rather than pushing the page. */
	flex: 1 1 14em;
	min-width: 0;
	overflow-wrap: anywhere;
}

.outages__more {
	color: var(--color-text-maxcontrast);
}

.outages__note {
	white-space: pre-line;
}

.outages__actions {
	display: flex;
}
</style>
