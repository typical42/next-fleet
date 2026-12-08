/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { afterAll, beforeAll } from 'vitest'

/**
 * Runs the specs of the calling `describe` with the browser's clock in one zone, so a spec about
 * offsets means the same on every machine. Node reads `TZ` again whenever it is set.
 *
 * @param {string} zone - an IANA zone, `Europe/Berlin`
 */
export function inZone(zone) {
	const was = process.env.TZ
	beforeAll(() => {
		process.env.TZ = zone
	})
	afterAll(() => {
		// Set to undefined, it would hold the string "undefined", which Node reads as UTC.
		if (was === undefined) {
			delete process.env.TZ
		} else {
			process.env.TZ = was
		}
	})
}
