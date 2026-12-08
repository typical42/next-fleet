/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { computed, ref, useId, watch } from 'vue'

import { energyPrefill } from '../../services/api.js'
import { t } from '../../utils/l10n.js'
import { formatDecimal } from '../../utils/numbers.js'
import { amountUnitSymbol, unitPriceWord } from '../../utils/unitWords.js'
import { energyWord } from '../../utils/words.js'
import { decimal, decimalText, money, omitted, text } from './fields.js'

/**
 * A fill-up. The amount is the one field it requires (docs/ui.md#the-entry-sheet-in-detail);
 * everything else left empty is left out, and what that costs the numbers is the server's to flag.
 *
 * @param {object} sheet - the entry sheet this kind is part of
 * @param {import('./fields.js').SheetProps} sheet.props - what it was opened with
 * @param {import('vue').ShallowRef<import('../../services/api.types.js').Vehicle>} sheet.shown - the vehicle
 *   whose units the save sends, which the labels name
 * @param {boolean} sheet.editing - whether it edits an Entry
 * @param {import('vue').Ref<any>} sheet.held - the fill-up the edit is written against, as last
 *   read; null for a new one
 * @param {ReturnType<typeof import('./useCostFields.js').useCostFields>} sheet.costs - what the
 *   costs share
 */
