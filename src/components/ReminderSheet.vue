<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, onMounted, ref, shallowRef } from 'vue'

import { ConflictError, dismissReminder, listReminders, NotFoundError, reminderTemplates, snoozeReminder, UnitsChangedError } from '../services/api.js'
import { useVehiclesStore } from '../store/index.js'
import { formatDay, parseDay } from '../utils/dates.js'
import { formatCount, parseWhole } from '../utils/numbers.js'
import { counterUnitSymbol } from '../utils/unitWords.js'
import { addDays, addMonths, templateWord } from '../utils/reminders.js'
import { t } from '../utils/l10n.js'
import { placeDropdown } from '../utils/dropdown.js'
import { retriedCreate, retriedEdit } from '../utils/retried.js'
import { shownUnits } from '../utils/units.js'
import { failureWords } from '../utils/failures.js'

const props = defineProps({
	/** @type {import('vue').PropType<import('../services/api.types.js').Vehicle>} */
	vehicle: { type: Object, required: true },
	/**
	 * The reminder to edit, or null to add one.
	 *
	 * @type {import('vue').PropType<import('../services/api.types.js').Reminder|null>}
	 */
	reminder: { type: Object, default: null },
})

const emit = defineEmits(['close', 'saved'])

const store = useVehiclesStore()

const editing = computed(() => props.reminder !== null)

/** @type {import('vue').Ref<import('../services/api.types.js').ReminderTemplate[]>} */
const templates = ref([])
const templateOptions = computed(() => templates.value.map(({ key }) => ({ id: key, label: templateWord(key) })))
/** The template a new reminder starts from; null is the user's own title. */
const template = ref(null)

const modes = computed(() => [
	{ id: 'date', label: t('nextfleet', 'Date') },
	{ id: 'odo', label: t('nextfleet', 'Counter') },
	{ id: 'either', label: t('nextfleet', 'Date or counter, whichever comes first') },
])

// Numbers stay strings, as in the vehicle sheet: what is typed is shown, and read once, on save.
const title = ref(props.reminder?.title ?? '')
const mode = ref(modes.value.find((one) => one.id === (props.reminder?.mode ?? 'date')) ?? null)
const dueDate = ref(parseDay(props.reminder?.due_date))
const dueOdo = ref(text(props.reminder?.due_odo))
const leadOdo = ref(text(props.reminder?.lead_odo))
const recurMonths = ref(text(props.reminder?.recur_months))
const recurOdo = ref(text(props.reminder?.recur_odo))
/** The counters as the sheet filled them in, from the reminder or a template: a field still holding one was not typed. */
const filled = { dueOdo: dueOdo.value, leadOdo: leadOdo.value, recurOdo: recurOdo.value }
const COUNTERS = { dueOdo, leadOdo, recurOdo }
// The column defaults: a month before and on the day (docs/architecture.md#reminder-engine).
const warnMonthBefore = ref(props.reminder?.warn_month_before ?? true)
const warnMonthStart = ref(props.reminder?.warn_month_start ?? false)
const warnDueDate = ref(props.reminder?.warn_due_date ?? true)
const snoozeUntil = ref(null)

const byDate = computed(() => mode.value?.id !== 'odo')
const byOdo = computed(() => mode.value?.id !== 'date')
// A template names itself in the reader's language; a stored title would not translate.
const ownTitle = computed(() => editing.value ? props.reminder.template_key === null : template.value === null)
const unit = computed(() => counterUnitSymbol(shown.value.odo_unit ?? ''))

const saving = ref(false)
const failure = ref('')
/**
 * The write that was refused because the reminder moved on, or null; the next write reads it back
 * first. Which one decides only what the note says, as in VehicleSheet.vue.
 *
 * @type {import('vue').Ref<'save'|'other'|null>}
 */
const refused = ref(null)
/**
 * The reminder the next write is checked against: the prop, until a refused write reads a newer
 * one (VehicleSheet.vue says why the prop cannot be it).
 */
const held = ref(props.reminder)
/**
 * The vehicle as the sheet opened on it, whose counter unit goes with a write by the counter: the
 * store may swap the prop meanwhile. Replaced only by the read after the server said the units
 * changed (HandoverSheet.vue).
 */
