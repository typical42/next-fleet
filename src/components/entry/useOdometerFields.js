/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { ref } from 'vue'

import { t } from '../../utils/l10n.js'
import { whole } from './fields.js'

/**
 * An Odometer Entry: the escape hatch, one number at the moment it was read.
 *
 * @param {object} sheet - the entry sheet this kind is part of
 * @param {import('./fields.js').SheetProps} sheet.props - what it was opened with
 * @param {boolean} sheet.editing - whether it edits an Entry
 * @param {import('vue').Ref<any>} sheet.held - the Entry as last read; null for a new one
 * @param {import('./fields.js').Filled} sheet.filled - what its measures held as it filled them in
 * @param {import('vue').Ref<boolean>} sheet.twoCounters - whether the vehicle counts engine hours too
 * @param {import('vue').Ref<boolean>} sheet.unsure - whether a try of the create lost its answer (src/utils/retried.js)
 */
export function useOdometerFields({ props, editing, held, filled, twoCounters, unsure }) {
	// Which chain an Odometer Entry reads, asked only of a vehicle that keeps two
	// (docs/architecture.md#odometer-rules, rule 4).
	const reads = ref(/** @type {'main'|'second'} */ ('main'))

	// Prefilled, because a driver reads the last three digits off the dashboard, not the whole
	// number.
	const counter = ref(counterText('main', props.vehicle))

	/**
	 * The other chain, prefilled as it stands. What was typed for the first is a number on the
	 * wrong counter, so it goes - unless the Entry is being corrected, where moving it is the
	 * correction.
	 *
	 * @param {'main'|'second'} chain - the counter the person now says they read
	 */
	function readOther(chain) {
		reads.value = chain
		if (!editing) {
			counter.value = filled.counter = counterText(chain, props.vehicle)
		}
	}

	/**
	 * When a new Reading was last sent. A retry after a lost answer is that Reading, so it keeps
	 * the moment; after an answer, or a refusal alone, the next try is read now.
	 *
	 * @type {{at: number, off: number}|null}
	 */
	let taken = null

	/**
	 * @return {Record<string, unknown>} the reading, as its write takes it
	 * @throws {Error} when the counter cannot be read
	 */
	function fields() {
		const complaint = t('nextfleet', 'That is not a counter reading.')
		// An Odometer Entry is the number and nothing else (CONTEXT.md), so an empty field is
		// nothing to record, not a question for the timeline.
		const value = whole(counter, complaint)
		if (value === null) {
			throw new Error(complaint)
		}

		if (taken === null || !unsure.value) {
			taken = { at: Math.floor(Date.now() / 1000), off: -new Date().getTimezoneOffset() }
		}

		return {
			value,
			...(twoCounters.value ? { counter: reads.value } : {}),
			// The reader's clock and offset, not when the server heard of it
			// (docs/architecture.md#time).
			read_at: editing ? held.value.read_at : taken.at,
			read_at_off: editing ? held.value.read_at_off : taken.off,
		}
	}

	/** @param {any} row - the Reading the sheet was opened on */
	function seed(row) {
		reads.value = row.counter
		counter.value = String(row.value)
	}

	return {
		reads,
		twoCounters,
		counter,
		readOther,
		fields,
		seed,
		measures: { counter },
		/**
		 * @param {any} row - the Reading, as the server now holds it
		 * @return {Record<string, string>} its number, as seed() puts it in the field
		 */
		measuresOf: (row) => ({ counter: String(row.value) }),
		/**
		 * @param {import('../../services/api.types.js').Vehicle} vehicle - the vehicle as now read
		 * @return {Record<string, string>} the counter being read, as it now stands
		 */
		measuresOn: (vehicle) => ({ counter: counterText(reads.value, vehicle) }),
	}
}

/**
 * @param {'main'|'second'} chain - the kilometres, or the engine hours beside them
 * @param {import('../../services/api.types.js').Vehicle} vehicle - the vehicle as read
 * @return {string} that counter as a field holds it, or nothing when it was never read
 */
function counterText(chain, vehicle) {
	const value = chain === 'second' ? vehicle.second_value : vehicle.odo_value

	return value === null || value === undefined ? '' : String(value)
}
