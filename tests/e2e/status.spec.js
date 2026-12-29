/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from '@playwright/test'

import { api, appPage, audit, choice, fits, login, member, ocs, open, opened, removeVehicles, row } from './app.js'

// Disjoint from every other file's prefix, as a substring too (tests/e2e/m2-slice.spec.js says why).
const plates = 'STATUS-'
// The accounts each run invents.
const people = 'statuse2e-'

test.beforeEach(async ({ page }) => {
	await login(page)
	await removeVehicles(page, plates)
	const { users } = await ocs(page, 'GET', `/cloud/users?search=${people}`)
	for (const uid of users) {
		await ocs(page, 'DELETE', `/cloud/users/${uid}`)
	}
})

test('the owner sets, switches and ends a status on a phone, and a viewer reads it', async ({ page, browser }, testInfo) => {
	// A new account and its first sign-in took 30 s on an idle stack.
	test.slow()
	page.setDefaultTimeout(15_000)
	const vehicle = await api(page, { method: 'POST', path: '/api/vehicles', body: { plate: `${plates}1` } })
	const uid = `${people}${testInfo.project.name}-${Date.now()}`
	const password = `${uid}-Secret-2026!`
	await ocs(page, 'POST', '/cloud/users', { userid: uid, password })
	await api(page, { method: 'POST', path: `/api/vehicles/${vehicle.uuid}/grants`, body: { grantee: uid, grantee_type: 'user', role: 'viewer' } })

	await page.setViewportSize({ width: 360, height: 740 })
	await page.goto(`${appPage}?vehicle=${vehicle.uuid}`)
	const said = page.locator('.vehicle__status')
	await expect(said).toHaveText('Ready')

	const sheet = page.getByRole('dialog', { name: 'Change status' })
	const save = sheet.getByRole('button', { name: 'Save' })
	await page.getByRole('button', { name: 'Change status' }).click()
	await opened(sheet)
	await sheet.getByText('Defective', { exact: true }).click()
	await expect(sheet.getByText('A short note helps the others')).toBeVisible()
	await expect(sheet.getByText('Everyone who can see this vehicle')).toBeVisible()
	await fits(page, 'the status sheet')
	await audit(page, 'the status sheet', ['[role="dialog"]'])
	await sheet.getByRole('textbox', { name: 'Note' }).fill('Brakes grind')
	await save.click()
	await expect(sheet).toHaveCount(0)
	await expect(said).toHaveText('Defective')

	await page.getByRole('button', { name: 'Change status' }).click()
	await opened(sheet)
	await sheet.getByText('In the workshop', { exact: true }).click()
	// A field that suggests names is a combobox.
	await sheet.getByRole('combobox', { name: 'Workshop' }).fill('Werkstatt Huber')
	await sheet.getByLabel('Expected back on').fill('2020-01-31')
	await fits(page, 'the status sheet for a workshop')
	await save.click()
	await expect(sheet).toHaveCount(0)
	await expect(said).toContainText('In the workshop, overdue')
	await fits(page, 'the vehicle')
	await audit(page, 'the vehicle')

	const context = await browser.newContext()
	try {
		const viewer = await context.newPage()
		await login(viewer, uid, password)
		await viewer.goto(appPage)
		await expect(row(viewer, vehicle.plate)).toContainText('In the workshop, overdue')
		await fits(viewer, 'the overview')
		await audit(viewer, 'the overview')
		await viewer.goto(`${appPage}?vehicle=${vehicle.uuid}`)
		// The history names the workshop as well.
		await expect(viewer.locator('.vehicle__outage')).toContainText('Workshop: Werkstatt Huber')
		await expect(viewer.getByRole('button', { name: 'Change status' })).toHaveCount(0)
	} finally {
		await context.close()
	}

	await page.getByRole('button', { name: 'Change status' }).click()
	await opened(sheet)
	await sheet.getByText('Ready', { exact: true }).click()
	await save.click()
	await expect(said).toHaveText('Ready')
	const past = await api(page, { method: 'GET', path: `/api/vehicles/${vehicle.uuid}/outages` })
	expect(past.map((/** @type {any} */ outage) => [outage.status, outage.ended_at !== null])).toEqual([['workshop', true], ['defective', true]])
})