const shown = shallowRef(props.vehicle)
/** The server refused the counters because the vehicle's units changed since they were shown. */
const unitsMoved = ref(false)

const labels = computed(() => ({
	dueOdo: t('nextfleet', 'Due at ({unit})', { unit: unit.value }),
	leadOdo: t('nextfleet', 'Warn before ({unit})', { unit: unit.value }),
	recurMonths: t('nextfleet', 'Repeat every (months)'),
	recurOdo: t('nextfleet', 'Repeat every ({unit})', { unit: unit.value }),
}))

const action = computed(() => {
	if (refused.value !== null) {
		return t('nextfleet', 'Save anyway')
	}
	if (failure.value) {
		return t('nextfleet', 'Try again')
	}

	return editing.value ? t('nextfleet', 'Save') : t('nextfleet', 'Add reminder')
})

/** The new reminder, one uuid however often it is sent (docs/api.md#retried-creates). */
const creation = retriedCreate()
/**
 * The writes to the reminder, which know their own tries whose answer was lost (retriedEdit()).
 * One for all three: a lost save that landed moved the token a snooze then carries.
 */
const edition = retriedEdit()

/** What the note says about the last save, before what a create that landed adds. */
const said = computed(() => {
	if (failure.value) {
		return { type: 'error', text: failure.value }
	}
	if (refused.value === 'save') {
		return { type: 'warning', text: t('nextfleet', 'This reminder was changed somewhere else while you had it open. Saving again writes your values over that change.') }
	}
	if (refused.value === 'other') {
		return { type: 'warning', text: t('nextfleet', 'This reminder was changed somewhere else while you had it open. Doing the same again acts on it as it now stands.') }
	}
	if (unitsMoved.value) {
		return { type: 'warning', text: t('nextfleet', 'The units of this vehicle changed while you had this open. Check the numbers before you save again.') }
	}

	return { type: 'error', text: '' }
})

// A refused edit after the retry, whatever refused it, leaves the reminder the lost try wrote standing.
const note = computed(() => (said.value.text !== '' && creation.behind.value
	? { ...said.value, text: `${said.value.text} ${t('nextfleet', 'This was saved already, without your last changes.')}` }
	: said.value))

onMounted(async () => {
	if (editing.value) {
		return
	}

	try {
		templates.value = await reminderTemplates(props.vehicle.uuid)
	} catch {
		// The templates are a convenience; an own title still makes a reminder.
	}
})

/**
 * A template fills in what it knows, and every field it fills stays editable
 * (docs/ui.md#the-entry-sheet-in-detail).
 *
 * @param {{id: string, label: string}|null} option - the template picked, or none for an own title
 */
function chooseTemplate(option) {
	// An edit keeps the template a reminder was made from, so the one a lost try sent stays.
	if (creation.unsure.value) {
		return
	}
	template.value = option
	const chosen = templates.value.find((one) => one.key === option?.id)
	if (chosen === undefined) {
		return
	}

	mode.value = modes.value.find((one) => one.id === chosen.mode) ?? null
	recurMonths.value = text(chosen.recur_months)
	recurOdo.value = filled.recurOdo = text(chosen.recur_odo)
	leadOdo.value = filled.leadOdo = text(chosen.lead_odo)
}

/**
 * A counter the sheet filled in and nobody changed takes the value read again; one typed stays.
 *
 * @param {Partial<Record<keyof typeof COUNTERS, string>>} now - the counters as read again
 */
function refill(now) {
	for (const [name, value] of Object.entries(now)) {
		if (COUNTERS[name].value === filled[name]) {
			COUNTERS[name].value = value
		}
		filled[name] = value
	}
}

/**
 * What the sheet writes, and only what its mode reads: the server refuses a field the engine
 * would never look at (docs/architecture.md#reminder-engine). An edit is a full replace, so an
 * emptied field travels as null.
 *
 * @return {Record<string, unknown>} the reminder's new state
 * @throws {Error} when a number field holds something that is not a whole number
 */
