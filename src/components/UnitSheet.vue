<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { computed, ref } from 'vue'

import { ConflictError, previewUnits, RefusedError } from '../services/api.js'
import { useVehiclesStore } from '../store/index.js'
import { usePreferencesStore } from '../store/preferences.js'
import { formatDate } from '../utils/dates.js'
import { formatCount, formatDecimal } from '../utils/numbers.js'
import { counterUnitName, formatCounter, formatEnergyAmount, gasUnitName, unitInSentence, volumeUnitName } from '../utils/unitWords.js'
import { t } from '../utils/l10n.js'
import { placeDropdown } from '../utils/dropdown.js'
import { hasFactor, unitsOf, unitsUsed } from '../utils/units.js'
import { failureWords } from '../utils/failures.js'

const props = defineProps({
	/** @type {import('vue').PropType<import('../services/api.types.js').Vehicle>} */
	vehicle: { type: Object, required: true },
	/** Opened from the hint, which proposes the owner's defaults. */
	fromHint: { type: Boolean, default: false },
})

const emit = defineEmits(['close', 'changed'])

const store = useVehiclesStore()
const preferences = usePreferencesStore()

/** @type {Record<string, (unit: string) => string>} */
const WORDS = { odo_unit: counterUnitName, volume_unit: volumeUnitName, gas_unit: gasUnitName }

/** @type {Record<string, () => string>} */
const LABELS = {
	odo_unit: () => t('nextfleet', 'Counter unit'),
	volume_unit: () => t('nextfleet', 'Volume unit'),
	gas_unit: () => t('nextfleet', 'Gas unit'),
}

const used = unitsUsed(props.vehicle)

/**
 * The unit each row changes to. From the hint, preset to the owner's default: the hint asks about
 * exactly those (src/components/UnitHint.vue). Otherwise each starts as it is, so changing one
 * unit asks nothing about the others.
 *
 * @type {import('vue').Ref<Record<string, {id: string, label: string}>>}
 */
const targets = ref(Object.fromEntries(used.map(({ column, kind, from }) => {
	const preset = props.fromHint ? /** @type {any} */ (preferences.unitDefaults ?? {})[column] : from
	const id = unitsOf(kind).includes(preset) ? preset : from

	return [column, { id, label: WORDS[column](id) }]
})))

/**
 * What the numbers of each changed unit are: already in the new unit, or in the old one.
 *
 * @type {import('vue').Ref<Record<string, 'relabel'|'convert'|null>>}
 */
const answers = ref(Object.fromEntries(used.map(({ column }) => [column, null])))

/** The rows whose unit changes, each with what may be asked of it. */
const changing = computed(() => used
	.filter(({ column, from }) => targets.value[column].id !== from)
	.map(({ column, kind, from }) => {
		const to = targets.value[column].id
		// A written logbook keeps its numbers; a cubic metre of gas has no factor.
		const converts = props.vehicle.logbook_mode !== true && hasFactor(kind, from) && hasFactor(kind, to)

		return { column, from, to, converts }
	}))

const answered = computed(() => changing.value.length > 0
	&& changing.value.every(({ column, converts }) => answers.value[column] === 'relabel' || (converts && answers.value[column] === 'convert')))

/** @return {import('../services/api.types.js').UnitsAsked} what the preview and the change are asked */
function asked() {
	return {
		...Object.fromEntries(changing.value.map(({ column, to }) => [column, to])),
		convert: changing.value.filter(({ column, converts }) => converts && answers.value[column] === 'convert').map(({ column }) => column),
	}
}

/**
 * @param {string} column - a unit column
 * @return {{id: string, label: string}[]} the units it may take
 */
function options(column) {
	const kind = used.find((one) => one.column === column)?.kind ?? ''

	return unitsOf(kind).map((id) => ({ id, label: WORDS[column](id) }))
}

/**
 * @param {string} column - a unit column
 * @param {{id: string, label: string}|null} option - the unit picked
 */
function pick(column, option) {
	if (option !== null) {
		targets.value = { ...targets.value, [column]: option }
		answers.value = { ...answers.value, [column]: null }
	}
}

const step = ref(/** @type {'question'|'preview'} */ ('question'))
/** @type {import('vue').Ref<import('../services/api.types.js').UnitPreview|null>} */
const preview = ref(null)
const busy = ref(false)
const failure = ref('')
/**
 * The vehicle moved on since the sheet read its units. Its rows were read off that copy, so neither
 * the preview nor the change is asked again here; opened again, the sheet reads the vehicle the
 * store read after the refusal.
 */
const stale = ref(false)

/**
 * @param {unknown} error - what a request threw
 * @return {string} the words for it
 */
