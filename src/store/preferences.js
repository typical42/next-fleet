/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { defineStore } from 'pinia'
import { computed, ref } from 'vue'

import { getPreferences, savePreferences } from '../services/api.js'

/**
 * This user's own choices. Not part of the vehicles store: a preference belongs to the person and
 * outlives every vehicle they keep (CONTEXT.md).
 */
export const usePreferencesStore = defineStore('preferences', () => {
	/** The vehicles whose hint this user has answered. @type {import('vue').Ref<string[]>} */
	const dismissed = ref([])

	/** The vehicles whose Logbook Mode question this user has answered. @type {import('vue').Ref<string[]>} */
	const dismissedLogbook = ref([])

	/** The vehicles whose unit question this user has answered. @type {import('vue').Ref<string[]>} */
	const dismissedUnits = ref([])

	/**
	 * When vehicles began to name their units, seconds; null from a server that does not say, which
	 * asks about no vehicle's units (src/components/UnitHint.vue).
	 *
	 * @type {import('vue').Ref<number|null>}
	 */
	const unitsSince = ref(null)

	/** The countries with a logbook ruleset, whose vehicles that question is for. @type {import('vue').Ref<string[]>} */
	const ruled = ref([])

	/**
	 * Whether the preferences have been read. Not the same as an empty list: until then a screen
	 * cannot tell an open hint from a dismissed one; showing a dismissed one undoes the dismissal.
	 */
	const loaded = ref(false)

	/** Whether cost figures are net of VAT. The server's default until it answers. */
	const reclaimVat = ref(false)

	/** Whether bookings wait for an answer on the vehicles that follow this owner's default. */
	const bookingApproval = ref(false)

	/** The period the vehicle header shows, one of `PERIODS` in src/utils/period.js. */
	const period = ref('last-12')

	/**
	 * What the Statistics and Partners screens show their figures in: `mine`, the reader's default
	 * units, or `vehicle`, each vehicle's own. The server's default until it answers.
	 *
	 * @type {import('vue').Ref<'mine'|'vehicle'>}
	 */
	const figureUnits = ref('mine')

	/** The units picked in this session, if any; it outranks every answer, as `picked` does. @type {'mine'|'vehicle'|null} */
	let pickedUnits = null

	/**
	 * The period picked in this session, if any. It outranks every answer: an earlier pick's reply,
	 * a late load, or a refusal would otherwise flip the header back.
	 *
	 * @type {string|null}
	 */
	let picked = null

	/**
	 * The inbox folder's file id, or null while none is chosen. The settings page, another page,
	 * chooses it, so this session never writes it.
	 *
	 * @type {import('vue').Ref<number|null>}
	 */
	const inboxFolder = ref(null)

	/**
	 * The units a new vehicle takes (docs/ui.md#details-that-decide-whether-it-feels-easy), or null
	 * until they are read.
	 *
	 * @type {import('vue').Ref<{ odo_unit: string, volume_unit: string, gas_unit: string, consumption_unit: string }|null>}
	 */
	const unitDefaults = ref(null)

	/** @param {import('../services/api.types.js').Settings} settings - the server's answer */
	function hold(settings) {
		const { odo_unit: odo, volume_unit: volume, gas_unit: gas, consumption_unit: consumption } = settings.preferences
		unitDefaults.value = { odo_unit: odo, volume_unit: volume, gas_unit: gas, consumption_unit: consumption }
		dismissed.value = settings.preferences.dismissed_hints
		dismissedLogbook.value = settings.preferences.dismissed_logbook_hints
		dismissedUnits.value = settings.preferences.dismissed_unit_hints ?? []
		unitsSince.value = settings.units_since ?? null
		ruled.value = settings.jurisdictions.filter((one) => one.logbook_rules).map((one) => one.key)
		inboxFolder.value = settings.preferences.inbox_folder
		reclaimVat.value = settings.preferences.reclaim_vat
		bookingApproval.value = settings.preferences.booking_approval === true
		period.value = picked ?? settings.preferences.kpi_period
		figureUnits.value = pickedUnits ?? (settings.preferences.figure_units === 'vehicle' ? 'vehicle' : 'mine')
		loaded.value = true
	}

	/**
	 * @return {Promise<void>} when this user's preferences are held
	 */
	async function load() {
		hold(await getPreferences())
	}

	/**
	 * The dismissal being written, if one is. Each answer carries the whole list and replaces this
	 * store's copy, so two at once could land out of order, and the older answer would hide the
	 * newer dismissal until the next read.
	 *
	 * @type {Promise<void>}
	 */
	let writing = Promise.resolve()

	/**
	 * Answer one vehicle's hint, for good and on every machine this user opens the app on.
	 * A refusal rejects to the screen that offered the click (src/store/index.js); the next
	 * dismissal, a different click, does not inherit it.
	 *
	 * @param {string} uuid - the vehicle whose hint was answered
	 * @return {Promise<void>} when it is stored
	 */
	function dismiss(uuid) {
		writing = writing.catch(() => {}).then(() => store('dismissed_hints', dismissed, uuid))

		return writing
	}

	/**
	 * Answer one vehicle's Logbook Mode question, as `dismiss()` answers its hint.
	 *
	 * @param {string} uuid - the vehicle whose question was answered
	 * @return {Promise<void>} when it is stored
	 */
	function dismissLogbook(uuid) {
		writing = writing.catch(() => {}).then(() => store('dismissed_logbook_hints', dismissedLogbook, uuid))

		return writing
	}

	/**
	 * Answer one vehicle's unit question, as `dismiss()` answers its hint.
	 *
	 * @param {string} uuid - the vehicle whose question was answered
	 * @return {Promise<void>} when it is stored
	 */
	function dismissUnits(uuid) {
		writing = writing.catch(() => {}).then(() => store('dismissed_unit_hints', dismissedUnits, uuid))

		return writing
	}

	/**
	 * Sends only the vehicle it adds: the server adds it to the stored list and answers the whole
	 * (lib/Service/Account/PreferencesService.php), so a dismissal another tab stored stays. The
	 * list is read first only to skip a dismissal it already holds.
	 *
	 * @param {string} key - the preference holding the list
	 * @param {import('vue').Ref<string[]>} list - this store's copy of it
	 * @param {string} uuid - the vehicle whose hint was answered
	 * @return {Promise<void>} when it is stored
	 */
	async function store(key, list, uuid) {
		if (!loaded.value) {
			await load()
		}

		if (list.value.includes(uuid)) {
			return
		}

		hold(await savePreferences({ [key]: [uuid] }))
	}

	/**
	 * Show another period, and keep it for the next session. Held before the write answers, so the
	 * header reads once; a refusal keeps it for this session and rejects for whoever cares. Queued
	 * behind any other write, so the one stored last is the one picked last.
	 *
	 * @param {string} chosen - one of `PERIODS` in src/utils/period.js
	 * @return {Promise<void>} when it is stored
	 */
	function choosePeriod(chosen) {
		picked = chosen
		period.value = chosen
		writing = writing.catch(() => {}).then(async () => hold(await savePreferences({ kpi_period: chosen })))

		return writing
	}

	/**
	 * Show figures in other units, and keep the choice for the next session. Held before the write
	 * answers, and queued behind any other write, so the one stored last is the one picked last.
	 *
	 * @param {'mine'|'vehicle'} chosen - the reader's default units, or each vehicle's own
	 * @return {Promise<void>} when it is stored
	 */
	function chooseFigureUnits(chosen) {
		pickedUnits = chosen
		figureUnits.value = chosen
		writing = writing.catch(() => {}).then(async () => hold(await savePreferences({ figure_units: chosen })))

		return writing
	}

	/**
	 * @param {string} uuid - the vehicle to ask about
	 * @return {boolean} whether this user has answered its hint
	 */
	function isDismissed(uuid) {
		return dismissed.value.includes(uuid)
	}

	/**
	 * @param {string} uuid - the vehicle to ask about
	 * @return {boolean} whether this user has answered its Logbook Mode question
	 */
	function isLogbookDismissed(uuid) {
		return dismissedLogbook.value.includes(uuid)
	}

	/**
	 * @param {string} uuid - the vehicle to ask about
	 * @return {boolean} whether this user has answered its unit question
	 */
	function isUnitsDismissed(uuid) {
		return dismissedUnits.value.includes(uuid)
	}

	/**
	 * @param {string} jurisdiction - a vehicle's country
	 * @return {boolean} whether it has a logbook ruleset (lib/Jurisdiction/ILogbookRules.php)
	 */
	function hasLogbookRules(jurisdiction) {
		return ruled.value.includes(jurisdiction)
	}

	return {
		bookingApproval: computed(() => bookingApproval.value),
		chooseFigureUnits,
		choosePeriod,
		dismiss,
		dismissLogbook,
		dismissUnits,
		dismissed: computed(() => dismissed.value),
		figureUnits: computed(() => figureUnits.value),
		hasLogbookRules,
		inboxFolder: computed(() => inboxFolder.value),
		isDismissed,
		isLogbookDismissed,
		isUnitsDismissed,
		load,
		loaded,
		period: computed(() => period.value),
		reclaimVat: computed(() => reclaimVat.value),
		unitDefaults: computed(() => unitDefaults.value),
		unitsSince: computed(() => unitsSince.value),
	}
})
