/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { flushPromises, shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { ConflictError, OfflineError, RefusedError, UnansweredError, createVehicle, deleteVehicle, getPreferences, getVehicle, listCostCentres, listReminders, recordReading, reminderTemplates, savePreferences, updateEntry, updateVehicle } from '../services/api.js'
import { useVehiclesStore } from '../store/index.js'
import { usePreferencesStore } from '../store/preferences.js'
import { formatDay } from '../utils/dates.js'
import { REGISTRATION_HELP } from '../utils/registration.js'
import BookingRecipients from './BookingRecipients.vue'
import InspectionSticker from './InspectionSticker.vue'
import ReminderRecipients from './ReminderRecipients.vue'
import VehicleGrants from './VehicleGrants.vue'
import VehicleBudgets from './VehicleBudgets.vue'
import VehicleSheet from './VehicleSheet.vue'

// The network is the api client's seam (api.spec.js); the store stays real, since the wiring
// through store.save() is under test. ConflictError is the real class: the sheet tells a refused
// write by its type.
vi.mock('../services/api.js', async (original) => ({
	...await original(),
	createVehicle: vi.fn(),
	deleteVehicle: vi.fn(),
	getPreferences: vi.fn(),
	getVehicle: vi.fn(),
	listCostCentres: vi.fn(),
	listReminders: vi.fn(),
	recordReading: vi.fn(),
	reminderTemplates: vi.fn(),
	savePreferences: vi.fn(),
	updateEntry: vi.fn(),
	updateVehicle: vi.fn(),
}))

/** A vehicle as the server hands it over, every writable column filled in. */
const VEHICLE = {
	uuid: 'v-1',
	updated_at: 1700000000,
	plate: 'B-XY 123',
	display_name: 'Pool van',
	manufacturer: 'Volkswagen',
	model: 'Caddy',
	vehicle_type: 'van',
	eu_category: 'N1',
	body_type: 'BA03',
	engine: 'hybrid',
	energy_types: ['petrol', 'electric'],
	tank_ml: 55000,
	battery_wh: 13600,
	first_reg: '2019-03-07',
	disposed_at: null,
	vin: 'WVWZZZ1KZAW000001',
	odo_unit: 'km',
	purchase_price: 1850000,
	residual_est: 400000,
	currency: 'EUR',
	jurisdiction: 'de',
	lifecycle: 'active',
	retention_months: 120,
	color: 'blue',
	notes: 'two rows of seats',
	may: ['view', 'log', 'edit', 'delete', 'own'],
	// Shared, so that every section of the sheet shows.
	ever_granted: true,
}
/** What a manager holds: everything but the vehicle's existence and its access. */
const MANAGED = { ...VEHICLE, may: ['view', 'log', 'edit', 'delete'] }
/** A vehicle nobody else ever had access to: its owner's alone. */
const SOLO = { ...VEHICLE, ever_granted: false }
/** The owner's cost centres, one archived, and a list of somebody else's the session reads too. */
const CENTRES = [
	{ uuid: 'c-1', user_id: 'owner', code: '4711', name: 'Sales', archived: false, created_at: 1, updated_at: 1 },
	{ uuid: 'c-2', user_id: 'owner', code: null, name: 'Old project', archived: true, created_at: 2, updated_at: 2 },
	{ uuid: 'c-3', user_id: 'boss', code: null, name: 'Pool', archived: false, created_at: 3, updated_at: 3 },
]
/** A vehicle whose owner uses cost centres, with no default yet. */
const CENTRED = { ...VEHICLE, user_id: 'owner', uses_cost_centres: true, cost_centre_uuid: null }
/** The label of the vehicle's choice whether bookings wait for an answer. */
const APPROVAL = 'Bookings need approval'

/**
 * The sheet, mounted and past whatever it reads on the way up.
 *
 * @param {object|null} [vehicle] - the vehicle to edit, or nothing to create one
 * @return {Promise<import('@vue/test-utils').VueWrapper>} the mounted sheet
 */
async function sheet(vehicle = null) {
	const wrapper = shallowMount(VehicleSheet, {
		props: vehicle === null ? {} : { vehicle },
		// shallowMount renders no stub's slots, and every field sits inside the dialog, so that one
		// is rendered. The buttons' labels are their slots, so the stubs render theirs.
		global: {
			renderStubDefaultSlot: true,
			stubs: { NcDialog: { template: '<div><div class="body"><slot /></div><div class="actions"><slot name="actions" /></div></div>' } },
		},
	})
	await flushPromises()

	return wrapper
}

/**
 * One text field, addressed the way a user does: by the label beside it.
 *
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted sheet
 * @param {string} label - the label the field carries
 * @return {any} the field, or undefined when the sheet does not show it
 */
function field(wrapper, label) {
	return wrapper.findAllComponents(NcTextField).find((one) => one.props('label') === label)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted sheet
 * @param {string} label - the label above the dropdown
 * @return {any} the dropdown, or undefined when the sheet does not show it
 */
function dropdown(wrapper, label) {
	return wrapper.findAllComponents(NcSelect).find((/** @type {any} */ one) => one.props('inputLabel') === label)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted sheet
 * @param {string} label - the label beside the switch
 * @return {any} the switch, or undefined when the sheet does not show it
 */
function toggle(wrapper, label) {
	return wrapper.findAllComponents(NcFormBoxSwitch).find((one) => one.props('label') === label)
}

/**
 * The sheet's own button, whatever it says at the moment: the last of the two the dialog's actions
 * hold, because a failed save renames it (docs/ui.md#the-entry-sheet-in-detail).
 *
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted sheet
 * @return {any} the button that writes
 */
function saveButton(wrapper) {
	return wrapper.findAllComponents(NcButton).at(-1)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted sheet
 * @param {string} text - what the button says
 * @return {any} the button, or undefined when the sheet has none saying that
 */
function button(wrapper, text) {
	return wrapper.findAllComponents(NcButton).find((one) => one.text() === text)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted sheet
 * @param {string} name - the event the sheet emits
 * @return {any} what its first emission carried, or undefined when it never came
 */
function emitted(wrapper, name) {
	return wrapper.emitted(name)?.[0][0]
}

/**
 * A day field. It speaks Date rather than the API's `YYYY-MM-DD`.
 *
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted sheet
 * @param {string} label - the label beside the picker
 * @return {any} the picker, or undefined when the sheet does not show it
 */
function day(wrapper, label) {
	return wrapper.findAllComponents(NcDateTimePickerNative).find((one) => one.props('label') === label)
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted sheet
 * @return {string[]} the headings of the sheet's sections, top to bottom
 */
function headings(wrapper) {
	return wrapper.findAll('.body section > h3').map((one) => one.text())
}

/**
 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted sheet
 * @param {string} heading - what the section's heading says
 * @return {any} the section, which fails every find when the sheet does not show it
 */
function section(wrapper, heading) {
	return wrapper.findAll('.body section').find((one) => one.find('h3').text() === heading) ?? wrapper.find('.no-such-section')
}

/**
 * @param {any} part - a section of the sheet
 * @return {string[]} the labels of the fields, dropdowns, date fields and switches in it, top to bottom
 */
function labels(part) {
	return part.findAll('*')
		// A dropdown's `label` names the option key; its words are the input label, which a stub
		// renders as an attribute in lower case.
		.map((/** @type {any} */ one) => one.attributes('inputlabel') ?? one.attributes('label'))
		.filter(Boolean)
}

/** @return {import('../services/api.types.js').Settings} the settings of an owner whose locale is en_US */
function american() {
	return {
		preferences: { jurisdiction: 'generic', odo_unit: 'mi', volume_unit: 'us_gal', gas_unit: 'kg', consumption_unit: 'mpg_us', dismissed_hints: [], dismissed_logbook_hints: [], reclaim_vat: false, kpi_period: 'last-12', figure_units: 'mine', grid_factor: null, inbox_folder: null },
		jurisdictions: [{ key: 'generic', name: 'Generic', logbook_export: false, mileage_claim: false, logbook_rules: false, grid_factor: null }],
	}
}

beforeEach(() => {
	setActivePinia(createPinia())
	vi.resetAllMocks()
	vi.mocked(getPreferences).mockResolvedValue({
		preferences: { jurisdiction: 'de', odo_unit: 'km', volume_unit: 'l', gas_unit: 'kg', consumption_unit: 'l_100km', dismissed_hints: [], dismissed_logbook_hints: [], reclaim_vat: false, kpi_period: 'last-12', figure_units: 'mine', grid_factor: null, inbox_folder: null },
		jurisdictions: [{ key: 'de', name: 'Germany', logbook_export: true, mileage_claim: true, logbook_rules: true, grid_factor: null }, { key: 'generic', name: 'Generic', logbook_export: false, mileage_claim: false, logbook_rules: false, grid_factor: null }],
	})
	// No inspection unless a case asks for one (the HU/AU cases below).
	vi.mocked(reminderTemplates).mockResolvedValue([])
	vi.mocked(listReminders).mockResolvedValue([])
	vi.mocked(createVehicle).mockImplementation(async (fields) => ({ ...fields, uuid: 'v-new', updated_at: 1 }))
	vi.mocked(updateVehicle).mockImplementation(async (vehicle) => ({ ...vehicle, updated_at: 1700000900 }))
	// The delete advances the token, and the one it answers with is the only one the undo is
	// accepted with (docs/architecture.md#concurrency).
	vi.mocked(deleteVehicle).mockImplementation(async (vehicle) => ({ ...vehicle, updated_at: 1700000800 }))
	// The server's answer, whole: `origin` and `flagged` are its own and never a field the sheet
	// fills in (src/services/api.js).
	vi.mocked(recordReading).mockResolvedValue({
		uuid: 'r-1',
		read_at: 1700000000,
		read_at_off: 60,
		value: 148320,
		origin: 'observed',
		flagged: false,
		kind: 'reading',
		counter: 'main',
		updated_at: 1700000000,
	})
})

describe('the vehicle sheet, importing', () => {
	it('asks for an import from a file', async () => {
		const wrapper = await sheet(MANAGED)

		await button(wrapper, 'Import from a file…').vm.$emit('click')

		expect(wrapper.emitted('import')).toHaveLength(1)
	})

	it('holds the import while the sheet has changes', async () => {
		const wrapper = await sheet(MANAGED)

		await field(wrapper, 'Colour').vm.$emit('update:modelValue', 'red')

		expect(button(wrapper, 'Import from a file…').props('disabled')).toBe(true)
		expect(wrapper.text()).toContain('Save or cancel your changes first.')

		await field(wrapper, 'Colour').vm.$emit('update:modelValue', 'blue')
		expect(button(wrapper, 'Import from a file…').props('disabled')).toBe(false)
	})

	/** The owner's alone, in a sheet of its own (src/components/UnitSheet.vue). */
	it('offers the owner to change the units', async () => {
		const wrapper = await sheet(VEHICLE)

		await button(wrapper, 'Change units…').vm.$emit('click')

		expect(wrapper.emitted('units')).toHaveLength(1)
		expect(button(await sheet(MANAGED), 'Change units…')).toBeUndefined()
		expect(button(await sheet(), 'Change units…')).toBeUndefined()
	})

	it('offers no import to a disposed vehicle, nor while creating one', async () => {
		expect(button(await sheet({ ...VEHICLE, lifecycle: 'disposed' }), 'Import from a file…')).toBeUndefined()
		expect(button(await sheet(), 'Import from a file…')).toBeUndefined()
	})
})

describe('the vehicle sheet, its sections', () => {
	it('puts a shared vehicle under four headings, in order', async () => {
		const wrapper = await sheet(VEHICLE)

		expect(headings(wrapper)).toEqual(['Vehicle', 'Costs', 'Access', 'Bookings'])
	})

	it('keeps the costs apart from the vehicle', async () => {
		const wrapper = await sheet(VEHICLE)

		expect(labels(section(wrapper, 'Costs')))
			.toEqual(['Purchase price', 'Residual value', 'Currency', 'Drivers and viewers see costs'])
		expect(labels(section(wrapper, 'Vehicle'))).not.toContain('Purchase price')
		expect(labels(section(wrapper, 'Vehicle')).slice(-3)).toEqual(['Lifecycle', 'Colour', 'Notes'])
	})

	it('holds the access list under Access, and the booking rules under Bookings', async () => {
		const wrapper = await sheet(VEHICLE)

		expect(section(wrapper, 'Access').findComponent(VehicleGrants).exists()).toBe(true)
		expect(labels(section(wrapper, 'Bookings'))).toEqual(['Bookings need approval'])
		expect(section(wrapper, 'Bookings').findComponent(BookingRecipients).exists()).toBe(true)
	})

	/** Freelancers first (docs/adr/0012-nextfleet-also-serves-a-small-fleet.md). */
	it('shows a vehicle only its owner uses no fleet setting, and still the way to share it', async () => {
		const wrapper = await sheet({ ...SOLO, costs_shared: false, booking_approval: true, booking_approval_rule: 'always', booking_notices: ['returned'] })

		expect(headings(wrapper)).toEqual(['Vehicle', 'Costs', 'Access'])
		expect(toggle(wrapper, 'Drivers and viewers see costs')).toBeUndefined()
		expect(dropdown(wrapper, APPROVAL)).toBeUndefined()
		expect(wrapper.findComponent(BookingRecipients).exists()).toBe(false)
		expect(section(wrapper, 'Access').findComponent(VehicleGrants).exists()).toBe(true)

		// A hidden setting keeps its value.
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()
		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ costs_shared: false, booking_approval_rule: 'always', booking_notices: ['returned'] }))
	})

	it('shows its booking rules once the first grant made the vehicle shared', async () => {
		const wrapper = await sheet(SOLO)

		await wrapper.setProps({ vehicle: VEHICLE })

		expect(headings(wrapper)).toEqual(['Vehicle', 'Costs', 'Access', 'Bookings'])
	})

	/** Access and the booking rules are the owner's alone. */
	it('shows a manager the vehicle and its costs only', async () => {
		const wrapper = await sheet(MANAGED)

		expect(headings(wrapper)).toEqual(['Vehicle', 'Costs'])
	})

	it('has no headings while creating', async () => {
		const wrapper = await sheet()

		expect(headings(wrapper)).toEqual([])
	})

	/** A switch says what it does, not only what it is called. */
	it('says beside each switch what it does', async () => {
		const wrapper = await sheet({ ...VEHICLE, eu_category: 'N3' })

		const switches = wrapper.findAllComponents(NcFormBoxSwitch)
		expect(switches.map((one) => one.props('label'))).toEqual([
			'Off-road vehicle (G)',
			'Also counts engine hours',
			'Logbook mode',
			'Drivers and viewers see costs',
		])
		for (const one of switches) {
			expect(one.props('description'), one.props('label')).toBeTruthy()
		}
	})
})

describe('the vehicle sheet, editing', () => {
	/** A sheet that bound `:open` without a listener would swallow NcDialog's `Esc` silently. */
	it('closes when the dialog reports itself closed', async () => {
		const wrapper = await sheet(VEHICLE)

		await wrapper.findComponent(NcDialog).vm.$emit('update:open', false)

		expect(wrapper.emitted('close')?.length).toBe(1)
	})

	it('closes when Esc is pressed in a field', async () => {
		const wrapper = await sheet(VEHICLE)

		await wrapper.find('.sheet').trigger('keydown.esc')

		expect(wrapper.emitted('close')?.length).toBe(1)
	})

	it('stays open when Esc is pressed in a date field', async () => {
		const wrapper = await sheet({ ...VEHICLE, lifecycle: 'disposed', disposed_at: '2025-06-30' })

		await day(wrapper, 'First registration').trigger('keydown.esc')
		await day(wrapper, 'Disposed on').trigger('keydown.esc')

		expect(wrapper.emitted('close')).toBeUndefined()
	})

	/** A picker left open over a write in flight would collect a day the save went without. */
	it('takes no more input while a save is in flight', async () => {
		/** @type {(vehicle: any) => void} */
		let settle = () => {}
		vi.mocked(updateVehicle).mockReturnValue(new Promise((resolve) => {
			settle = resolve
		}))
		const wrapper = await sheet({ ...VEHICLE, lifecycle: 'disposed', disposed_at: '2025-06-30' })

		await saveButton(wrapper).vm.$emit('click')

		// The picker declares no `disabled` prop of its own, so the attribute travels through its
		// `$attrs` to the real input the way every other attribute on it does.
		expect(day(wrapper, 'First registration').attributes('disabled')).toBeDefined()
		expect(day(wrapper, 'Disposed on').attributes('disabled')).toBeDefined()
		expect(field(wrapper, 'VIN').props('disabled')).toBe(true)

		settle({ ...VEHICLE, updated_at: 1700000900 })
		await flushPromises()
	})

	/**
	 * Everything prefilled, including what the create sheet never asked
	 * (docs/ui.md#details-that-decide-whether-it-feels-easy).
	 */
	it('shows the vehicle it was given', async () => {
		const wrapper = await sheet(VEHICLE)

		expect(field(wrapper, 'Registration plate').props('modelValue')).toBe('B-XY 123')
		expect(field(wrapper, 'Display name').props('modelValue')).toBe('Pool van')
		expect(field(wrapper, 'VIN').props('modelValue')).toBe('WVWZZZ1KZAW000001')
		expect(formatDay(day(wrapper, 'First registration').props('modelValue'))).toBe('2019-03-07')
		expect(field(wrapper, 'Tank size (l)').props('modelValue')).toBe('55')
		expect(field(wrapper, 'Battery capacity (kWh)').props('modelValue')).toBe('13.6')
		expect(field(wrapper, 'Purchase price').props('modelValue')).toBe('18500')
		expect(dropdown(wrapper, 'Vehicle type').props('modelValue').id).toBe('van')
		expect(dropdown(wrapper, 'Energy types').props('modelValue').map((/** @type {{id: string}} */ o) => o.id))
			.toEqual(['petrol', 'electric'])
		expect(dropdown(wrapper, 'Lifecycle').props('modelValue').id).toBe('active')
	})

	it('does not offer the retention period and keeps the stored one', async () => {
		const wrapper = await sheet(VEHICLE)

		expect(field(wrapper, 'Retention (months)')).toBeUndefined()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ retention_months: 120 }))
	})

	it('writes every writable column back under the token it read', async () => {
		const wrapper = await sheet(VEHICLE)

		await field(wrapper, 'Registration plate').vm.$emit('update:modelValue', 'B-XY 999')
		await field(wrapper, 'Display name').vm.$emit('update:modelValue', 'Spare van')
		await field(wrapper, 'Colour').vm.$emit('update:modelValue', '')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({
			uuid: 'v-1',
			updated_at: 1700000000,
			plate: 'B-XY 999',
			display_name: 'Spare van',
			manufacturer: 'Volkswagen',
			model: 'Caddy',
			vehicle_type: 'van',
			eu_category: 'N1',
			body_type: 'BA03',
			engine: 'hybrid',
			energy_types: ['petrol', 'electric'],
			tank_ml: 55000,
			battery_wh: 13600,
			first_reg: '2019-03-07',
			disposed_at: '',
			vin: 'WVWZZZ1KZAW000001',
			odo_unit: 'km',
			purchase_price: 1850000,
			residual_est: 400000,
			currency: 'EUR',
			jurisdiction: 'de',
			logbook_mode: false,
			lifecycle: 'active',
			color: '',
			notes: 'two rows of seats',
		}))
		expect(emitted(wrapper, 'saved').updated_at).toBe(1700000900)
	})

	/** A new entry takes it (docs/api.md#cost-centres). */
	it('offers the owner\'s live cost centres as the default of new entries', async () => {
		vi.mocked(listCostCentres).mockResolvedValue(CENTRES)
		const wrapper = await sheet(CENTRED)

		const chooser = dropdown(wrapper, 'Default cost centre')
		expect(labels(section(wrapper, 'Costs'))).toContain('Default cost centre')
		expect(chooser.props('options').map((/** @type {any} */ one) => one.label)).toEqual(['4711 Sales'])
		await chooser.vm.$emit('update:modelValue', chooser.props('options')[0])
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ cost_centre_uuid: 'c-1' }))
	})

	it('keeps an archived default on offer, and clears it to none', async () => {
		vi.mocked(listCostCentres).mockResolvedValue(CENTRES)
		const wrapper = await sheet({ ...CENTRED, cost_centre_uuid: 'c-2' })

		const chooser = dropdown(wrapper, 'Default cost centre')
		expect(chooser.props('modelValue').label).toBe('Old project (archived)')
		await chooser.vm.$emit('update:modelValue', null)
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ cost_centre_uuid: null }))
	})

	/** Whoever sees the vehicle's costs sees its budgets; the list saves on each change. */
	it('shows the budgets in Costs where the owner uses them and the reader sees the costs', async () => {
		vi.mocked(listCostCentres).mockResolvedValue(CENTRES)
		const budgeted = { ...CENTRED, may: [...CENTRED.may, 'costs'] }
		const wrapper = await sheet(budgeted)

		expect(section(wrapper, 'Costs').findComponent(VehicleBudgets).props('vehicle')).toEqual(budgeted)
	})

	it('shows no budgets where the owner does not use them', async () => {
		const wrapper = await sheet({ ...CENTRED, may: [...CENTRED.may, 'costs'], uses_cost_centres: false })

		expect(wrapper.findComponent(VehicleBudgets).exists()).toBe(false)
	})

	it('shows no budgets to a reader the costs are kept from', async () => {
		vi.mocked(listCostCentres).mockResolvedValue(CENTRES)
		const wrapper = await sheet(CENTRED)

		expect(wrapper.findComponent(VehicleBudgets).exists()).toBe(false)
	})

	/** Freelancers first (docs/adr/0012-nextfleet-also-serves-a-small-fleet.md). */
	it('asks for no default where the owner does not use cost centres, and sends it back as read', async () => {
		const wrapper = await sheet({ ...CENTRED, uses_cost_centres: false, cost_centre_uuid: 'c-1' })

		expect(dropdown(wrapper, 'Default cost centre')).toBeUndefined()
		expect(listCostCentres).not.toHaveBeenCalled()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ cost_centre_uuid: 'c-1' }))
	})

	it('sends the default back as read when the list cannot be read', async () => {
		vi.mocked(listCostCentres).mockRejectedValue(new Error('offline'))
		const wrapper = await sheet({ ...CENTRED, cost_centre_uuid: 'c-1' })

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ cost_centre_uuid: 'c-1' }))
	})

	/** Whether drivers and viewers see the costs is the owner's to say (docs/user/access.md). */
	it('lets the owner keep the costs from drivers and viewers', async () => {
		const wrapper = await sheet({ ...VEHICLE, costs_shared: true })

		expect(toggle(wrapper, 'Drivers and viewers see costs')?.props('modelValue')).toBe(true)
		await toggle(wrapper, 'Drivers and viewers see costs').vm.$emit('update:modelValue', false)
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ costs_shared: false }))
	})

	/** A manager's save sends the switch back as it was read, which the server lets through. */
	it('does not offer the switch to a manager, and sends it back as it was', async () => {
		const wrapper = await sheet({ ...MANAGED, costs_shared: false })

		expect(toggle(wrapper, 'Drivers and viewers see costs')).toBeUndefined()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ costs_shared: false }))
	})

	/** Whether a booking waits for an answer is the owner's to say too (docs/user/access.md). */
	it('lets the owner make bookings wait for approval, and not a manager', async () => {
		const owned = await sheet({ ...VEHICLE, booking_approval: false, booking_approval_rule: 'default' })

		expect(dropdown(owned, APPROVAL).props('modelValue').id).toBe('default')
		await dropdown(owned, APPROVAL).vm.$emit('update:modelValue', { id: 'always', label: 'Always' })
		await saveButton(owned).vm.$emit('click')
		await flushPromises()
		expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({ booking_approval_rule: 'always' }))

		// A new choice is a change like any other: the import waits for it.
		const touched = await sheet({ ...VEHICLE, booking_approval_rule: 'default' })
		await dropdown(touched, APPROVAL).vm.$emit('update:modelValue', { id: 'never', label: 'Never' })
		expect(button(touched, 'Import from a file…').props('disabled')).toBe(true)

		const managed = await sheet({ ...MANAGED, booking_approval: true, booking_approval_rule: 'always' })
		expect(dropdown(managed, APPROVAL)).toBeUndefined()
		await saveButton(managed).vm.$emit('click')
		await flushPromises()
		expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({ booking_approval_rule: 'always' }))
	})

	/**
	 * The first choice names what the owner's default makes of it now. Until the settings read brings
	 * the default, or when it fails, the vehicle or the app's settings say it (the fixture sends none).
	 */
	it('says what "as for all my vehicles" means now, and where to change it', async () => {
		const follows = await sheet({ ...VEHICLE, booking_approval: true, booking_approval_rule: 'default' })
		expect(dropdown(follows, APPROVAL).props('options').map((/** @type {any} */ one) => one.label))
			.toEqual(['As for all my vehicles (now: on)', 'Always', 'Never'])
		expect(section(follows, 'Bookings').find('a').attributes('href')).toContain('/settings/user/additional')

		// A pinned vehicle says nothing of the default; the settings the app holds do, off until read.
		const pinned = await sheet({ ...VEHICLE, booking_approval: true, booking_approval_rule: 'always' })
		expect(dropdown(pinned, APPROVAL).props('options')[0].label).toBe('As for all my vehicles (now: off)')
	})

	/** The default may have changed in Settings in another tab since the app read it: the sheet reads it again. */
	it('says what "as for all my vehicles" means by the settings it reads on opening', async () => {
		const settings = await getPreferences()
		vi.mocked(getPreferences).mockResolvedValue({ ...settings, preferences: { ...settings.preferences, booking_approval: true } })

		const pinned = await sheet({ ...VEHICLE, booking_approval: false, booking_approval_rule: 'never' })
		expect(dropdown(pinned, APPROVAL).props('options')[0].label).toBe('As for all my vehicles (now: on)')
		await dropdown(pinned, APPROVAL).vm.$emit('update:modelValue', { id: 'default', label: 'As for all my vehicles (now: on)' })
		expect(/** @type {any} */ (pinned.findComponent(VehicleGrants)).props('approval')).toBe(true)

		const follows = await sheet({ ...VEHICLE, booking_approval: false, booking_approval_rule: 'default' })
		expect(dropdown(follows, APPROVAL).props('options')[0].label).toBe('As for all my vehicles (now: on)')
		expect(/** @type {any} */ (follows.findComponent(VehicleGrants)).props('approval')).toBe(true)

		// Switched off, the same: the vehicle that still says on is older than the read.
		vi.mocked(getPreferences).mockResolvedValue({ ...settings, preferences: { ...settings.preferences, booking_approval: false } })
		const stale = await sheet({ ...VEHICLE, booking_approval: true, booking_approval_rule: 'default' })
		expect(dropdown(stale, APPROVAL).props('options')[0].label).toBe('As for all my vehicles (now: off)')
		expect(/** @type {any} */ (stale.findComponent(VehicleGrants)).props('approval')).toBe(false)
	})

	/** The sheet stays open with its edits; the link is set apart from its sentence as the sheet's other links are. */
	it('opens the settings in a new tab', async () => {
		const wrapper = await sheet({ ...VEHICLE, booking_approval: true, booking_approval_rule: 'default' })
		const link = section(wrapper, 'Bookings').find('a')

		expect(link.attributes()).toEqual(expect.objectContaining({ target: '_blank', rel: 'noopener noreferrer', class: 'sheet__help' }))
	})

	/** The access list offers Take it now by the choice as it stands in the sheet, saved or not. */
	it('tells the access list whether approval applies, by the choice not yet saved', async () => {
		const wrapper = await sheet({ ...VEHICLE, booking_approval: true, booking_approval_rule: 'default' })
		const grants = () => /** @type {any} */ (wrapper.findComponent(VehicleGrants))
		expect(grants().props('approval')).toBe(true)

		await dropdown(wrapper, APPROVAL).vm.$emit('update:modelValue', { id: 'never', label: 'Never' })
		expect(grants().props('approval')).toBe(false)

		await dropdown(wrapper, APPROVAL).vm.$emit('update:modelValue', { id: 'always', label: 'Always' })
		expect(grants().props('approval')).toBe(true)
	})

	/** Who hears of bookings is the owner's to say; the events are a vehicle column, saved with it. */
	it('lets the owner tick the booking events the list hears', async () => {
		const wrapper = await sheet({ ...VEHICLE, booking_notices: ['booked'] })
		const section = /** @type {any} */ (wrapper.findComponent(BookingRecipients))

		expect(section.props('vehicle')).toBe('v-1')
		expect(section.props('events')).toEqual(['booked'])
		await section.vm.$emit('update:events', ['booked', 'returned'])
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ booking_notices: ['booked', 'returned'] }))
	})

	/** As with the cost switch, a manager's save sends the events back as read. */
	it('does not offer the booking notices to a manager, and sends them back as they were', async () => {
		const wrapper = await sheet({ ...MANAGED, booking_notices: ['returned'] })

		expect(wrapper.findComponent(BookingRecipients).exists()).toBe(false)
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ booking_notices: ['returned'] }))
	})

	/** The recipients are written on each pick; the cadence is a vehicle column, saved with it. */
	it('saves the reminder mail cadence the recipients section hands it', async () => {
		const wrapper = await sheet({ ...VEHICLE, reminder_mail: 'daily' })
		const section = /** @type {any} */ (wrapper.findComponent(ReminderRecipients))

		expect(section.props('vehicle')).toBe('v-1')
		expect(section.props('cadence')).toBe('daily')
		await section.vm.$emit('update:cadence', 'monthly')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ reminder_mail: 'monthly' }))
	})

	/** The section shows by `may`, not by a refused read. */
	it('has no recipients section for someone who may not edit the vehicle', async () => {
		const wrapper = await sheet({ ...VEHICLE, may: ['view', 'log'] })

		expect(wrapper.findComponent(ReminderRecipients).exists()).toBe(false)
	})

	it('has no recipients section while creating', async () => {
		const wrapper = await sheet()

		expect(wrapper.findComponent(ReminderRecipients).exists()).toBe(false)
		expect(wrapper.findComponent(VehicleGrants).exists()).toBe(false)
	})

	/** A revoke prunes the recipients server side; the cadence is the sheet's and survives. */
	it('reads the recipients again once a grant was revoked', async () => {
		const wrapper = await sheet(VEHICLE)
		const before = wrapper.findComponent(ReminderRecipients).vm
		await /** @type {any} */ (wrapper.findComponent(ReminderRecipients)).vm.$emit('update:cadence', 'monthly')

		const grants = /** @type {any} */ (wrapper.findComponent(VehicleGrants))
		expect(grants.props('vehicle')).toMatchObject({ uuid: 'v-1' })
		await grants.vm.$emit('revoked')

		const after = /** @type {any} */ (wrapper.findComponent(ReminderRecipients))
		expect(after.vm).not.toBe(before)
		expect(after.props('cadence')).toBe('monthly')
	})

	it('reads the vehicle back once its first grant went through', async () => {
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...VEHICLE, ever_granted: true }))
		const wrapper = await sheet({ ...VEHICLE, ever_granted: false })

		await /** @type {any} */ (wrapper.findComponent(VehicleGrants)).vm.$emit('granted')
		await flushPromises()
		expect(getVehicle).toHaveBeenCalledWith('v-1')

		vi.mocked(getVehicle).mockClear()
		await wrapper.setProps({ vehicle: { ...VEHICLE, ever_granted: true } })
		await /** @type {any} */ (wrapper.findComponent(VehicleGrants)).vm.$emit('granted')
		expect(getVehicle).not.toHaveBeenCalled()
	})

	describe('its EU category', () => {
		/**
		 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted sheet
		 * @return {any} the category dropdown
		 */
		function category(wrapper) {
			return dropdown(wrapper, 'EU vehicle category')
		}

		/**
		 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted sheet
		 * @param {string} code - the category to pick, as the dropdown offers it
		 */
		async function pick(wrapper, code) {
			await category(wrapper).vm.$emit('update:modelValue', category(wrapper).props('options').find((/** @type {any} */ one) => one.id === code))
		}

		it('shows the category apart from its off-road suffix', async () => {
			const wrapper = await sheet({ ...VEHICLE, eu_category: 'N1G' })

			expect(category(wrapper).props('modelValue').id).toBe('N1')
			expect(toggle(wrapper, 'Off-road vehicle (G)').props('modelValue')).toBe(true)
		})

		it('offers what the vehicle type most likely is first, and a header picks nothing', async () => {
			const wrapper = await sheet(VEHICLE)
			const options = category(wrapper).props('options')

			expect(options[0]).toMatchObject({ header: true, label: 'Goods vehicles' })
			expect(options[1]).toMatchObject({ id: 'N1', label: 'Light goods vehicle, up to 3.5 t (N1)' })
			expect(category(wrapper).props('selectable')(options[0])).toBe(false)
			expect(category(wrapper).props('selectable')(options[1])).toBe(true)
		})

		it('finds a category by its words or its code', async () => {
			const wrapper = await sheet(VEHICLE)
			const options = category(wrapper).props('options')

			expect(category(wrapper).props('filter')(options, 'sidE-car').map((/** @type {any} */ one) => one.id))
				.toEqual(['light', 'L4e'])
			expect(category(wrapper).props('filter')(options, 'o4').map((/** @type {any} */ one) => one.id))
				.toEqual(['trailers', 'O4'])
		})

		it('names where to find it and links to every code', async () => {
			const wrapper = await sheet(VEHICLE)
			const help = wrapper.find('a.sheet__help')

			expect(help.text()).toBe('Field J on the registration certificate')
			expect(help.attributes('href')).toBe(REGISTRATION_HELP)
			expect(help.attributes('target')).toBe('_blank')
		})

		it.each([
			['M1', 'car', 'km'],
			['O3', 'trailer', 'km'],
			['T1a', 'tractor', 'h'],
		])('takes %s for a %s, counted in %s', async (code, type, unit) => {
			const wrapper = await sheet({ ...VEHICLE, odo_value: null })

			await pick(wrapper, code)

			expect(dropdown(wrapper, 'Vehicle type').props('modelValue').id).toBe(type)
			expect(dropdown(wrapper, 'Counter unit').props('modelValue').id).toBe(unit)
		})

		/** The unit was chosen with the type; a category that agrees with the type leaves both. */
		it('keeps the unit of a tractor counted in kilometres when given a tractor category', async () => {
			const wrapper = await sheet({ ...VEHICLE, vehicle_type: 'tractor', odo_unit: 'km', odo_value: null })

			await pick(wrapper, 'T1b')

			expect(dropdown(wrapper, 'Counter unit').props('modelValue').id).toBe('km')
		})

		/** Nothing flows back from the vehicle type to the category. */
		it('leaves the vehicle type alone where the category does not decide it', async () => {
			const wrapper = await sheet(VEHICLE)

			await pick(wrapper, 'L5e')
			expect(dropdown(wrapper, 'Vehicle type').props('modelValue').id).toBe('van')
			await dropdown(wrapper, 'Vehicle type').vm.$emit('update:modelValue', { id: 'truck', label: 'Truck' })

			expect(dropdown(wrapper, 'Vehicle type').props('modelValue').id).toBe('truck')
			expect(category(wrapper).props('modelValue').id).toBe('L5e')
		})

		it('offers the off-road switch for cars, buses and goods vehicles only', async () => {
			const wrapper = await sheet(VEHICLE)

			expect(toggle(wrapper, 'Off-road vehicle (G)')).toBeDefined()
			await pick(wrapper, 'O2')
			expect(toggle(wrapper, 'Off-road vehicle (G)')).toBeUndefined()
			await category(wrapper).vm.$emit('update:modelValue', null)
			expect(toggle(wrapper, 'Off-road vehicle (G)')).toBeUndefined()
		})

		it('saves the code with its suffix, and an emptied one as nothing', async () => {
			const wrapper = await sheet(VEHICLE)

			await pick(wrapper, 'N3')
			await toggle(wrapper, 'Off-road vehicle (G)').vm.$emit('update:modelValue', true)
			await saveButton(wrapper).vm.$emit('click')
			await flushPromises()
			expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({ eu_category: 'N3G' }))

			await category(wrapper).vm.$emit('update:modelValue', null)
			await saveButton(wrapper).vm.$emit('click')
			await flushPromises()
			expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({ eu_category: '' }))
		})

		/** A switch nobody sees holds nothing: it comes back off. */
		it('drops the suffix with a category that cannot carry it', async () => {
			const wrapper = await sheet({ ...VEHICLE, eu_category: 'N1G' })

			await pick(wrapper, 'O2')
			await saveButton(wrapper).vm.$emit('click')
			await flushPromises()
			expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({ eu_category: 'O2' }))

			await pick(wrapper, 'M1')
			expect(toggle(wrapper, 'Off-road vehicle (G)').props('modelValue')).toBe(false)
		})

		it('counts as a change the import waits for', async () => {
			const wrapper = await sheet(MANAGED)

			await toggle(wrapper, 'Off-road vehicle (G)').vm.$emit('update:modelValue', true)

			expect(button(wrapper, 'Import from a file…').props('disabled')).toBe(true)
		})
	})

	describe('its EU body type', () => {
		/**
		 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted sheet
		 * @return {any} the body type dropdown
		 */
		function body(wrapper) {
			return dropdown(wrapper, 'EU body type')
		}

		/**
		 * @param {import('@vue/test-utils').VueWrapper} wrapper - the mounted sheet
		 * @return {any} the add-on dropdown, if offered
		 */
		function addOn(wrapper) {
			return dropdown(wrapper, 'Body add-on')
		}

		/**
		 * @param {any} select - a dropdown of the sheet
		 * @param {string} id - the option to pick
		 */
		async function pick(select, id) {
			await select.vm.$emit('update:modelValue', select.props('options').find((/** @type {any} */ one) => one.id === id))
		}

		it('shows the body code apart from its add-on', async () => {
			const wrapper = await sheet(VEHICLE)

			expect(body(wrapper).props('modelValue')).toMatchObject({ id: 'BA', label: 'Lorry (BA)' })
			expect(addOn(wrapper).props('modelValue')).toMatchObject({ id: '03', label: 'Box body (03)' })
		})

		it('finds an add-on as it finds a category', async () => {
			const wrapper = await sheet(VEHICLE)

			expect(addOn(wrapper).props('filter')).toBe(dropdown(wrapper, 'EU vehicle category').props('filter'))
		})

		it('offers what fits the category, and a header picks nothing', async () => {
			const wrapper = await sheet(VEHICLE)
			const options = body(wrapper).props('options')

			expect(options.filter((/** @type {any} */ one) => !one.header).map((/** @type {any} */ one) => one.id))
				.toEqual(['BA', 'BB', 'BC', 'BD', 'BE', 'BX', 'SB', 'SG'])
			expect(body(wrapper).props('selectable')(options[0])).toBe(false)
			expect(body(wrapper).props('filter')(options, 'pick-up').map((/** @type {any} */ one) => one.id))
				.toEqual(['B', 'BE'])
		})

		it.each([['L3e'], ['T1a'], ['R2b'], ['S1a']])('is closed to a vehicle of category %s', async (code) => {
			const wrapper = await sheet(VEHICLE)

			await pick(dropdown(wrapper, 'EU vehicle category'), code)

			expect(body(wrapper).props('disabled')).toBe(true)
			expect(body(wrapper).props('modelValue')).toBeNull()
		})

		it('is closed until a category is chosen', async () => {
			const wrapper = await sheet({ ...VEHICLE, eu_category: null, body_type: null })

			expect(body(wrapper).props('disabled')).toBe(true)
			expect(addOn(wrapper)).toBeUndefined()
		})

		it('stays where the new category takes it, and goes where it does not', async () => {
			const wrapper = await sheet(VEHICLE)

			await pick(dropdown(wrapper, 'EU vehicle category'), 'N3')
			expect(body(wrapper).props('modelValue').id).toBe('BA')
			expect(addOn(wrapper).props('modelValue').id).toBe('03')

			await pick(dropdown(wrapper, 'EU vehicle category'), 'M1')
			expect(body(wrapper).props('modelValue')).toBeNull()
			expect(addOn(wrapper)).toBeUndefined()
		})

		/** The off-road switch is part of the category: SM is for off-road goods vehicles only. */
		it('goes when the off-road switch takes away what it fits', async () => {
			const wrapper = await sheet({ ...VEHICLE, eu_category: 'N2G', body_type: 'SM' })

			await toggle(wrapper, 'Off-road vehicle (G)').vm.$emit('update:modelValue', false)

			expect(body(wrapper).props('modelValue')).toBeNull()
		})

		it('offers the add-on only after a code that takes one', async () => {
			const wrapper = await sheet(VEHICLE)

			await pick(body(wrapper), 'BB')
			expect(addOn(wrapper)).toBeUndefined()

			await pick(body(wrapper), 'BX')
			expect(addOn(wrapper).props('modelValue')).toBeNull()
			expect(addOn(wrapper).props('options').at(-1)).toEqual({ id: '99', label: 'Bodywork not included in this list (99)' })
		})

		it('saves the code with its add-on, and an emptied one as nothing', async () => {
			const wrapper = await sheet(VEHICLE)

			await pick(body(wrapper), 'BX')
			await pick(addOn(wrapper), '10')
			await saveButton(wrapper).vm.$emit('click')
			await flushPromises()
			expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({ body_type: 'BX10' }))

			await body(wrapper).vm.$emit('update:modelValue', null)
			await saveButton(wrapper).vm.$emit('click')
			await flushPromises()
			expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({ body_type: '' }))
		})

		it('names where to find it and links to every code', async () => {
			const wrapper = await sheet(VEHICLE)
			const help = wrapper.findAll('a.sheet__help').at(1)

			expect(help?.text()).toBe('Field 4 on the registration certificate (EU body code)')
			expect(help?.attributes('href')).toBe(REGISTRATION_HELP)
		})

		/** The server lets a stored misfit stand while other fields change; so does the sheet. */
		it('sends back a body type it cannot show while the registration is left alone', async () => {
			const wrapper = await sheet({ ...VEHICLE, eu_category: null, body_type: 'BA03' })

			await field(wrapper, 'Colour').vm.$emit('update:modelValue', 'Red')
			await saveButton(wrapper).vm.$emit('click')
			await flushPromises()

			expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({ eu_category: '', body_type: 'BA03', color: 'Red' }))
		})

		/** Nobody saw the stored pair, so the save through a conflict keeps the one it re-read. */
		it('sends back the registration it re-read after a conflict', async () => {
			vi.mocked(updateVehicle).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
			vi.mocked(getVehicle).mockResolvedValue(
				/** @type {any} */ ({ ...VEHICLE, updated_at: 1700009999, eu_category: 'N1', body_type: 'BA03' }),
			)
			const wrapper = await sheet({ ...VEHICLE, eu_category: 'M1', body_type: 'BA03' })

			await field(wrapper, 'Colour').vm.$emit('update:modelValue', 'Red')
			await saveButton(wrapper).vm.$emit('click')
			await flushPromises()
			await saveButton(wrapper).vm.$emit('click')
			await flushPromises()

			expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({ updated_at: 1700009999, eu_category: 'N1', body_type: 'BA03', color: 'Red' }))
		})

		it('sends what it shows once the registration was touched', async () => {
			const wrapper = await sheet({ ...VEHICLE, eu_category: null, body_type: 'BA03' })

			await pick(dropdown(wrapper, 'EU vehicle category'), 'M1')
			await saveButton(wrapper).vm.$emit('click')
			await flushPromises()

			expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({ eu_category: 'M1', body_type: '' }))
		})

		it('counts as a change the import waits for', async () => {
			const wrapper = await sheet(MANAGED)

			await pick(addOn(wrapper), '04')

			expect(button(wrapper, 'Import from a file…').props('disabled')).toBe(true)
		})
	})

	/**
	 * A number on the counter means what its unit meant when it was written, so a frozen counter
	 * keeps it. A reminder by the counter freezes it before any Reading.
	 */
	it('keeps a frozen counter unit when the vehicle becomes a tractor, and says so', async () => {
		const wrapper = await sheet({ ...VEHICLE, odo_value: null, units_frozen: { odo_unit: true, volume_unit: false, gas_unit: false } })
		expect(wrapper.text()).not.toContain('The counter stays')

		await dropdown(wrapper, 'Vehicle type').vm.$emit('update:modelValue', { id: 'tractor', label: 'Tractor' })

		expect(dropdown(wrapper, 'Counter unit').props('modelValue').id).toBe('km')
		expect(wrapper.text()).toContain('The counter stays in kilometres: values are already recorded in it.')
		await dropdown(wrapper, 'Vehicle type').vm.$emit('update:modelValue', { id: 'van', label: 'Van' })
		expect(wrapper.text()).not.toContain('The counter stays')
	})

	it('keeps the counter beside an hour counter that holds values, and says so', async () => {
		const wrapper = await sheet({ ...VEHICLE, second_unit: 'h', second_value: 812, units_frozen: { odo_unit: false, volume_unit: false, gas_unit: false } })

		await dropdown(wrapper, 'Vehicle type').vm.$emit('update:modelValue', { id: 'tractor', label: 'Tractor' })

		expect(dropdown(wrapper, 'Counter unit').props('modelValue').id).toBe('km')
		expect(wrapper.text()).toContain('The counter stays in kilometres')
	})

	it('counts hours once a vehicle with nothing on its counter becomes a tractor', async () => {
		const wrapper = await sheet({ ...VEHICLE, odo_value: null, units_frozen: { odo_unit: false, volume_unit: true, gas_unit: false } })

		await dropdown(wrapper, 'Vehicle type').vm.$emit('update:modelValue', { id: 'tractor', label: 'Tractor' })

		expect(dropdown(wrapper, 'Counter unit').props('modelValue').id).toBe('h')
		expect(wrapper.text()).not.toContain('The counter stays')
	})

	/** A conversion elsewhere moved the token: the retry sends the frozen unit as now held, not as first read. */
	it('sends a frozen unit back as the vehicle read after a conflict holds it', async () => {
		vi.mocked(updateVehicle).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...VEHICLE, updated_at: 1700009999, odo_unit: 'mi', units_frozen: { odo_unit: true, volume_unit: false, gas_unit: false } }))
		const wrapper = await sheet(VEHICLE)

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({ updated_at: 1700009999, odo_unit: 'mi' }))
		expect(dropdown(wrapper, 'Counter unit').props('modelValue').id).toBe('mi')
		expect(dropdown(wrapper, 'Counter unit').props('disabled')).toBe(true)
	})

	/** The vehicle the sheet opened with did not know yet: the refused unit locks, back as it is held. */
	it('shows the unit the server refused read-only, back as it was', async () => {
		vi.mocked(updateVehicle).mockRejectedValue(new RefusedError('volume_unit stays once the vehicle has a liquid fill-up or a tank capacity in it', 'unit_in_use'))
		const wrapper = await sheet({ ...VEHICLE, volume_unit: 'l', units_frozen: { odo_unit: false, volume_unit: false, gas_unit: false } })

		await dropdown(wrapper, 'Volume unit').vm.$emit('update:modelValue', { id: 'uk_gal', label: 'UK gallons' })
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(dropdown(wrapper, 'Volume unit').props('disabled')).toBe(true)
		expect(dropdown(wrapper, 'Volume unit').props('modelValue').id).toBe('l')
		expect(wrapper.text()).toContain('read-only here')
	})

	/** Only the server knows the deleted rows, so it says which unit stays (docs/api.md). */
	it('shows a frozen unit read-only, with a line that points to "Change units…"', async () => {
		const frozen = { ...VEHICLE, energy_types: ['petrol', 'cng'], units_frozen: { odo_unit: true, volume_unit: true, gas_unit: false } }
		const wrapper = await sheet(frozen)

		expect(dropdown(wrapper, 'Counter unit').props('disabled')).toBe(true)
		expect(dropdown(wrapper, 'Volume unit').props('disabled')).toBe(true)
		expect(dropdown(wrapper, 'Gas unit').props('disabled')).toBe(false)
		expect(dropdown(wrapper, 'Consumption unit').props('disabled')).toBe(false)
		expect(wrapper.text()).toContain('A unit that already holds values is read-only here. To change it, use "Change units…".')
		const managed = await sheet({ ...frozen, may: MANAGED.may })
		expect(managed.text()).toContain('A unit that already holds values is read-only here. The owner can change it with "Change units…".')

		const free = await sheet({ ...VEHICLE, units_frozen: { odo_unit: false, volume_unit: false, gas_unit: false } })
		expect(dropdown(free, 'Counter unit').props('disabled')).toBe(false)
		expect(free.text()).not.toContain('read-only here')
	})

	it('counts engine hours beside the kilometres when asked to', async () => {
		const wrapper = await sheet(VEHICLE)

		expect(toggle(wrapper, 'Also counts engine hours').props('modelValue')).toBe(false)
		await toggle(wrapper, 'Also counts engine hours').vm.$emit('update:modelValue', true)
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ second_unit: 'h' }))
	})

	it('stops counting engine hours when switched off', async () => {
		const wrapper = await sheet({ ...VEHICLE, second_unit: 'h' })

		expect(toggle(wrapper, 'Also counts engine hours').props('modelValue')).toBe(true)
		await toggle(wrapper, 'Also counts engine hours').vm.$emit('update:modelValue', false)
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ second_unit: '' }))
	})

	it('offers engine hours beside miles as beside kilometres', async () => {
		const wrapper = await sheet({ ...VEHICLE, odo_unit: 'mi', second_unit: 'h' })

		expect(dropdown(wrapper, 'Counter unit').props('modelValue').id).toBe('mi')
		expect(toggle(wrapper, 'Also counts engine hours')).toBeDefined()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ odo_unit: 'mi', second_unit: 'h' }))
	})

	it('offers no second counter when the main one counts hours', async () => {
		const wrapper = await sheet({ ...VEHICLE, odo_unit: 'h', second_unit: 'h' })

		expect(toggle(wrapper, 'Also counts engine hours')).toBeUndefined()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ second_unit: '' }))
	})

	/** Switching on asks nothing: it takes something on rather than away. */
	it('switches the mode on with one gesture', async () => {
		const wrapper = await sheet(VEHICLE)
		expect(toggle(wrapper, 'Logbook mode').props('modelValue')).toBe(false)

		await toggle(wrapper, 'Logbook mode').vm.$emit('update:modelValue', true)
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ logbook_mode: true }))
	})

	/** A save that leaves the mode alone answers nothing. */
	it('counts a flip of the mode as the answer to the logbook question', async () => {
		vi.mocked(updateVehicle).mockImplementation(async (vehicle) => /** @type {any} */ (vehicle))
		vi.mocked(savePreferences).mockResolvedValue(/** @type {any} */ ({ preferences: { dismissed_hints: [], dismissed_logbook_hints: [VEHICLE.uuid] }, jurisdictions: [] }))

		const untouched = await sheet(VEHICLE)
		await saveButton(untouched).vm.$emit('click')
		await flushPromises()
		expect(savePreferences).not.toHaveBeenCalled()

		const wrapper = await sheet(VEHICLE)
		await toggle(wrapper, 'Logbook mode').vm.$emit('update:modelValue', true)
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(savePreferences).toHaveBeenCalledWith({ dismissed_logbook_hints: [VEHICLE.uuid] })
	})

	/** The rules it invokes are an aid nobody checked in law, and the hint says so where it is chosen. */
	it('says beside the switch that no lawyer reviewed the mode', async () => {
		const wrapper = await sheet(VEHICLE)

		expect(toggle(wrapper, 'Logbook mode').props('description')).toContain('Not reviewed by a lawyer.')
	})

	it('shows the mode the vehicle is already kept under', async () => {
		const wrapper = await sheet({ ...VEHICLE, logbook_mode: true })

		expect(toggle(wrapper, 'Logbook mode').props('modelValue')).toBe(true)
	})

	it('asks before it switches the mode off', async () => {
		const wrapper = await sheet({ ...VEHICLE, logbook_mode: true })

		await toggle(wrapper, 'Logbook mode').vm.$emit('update:modelValue', false)

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe(
			'Switching Logbook mode off ends the audited period for this vehicle. What is already recorded stays as it is.',
		)
		expect(saveButton(wrapper).props('disabled')).toBe(true)

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).not.toHaveBeenCalled()
	})

	it('switches the mode off once that is confirmed', async () => {
		const wrapper = await sheet({ ...VEHICLE, logbook_mode: true })

		await toggle(wrapper, 'Logbook mode').vm.$emit('update:modelValue', false)
		await button(wrapper, 'Switch it off').vm.$emit('click')
		expect(wrapper.findComponent(NcNoteCard).exists()).toBe(false)

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ logbook_mode: false }))
	})

	it('keeps the mode on when the question is answered the other way', async () => {
		const wrapper = await sheet({ ...VEHICLE, logbook_mode: true })

		await toggle(wrapper, 'Logbook mode').vm.$emit('update:modelValue', false)
		await button(wrapper, 'Keep it on').vm.$emit('click')

		expect(toggle(wrapper, 'Logbook mode').props('modelValue')).toBe(true)
		expect(wrapper.findComponent(NcNoteCard).exists()).toBe(false)

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ logbook_mode: true }))
	})

	it('asks again when the mode is switched off a second time', async () => {
		const wrapper = await sheet({ ...VEHICLE, logbook_mode: true })

		await toggle(wrapper, 'Logbook mode').vm.$emit('update:modelValue', false)
		await button(wrapper, 'Switch it off').vm.$emit('click')
		await toggle(wrapper, 'Logbook mode').vm.$emit('update:modelValue', true)
		await toggle(wrapper, 'Logbook mode').vm.$emit('update:modelValue', false)

		expect(button(wrapper, 'Switch it off')).toBeDefined()
		expect(saveButton(wrapper).props('disabled')).toBe(true)
	})

	it('asks when saving through a conflict would switch the mode off', async () => {
		vi.mocked(updateVehicle).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue(
			/** @type {any} */ ({ ...VEHICLE, updated_at: 1700009999, logbook_mode: true }),
		)
		const wrapper = await sheet(VEHICLE)

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(button(wrapper, 'Switch it off')).toBeDefined()
		expect(updateVehicle).toHaveBeenCalledTimes(1)

		await button(wrapper, 'Switch it off').vm.$emit('click')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({
			updated_at: 1700009999,
			logbook_mode: false,
		}))
	})

	it('asks for the disposal day only once the vehicle is disposed of', async () => {
		const wrapper = await sheet(VEHICLE)
		expect(day(wrapper, 'Disposed on')).toBeUndefined()

		await dropdown(wrapper, 'Lifecycle').vm.$emit('update:modelValue', { id: 'disposed', label: 'Disposed of' })

		expect(day(wrapper, 'Disposed on')).toBeDefined()
	})

	/** A vehicle back in service still carrying its sale day would leave the reports guessing. */
	it('clears the disposal day when the vehicle is not disposed of', async () => {
		const wrapper = await sheet({ ...VEHICLE, lifecycle: 'disposed', disposed_at: '2025-06-30' })
		expect(formatDay(day(wrapper, 'Disposed on').props('modelValue'))).toBe('2025-06-30')

		await dropdown(wrapper, 'Lifecycle').vm.$emit('update:modelValue', { id: 'active', label: 'Active' })
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ lifecycle: 'active', disposed_at: '' }))
	})

	/**
	 * The list is the one lib/Jurisdiction/ registers, so a new country needs no frontend change.
	 */
	it('offers the countries the server registered, in a word the bundle translates', async () => {
		const wrapper = await sheet(VEHICLE)

		expect(dropdown(wrapper, 'Country').props('options'))
			.toEqual([{ id: 'de', label: 'Germany' }, { id: 'generic', label: 'Generic' }])
		expect(dropdown(wrapper, 'Country').props('modelValue').id).toBe('de')
	})

	it('keeps offering the country the vehicle is already kept under', async () => {
		const wrapper = await sheet({ ...VEHICLE, jurisdiction: 'zz' })

		expect(dropdown(wrapper, 'Country').props('options').map((/** @type {{id: string}} */ o) => o.id))
			.toEqual(['de', 'generic', 'zz'])
		expect(dropdown(wrapper, 'Country').props('modelValue').id).toBe('zz')
	})

	it('edits a vehicle even when the registration list cannot be read', async () => {
		vi.mocked(getPreferences).mockRejectedValue(new Error('The server answered 500'))

		const wrapper = await sheet(VEHICLE)

		expect(dropdown(wrapper, 'Country').props('modelValue').id).toBe('de')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ jurisdiction: 'de' }))
	})

	it('stays open with every value intact when the write is refused', async () => {
		vi.mocked(updateVehicle).mockRejectedValue(new Error('vin is at most 17 characters'))
		const wrapper = await sheet(VEHICLE)

		await field(wrapper, 'VIN').vm.$emit('update:modelValue', 'WVWZZZ1KZAW0000012')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('vin is at most 17 characters')
		expect(field(wrapper, 'VIN').props('modelValue')).toBe('WVWZZZ1KZAW0000012')
		expect(wrapper.emitted('saved')).toBeUndefined()
		expect(wrapper.emitted('close')).toBeUndefined()
		// A judged field is not a moved token: reading back would not change the answer.
		expect(getVehicle).not.toHaveBeenCalled()
	})

	it.each([
		['plate is longer than 32 characters', 'The field Registration plate takes 32 characters at most.'],
		['display_name is longer than 64 characters', 'The field Display name takes 64 characters at most.'],
		['manufacturer is longer than 64 characters', 'The field Manufacturer takes 64 characters at most.'],
		['model is longer than 64 characters', 'The field Model takes 64 characters at most.'],
		['vin is longer than 32 characters', 'The field VIN takes 32 characters at most.'],
		['color is longer than 32 characters', 'The field Colour takes 32 characters at most.'],
		['notes is longer than 10000 characters', 'The field Notes takes 10,000 characters at most.'],
	])('puts the refusal "%s" into words', async (message, words) => {
		vi.mocked(updateVehicle).mockRejectedValue(new Error(message))
		const wrapper = await sheet(VEHICLE)

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe(words)
	})

	/** A budget alone holds the currency too (MoneyRows::exist()), and the owner can delete it. */
	it('says why the currency cannot change once costs or a budget are recorded', async () => {
		vi.mocked(updateVehicle).mockRejectedValue(new RefusedError('currency stays once the vehicle has costs recorded in it', 'currency_in_use'))
		const wrapper = await sheet(VEHICLE)

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('The currency cannot change any more: costs or a budget are already recorded in it for this vehicle. If only a budget holds it, the owner can delete the budget.')
	})

	it('says why the counter unit cannot change once a value is recorded on the counter', async () => {
		vi.mocked(updateVehicle).mockRejectedValue(new RefusedError('odo_unit stays once the vehicle has a value on its counter', 'unit_in_use'))
		const wrapper = await sheet(VEHICLE)

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('The counter unit cannot change any more: readings, trips, reminders or handovers are already recorded in it for this vehicle. Cancel, then use "Change units…" instead.')
	})

	it('fills up in the volume unit chosen, and asks the tank in it', async () => {
		const wrapper = await sheet(VEHICLE)

		expect(dropdown(wrapper, 'Volume unit').props('options').map((/** @type {{ label: string }} */ one) => one.label)).toEqual(['Litres', 'US gallons', 'UK gallons'])
		await dropdown(wrapper, 'Volume unit').vm.$emit('update:modelValue', { id: 'us_gal', label: 'US gallons' })
		await field(wrapper, 'Tank size (gal)').vm.$emit('update:modelValue', '15.85')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ volume_unit: 'us_gal', tank_ml: 15850 }))
	})

	it('says why the volume unit cannot change once fill-ups or a tank size are recorded', async () => {
		vi.mocked(updateVehicle).mockRejectedValue(new RefusedError('volume_unit stays once the vehicle has a liquid fill-up or a tank capacity in it', 'unit_in_use'))
		const wrapper = await sheet(VEHICLE)

		await dropdown(wrapper, 'Volume unit').vm.$emit('update:modelValue', { id: 'uk_gal', label: 'UK gallons' })
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('The volume unit cannot change any more: fill-ups or a tank size are already recorded in it for this vehicle. Cancel, then use "Change units…" instead.')
	})

	it('shows consumption in the unit chosen', async () => {
		const wrapper = await sheet(VEHICLE)

		expect(dropdown(wrapper, 'Consumption unit').props('options').map((/** @type {{ label: string }} */ one) => one.label))
			.toEqual(['Litres per 100 km', 'Kilometres per litre', 'Miles per US gallon', 'Miles per UK gallon'])
		expect(dropdown(wrapper, 'Consumption unit').props('modelValue')?.id).toBe('l_100km')
		await dropdown(wrapper, 'Consumption unit').vm.$emit('update:modelValue', { id: 'mpg_uk', label: 'Miles per UK gallon' })
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ consumption_unit: 'mpg_uk' }))
	})

	/** A counter of hours has no consumption unit: its figure is per hour. */
	it('asks no consumption unit of a vehicle that counts hours', async () => {
		const wrapper = await sheet({ ...VEHICLE, odo_unit: 'h' })

		expect(dropdown(wrapper, 'Consumption unit')).toBeUndefined()
	})

	/** The refusal names the unit it kept, so a change of several units blames the right one. */
	it('blames the unit the server kept when several units changed', async () => {
		vi.mocked(updateVehicle).mockRejectedValue(new RefusedError('volume_unit stays once the vehicle has a liquid fill-up or a tank capacity in it', 'unit_in_use'))
		const wrapper = await sheet(VEHICLE)

		await dropdown(wrapper, 'Counter unit').vm.$emit('update:modelValue', { id: 'mi', label: 'Miles' })
		await dropdown(wrapper, 'Volume unit').vm.$emit('update:modelValue', { id: 'us_gal', label: 'US gallons' })
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('The volume unit cannot change any more: fill-ups or a tank size are already recorded in it for this vehicle. Cancel, then use "Change units…" instead.')
	})

	it('fills up CNG in the gas unit chosen, where the vehicle takes CNG', async () => {
		expect(dropdown(await sheet(VEHICLE), 'Gas unit')).toBeUndefined()
		const wrapper = await sheet({ ...VEHICLE, energy_types: ['petrol', 'cng'] })

		expect(dropdown(wrapper, 'Gas unit').props('options').map((/** @type {{ label: string }} */ one) => one.label)).toEqual(['Kilograms', 'Cubic metres', 'Gasoline gallon equivalents'])
		expect(dropdown(wrapper, 'Gas unit').props('modelValue')?.id).toBe('kg')
		await dropdown(wrapper, 'Gas unit').vm.$emit('update:modelValue', { id: 'gge', label: 'Gasoline gallon equivalents' })
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ gas_unit: 'gge' }))
	})

	it('says why the gas unit cannot change once CNG fill-ups are recorded', async () => {
		vi.mocked(updateVehicle).mockRejectedValue(new RefusedError('gas_unit stays once the vehicle has a CNG fill-up in it', 'unit_in_use'))
		const wrapper = await sheet({ ...VEHICLE, energy_types: ['petrol', 'cng'] })

		await dropdown(wrapper, 'Gas unit').vm.$emit('update:modelValue', { id: 'm3', label: 'Cubic metres' })
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('The gas unit cannot change any more: CNG fill-ups are already recorded in it for this vehicle. Cancel, then use "Change units…" instead.')
	})

	/** Litres, kWh and euros on screen, the column's integer on the wire - either decimal mark. */
	it('sends the decimals as the integers their columns keep', async () => {
		const wrapper = await sheet(VEHICLE)

		await field(wrapper, 'Tank size (l)').vm.$emit('update:modelValue', '52,5')
		await field(wrapper, 'Battery capacity (kWh)').vm.$emit('update:modelValue', '')
		await field(wrapper, 'Residual value').vm.$emit('update:modelValue', '3999.99')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({
			tank_ml: 52500,
			battery_wh: '',
			residual_est: 399999,
		}))
	})

	/** The currency in the field, typed or kept, says how many decimals its amounts take. */
	it('reads money in the decimals of the currency in its field', async () => {
		const wrapper = await sheet({ ...VEHICLE, currency: 'KWD' })

		await field(wrapper, 'Residual value').vm.$emit('update:modelValue', '1.234')
		expect(field(wrapper, 'Residual value').props('helperText')).toBe('Saved as KWD 1.230')
		await field(wrapper, 'Currency').vm.$emit('update:modelValue', 'jpy')
		await field(wrapper, 'Residual value').vm.$emit('update:modelValue', '5.000')
		await field(wrapper, 'Purchase price').vm.$emit('update:modelValue', '2500000')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({
			purchase_price: 250000000,
			residual_est: 500000,
			currency: 'JPY',
		}))
	})

	it('keeps a stored fraction of a yen the field still shows', async () => {
		const wrapper = await sheet({ ...VEHICLE, currency: 'JPY', purchase_price: 500050 })

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ purchase_price: 500050 }))
	})

	it('refuses a decimal it cannot read without writing', async () => {
		const wrapper = await sheet(VEHICLE)

		await field(wrapper, 'Tank size (l)').vm.$emit('update:modelValue', '55 litres')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('That is not a tank size.')
		expect(field(wrapper, 'Tank size (l)').props('modelValue')).toBe('55 litres')
		expect(updateVehicle).not.toHaveBeenCalled()
		expect(wrapper.emitted('saved')).toBeUndefined()
	})

	it('refuses a currency that is no code without writing', async () => {
		const wrapper = await sheet(VEHICLE)

		await field(wrapper, 'Currency').vm.$emit('update:modelValue', '€')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('That is not a currency code such as EUR.')
		expect(updateVehicle).not.toHaveBeenCalled()
	})

	/** A sign stored before the check stays until somebody changes it, so a rename still saves. */
	it('sends back a currency from before the check untouched', async () => {
		const wrapper = await sheet({ ...VEHICLE, currency: '€' })

		await field(wrapper, 'Colour').vm.$emit('update:modelValue', 'green')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ currency: '€', color: 'green' }))
	})

	it('sends a currency typed in lower case as its code', async () => {
		const wrapper = await sheet(VEHICLE)

		await field(wrapper, 'Currency').vm.$emit('update:modelValue', 'chf')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ currency: 'CHF' }))
	})

	/** Not about what was typed: the token is stale (docs/architecture.md#concurrency). */
	it('names the conflict when the vehicle moved on since it was read', async () => {
		vi.mocked(updateVehicle).mockRejectedValue(new ConflictError('Changed since you read it'))
		const wrapper = await sheet(VEHICLE)

		await field(wrapper, 'Colour').vm.$emit('update:modelValue', 'green')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe(
			'This vehicle was changed somewhere else while you had it open. Saving again writes your values over that change.',
		)
		expect(wrapper.findComponent(NcNoteCard).props('type')).toBe('warning')
		expect(saveButton(wrapper).text()).toBe('Save anyway')
		expect(field(wrapper, 'Colour').props('modelValue')).toBe('green')
		expect(wrapper.emitted('saved')).toBeUndefined()
		expect(wrapper.emitted('close')).toBeUndefined()
	})

	/** The other writer's values stay out: `color` is `red` in that answer and stays `green`. */
	it('saves through the conflict under the token it re-read', async () => {
		vi.mocked(updateVehicle).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		// The typedef declares the columns a client reads by name, not all twenty (src/services/api.js).
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...VEHICLE, updated_at: 1700009999, color: 'red' }))
		const wrapper = await sheet(VEHICLE)

		await field(wrapper, 'Colour').vm.$emit('update:modelValue', 'green')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(getVehicle).toHaveBeenCalledWith('v-1')
		expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({
			uuid: 'v-1',
			updated_at: 1700009999,
			color: 'green',
		}))
		expect(emitted(wrapper, 'saved').updated_at).toBe(1700000900)
	})

	/** Its lost try moved the token the retry carried (docs/ui.md#the-entry-sheet-in-detail). */
	it.each([
		['takes the edit as saved when the vehicle read back holds it', 'green', true],
		['still offers to save anyway when the vehicle read back holds somebody else\'s', 'red', false],
	])('%s, after a lost answer', async (title, colour, saved) => {
		vi.mocked(updateVehicle)
			.mockRejectedValueOnce(new OfflineError('offline'))
			.mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		vi.mocked(getVehicle).mockImplementation(async () => /** @type {any} */ ({ ...(vi.mocked(updateVehicle).mock.calls[0]?.[0] ?? VEHICLE), color: colour, updated_at: 1700009999 }))
		const wrapper = await sheet(VEHICLE)

		await field(wrapper, 'Colour').vm.$emit('update:modelValue', 'green')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledTimes(2)
		expect(wrapper.emitted('saved')?.[0]?.[0]).toEqual(saved ? expect.objectContaining({ updated_at: 1700009999, color: 'green' }) : undefined)
		expect(saveButton(wrapper).text()).toBe(saved ? 'Save' : 'Save anyway')
	})

	/**
	 * A hidden fleet setting is nobody's choice on this screen: *Save anyway* writes it as re-read, not
	 * as the sheet opened on, and it shows as re-read once the re-read says the vehicle is shared.
	 */
	it.each([
		['still only its owner uses it', false],
		['it was shared meanwhile', true],
	])('saves the hidden fleet settings through the conflict as re-read when %s', async (_, shared) => {
		vi.mocked(updateVehicle).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({
			...SOLO, ever_granted: shared, updated_at: 1700009999, costs_shared: false, booking_approval_rule: 'always', booking_notices: ['returned'],
		}))
		const wrapper = await sheet({ ...SOLO, costs_shared: true, booking_approval_rule: 'default', booking_notices: [] })

		await field(wrapper, 'Colour').vm.$emit('update:modelValue', 'green')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({
			updated_at: 1700009999,
			color: 'green',
			costs_shared: false,
			booking_approval_rule: 'always',
			booking_notices: ['returned'],
		}))
		expect(headings(wrapper).includes('Bookings')).toBe(shared)
		if (shared) {
			expect(dropdown(wrapper, APPROVAL).props('modelValue')).toMatchObject({ id: 'always' })
			expect(toggle(wrapper, 'Drivers and viewers see costs').props('modelValue')).toBe(false)
		}
	})

	/** A hidden unit field the same: the gas unit without CNG, the consumption beside an hour counter. */
	it.each([
		['the gas unit of a vehicle without CNG as re-read', {}, { gas_unit: 'gge', consumption_unit: 'l_100km' }],
		['the consumption of an hour counter as re-read', { odo_unit: 'h' }, { gas_unit: 'gge', consumption_unit: 'km_l' }],
		['units on screen as shown', { energy_types: ['petrol', 'cng'] }, { gas_unit: 'kg', consumption_unit: 'l_100km' }],
	])('saves %s through the conflict', async (_, opened, sent) => {
		const vehicle = { ...VEHICLE, gas_unit: 'kg', consumption_unit: 'l_100km', ...opened }
		vi.mocked(updateVehicle).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...vehicle, updated_at: 1700009999, gas_unit: 'gge', consumption_unit: 'km_l' }))
		const wrapper = await sheet(vehicle)

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({ updated_at: 1700009999, ...sent }))
	})

	/** The consumption, hidden beside an hour counter that a conversion made a distance, shows as stored. */
	it('shows the consumption as re-read once a frozen counter is no hour counter any more', async () => {
		const frozen = { odo_unit: true, volume_unit: false, gas_unit: false }
		const vehicle = { ...VEHICLE, odo_unit: 'h', consumption_unit: 'l_100km', units_frozen: frozen }
		vi.mocked(updateVehicle).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...vehicle, updated_at: 1700009999, odo_unit: 'km', consumption_unit: 'km_l' }))
		const wrapper = await sheet(vehicle)

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({ odo_unit: 'km', consumption_unit: 'km_l' }))
	})

	/** The other way round: the re-read makes the counter an hour counter, which hides the consumption. */
	it('saves the consumption as re-read once a frozen counter became an hour counter', async () => {
		const vehicle = { ...VEHICLE, odo_unit: 'km', consumption_unit: 'l_100km' }
		vi.mocked(updateVehicle).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({
			...vehicle, updated_at: 1700009999, odo_unit: 'h', consumption_unit: 'km_l', units_frozen: { odo_unit: true, volume_unit: false, gas_unit: false },
		}))
		const wrapper = await sheet(vehicle)

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({ odo_unit: 'h', consumption_unit: 'km_l' }))
	})

	/** Picked while it showed, a unit is the person's choice, and a read does not take it back. */
	it('keeps a gas unit picked before CNG was taken off', async () => {
		const vehicle = { ...VEHICLE, energy_types: ['petrol', 'cng'], gas_unit: 'kg' }
		vi.mocked(updateVehicle).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...vehicle, updated_at: 1700009999, gas_unit: 'm3' }))
		const wrapper = await sheet(vehicle)
		await dropdown(wrapper, 'Gas unit').vm.$emit('update:modelValue', { id: 'gge', label: 'GGE' })
		await dropdown(wrapper, 'Energy types').vm.$emit('update:modelValue', [{ id: 'petrol', label: 'Petrol' }])

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({ energy_types: ['petrol'], gas_unit: 'gge' }))
	})

	/** A copy older than the one re-read, landing after it, is no news for a hidden field. */
	it('keeps the hidden fleet settings as re-read when an older copy of the vehicle arrives after', async () => {
		const opened = { ...SOLO, costs_shared: true }
		vi.mocked(updateVehicle).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...opened, updated_at: 1700009999, costs_shared: false }))
		const wrapper = await sheet(opened)
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		vi.mocked(updateVehicle).mockClear()
		await wrapper.setProps({ vehicle: { ...opened, updated_at: 1700000500 } })
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({ costs_shared: false }))
	})

	/** A hidden field that follows a read is nothing typed: the import still takes the sheet's place. */
	it('still offers the import when a hidden field follows a new read', async () => {
		const wrapper = await sheet({ ...SOLO, gas_unit: 'kg', booking_approval_rule: 'default' })

		await wrapper.setProps({ vehicle: { ...SOLO, updated_at: 1700009999, gas_unit: 'gge', booking_approval_rule: 'always' } })

		expect(button(wrapper, 'Import from a file…').props('disabled')).toBe(false)
	})

	/** On screen, a setting is the person's: the re-read does not overwrite it, as no field's value. */
	it('saves a fleet setting on screen through the conflict as shown', async () => {
		vi.mocked(updateVehicle).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({
			...VEHICLE, updated_at: 1700009999, costs_shared: false, booking_approval_rule: 'always', booking_notices: ['returned'],
		}))
		const wrapper = await sheet({ ...VEHICLE, costs_shared: true, booking_approval_rule: 'default', booking_notices: [] })

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenLastCalledWith(expect.objectContaining({
			updated_at: 1700009999,
			costs_shared: true,
			booking_approval_rule: 'default',
			booking_notices: [],
		}))
	})

	/** The first grant from this sheet shows the booking rules; they show as that read has them. */
	it('shows the fleet settings as the screen read them once the vehicle is shared', async () => {
		const wrapper = await sheet({ ...SOLO, costs_shared: true, booking_approval_rule: 'default' })

		await wrapper.setProps({ vehicle: { ...VEHICLE, costs_shared: false, booking_approval_rule: 'never' } })

		expect(dropdown(wrapper, APPROVAL).props('modelValue')).toMatchObject({ id: 'never' })
		expect(toggle(wrapper, 'Drivers and viewers see costs').props('modelValue')).toBe(false)
	})

	/**
	 * A failed re-read leaves the token stale: the message is the failure, the button unchanged.
	 */
	it('stays on the conflict when the vehicle cannot be read back', async () => {
		vi.mocked(updateVehicle).mockRejectedValue(new ConflictError('Changed since you read it'))
		vi.mocked(getVehicle).mockRejectedValue(new Error('The server answered 500'))
		const wrapper = await sheet(VEHICLE)

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('The server answered 500')
		expect(wrapper.findComponent(NcNoteCard).props('type')).toBe('error')
		expect(saveButton(wrapper).text()).toBe('Save anyway')
		expect(updateVehicle).toHaveBeenCalledTimes(1)
	})

	it('deletes the vehicle and leaves the way back with the store', async () => {
		const store = useVehiclesStore()
		store.upsert(/** @type {any} */ (VEHICLE))
		const wrapper = await sheet(VEHICLE)

		await button(wrapper, 'Delete vehicle').vm.$emit('click')
		await flushPromises()

		expect(deleteVehicle).toHaveBeenCalledWith(expect.objectContaining({ uuid: 'v-1', updated_at: 1700000000 }))
		expect(store.list).toEqual([])
		expect(store.offer).toMatchObject({ kind: 'vehicle', deleted: { updated_at: 1700000800 } })
		expect(wrapper.emitted('saved')).toBeUndefined()
	})

	it('puts the delete at the end of the sheet, not among its actions', async () => {
		const wrapper = await sheet(VEHICLE)

		const body = wrapper.find('.body').findAllComponents(NcButton)
		expect(body.at(-1)?.text()).toBe('Delete vehicle')
		expect(wrapper.find('.actions').findAllComponents(NcButton).map((/** @type {any} */ one) => one.text())).not.toContain('Delete vehicle')
	})

	/** Deleting takes `own`: a manager edits the car and the car stays the owner's. */
	it('offers a manager no delete', async () => {
		const wrapper = await sheet(MANAGED)

		expect(button(wrapper, 'Delete vehicle')).toBeUndefined()
		expect(wrapper.findComponent(ReminderRecipients).exists()).toBe(true)
	})

	/** A delete loses the same race a save does, and takes the same way out. */
	it('deletes through a conflict under the token it re-read', async () => {
		vi.mocked(deleteVehicle).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		vi.mocked(getVehicle).mockResolvedValue(/** @type {any} */ ({ ...VEHICLE, updated_at: 1700009999 }))
		const wrapper = await sheet(VEHICLE)

		await button(wrapper, 'Delete vehicle').vm.$emit('click')
		await flushPromises()
		// "Saving again" here would point at the button that does something else.
		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe(
			'This vehicle was changed somewhere else while you had it open. Deleting again removes it as it now stands.',
		)
		expect(wrapper.findComponent(NcNoteCard).props('type')).toBe('warning')
		expect(useVehiclesStore().offer).toBeNull()

		await button(wrapper, 'Delete vehicle').vm.$emit('click')
		await flushPromises()

		expect(deleteVehicle).toHaveBeenLastCalledWith(expect.objectContaining({ updated_at: 1700009999 }))
		expect(useVehiclesStore().offer).toMatchObject({ kind: 'vehicle', deleted: { uuid: 'v-1' } })
	})
})

