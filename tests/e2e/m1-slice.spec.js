/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { devices, expect, test } from '@playwright/test'

import { add, api, appPage, audit, choice, login, open, opened, removeVehicles, row, settingsPage, tile } from './app.js'

// The plate prefix this file owns (README.md).
const plates = 'E2E-'

// What the create sheet fills in, and what the vehicle screen must then say back. The grouping is
// the session's locale rather than the app's choice (docs/ui.md#languages), and a run
// against a German session would read 148.500.
const starting = '120000'
const recorded = '148 500'
const counter = '148,500 km'

/**
 * The overview, with a fleet or without one. The run's account holds only what the specs make, so
 * the vehicle a test takes away may be its last, and an empty fleet has no "Vehicles" heading.
 *
 * @param {import('@playwright/test').Page} page - the app page
 * @return {import('@playwright/test').Locator} the heading, or the empty state in its place
 */
function overview(page) {
	return page.getByRole('heading', { name: 'Vehicles' }).or(page.getByText('No vehicles yet'))
}

test.beforeEach(async ({ page }) => {
	await login(page)
	await removeVehicles(page, plates)
	// Three tests read the preferences back, so they are reset up front like the vehicles.
	await api(page, {
		method: 'PUT',
		path: '/api/preferences',
		body: { jurisdiction: 'de', dismissed_hints: [], dismissed_logbook_hints: [] },
	})
	await page.goto(appPage)
})

test('a vehicle and a reading of its counter both reach the list', async ({ page }) => {
	const plate = `${plates}${Date.now()}`

	await page.locator('.app-navigation').getByRole('button', { name: 'New vehicle' }).click()
	const sheet = page.getByRole('dialog', { name: 'New vehicle' })
	await sheet.getByRole('textbox', { name: 'Registration plate' }).fill(plate)
	await sheet.getByRole('textbox', { name: 'Manufacturer' }).fill('Toyota')
	await sheet.getByRole('textbox', { name: 'Model' }).fill('Hilux')
	// The one field that is a code on one side and a word on the other (docs/ui.md#languages).
	await sheet.getByRole('combobox', { name: 'Engine' }).click()
	await option(page, 'Diesel').click()
	await sheet.getByRole('textbox', { name: 'Counter reading' }).fill(starting)
	await sheet.getByRole('button', { name: 'Add vehicle' }).click()

	// Adding a vehicle opens it, so the sheet's own answer is the screen that replaces it.
	await expect(page.getByRole('heading', { name: plate })).toBeVisible()

	await page.getByRole('button', { name: 'New entry' }).click()
	const entry = page.getByRole('dialog', { name: 'New entry' })
	// The sheet opens on a trip, which is what a logbook is for; the counter on its own is the
	// escape hatch beside it (docs/ui.md#the-entry-sheet-in-detail).
	await choice(entry, 'Odometer').click()

	// A counter is whole, so `7,2` is a question for the driver rather than a number to round
	// (docs/ui.md#the-entry-sheet-in-detail). The sheet stays open with the value it was given.
	await entry.getByRole('textbox', { name: 'Counter reading' }).fill('7,2')
	await entry.getByRole('button', { name: 'Save' }).click()
	await expect(entry.getByText('That is not a counter reading.')).toBeVisible()

	await entry.getByRole('textbox', { name: 'Counter reading' }).fill(recorded)
	await entry.getByRole('button', { name: 'Try again' }).click()
	await expect(entry).toBeHidden()
	// The KPI, because the timeline row below states the same number.
	await expect(page.locator('.kpis').getByText(counter)).toBeVisible()

	// A reload proves the server kept both; only the overview shows name and counter in one line.
	await page.goto(appPage)
	await expect(row(page, plate)).toContainText('Toyota Hilux')
	await expect(row(page, plate)).toContainText(counter)

	// No screen shows the drivetrain, so the API proves the sheet's word was sent as the code.
	const fleet = await api(page, { method: 'GET', path: '/api/vehicles' })
	expect(fleet.find((/** @type {{plate: string}} */ vehicle) => vehicle.plate === plate)?.engine)
		.toBe('diesel')
})

