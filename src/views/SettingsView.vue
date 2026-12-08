<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, onMounted, ref } from 'vue'

import CostCentreList from '../components/CostCentreList.vue'
import { getPreferences, readInbox, savePreferences } from '../services/api.js'
import { parseWhole } from '../utils/numbers.js'
import { consumptionUnitName, counterUnitName, gasUnitName, volumeUnitName } from '../utils/unitWords.js'
import { jurisdictionWord } from '../utils/words.js'
import { t } from '../utils/l10n.js'
import { pickNode } from '../utils/picker.js'
import { placeDropdown } from '../utils/dropdown.js'
import { CONSUMPTION, DISTANCE, GAS, VOLUME, unitsOf } from '../utils/units.js'
import { failureWords } from '../utils/failures.js'

/** The registered countries, as the server named them. @type {import('vue').Ref<{ key: string, name: string }[]>} */
const offered = ref([])
/** The stored key, which is not always one of the offered ones. */
const chosen = ref('')
const reclaimVat = ref(false)
/**
 * The owner's default for their vehicles' bookings, and whether it is for anything
 * (docs/ui.md#the-edit-sheets-sections).
 */
const bookingApproval = ref(false)
const ownsShared = ref(false)
/** The owner's switch for cost centres and budgets on vehicles they share with nobody. */
const costCentres = ref(false)
const busy = ref(true)
const failure = ref('')

const options = computed(() => offered.value.map(({ key, name }) => ({
	id: key,
	label: jurisdictionWord(key, name),
})))

// A stored country no longer offered selects nothing: the default would hide what the next vehicle
// is still written under.
const selected = computed(() => options.value.find((option) => option.id === chosen.value) ?? null)

/** The units a new vehicle takes, as the server holds them: chosen, or from the locale. */
const units = ref({ odo_unit: '', volume_unit: '', gas_unit: '', consumption_unit: '' })

// The counter of hours is no default: it comes with a machine (lib/Service/Units/UnitDefaults.php).
const unitFields = computed(() => [
	{ field: 'odo_unit', label: t('nextfleet', 'Counter unit'), options: unitsOf(DISTANCE).map((id) => ({ id, label: counterUnitName(id) })) },
	{ field: 'volume_unit', label: t('nextfleet', 'Volume unit'), options: unitsOf(VOLUME).map((id) => ({ id, label: volumeUnitName(id) })) },
	{ field: 'gas_unit', label: t('nextfleet', 'Gas unit'), options: unitsOf(GAS).map((id) => ({ id, label: gasUnitName(id) })) },
	{ field: 'consumption_unit', label: t('nextfleet', 'Consumption unit'), options: unitsOf(CONSUMPTION).map((id) => ({ id, label: consumptionUnitName(id) })) },
])

const grid = ref('')
/** The server's figure, restored on a refusal. Not reactive: nothing is drawn from it. */
const stored = { gridFactor: /** @type {number|null} */ (null) }
const gridUnreadable = ref(false)

// An empty field is read at each vehicle's own country, not at the default chosen above, so
// every country's average is named.
const gridHelp = computed(() => {
	if (gridUnreadable.value) {
		return t('nextfleet', 'Whole grams per kWh, or empty')
	}
	const averages = offered.value
		.filter(({ grid_factor: average }) => average !== null)
		.map(({ key, name, grid_factor: average }) => t('nextfleet', '{country} {grams} g/kWh in {year}', {
			country: jurisdictionWord(key, name),
			grams: average.grams,
			year: average.year,
		}))
		.join('; ')

	return averages === ''
		? t('nextfleet', 'Empty: no country states an average')
		: t('nextfleet', 'Empty for the average of the country each vehicle is kept under: {averages}', { averages })
})

/** Shows what the server holds. */
function showGrid() {
	grid.value = stored.gridFactor === null ? '' : String(stored.gridFactor)
}

/** The inbox folder's file id, as the preference holds it. @type {import('vue').Ref<number|null>} */
const inboxFolder = ref(null)
/**
 * Its path in Files, as the inbox reads it, or null where it is gone.
 *
 * @type {import('vue').Ref<string|null>}
 */
const inboxPath = ref(null)
/** Why its path could not be read, or empty. The folder is saved all the same. */
const inboxUnnamed = ref('')

const inboxWords = computed(() => {
	if (inboxFolder.value === null) {
		return t('nextfleet', 'None chosen')
	}
	if (inboxUnnamed.value !== '') {
		return t('nextfleet', 'Chosen, but its name could not be read: {reason}', { reason: inboxUnnamed.value })
	}

	return inboxPath.value ?? t('nextfleet', 'The folder is gone, or no longer yours alone')
})

