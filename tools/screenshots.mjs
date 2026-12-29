/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Store screenshots, and the ones the user docs show, taken from a seeded dev container.
 *
 * The app store fetches the images by URL rather than reading the repository, so these are
 * committed and served from `main`; `appinfo/info.xml` names them. Re-run whenever a screen
 * changes, or the store shows the old one forever.
 *
 * The fleet is what `occ nextfleet:seed` writes, so the pictures show the awkward rows the
 * demo fleet exists for rather than a tidy invention.
 *
 * The two `--grant-to` accounts make the Volvo a pool car with every booking rule set; its edit
 * sheet and its bookings are the shots that need other people. Their display names are what the
 * pictures show, so give them real ones:
 *
 *   docker compose -f .docker/compose.yml exec -u www-data -e OC_PASS=… app php occ user:add --password-from-env --display-name "Anna Berger" anna
 *   docker compose -f .docker/compose.yml exec -u www-data -e OC_PASS=… app php occ user:add --password-from-env --display-name "Ben Krause" ben
 *   docker compose -f .docker/compose.yml exec -u www-data app php occ nextfleet:seed admin --grant-to anna --grant-to ben
 *   npm run screenshots:docker
 */

/* eslint-disable no-console -- naming each file it wrote is this script's only output. */

import { mkdir } from 'node:fs/promises'

import { chromium } from '@playwright/test'

import { appPage, login, logout, settingsPage } from '../tests/e2e/app.js'

const baseURL = process.env.NEXTFLEET_URL_NC35 ?? 'http://localhost:8080'
const out = 'design/screenshots'

// The store's listing is narrow and a wide shot reads as whitespace; at this width the navigation
// and the content column both still carry weight.
const viewport = { width: 1280, height: 800 }
const thumbnail = { width: 460, height: 288 }

/**
 * @param {import('@playwright/test').Page} page - a signed-in page
 * @param {string} name - file stem under design/screenshots
 * @param {import('@playwright/test').Locator} [clip] - element to frame, else the viewport
 */
async function shoot(page, name, clip) {
	await page.screenshot({ path: `${out}/${name}.png`, ...(clip ? { clip: await clip.boundingBox() ?? undefined } : {}) })
	console.log(`${out}/${name}.png`)
}

const browser = await chromium.launch()
const page = await browser.newPage({ baseURL, viewport })

// Nextcloud's font stack starts at system-ui, which this image resolves to a CJK font whose € is
// a full digit wide - every amount would read "€ 19.89". Liberation Sans is Arial's metrics, what
// a desktop without Segoe UI or SF would show. Set on every element because the theme declares
// the variable on body, not only on the root.
await page.addInitScript(() => document.addEventListener('DOMContentLoaded', () => {
	const style = document.createElement('style')
	style.textContent = "* { --font-face: 'Liberation Sans', Arial, sans-serif !important; }"
	document.head.append(style)
}))

await mkdir(out, { recursive: true })
await login(page, 'admin', 'admin')
await page.goto(appPage)

// The overview. The logbook question each German vehicle asks would push the fleet out of frame;
// CSS hides it, since answering it would change admin's preferences for good.
await page.getByRole('main').getByRole('listitem').first().waitFor()
await page.addStyleTag({ content: '#nextfleet .hint > :has(.hint__ask) { display: none; }' })
await shoot(page, 'overview')

// A vehicle screen, with a timeline long enough to show derived and flagged readings apart.
await page.locator('.app-navigation').getByText('NF-DE 100').click()
await page.getByRole('heading', { name: 'NF-DE 100' }).waitFor()
await shoot(page, 'vehicle')

// The entry sheet. The dialog has a box before NcDialog has faded it in from opacity 0, so wait on
// a control inside it and then on the animation.
await page.getByRole('button', { name: 'New entry' }).click()
const sheet = page.getByRole('dialog', { name: 'New entry' })
await sheet.getByRole('button', { name: 'Save' }).waitFor()
await page.waitForFunction(() => [...document.querySelectorAll('[role="dialog"]')]
	.every((d) => getComputedStyle(d).opacity === '1'))
await shoot(page, 'entry-sheet')
await page.keyboard.press('Escape')
await sheet.waitFor({ state: 'hidden' })

