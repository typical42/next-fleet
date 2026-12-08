/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { expect, test } from '@playwright/test'

import { api, appPage, audit, choice, login, logout, ocs, open, opened, removeVehicles, row, settingsPage } from './app.js'
import { createdAt } from './server.js'

/**
 * @typedef {object} Units - what a screen may show a vehicle's numbers in
 * @property {'km'|'mi'} distance - the counter unit
 * @property {'l'|'us_gal'|'uk_gal'} volume - the volume unit
 * @property {'l_100km'|'km_l'|'mpg_us'|'mpg_uk'} consumption - the consumption unit
 * @property {'USD'|'CAD'|'GBP'|'JPY'|'EUR'} currency - the currency
 */

/**
 * How each unit reads on an English screen (src/utils/unitWords.js), as patterns that find it in a
 * screen's text. A unit a vehicle does not have must not be found on its screens.
 *
 * @type {Record<string, RegExp[]>}
 */
const WRITTEN = {
	km: [/\bkm\b/, /\bkilometres?\b/i],
	mi: [/\bmi\b/, /\bmiles?\b/i],
	// The letter alone, as an amount or a field's unit writes it: `59.40 l`, `Amount (l)`, `l/100`.
	l: [/(?<=[\s(\d])l(?=[\s)/.,:]|$)/, /\blitres?\b/i],
	us_gal: [/(?<!UK )\bgal\b/, /\bUS gallons?\b/i],
	uk_gal: [/\bUK gal\b/, /\bUK gallons?\b/i],
	l_100km: [/\bl\/100\b/],
	km_l: [/\bkm\/l\b/],
	mpg_us: [/(?<!UK )\bmpg\b/],
	mpg_uk: [/\bUK mpg\b/],
	USD: [/(?<![A-Z])\$/],
	CAD: [/\bCA\$/],
	GBP: [/£/],
	JPY: [/¥/],
	EUR: [/€/],
}

/** What a consumption unit reads as, which may hold a distance or a volume of its own. */
const CONSUMPTION = { l_100km: 'l/100 km', km_l: 'km/l', mpg_us: 'mpg', mpg_uk: 'UK mpg' }

const KINDS = [['km', 'mi'], ['l', 'us_gal', 'uk_gal'], ['l_100km', 'km_l', 'mpg_us', 'mpg_uk'], ['USD', 'CAD', 'GBP', 'JPY', 'EUR']]

/**
 * Every unit the text names that is not one of these. The consumption's own words go first: `l/100
 * km` names kilometres on a vehicle counting miles, and is its own.
 *
 * @param {string} text - what a screen shows
 * @param {Units} units - what it may show
 * @return {string[]} each foreign unit found, with the text around it
 */
function foreign(text, units) {
	const own = /** @type {string[]} */ (Object.values(units))
	const left = text.replaceAll(CONSUMPTION[units.consumption], ' ')
	return KINDS.flat().filter((unit) => !own.includes(unit)).flatMap((unit) => WRITTEN[unit].flatMap((pattern) => {
		const found = pattern.exec(left)
		return found === null ? [] : [`${unit}: …${left.slice(Math.max(0, found.index - 30), found.index + 30)}…`]
	}))
}

/**
 * Fails with every foreign unit on what the locator shows.
 *
 * @param {import('@playwright/test').Locator} shown - the screen or the part of it to read
 * @param {Units} units - what it may show
 * @param {string} screen - what it is, so a failure names it
 */
async function speaks(shown, units, screen) {
	expect(foreign(await shown.innerText(), units), screen).toEqual([])
}

/**
 * The vehicles `occ nextfleet:seed admin` writes for each way of measuring
 * (lib/Command/SeedCommand.php): counter, the last fill-up's amount and the reminder's due as
 * each screen states them, the handover's counters as its trip sheet holds them, and the
 * logbook's word for the counter's unit.
 */