test('a vehicle made in the sheet takes a first fill-up from its empty timeline', async ({ page }) => {
	const plate = `${plates}first-${Date.now()}`

	await page.locator('.app-navigation').getByRole('button', { name: 'New vehicle' }).click()
	const sheet = page.getByRole('dialog', { name: 'New vehicle' })
	await sheet.getByRole('textbox', { name: 'Registration plate' }).fill(plate)
	await sheet.getByRole('combobox', { name: 'Engine' }).click()
	await option(page, 'Petrol').click()
	await sheet.getByRole('button', { name: 'Add vehicle' }).click()
	await expect(page.getByRole('heading', { name: plate })).toBeVisible()

	// No counter was given, so the timeline is empty and teaches the way to a first row; the sheet
	// asked for the engine only, and the server took the energy from it.
	await page.locator('.timeline').getByRole('button', { name: 'New entry' }).click()
	const entry = page.getByRole('dialog', { name: 'New entry' })
	await choice(entry, 'Energy').click()
	await entry.getByRole('textbox', { name: 'Amount (l)' }).fill('40')
	await entry.getByRole('textbox', { name: 'Total price' }).fill('70,00')
	await entry.getByRole('textbox', { name: 'Counter reading' }).fill(starting)
	await entry.getByRole('button', { name: 'Save' }).click()
	await expect(entry).toBeHidden()

	await expect(tile(page, 'Cost in the period')).toContainText('€70.00')
})

test('a German vehicle is asked once whether it keeps a logbook', async ({ page }) => {
	const switched = `${plates}logbook-on`
	const declined = `${plates}logbook-off`
	await add(page, switched, Number(starting))
	await add(page, declined, Number(starting))
	await page.goto(appPage)

	await question(page, switched).getByRole('button', { name: 'Switch Logbook mode on' }).click()
	await expect(question(page, switched)).toHaveCount(0)
	await page.getByRole('button', { name: `Dismiss the logbook question for ${declined}` }).click()
	await expect(question(page, declined)).toHaveCount(0)

	// Off stays the default: only the vehicle somebody said yes for keeps a logbook.
	const fleet = await api(page, { method: 'GET', path: '/api/vehicles' })
	const mode = (/** @type {string} */ plate) => fleet.find((/** @type {{plate: string}} */ one) => one.plate === plate)?.logbook_mode
	expect(mode(switched)).toBe(true)
	// Never set, so null rather than false.
	expect(mode(declined)).not.toBe(true)

	// Answered for the person, not for this page.
	await page.goto(appPage)
	await expect(row(page, declined)).toBeVisible()
	await expect(question(page, declined)).toHaveCount(0)
})

test('a vehicle is edited from its own screen, and disposing of it takes it off the fleet', async ({ page }) => {
	const plate = `${plates}edit`
	const vehicle = await add(page, plate, Number(starting))
	await page.goto(appPage)
	await open(page, plate)

	await page.getByRole('button', { name: 'Edit vehicle' }).click()
	const sheet = page.getByRole('dialog', { name: 'Edit vehicle' })
	await sheet.getByRole('textbox', { name: 'VIN' }).fill('W0L000051T2123456')
	await sheet.getByLabel('First registration').fill('2019-03-07')

	// The country belongs to the vehicle, not to whoever edits it
	// (docs/ui.md#details-that-decide-whether-it-feels-easy).
	await sheet.getByRole('combobox', { name: 'Country' }).click()
	await option(page, 'Generic').click()

	// A disposal day is a fact about a disposed vehicle and about no other, so the field is not
	// there until the lifecycle says it is.
	await expect(sheet.getByLabel('Disposed on')).toHaveCount(0)
	await sheet.getByRole('combobox', { name: 'Lifecycle' }).click()
	await option(page, 'Disposed of').click()
	await sheet.getByLabel('Disposed on').fill('2026-08-31')

	await sheet.getByRole('button', { name: 'Save', exact: true }).click()
	await expect(sheet).toBeHidden()

	// A disposed vehicle leaves the fleet, and its own screen has to go with it: the shell falls
	// back to the overview rather than leaving a screen with nothing to leave it by (src/App.vue).
	await expect(overview(page)).toBeVisible()
	await expect(row(page, plate)).toHaveCount(0)

	// Four of the twenty writable columns, through the screen and back out of the database. The
	// whole payload is tests/Integration/VehicleTest.php's; this is the path to it.
	const saved = await api(page, { method: 'GET', path: `/api/vehicles/${vehicle.uuid}` })
	expect(saved).toMatchObject({
		vin: 'W0L000051T2123456',
		first_reg: '2019-03-07',
		jurisdiction: 'generic',
		lifecycle: 'disposed',
		disposed_at: '2026-08-31',
	})
})

