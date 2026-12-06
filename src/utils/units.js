/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * The only place on the screen that knows a conversion factor, the same table as
 * lib/Service/Units/Units.php (docs/adr/0014-a-measured-value-keeps-its-unit.md). A stored value is
 * never converted; only a worked-out figure passes through here.
 */

export const DISTANCE = 'distance'
export const VOLUME = 'volume'
export const GAS = 'gas'
export const CONSUMPTION = 'consumption'

/**
 * One of each unit in the first unit of its kind, exactly: a mile and both gallons by their legal
 * definitions, and a gasoline gallon equivalent of CNG by the mass the US counts for it. Strings, as
 * the server keeps them, so both read the same digits. A cubic metre of gas holds no fixed mass, so it
 * has no factor.
 *
 * @type {Record<string, Record<string, string|null>>}
 */
const FACTORS = {
	[DISTANCE]: { km: '1', mi: '1.609344' },
	[VOLUME]: { l: '1', us_gal: '3.785411784', uk_gal: '4.54609' },
	[GAS]: { kg: '1', m3: null, gge: '2.567' },
}

/**
 * How a liquid's consumption is shown. The server works each figure out in one of them
 * (Units::consumption()), so the screen holds no factor for it.
 */
const FORMS = ['l_100km', 'km_l', 'mpg_us', 'mpg_uk']

/**
 * @param {string} kind - DISTANCE, VOLUME, GAS or CONSUMPTION
 * @return {string[]} its units, the first being the one the factors count in
 */
export function unitsOf(kind) {
	return kind === CONSUMPTION ? [...FORMS] : Object.keys(FACTORS[kind] ?? {})
}

/**
 * @param {string} kind - DISTANCE, VOLUME or GAS
 * @param {string} unit - one of unitsOf(kind)
 * @return {boolean} whether it converts to the others of its kind; a cubic metre of gas does not
 */
export function hasFactor(kind, unit) {
	return typeof FACTORS[kind]?.[unit] === 'string'
}

/**
 * @param {string} kind - DISTANCE, VOLUME or GAS
 * @param {string} unit - one of unitsOf(kind)
 * @return {number} one of it in the first unit of its kind
 */
function factor(kind, unit) {
	const exact = FACTORS[kind]?.[unit]
	if (typeof exact !== 'string') {
		throw new RangeError(`${kind} has no unit ${unit}`)
	}

	return Number(exact)
}

/**
 * A worked-out figure in another unit of its kind.
 *
 * @param {number} value - the figure, in `from`
 * @param {string} kind - DISTANCE, VOLUME or GAS
 * @param {string} from - one of unitsOf(kind)
 * @param {string} to - one of unitsOf(kind)
 * @return {number} the figure in `to`
 */
export function convert(value, kind, from, to) {
	return value * factor(kind, from) / factor(kind, to)
}

/** The vehicle columns a unit change changes, each with its kind (lib/Service/Units/UnitChange.php). */
export const UNIT_COLUMNS = { odo_unit: DISTANCE, volume_unit: VOLUME, gas_unit: GAS }

/**
 * The units a unit change may change on a vehicle: the counter unless it counts hours, which have
 * no other unit of their kind, the volume if it takes a liquid, the gas unit if it takes CNG.
 *
 * @param {Partial<import('../services/api.types.js').Vehicle>} vehicle - the vehicle as it was read
 * @return {{column: string, kind: string, from: string}[]} each with its kind and current unit
 */
export function unitsUsed(vehicle) {
	const energies = vehicle.energy_types ?? []
	/** @type {Record<string, boolean>} */
	const uses = {
		odo_unit: vehicle.odo_unit !== 'h',
		volume_unit: energies.some((one) => one !== 'electric' && one !== 'cng'),
		gas_unit: energies.includes('cng'),
	}

	return Object.entries(UNIT_COLUMNS)
		.filter(([column]) => uses[column])
		.map(([column, kind]) => ({ column, kind, from: /** @type {any} */ (vehicle)[column] ?? '' }))
}

/**
 * The units of unitsUsed() that differ from the owner's defaults.
 *
 * @param {Partial<import('../services/api.types.js').Vehicle>} vehicle - the vehicle as it was read
 * @param {{odo_unit: string, volume_unit: string, gas_unit: string}|null} defaults - the owner's, null until read
 * @return {{column: string, kind: string, from: string, to: string}[]} the units to ask about
 */
export function unitsInQuestion(vehicle, defaults) {
	if (defaults === null) {
		return []
	}

	return unitsUsed(vehicle)
		.map((one) => ({ ...one, to: /** @type {any} */ (defaults)[one.column] }))
		.filter((one) => unitsOf(one.kind).includes(one.to) && one.from !== one.to)
}

/**
 * The request field `units` of a write: the vehicle's units as the sheet showed them, only those
 * the write's numbers count in. The server refuses the write if one moved meanwhile
 * (docs/api.md#units-the-sheet-showed).
 *
 * @param {Partial<Record<keyof UNIT_COLUMNS, string|null>>} vehicle - the vehicle as the sheet read it
 * @param {(keyof UNIT_COLUMNS)[]} columns - the unit columns the write's numbers count in
 * @return {{units?: import('../services/api.types.js').ShownUnits}} the field, or nothing when no number has a unit
 */
export function shownUnits(vehicle, columns) {
	const units = Object.fromEntries(columns
		.filter((column) => typeof vehicle[column] === 'string')
		.map((column) => [column, vehicle[column]]))

	return Object.keys(units).length === 0 ? {} : { units }
}