const MEASURED = [
	{ plate: 'NF-SD 801', units: /** @type {Units} */ ({ distance: 'mi', volume: 'us_gal', consumption: 'mpg_us', currency: 'USD' }), counter: '34,661 mi', amount: '18.25 gal', due: '35,500 mi', handover: ['34661', '34702'], logbook: 'Miles' },
	{ plate: 'NF-SL 802', units: /** @type {Units} */ ({ distance: 'mi', volume: 'l', consumption: 'mpg_uk', currency: 'GBP' }), counter: '61,861 mi', amount: '59.4 l', due: '62,600 mi', handover: ['61861', '61890'], logbook: 'Miles' },
	{ plate: 'NF-SC 803', units: /** @type {Units} */ ({ distance: 'km', volume: 'l', consumption: 'mpg_uk', currency: 'CAD' }), counter: '79,112 km', amount: '81 l', due: '80,500 km', handover: ['79112', '79160'], logbook: 'Kilometres' },
	{ plate: 'NF-SO 804', units: /** @type {Units} */ ({ distance: 'km', volume: 'l', consumption: 'km_l', currency: 'JPY' }), counter: '24,342 km', amount: '30.4 l', due: '25,500 km', handover: ['24342', '24370'], logbook: 'Kilometres' },
	{ plate: 'NF-SM 805', units: /** @type {Units} */ ({ distance: 'mi', volume: 'l', consumption: 'l_100km', currency: 'EUR' }), counter: '49,070 mi', amount: '56 l', due: '49,900 mi', handover: ['49070', '49112'], logbook: 'Meilen' },
]

/** The car brought in from abroad, whose German papers keep miles and add kilometres. */
const IMPORTED = 'NF-SM 805'

/** The year the seeded trips fall in: 12 and 8 days before the seed ran, today at the latest. */
const tripYear = new Date(Date.now() - 12 * 86400_000).getFullYear()

/** What the app owns while a sheet is open. */
const withSheet = ['#nextfleet', '[role="dialog"]']

/**
 * What an NcSelect shows as chosen: its combobox is the empty search field beside the choice.
 *
 * @param {import('@playwright/test').Page} page - the page it is on
 * @param {import('@playwright/test').Locator} within - the sheet or screen
 * @param {string} label - the select's label
 * @return {import('@playwright/test').Locator} the chosen entry
 */
function chosen(page, within, label) {
	return within.locator('.v-select').filter({ has: page.getByRole('combobox', { name: label }) }).locator('.vs__selected')
}

/**
 * What a locator says, as one line: NcSelect splits a long choice into two spans, which innerText
 * would break at.
 *
 * @param {import('@playwright/test').Locator} shown - what to read
 * @return {Promise<string>} its words
 */
async function words(shown) {
	return (await shown.textContent() ?? '').replace(/\s+/g, ' ').trim()
}

/**
 * Picks an option of an NcSelect, whose list is rendered outside the screen.
 *
 * @param {import('@playwright/test').Page} page - the page it is on
 * @param {import('@playwright/test').Locator} within - the sheet or screen
 * @param {string} label - the select's label
 * @param {string} option - the option's words
 */
async function pickIn(page, within, label, option) {
	await within.getByRole('combobox', { name: label }).click()
	await page.getByRole('option').filter({ hasText: option }).first().click()
}

/**
 * The words the personal settings name the reader's default units with, as WRITTEN keys.
 *
 * @type {Record<string, string>}
 */
const DEFAULTS = {
	Kilometres: 'km',
	Miles: 'mi',
	Litres: 'l',
	'US gallons': 'us_gal',
	'UK gallons': 'uk_gal',
	'Litres per 100 km': 'l_100km',
	'Kilometres per litre': 'km_l',
	'Miles per US gallon': 'mpg_us',
	'Miles per UK gallon': 'mpg_uk',
}

