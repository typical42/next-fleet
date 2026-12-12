/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from '@playwright/test'

import { api, appPage, choice, localMoment, login, ocs, opened, removeVehicles } from './app.js'

// Disjoint from every other file's prefix, as a substring too (tests/e2e/m2-slice.spec.js says why).
const plates = 'STREAM-'
// The accounts each run invents.
const people = 'streame2e-'

/** @type {import('@playwright/test').BrowserContext[]} */
const signedIn = []

test.afterEach(async () => {
	await Promise.all(signedIn.splice(0).map((context) => context.close()))
})

test.beforeEach(async ({ page }) => {
	await login(page)
	await removeVehicles(page, plates)
	const { users } = await ocs(page, 'GET', `/cloud/users?search=${people}`)
	for (const uid of users) {
		await ocs(page, 'DELETE', `/cloud/users/${uid}`)
	}
})

/**
 * A new account with `role` on the vehicle, signed in with cookies of its own and on the vehicle's
 * screen.
 *
 * @param {import('@playwright/test').Page} page - the owner's page, which may make accounts
 * @param {import('@playwright/test').Browser} browser - for the account's own context
 * @param {any} vehicle - the owner's vehicle
 * @param {string} uid - the account to make
 * @param {string} name - its display name, which the stream shows
 * @param {string} role - driver or viewer
 * @return {Promise<import('@playwright/test').Page>} its page
 */
async function member(page, browser, vehicle, uid, name, role) {
	const password = `${uid}-Secret-2026!`
	await ocs(page, 'POST', '/cloud/users', { userid: uid, password, displayName: name, language: 'en' })
	await api(page, { method: 'POST', path: `/api/vehicles/${vehicle.uuid}/grants`, body: { grantee: uid, grantee_type: 'user', role } })
	const context = await browser.newContext()
	signedIn.push(context)
	const screen = await context.newPage()
	await login(screen, uid, password)
	await screen.goto(`${appPage}?vehicle=${vehicle.uuid}`)
	await expect(screen.getByRole('heading', { name: vehicle.plate })).toBeVisible()

	return screen
}

/**
 * Opens Nextcloud's Activity app from the header, as a person finds it, and there the NextFleet
 * filter, read to its end.
 *
 * @param {import('@playwright/test').Page} page - a signed-in page with Nextcloud's header
 * @return {Promise<import('@playwright/test').Locator>} the rows of the stream
 */
async function stream(page) {
	// Nextcloud 31 lists each app in the header; later majors keep them behind one menu.
	const listed = page.getByRole('navigation', { name: 'Applications menu' }).getByRole('link', { name: 'Activity', exact: true })
	const menu = page.getByRole('button', { name: 'Open apps menu', exact: true })
	await expect(listed.or(menu).first()).toBeVisible()
	if (await listed.isVisible()) {
		await listed.click()
	} else {
		await menu.click()
		await page.getByRole('menuitem', { name: 'Activity', exact: true }).click()
	}
	const main = page.getByRole('main')
	// The app opens on all activities, whose end can still be on screen while the filter's list loads.
	await expect(main.getByRole('heading', { name: 'All activities', level: 1 })).toBeAttached()
	await page.getByRole('navigation', { name: 'Activity' }).getByRole('link', { name: 'NextFleet', exact: true }).click()
	await expect(page).toHaveURL(/\/apps\/activity\/nextfleet$/)
	await expect(main.getByRole('heading', { name: 'NextFleet', level: 1 })).toBeAttached()
	// The stream is read in pages. Only once it says it has no more is a row it lacks missing.
	await expect(main.getByText('No more activities.')).toBeVisible()

	return main.getByRole('listitem')
}

test('the owner reads a driver\'s booking and fill-up in Activity, and a viewer kept from the costs misses only the expense', async ({ page, browser }, testInfo) => {
	// Two new accounts, whose first sign-in took 30 s each on an idle stack.
	test.setTimeout(300_000)
	const run = `${people}${testInfo.project.name}-${Date.now()}`
	const plate = `${plates}${testInfo.project.name}`
	const vehicle = await api(page, { method: 'POST', path: '/api/vehicles', body: { plate, engine: 'petrol', costs_shared: false } })
	await api(page, {
		method: 'POST',
		path: `/api/vehicles/${vehicle.uuid}/readings`,
		body: { value: 12000, read_at: Math.floor(Date.now() / 1000), read_at_off: 0 },
	})
	const dana = await member(page, browser, vehicle, `${run}-dana`, 'Dana Stream', 'driver')
	const vera = await member(page, browser, vehicle, `${run}-vera`, 'Vera Stream', 'viewer')

	// The toll is the one entry Vera may not read of: the car keeps its costs from viewers.
	await dana.locator('#nextfleet').getByRole('main').getByRole('button', { name: 'Book', exact: true }).click()
	const booking = dana.getByRole('dialog', { name: 'Book vehicle' })
	await opened(booking)
	await booking.getByLabel('Start', { exact: true }).fill(await localMoment(dana, 1, '09:00'))
	await booking.getByLabel('End', { exact: true }).fill(await localMoment(dana, 1, '11:00'))
	await booking.getByRole('button', { name: 'Book', exact: true }).click()
	await expect(booking).toBeHidden()

	const entry = dana.getByRole('dialog', { name: 'New entry' })
	await dana.getByRole('button', { name: 'New entry' }).click()
	await opened(entry)
	await choice(entry, 'Energy').click()
	await entry.getByRole('textbox', { name: 'Amount (l)' }).fill('40')
	await entry.getByRole('textbox', { name: 'Total price' }).fill('70')
	await entry.getByRole('textbox', { name: 'Counter reading' }).fill('12500')
	await entry.getByRole('button', { name: 'Save' }).click()
	await expect(entry).toBeHidden()

	await dana.getByRole('button', { name: 'New entry' }).click()
	await opened(entry)
	await choice(entry, 'Expense').click()
	await entry.getByRole('combobox', { name: 'Category' }).click()
	await dana.getByRole('option', { name: 'Toll', exact: true }).click()
	await entry.getByRole('textbox', { name: 'Amount' }).fill('12')
	await entry.getByRole('button', { name: 'Save' }).click()
	await expect(entry).toBeHidden()

	const booked = `Dana Stream booked ${plate} from `
	const filled = `Dana Stream logged a fill-up of ${plate}`
	const paid = `Dana Stream logged an expense for ${plate}`

	// The owner reads all three, and the vehicle's name leads back to it.
	const owners = await stream(page)
	for (const said of [booked, filled, paid]) {
		await expect(owners.filter({ hasText: said })).toHaveCount(1)
	}
	await owners.filter({ hasText: filled }).getByRole('link', { name: plate }).click()
	await expect(page.locator('#nextfleet').getByRole('heading', { name: plate })).toBeVisible()

	// Vera sees the car's costs nowhere, so the toll is no row for her; the rest is.
	const veras = await stream(vera)
	await expect(veras.filter({ hasText: booked })).toHaveCount(1)
	await expect(veras.filter({ hasText: filled })).toHaveCount(1)
	await expect(veras.filter({ hasText: paid })).toHaveCount(0)

	// Dana is told what was done to her access, and nothing of what she did herself.
	const danas = await stream(dana)
	await expect(danas.filter({ hasText: `gave Dana Stream access to ${plate} as a driver` })).toHaveCount(1)
	await expect(danas.filter({ hasText: 'Dana Stream booked' })).toHaveCount(0)
	await expect(danas.filter({ hasText: 'Dana Stream logged' })).toHaveCount(0)
})
