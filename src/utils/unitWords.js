/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getCanonicalLocale } from '@nextcloud/l10n'

import { t } from './l10n.js'
import { formatCount } from './numbers.js'

/**
 * The words Intl knows for a counter unit (docs/ui.md#languages). Hours keep their `h`, which
 * Intl would write as "hr" or "Std.".
 *
 * @type {Record<string, string>}
 */
const INTL_UNITS = { km: 'kilometer', mi: 'mile' }

/**
 * A count with its unit, as the reader's locale writes both.
 *
 * @param {number} value - the whole number to write out
 * @param {string} unit - the vehicle's `odo_unit`, or `h` for its second counter
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {string} e.g. `148.320 km` or `92,013 mi`
 */
export function formatCounter(value, unit, locale = getCanonicalLocale()) {
	return INTL_UNITS[unit] === undefined
		? [formatCount(value, locale), unit].filter(Boolean).join(' ')
		: new Intl.NumberFormat(locale, { style: 'unit', unit: INTL_UNITS[unit] }).format(value)
}

/**
 * A counter unit alone, as a label or a heading names it.
 *
 * @param {string} unit - the vehicle's `odo_unit`, or `h` for its second counter
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {string} e.g. `km` or `mi`
 */
export function counterUnitSymbol(unit, locale = getCanonicalLocale()) {
	return INTL_UNITS[unit] === undefined
		? unit
		: new Intl.NumberFormat(locale, { style: 'unit', unit: INTL_UNITS[unit] }).formatToParts(1).find((part) => part.type === 'unit')?.value ?? unit
}

/**
 * The hundred of a counter unit that a rate is per, as Intl writes it: a plural where the language
 * has one, so never a unit word glued to a literal number.
 *
 * @param {string} unit - the counter unit a rate is per: `km` or `mi`
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {string} e.g. `100 km`, or `100 mil` in Polish
 */
export function hundredOf(unit, locale = getCanonicalLocale()) {
	return formatCounter(100, unit, locale)
}

/**
 * A counter unit in words, as a choice between counters names it.
 *
 * @param {string} unit - `km`, `mi` or `h`
 * @return {string} the word, or the unit where there is none
 */
export function counterUnitName(unit) {
	/** @type {Record<string, string>} */
	const words = {
		km: t('nextfleet', 'Kilometres'),
		mi: t('nextfleet', 'Miles'),
		h: t('nextfleet', 'Engine hours'),
	}

	return words[unit] ?? unit
}

/**
 * A counter, volume or gas unit inside a sentence, where English writes it in lower case and German
 * keeps its noun's capital. The choice labels (counterUnitName() and its kin) start with a capital.
 *
 * @param {string} unit - `km`, `mi`, `h`, `l`, `us_gal`, `uk_gal`, `kg`, `m3` or `gge`
 * @return {string} the word, or the unit where there is none
 */
export function unitInSentence(unit) {
	/** @type {Record<string, string>} */
	const words = {
		// TRANSLATORS: a unit inside a sentence, e.g. "The numbers are already kilometres".
		km: t('nextfleet', 'kilometres'),
		// TRANSLATORS: a unit inside a sentence, e.g. "The numbers are already miles".
		mi: t('nextfleet', 'miles'),
		// TRANSLATORS: a unit inside a sentence.
		h: t('nextfleet', 'engine hours'),
		// TRANSLATORS: a unit inside a sentence, e.g. "This vehicle uses litres instead of US gallons".
		l: t('nextfleet', 'litres'),
		us_gal: t('nextfleet', 'US gallons'),
		uk_gal: t('nextfleet', 'UK gallons'),
		// TRANSLATORS: a unit of CNG inside a sentence.
		kg: t('nextfleet', 'kilograms'),
		// TRANSLATORS: a unit of CNG inside a sentence.
		m3: t('nextfleet', 'cubic metres'),
		// TRANSLATORS: a unit of CNG inside a sentence.
		gge: t('nextfleet', 'gasoline gallon equivalents'),
	}

	return words[unit] ?? unit
}

/**
 * The words Intl knows for a volume unit. The litre keeps its `l`, which Intl writes as "L" in
 * some locales; a UK gallon is not among the units Intl takes, so the catalogue names it.
 *
 * @type {Record<string, string>}
 */
const INTL_VOLUMES = { us_gal: 'gallon' }

/**
 * The decimals a pump states: hundredths of a litre, thousandths of a gallon.
 *
 * @type {Record<string, number>}
 */
const VOLUME_DIGITS = { l: 2, us_gal: 3, uk_gal: 3 }

/**
 * A volume unit alone, as a label names it.
 *
 * @param {string} unit - the vehicle's `volume_unit`
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {string} e.g. `l`, `gal`, or `US gal` in British English
 */
