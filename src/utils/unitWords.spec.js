/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'
import { consumptionUnitName, counterUnitSymbol, formatConsumption, formatCounter, formatEnergyAmount, formatOdometer, formatWallSide, gasUnitName, gasUnitSymbol, hundredOf, unitPriceWord, volumeUnitName, volumeUnitSymbol } from './unitWords.js'

vi.mock('@nextcloud/l10n', () => ({
	getCanonicalLocale: () => 'en-GB',
	t: (/** @type {string} */ app, /** @type {string} */ text, /** @type {Record<string, string>} */ vars = {}) => text.replace(/\{(\w+)\}/g, (/** @type {string} */ whole, /** @type {string} */ key) => vars[key] ?? whole),
}))

describe('formatEnergyAmount', () => {
	it('says the volume unit for a fuel and kilowatt-hours for electricity', () => {
		expect(formatEnergyAmount(48200, 'diesel', { volume_unit: 'l' }, 'de-DE')).toBe('48,2 l')
		expect(formatEnergyAmount(13456, 'electric', { volume_unit: 'us_gal' }, 'en-GB')).toBe('13.46 kWh')
		expect(formatEnergyAmount(40000, 'petrol', { volume_unit: 'l' }, 'en-GB')).toBe('40 l')
	})

	/** A US pump states thousandths of a gallon, and so does the row. */
	it('writes gallons to the thousandth, as the pump does', () => {
		expect(formatEnergyAmount(10532, 'petrol', { volume_unit: 'us_gal' }, 'en-US')).toBe('10.532 gal')
		expect(formatEnergyAmount(10532, 'petrol', { volume_unit: 'us_gal' }, 'en-GB')).toBe('10.532 US gal')
		expect(formatEnergyAmount(9250, 'diesel', { volume_unit: 'uk_gal' }, 'en-GB')).toBe('9.25 UK gal')
	})

	/** "L" is what Intl writes in en-US; the screen of a vehicle in litres stays as it was. */
	it('keeps the litre as l in every locale', () => {
		expect(formatEnergyAmount(48200, 'diesel', { volume_unit: 'l' }, 'en-US')).toBe('48.2 l')
	})
})

describe('CNG', () => {
	/** Kilograms where Intl has them, m³ as the symbol every language writes, GGE from the catalogue. */
	it('says the gas unit of the vehicle', () => {
		expect(formatEnergyAmount(4200, 'cng', { volume_unit: 'l', gas_unit: 'kg' }, 'de-DE')).toBe('4,2 kg')
		expect(formatEnergyAmount(4250, 'cng', { volume_unit: 'l', gas_unit: 'm3' }, 'en-GB')).toBe('4.25 m³')
		expect(formatEnergyAmount(4125, 'cng', { volume_unit: 'us_gal', gas_unit: 'gge' }, 'en-US')).toBe('4.125 GGE')
	})

	/** A vehicle read before it named a gas unit filled CNG by the kilogram. */
	it('counts kilograms where the vehicle names no gas unit', () => {
		expect(formatEnergyAmount(4200, 'cng', { volume_unit: 'l' }, 'en-GB')).toBe('4.2 kg')
	})

	it('names each gas unit short and in words', () => {
		expect(['kg', 'm3', 'gge'].map((unit) => gasUnitSymbol(unit, 'en-US'))).toEqual(['kg', 'm³', 'GGE'])
		expect(['kg', 'm3', 'gge'].map(gasUnitName)).toEqual(['Kilograms', 'Cubic metres', 'Gasoline gallon equivalents'])
	})

	it('asks the price per one of the gas unit', () => {
		expect(['kg', 'm3', 'gge'].map((unit) => unitPriceWord('cng', { volume_unit: 'us_gal', gas_unit: unit })))
			.toEqual(['Price per kilogram', 'Price per cubic metre', 'Price per GGE'])
	})

	it('says the gas unit per 100 of the counter', () => {
		expect(formatConsumption({ value: 4.06, per: 'km', unit: null }, 'cng', { volume_unit: 'l', gas_unit: 'kg' }, 'de-DE')).toBe('4,1 kg/100 km')
		expect(formatConsumption({ value: 2.5, per: 'mi', unit: null }, 'cng', { volume_unit: 'us_gal', gas_unit: 'gge' }, 'en-US')).toBe('2.5 GGE/100 mi')
	})
})

describe('volume words', () => {
	it('names each volume unit short, as a label beside a field', () => {
		expect([volumeUnitSymbol('l', 'en-US'), volumeUnitSymbol('us_gal', 'en-US'), volumeUnitSymbol('us_gal', 'en-GB'), volumeUnitSymbol('uk_gal', 'en-GB')])
			.toEqual(['l', 'gal', 'US gal', 'UK gal'])
	})

	it('names each volume unit in words, as a choice between them', () => {
		expect(['l', 'us_gal', 'uk_gal'].map(volumeUnitName)).toEqual(['Litres', 'US gallons', 'UK gallons'])
	})

	it('asks the price per one of the volume unit, or per kWh', () => {
		expect([unitPriceWord('petrol', { volume_unit: 'l' }), unitPriceWord('petrol', { volume_unit: 'us_gal' }), unitPriceWord('diesel', { volume_unit: 'uk_gal' }), unitPriceWord('electric', { volume_unit: 'us_gal' })])
			.toEqual(['Price per litre', 'Price per US gallon', 'Price per UK gallon', 'Price per kWh'])
	})
})