/** @param {import('../services/api.types.js').Settings} settings - the server's answer */
function hold(settings) {
	offered.value = settings.jurisdictions
	chosen.value = settings.preferences.jurisdiction
	const { odo_unit: odo, volume_unit: volume, gas_unit: gas, consumption_unit: consumption } = settings.preferences
	units.value = { odo_unit: odo, volume_unit: volume, gas_unit: gas, consumption_unit: consumption }
	reclaimVat.value = settings.preferences.reclaim_vat
	bookingApproval.value = settings.preferences.booking_approval === true
	ownsShared.value = settings.owns_shared === true
	costCentres.value = settings.preferences.cost_centres === true
	stored.gridFactor = settings.preferences.grid_factor
	showGrid()
	gridUnreadable.value = false
	inboxFolder.value = settings.preferences.inbox_folder
}

/**
 * Cleared first, so the last folder's path never stands for a new one. A failed read is said where
 * the name goes, not as a refused save.
 *
 * @return {Promise<void>} when the inbox folder is named, known to be gone, or unnamed
 */
async function nameInbox() {
	inboxPath.value = null
	inboxUnnamed.value = ''
	if (inboxFolder.value === null) {
		return
	}
	try {
		inboxPath.value = (await readInbox()).folder?.path ?? null
	} catch (error) {
		inboxUnnamed.value = failureWords(error)
	}
}

onMounted(async () => {
	try {
		hold(await getPreferences())
		await nameInbox()
	} catch (error) {
		failure.value = failureWords(error)
	} finally {
		busy.value = false
	}
})

/**
 * Saves as it is changed: a settings page has no Save button. A refusal puts the stored value
 * back, so the dropdown never shows a country the server did not accept.
 *
 * @param {{ id: string }|null} option - what the dropdown now holds
 */
async function choose(option) {
	if (option === null || option.id === chosen.value) {
		return
	}

	const stored = chosen.value
	chosen.value = option.id
	busy.value = true
	failure.value = ''
	try {
		hold(await savePreferences({ jurisdiction: option.id }))
	} catch (error) {
		chosen.value = stored
		failure.value = failureWords(error)
	} finally {
		busy.value = false
	}
}

/**
 * As for the country.
 *
 * @param {string} field - odo_unit, volume_unit, gas_unit or consumption_unit
 * @param {{ id: string }|null} option - what the dropdown now holds
 */
async function chooseUnit(field, option) {
	if (option === null || option.id === units.value[field]) {
		return
	}

	const stored = units.value
	units.value = { ...stored, [field]: option.id }
	busy.value = true
	failure.value = ''
	try {
		hold(await savePreferences({ [field]: option.id }))
	} catch (error) {
		units.value = stored
		failure.value = failureWords(error)
	} finally {
		busy.value = false
	}
}

/**
 * As for the country: a switch showing net after a refusal would claim figures the header does
 * not show.
 *
 * @param {boolean} reclaims - what the switch now holds
 */
async function reclaim(reclaims) {
	const stored = reclaimVat.value
	reclaimVat.value = reclaims
	busy.value = true
	failure.value = ''
	try {
		hold(await savePreferences({ reclaim_vat: reclaims }))
	} catch (error) {
		reclaimVat.value = stored
		failure.value = failureWords(error)
	} finally {
		busy.value = false
	}
}

/**
 * As for VAT. Switched off, the server approves what waits on the vehicles that follow it.
 *
 * @param {boolean} asks - what the switch now holds
 */
async function approve(asks) {
	const stored = bookingApproval.value
	bookingApproval.value = asks
	busy.value = true
	failure.value = ''
	try {
		hold(await savePreferences({ booking_approval: asks }))
	} catch (error) {
		bookingApproval.value = stored
		failure.value = failureWords(error)
	} finally {
		busy.value = false
	}
}

/**
 * As for VAT. It only shows the fields: entries keep the cost centres they name either way.
 *
 * @param {boolean} uses - what the switch now holds
 */
async function useCentres(uses) {
	const stored = costCentres.value
	costCentres.value = uses
	busy.value = true
	failure.value = ''
	try {
		hold(await savePreferences({ cost_centres: uses }))
	} catch (error) {
		costCentres.value = stored
		failure.value = failureWords(error)
	} finally {
		busy.value = false
	}
}

/**
 * Saves when the field is left. An empty field clears the figure; one it cannot read saves
 * nothing, since a typo is not a cleared setting. A refusal restores the stored figure.
 */
async function saveGrid() {
	const typed = grid.value.trim()
	const grams = typed === '' ? null : parseWhole(typed)
	gridUnreadable.value = typed !== '' && grams === null
	if (gridUnreadable.value || grams === stored.gridFactor) {
		return
	}

	busy.value = true
	failure.value = ''
	try {
		hold(await savePreferences({ grid_factor: grams }))
	} catch (error) {
		showGrid()
		failure.value = failureWords(error)
	} finally {
		busy.value = false
	}
}

/**
 * Nextcloud's own picker, one folder. The server takes only a folder of the person's own
 * (docs/architecture.md#the-inbox); a refusal leaves the one they had.
 *
 * @return {Promise<void>} when the pick is saved, refused, or the picker was closed
 */
async function chooseInbox() {
	failure.value = ''
	let node
	try {
		node = await pickNode(t('nextfleet', 'Choose the inbox folder'), { folder: true })
	} catch (error) {
		failure.value = failureWords(error)
		return
	}
	if (node === null) {
		return
	}

	await saveInbox(node.fileid)
}

