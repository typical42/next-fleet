/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'
import LABELS from '../../tests/Fixture/vehicle-labels.json'
import { categoryWord, consumptionUnitWord, fieldWord, formatConsumption, formatCount, formatCounter, formatDecimal, formatDay, formatEnergyAmount, formatMoney, formatWallSide, fullMoment, gasUnitWord, moneyComplaint, gasWord, formatMonth, formatOdometer, formatSpan, formatWhen, hundredOf, isoInstant, monthKey, nameOf, parseDay, parseDecimal, parseMoney, parseWhole, secondLabelOf, shortDate, subtitleOf, unitWord, unitPriceWord, volumeUnitWord, volumeWord } from './format.js'

vi.mock('@nextcloud/l10n', () => ({
	getCanonicalLocale: () => 'en-GB',
	t: (/** @type {string} */ app, /** @type {string} */ text, /** @type {Record<string, string>} */ vars = {}) => text.replace(/\{(\w+)\}/g, (/** @type {string} */ whole, /** @type {string} */ key) => vars[key] ?? whole),
}))

describe('formatCount', () => {
	/**
	 * A separator is the locale's, not the language's (docs/ui.md#languages): a German-speaking
	 * user reading an English UI still counts in thousands with a dot.
	 */
	it('groups thousands the way the locale does', () => {
		expect(formatCount(148320, 'de-DE')).toBe('148.320')
		expect(formatCount(148320, 'en-GB')).toBe('148,320')
	})
})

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
		expect(['kg', 'm3', 'gge'].map((unit) => gasWord(unit, 'en-US'))).toEqual(['kg', 'm³', 'GGE'])
		expect(['kg', 'm3', 'gge'].map(gasUnitWord)).toEqual(['Kilograms', 'Cubic metres', 'Gasoline gallon equivalents'])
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
		expect([volumeWord('l', 'en-US'), volumeWord('us_gal', 'en-US'), volumeWord('us_gal', 'en-GB'), volumeWord('uk_gal', 'en-GB')])
			.toEqual(['l', 'gal', 'US gal', 'UK gal'])
	})

	it('names each volume unit in words, as a choice between them', () => {
		expect(['l', 'us_gal', 'uk_gal'].map(volumeUnitWord)).toEqual(['Litres', 'US gallons', 'UK gallons'])
	})

	it('asks the price per one of the volume unit, or per kWh', () => {
		expect([unitPriceWord('petrol', { volume_unit: 'l' }), unitPriceWord('petrol', { volume_unit: 'us_gal' }), unitPriceWord('diesel', { volume_unit: 'uk_gal' }), unitPriceWord('electric', { volume_unit: 'us_gal' })])
			.toEqual(['Price per litre', 'Price per US gallon', 'Price per UK gallon', 'Price per kWh'])
	})

	it('labels the tank in the volume unit of the vehicle', () => {
		expect(fieldWord('tank_ml', { volume_unit: 'us_gal' })).toBe('Tank size (US gal)')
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
		expect(['l_100km', 'km_l', 'mpg_us', 'mpg_uk'].map(consumptionUnitWord))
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

describe('formatMoney', () => {
	it('writes cents in the vehicle\'s currency, the way the locale does', () => {
		// Intl keeps the symbol on the amount's line with a no-break space.
		expect(formatMoney(8210, 'EUR', 'de-DE')).toBe('82,10 €')
		expect(formatMoney(8210, 'EUR', 'en-GB')).toBe('€82.10')
	})

	it('writes the bare amount when the vehicle has no currency', () => {
		expect(formatMoney(8210, null, 'de-DE')).toBe('82,10')
	})

	/** The currency is free text of three characters (lib/Service/VehicleService.php). */
	it('writes a code Intl does not know beside the amount rather than failing', () => {
		expect(formatMoney(8210, 'X!', 'en-GB')).toBe('82.10 X!')
	})

	it('writes as many decimals as the currency has', () => {
		expect(formatMoney(500000, 'JPY', 'en-US')).toBe('¥5,000')
		expect(formatMoney(123, 'KWD', 'en-US')).toBe('KWD 1.230')
	})

	/** The column keeps hundredths whatever the currency; a yen with cents rounds on screen only. */
	it('rounds a stored fraction of a yen on screen only', () => {
		expect(formatMoney(500050, 'JPY', 'en-US')).toBe('¥5,001')
	})
})

describe('parseMoney', () => {
	it('reads an amount in a currency with cents as hundredths', () => {
		expect(parseMoney('1.234,56', 'EUR')).toBe(123456)
		expect(parseMoney('82.1', 'EUR')).toBe(8210)
		expect(parseMoney('82.1', null)).toBe(8210)
	})

	it('reads whole yen and refuses a decimal', () => {
		expect(parseMoney('5000', 'JPY')).toBe(500000)
		expect(parseMoney('5.000', 'JPY')).toBe(500000)
		expect(parseMoney('5000,5', 'JPY')).toBeNull()
	})

	/** Thousandths of a dinar are read, then kept as hundredths: the third decimal rounds half up. */
	it('reads three decimals of a dinar and keeps two', () => {
		expect(parseMoney('1.234', 'KWD')).toBe(123)
		expect(parseMoney('1.235', 'KWD')).toBe(124)
		expect(parseMoney('1,5', 'KWD')).toBe(150)
		expect(parseMoney('1.2345', 'KWD')).toBeNull()
	})

	it('reads whole yen grouped as English writes them', () => {
		expect(parseMoney('5,000', 'JPY')).toBe(500000)
		expect(parseMoney('5,000,000', 'JPY')).toBe(500000000)
		expect(parseMoney('5,00', 'JPY')).toBeNull()
	})

	/** A yen with cents came from a file or from before; a field still saying it saves it as it is. */
	it('keeps a stored fraction of a yen the field still shows', () => {
		expect(parseMoney('5000.5', 'JPY', 500050)).toBe(500050)
		expect(parseMoney('5000,5', 'JPY', 500050)).toBe(500050)
		expect(parseMoney('5000.6', 'JPY', 500050)).toBeNull()
	})

	it('reads a code as the server keeps it, in capitals and without spaces', () => {
		expect(parseMoney('5000', ' jpy ')).toBe(500000)
		expect(parseMoney('5000,5', ' jpy ')).toBeNull()
	})

	it('reads back what a money field shows, in every currency and locale', () => {
		for (const locale of ['en-US', 'de-DE', 'ja-JP']) {
			for (const cents of [0, 5, 8210, 123456, 99999999]) {
				expect(parseMoney(formatDecimal(cents, 2, locale), 'EUR')).toBe(cents)
				expect(parseMoney(formatDecimal(cents, 2, locale), 'KWD')).toBe(cents)
				expect(parseMoney(formatDecimal(cents * 100, 2, locale), 'JPY')).toBe(cents * 100)
			}
		}
	})
})

describe('moneyComplaint', () => {
	it('says that a currency without cents takes a whole amount', () => {
		expect(moneyComplaint('5000,5', 'JPY', 'That is not a price.')).toBe('Type a whole amount: JPY has no decimals.')
		expect(moneyComplaint('a lot', 'JPY', 'That is not a price.')).toBe('That is not a price.')
		expect(moneyComplaint('5000,5', 'EUR', 'That is not a price.')).toBe('That is not a price.')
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

describe('unitWord', () => {
	it('names a counter unit as a label shows it', () => {
		expect(unitWord('km', 'en-US')).toBe('km')
		expect(unitWord('mi', 'de-DE')).toBe('mi')
		expect(unitWord('h', 'de-DE')).toBe('h')
	})
})

/**
 * A counter typed is the counter parsed, and an amount formatted and parsed again is the amount,
 * in each locale: neither passes through a factor
 * (docs/adr/0014-a-measured-value-keeps-its-unit.md). The server's side is
 * tests/Integration/ValueAsWrittenTest.php.
 */
describe('a value written is the value read', () => {
	let seed = 14
	const next = () => {
		seed = (seed * 48271) % 2147483647
		return seed / 2147483647
	}

	it.each(['en-US', 'de-DE', 'ja-JP'])('in %s', (locale) => {
		for (let i = 0; i < 500; i++) {
			const counter = Math.floor(next() * 10_000_000)
			expect(parseWhole(String(counter))).toBe(counter)
			const thousandths = Math.floor(next() * 10_000_000)
			expect(parseDecimal(formatDecimal(thousandths, 3, locale), 3)).toBe(thousandths)
		}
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

// The cases VehicleWordsTest and VehicleSearchProviderTest read too: a notice, a search result
// and the screen call a vehicle alike.
describe('nameOf', () => {
	it.each(LABELS)('names $case', ({ vehicle, name }) => {
		expect(nameOf(vehicle)).toBe(name)
	})
})

describe('secondLabelOf', () => {
	it.each(LABELS)('says $case', ({ vehicle, second_label: second }) => {
		expect(secondLabelOf(vehicle)).toBe(second)
	})
})

describe('subtitleOf', () => {
	/** The second line says what the first one could not; repeating the name teaches nothing. */
	it('says the make under the plate, and nothing under the make', () => {
		expect(subtitleOf({ plate: 'M-AB 1234', manufacturer: 'VW', model: 'Passat', lifecycle: 'active' }))
			.toBe('VW Passat')
		expect(subtitleOf({ manufacturer: 'VW', model: 'Passat', lifecycle: 'active' })).toBe('')
	})

	it('says the make under a display name that stands in for the plate', () => {
		expect(subtitleOf({ display_name: 'Blue van', manufacturer: 'VW', model: 'Passat', lifecycle: 'active' }))
			.toBe('VW Passat')
	})

	it('says the display name under the plate', () => {
		expect(subtitleOf({ plate: 'M-AB 1234', display_name: 'Blue van', manufacturer: 'VW', lifecycle: 'laid_up' }))
			.toBe('Blue van · Laid up')
	})

	it('spells out a lifecycle that is not the ordinary one', () => {
		expect(subtitleOf({ plate: 'M-EV 7', lifecycle: 'laid_up' })).toBe('Laid up')
		expect(subtitleOf({ plate: 'M-EV 7', manufacturer: 'Kia', lifecycle: 'laid_up' }))
			.toBe('Kia · Laid up')
	})
})

describe('parseWhole', () => {
	/** Reading German `148.320` with a decimal point would silently cache 148 as the odometer. */
	it('reads a grouped number back the way any locale writes it', () => {
		expect(parseWhole('148.320')).toBe(148320)
		expect(parseWhole('148,320')).toBe(148320)
		expect(parseWhole('148 320')).toBe(148320)
		expect(parseWhole('148320')).toBe(148320)
	})

	it('says nothing about a field that is not a whole number', () => {
		expect(parseWhole('7,2')).toBeNull()
		expect(parseWhole('full')).toBeNull()
		expect(parseWhole('-5')).toBeNull()
		expect(parseWhole('')).toBeNull()
	})
})

describe('formatDecimal', () => {
	/** Reads back via parseDecimal(): 1 900 basis points is 19 %, 1 799 tenths of a cent 1.799. */
	it('writes a scaled integer as the field would hold it', () => {
		expect(formatDecimal(1900, 2, 'de-DE')).toBe('19')
		expect(formatDecimal(1650, 2, 'de-DE')).toBe('16,5')
		expect(formatDecimal(1799, 3, 'de-DE')).toBe('1,799')
		expect(formatDecimal(123456, 3, 'en-GB')).toBe('123.456')
		expect(parseDecimal(formatDecimal(1799, 3, 'de-DE'), 3)).toBe(1799)
		// A locale with digits of its own still writes what parseDecimal() reads back.
		expect(parseDecimal(formatDecimal(1650, 2, 'fa'), 2)).toBe(1650)
	})
})

describe('parseDecimal', () => {
	/** 48,2 litres is 48 200 ml, 85,10 euros 8 510 cents, 1,799 a litre 1 799 tenths of a cent. */
	it('reads either decimal mark into the integer the column holds', () => {
		expect(parseDecimal('48,2', 3)).toBe(48200)
		expect(parseDecimal('48.2', 3)).toBe(48200)
		expect(parseDecimal('85,10', 2)).toBe(8510)
		expect(parseDecimal('1,799', 3)).toBe(1799)
		expect(parseDecimal('19', 2)).toBe(1900)
		expect(parseDecimal(' 7 ', 2)).toBe(700)
		expect(parseDecimal(',5', 3)).toBe(500)
	})

	/** In a field that keeps three decimals, `25.000` is twenty-five litres. */
	it('reads a point that groups thousands where nothing else can be meant', () => {
		expect(parseDecimal('1.234,56', 2)).toBe(123456)
		expect(parseDecimal('1.234,5', 3)).toBe(1234500)
		expect(parseDecimal('25.000', 2)).toBe(2500000)
		expect(parseDecimal('1.234.567', 2)).toBe(123456700)
		expect(parseDecimal('1.234.567,8', 3)).toBe(1234567800)
		expect(parseDecimal('25.000', 3)).toBe(25000)
	})

	it('says nothing about a field it cannot read without guessing', () => {
		expect(parseDecimal('1,2345', 3)).toBeNull()
		expect(parseDecimal('1,234.56', 2)).toBeNull()
		expect(parseDecimal('1.23,4', 2)).toBeNull()
		expect(parseDecimal('12.34.5', 2)).toBeNull()
		expect(parseDecimal('1.234,567', 2)).toBeNull()
		expect(parseDecimal('1234.567,8', 3)).toBeNull()
		// No thousand starts with a nought, so this is a price per litre typed into a field of cents.
		expect(parseDecimal('0.123', 2)).toBeNull()
		expect(parseDecimal('-5', 2)).toBeNull()
		expect(parseDecimal('full', 2)).toBeNull()
		expect(parseDecimal('', 2)).toBeNull()
	})
})

describe('a calendar day', () => {
	it('survives the trip through the picker', () => {
		expect(formatDay(parseDay('2019-03-07'))).toBe('2019-03-07')
		expect(formatDay(parseDay('2024-01-01'))).toBe('2024-01-01')
		expect(parseDay('2019-03-07')?.getDate()).toBe(7)
	})

	it('is nothing when there is no day', () => {
		expect(parseDay(null)).toBeNull()
		expect(parseDay('')).toBeNull()
		expect(formatDay(null)).toBe('')
	})
})

/** Half past midnight in Berlin on the 3rd, half past eleven on the 2nd in UTC. */
const BERLIN_NIGHT = { at: 1788391800, off: 120 }

/** An hour into September in Berlin, still August in UTC: the same question at a month boundary. */
const BERLIN_FIRST = { at: 1788217200, off: 120 }

describe('an instant on screen', () => {
	/** The day the driver was living in, with the separators the reader's locale writes. */
	it('is the day the offset it was entered at puts it on', () => {
		expect(shortDate(BERLIN_NIGHT.at, BERLIN_NIGHT.off, 'de-DE')).toBe('03.09.')
		expect(shortDate(BERLIN_NIGHT.at, BERLIN_NIGHT.off, 'en-GB')).toBe('03/09')
	})

	it('is named whole when nothing around it gives the month and year', () => {
		expect(fullMoment(BERLIN_NIGHT.at, BERLIN_NIGHT.off, 'de-DE')).toBe('03.09.2026, 01:30')
		expect(fullMoment(BERLIN_NIGHT.at, BERLIN_NIGHT.off, 'en-GB')).toBe('3 Sept 2026, 01:30')
	})

	/** The reason the offset is stored (docs/adr/0007-time-is-an-instant-plus-an-offset.md). */
	it('is a different day without its offset', () => {
		expect(shortDate(BERLIN_NIGHT.at, 0, 'de-DE')).toBe('02.09.')
	})

	it('states the same moment to a machine as to a reader', () => {
		expect(isoInstant(BERLIN_NIGHT.at, BERLIN_NIGHT.off)).toBe('2026-09-03T01:30:00+02:00')
		expect(isoInstant(BERLIN_NIGHT.at, 0)).toBe('2026-09-02T23:30:00+00:00')
		// Newfoundland is half an hour off the hour, and west of Greenwich.
		expect(isoInstant(BERLIN_NIGHT.at, -150)).toBe('2026-09-02T21:00:00-02:30')
	})

	/** The sticky header's word, and the key that groups the rows under it (docs/ui.md). */
	it('names its month and groups by it', () => {
		expect(formatMonth(BERLIN_FIRST.at, BERLIN_FIRST.off, 'de-DE')).toBe('September 2026')
		expect(monthKey(BERLIN_FIRST.at, BERLIN_FIRST.off)).toBe('2026-09')
		expect(monthKey(BERLIN_FIRST.at, 0)).toBe('2026-08')
	})
})

describe('formatSpan', () => {
	it('names a span within one day once, with both clock times', () => {
		expect(formatSpan(1790942400, 120, 1790956800, 120, 'en-GB')).toBe('Fri 02/10, 14:00–18:00')
		expect(formatSpan(1790942400, 120, 1790956800, 120, 'de-DE')).toBe('Fr., 02.10., 14:00–18:00 Uhr')
	})

	/** Each end is the wall clock of its own offset: a night that leaves summer time still ends at 10:00. */
	it('reads each end at its own offset', () => {
		expect(formatSpan(1792879200, 120, 1792918800, 60, 'en-GB')).toBe('Sun 25/10, 00:00–10:00')
	})

	// Intl sets the dash between thin spaces here.
	it('names both days when it runs over midnight', () => {
		expect(formatSpan(1790942400, 120, 1790942400 + 2 * 86400, 120, 'en-GB')).toBe('Fri 02/10, 14:00 – Sun 04/10, 14:00')
	})
})

describe('formatWhen', () => {
	it('names the weekday, the day and the clock time at the moment\'s own offset', () => {
		expect(formatWhen(1790956800, 120, 'en-GB')).toBe('Fri 02/10, 18:00')
		expect(formatWhen(1790956800, 120, 'de-DE')).toBe('Fr., 02.10., 18:00')
	})
})

describe('categoryWord', () => {
	it('has a word for every category a trip is entered under', () => {
		expect(categoryWord('business')).toBe('Business')
		expect(categoryWord('private')).toBe('Private')
		expect(categoryWord('commute')).toBe('Commute')
	})

	/** Untranslated beats missing: the row still says what the journey was driven for. */
	it('falls back to the code it was given', () => {
		expect(categoryWord('something-else')).toBe('something-else')
	})
})