describe('formatConsumption', () => {
	it('names the consumption unit the server worked the figure out in', () => {
		expect(formatConsumption({ value: 6.125, per: 'km', unit: 'l_100km' }, 'diesel', { volume_unit: 'l' }, 'de-DE')).toBe('6,1 l/100 km')
		expect(formatConsumption({ value: 6.2, per: 'mi', unit: 'l_100km' }, 'petrol', { volume_unit: 'l' }, 'en-US')).toBe('6.2 l/100 km')
		expect(formatConsumption({ value: 15, per: 'km', unit: 'km_l' }, 'diesel', { volume_unit: 'l' }, 'ja-JP')).toBe('15.0 km/l')
		expect(formatConsumption({ value: 30, per: 'mi', unit: 'mpg_us' }, 'petrol', { volume_unit: 'us_gal' }, 'en-US')).toBe('30.0 mpg')
		expect(formatConsumption({ value: 41.37, per: 'mi', unit: 'mpg_uk' }, 'petrol', { volume_unit: 'l' }, 'en-GB')).toBe('41.4 UK mpg')
	})

	/** Intl writes plain "mpg" in en-US and "mpg US" where the imperial gallon is the norm. */
	it('tells a US mpg from an imperial one where the reader might take it for one', () => {
		expect(formatConsumption({ value: 30, per: 'mi', unit: 'mpg_us' }, 'petrol', { volume_unit: 'us_gal' }, 'en-GB')).toBe('30.0 mpg US')
	})

	it('says kWh per 100 of the counter, or the volume per hour, where no consumption unit applies', () => {
		expect(formatConsumption({ value: 18, per: 'km', unit: null }, 'electric', { volume_unit: 'l' }, 'en-GB')).toBe('18.0 kWh/100 km')
		expect(formatConsumption({ value: 25, per: 'mi', unit: null }, 'electric', { volume_unit: 'us_gal' }, 'en-US')).toBe('25.0 kWh/100 mi')
		expect(formatConsumption({ value: 4.5, per: 'h', unit: null }, 'diesel', { volume_unit: 'l' }, 'en-GB')).toBe('4.5 l/h')
		expect(formatConsumption({ value: 1.2, per: 'h', unit: null }, 'diesel', { volume_unit: 'us_gal' }, 'en-US')).toBe('1.2 gal/h')
	})
})

describe('consumption unit words', () => {
	it('names each consumption unit in words, as a choice between them', () => {
		expect(['l_100km', 'km_l', 'mpg_us', 'mpg_uk'].map(consumptionUnitName))
			.toEqual(['Litres per 100 km', 'Kilometres per litre', 'Miles per US gallon', 'Miles per UK gallon'])
	})
})

describe('formatWallSide', () => {
	it('marks the figure approximate and says the losses are in it', () => {
		const { figure, note } = formatWallSide({ value: 19.04, per: 'km' }, 'de-DE')

		expect(figure).toBe('≈ 19,0 kWh/100 km')
		expect(note).toMatch(/charging losses/)
	})
})

describe('formatCounter', () => {
	it('writes a count in the unit it was read in', () => {
		expect(formatCounter(148320, 'km', 'de-DE')).toBe('148.320 km')
		expect(formatCounter(92013, 'mi', 'en-US')).toBe('92,013 mi')
		expect(formatCounter(1200, 'h', 'de-DE')).toBe('1.200 h')
	})
})

describe('hundredOf', () => {
	/** Polish writes "1 mila" but "100 mil": the word after a hundred is the plural. */
	it('writes the hundred a rate is per as the language counts it', () => {
		expect(hundredOf('km', 'de-DE')).toBe('100 km')
		expect(hundredOf('mi', 'en-US')).toBe('100 mi')
		expect(hundredOf('mi', 'pl-PL')).toBe('100 mil')
	})
})

describe('counterUnitSymbol', () => {
	it('names a counter unit as a label shows it', () => {
		expect(counterUnitSymbol('km', 'en-US')).toBe('km')
		expect(counterUnitSymbol('mi', 'de-DE')).toBe('mi')
		expect(counterUnitSymbol('h', 'de-DE')).toBe('h')
	})
})

describe('formatOdometer', () => {
	it('takes its unit from the vehicle', () => {
		expect(formatOdometer({ odo_value: 148320, odo_unit: 'km' }, 'de-DE')).toBe('148.320 km')
		expect(formatOdometer({ odo_value: 92013, odo_unit: 'mi' }, 'en-US')).toBe('92,013 mi')
		expect(formatOdometer({ odo_value: 1200, odo_unit: 'h' }, 'de-DE')).toBe('1.200 h')
	})

	/** A vehicle never read has no odometer, which is a different fact from zero. */
	it('says nothing about a vehicle that has never been read', () => {
		expect(formatOdometer({ odo_value: null, odo_unit: 'km' }, 'de-DE')).toBe('')
	})
})