test('Esc in a date field is the picker\'s, and everywhere else the sheet\'s', async ({ page }) => {
	const plate = `${plates}escape`
	await add(page, plate, Number(starting))
	await page.goto(appPage)
	await open(page, plate)

	await page.getByRole('button', { name: 'Edit vehicle' }).click()
	const sheet = page.getByRole('dialog', { name: 'Edit vehicle' })
	await sheet.getByRole('textbox', { name: 'VIN' }).fill('W0L000051T2123456')

	// The native picker closes on Escape, yet the keydown still reaches the input, one bubble below
	// the sheet's handler. Vitest can neither open the picker nor follow the listener through two
	// layers of `$attrs`. No wait: a closing sheet is gone before `press()` returns
	// (docs/development.md#local-dev-environment).
	await sheet.getByLabel('First registration').press('Escape')
	await expect(sheet).toBeVisible()
	await expect(sheet.getByRole('textbox', { name: 'VIN' })).toHaveValue('W0L000051T2123456')

	// The other half: the key still closes the sheet from the field the caret is usually in, which
	// is the half NcDialog's own handler does not give (docs/development.md).
	await sheet.getByRole('textbox', { name: 'VIN' }).press('Escape')
	await expect(sheet).toBeHidden()
})

test('a stale edit is refused, and the second attempt saves what was typed', async ({ page }) => {
	const plate = `${plates}conflict`
	const vehicle = await add(page, plate, Number(starting))
	await page.goto(appPage)
	await open(page, plate)

	await page.getByRole('button', { name: 'Edit vehicle' }).click()
	const sheet = page.getByRole('dialog', { name: 'Edit vehicle' })
	await sheet.getByRole('textbox', { name: 'Manufacturer' }).fill('Toyota')
	await sheet.getByRole('textbox', { name: 'Colour' }).fill('Blue')

	// Somebody else writes the row the sheet is holding, which moves the token it is checked
	// against (docs/architecture.md#concurrency).
	await bump(page, vehicle.uuid, 'Red')

	await sheet.getByRole('button', { name: 'Save', exact: true }).click()
	await expect(sheet.getByText('This vehicle was changed somewhere else while you had it open.'))
		.toBeVisible()
	// Nothing the user typed is discarded, and the button says what the next click does.
	await expect(sheet.getByRole('textbox', { name: 'Manufacturer' })).toHaveValue('Toyota')
	await expect(sheet.getByRole('button', { name: 'Save anyway' })).toBeVisible()

	// One click reads the vehicle back and writes the typed values onto the fresh token.
	await sheet.getByRole('button', { name: 'Save anyway' }).click()
	await expect(sheet).toBeHidden()

	const saved = await api(page, { method: 'GET', path: `/api/vehicles/${vehicle.uuid}` })
	expect(saved).toMatchObject({ manufacturer: 'Toyota', color: 'Blue' })
})

test('a deleted vehicle comes back from the undo toast', async ({ page }) => {
	const plate = `${plates}undo`
	const vehicle = await add(page, plate, Number(starting))
	await page.goto(appPage)
	await open(page, plate)

	// Nothing asks "are you sure?": the way back is the toast
	// (docs/ui.md#the-entry-sheet-in-detail).
	await page.getByRole('button', { name: 'Edit vehicle' }).click()
	await page.getByRole('dialog', { name: 'Edit vehicle' })
		.getByRole('button', { name: 'Delete vehicle' }).click()

	// The delete takes the sheet and the screen under it away with the vehicle, so the offer has to
	// outlive both - it hangs beside the screens rather than under one (src/App.vue).
	const toast = page.locator('.toast')
	await expect(toast).toContainText(`${plate} was deleted.`)
	await expect(overview(page)).toBeVisible()
	await expect(row(page, plate)).toHaveCount(0)

	// The undo is checked against the token the delete answered with, and no other one is accepted.
	await toast.getByRole('button', { name: 'Undo' }).click()
	// What comes back is still the selected vehicle, so its own screen returns with it.
	await expect(page.getByRole('heading', { name: plate })).toBeVisible()
	await expect(toast).toBeHidden()

	const fleet = await api(page, { method: 'GET', path: '/api/vehicles' })
	expect(fleet.some((/** @type {{uuid: string}} */ one) => one.uuid === vehicle.uuid)).toBe(true)
})