function fields() {
	/** @type {Record<string, unknown>} */
	const written = {}
	if (!editing.value && template.value !== null) {
		written.template_key = template.value.id
	}
	if (ownTitle.value) {
		written.title = title.value
	}
	written.mode = mode.value?.id ?? ''
	if (byDate.value) {
		written.due_date = formatDay(dueDate.value)
		written.recur_months = whole(recurMonths.value, labels.value.recurMonths)
	}
	if (byOdo.value) {
		written.due_odo = whole(dueOdo.value, labels.value.dueOdo)
		written.lead_odo = whole(leadOdo.value, labels.value.leadOdo)
		written.recur_odo = whole(recurOdo.value, labels.value.recurOdo)
	}
	if (byDate.value) {
		written.warn_month_before = warnMonthBefore.value
		written.warn_month_start = warnMonthStart.value
		written.warn_due_date = warnDueDate.value
	}

	return written
}

/**
 * ReminderService's refusals a person can run into, by its English words; the rest show as sent.
 *
 * @type {Record<string, () => string>}
 */
const REFUSALS = {
	'title is a field every reminder without a template carries': () => t('nextfleet', 'A reminder of your own needs a title.'),
	'title is longer than 255 characters': () => t('nextfleet', 'The title is longer than 255 characters.'),
	'due_date is a field every reminder by date carries': () => t('nextfleet', 'A reminder due by date needs a due date.'),
	'due_odo is a field every reminder by odometer carries': () => t('nextfleet', 'A reminder due by the counter needs the reading it is due at.'),
	'a reminder by either recurs by both or by neither': () => t('nextfleet', 'A reminder due by date or counter repeats by both or by neither. Fill in both repeat fields, or leave both empty.'),
	'a recurrence is more than zero': () => t('nextfleet', 'A repeat is more than zero. Leave the field empty for no repeat.'),
	'recur_months is 1200 at most': () => t('nextfleet', 'A reminder repeats every {max} months at most.', { max: formatCount(1200) }),
	'until is a day still to come': () => t('nextfleet', 'A snooze ends on a day still to come.'),
	'this occurrence is over': () => t('nextfleet', 'This reminder was done or skipped somewhere else meanwhile.'),
}

/**
 * One attempt at a write. A failure leaves the sheet open with every value intact
 * (docs/ui.md#the-entry-sheet-in-detail); a success closes it through the banner, which reads the
 * list again.
 *
 * @param {(reminder: import('../services/api.types.js').Reminder|null) => Promise<unknown>} work - the
 *   write, handed the reminder at its current token
 * @param {'save'|'other'} kind - whether it writes the fields, for the note a refusal gets
 */
async function attempt(work, kind) {
	saving.value = true
	failure.value = ''
	unitsMoved.value = false
	try {
		await work(await current())
		emit('saved')
	} catch (error) {
		if (error instanceof ConflictError) {
			refused.value = kind
		} else if (error instanceof UnitsChangedError) {
			unitsMoved.value = true
			await reread()
		} else if (error instanceof NotFoundError && held.value !== null) {
			// Or its vehicle, which the route names too: rarer, and the banner shows it on its next read.
			failure.value = t('nextfleet', 'This reminder was deleted somewhere else.')
		} else {
			failure.value = REFUSALS[error.message]?.() ?? failureWords(error)
		}
	} finally {
		saving.value = false
	}
}

/**
 * The vehicle read again after the server said its units changed, with what the counters were
 * filled in from: the reminder, whose counters and token a conversion moved, or the templates,
 * which state their distances in the vehicle's unit. The counters typed stay for the person to
 * check (refill()); the labels follow the vehicle read. A read that fails leaves the old units, so
 * the next save is refused for them again.
 */
async function reread() {
	const vehicle = await store.refresh(props.vehicle.uuid)
	if (vehicle === null) {
		return
	}
	try {
		if (held.value !== null) {
			const again = (await listReminders(props.vehicle.uuid)).find((one) => one.uuid === held.value?.uuid)
			if (again === undefined) {
				failure.value = t('nextfleet', 'This reminder was deleted somewhere else.')
				return
			}
			held.value = again
			refill({ dueOdo: text(again.due_odo), leadOdo: text(again.lead_odo), recurOdo: text(again.recur_odo) })
		} else {
			// Each template states its distances in the units read again, the one not yet picked too.
			templates.value = await reminderTemplates(props.vehicle.uuid)
			const chosen = templates.value.find((one) => one.key === template.value?.id)
			if (chosen !== undefined) {
				refill({ leadOdo: text(chosen.lead_odo), recurOdo: text(chosen.recur_odo) })
			}
		}
		shown.value = vehicle
	} catch {
		// See above.
	}
}

