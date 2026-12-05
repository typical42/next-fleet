/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { phpClass, regionTable } from '../../tools/cldr-units.mjs'

// The shape of CLDR's common/supplemental/units.xml, cut to the three preferences the table reads
// and one it does not.
const XML = `<?xml version="1.0" encoding="UTF-8" ?>
<supplementalData>
	<unitPreferenceData>
		<unitPreferences category="length" usage="person">
			<unitPreference regions="001">centimeter</unitPreference>
			<unitPreference regions="US">inch</unitPreference>
		</unitPreferences>
		<unitPreferences category="length" usage="road">
			<unitPreference regions="001" geq="0.9">kilometer</unitPreference>
			<unitPreference regions="001" geq="300.0" skeleton="precision-increment/50">meter</unitPreference>
			<unitPreference regions="US GB" geq="0.5">mile</unitPreference>
			<unitPreference regions="US">foot</unitPreference>
			<unitPreference regions="SE">mile-scandinavian</unitPreference>
			<unitPreference regions="SE">kilometer</unitPreference>
		</unitPreferences>
		<unitPreferences category="volume" usage="vehicle">
			<unitPreference regions="001">liter</unitPreference>
			<unitPreference regions="US">gallon</unitPreference>
		</unitPreferences>
		<unitPreferences usage="vehicle-fuel" category="consumption">
			<unitPreference regions="001">liter-per-100-kilometer</unitPreference>
			<unitPreference regions="JP BR">liter-per-kilometer</unitPreference>
			<unitPreference regions="CA GB">mile-per-gallon-imperial</unitPreference>
			<unitPreference regions="US">mile-per-gallon</unitPreference>
		</unitPreferences>
	</unitPreferenceData>
</supplementalData>
`

describe('regionTable', () => {
	const { world, regions } = regionTable(XML)

	it('reads the world from 001', () => {
		expect(world).toEqual({ odo_unit: 'km', volume_unit: 'l', consumption_unit: 'l_100km' })
	})

	it('fills what a region does not name from the world', () => {
		expect(regions.US).toEqual({ odo_unit: 'mi', volume_unit: 'us_gal', consumption_unit: 'mpg_us' })
		expect(regions.GB).toEqual({ odo_unit: 'mi', volume_unit: 'l', consumption_unit: 'mpg_uk' })
		expect(regions.CA).toEqual({ odo_unit: 'km', volume_unit: 'l', consumption_unit: 'mpg_uk' })
	})

	it('reads liter-per-kilometer as kilometres per litre', () => {
		expect(regions.JP.consumption_unit).toBe('km_l')
	})

	it('takes the next unit a region names where the first is none of ours, and leaves out a region like the world', () => {
		expect(regions.SE).toBeUndefined()
	})

	it('sorts the regions, so a new CLDR release gives a readable diff', () => {
		expect(Object.keys(regions)).toEqual(['BR', 'CA', 'GB', 'JP', 'US'])
	})

	it('refuses a file without one of the three preferences', () => {
		expect(() => regionTable(XML.replace('usage="road"', 'usage="vehicle"'))).toThrow('length/road')
	})

	it('refuses a region that is no region code, which the PHP would take as code', () => {
		expect(() => regionTable(XML.replace('regions="US GB"', "regions=\"US X'.exec('id').'\""))).toThrow('region')
	})
})

describe('phpClass', () => {
	it('names the CLDR release and writes a row per region', () => {
		const php = phpClass(regionTable(XML), '46')

		expect(php).toContain("public const CLDR = '46';")
		expect(php).toContain("public const WORLD = ['odo_unit' => 'km', 'volume_unit' => 'l', 'consumption_unit' => 'l_100km'];")
		expect(php).toContain("\t\t'US' => ['odo_unit' => 'mi', 'volume_unit' => 'us_gal', 'consumption_unit' => 'mpg_us'],\n")
	})

	it('refuses a release that is no number', () => {
		expect(() => phpClass(regionTable(XML), "46';")).toThrow('release')
	})
})