// The Passat's Costs, for docs/user/: the default cost centre and the budget the pool seed gives
// it. The budget list fills in after the sheet is up.
await page.getByRole('button', { name: 'Edit vehicle' }).click()
const costs = page.getByRole('dialog', { name: 'Edit vehicle' })
await costs.locator('.budgets').getByRole('button', { name: 'Change' }).waitFor({ timeout: 10000 })
await page.waitForFunction(() => [...document.querySelectorAll('[role="dialog"]')]
	.every((d) => getComputedStyle(d).opacity === '1'))
await costs.getByRole('heading', { name: 'Costs' }).evaluate((one) => one.scrollIntoView({ block: 'start' }))
await shoot(page, 'vehicle-costs', costs)
await page.keyboard.press('Escape')
await costs.waitFor({ state: 'hidden' })

// The truck the seed leaves in the workshop, for docs/user/: the sheet that says so.
await page.locator('.app-navigation').getByText('NF-LK 700').click()
await page.getByRole('button', { name: 'Change status' }).click()
const status = page.getByRole('dialog', { name: 'Change status' })
await status.getByLabel('Expected back on').waitFor({ timeout: 10000 })
await page.waitForFunction(() => [...document.querySelectorAll('[role="dialog"]')]
	.every((d) => getComputedStyle(d).opacity === '1'))
await shoot(page, 'vehicle-status', status)
await page.keyboard.press('Escape')
await status.waitFor({ state: 'hidden' })

// The pool car, for docs/user/ rather than the store: its bookings, then its edit sheet. Waiting on
// the booking made for a driver fails a seed without `--grant-to`, and waiting on Ben's notice row
// one without the second, instead of shooting a car without them.
await page.locator('.app-navigation').getByText('NF-PH 200').click()
const bookings = page.locator('#nextfleet section.bookings')
await bookings.getByText('Not seen yet by').waitFor({ timeout: 10000 })
await shoot(page, 'pool-bookings', bookings)

// Scrolled to Access, then to Bookings, so each frame holds sections a shared vehicle adds. The
// access and notice lists fill in after the sheet is up.
await page.getByRole('button', { name: 'Edit vehicle' }).click()
const editing = page.getByRole('dialog', { name: 'Edit vehicle' })
await editing.getByRole('heading', { name: 'Bookings' }).waitFor({ timeout: 10000 })
await editing.getByRole('button', { name: 'Give access' }).waitFor()
await editing.getByRole('group', { name: 'Ben Krause' }).waitFor()
await page.waitForFunction(() => [...document.querySelectorAll('[role="dialog"]')]
	.every((d) => getComputedStyle(d).opacity === '1'))
await editing.getByRole('heading', { name: 'Access' }).evaluate((one) => one.scrollIntoView({ block: 'start' }))
await shoot(page, 'vehicle-sheet', editing)
await editing.getByRole('heading', { name: 'Bookings' }).evaluate((one) => one.scrollIntoView({ block: 'start' }))
await shoot(page, 'booking-rules', editing)
await page.keyboard.press('Escape')
await editing.waitFor({ state: 'hidden' })

// Statistics for the Passat over this year, which the seed fills to the current month. Over every
// vehicle the sections come by currency, and the seed's vehicle in Canadian dollars sorts before
// the euros, so the frame would open on two bars; one vehicle opens on a full chart, under the
// pickers. The table answers after the chart's frame is up, so wait on a cell. Beside the
// navigation the twelve months scroll inside their region and the picture ends mid-table, so the
// navigation closes for it.
const costsLabel = 'Costs in EUR, by month'
await page.locator('.app-navigation').getByRole('link', { name: 'Statistics' }).click()
const statistics = page.locator('#nextfleet').getByRole('main')
await statistics.getByRole('combobox', { name: 'Vehicle' }).click()
await page.getByRole('option').filter({ hasText: 'NF-DE 100' }).click()
await statistics.getByRole('combobox', { name: 'Range' }).click()
await page.getByRole('option').filter({ hasText: 'Calendar year' }).click()
// The fleet's answer has an EUR table too; only the Passat's year has a budget.
await statistics.locator('.statistics__budget').getByRole('meter').waitFor()
await page.getByRole('region', { name: costsLabel }).getByRole('cell').first().waitFor()
await page.getByRole('button', { name: 'Close navigation' }).click()
await page.waitForFunction((name) => {
	const table = document.querySelector(`[aria-label="${name}"]`)
	return table !== null && table.scrollWidth <= table.clientWidth
		&& document.getAnimations().every((one) => one.playState !== 'running')
}, costsLabel)
await shoot(page, 'statistics')
await page.getByRole('button', { name: 'Open navigation' }).click()

