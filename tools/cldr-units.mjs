/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Writes lib/Service/Units/RegionUnits.php, the units a new vehicle takes in each region, from CLDR's
 * unit preferences (docs/adr/0014-a-measured-value-keeps-its-unit.md). Run by hand on a units.xml
 * of a CLDR release, never in CI: a new release may change a default, and that change is a diff
 * to review.
 *
 *   node tools/cldr-units.mjs <cldr>/common/supplemental/units.xml <cldr version>
 */

import { readFileSync, writeFileSync } from 'node:fs'
import { fileURLToPath, pathToFileURL } from 'node:url'

/**
 * For each field of a vehicle, the CLDR preference it is read from and the CLDR units it can take.
 * A region whose list names none of them takes the next one it names, then the world's: Sweden's
 * Scandinavian mile is no counter unit, so Sweden counts kilometres.
 *
 * @type {Record<string, [string, string, Record<string, string>]>}
 */
const FIELDS = {
	odo_unit: ['length', 'road', { kilometer: 'km', mile: 'mi' }],
	volume_unit: ['volume', 'vehicle', { liter: 'l', gallon: 'us_gal', 'gallon-imperial': 'uk_gal' }],
	consumption_unit: ['consumption', 'vehicle-fuel', {
		'liter-per-100-kilometer': 'l_100km',
		// CLDR files kilometres per litre under its base unit, the inverse.
		'liter-per-kilometer': 'km_l',
		'mile-per-gallon': 'mpg_us',
		'mile-per-gallon-imperial': 'mpg_uk',
	}],
}

/** CLDR's code for the world: what every region it does not name takes. */
const WORLD = '001'

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
	try {
		const [file, version] = process.argv.slice(2)
		if (!file || !/^\d+(\.\d+)*$/.test(version ?? '')) {
			throw new Error('usage: node tools/cldr-units.mjs <units.xml> <cldr version>')
		}
		const target = fileURLToPath(new URL('../lib/Service/Units/RegionUnits.php', import.meta.url))
		writeFileSync(target, phpClass(regionTable(readFileSync(file, 'utf8')), version))
	} catch (error) {
		process.stderr.write(`cldr-units: ${error instanceof Error ? error.message : error}\n`)
		process.exitCode = 1
	}
}

/**
 * @param {string} xml a CLDR units.xml
 * @return {{world: Record<string, string>, regions: Record<string, Record<string, string>>}} the
 *   world's units, and each region whose units differ from them, sorted by region
 */
export function regionTable(xml) {
	/** @type {Record<string, string>} */
	const world = {}
	/** @type {Record<string, Record<string, string>>} */
	const named = {}
	for (const [field, [category, usage, units]] of Object.entries(FIELDS)) {
		const lists = preferences(xml, category, usage)
		const first = (/** @type {string[]} */ list) => list.map((unit) => units[unit]).find((unit) => unit !== undefined)
		const own = first(lists[WORLD] ?? [])
		if (own === undefined) {
			throw new Error(`units.xml names no unit of ${category}/${usage} for the world`)
		}
		world[field] = own
		for (const [region, list] of Object.entries(lists)) {
			const unit = first(list)
			if (region !== WORLD && unit !== undefined) {
				(named[region] ??= {})[field] = unit
			}
		}
	}

	/** @type {Record<string, Record<string, string>>} */
	const regions = {}
	for (const region of Object.keys(named).sort()) {
		const units = Object.fromEntries(Object.keys(FIELDS).map((field) => [field, named[region][field] ?? world[field]]))
		if (Object.keys(FIELDS).some((field) => units[field] !== world[field])) {
			regions[region] = units
		}
	}

	return { world, regions }
}

/**
 * Each region's units in CLDR's order of preference, the largest first.
 *
 * @param {string} xml a CLDR units.xml
 * @param {string} category such as length
 * @param {string} usage such as road
 * @return {Record<string, string[]>}
 */
function preferences(xml, category, usage) {
	const block = [...xml.matchAll(/<unitPreferences\s([^>]*)>([\s\S]*?)<\/unitPreferences>/g)]
		.find(([, attributes]) => attribute(attributes, 'category') === category && attribute(attributes, 'usage') === usage)
	if (!block) {
		throw new Error(`units.xml has no unitPreferences for ${category}/${usage}`)
	}

	/** @type {Record<string, string[]>} */
	const lists = {}
	for (const [, attributes, unit] of block[2].matchAll(/<unitPreference\s([^>]*)>\s*([^<\s]+)\s*<\/unitPreference>/g)) {
		for (const region of (attribute(attributes, 'regions') ?? '').split(/\s+/).filter(Boolean)) {
			// Each lands in the PHP between quotes, so nothing but a code may.
			if (!/^([A-Z]{2}|\d{3})$/.test(region)) {
				throw new Error(`units.xml names ${JSON.stringify(region)}, which is no region code`)
			}
			(lists[region] ??= []).push(unit)
		}
	}

	return lists
}

/**
 * @param {string} attributes the inside of a tag, after its name
 * @param {string} name the attribute
 * @return {string|undefined}
 */
function attribute(attributes, name) {
	return attributes.match(new RegExp(`(?:^|\\s)${name}="([^"]*)"`))?.[1]
}

/**
 * @param {{world: Record<string, string>, regions: Record<string, Record<string, string>>}} table what regionTable() gives
 * @param {string} version the CLDR release the table is from
 * @return {string} the PHP class
 */
export function phpClass(table, version) {
	if (!/^\d+(\.\d+)*$/.test(version)) {
		throw new Error(`${JSON.stringify(version)} is no CLDR release number`)
	}
	const units = (/** @type {Record<string, string>} */ row) => `[${Object.entries(row).map(([field, unit]) => `'${field}' => '${unit}'`).join(', ')}]`
	const regions = Object.entries(table.regions).map(([region, row]) => `\t\t'${region}' => ${units(row)},\n`).join('')

	return `<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\\NextFleet\\Service\\Units;

/**
 * The units a new vehicle takes in each region, from the unit preferences of CLDR ${version}
 * (common/supplemental/units.xml). Written by tools/cldr-units.mjs; do not edit, run it again.
 *
 * @psalm-type RegionUnitsRow = array{odo_unit: string, volume_unit: string, consumption_unit: string}
 */
final class RegionUnits {
	/** The CLDR release the table is from. */
	public const CLDR = '${version}';

	/**
	 * The world's units: what a region takes that the table does not list.
	 *
	 * @var RegionUnitsRow
	 */
	public const WORLD = ${units(table.world)};

	/**
	 * Each region whose units differ from the world's, by its ISO 3166 code.
	 *
	 * @var array<string, RegionUnitsRow>
	 */
	public const REGIONS = [
${regions}\t];

	/**
	 * @param string|null $region an ISO 3166 code, or null for a locale without one
	 * @return RegionUnitsRow
	 */
	public static function of(?string $region): array {
		return self::REGIONS[$region ?? ''] ?? self::WORLD;
	}
}
`
}