test('the owner corrects the history on a phone, and undoes a delete', async ({ page }) => {
	page.setDefaultTimeout(15_000)
	const vehicle = await api(page, { method: 'POST', path: '/api/vehicles', body: { plate: `${plates}2` } })
	const outages = `/api/vehicles/${vehicle.uuid}/outages`
	const now = Math.floor(Date.now() / 1000)
	const past = await api(page, { method: 'POST', path: outages, body: { status: 'workshop', workshop: 'Werkstatt Huber', started_at: now - 7200, started_at_off: 0 } })
	await api(page, { method: 'POST', path: `${outages}/${past.uuid}/end`, body: { updated_at: past.updated_at, ended_at: now - 3600, ended_at_off: 0 } })
	await api(page, { method: 'POST', path: outages, body: { status: 'defective', started_at_off: 0 } })

	await page.setViewportSize({ width: 360, height: 740 })
	await page.goto(`${appPage}?vehicle=${vehicle.uuid}`)
	const history = page.locator('.outages')
	const rows = history.getByRole('listitem')
	await expect(rows).toHaveCount(2)
	await fits(page, 'the vehicle with a history')
	await audit(page, 'the vehicle with a history')

	const visit = rows.filter({ hasText: 'Werkstatt Huber' })
	await visit.getByRole('button', { name: 'Change' }).click()
	const sheet = page.getByRole('dialog', { name: 'Change past status' })
	await opened(sheet)
	await fits(page, 'the sheet of a past status')
	await audit(page, 'the sheet of a past status', ['[role="dialog"]'])
	await sheet.getByRole('textbox', { name: 'Note' }).fill('New clutch')
	await sheet.getByRole('button', { name: 'Save' }).click()
	await expect(sheet).toHaveCount(0)
	await expect(visit).toContainText('New clutch')

	// The open one is the status, so the vehicle is ready without it, and out of use again after the undo.
	const said = page.locator('.vehicle__status')
	await rows.filter({ hasText: 'Defective' }).getByRole('button', { name: 'Delete' }).click()
	await expect(said).toHaveText('Ready')
	await expect(rows).toHaveCount(1)
	await page.getByRole('button', { name: 'Undo' }).click()
	await expect(said).toHaveText('Defective')
	await expect(rows).toHaveCount(2)

	// The next visit is offered the workshop of the last.
	await page.getByRole('button', { name: 'Change status' }).click()
	const status = page.getByRole('dialog', { name: 'Change status' })
	await opened(status)
	await status.getByText('In the workshop', { exact: true }).click()
	await expect(status.locator('datalist option')).toHaveAttribute('value', 'Werkstatt Huber')
})

test('a driver is warned when they book or take a car that is out of use, and can go on', async ({ page, browser }, testInfo) => {
	test.slow()
	page.setDefaultTimeout(15_000)
	const vehicle = await api(page, { method: 'POST', path: '/api/vehicles', body: { plate: `${plates}3`, odo_unit: 'km' } })
	const uid = `${people}${testInfo.project.name}-${Date.now()}`
	const password = `${uid}-Secret-2026!`
	await ocs(page, 'POST', '/cloud/users', { userid: uid, password })
	await api(page, { method: 'POST', path: `/api/vehicles/${vehicle.uuid}/grants`, body: { grantee: uid, grantee_type: 'user', role: 'driver' } })

	const context = await browser.newContext({ viewport: { width: 360, height: 740 } })
	try {
		const driver = await context.newPage()
		driver.setDefaultTimeout(15_000)
		await login(driver, uid, password)
		await driver.goto(`${appPage}?vehicle=${vehicle.uuid}`)
		await expect(driver.locator('.vehicle__status')).toHaveText('Ready')

		// Set while the driver's page is open, which the sheet finds out by itself.
		const back = day(3)
		await api(page, { method: 'POST', path: `/api/vehicles/${vehicle.uuid}/outages`, body: { status: 'workshop', expected_back: back, note: 'New clutch', started_at_off: 0 } })

		await driver.getByRole('button', { name: 'Book', exact: true }).click()
		const booking = driver.getByRole('dialog', { name: 'Book vehicle' })
		await opened(booking)
		const warning = booking.getByRole('status')
		await expect(warning).toContainText('In the workshop, expected back on')
		await expect(warning).toContainText('Note: New clutch')
		await fits(driver, 'the booking sheet with its warning')
		await audit(driver, 'the booking sheet with its warning', ['[role="dialog"]'])
		await booking.getByLabel('End').fill(`${day(5)}T10:00`)
		await booking.getByLabel('Start').fill(`${day(4)}T08:00`)
		await expect(warning).toHaveText('')
		await booking.getByLabel('Start').fill(`${back}T08:00`)
		await expect(warning).toContainText('In the workshop')
		await booking.getByRole('button', { name: 'Book', exact: true }).click()
		await expect(booking).toHaveCount(0)

		await driver.getByRole('button', { name: 'Take it now' }).click()
		const taking = driver.getByRole('dialog', { name: 'Take the car' })
		await opened(taking)
		await expect(taking.getByRole('status')).toContainText('Note: New clutch')
		await fits(driver, 'the handover sheet with its warning')
		await audit(driver, 'the handover sheet with its warning', ['[role="dialog"]'])
		await taking.getByLabel('Counter reading').fill('1000')
		await taking.getByRole('button', { name: 'Take the car' }).click()
		await expect(taking).toHaveCount(0)

		await driver.getByRole('button', { name: 'Return the car' }).click()
		const giving = driver.getByRole('dialog', { name: 'Return the car' })
		await opened(giving)
		await expect(giving).not.toContainText('In the workshop')
	} finally {
		await context.close()
	}
})