export function useEnergyFields({ props, shown, editing, held, costs }) {
	// A fill-up is only of the vehicle's `energy_types` (docs/architecture.md#data-model).
	const energies = computed(() => (props.vehicle.energy_types ?? [])
		.map((/** @type {string} */ id) => ({ id, label: energyWord(id) })))

	// The first energy, so a single-energy vehicle has nothing to choose.
	const energy = ref(/** @type {{id: string, label: string}|null} */ (energies.value[0] ?? null))
	const amount = ref('')
	const total = ref('')
	const unitPrice = ref('')
	// On, because it usually is and consumption is measured full to full
	// (docs/architecture.md#numbers-consumption-cost-emissions).
	const fullTank = ref(true)
	const missedPrevious = ref(false)
	const station = ref('')
	// Not guessed: a wall box and a public charger cost differently.
	const where = ref('')
	const isDc = ref(false)

	// What the server offered, and the price taken from it. A field still holding its prefill is
	// the server's guess, not the driver's word: a later prefill may overwrite it, and a unit price
	// is then not sent beside a total.
	/** @type {import('vue').Ref<import('../../services/api.types.js').EnergyPrefill>} */
	const prefilled = ref({ vat_rate: null, stations: [] })
	const prefilledPrice = ref('')

	const electric = computed(() => energy.value?.id === 'electric')
	// What the amount and the price count in, by the energy and the vehicle's units.
	const amountLabel = computed(() => (electric.value
		? t('nextfleet', 'Amount (kWh)')
		: t('nextfleet', 'Amount ({unit})', { unit: amountUnitSymbol(energy.value?.id ?? '', shown.value) })))
	const priceLabel = computed(() => unitPriceWord(energy.value?.id ?? '', shown.value))
	const stationList = useId()
	const stations = computed(() => [...new Set(prefilled.value.stations.map((one) => one.station))])
	// Hours are read off a counter, kilometres off the odometer, as in the trip's labels.
	const consumptionNeeds = computed(() => (shown.value.odo_unit === 'h'
		? t('nextfleet', 'Consumption needs the counter reading.')
		: t('nextfleet', 'Consumption needs the odometer reading.')))

	/**
	 * A known station prefills the price it last charged for this energy. The guess follows both,
	 * and where there is none the field empties rather than carry another station's price. A price
	 * the driver typed stays.
	 */
	function reprice() {
		// An edit opens on the price the fill-up was saved with, which is no station's guess.
		if (editing || unitPrice.value !== prefilledPrice.value) {
			return
		}

		const last = prefilled.value.stations
			.find((one) => one.station === station.value.trim() && one.energy === energy.value?.id)
		unitPrice.value = last === undefined || last.unit_price === null ? '' : formatDecimal(last.unit_price, 3)
		prefilledPrice.value = unitPrice.value
	}

	watch([station, energy, prefilled], reprice)

	/**
	 * The price, the charging place and DC go out only where they are the editor's word: a price
	 * typed, or on a new fill-up one with no total to derive it from; a place where it shows. The
	 * server keeps what an edit leaves out of these, or derives the price again
	 * (docs/ui.md#the-entry-sheet-in-detail, Energy).
	 *
	 * @param {boolean} whole - every one of them as the fields hold it: the way back an undo writes
	 * @return {Record<string, unknown>} the fill-up, as its write takes it
	 * @throws {Error} when a field cannot be read
	 */
	function fields(whole = false) {
		const complaint = t('nextfleet', 'That is not an amount.')
		const thousandths = decimal(amount, 3, complaint)
		if (thousandths === null) {
			throw new Error(complaint)
		}
		const moment = costs.stated(t('nextfleet', 'A fill-up needs a date.'))
		const price = t('nextfleet', 'That is not a price.')
		const paid = money(props, total, price, 'total')
		const perUnit = decimal(unitPrice, 3, price)
		// Also one the row read back after a refusal does not hold: Save anyway writes what is shown.
		const priced = whole || unitPrice.value !== prefilledPrice.value || (!editing && paid === null)
			|| (held.value !== null && perUnit !== held.value.unit_price)

		return {
			filled_at: moment.at,
			filled_at_off: moment.off,
			filled_at_tz: moment.tz,
			energy: energy.value?.id ?? '',
			full_tank: fullTank.value,
			missed_previous: missedPrevious.value,
			...omitted({
				amount: thousandths,
				total: paid,
				...costs.sharedFields(),
			}),
			...(priced ? { unit_price: perUnit } : {}),
			...costs.hours(),
			...(station.value.trim() === '' ? {} : { station: station.value.trim() }),
			...(whole || (electric.value && where.value !== '') ? { location_kind: where.value || null } : {}),
			...(whole || (electric.value && where.value === 'public') ? { is_dc: isDc.value } : {}),
		}
	}

	/**
	 * @param {any} row - the fill-up the sheet was opened on
	 * @param {{at: number, off: number, tz: string|null}} at - when it happened, its offset and zone
	 */
	function seed(row, at) {
		costs.seed(row, at)
		// An energy the vehicle no longer names is still what was filled (the row is flagged for
		// it), so it is kept rather than swapped for one the dropdown offers.
		energy.value = energies.value.find((one) => one.id === row.energy) ?? { id: row.energy, label: energyWord(row.energy) }
		amount.value = decimalText(row.amount, 3)
		total.value = decimalText(row.total, 2)
		// Held as if prefilled, so fields() can tell it from a price the driver typed.
		unitPrice.value = prefilledPrice.value = decimalText(row.unit_price, 3)
		fullTank.value = row.full_tank
		missedPrevious.value = row.missed_previous
		station.value = text(row.station)
		where.value = text(row.location_kind)
		isDc.value = row.is_dc
	}

	return {
		energies,
		energy,
		amount,
		total,
		unitPrice,
		fullTank,
		missedPrevious,
		station,
		where,
		isDc,
		prefilledPrice,
		electric,
		amountLabel,
		priceLabel,
		stationList,
		stations,
		consumptionNeeds,
		fields,
		seed,
		/** @type {import('./useCostFields.js').CostPrefill} */
		prefill: {
			ask: energyPrefill,
			take: (answer) => {
				prefilled.value = answer
			},
		},
		measures: { entryOdo: costs.entryOdo, amount, unitPrice },
		/**
		 * @param {any} row - the fill-up, as the server now holds it
		 * @return {Record<string, string>} its numbers in a unit, as seed() puts them in the fields
		 */
		measuresOf: (row) => ({ entryOdo: text(row.odo), amount: decimalText(row.amount, 3), unitPrice: decimalText(row.unit_price, 3) }),
	}
}