test.describe('the demo fleet in its own units', () => {
	// The fleet the seed writes is the stack admin's (tests/e2e/README.md). The specs only read it,
	// apart from two preferences, put back after each: the Units choice of Statistics, and the
	// vehicle screen's period, which the seed's fill-ups need at the last 12 months.
	/** @type {{kpi_period: string, figure_units: string}} */
	let kept

	test.beforeEach(async ({ page }) => {
		await login(page, 'admin', 'admin')
		const { preferences } = await api(page, { method: 'GET', path: '/api/preferences' })
		kept = { kpi_period: preferences.kpi_period, figure_units: preferences.figure_units }
		await api(page, { method: 'PUT', path: '/api/preferences', body: { kpi_period: 'last-12' } })
	})

	test.afterEach(async ({ page }) => {
		await api(page, { method: 'PUT', path: '/api/preferences', body: kept })
		await logout(page)
	})

	for (const vehicle of MEASURED) {
		test(`${vehicle.plate} shows its own units on every screen`, async ({ page }) => {
			test.slow()
			const { units } = vehicle
			const screen = page.locator('#nextfleet').getByRole('main')

			// The reader's own units, which "My units" turns every worked-out figure into.
			await page.goto(settingsPage)
			const settings = page.locator('#nextfleet-settings')
			const mine = /** @type {Units} */ ({
				distance: DEFAULTS[await words(chosen(page, settings, 'Counter unit'))],
				volume: DEFAULTS[await words(chosen(page, settings, 'Volume unit'))],
				consumption: DEFAULTS[await words(chosen(page, settings, 'Consumption unit'))],
				currency: units.currency,
			})
			expect(Object.values(mine)).not.toContain(undefined)

			await page.goto(appPage)
			await expect(row(page, vehicle.plate), `${vehicle.plate} is missing - run occ nextfleet:seed admin`).toContainText(vehicle.counter)
			await speaks(row(page, vehicle.plate), units, 'the overview')

			// The vehicle screen: header, due banner, bookings, timeline.
			await open(page, vehicle.plate)
			await expect(page.locator('.kpis')).toContainText(CONSUMPTION[units.consumption])
			await expect(page.locator('.due__row')).toContainText(vehicle.due)
			await expect(page.locator('.timeline')).toContainText(vehicle.amount)
			await speaks(screen, units, 'the vehicle screen')

			// The bookings list names no counter: the trip sheet of the handover opens on its two.
			await screen.getByRole('button', { name: /^Log the trip/ }).click()
			const trip = page.getByRole('dialog', { name: 'New entry' })
			await opened(trip)
			await expect(trip.getByRole('textbox', { name: 'Odometer at departure' })).toHaveValue(vehicle.handover[0])
			await expect(trip.getByRole('textbox', { name: 'Odometer at arrival' })).toHaveValue(vehicle.handover[1])
			await speaks(trip, units, 'the trip sheet of the handover')
			await trip.getByRole('button', { name: 'Cancel' }).click()
			await expect(trip).toBeHidden()

			await page.getByRole('button', { name: 'New entry' }).click()
			const entry = page.getByRole('dialog', { name: 'New entry' })
			await opened(entry)
			for (const kind of ['Trip', 'Energy', 'Maintenance', 'Expense', 'Odometer']) {
				await choice(entry, kind).click()
				await speaks(entry, units, `the entry sheet, ${kind}`)
			}
			await choice(entry, 'Energy').click()
			await expect(entry.getByRole('textbox', { name: /^Amount/ })).toBeVisible()
			// The kind just left still fades back to its idle colour; axe would measure it halfway.
			// A transition may be cancelled by the next, so wait for none rather than for each.
			await expect.poll(() => entry.evaluate((sheet) => sheet.getAnimations({ subtree: true })
				.filter((one) => 'transitionProperty' in one).length)).toBe(0)
			await audit(page, 'the entry sheet, Energy', withSheet)
			await entry.getByRole('button', { name: 'Cancel' }).click()

			await page.locator('.due__open').first().click()
			const reminder = page.getByRole('dialog', { name: 'Edit reminder' })
			await opened(reminder)
			await speaks(reminder, units, 'the reminder sheet')
			await audit(page, 'the reminder sheet', withSheet)
			await reminder.getByRole('button', { name: 'Cancel' }).click()

			// Statistics on this vehicle, over all time so the date of the run does not matter.
			await page.getByRole('button', { name: 'Costs', exact: true }).click()
			await expect(page.getByRole('heading', { name: 'Statistics' })).toBeVisible()
			await pickIn(page, screen, 'Range', 'All time')
			await pickIn(page, screen, 'Units', 'Each vehicle\'s units')
			await expect(screen.getByRole('region', { name: /consumption/i }).first()).toContainText(CONSUMPTION[units.consumption])
			await speaks(screen, units, 'Statistics, each vehicle\'s units')
			await audit(page, 'Statistics')

			await pickIn(page, screen, 'Units', 'My units')
			await expect(screen.getByRole('region', { name: /consumption/i }).first()).toContainText(CONSUMPTION[mine.consumption])
			await speaks(screen, mine, 'Statistics, my units')

			await page.locator('.app-navigation').getByRole('link', { name: 'Reports' }).click()
			await expect(screen.getByRole('heading', { name: 'Reports' })).toBeVisible()
			await pickIn(page, screen, 'Vehicle', vehicle.plate)
			await screen.getByRole('textbox', { name: 'Year' }).fill(String(tripYear))
			const [logbook] = await Promise.all([page.waitForEvent('popup'), screen.getByRole('link', { name: 'Open logbook' }).click()])
			await expect(logbook.locator('body')).toContainText(vehicle.logbook)
			if (vehicle.plate !== IMPORTED) {
				await speaks(logbook.locator('body'), units, 'the logbook')
			}
			await logbook.close()
		})
	}

	/**
	 * Its German papers keep the miles as read and value each trip's kilometres, rounded half up:
	 * the business trip of 52 mi is 83.7 km, so 84 km at 0,30 € (docs/legal.md).
	 */
	test('the car from abroad prints German papers with miles and kilometres', async ({ page }) => {
		await page.goto(appPage)
		await page.locator('.app-navigation').getByRole('link', { name: 'Reports' }).click()
		const screen = page.locator('#nextfleet').getByRole('main')
		await pickIn(page, screen, 'Vehicle', IMPORTED)
		await screen.getByRole('textbox', { name: 'Year' }).fill(String(tripYear))

		const [logbook] = await Promise.all([page.waitForEvent('popup'), screen.getByRole('link', { name: 'Open logbook' }).click()])
		const fahrtenbuch = logbook.locator('body')
		await expect(fahrtenbuch).toContainText('Heilbronn, Weber Logistik')
		await expect(fahrtenbuch).toContainText('Meilen')
		await expect(fahrtenbuch).toContainText('Kilometer')
		await expect(fahrtenbuch).toContainText('Der Zähler dieses Fahrzeugs zählt Meilen.')
		await logbook.close()

		const [claim] = await Promise.all([page.waitForEvent('popup'), screen.getByRole('link', { name: 'Open mileage claim' }).click()])
		const paper = claim.locator('body')
		await expect(paper).toContainText('Kundentermin')
		await expect(paper).toContainText('Meilen')
		await expect(paper).toContainText('25,20 €')
		await expect(paper).toContainText('Der Zähler dieses Fahrzeugs zählt Meilen.')
		await claim.close()
	})
})