test('a manager sets the vehicle back to Ready from the message of a new maintenance record', async ({ page }) => {
	page.setDefaultTimeout(15_000)
	const vehicle = await api(page, { method: 'POST', path: '/api/vehicles', body: { plate: `${plates}4` } })
	const outages = `/api/vehicles/${vehicle.uuid}/outages`
	const open = await api(page, { method: 'POST', path: outages, body: { status: 'workshop', started_at_off: 0 } })

	await page.setViewportSize({ width: 360, height: 740 })
	await page.goto(`${appPage}?vehicle=${vehicle.uuid}`)
	const said = page.locator('.vehicle__status')
	await expect(said).toHaveText('In the workshop')
	const toast = page.locator('.toast')
	const record = async (/** @type {string} */ title) => {
		// A vehicle with no entries offers the same button twice.
		await page.getByRole('button', { name: 'New entry' }).first().click()
		const sheet = page.getByRole('dialog', { name: 'New entry' })
		await opened(sheet)
		await choice(sheet, 'Maintenance').click()
		await sheet.getByRole('textbox', { name: 'Title' }).fill(title)
		await sheet.getByRole('button', { name: 'Save' }).click()
		await expect(sheet).toHaveCount(0)
		await expect(toast).toContainText(`Saved. ${vehicle.plate} is still out of use.`)
	}

	await record('New clutch')
	await fits(page, 'the message with Back to Ready')
	await audit(page, 'the message with Back to Ready', ['.toast'])
	await toast.getByRole('button', { name: 'Back to Ready' }).click()
	await expect(said).toHaveText('Ready')
	await expect(toast).toHaveCount(0)

	// Ended elsewhere while the message stands.
	const second = await api(page, { method: 'POST', path: outages, body: { status: 'defective', started_at_off: 0 } })
	expect(second.uuid).not.toBe(open.uuid)
	await page.reload()
	await expect(said).toHaveText('Defective')
	await record('Brake pads')
	await api(page, { method: 'POST', path: `${outages}/${second.uuid}/end`, body: { updated_at: second.updated_at, ended_at_off: 0 } })
	await toast.getByRole('button', { name: 'Back to Ready' }).click()
	await expect(toast).toContainText('was changed somewhere else meanwhile')
	await expect(said).toHaveText('Ready')
	await expect(toast.getByRole('button', { name: 'Back to Ready' })).toHaveCount(0)
})

/**
 * The whole story of a visit to the workshop, by the words on the screens only: the manager sends
 * the car, the driver whose booking it hits is told and moves it, and the car comes back.
 */