describe('the vehicle sheet, creating', () => {
	it('asks for five fields, the counter and the units, and nothing else', async () => {
		await usePreferencesStore().load()
		vi.mocked(getPreferences).mockClear()
		const wrapper = await sheet()

		expect(wrapper.findAllComponents(NcTextField).map((one) => one.props('label')))
			.toEqual(['Registration plate', 'Display name', 'Manufacturer', 'Model', 'Counter reading'])
		expect(wrapper.findAllComponents(NcSelect).map((/** @type {any} */ one) => one.props('inputLabel')))
			.toEqual(['Engine', 'Vehicle type', 'Counter unit', 'Volume unit', 'Consumption unit'])
		expect(dropdown(wrapper, 'Vehicle type').props('modelValue').id).toBe('car')
		expect(dropdown(wrapper, 'Counter unit').props('modelValue').id).toBe('km')
		expect(getPreferences).not.toHaveBeenCalled()
	})

	it('starts from the owner\'s units and sends what it shows', async () => {
		vi.mocked(getPreferences).mockResolvedValue(american())
		await usePreferencesStore().load()
		const wrapper = await sheet()

		expect(['Counter unit', 'Volume unit', 'Consumption unit'].map((label) => dropdown(wrapper, label).props('modelValue').id))
			.toEqual(['mi', 'us_gal', 'mpg_us'])
		await dropdown(wrapper, 'Volume unit').vm.$emit('update:modelValue', { id: 'l', label: 'Litres' })
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(createVehicle).toHaveBeenCalledWith(expect.objectContaining({ odo_unit: 'mi', volume_unit: 'l', gas_unit: 'kg', consumption_unit: 'mpg_us' }))
	})

	it('reads the owner\'s units when the app has not yet', async () => {
		vi.mocked(getPreferences).mockResolvedValue(american())
		const wrapper = await sheet()

		expect(getPreferences).toHaveBeenCalledOnce()
		expect(dropdown(wrapper, 'Counter unit').props('modelValue').id).toBe('mi')
	})

	it('keeps a unit picked while the owner\'s units were still being read', async () => {
		/** @type {(settings: any) => void} */
		let answer = () => {}
		vi.mocked(getPreferences).mockReturnValue(new Promise((resolve) => { answer = resolve }))
		const wrapper = await sheet()

		await dropdown(wrapper, 'Vehicle type').vm.$emit('update:modelValue', { id: 'tractor', label: 'Tractor' })
		answer(american())
		await flushPromises()

		expect(dropdown(wrapper, 'Counter unit').props('modelValue').id).toBe('h')
		expect(dropdown(wrapper, 'Volume unit').props('modelValue').id).toBe('us_gal')
	})

	it('leaves the units to the server when the owner\'s units cannot be read', async () => {
		vi.mocked(getPreferences).mockRejectedValue(new Error('No connection'))
		const wrapper = await sheet()

		await dropdown(wrapper, 'Consumption unit').vm.$emit('update:modelValue', { id: 'km_l', label: 'Kilometres per litre' })
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		const [[sent]] = vi.mocked(createVehicle).mock.calls
		expect(sent.consumption_unit).toBe('km_l')
		expect(sent).not.toHaveProperty('odo_unit')
		expect(sent).not.toHaveProperty('volume_unit')
	})

	/** A unit freezes with its first value: one picked back on purpose is still picked. */
	it('sends a unit picked and picked back when the owner\'s units cannot be read', async () => {
		vi.mocked(getPreferences).mockRejectedValue(new Error('No connection'))
		const wrapper = await sheet()

		await dropdown(wrapper, 'Counter unit').vm.$emit('update:modelValue', { id: 'mi', label: 'Miles' })
		await dropdown(wrapper, 'Counter unit').vm.$emit('update:modelValue', { id: 'km', label: 'Kilometres' })
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		const [[sent]] = vi.mocked(createVehicle).mock.calls
		expect(sent.odo_unit).toBe('km')
		expect(sent).not.toHaveProperty('volume_unit')
	})

	it('gives a tractor\'s hours back to the owner\'s distance', async () => {
		vi.mocked(getPreferences).mockResolvedValue(american())
		await usePreferencesStore().load()
		const wrapper = await sheet()

		await dropdown(wrapper, 'Vehicle type').vm.$emit('update:modelValue', { id: 'tractor', label: 'Tractor' })
		await dropdown(wrapper, 'Vehicle type').vm.$emit('update:modelValue', { id: 'car', label: 'Car' })

		expect(dropdown(wrapper, 'Counter unit').props('modelValue').id).toBe('mi')
	})

	it('asks for the gas unit with a CNG engine only', async () => {
		const wrapper = await sheet()

		expect(dropdown(wrapper, 'Gas unit')).toBeUndefined()
		await dropdown(wrapper, 'Engine').vm.$emit('update:modelValue', { id: 'cng', label: 'CNG' })
		expect(dropdown(wrapper, 'Gas unit').props('modelValue').id).toBe('kg')
	})

	it('offers the truck', async () => {
		const wrapper = await sheet()

		expect(dropdown(wrapper, 'Vehicle type').props('options').map((/** @type {{id: string}} */ o) => o.id))
			.toContain('truck')
	})

	it('offers a motorcycle, which counts kilometres', async () => {
		const wrapper = await sheet()

		expect(dropdown(wrapper, 'Vehicle type').props('options')).toContainEqual({ id: 'motorcycle', label: 'Motorcycle' })
		await dropdown(wrapper, 'Vehicle type').vm.$emit('update:modelValue', { id: 'motorcycle', label: 'Motorcycle' })
		expect(dropdown(wrapper, 'Counter unit').props('modelValue').id).toBe('km')
	})

	it('counts hours once a tractor or a generator is chosen, and still lets the unit change', async () => {
		const wrapper = await sheet()

		await dropdown(wrapper, 'Vehicle type').vm.$emit('update:modelValue', { id: 'tractor', label: 'Tractor' })
		expect(dropdown(wrapper, 'Counter unit').props('modelValue').id).toBe('h')

		await dropdown(wrapper, 'Vehicle type').vm.$emit('update:modelValue', { id: 'car', label: 'Car' })
		expect(dropdown(wrapper, 'Counter unit').props('modelValue').id).toBe('km')

		// A distance in miles stays miles when the type changes; only hours give way.
		await dropdown(wrapper, 'Counter unit').vm.$emit('update:modelValue', { id: 'mi', label: 'Miles' })
		await dropdown(wrapper, 'Vehicle type').vm.$emit('update:modelValue', { id: 'van', label: 'Van' })
		expect(dropdown(wrapper, 'Counter unit').props('modelValue').id).toBe('mi')

		await dropdown(wrapper, 'Vehicle type').vm.$emit('update:modelValue', { id: 'generator', label: 'Generator' })
		await dropdown(wrapper, 'Counter unit').vm.$emit('update:modelValue', { id: 'km', label: 'Kilometres' })
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(createVehicle).toHaveBeenCalledWith(expect.objectContaining({ vehicle_type: 'generator', odo_unit: 'km' }))
	})

	/** There is nothing to delete yet, and Cancel is what leaves a vehicle uncreated. */
	it('offers no delete', async () => {
		const wrapper = await sheet()

		expect(button(wrapper, 'Delete vehicle')).toBeUndefined()
	})

	it('adds the vehicle and its first reading', async () => {
		const wrapper = await sheet()

		await field(wrapper, 'Registration plate').vm.$emit('update:modelValue', 'M-EV 7')
		await field(wrapper, 'Display name').vm.$emit('update:modelValue', 'Blue van')
		await dropdown(wrapper, 'Engine').vm.$emit('update:modelValue', { id: 'electric', label: 'Electric' })
		await field(wrapper, 'Counter reading').vm.$emit('update:modelValue', '148.320')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(createVehicle).toHaveBeenCalledWith({
			client_uuid: expect.any(String),
			plate: 'M-EV 7',
			display_name: 'Blue van',
			manufacturer: '',
			model: '',
			engine: 'electric',
			vehicle_type: 'car',
			odo_unit: 'km',
			volume_unit: 'l',
			gas_unit: 'kg',
			consumption_unit: 'l_100km',
		})
		expect(recordReading).toHaveBeenCalledWith('v-new', expect.objectContaining({ value: 148320 }))
		expect(emitted(wrapper, 'created').uuid).toBe('v-new')
	})

	/** A retry names the rows the first try would have written (docs/api.md#retried-creates). */
	it('sends the same client uuids on a retry', async () => {
		vi.mocked(createVehicle).mockRejectedValueOnce(new Error('No connection'))
		const wrapper = await sheet()
		await field(wrapper, 'Registration plate').vm.$emit('update:modelValue', 'M-EV 7')
		await field(wrapper, 'Counter reading').vm.$emit('update:modelValue', '148.320')

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		const [[first], [again]] = vi.mocked(createVehicle).mock.calls
		expect(first.client_uuid).toMatch(/^[0-9a-f-]{36}$/)
		expect(again.client_uuid).toBe(first.client_uuid)
		const reading = /** @type {{client_uuid: string}} */ (vi.mocked(recordReading).mock.calls[0][1]).client_uuid
		expect(reading).toMatch(/^[0-9a-f-]{36}$/)
		expect(reading).not.toBe(first.client_uuid)
	})

	/** The retry answers the vehicle the lost try wrote, so the sheet writes the correction over it. */
	it('edits a vehicle whose plate was corrected after a lost answer', async () => {
		const LANDED = { uuid: 'v-new', updated_at: 5, plate: 'M-EV 7' }
		vi.mocked(createVehicle).mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			.mockResolvedValueOnce(/** @type {any} */ (LANDED))
		const wrapper = await sheet()
		await field(wrapper, 'Registration plate').vm.$emit('update:modelValue', 'M-EV 7')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		await field(wrapper, 'Registration plate').vm.$emit('update:modelValue', 'M-EV 8')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledTimes(1)
		expect(updateVehicle).toHaveBeenCalledWith(expect.objectContaining({ uuid: 'v-new', updated_at: 5, plate: 'M-EV 8' }))
		expect(vi.mocked(updateVehicle).mock.calls[0][0]).not.toHaveProperty('client_uuid')
		expect(emitted(wrapper, 'created')).toMatchObject({ plate: 'M-EV 8', updated_at: 1700000900 })
	})

	/** The vehicle the lost try wrote stands; only the correction is not in it. */
	it.each([
		['is refused', new Error('plate is longer than 32 characters'), 'The field Registration plate takes 32 characters at most.'],
		['meets a change made elsewhere', new ConflictError('stale'), 'This vehicle was changed somewhere else while you had it open. Saving again writes your values over that change.'],
	])('says the vehicle is saved already when the correction %s', async (_, refusal, words) => {
		vi.mocked(createVehicle).mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			.mockResolvedValueOnce(/** @type {any} */ ({ uuid: 'v-new', updated_at: 5, plate: 'M-EV 7' }))
		vi.mocked(updateVehicle).mockRejectedValueOnce(refusal)
		const wrapper = await sheet()
		await field(wrapper, 'Registration plate').vm.$emit('update:modelValue', 'M-EV 7')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		await field(wrapper, 'Registration plate').vm.$emit('update:modelValue', 'M-EV 8')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe(`${words} This was saved already, without your last changes.`)
	})

	/** Each retry answers the row afresh, so a change made elsewhere says nothing about the try after it. */
	it('offers no Save anyway once a later try is refused for another reason', async () => {
		vi.mocked(createVehicle).mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			.mockResolvedValue(/** @type {any} */ ({ uuid: 'v-new', updated_at: 5, plate: 'M-EV 7' }))
		vi.mocked(updateVehicle).mockRejectedValueOnce(new ConflictError('stale'))
			.mockRejectedValueOnce(new Error('plate is longer than 32 characters'))
		const wrapper = await sheet()
		await field(wrapper, 'Registration plate').vm.$emit('update:modelValue', 'M-EV 7')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()
		await field(wrapper, 'Registration plate').vm.$emit('update:modelValue', 'M-EV 8')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()
		expect(saveButton(wrapper).text()).toBe('Save anyway')

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateVehicle).toHaveBeenCalledTimes(2)
		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('The field Registration plate takes 32 characters at most. This was saved already, without your last changes.')
		expect(saveButton(wrapper).text()).toBe('Try again')
	})

	/** "Not added" would be untrue: the Reading the lost try wrote stands. */
	it('says the first reading is saved already when its correction is refused', async () => {
		vi.mocked(recordReading).mockRejectedValueOnce(new OfflineError('No connection to the server.'))
			.mockResolvedValue(/** @type {any} */ ({ uuid: 'r-1', updated_at: 7, value: 148320, read_at: 1700000000, read_at_off: 60 }))
		vi.mocked(updateEntry).mockRejectedValueOnce(new RefusedError('value is not a counter reading', 'invalid'))
		const wrapper = await sheet()
		await field(wrapper, 'Counter reading').vm.$emit('update:modelValue', '148.320')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		await field(wrapper, 'Counter reading').vm.$emit('update:modelValue', '148.330')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('The server refused this: value is not a counter reading This was saved already, without your last changes.')
	})

	/** An edit derives no energies from the engine, so the engine the lost try sent stays. */
	it('keeps the engine after a lost answer, and says why', async () => {
		vi.mocked(createVehicle).mockRejectedValueOnce(new UnansweredError('The server answered 502'))
		const wrapper = await sheet()
		await dropdown(wrapper, 'Engine').vm.$emit('update:modelValue', { id: 'petrol', label: 'Petrol' })
		await field(wrapper, 'Counter reading').vm.$emit('update:modelValue', '148.320')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(dropdown(wrapper, 'Engine').props('disabled')).toBe(true)
		expect(wrapper.text()).toContain('The last save may have gone through, so the engine stays until a save succeeds.')

		// The vehicle lands; its first Reading does not, so the sheet stays open.
		vi.mocked(recordReading).mockRejectedValueOnce(new RefusedError('value is not a counter reading', 'invalid'))
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(vi.mocked(createVehicle).mock.calls[1][0]).toMatchObject({ engine: 'petrol' })
		expect(wrapper.text()).not.toContain('the engine stays')
	})

	/** A retry does not undo a delete (docs/api.md#retried-creates): the next save is a new vehicle. */
	it('stays open when the vehicle the lost try wrote was deleted since, and says so', async () => {
		vi.mocked(createVehicle).mockRejectedValueOnce(new UnansweredError('The server answered 502'))
			.mockResolvedValueOnce(/** @type {any} */ ({ uuid: 'v-new', updated_at: 5, plate: 'M-EV 7', deleted_at: 9 }))
		const wrapper = await sheet()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(wrapper.emitted('created')).toBeUndefined()
		expect(updateVehicle).not.toHaveBeenCalled()
		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('This is no longer there: it was deleted somewhere else, or your access to it ended.')
		expect(dropdown(wrapper, 'Engine').props('disabled')).toBe(false)

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()
		const sent = vi.mocked(createVehicle).mock.calls.map(([fields]) => /** @type {any} */ (fields).client_uuid)
		expect(sent[1]).toBe(sent[0])
		expect(sent[2]).not.toBe(sent[0])
	})

	it('leaves the engine open after a refusal', async () => {
		vi.mocked(createVehicle).mockRejectedValueOnce(new RefusedError('plate is longer than 32 characters', 'invalid'))
		const wrapper = await sheet()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(dropdown(wrapper, 'Engine').props('disabled')).toBe(false)
		expect(wrapper.text()).not.toContain('the engine stays')
	})

	it('edits a first reading corrected after a lost answer, and sends it at the moment first sent', async () => {
		const LANDED = { uuid: 'r-1', updated_at: 7, value: 148320, read_at: 1700000000, read_at_off: 60 }
		vi.mocked(recordReading).mockRejectedValueOnce(new OfflineError('No connection to the server.'))
			.mockResolvedValue(/** @type {any} */ (LANDED))
		vi.mocked(updateEntry).mockResolvedValue(/** @type {any} */ ({ ...LANDED, value: 148330, updated_at: 8 }))
		const wrapper = await sheet()
		await field(wrapper, 'Counter reading').vm.$emit('update:modelValue', '148.320')
		vi.useFakeTimers({ toFake: ['Date'], now: new Date(2026, 0, 15, 8, 30) })
		try {
			await saveButton(wrapper).vm.$emit('click')
			await flushPromises()
			vi.setSystemTime(new Date(2026, 0, 15, 8, 35))
			await field(wrapper, 'Counter reading').vm.$emit('update:modelValue', '148.330')
			await saveButton(wrapper).vm.$emit('click')
			await flushPromises()
		} finally {
			vi.useRealTimers()
		}

		const [first, second] = vi.mocked(recordReading).mock.calls.map(([, reading]) => /** @type {any} */ (reading))
		expect(second.read_at).toBe(first.read_at)
		expect(updateEntry).toHaveBeenCalledWith('v-new', 'odometer', LANDED, expect.objectContaining({ value: 148330, read_at: first.read_at }))
		expect(emitted(wrapper, 'created').uuid).toBe('v-new')
	})

	it('writes nothing when the counter is not a counter', async () => {
		const wrapper = await sheet()

		await field(wrapper, 'Counter reading').vm.$emit('update:modelValue', 'full')
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(createVehicle).not.toHaveBeenCalled()
		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('That is not a counter reading.')
	})

	it('puts a refused plate into words', async () => {
		vi.mocked(createVehicle).mockRejectedValue(new Error('plate is longer than 32 characters'))
		const wrapper = await sheet()

		await field(wrapper, 'Registration plate').vm.$emit('update:modelValue', 'M-EV 7'.repeat(6))
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('The field Registration plate takes 32 characters at most.')
	})
})