export function volumeUnitSymbol(unit, locale = getCanonicalLocale()) {
	if (unit === 'uk_gal') {
		return t('nextfleet', 'UK gal')
	}

	return INTL_VOLUMES[unit] === undefined
		? unit
		: new Intl.NumberFormat(locale, { style: 'unit', unit: INTL_VOLUMES[unit] }).formatToParts(1).find((part) => part.type === 'unit')?.value ?? unit
}

/**
 * A volume unit in words, as a choice between them names it.
 *
 * @param {string} unit - `l`, `us_gal` or `uk_gal`
 * @return {string} the word, or the unit where there is none
 */
export function volumeUnitName(unit) {
	/** @type {Record<string, string>} */
	const words = {
		l: t('nextfleet', 'Litres'),
		us_gal: t('nextfleet', 'US gallons'),
		uk_gal: t('nextfleet', 'UK gallons'),
	}

	return words[unit] ?? unit
}

/**
 * The words Intl knows for a gas unit. A cubic metre is not among the units Intl takes, and `m³`
 * is the symbol every language writes; the catalogue names a gasoline gallon equivalent.
 *
 * @type {Record<string, string>}
 */
const INTL_GASES = { kg: 'kilogram' }

/**
 * The decimals a CNG pump states: hundredths of a kilogram or a cubic metre, thousandths of a GGE
 * as of a gallon.
 *
 * @type {Record<string, number>}
 */
const GAS_DIGITS = { kg: 2, m3: 2, gge: 3 }

/**
 * A gas unit alone, as a label names it.
 *
 * @param {string} unit - the vehicle's `gas_unit`
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {string} e.g. `kg`, `m³` or `GGE`
 */
export function gasUnitSymbol(unit, locale = getCanonicalLocale()) {
	if (unit === 'm3') {
		return 'm³'
	}
	if (unit === 'gge') {
		return t('nextfleet', 'GGE')
	}

	return INTL_GASES[unit] === undefined
		? unit
		: new Intl.NumberFormat(locale, { style: 'unit', unit: INTL_GASES[unit] }).formatToParts(1).find((part) => part.type === 'unit')?.value ?? unit
}

/**
 * A gas unit in words, as a choice between them names it.
 *
 * @param {string} unit - `kg`, `m3` or `gge`
 * @return {string} the word, or the unit where there is none
 */
export function gasUnitName(unit) {
	/** @type {Record<string, string>} */
	const words = {
		kg: t('nextfleet', 'Kilograms'),
		m3: t('nextfleet', 'Cubic metres'),
		gge: t('nextfleet', 'Gasoline gallon equivalents'),
	}

	return words[unit] ?? unit
}

/**
 * The units a vehicle fills in. A vehicle read before it named one counts litres and kilograms, as
 * the server defaults them.
 *
 * @typedef {{volume_unit?: string, gas_unit?: string}} FillUnits
 */

/**
 * The label of a fill-up's price field: per one of what its amount counts.
 *
 * @param {string} energy - the energy filled
 * @param {FillUnits} units - the vehicle's units
 * @return {string} e.g. "Price per US gallon"
 */
export function unitPriceWord(energy, units) {
	/** @type {Record<string, string>} */
	const words = {
		kWh: t('nextfleet', 'Price per kWh'),
		us_gal: t('nextfleet', 'Price per US gallon'),
		uk_gal: t('nextfleet', 'Price per UK gallon'),
		kg: t('nextfleet', 'Price per kilogram'),
		m3: t('nextfleet', 'Price per cubic metre'),
		gge: t('nextfleet', 'Price per GGE'),
	}

	return words[amountUnit(energy, units)] ?? t('nextfleet', 'Price per litre')
}

/**
 * The unit a fill-up's amount counts thousandths of (docs/architecture.md#data-model): a
 * kilowatt-hour for electricity, the vehicle's gas unit for CNG, else its volume unit.
 *
 * @param {string} energy - the energy filled
 * @param {FillUnits} units - the vehicle's units
 * @return {string} `kWh`, a gas unit or a volume unit
 */
export function amountUnit(energy, units) {
	if (energy === 'electric') {
		return 'kWh'
	}

	return energy === 'cng' ? units.gas_unit ?? 'kg' : units.volume_unit ?? 'l'
}

/**
 * The unit of amountUnit() alone, as a label names it.
 *
 * @param {string} energy - the energy filled
 * @param {FillUnits} units - the vehicle's units
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {string} e.g. `kWh`, `kg` or `gal`
 */
export function amountUnitSymbol(energy, units, locale = getCanonicalLocale()) {
	const unit = amountUnit(energy, units)
	if (unit === 'kWh') {
		return unit
	}

	return energy === 'cng' ? gasUnitSymbol(unit, locale) : volumeUnitSymbol(unit, locale)
}