test('the country a new vehicle is kept under is a personal setting', async ({ page }) => {
	// Created while the setting still says Germany, and it keeps that whatever the setting says
	// afterwards.
	const before = await api(page, {
		method: 'POST',
		path: '/api/vehicles',
		body: { plate: `${plates}before` },
	})
	expect(before).toMatchObject({ jurisdiction: 'de', currency: 'EUR' })

	await page.goto(settingsPage)
	const section = page.locator('#nextfleet-settings')
	await section.getByRole('combobox', { name: 'Country' }).click()
	await option(page, 'Generic').click()

	// A personal setting saves as it is changed, so the reload is what says it was stored rather
	// than only shown.
	await page.reload()
	await expect(section).toContainText('Generic')

	// What the screen saved is what VehicleService reads, and the country's own profile is what
	// answers for the units and the currency - the generic one states none (docs/contributing.md).
	const after = await api(page, {
		method: 'POST',
		path: '/api/vehicles',
		body: { plate: `${plates}after` },
	})
	expect(after).toMatchObject({ jurisdiction: 'generic', currency: null })

	const kept = await api(page, { method: 'GET', path: `/api/vehicles/${before.uuid}` })
	expect(kept).toMatchObject({ jurisdiction: 'de', currency: 'EUR' })
})

test('an unfinished vehicle is asked about until the hint is answered', async ({ page, browser }) => {
	const asked = `${plates}hint-one`
	const other = `${plates}hint-two`
	await add(page, asked, Number(starting))
	await add(page, other, Number(starting))
	await page.goto(appPage)

	// Creating a vehicle asks for four fields, so the ones the sheet never asked for are what the
	// overview asks about, by the labels the edit sheet answers them under
	// (docs/ui.md#details-that-decide-whether-it-feels-easy).
	await expect(hint(page, asked)).toContainText('Still missing: VIN, First registration')

	// Every row says "Dismiss", so the one that answers this vehicle is named by its own label.
	await page.getByRole('button', { name: `Dismiss the hint for ${asked}` }).click()
	await expect(hint(page, asked)).toHaveCount(0)

	// The other vehicle is still asked about, which is what makes the reload and the second browser
	// below say "this one was answered" rather than "nothing has rendered yet".
	await page.goto(appPage)
	await expect(hint(page, other)).toBeVisible()
	await expect(hint(page, asked)).toHaveCount(0)

	// A dismissal is kept for the user and not for the browser
	// (docs/ui.md#details-that-decide-whether-it-feels-easy), so a session that has never seen this
	// fleet is the proof it did not go into this page's own storage.
	const elsewhere = await browser.newContext({ baseURL: new URL(page.url()).origin })
	const second = await elsewhere.newPage()
	await login(second)
	await second.goto(appPage)
	await expect(hint(second, other)).toBeVisible()
	await expect(hint(second, asked)).toHaveCount(0)
	await elsewhere.close()
})

test('the screens pass an axe audit', async ({ page }) => {
	const plate = `${plates}axe`
	await add(page, plate, Number(starting))
	await page.goto(appPage)

	await audit(page, 'the overview')

	await page.locator('.app-navigation').getByRole('link', { name: plate }).click()
	await expect(page.getByRole('heading', { name: plate })).toBeVisible()
	await audit(page, 'the vehicle screen')

	// A dialog is where keyboard and screen-reader use breaks first: it has to name itself, take
	// the focus and give it back. NcDialog teleports itself to <body>, so auditing the app's own
	// root would scan the screen behind it and report the sheet as clean without looking at it.
	await page.getByRole('button', { name: 'New entry' }).click()
	await opened(page.getByRole('dialog', { name: 'New entry' }))
	await audit(page, 'the entry sheet', ['#nextfleet', '[role="dialog"]'])
})

// One major: the answer is CSS, one copy of it, and a second run would double the slowest suite.
// Projects other than nc35 filter the tag out (playwright.config.js).
test.describe('at 320 x 640, in the dark', { tag: '@nc35' }, () => {
	test.use({ viewport: { width: 320, height: 640 }, colorScheme: 'dark' })

	test('every screen the app owns passes an axe audit', async ({ page }) => {
		const plate = `${plates}small`
		await add(page, plate, Number(starting))
		await page.goto(appPage)

		// The vehicle was made with the four fields the create sheet asks for, so the hint is on the
		// overview and is audited with it rather than needing a screen of its own.
		await expect(hint(page, plate)).toBeVisible()
		await audit(page, 'the overview')

		await open(page, plate)
		await audit(page, 'the vehicle screen')

		const entry = page.getByRole('dialog', { name: 'New entry' })
		await page.getByRole('button', { name: 'New entry' }).click()
		await opened(entry)
		await audit(page, 'the entry sheet', ['#nextfleet', '[role="dialog"]'])
		await entry.getByRole('button', { name: 'Cancel' }).click()

		// The wide one: twenty fields in one column at this width, and the only sheet with a
		// destructive action in its row.
		const sheet = page.getByRole('dialog', { name: 'Edit vehicle' })
		await page.getByRole('button', { name: 'Edit vehicle' }).click()
		await opened(sheet)
		await audit(page, 'the vehicle sheet', ['#nextfleet', '[role="dialog"]'])
		await sheet.getByRole('button', { name: 'Cancel' }).click()

		// The app's own block on somebody else's page, so the audit is scoped to the block.
		await page.goto(settingsPage)
		const section = page.locator('#nextfleet-settings')
		await expect(section).toContainText('Germany')
		await audit(page, 'the personal settings', ['#nextfleet-settings'])
	})
})