describe('the vehicle sheet, the HU/AU', () => {
	/** @type {any} */
	const HU_AU = { key: 'hu_au', mode: 'date', recur_months: 24, recur_odo: null, lead_odo: null, first_due_months: 24 }

	/** @type {any} */
	const HU = {
		uuid: 'r-hu',
		updated_at: 1700000100,
		template_key: 'hu_au',
		title: null,
		mode: 'date',
		due_date: '2027-05-31',
		due_odo: null,
		lead_odo: null,
		warn_month_before: true,
		warn_month_start: false,
		warn_due_date: true,
		recur_months: 24,
		recur_odo: null,
		state: 'planned',
		snoozed_until: null,
		estimate: null,
	}

	beforeEach(() => {
		vi.mocked(reminderTemplates).mockResolvedValue([HU_AU])
		vi.mocked(listReminders).mockResolvedValue([HU])
		vi.mocked(updateEntry).mockImplementation(async (uuid, type, reminder, fields) => ({ ...reminder, ...fields, updated_at: 1700000200 }))
	})

	it('shows the inspection interval the HU/AU reminder recurs at', async () => {
		const wrapper = await sheet(VEHICLE)

		expect(reminderTemplates).toHaveBeenCalledWith('v-1')
		expect(dropdown(wrapper, 'Inspection interval').props('modelValue').id).toBe(24)
		expect(dropdown(wrapper, 'Inspection interval').props('options').map((/** @type {any} */ one) => one.id)).toEqual([12, 24])
		expect(button(wrapper, 'Add HU/AU reminder')).toBeUndefined()
	})

	/** A full replace: the rest of the reminder travels with the interval. */
	it('writes a changed interval to the reminder along with the vehicle', async () => {
		const wrapper = await sheet(VEHICLE)
		const interval = dropdown(wrapper, 'Inspection interval')
		await interval.vm.$emit('update:modelValue', interval.props('options')[0])

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateEntry).toHaveBeenCalledWith('v-1', 'reminder', HU, {
			mode: 'date',
			due_date: '2027-05-31',
			recur_months: 12,
			warn_month_before: true,
			warn_month_start: false,
			warn_due_date: true,
		})
		expect(updateVehicle).toHaveBeenCalledTimes(1)
		expect(emitted(wrapper, 'saved')).toBeDefined()
	})

	it('leaves the reminder alone when the interval did not change', async () => {
		const wrapper = await sheet(VEHICLE)

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateEntry).not.toHaveBeenCalled()
		expect(updateVehicle).toHaveBeenCalledTimes(1)
	})

	/** A retry after the vehicle failed must not write the interval a second time on a spent token. */
	it('writes the interval once when the vehicle save is tried again', async () => {
		vi.mocked(updateVehicle).mockRejectedValueOnce(new Error('The server answered 500'))
		const wrapper = await sheet(VEHICLE)
		const interval = dropdown(wrapper, 'Inspection interval')
		await interval.vm.$emit('update:modelValue', interval.props('options')[0])

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()
		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(updateEntry).toHaveBeenCalledTimes(1)
		expect(updateVehicle).toHaveBeenCalledTimes(2)
	})

	/** The reminder's own token was refused; the next save goes out under the one read back. */
	it('reads the reminder back when its write was refused', async () => {
		vi.mocked(updateEntry).mockRejectedValueOnce(new ConflictError('Changed since you read it'))
		const wrapper = await sheet(VEHICLE)
		const interval = dropdown(wrapper, 'Inspection interval')
		await interval.vm.$emit('update:modelValue', interval.props('options')[0])
		vi.mocked(listReminders).mockResolvedValue([{ ...HU, updated_at: 1700000150 }])

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(wrapper.findComponent(NcNoteCard).props('text')).toBe('The HU/AU reminder was changed somewhere else while you had it open. Saving again writes this interval over that change.')
		expect(updateVehicle).not.toHaveBeenCalled()

		await saveButton(wrapper).vm.$emit('click')
		await flushPromises()

		expect(vi.mocked(updateEntry).mock.calls[1][2].updated_at).toBe(1700000150)
		expect(updateVehicle).toHaveBeenCalledTimes(1)
	})

	it('offers to add the HU/AU where the vehicle has none, and then shows its interval', async () => {
		vi.mocked(listReminders).mockResolvedValue([])
		const wrapper = await sheet(VEHICLE)
		expect(dropdown(wrapper, 'Inspection interval')).toBeUndefined()

		await button(wrapper, 'Add HU/AU reminder').vm.$emit('click')
		const sticker = /** @type {any} */ (wrapper.findComponent(InspectionSticker))
		expect(sticker.props('template')).toEqual(HU_AU)

		vi.mocked(listReminders).mockResolvedValue([HU])
		await sticker.vm.$emit('saved')
		await flushPromises()

		expect(wrapper.findComponent(InspectionSticker).exists()).toBe(false)
		expect(dropdown(wrapper, 'Inspection interval').props('modelValue').id).toBe(24)
	})

	it('says nothing of an inspection where the jurisdiction requires none', async () => {
		vi.mocked(reminderTemplates).mockResolvedValue([])
		const wrapper = await sheet(VEHICLE)

		expect(dropdown(wrapper, 'Inspection interval')).toBeUndefined()
		expect(button(wrapper, 'Add HU/AU reminder')).toBeUndefined()
	})

	it('reads no reminders for a vehicle still being created', async () => {
		await sheet()

		expect(reminderTemplates).not.toHaveBeenCalled()
		expect(listReminders).not.toHaveBeenCalled()
	})
})
