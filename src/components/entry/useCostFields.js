/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { ref } from 'vue'

import { t } from '../../utils/l10n.js'
import { formatDecimal } from '../../utils/numbers.js'
import { decimal, decimalText, offset, seconds, text, whole } from './fields.js'

/**
 * What a cost kind asks the server to prefill it with, and what it takes from the answer.
 *
 * @typedef {object} CostPrefill
 * @property {(uuid: string, at: number, off: number) => Promise<{vat_rate: number|null}>} ask - the
 *   question, for the vehicle and the moment the sheet is on
 * @property {(answer: any) => void} take - keeps the completions the answer offers
 */

/**
 * What the costs share, kept across a switch between them: the moment (now, as each is logged
 * where it happens), the VAT rate and the counters. The counters are never prefilled: consumption
 * is measured against the counter at the pump, not the vehicle's cached one
 * (docs/architecture.md#odometer-rules). A receipt's file was saved where the money was paid.
 *
 * @param {object} sheet - the entry sheet the costs are part of
 * @param {import('./fields.js').SheetProps} sheet.props - what it was opened with
 * @param {boolean} sheet.editing - whether it edits an Entry
 * @param {import('vue').Ref<boolean>} sheet.twoCounters - whether the vehicle counts engine hours too
 */
export function useCostFields({ props, editing, twoCounters }) {
	const costAt = ref(/** @type {Date|null} */ (props.receipt === null ? new Date() : new Date(props.receipt.at * 1000)))
	const vatRate = ref('')
	const entryOdo = ref('')
	const entrySecond = ref('')
	// A Maintenance Record's and an Expense's, kept across a switch between the two like the moment.
	const notes = ref('')

	// The rate the server last offered. A field still holding it is the server's guess, not the
	// person's word, so a later prefill may overwrite it.
	const prefilledVat = ref('')
	let asked = 0

	/**
	 * What a fill-up and a Maintenance Record send alike: the VAT rate and the counters, each null
	 * where the field was left empty.
	 *
	 * @return {Record<string, number|null>} the fields, for omitted()
	 * @throws {Error} when a field cannot be read
	 */
	function sharedFields() {
		const complaint = t('nextfleet', 'That is not a counter reading.')

		return {
			vat_rate: decimal(vatRate, 2, t('nextfleet', 'That is not a VAT rate.')),
			odo: whole(entryOdo, complaint),
			second_odo: twoCounters.value ? whole(entrySecond, complaint) : null,
		}
	}

	/**
	 * @param {any} row - the cost the sheet was opened on
	 * @param {Date} at - when it happened
	 */
	function seed(row, at) {
		costAt.value = at
		vatRate.value = decimalText(row.vat_rate, 2)
		entryOdo.value = text(row.odo)
		entrySecond.value = text(row.second_odo)
		notes.value = text(row.notes)
	}

	/**
	 * What the server prefills a cost with, for the moment the sheet is on: the VAT rate changes on
	 * a day (lib/Jurisdiction/De/RateProvider.php), so an entry dated back is asked about again. A
	 * rate the person typed or cleared stays. A prefill that fails leaves the fields as they were.
	 *
	 * @param {CostPrefill|undefined} of - the kind the sheet is on; none for one that is no cost
	 */
	async function prefill(of) {
		const moment = costAt.value
		if (of === undefined || !(moment instanceof Date) || Number.isNaN(moment.getTime())) {
			return
		}

		// A date typed digit by digit asks once per digit, and only the last question counts.
		const question = ++asked
		let answer
		try {
			answer = await of.ask(props.vehicle.uuid, seconds(moment), offset(moment))
			if (question !== asked) {
				return
			}
		} catch {
			return
		}
		of.take(answer)

		// The rate an Entry was saved with is the person's word, stated or not - an edit is asked
		// for the completions only.
		const rate = answer.vat_rate === null ? '' : formatDecimal(answer.vat_rate, 2)
		if (!editing && vatRate.value === prefilledVat.value) {
			vatRate.value = rate
		}
		prefilledVat.value = rate
	}

	return { costAt, vatRate, entryOdo, entrySecond, twoCounters, notes, sharedFields, seed, prefill }
}
