/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { t } from './l10n.js'
import { bodyWord } from './registration.js'
import { volumeUnitSymbol } from './unitWords.js'

/**
 * What to call a vehicle on screen. The plate is the label a driver uses, and only a label: a
 * vehicle without one is still a vehicle, identified by its uuid (CONTEXT.md).
 *
 * @param {Partial<import('../services/api.types.js').Vehicle>} vehicle - the vehicle as it was read
 * @return {string} its plate, its display name, its make and model, or a stand-in
 */
export function nameOf(vehicle) {
	return vehicle.plate || vehicle.display_name || madeOf(vehicle) || t('nextfleet', 'Unnamed vehicle')
}

/**
 * The Second Label (CONTEXT.md): what the vehicle is, under its name.
 *
 * @param {Partial<import('../services/api.types.js').Vehicle>} vehicle - the vehicle as it was read
 * @return {string} the display name, the make, model and body type, or nothing
 */
export function secondLabelOf(vehicle) {
	const name = nameOf(vehicle)
	const unlike = (/** @type {string|null|undefined} */ label) => label && label !== name ? label : ''

	return unlike(vehicle.display_name)
		|| [unlike(madeOf(vehicle)), bodyWord(vehicle.body_type)].filter(Boolean).join(' · ')
}

/**
 * The second label, and a lifecycle other than `active`: it explains a vehicle sinking down the
 * overview (docs/ui.md#screens).
 *
 * @param {Partial<import('../services/api.types.js').Vehicle>} vehicle - the vehicle as it was read
 * @return {string} the second label, the lifecycle, both, or nothing
 */
export function subtitleOf(vehicle) {
	const parts = [secondLabelOf(vehicle)]
	if (vehicle.lifecycle && vehicle.lifecycle !== 'active') {
		parts.push(lifecycleWord(vehicle.lifecycle))
	}

	return parts.filter(Boolean).join(' · ')
}

/**
 * A lifecycle is a code in the database and a word on screen (docs/ui.md#languages). Translated
 * on call, never at import: the catalogue is registered by the page, not by this module.
 *
 * @param {string} lifecycle - `active`, `laid_up` or `disposed` (CONTEXT.md)
 * @return {string} the word for it
 */
export function lifecycleWord(lifecycle) {
	/** @type {Record<string, string>} */
	const words = {
		active: t('nextfleet', 'Active'),
		laid_up: t('nextfleet', 'Laid up'),
		disposed: t('nextfleet', 'Disposed of'),
	}

	return words[lifecycle] ?? lifecycle
}

/**
 * The roles a grant gives, weakest first (CONTEXT.md, Vehicle Access).
 */
export const ROLES = ['viewer', 'driver', 'manager']

/**
 * @param {string} role - a grant's role, or `owner`, which no grant carries
 * @return {string} its word; the German nouns match the grant notification's
 */
export function roleWord(role) {
	/** @type {Record<string, string>} */
	const words = {
		owner: t('nextfleet', 'Owner'),
		viewer: t('nextfleet', 'Viewer'),
		driver: t('nextfleet', 'Driver'),
		manager: t('nextfleet', 'Manager'),
	}

	return words[role] ?? role
}

/**
 * What a trip may be driven for, in the order it is offered (CONTEXT.md).
 *
 * @type {string[]}
 */
export const CATEGORIES = ['business', 'private', 'commute']

/**
 * A category's word on screen, looked up on call like lifecycleWord().
 *
 * @param {string} category - `business`, `private` or `commute` (CONTEXT.md)
 * @return {string} the word for it, or the code where there is none
 */
export function categoryWord(category) {
	/** @type {Record<string, string>} */
	const words = {
		business: t('nextfleet', 'Business'),
		private: t('nextfleet', 'Private'),
		commute: t('nextfleet', 'Commute'),
	}

	return words[category] ?? category
}

/** What an Expense can be (CONTEXT.md), in the order the sheet offers them. */
export const EXPENSE_CATEGORIES = ['insurance', 'tax', 'toll', 'parking', 'fine', 'lease', 'other']

/**
 * An expense category is a code in the database and a word on screen (docs/ui.md#languages).
 *
 * @param {string} category - one of EXPENSE_CATEGORIES
 * @return {string} the word for it, or the code where there is none
 */
export function expenseWord(category) {
	/** @type {Record<string, string>} */
	const words = {
		insurance: t('nextfleet', 'Insurance'),
		tax: t('nextfleet', 'Vehicle tax'),
		toll: t('nextfleet', 'Toll'),
		parking: t('nextfleet', 'Parking'),
		fine: t('nextfleet', 'Fine'),
		lease: t('nextfleet', 'Lease'),
		other: t('nextfleet', 'Other'),
	}

	return words[category] ?? category
}

/** The kinds of work a Maintenance Record can be (CONTEXT.md), in the order the sheet offers them. */
export const MAINTENANCE_TYPES = ['service', 'repair', 'inspection', 'tyres', 'upgrade']

/**
 * A maintenance type is a code in the database and a word on screen (docs/ui.md#languages).
 *
 * @param {string} type - one of MAINTENANCE_TYPES
 * @return {string} the word for it, or the code where there is none
 */
export function maintenanceWord(type) {
	/** @type {Record<string, string>} */
	const words = {
		service: t('nextfleet', 'Service'),
		repair: t('nextfleet', 'Repair'),
		inspection: t('nextfleet', 'Inspection'),
		tyres: t('nextfleet', 'Tyres'),
		upgrade: t('nextfleet', 'Upgrade'),
	}

	return words[type] ?? type
}