/**
 * @param {number|null} folder - the folder's file id, or null to stop using one
 * @return {Promise<void>} when it is saved and named, or the refusal is on screen
 */
async function saveInbox(folder) {
	busy.value = true
	failure.value = ''
	try {
		hold(await savePreferences({ inbox_folder: folder }))
		await nameInbox()
	} catch (error) {
		failure.value = failureWords(error)
	} finally {
		busy.value = false
	}
}
</script>

<template>
	<!-- The product name is not translated; everything around it is. -->
	<NcSettingsSection name="NextFleet"
		:description="t('nextfleet', 'Vehicles you add from now on take this country and these units. The ones you already have keep theirs.')">
		<NcNoteCard v-if="failure" type="error" :text="failure" />

		<NcSelect :model-value="selected"
			:options="options"
			:input-label="t('nextfleet', 'Country')"
			:disabled="busy"
			:clearable="false"
			label="label"
			:searchable="false"
			:calculate-position="placeDropdown"
			@update:model-value="choose" />
		<NcSelect v-for="unit in unitFields"
			:key="unit.field"
			:model-value="unit.options.find((option) => option.id === units[unit.field]) ?? null"
			:options="unit.options"
			:input-label="unit.label"
			:disabled="busy"
			:clearable="false"
			label="label"
			:searchable="false"
			:calculate-position="placeDropdown"
			@update:model-value="chooseUnit(unit.field, $event)" />

		<NcCheckboxRadioSwitch :model-value="reclaimVat"
			type="switch"
			:disabled="busy"
			@update:model-value="reclaim">
			{{ t('nextfleet', 'I reclaim VAT') }}
		</NcCheckboxRadioSwitch>
		<p class="hint">
			{{ t('nextfleet', 'Cost figures are shown net of VAT.') }}
		</p>

		<NcTextField v-model="grid"
			:label="t('nextfleet', 'Grid factor for charging, g CO₂/kWh')"
			:helper-text="gridHelp"
			:error="gridUnreadable"
			:disabled="busy"
			inputmode="numeric"
			@change="saveGrid" />

		<div class="inbox">
			<p>
				{{ t('nextfleet', 'Inbox folder') }}:
				<strong class="inbox__folder">{{ inboxWords }}</strong>
			</p>
			<div class="inbox__actions">
				<NcButton :disabled="busy" @click="chooseInbox">
					{{ t('nextfleet', 'Choose folder') }}
				</NcButton>
				<NcButton v-if="inboxFolder !== null"
					variant="tertiary"
					:disabled="busy"
					@click="saveInbox(null)">
					{{ t('nextfleet', 'Stop using it') }}
				</NcButton>
			</div>
			<p class="hint">
				{{ t('nextfleet', 'Point the auto-upload of the Nextcloud mobile app at this folder. Its photos and PDFs that belong to no vehicle yet wait under Inbox in NextFleet. The app never moves or deletes them.') }}
			</p>
		</div>

		<!-- Freelancers first: a vehicle only its owner uses has no bookings to approve
		     (docs/adr/0012-nextfleet-also-serves-a-small-fleet.md). -->
		<div v-if="ownsShared" class="bookings">
			<h3>{{ t('nextfleet', 'Bookings') }}</h3>
			<NcCheckboxRadioSwitch :model-value="bookingApproval"
				type="switch"
				:disabled="busy"
				@update:model-value="approve">
				{{ t('nextfleet', 'Bookings need approval') }}
			</NcCheckboxRadioSwitch>
			<p class="hint">
				{{ t('nextfleet', 'A booking by a driver waits until you or a manager approve it. This applies to each of your vehicles that is set to "As for all my vehicles". When you switch it off, the bookings that wait are approved.') }}
			</p>
		</div>

		<!-- To every user: a freelancer switches it on, an owner of a shared vehicle has it on
		     (docs/adr/0012-nextfleet-also-serves-a-small-fleet.md). -->
		<div class="centres">
			<h3>{{ t('nextfleet', 'Cost centres and budgets') }}</h3>
			<template v-if="!ownsShared">
				<NcCheckboxRadioSwitch :model-value="costCentres"
					type="switch"
					:disabled="busy"
					@update:model-value="useCentres">
					{{ t('nextfleet', 'Use cost centres and budgets') }}
				</NcCheckboxRadioSwitch>
				<p class="hint">
					{{ t('nextfleet', 'Trips and costs then name a cost centre.') }}
				</p>
			</template>
			<template v-if="ownsShared || costCentres">
				<p class="hint">
					{{ t('nextfleet', 'All your vehicles use this list. The people who drive them pick from it.') }}
				</p>
				<CostCentreList />
			</template>
		</div>
	</NcSettingsSection>
</template>

<style scoped>
.hint {
	color: var(--color-text-maxcontrast);
}

.inbox,
.bookings,
.centres {
	margin-top: calc(var(--default-grid-baseline) * 4);
}

.inbox__folder {
	overflow-wrap: anywhere;
}

.inbox__actions {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
}
</style>
