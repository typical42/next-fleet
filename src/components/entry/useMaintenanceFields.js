/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { computed, ref, useId, watch } from 'vue'

import { listReminders, maintenancePrefill } from '../../services/api.js'
import { t } from '../../utils/l10n.js'
import { closedByDefault, openByUrgency, reminderTitle, workOf } from '../../utils/reminders.js'
import { MAINTENANCE_TYPES, maintenanceWord } from '../../utils/words.js'
import { decimalText, money, omitted, text } from './fields.js'

/**
 * A Maintenance Record. The title is the one field it requires
 * (docs/ui.md#the-entry-sheet-in-detail); everything else left empty is left out, as on a fill-up.
 *
 * @param {object} sheet - the entry sheet this kind is part of
 * @param {import('./fields.js').SheetProps} sheet.props - what it was opened with
 * @param {import('vue').Ref<string>} sheet.kind - the kind it is on
 * @param {boolean} sheet.editing - whether it edits an Entry
 * @param {ReturnType<typeof import('./useCostFields.js').useCostFields>} sheet.costs - what the
 *   costs share
 */
export function useMaintenanceFields({ props, kind, editing, costs }) {
	// No type until one is picked: the column is nullable, and "service" is one kind of work, not
	// the default of all of it (CONTEXT.md).
	const title = ref('')
	const cost = ref('')
	const workType = ref(/** @type {{id: string, label: string}|null} */ (null))
	const workTypes = computed(() => MAINTENANCE_TYPES.map((id) => ({ id, label: maintenanceWord(id) })))
	const vendor = ref('')
	/** @type {import('vue').Ref<string[]>} */
	const vendors = ref([])
	const vendorList = useId()

	// The reminder a Maintenance Record closes (docs/architecture.md#reminder-engine). What the
	// record closes or the banner asked for is somebody's word; until then the most urgent reminder
	// is picked when the work is its kind.
	/** @type {import('vue').Ref<import('../../services/api.types.js').Reminder[]>} */
	const reminders = ref([])
	const closing = ref(props.entry?.closes ?? props.closes)
	const picked = ref(editing || props.closes !== null)
	const closesLabel = useId()
	// The open ones, and the one the record closes although its occurrence is over.
	const closable = computed(() => {
		const open = openByUrgency(reminders.value)
		const held = reminders.value.find((one) => one.uuid === closing.value)

		return held === undefined || open.includes(held) ? open : [held, ...open]
	})

	/**
	 * @param {string} uuid - the reminder a chip stands for
	 * @param {boolean} on - whether it was tapped on or off
	 */
	function pick(uuid, on) {
		picked.value = true
		closing.value = on ? uuid : null
	}

	let listed = false
	// Read once the sheet is on a Maintenance Record. Without the list the record saves as it would
	// without a reminder, so a failure is not reported.
	watch(kind, async (now) => {
		if (now !== 'maintenance' || listed) {
			return
		}
		listed = true
		try {
			reminders.value = await listReminders(props.vehicle.uuid)
		} catch {
			listed = false
		}
	}, { immediate: true })

	watch([reminders, workType], ([listed, type]) => {
		if (!picked.value) {
			closing.value = closedByDefault(listed, type?.id ?? null)
		}
	})

	// *Done* in the due banner names the work, so the record opens saying what it is, once the
	// list has the reminder. A word the driver typed meanwhile stays.
	watch(reminders, (listed) => {
		const done = listed.find((one) => one.uuid === props.closes)
		if (editing || done === undefined) {
			return
		}
		if (title.value === '') {
			title.value = reminderTitle(done)
		}
		if (workType.value === null) {
			workType.value = workTypes.value.find((one) => one.id === workOf(done)) ?? null
		}
	})

	/**
	 * @return {Record<string, unknown>} the record, as its write takes it
	 * @throws {Error} when a field cannot be read
	 */
	function fields() {
		const complaint = t('nextfleet', 'A maintenance record needs a title.')
		if (title.value.trim() === '') {
			throw new Error(complaint)
		}
		const moment = costs.stated(t('nextfleet', 'A maintenance record needs a date.'))

		return {
			done_at: moment.at,
			done_at_off: moment.off,
			done_at_tz: moment.tz,
			title: title.value.trim(),
			...omitted({
				type: workType.value?.id ?? null,
				vendor: vendor.value.trim() || null,
				notes: costs.notes.value.trim() || null,
				// An edit is a full replace, so a record sent without it closes nothing any more.
				closes: closing.value,
			}),
			...omitted({
				cost: money(props, cost, t('nextfleet', 'That is not a price.'), 'cost'),
				...costs.sharedFields(),
			}),
			...costs.hours(),
		}
	}

	/**
	 * @param {any} row - the record the sheet was opened on
	 * @param {{at: number, off: number, tz: string|null}} at - when the work was done, its offset and zone
	 */
	function seed(row, at) {
		costs.seed(row, at)
		title.value = row.title
		cost.value = decimalText(row.cost, 2)
		workType.value = workTypes.value.find((one) => one.id === row.type) ?? null
		vendor.value = text(row.vendor)
	}

	return {
		title,
		cost,
		workType,
		workTypes,
		vendor,
		vendors,
		vendorList,
		closing,
		closesLabel,
		closable,
		pick,
		fields,
		seed,
		/** @type {import('./useCostFields.js').CostPrefill} */
		prefill: {
			ask: maintenancePrefill,
			take: (answer) => {
				vendors.value = answer.vendors
			},
		},
		measures: { entryOdo: costs.entryOdo },
		/**
		 * @param {any} row - the record, as the server now holds it
		 * @return {Record<string, string>} its counter, as seed() puts it in the field
		 */
		measuresOf: (row) => ({ entryOdo: text(row.odo) }),
	}
}