function refusal(error) {
	if (error instanceof RefusedError && error.reason === 'logbook_kept') {
		return t('nextfleet', 'Trips of this vehicle are in a logbook, which keeps its numbers. Choose "The numbers are already …" instead.')
	}
	if (error instanceof ConflictError) {
		return t('nextfleet', 'Somebody wrote to this vehicle since the preview. Close this window and open it again.')
	}

	return failureWords(error)
}

/** Written nowhere, so it may be asked as often as the answers change. */
async function next() {
	step.value = 'preview'
	preview.value = null
	busy.value = true
	failure.value = ''
	try {
		preview.value = await previewUnits(props.vehicle.uuid, asked())
	} catch (error) {
		failure.value = refusal(error)
	} finally {
		busy.value = false
	}
}

/** Back to the question, whose answers are kept. A stale sheet keeps saying why it offers nothing. */
function back() {
	step.value = 'question'
	if (!stale.value) {
		failure.value = ''
	}
}

/** The change. Its undo is the toast's (src/components/UndoToast.vue), so the sheet goes. */
async function run() {
	busy.value = true
	failure.value = ''
	try {
		await store.changeUnits(props.vehicle.uuid, asked())
		emit('changed')
	} catch (error) {
		failure.value = refusal(error)
		stale.value = error instanceof ConflictError
	} finally {
		busy.value = false
	}
}

/** A sheet whose change is on the way does not close: nobody would hear how it ended. */
function requestClose() {
	if (!busy.value) {
		emit('close')
	}
}

/**
 * @param {'before'|'after'} side - which side of the change
 * @param {string} column - a unit column
 * @return {string} the unit on that side
 */
function unitOn(side, column) {
	const unit = preview.value?.units[column]
	const held = /** @type {any} */ (props.vehicle)[column] ?? ''

	return unit === undefined ? held : unit[side === 'before' ? 'from' : 'to']
}

/**
 * @param {'before'|'after'} side - which side of the change
 * @return {{volume_unit: string, gas_unit: string}} the fill units on that side
 */
function fillUnits(side) {
	return { volume_unit: unitOn(side, 'volume_unit'), gas_unit: unitOn(side, 'gas_unit') }
}

/**
 * The preview as rows of before and after.
 *
 * @return {{label: string, before: string, after: string}[]} the rows
 */
const rows = computed(() => {
	const shown = preview.value
	if (shown === null) {
		return []
	}
	const list = []
	if (shown.reading !== null) {
		list.push({ label: t('nextfleet', 'Last reading'), before: formatCounter(shown.reading.before, unitOn('before', 'odo_unit')), after: formatCounter(shown.reading.after, unitOn('after', 'odo_unit')) })
	}
	const fill = shown.fill_up
	if (fill !== null) {
		const { energy, before, after } = fill
		if (before.odo !== null && after.odo !== null) {
			list.push({ label: t('nextfleet', 'Last fill-up, reading'), before: formatCounter(before.odo, unitOn('before', 'odo_unit')), after: formatCounter(after.odo, unitOn('after', 'odo_unit')) })
		}
		list.push({ label: t('nextfleet', 'Last fill-up, amount'), before: formatEnergyAmount(before.amount, energy, fillUnits('before')), after: formatEnergyAmount(after.amount, energy, fillUnits('after')) })
		if (before.unit_price !== null && after.unit_price !== null) {
			const currency = props.vehicle.currency ?? ''
			list.push({ label: t('nextfleet', 'Last fill-up, unit price'), before: `${formatDecimal(before.unit_price, 3)} ${currency}`.trim(), after: `${formatDecimal(after.unit_price, 3)} ${currency}`.trim() })
		}
	}
	if (shown.tank_ml !== null) {
		list.push({ label: t('nextfleet', 'Tank size'), before: formatEnergyAmount(shown.tank_ml.before, 'petrol', fillUnits('before')), after: formatEnergyAmount(shown.tank_ml.after, 'petrol', fillUnits('after')) })
	}

	return list
})
</script>

