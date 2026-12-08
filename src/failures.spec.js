/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// @vitest-environment node
// It reads files, which node:fs cannot do from happy-dom's http `import.meta.url`.

import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

const SRC = fileURLToPath(new URL('.', import.meta.url))

describe('a failure on screen', () => {
	/**
	 * The server's messages are English, for a log. A screen puts a failure into words through
	 * src/utils/failures.js, which knows every class src/services/api.js throws. It may read the
	 * message only as the key of words of its own (`REFUSALS[error.message]`, refusalWords()), or to
	 * split the column a `unit_in_use` names first (VehicleSheet.vue).
	 */
	it('never shows the server\'s message bare', () => {
		const shown = readdirSync(SRC, { recursive: true, encoding: 'utf8' })
			.filter((path) => /\.(vue|js)$/.test(path) && !path.endsWith('.spec.js') && !path.startsWith('services/') && path !== 'utils/failures.js')
			.flatMap((path) => readFileSync(join(SRC, path), 'utf8').split('\n')
				.map((line, index) => ({ line, at: `${path}:${index + 1}` }))
				.filter(({ line }) => /\.message\b/.test(line.replace(/(REFUSALS\[|refusalWords\()\w+\.message\b|\w+\.message\.split\(/g, ''))))
			.map(({ line, at }) => `${at}: ${line.trim()}`)
		expect(shown).toEqual([])
	})
})