/**
 * The reminder under the token that is current. After a refused write it is read back from the
 * list, since there is no read of one reminder alone. A new one has nothing to read back
 * (docs/ui.md#the-entry-sheet-in-detail).
 *
 * @return {Promise<import('../services/api.types.js').Reminder|null>} the reminder, or null for a new one
 */
async function current() {
	if (refused.value !== null && held.value !== null) {
		const found = (await listReminders(props.vehicle.uuid)).find((one) => one.uuid === held.value.uuid)
		if (found === undefined) {
			throw new Error(t('nextfleet', 'This reminder was deleted somewhere else.'))
		}
		held.value = found
	}
	refused.value = null

	return held.value
}

/** The create when the sheet opened without a reminder, else the edit. */
function save() {
	return attempt(async (reminder) => {
		const written = { ...fields(), ...shownUnits(shown.value, byOdo.value ? ['odo_unit'] : []) }
		if (reminder === null) {
			await store.createReminder(props.vehicle.uuid, written, creation)
			return
		}
		await store.revise(props.vehicle.uuid, 'reminder', reminder, written, edition)
		if (written.units !== undefined) {
			store.measured(props.vehicle.uuid)
		}
	}, 'save')
}

/**
 * Read back, the day tells: the list's `state` is worked out when it is read, and the snooze may
 * have ended by then.
 *
 * @param {string} until - the day the snooze ends
 */
function snooze(until) {
	return attempt((reminder) => edition.send(
		{ snoozed_until: until },
		reminder,
		(row) => snoozeReminder(props.vehicle.uuid, row, until),
		stored,
	), 'other')
}

/**
 * Dismiss this occurrence; a recurring reminder moves on to its next one. One that does not recur
 * is left dismissed, and a retry of it is refused as over before its token is looked at.
 */
function skip() {
	return attempt((reminder) => {
		const recurs = reminder.recur_months !== null || reminder.recur_odo !== null

		return edition.send(
			recurs ? { occurrence: reminder.occurrence + 1 } : { state: 'dismissed' },
			reminder,
			(row) => dismissReminder(props.vehicle.uuid, row),
			stored,
			(error) => error instanceof Error && REFUSALS[error.message] === REFUSALS['this occurrence is over'],
		)
	}, 'other')
}

/**
 * @return {Promise<import('../services/api.types.js').Reminder|null>} the reminder as the list now holds it, null once it is gone
 */
async function stored() {
	return (await listReminders(props.vehicle.uuid)).find((one) => one.uuid === held.value?.uuid) ?? null
}

/**
 * Nothing asks "are you sure?": the store holds the way back and the toast offers it
 * (docs/ui.md#the-entry-sheet-in-detail).
 */
function remove() {
	return attempt((reminder) => store.deleteEntry(props.vehicle.uuid, 'reminder', { uuid: reminder.uuid, updated_at: reminder.updated_at }), 'other')
}

/** @return {string} today where the person is, as a plain day */
function today() {
	return formatDay(new Date())
}

/** Esc in a date field belongs to the picker the browser opened (VehicleSheet.vue says why). */
function keepPicker() {}

/** A sheet that is mid-save has values nobody has an answer for yet, so it does not close. */
function requestClose() {
	if (!saving.value) {
		emit('close')
	}
}

/**
 * @param {string} typed - what the field holds
 * @param {string} label - the field, for the message
 * @return {number|null} the number, or null for an empty field
 * @throws {Error} when the field holds something else
 */
function whole(typed, label) {
	if (typed.trim() === '') {
		return null
	}
	const number = parseWhole(typed)
	if (number === null) {
		throw new Error(t('nextfleet', '{field} is not a whole number.', { field: label }))
	}

	return number
}

/**
 * @param {unknown} value - a column as the API stated it
 * @return {string} it as a field holds it
 */
function text(value) {
	return value === null || value === undefined ? '' : String(value)
}
</script>