test.describe('a newcomer in the United States', () => {
	/** @type {{uid: string, password: string}} */
	let newcomer

	// Their own account, made through the provisioning API as tests/e2e/accounts.js makes the run's,
	// with the locale Nextcloud resolves their region from.
	test.beforeEach(async ({ baseURL }, testInfo) => {
		const uid = `unitse2e-${testInfo.project.name}-${Date.now()}`
		newcomer = { uid, password: `${uid}-Secret-2026!` }
		const admin = { Authorization: `Basic ${Buffer.from('admin:admin').toString('base64')}`, Accept: 'application/json', 'OCS-APIRequest': 'true', 'Content-Type': 'application/json' }
		const provision = async (/** @type {string} */ method, /** @type {string} */ path, /** @type {object} */ body) => {
			const answer = await fetch(`${baseURL}/ocs/v2.php/cloud/users${path}`, { method, headers: admin, body: JSON.stringify(body) })
			expect(answer.ok, await answer.text()).toBe(true)
		}
		await provision('POST', '', { userid: uid, password: newcomer.password, language: 'en' })
		await provision('PUT', `/${uid}`, { key: 'locale', value: 'en_US' })
		// The first sign-in copies the skeleton into the home; WebDAV does it without a session.
		await fetch(`${baseURL}/remote.php/dav/files/${uid}/`, {
			method: 'PROPFIND',
			headers: { Authorization: `Basic ${Buffer.from(`${uid}:${newcomer.password}`).toString('base64')}`, Depth: '0' },
		})
	})

	test.afterEach(async ({ page }) => {
		await logout(page)
	})

	// Nothing chosen: the region of en_US gives miles, US gallons, mpg and dollars.
	test('a new vehicle takes the units of the newcomer\'s locale', async ({ page }) => {
		const plate = 'UNITS-E2E-new'
		await login(page, newcomer.uid, newcomer.password)
		await page.goto(appPage)

		await page.locator('.app-navigation').getByRole('button', { name: 'New vehicle' }).click()
		const sheet = page.getByRole('dialog', { name: 'New vehicle' })
		await opened(sheet)
		await expect(chosen(page, sheet, 'Counter unit')).toHaveText('Miles')
		await expect(chosen(page, sheet, 'Volume unit')).toHaveText('US gallons')
		await expect(chosen(page, sheet, 'Consumption unit')).toHaveText('Miles per US gallon')
		await audit(page, 'the new vehicle sheet', withSheet)
		await sheet.getByRole('textbox', { name: 'Registration plate' }).fill(plate)
		await sheet.getByRole('textbox', { name: 'Counter reading' }).fill('12000')
		await sheet.getByRole('button', { name: 'Add vehicle' }).click()

		await expect(page.getByRole('heading', { name: plate })).toBeVisible()
		await expect(page.locator('.kpis')).toContainText('12,000 mi')
		await page.getByRole('button', { name: 'Edit vehicle' }).click()
		const editing = page.getByRole('dialog', { name: 'Edit vehicle' })
		await opened(editing)
		await expect(editing.getByRole('textbox', { name: 'Currency' })).toHaveValue('USD')
		await expect(editing.getByText('Tank size (gal)')).toBeVisible()
		await audit(page, 'the vehicle sheet', withSheet)
	})

	/**
	 * A vehicle from before vehicles named their units took kilometres and litres. Its page asks the
	 * owner, who says the counter was read in miles all along and the fill-ups were litres to convert.
	 * The change can be taken back until the next entry.
	 */
	test('the owner changes an old vehicle\'s units from the hint, and takes it back', async ({ page }, testInfo) => {
		const plate = 'UNITS-E2E-old'
		await login(page, newcomer.uid, newcomer.password)
		await page.goto(appPage)
		const vehicle = await api(page, { method: 'POST', path: '/api/vehicles', body: { plate, engine: 'petrol', energy_types: ['petrol'], odo_unit: 'km', volume_unit: 'l', consumption_unit: 'l_100km' } })
		const now = Math.floor(Date.now() / 1000)
		await api(page, { method: 'POST', path: `/api/vehicles/${vehicle.uuid}/readings`, body: { value: 20000, read_at: now - 86400, read_at_off: -300 } })
		await api(page, { method: 'POST', path: `/api/vehicles/${vehicle.uuid}/energy`, body: { energy: 'petrol', amount: 40000, total: 6000, full_tank: true, odo: 20000, filled_at: now - 3600, filled_at_off: -300 } })
		await createdAt(testInfo.project.name, vehicle.uuid, new Date('2026-01-01T00:00:00Z'))
		// On a fresh install the script stamps when vehicles began to name their units, and the web
		// server keeps the app's config a few seconds: the page reads its preferences once.
		await expect.poll(async () => (await api(page, { method: 'GET', path: '/api/preferences' })).units_since).not.toBeNull()

		await page.goto(appPage)
		await open(page, plate)
		const hint = page.locator('.unit-hint')
		await expect(hint).toContainText('Are these the units you measure in?')
		await audit(page, 'the vehicle screen with the unit hint')
		await hint.getByRole('button', { name: 'Change units' }).click()

		const sheet = page.getByRole('dialog', { name: 'Change units' })
		await opened(sheet)
		const counter = sheet.locator('fieldset').filter({ has: page.getByRole('combobox', { name: 'Counter unit' }) })
		const volume = sheet.locator('fieldset').filter({ has: page.getByRole('combobox', { name: 'Volume unit' }) })
		await expect(chosen(page, counter, 'Counter unit')).toHaveText('Miles')
		await expect(chosen(page, volume, 'Volume unit')).toHaveText('US gallons')
		await counter.getByText('The numbers are already miles').click()
		await volume.getByText('The numbers are litres: convert them').click()
		await expect(counter.getByRole('radio', { name: 'The numbers are already miles' })).toBeChecked()
		await expect(volume.getByRole('radio', { name: 'The numbers are litres: convert them' })).toBeChecked()
		await audit(page, 'the unit sheet, the question', withSheet)
		await sheet.getByRole('button', { name: 'Preview' }).click()

		const preview = sheet.getByRole('region', { name: 'Preview' })
		// 40 l are 10.5669 US gallons, kept to the thousandth; the reading keeps its number.
		await expect(preview).toContainText('40 l → 10.567 gal')
		await expect(preview).toContainText('20,000 km → 20,000 mi')
		await audit(page, 'the unit sheet, the preview', withSheet)
		await sheet.getByRole('button', { name: 'Change units' }).click()
		await expect(sheet).toBeHidden()

		await expect(page.locator('.kpis')).toContainText('20,000 mi')
		await expect(page.locator('.timeline')).toContainText('10.567 gal')
		await expect(hint).toBeHidden()

		await page.getByRole('button', { name: 'Undo' }).click()
		await expect(page.locator('.kpis')).toContainText('20,000 km')
		await expect(page.locator('.timeline')).toContainText('40 l')
	})
})