for (const { device, viewport } of [
	{ device: 'a desktop', viewport: { width: 1280, height: 800 } },
	{ device: 'a phone', viewport: { width: 360, height: 740 } },
]) {
	test(`a newcomer brings a car to the workshop and back on ${device}`, async ({ page, browser }, testInfo) => {
		// Two new accounts (member()).
		test.setTimeout(300_000)
		const run = `${people}${testInfo.project.name}-${viewport.width}-${Date.now()}`
		const plate = `${plates}${viewport.width}`
		const [booked, back, moved] = [day(2), day(3), day(4)]
		const vehicle = await api(page, { method: 'POST', path: '/api/vehicles', body: { plate } })
		const manager = await member(page, browser, `${run}-mara`, 'Mara Manager', { viewport })
		/** @type {import('@playwright/test').Page|null} */
		let joined = null
		try {
			const driver = joined = await member(page, browser, `${run}-dirk`, 'Dirk Driver', { viewport })
			for (const [uid, role] of [[`${run}-mara`, 'manager'], [`${run}-dirk`, 'driver']]) {
				await api(page, { method: 'POST', path: `/api/vehicles/${vehicle.uuid}/grants`, body: { grantee: uid, grantee_type: 'user', role } })
			}

			// The driver books while the car is ready.
			await driver.reload()
			await open(driver, plate)
			await expect(driver.getByText('Ready', { exact: true })).toBeVisible()
			await driver.getByRole('button', { name: 'Book', exact: true }).click()
			const booking = driver.getByRole('dialog', { name: 'Book vehicle' })
			await opened(booking)
			await booking.getByLabel('Start').fill(`${booked}T09:00`)
			await booking.getByLabel('End').fill(`${booked}T11:00`)
			await booking.getByRole('textbox', { name: 'Purpose' }).fill('Customer visit')
			await booking.getByRole('button', { name: 'Book', exact: true }).click()
			await expect(booking).toBeHidden()
			await expect(driver.getByText('Customer visit')).toBeVisible()

			// The manager sends the car to the workshop until the day after.
			await manager.reload()
			await open(manager, plate)
			await manager.getByRole('button', { name: 'Change status' }).click()
			const sheet = manager.getByRole('dialog', { name: 'Change status' })
			await opened(sheet)
			await sheet.getByText('In the workshop', { exact: true }).click()
			await sheet.getByLabel('Workshop', { exact: true }).fill('Werkstatt Huber')
			await sheet.getByLabel('Expected back on').fill(back)
			await sheet.getByLabel('Note').fill('New clutch')
			await sheet.getByRole('button', { name: 'Save' }).click()
			await expect(sheet).toBeHidden()
			await expect(manager.getByText(/^\s*In the workshop, expected back on/).first()).toBeVisible()

			// The driver starts from the bell, somewhere else in Nextcloud, and the notice leads to the car.
			await driver.goto('/index.php/settings/user')
			await driver.getByRole('button', { name: 'Notifications' }).click()
			await driver.getByText(new RegExp(`Your booking of ${plate} from .*: the vehicle is in the workshop, expected back on`)).click()
			await expect(driver.getByRole('heading', { name: plate })).toBeVisible()
			await expect(driver.getByText('Workshop: Werkstatt Huber').first()).toBeVisible()
			await fits(driver, `the vehicle in the workshop on ${device}`)

			// The label names the booking after the word the button shows.
			const change = driver.getByRole('button', { name: /^Change the booking/ })
			const before = await change.getAttribute('aria-label') ?? ''
			await change.click()
			const moving = driver.getByRole('dialog', { name: 'Change booking' })
			await opened(moving)
			const warning = moving.getByRole('status')
			await expect(warning).toContainText('In the workshop, expected back on')
			await expect(warning).toContainText('Note: New clutch')
			await moving.getByLabel('End').fill(`${moved}T11:00`)
			await moving.getByLabel('Start').fill(`${moved}T09:00`)
			await expect(warning).toHaveText('')
			await moving.getByRole('button', { name: 'Save' }).click()
			await expect(moving).toBeHidden()

			// Out of the way now, so opening the booking again warns of nothing. The list shows the old
			// span until it is read again.
			await expect(driver.getByRole('button', { name: before })).toHaveCount(0)
			await change.click()
			await opened(moving)
			await expect(moving.getByLabel('Start')).toHaveValue(`${moved}T09:00`)
			await expect(moving.getByText('In the workshop')).toHaveCount(0)
			await moving.getByRole('button', { name: 'Cancel' }).click()

			// The car is back: the manager writes down what was done, and the message offers the rest.
			await manager.getByRole('button', { name: 'New entry' }).first().click()
			const entry = manager.getByRole('dialog', { name: 'New entry' })
			await opened(entry)
			await choice(entry, 'Maintenance').click()
			await entry.getByRole('textbox', { name: 'Title' }).fill('New clutch fitted')
			await entry.getByRole('button', { name: 'Save' }).click()
			await expect(entry).toBeHidden()
			await expect(manager.getByText(`Saved. ${plate} is still out of use.`)).toBeVisible()
			await manager.getByRole('button', { name: 'Back to Ready' }).click()
			await expect(manager.getByText('Ready', { exact: true })).toBeVisible()

			await driver.reload()
			await expect(driver.getByText('Ready', { exact: true })).toBeVisible()
			await expect(driver.getByText('Customer visit')).toBeVisible()
		} finally {
			await manager.context().close()
			await joined?.context().close()
		}
	})
}

/**
 * @param {number} ahead - how many days from today
 * @return {string} that day, as a date field takes it
 */
function day(ahead) {
	const then = new Date()
	then.setDate(then.getDate() + ahead)

	return [then.getFullYear(), then.getMonth() + 1, then.getDate()].map((part) => String(part).padStart(2, '0')).join('-')
}