<template>
	<NcDialog :name="editing ? t('nextfleet', 'Edit reminder') : t('nextfleet', 'New reminder')"
		:open="true"
		size="normal"
		@update:open="requestClose">
		<div class="sheet" @keydown.esc.stop="requestClose">
			<NcNoteCard v-if="note.text" :type="note.type" :text="note.text" />

			<NcSelect v-if="!editing"
				:model-value="template"
				:options="templateOptions"
				:input-label="t('nextfleet', 'Reminder')"
				:placeholder="t('nextfleet', 'Own title')"
				:disabled="saving || creation.unsure.value"
				label="label"
				:searchable="false"
				:calculate-position="placeDropdown"
				@update:model-value="chooseTemplate" />
			<p v-if="!editing && creation.unsure.value" class="sheet__held">
				{{ t('nextfleet', 'The last save may have gone through, so the template stays until a save succeeds.') }}
			</p>
			<NcTextField v-if="ownTitle"
				v-model="title"
				:label="t('nextfleet', 'Title')"
				:disabled="saving" />

			<NcSelect v-model="mode"
				:options="modes"
				:input-label="t('nextfleet', 'Due by')"
				:disabled="saving"
				:clearable="false"
				:searchable="false"
				:calculate-position="placeDropdown"
				label="label" />
			<template v-if="byDate">
				<NcDateTimePickerNative v-model="dueDate"
					type="date"
					:label="t('nextfleet', 'Due date')"
					:disabled="saving"
					@keydown.esc.stop="keepPicker" />
				<NcTextField v-model="recurMonths"
					:label="labels.recurMonths"
					:disabled="saving"
					inputmode="numeric" />
			</template>
			<template v-if="byOdo">
				<NcTextField v-model="dueOdo"
					:label="labels.dueOdo"
					:disabled="saving"
					inputmode="numeric" />
				<NcTextField v-model="leadOdo"
					:label="labels.leadOdo"
					:disabled="saving"
					inputmode="numeric" />
				<NcTextField v-model="recurOdo"
					:label="labels.recurOdo"
					:disabled="saving"
					inputmode="numeric" />
			</template>
			<template v-if="byDate">
				<NcFormBoxSwitch v-model="warnMonthBefore"
					:label="t('nextfleet', 'Warn a month before')"
					:disabled="saving" />
				<NcFormBoxSwitch v-model="warnMonthStart"
					:label="t('nextfleet', 'Warn at the start of the month it is due')"
					:disabled="saving" />
				<NcFormBoxSwitch v-model="warnDueDate"
					:label="t('nextfleet', 'Warn on the due date')"
					:disabled="saving" />
			</template>

			<!-- Snooze leaves the due date alone; skipping moves a recurring reminder on to its next
			     occurrence (docs/architecture.md#reminder-engine). -->
			<div v-if="editing" class="sheet__later">
				<NcButton :disabled="saving" @click="snooze(addDays(today(), 7))">
					{{ t('nextfleet', 'Snooze 1 week') }}
				</NcButton>
				<NcButton :disabled="saving" @click="snooze(addMonths(today(), 1))">
					{{ t('nextfleet', 'Snooze 1 month') }}
				</NcButton>
				<NcDateTimePickerNative v-model="snoozeUntil"
					type="date"
					:label="t('nextfleet', 'Snooze until')"
					:disabled="saving"
					@keydown.esc.stop="keepPicker" />
				<NcButton :disabled="saving || snoozeUntil === null" @click="snooze(formatDay(snoozeUntil))">
					{{ t('nextfleet', 'Snooze until then') }}
				</NcButton>
				<NcButton :disabled="saving" @click="skip">
					{{ t('nextfleet', 'Skip this time') }}
				</NcButton>
			</div>
		</div>

		<template #actions>
			<NcButton v-if="editing"
				variant="error"
				:disabled="saving"
				@click="remove">
				{{ t('nextfleet', 'Delete reminder') }}
			</NcButton>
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

.sheet__held {
	color: var(--color-text-maxcontrast);
}

.sheet__later {
	display: flex;
	flex-wrap: wrap;
	align-items: end;
	gap: calc(var(--default-grid-baseline) * 2);
	padding-top: calc(var(--default-grid-baseline) * 2);
	border-top: 1px solid var(--color-border);
}
</style>