/**
 * A fill-up's amount as the timeline states it: thousandths of its amountUnit().
 *
 * @param {number} amount - the stored integer
 * @param {string} energy - the energy it is an amount of
 * @param {FillUnits} units - the vehicle's units
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {string} the amount with its unit
 */
export function formatEnergyAmount(amount, energy, units, locale = getCanonicalLocale()) {
	const unit = amountUnit(energy, units)
	const intl = energy === 'cng' ? INTL_GASES[unit] : INTL_VOLUMES[unit]
	const digits = (energy === 'cng' ? GAS_DIGITS[unit] : VOLUME_DIGITS[unit]) ?? 2
	if (intl !== undefined) {
		return new Intl.NumberFormat(locale, { style: 'unit', unit: intl, maximumFractionDigits: digits }).format(amount / 1000)
	}
	const number = new Intl.NumberFormat(locale, { maximumFractionDigits: digits }).format(amount / 1000)

	return `${number} ${amountUnitSymbol(energy, units, locale)}`
}

/**
 * A consumption unit in words, as a choice between them names it.
 *
 * @param {string} unit - `l_100km`, `km_l`, `mpg_us` or `mpg_uk`
 * @return {string} the word, or the unit where there is none
 */
export function consumptionUnitName(unit) {
	/** @type {Record<string, string>} */
	const words = {
		l_100km: t('nextfleet', 'Litres per 100 km'),
		km_l: t('nextfleet', 'Kilometres per litre'),
		mpg_us: t('nextfleet', 'Miles per US gallon'),
		mpg_uk: t('nextfleet', 'Miles per UK gallon'),
	}

	return words[unit] ?? unit
}

/**
 * A segment's consumption as the server worked it out (ConsumptionService): in the vehicle's
 * consumption unit, or where `unit` is null, the amount's unit per 100 of the counter unit or per
 * hour (docs/ui.md#details-that-decide-whether-it-feels-easy). One decimal is as precise as a pump
 * and an odometer are. The litre keeps its `l` and the imperial mpg is the catalogue's
 * (volumeUnitSymbol()).
 *
 * @param {{value: number, per: string, unit?: string|null}} consumption - the figure
 * @param {string} energy - what the amount was of
 * @param {FillUnits} units - the vehicle's units
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {string} e.g. `6,1 l/100 km`, `30.0 mpg`, `4,1 kg/100 km` or `4,5 l/h`
 */
export function formatConsumption(consumption, energy, units, locale = getCanonicalLocale()) {
	const digits = { minimumFractionDigits: 1, maximumFractionDigits: 1 }
	const number = new Intl.NumberFormat(locale, digits).format(consumption.value)
	switch (consumption.unit) {
	case 'l_100km':
		return `${number} l/${hundredOf('km', locale)}`
	case 'km_l':
		return `${number} ${counterUnitSymbol('km', locale)}/l`
	case 'mpg_us':
		return new Intl.NumberFormat(locale, { ...digits, style: 'unit', unit: 'mile-per-gallon' }).format(consumption.value)
	case 'mpg_uk':
		return `${number} ${t('nextfleet', 'UK mpg')}`
	}
	return `${number} ${amountUnitSymbol(energy, units, locale)}/${consumption.per === 'h' ? 'h' : hundredOf(consumption.per, locale)}`
}

/**
 * The rolling wall-side figure (ConsumptionService::wallSide()) beside the segment one. It counts
 * what the charger delivered, not what the battery kept, so it says so rather than pass for the
 * segment figure (docs/architecture.md#numbers-consumption-cost-emissions).
 *
 * @param {{value: number, per: string}} rolling - kWh per 100 of `per`, or per hour
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {{figure: string, note: string}} e.g. `≈ 19,0 kWh/100 km` and the line under it
 */
export function formatWallSide(rolling, locale = getCanonicalLocale()) {
	return {
		figure: `≈ ${formatConsumption(rolling, 'electric', {}, locale)}`,
		note: t('nextfleet', 'Approximate: counted at the charger, so charging losses are included'),
	}
}

/**
 * A vehicle's counter as the overview shows it. The unit is the vehicle's own `odo_unit`, so a
 * generator counted in hours never borrows a car's kilometres, nor a car in miles
 * (docs/ui.md#languages).
 *
 * @param {Partial<import('../services/api.types.js').Vehicle>} vehicle - the vehicle as it was read
 * @param {string} [locale] - defaults to the one Nextcloud resolved for this session
 * @return {string} the counter with its unit, or nothing when the vehicle has never been read
 */
export function formatOdometer(vehicle, locale = getCanonicalLocale()) {
	if (vehicle.odo_value === null || vehicle.odo_value === undefined) {
		return ''
	}

	return formatCounter(vehicle.odo_value, vehicle.odo_unit ?? '', locale)
}
