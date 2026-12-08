/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'
import LABELS from '../../tests/Fixture/vehicle-labels.json'
import { categoryWord, fieldWord, nameOf, secondLabelOf, subtitleOf } from './words.js'

vi.mock('@nextcloud/l10n', () => ({
	getCanonicalLocale: () => 'en-GB',
	t: (/** @type {string} */ app, /** @type {string} */ text, /** @type {Record<string, string>} */ vars = {}) => text.replace(/\{(\w+)\}/g, (/** @type {string} */ whole, /** @type {string} */ key) => vars[key] ?? whole),
}))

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

describe('fieldWord', () => {
	it('labels the tank in the volume unit of the vehicle', () => {
		expect(fieldWord('tank_ml', { volume_unit: 'us_gal' })).toBe('Tank size (US gal)')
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
