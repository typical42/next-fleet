/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { computed, ref } from 'vue'

import { expensePrefill } from '../../services/api.js'
import { t } from '../../utils/l10n.js'
import { EXPENSE_CATEGORIES, expenseWord } from '../../utils/words.js'
import { decimal, decimalText, money, omitted } from './fields.js'

/**
 * An Expense. The amount is the one field it requires (docs/ui.md#the-entry-sheet-in-detail); it
 * knows no counter.
 *
 * @param {object} sheet - the entry sheet this kind is part of
 * @param {import('./fields.js').SheetProps} sheet.props - what it was opened with
 * @param {ReturnType<typeof import('./useCostFields.js').useCostFields>} sheet.costs - what the
 *   costs share
 */
export function useExpenseFields({ props, costs }) {
	// No category until one is picked: the column is nullable, and no one category is the default
	// of all spending.
	const spent = ref('')
	const spentOn = ref(/** @type {{id: string, label: string}|null} */ (null))
	const spentOns = computed(() => EXPENSE_CATEGORIES.map((id) => ({ id, label: expenseWord(id) })))

	/**
	 * @return {Record<string, unknown>} the expense, as its write takes it
	 * @throws {Error} when a field cannot be read
	 */
	function fields() {
		const complaint = t('nextfleet', 'That is not an amount.')
		const cents = money(props, spent, complaint, 'amount')
		if (cents === null) {
			throw new Error(complaint)
		}
		const moment = costs.stated(t('nextfleet', 'An expense needs a date.'))

		return {
			spent_at: moment.at,
			spent_at_off: moment.off,
			spent_at_tz: moment.tz,
			amount: cents,
			...omitted({
				category: spentOn.value?.id ?? null,
				vat_rate: decimal(costs.vatRate, 2, t('nextfleet', 'That is not a VAT rate.')),
				notes: costs.notes.value.trim() || null,
			}),
		}
	}

	/**
	 * @param {any} row - the expense the sheet was opened on
	 * @param {{at: number, off: number, tz: string|null}} at - when the money was spent, its offset and zone
	 */
	function seed(row, at) {
		costs.seed(row, at)
		spent.value = decimalText(row.amount, 2)
		spentOn.value = spentOns.value.find((one) => one.id === row.category) ?? null
	}

	return {
		spent,
		spentOn,
		spentOns,
		fields,
		seed,
		/** @type {import('./useCostFields.js').CostPrefill} */
		prefill: {
			// Its category is asked about too: some carry no VAT (IRateProvider::vatFreeCategories()).
			ask: (uuid, at, off) => expensePrefill(uuid, at, off, spentOn.value?.id ?? null),
			take: () => {},
		},
		measures: {},
		/** @return {Record<string, string>} nothing: an expense counts in no unit but money */
		measuresOf: () => ({}),
	}
}