/**
 * An engine or an energy is a code in the database and a word on screen (docs/ui.md#languages).
 * One list for both: an energy is an engine's code minus `hybrid` (CONTEXT.md).
 *
 * @param {string} code - petrol, diesel, lpg, cng, electric or hybrid
 * @return {string} the word for it, or the code where there is none
 */
export function energyWord(code) {
	/** @type {Record<string, string>} */
	const words = {
		petrol: t('nextfleet', 'Petrol'),
		diesel: t('nextfleet', 'Diesel'),
		lpg: t('nextfleet', 'LPG'),
		cng: t('nextfleet', 'CNG'),
		electric: t('nextfleet', 'Electric'),
		hybrid: t('nextfleet', 'Hybrid'),
	}

	return words[code] ?? code
}

/**
 * What a timeline row is called. A trip is named by its route, which is what a driver recognises
 * it by, else by its purpose.
 *
 * @param {import('../services/api.types.js').Entry} entry - the row
 * @return {string} its name
 */
export function entryName(entry) {
	if (entry.energy !== undefined) {
		return energyWord(entry.energy.energy)
	}
	if (entry.maintenance !== undefined) {
		return entry.maintenance.title
	}
	if (entry.expense !== undefined) {
		return entry.expense.category ? expenseWord(entry.expense.category) : t('nextfleet', 'Expense')
	}
	if (entry.trip === undefined) {
		return t('nextfleet', 'Counter reading')
	}

	const route = [entry.trip.from_label, entry.trip.to_label].filter(Boolean)

	return route.join(' → ') || entry.trip.purpose || t('nextfleet', 'Trip')
}

/** What a Document can be (CONTEXT.md), in the order its section lists them. */
export const DOCUMENT_KINDS = ['registration', 'insurance', 'manual', 'receipt', 'photo']

/**
 * A document kind is a code in the database and a word on screen (docs/ui.md#languages).
 *
 * @param {string} kind - one of DOCUMENT_KINDS
 * @return {string} the word for it, or the code where there is none
 */
export function documentKindWord(kind) {
	/** @type {Record<string, string>} */
	const words = {
		registration: t('nextfleet', 'Registration'),
		insurance: t('nextfleet', 'Insurance policy'),
		manual: t('nextfleet', 'Manual'),
		receipt: t('nextfleet', 'Receipt'),
		photo: t('nextfleet', 'Photo'),
	}

	return words[kind] ?? kind
}

/**
 * A country's word on screen, looked up on call like lifecycleWord(). The words live here rather
 * than in lib/Jurisdiction/, because the catalogues are the frontend's.
 *
 * @param {string} key - the registered key, as lib/Jurisdiction/ spells it
 * @param {string} [name] - what the server calls it: English, and the fallback for a country this
 *   bundle has no word for, because untranslated beats missing
 * @return {string} the word for it
 */
export function jurisdictionWord(key, name = key) {
	/** @type {Record<string, string>} */
	const words = {
		de: t('nextfleet', 'Germany'),
		generic: t('nextfleet', 'Generic'),
	}

	return words[key] ?? name
}

/**
 * A column's word on screen, looked up on call like lifecycleWord(). These are the labels the
 * sheets ask by, so a hint names the field the reader will look for.
 *
 * @param {string} column - the column, as the API spells it
 * @param {{odo_unit?: string, volume_unit?: string}} [vehicle] - its units name a trip's counters and the tank's size
 * @return {string} the word for it, or the column where there is none
 */
export function fieldWord(column, vehicle = {}) {
	/** @type {Record<string, string>} */
	const words = {
		vin: t('nextfleet', 'VIN'),
		first_reg: t('nextfleet', 'First registration'),
		tank_ml: t('nextfleet', 'Tank size ({unit})', { unit: volumeUnitSymbol(vehicle.volume_unit ?? 'l') }),
		battery_wh: t('nextfleet', 'Battery capacity (kWh)'),
		currency: t('nextfleet', 'Currency'),
		// What a logbook ruleset may require of a trip (lib/Jurisdiction/ILogbookRules.php).
		plate: t('nextfleet', 'Registration plate'),
		started_at: t('nextfleet', 'Departure'),
		...tripCounterWords(vehicle.odo_unit),
		to_label: t('nextfleet', 'Destination'),
		purpose: t('nextfleet', 'Purpose'),
		partner: t('nextfleet', 'Business partner'),
	}

	return words[column] ?? column
}

/**
 * @param {string[]} columns - the fields a hint or a row asks for, in the order it asks
 * @param {{odo_unit?: string, volume_unit?: string}} [vehicle] - whose fields they are
 * @return {string} their words, as one list for a sentence to carry
 */
export function fieldWords(columns, vehicle) {
	return columns.map((column) => fieldWord(column, vehicle)).join(', ')
}

/**
 * The labels of a trip's two counters. A counter of hours is no odometer, so only a kilometre
 * vehicle's trip says "odometer".
 *
 * @param {string} [odoUnit] - the vehicle's `odo_unit`
 * @return {{start_odo: string, end_odo: string}} the label of each
 */
export function tripCounterWords(odoUnit) {
	return odoUnit === 'h'
		? { start_odo: t('nextfleet', 'Start counter'), end_odo: t('nextfleet', 'End counter') }
		: { start_odo: t('nextfleet', 'Odometer at departure'), end_odo: t('nextfleet', 'Odometer at arrival') }
}

/**
 * @param {Partial<import('../services/api.types.js').Vehicle>} vehicle - the vehicle as it was read
 * @return {string} manufacturer and model, as much of the two as the vehicle carries
 */
function madeOf(vehicle) {
	return [vehicle.manufacturer, vehicle.model].filter(Boolean).join(' ')
}