test.describe('a sheet left open across a unit change', () => {
	// The run account owns the vehicle; the driver is a `unitse2e-` account of their own.
	const plate = 'UNITS-OPEN-fill'
	/** @type {import('@playwright/test').BrowserContext|null} */
	let driving = null
	/** @type {string|null} */
	let driver = null

	test.afterEach(async ({ page }) => {
		await driving?.close()
		if (driver !== null) {
			await ocs(page, 'DELETE', `/cloud/users/${driver}`)
		}
		driving = null
		driver = null
	})

	/**
	 * 12 typed as US gallons would land as 12 litres. The save is refused, and the sheet keeps what
	 * was typed, now under the unit the vehicle counts in, for the driver to check.
	 */
	test('refuses the driver\'s fill-up in gallons after the owner converts to litres, and keeps the values', async ({ page, browser }, testInfo) => {
		test.slow()
		await login(page)
		await removeVehicles(page, 'UNITS-OPEN-')
		const vehicle = await api(page, { method: 'POST', path: '/api/vehicles', body: { plate, engine: 'petrol', energy_types: ['petrol'], odo_unit: 'mi', volume_unit: 'us_gal', consumption_unit: 'mpg_us' } })
		driver = `unitse2e-${testInfo.project.name}-open-${Date.now()}`
		const password = `${driver}-Secret-2026!`
		await ocs(page, 'POST', '/cloud/users', { userid: driver, password })
		await api(page, { method: 'POST', path: `/api/vehicles/${vehicle.uuid}/grants`, body: { grantee: driver, grantee_type: 'user', role: 'driver' } })

		driving = await browser.newContext()
		const screen = await driving.newPage()
		await login(screen, driver, password)
		await screen.goto(`${appPage}?vehicle=${vehicle.uuid}`)
		await expect(screen.getByRole('heading', { name: plate })).toBeVisible()
		// The empty timeline offers a second one.
		await screen.getByRole('button', { name: 'New entry' }).first().click()
		const sheet = screen.getByRole('dialog', { name: 'New entry' })
		await opened(sheet)
		await choice(sheet, 'Energy').click()
		await sheet.getByRole('textbox', { name: 'Amount (gal)' }).fill('12')
		await sheet.getByRole('textbox', { name: 'Total price' }).fill('40')

		const held = await api(page, { method: 'GET', path: `/api/vehicles/${vehicle.uuid}` })
		await api(page, { method: 'POST', path: `/api/vehicles/${vehicle.uuid}/units`, body: { volume_unit: 'l', convert: ['volume_unit'], updated_at: held.updated_at } })

		await sheet.getByRole('button', { name: 'Save' }).click()
		await expect(sheet).toContainText('The units of this vehicle changed while you had this open. Check the numbers before you save again.')
		await expect(sheet.getByRole('textbox', { name: 'Amount (l)' })).toHaveValue('12')
		await expect(sheet.getByRole('textbox', { name: 'Total price' })).toHaveValue('40')
		const { rows } = await api(page, { method: 'GET', path: `/api/vehicles/${vehicle.uuid}/timeline` })
		expect(rows).toEqual([])
	})
})