// The same, for docs/user/: the budget under the costs chart, and the entries by cost centre,
// which the pool seed points at Vertrieb. Each frame is measured once the navigation has slid in.
await page.waitForFunction(() => document.getAnimations().every((one) => one.playState !== 'running'))
const budget = statistics.locator('.statistics__budget')
await budget.getByRole('meter').waitFor()
await budget.evaluate((one) => one.scrollIntoView({ block: 'center' }))
await shoot(page, 'statistics-budget', budget)
const centres = statistics.locator('.statistics__centres')
await centres.getByRole('cell').first().waitFor()
await centres.evaluate((one) => one.scrollIntoView({ block: 'center' }))
await shoot(page, 'statistics-centres', centres)

// Reports on the Passat, where both a Fahrtenbuch and a mileage claim print.
await page.locator('.app-navigation').getByRole('link', { name: 'Reports' }).click()
const reports = page.locator('#nextfleet').getByRole('main')
await reports.getByRole('combobox', { name: 'Vehicle' }).click()
await page.getByRole('option').filter({ hasText: 'NF-DE 100' }).click()
await reports.getByRole('link', { name: 'Open mileage claim' }).waitFor()
await shoot(page, 'reports')

// One partner, for docs/user/: the second spelling the pool seed types, with its trips over all
// time and the merge that would make it one with the first.
await page.locator('.app-navigation').getByRole('link', { name: 'Partners', exact: true }).click()
const partners = page.locator('#nextfleet').getByRole('main')
await partners.getByRole('link', { name: 'Müller Maschinenbau', exact: true }).click()
await partners.getByRole('combobox', { name: 'Period' }).click()
await page.getByRole('option').filter({ hasText: 'All time' }).click()
await partners.getByRole('table').getByText('Pforzheim').first().waitFor()
await shoot(page, 'partner')

// The country and the units new vehicles take, for docs/user/: from the section's heading to the
// last unit, since what follows has no picture.
await page.goto(settingsPage)
const settings = page.locator('#nextfleet-settings')
const lastUnit = settings.getByRole('combobox', { name: 'Consumption unit' })
await lastUnit.waitFor()
const heading = settings.getByRole('heading', { name: 'NextFleet' })
// The clip is in viewport coordinates, and other apps' sections may come first.
await heading.evaluate((one) => one.scrollIntoView({ block: 'center' }))
const from = await heading.boundingBox()
const to = await lastUnit.boundingBox()
const across = await settings.boundingBox()
if (!from || !to || !across) {
	throw new Error('The NextFleet settings section is not on screen.')
}
await page.screenshot({
	path: `${out}/settings-units.png`,
	clip: { x: across.x, y: from.y - 8, width: across.width, height: to.y + to.height + 16 - from.y },
})
console.log(`${out}/settings-units.png`)

// The cost-centre list in the personal settings, for docs/user/.
// The section, not CostCentreList inside it, which has the same class.
const centreList = page.locator('#nextfleet-settings .centres').first()
await centreList.getByText('4712 Service').waitFor()
await centreList.evaluate((one) => one.scrollIntoView({ block: 'center' }))
await shoot(page, 'cost-centres', centreList)

// The overview again at listing size, not a scaled copy: beside the store's title a shrunk 1280px
// shot is unreadable. The missing-details hint would fill the frame; CSS hides it, since
// dismissing it would change admin's preferences, which the seed does not reset.
await page.setViewportSize(thumbnail)
await page.goto(appPage)
await page.getByRole('main').getByRole('listitem').first().waitFor()
await page.addStyleTag({ content: '#nextfleet .hint { display: none; }' })
await shoot(page, 'overview-thumb')

await logout(page)
await browser.close()