// Every major: whether a list shows over the sheet depends on the server's stylesheets.
test.describe('on a phone', () => {
	// A describe cannot switch browsers, and the device names the one it already is.
	const { defaultBrowserType, ...phone } = devices['Pixel 7']
	test.use(phone)

	/**
	 * Opens the entry sheet on an expense, the type whose category list the report showed hidden.
	 * The list's z-index is set back to vue-select's own 1000, as on a server whose stylesheets do
	 * not lift it; Nextcloud 35's server.css does, and would hide the fault.
	 *
	 * @param {import('@playwright/test').Page} page - the overview
	 * @param {string} plate - the vehicle to open it on
	 * @return {Promise<import('@playwright/test').Locator>} the sheet
	 */
	async function expense(page, plate) {
		await add(page, plate, Number(starting))
		await page.goto(appPage)
		await open(page, plate)
		await page.addStyleTag({ content: '.vs__dropdown-menu { --vs-dropdown-z-index: 1000 !important; }' })
		const sheet = page.getByRole('dialog', { name: 'New entry' })
		await page.getByRole('button', { name: 'New entry' }).click()
		await opened(sheet)
		await choice(sheet, 'Expense').click()
		return sheet
	}

	test('a short list opens over the sheet without the keyboard', async ({ page }) => {
		const sheet = await expense(page, `${plates}phone`)
		const category = sheet.getByRole('combobox', { name: 'Category' })
		// A read-only field takes the tap without opening the keyboard.
		await expect(category).toHaveAttribute('readonly')
		await category.tap()
		// A tap is refused when the sheet covers the option.
		await option(page, 'Toll').tap()
		await expect(sheet.locator('.vs__selected')).toHaveText('Toll')
	})

	test('a list stays on the screen the keyboard leaves', async ({ page }) => {
		const sheet = await expense(page, `${plates}keyboard`)
		// The height an open keyboard leaves: too little below the field, so the list opens above it.
		await page.setViewportSize({ width: 412, height: 420 })
		await sheet.getByRole('combobox', { name: 'Category' }).tap()
		const list = page.getByRole('listbox')
		await expect(list).toBeVisible()
		const box = await list.boundingBox()
		expect(box?.y).toBeGreaterThanOrEqual(0)
		expect((box?.y ?? 0) + (box?.height ?? 0)).toBeLessThanOrEqual(420)
	})
})

/**
 * What the "complete this vehicle" hint asks about one vehicle.
 *
 * @param {import('@playwright/test').Page} page - a page showing the overview
 * @param {string} plate - the label to find it by
 * @return {import('@playwright/test').Locator} the hint's row for that vehicle
 */
function hint(page, plate) {
	return page.locator('.hint__item').filter({ hasText: plate })
}

/**
 * @param {import('@playwright/test').Page} page - the overview
 * @param {string} plate - the vehicle the logbook question is about
 * @return {import('@playwright/test').Locator} its row in the question, if it is asked
 */
function question(page, plate) {
	return page.locator('.hint__ask').filter({ hasText: plate })
}

/**
 * One entry of an open dropdown, found by what it reads rather than by its accessible name: NcSelect
 * splits a label across two elements to highlight what was typed, and the name is then computed with
 * a space in the seam - `Disposed of` is announced as "Dispos ed of".
 *
 * @param {import('@playwright/test').Page} page - a page with a dropdown open
 * @param {string} label - the word on screen (docs/ui.md#languages)
 * @return {import('@playwright/test').Locator} the option
 */
function option(page, label) {
	return page.getByRole('option').filter({ hasText: label })
}

/**
 * The other writer. It reads the vehicle for itself and writes it back, which moves the token every
 * open sheet is still holding the old one of (docs/architecture.md#concurrency).
 *
 * @param {import('@playwright/test').Page} page - a page on a signed-in Nextcloud
 * @param {string} uuid - the vehicle to write
 * @param {string} color - what to write, chosen because no test types into this field twice
 */
async function bump(page, uuid, color) {
	const vehicle = await api(page, { method: 'GET', path: `/api/vehicles/${uuid}` })
	await api(page, {
		method: 'PUT',
		path: `/api/vehicles/${uuid}`,
		body: { updated_at: vehicle.updated_at, color },
	})
}