<template>
	<NcDialog :name="t('nextfleet', 'Change units')"
		:open="true"
		size="normal"
		@update:open="requestClose">
		<div class="units" @keydown.esc.stop="requestClose">
			<NcNoteCard v-if="failure" type="error" :text="failure" />

			<template v-if="step === 'question'">
				<p v-if="vehicle.logbook_mode === true" class="units__note">
					{{ t('nextfleet', 'This vehicle keeps a logbook. Its numbers stay as they were read: only the name of the unit changes, and the logbook says so.') }}
				</p>
				<fieldset v-for="{ column, from } in used" :key="column" class="units__row">
					<NcSelect :model-value="targets[column]"
						:options="options(column)"
						:input-label="LABELS[column]()"
						:clearable="false"
						:searchable="false"
						:disabled="busy"
						:calculate-position="placeDropdown"
						label="label"
						@update:model-value="pick(column, $event)" />
					<template v-for="one in changing.filter((row) => row.column === column)" :key="one.to">
						<NcCheckboxRadioSwitch :model-value="answers[column] ?? ''"
							type="radio"
							value="relabel"
							:name="`units-${column}`"
							:disabled="busy"
							@update:model-value="answers[column] = $event">
							{{ t('nextfleet', 'The numbers are already {unit}', { unit: unitInSentence(one.to) }) }}
						</NcCheckboxRadioSwitch>
						<NcCheckboxRadioSwitch :model-value="answers[column] ?? ''"
							type="radio"
							value="convert"
							:name="`units-${column}`"
							:disabled="busy || !one.converts"
							@update:model-value="answers[column] = $event">
							{{ t('nextfleet', 'The numbers are {unit}: convert them', { unit: unitInSentence(from) }) }}
						</NcCheckboxRadioSwitch>
						<!-- The cubic metre is the one unit with no factor (src/utils/units.js). Logbook Mode
						     says why once, above the rows. -->
						<p v-if="!one.converts && vehicle.logbook_mode !== true" class="units__note">
							{{ t('nextfleet', 'A cubic metre of gas has no fixed mass, so these numbers cannot be converted.') }}
						</p>
						<!-- A coarser unit moves a value: a converted reading by up to 0.8 km. -->
						<p v-if="answers[column] === 'convert'" class="units__note">
							{{ t('nextfleet', 'Each value is converted once and rounded to what its field keeps.') }}
						</p>
					</template>
				</fieldset>
			</template>

			<template v-else>
				<NcLoadingIcon v-if="busy && preview === null" :name="t('nextfleet', 'Loading…')" />
				<!-- At 320 px the sheet scrolls with no field in the preview; this stop is where a
				     keyboard scrolls it from. -->
				<div v-if="preview !== null"
					class="units__preview"
					tabindex="0"
					role="region"
					:aria-label="t('nextfleet', 'Preview')">
					<ul class="units__list">
						<li v-for="(unit, column) in preview.units" :key="column">
							{{ unit.convert
								? t('nextfleet', '{from} → {to}: converted', { from: WORDS[column](unit.from), to: unitInSentence(unit.to) })
								: t('nextfleet', '{from} → {to}: the numbers stay', { from: WORDS[column](unit.from), to: unitInSentence(unit.to) }) }}
						</li>
					</ul>
					<dl class="units__table">
						<template v-for="row in rows" :key="row.label">
							<dt>{{ row.label }}</dt>
							<dd>{{ t('nextfleet', '{before} → {after}', { before: row.before, after: row.after }) }}</dd>
						</template>
					</dl>
					<p>{{ t('nextfleet', 'Values that change: {count}', { count: formatCount(preview.values) }) }}</p>
					<template v-if="preview.unfit.length > 0">
						<p class="units__note">
							{{ t('nextfleet', 'These trips have a distance but no start and end reading. Each converted distance no longer fits the readings around it. Check them after the change.') }}
						</p>
						<ul class="units__list">
							<li v-for="trip in preview.unfit" :key="trip.uuid">
								{{ t('nextfleet', 'Trip of {date}: {distance} no longer fits the readings, which give {counted}', {
									date: formatDate(trip.started_at, trip.started_at_off),
									distance: formatCounter(trip.distance, unitOn('after', 'odo_unit')),
									counted: formatCounter(trip.counted, unitOn('after', 'odo_unit')),
								}) }}
							</li>
						</ul>
					</template>
				</div>
			</template>
		</div>

		<template #actions>
			<template v-if="step === 'question'">
				<NcButton @click="requestClose">
					{{ t('nextfleet', 'Cancel') }}
				</NcButton>
				<NcButton variant="primary" :disabled="!answered || stale" @click="next">
					{{ t('nextfleet', 'Preview') }}
				</NcButton>
			</template>
			<template v-else>
				<NcButton :disabled="busy" @click="back">
					{{ t('nextfleet', 'Back') }}
				</NcButton>
				<NcButton variant="primary" :disabled="busy || preview === null || stale" @click="run">
					{{ t('nextfleet', 'Change units') }}
				</NcButton>
			</template>
		</template>
	</NcDialog>
</template>

<style scoped>
.units,
.units__preview,
.units__row {
	display: grid;
	gap: calc(var(--default-grid-baseline) * 2);
}

.units__row {
	margin: 0;
	padding: 0;
	border: none;
}

.units__note {
	color: var(--color-text-maxcontrast);
}

.units__list {
	margin: 0;
	padding-inline-start: calc(var(--default-grid-baseline) * 5);
	list-style: disc;
}

.units__table {
	display: grid;
	grid-template-columns: minmax(8em, auto) 1fr;
	gap: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 3);
	margin: 0;
}

.units__table dd {
	margin: 0;
}
</style>
