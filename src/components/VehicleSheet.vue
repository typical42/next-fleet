<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDateTimePickerNative from '@nextcloud/vue/components/NcDateTimePickerNative'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEllipsisedOption from '@nextcloud/vue/components/NcEllipsisedOption'
import NcFormBoxSwitch from '@nextcloud/vue/components/NcFormBoxSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { computed, onMounted, ref, watch } from 'vue'

import BookingRecipients from './BookingRecipients.vue'
import InspectionSticker from './InspectionSticker.vue'
import ReminderRecipients from './ReminderRecipients.vue'
import VehicleBudgets from './VehicleBudgets.vue'
import VehicleGrants from './VehicleGrants.vue'
import { ConflictError, RefusedError, getPreferences, getVehicle, listCostCentres, listReminders, reminderTemplates, settingsUrl } from '../services/api.js'
import { useVehiclesStore } from '../store/index.js'
import { usePreferencesStore } from '../store/preferences.js'
import { may } from '../utils/access.js'
import { centreOptions } from '../utils/costCentres.js'
import { formatDay, parseDay } from '../utils/dates.js'
import { decimalComplaint, formatCount, formatDecimal, moneyComplaint, moneySaved, parseDecimal, parseMoney, parseWhole } from '../utils/numbers.js'
import { consumptionUnitName, counterUnitName, gasUnitName, unitInSentence, volumeUnitName, volumeUnitSymbol } from '../utils/unitWords.js'
import { energyWord, jurisdictionWord, lifecycleWord } from '../utils/words.js'
import { CONSUMPTION, DISTANCE, GAS, VOLUME, unitsOf } from '../utils/units.js'
import { OFF_ROAD, REGISTRATION_HELP, addOnOptions, bodyOptions, categoryOptions, filterOptions, joinBody, joinCategory, splitBody, splitCategory, takesAddOn, typeOfCategory } from '../utils/registration.js'
import { INSPECTION, inspectionOf, rewrite } from '../utils/reminders.js'
import { t } from '../utils/l10n.js'
import { placeDropdown } from '../utils/dropdown.js'
import { retriedCreate, retriedEdit } from '../utils/retried.js'
import { failureWords } from '../utils/failures.js'

const props = defineProps({
	/**
	 * The vehicle to edit; without one the sheet creates a vehicle.
	 *
	 * @type {import('vue').PropType<import('../services/api.types.js').Vehicle|null>}
	 */
	vehicle: { type: Object, default: null },
})

const emit = defineEmits(['close', 'created', 'import', 'saved', 'units'])

const store = useVehiclesStore()
const preferences = usePreferencesStore()

const editing = computed(() => props.vehicle !== null)

// One ref per writable column (lib/Service/Entries/VehicleService.php WRITABLE). Numbers stay strings for
// the server to judge, so the sheet never blocks on validation - except the four decimals, which
// go out as the integer their column keeps.
const plate = ref(text(props.vehicle?.plate))
const displayName = ref(text(props.vehicle?.display_name))
const manufacturer = ref(text(props.vehicle?.manufacturer))
const model = ref(text(props.vehicle?.model))
const vin = ref(text(props.vehicle?.vin))
const tank = ref(decimalText(props.vehicle?.tank_ml, 3))
const battery = ref(decimalText(props.vehicle?.battery_wh, 3))
const purchasePrice = ref(decimalText(props.vehicle?.purchase_price, 2))
const residualEst = ref(decimalText(props.vehicle?.residual_est, 2))
const currency = ref(text(props.vehicle?.currency))
const color = ref(text(props.vehicle?.color))
const notes = ref(text(props.vehicle?.notes))
const firstReg = ref(parseDay(props.vehicle?.first_reg))
const disposedAt = ref(parseDay(props.vehicle?.disposed_at))
const reminderMail = ref(text(props.vehicle?.reminder_mail))
const counter = ref('')
/** How often the recipients were read; a revoke counts it up. */
const recipientsRead = ref(0)

const saving = ref(false)
const failure = ref('')
/**
 * The vehicle this sheet writes against: the prop until a refused write reads a newer one. The
 * prop never moves, so a retry sending its token would be refused forever.
 *
 * @type {import('vue').Ref<import('../services/api.types.js').Vehicle|null>}
 */
const held = ref(props.vehicle)
/**
 * The write refused because the row moved on (docs/architecture.md#concurrency), or null. Latched
 * rather than derived from `failure`: it tells the next attempt to read the vehicle back first.
 * Which write it was decides only the message.
 *
 * @type {import('vue').Ref<'save'|'delete'|null>}
 */
const refused = ref(null)
/**
 * The vehicle, once it exists. A create sheet asks for two writes - the vehicle and its first
 * Reading - and only the second one may fail on its own, so the first is never repeated.
 *
 * @type {import('vue').Ref<import('../services/api.types.js').Vehicle|null>}
 */
const created = ref(null)

// The two rows a create writes, named before they are sent: an answer lost on the way leaves the
// row written, and the retry is then that row again, with what was corrected written over it
// (docs/api.md#retried-creates).
const creations = { vehicle: retriedCreate(), reading: retriedCreate() }
// And the two an edit writes, each knowing its own try whose answer was lost (retriedEdit()).
const editions = { vehicle: retriedEdit(), interval: retriedEdit() }

/**
 * When the first Reading was last sent: a retry after a lost answer is that Reading, and keeps
 * the moment (src/components/entry/useOdometerFields.js).
 *
 * @type {{at: number, off: number}|null}
 */
let readingTaken = null

/** The countries the server registers, read once the sheet is up. @type {import('vue').Ref<{ key: string, name: string }[]>} */
const countries = ref([])

// Translated on render, like lifecycleWord() (docs/ui.md#languages).
const types = computed(() => [
	{ id: 'car', label: t('nextfleet', 'Car') },
	{ id: 'motorcycle', label: t('nextfleet', 'Motorcycle') },
	{ id: 'van', label: t('nextfleet', 'Van') },
	{ id: 'truck', label: t('nextfleet', 'Truck') },
	{ id: 'trailer', label: t('nextfleet', 'Trailer') },
	{ id: 'tractor', label: t('nextfleet', 'Tractor') },
	{ id: 'generator', label: t('nextfleet', 'Generator') },
])

const engines = computed(() => ['petrol', 'diesel', 'lpg', 'cng', 'electric', 'hybrid']
	.map((id) => ({ id, label: energyWord(id) })))

// An Engine classifies the drivetrain; Energy Types is the set the vehicle actually accepts, and
// hybrid is not one of them - a plug-in hybrid is `hybrid` / `[petrol, electric]` (CONTEXT.md).
const energies = computed(() => engines.value.filter((one) => one.id !== 'hybrid'))

// A distance, or engine hours for a tractor, which counts no distance. The vehicle keeps its
// values in the unit chosen here (docs/adr/0014-a-measured-value-keeps-its-unit.md).
const units = computed(() => ['km', 'mi', 'h'].map((id) => ({ id, label: counterUnitName(id) })))
// What a liquid is filled in, and the tank is measured in.
const volumes = computed(() => unitsOf(VOLUME).map((id) => ({ id, label: volumeUnitName(id) })))
// Offered only to a vehicle that takes CNG: nothing else counts in it.
const gases = computed(() => unitsOf(GAS).map((id) => ({ id, label: gasUnitName(id) })))
// How a liquid's consumption is shown. It holds no value, so it changes at any time.
const consumptions = computed(() => unitsOf(CONSUMPTION).map((id) => ({ id, label: consumptionUnitName(id) })))

const lifecycles = computed(() => ['active', 'laid_up', 'disposed']
	.map((id) => ({ id, label: lifecycleWord(id) })))

const jurisdictions = computed(() => countries.value
	.map(({ key, name }) => ({ id: key, label: jurisdictionWord(key, name) })))

const vehicleType = ref(chosen(types.value, props.vehicle?.vehicle_type ?? 'car'))
const engine = ref(chosen(engines.value, props.vehicle?.engine))
const energyTypes = ref((props.vehicle?.energy_types ?? [])
	.map((/** @type {string} */ id) => chosen(energies.value, id))
	.filter(Boolean))
// A new vehicle starts from the owner's defaults
// (docs/ui.md#details-that-decide-whether-it-feels-easy), read when the app opens.
const startUnits = props.vehicle ?? preferences.unitDefaults ?? {}
const odoUnit = ref(chosen(units.value, startUnits.odo_unit ?? 'km'))
const volumeUnit = ref(chosen(volumes.value, startUnits.volume_unit ?? 'l'))
const gasUnit = ref(chosen(gases.value, startUnits.gas_unit ?? 'kg'))
const consumptionUnit = ref(chosen(consumptions.value, startUnits.consumption_unit ?? 'l_100km'))
/** Each unit field by its column, with what it is picked from. */
const UNIT_FIELDS = {
	odo_unit: [odoUnit, units],
	volume_unit: [volumeUnit, volumes],
	gas_unit: [gasUnit, gases],
	consumption_unit: [consumptionUnit, consumptions],
}
/**
 * What each unit showed before the owner's defaults were known. A create leaves out a unit still
 * showing it, so the server applies the defaults the sheet could not read.
 *
 * @type {Record<string, string|undefined>|null}
 */
let guessed = editing.value || preferences.unitDefaults !== null
	? null
	: Object.fromEntries(Object.entries(UNIT_FIELDS).map(([field, [held]]) => [field, held.value?.id]))
// A unit touched is picked, even when it lands back on the guess: it freezes with the first value.
for (const [field, [held]] of Object.entries(UNIT_FIELDS)) {
	watch(held, () => {
		if (guessed !== null) {
			delete guessed[field]
		}
	})
}
const lifecycle = ref(chosen(lifecycles.value, props.vehicle?.lifecycle ?? 'active'))
const jurisdiction = ref(text(props.vehicle?.jurisdiction))
// Engine hours as a second counter beside the distance (docs/architecture.md#odometer-rules).
const countsHours = ref(props.vehicle?.second_unit === 'h')
const offersHours = computed(() => unitsOf(DISTANCE).includes(odoUnit.value?.id ?? ''))
// The gas unit is for CNG alone. A new vehicle takes its energies from the engine, as the server derives them.
const takesCng = computed(() => editing.value
	? energyTypes.value.some((one) => one.id === 'cng')
	: engine.value?.id === 'cng')
// Field J, its off-road suffix a switch of its own: nobody looks for `N3G` in a list.
const storedCategory = splitCategory(props.vehicle?.eu_category)
const categories = computed(() => categoryOptions(vehicleType.value?.id))
const category = ref(chosen(categories.value, storedCategory.code))
const offRoad = ref(storedCategory.offRoad)
const offersOffRoad = computed(() => OFF_ROAD.includes(category.value?.id ?? ''))
// Field 4, its add-on a list of its own, offered only after the codes that take one.
const storedBody = splitBody(props.vehicle?.body_type)
const bodies = computed(() => bodyOptions(joinCategory(category.value?.id ?? null, offRoad.value)))
const body = ref(chosen(bodies.value, storedBody.code))
const addOns = addOnOptions()
const addOn = ref(chosen(addOns, storedBody.addOn))
const offersAddOn = computed(() => takesAddOn(body.value?.id))

// The server refuses a body type its category does not take, so the sheet never sends one. The
// off-road switch counts too: SM is for off-road vehicles only.
watch(bodies, (offered) => {
	if (!offered.some((one) => one.id === body.value?.id)) {
		body.value = null
	}
})

// A hidden list holds nothing.
watch(offersAddOn, (offered) => {
	if (!offered) {
		addOn.value = null
	}
})

// A code the lists cannot show reads as an empty dropdown, and the server lets a stored misfit stand
// while other fields change (docs/architecture.md#data-model). Until one of the four is touched, the
// registration goes back as the server holds it rather than as the dropdowns show it (write()).
const registrationTouched = ref(false)
watch([category, offRoad, body, addOn], () => {
	registrationTouched.value = true
})
// A column nobody wrote is null, which means off (docs/architecture.md#data-model).
const logbookMode = ref(props.vehicle?.logbook_mode === true)
// The owner's alone (docs/api.md#costs); on unless switched off.
const costsShared = ref(props.vehicle?.costs_shared !== false)
// The owner's alone too (docs/api.md#booking-notices); the server sends them with every vehicle.
const bookingNotices = ref(props.vehicle?.booking_notices ?? [])
// The owner's alone (docs/api.md#booking-approval). The choice, never the bool: sent back as read,
// that would pin a vehicle that follows the owner's default.
const approvalRule = ref(props.vehicle?.booking_approval_rule ?? 'default')
// The owner's default as the sheet read it on opening; null until then. The app's copy and the
// vehicle's are as old as the page, and Settings opens in another tab.
const freshApproval = ref(/** @type {boolean|null} */ (null))
// What "as for all my vehicles" makes of it now: the fresh read once there is one; before it, a
// vehicle that follows says it itself and the app's settings say it for one that does not.
const ownerApproval = computed(() => freshApproval.value ?? (props.vehicle?.booking_approval_rule === 'default'
	? props.vehicle?.booking_approval === true
	: preferences.bookingApproval))
const approvalRules = computed(() => [
	{ id: 'default', label: ownerApproval.value ? t('nextfleet', 'As for all my vehicles (now: on)') : t('nextfleet', 'As for all my vehicles (now: off)') },
	// TRANSLATORS: an answer to "Bookings need approval": they always do.
	{ id: 'always', label: t('nextfleet', 'Always') },
	// TRANSLATORS: an answer to "Bookings need approval": they never do.
	{ id: 'never', label: t('nextfleet', 'Never') },
])
const approvalChoice = computed(() => chosen(approvalRules.value, approvalRule.value))
// Whether bookings wait for an answer by the choice as it now stands, saved or not: the access list
// offers Take it now per driver only then.
const approves = computed(() => approvalRule.value === 'always' || (approvalRule.value === 'default' && ownerApproval.value))
// The fleet settings wait for somebody else to have had access: a freelancer's own car shows none
// (docs/adr/0012-nextfleet-also-serves-a-small-fleet.md). Either read can say so first: a re-read
// after a refused save (current()), or the vehicle the screen reads again after the first grant.
const everShared = computed(() => held.value?.ever_granted === true || props.vehicle?.ever_granted === true)

/**
 * The read the hidden fields last took. A unit that differs from it was picked while its field
 * showed, and a read does not take it back.
 *
 * @type {any}
 */
let followed = props.vehicle

/**
 * A field the sheet hides is nobody's choice on this screen, so it takes each newer read: a save
 * writes it as last read, never back over a change made elsewhere, and it shows as stored once it
 * appears. A unit picked before its field hid stays, as on the entry sheet; the fleet settings
 * never showed, so they hold no pick. Nothing is typed, so an untouched sheet stays untouched.
 *
 * @param {any} fresh - the vehicle just read
 * @param {boolean} hours - whether an hour counter hides the consumption, before this read or after
 */
function followHidden(fresh, hours) {
	if (!fresh || (fresh.updated_at ?? 0) < (followed?.updated_at ?? 0)) {
		return
	}
	const untouched = pristine.value
	if (followed?.ever_granted !== true) {
		costsShared.value = fresh.costs_shared !== false
		bookingNotices.value = fresh.booking_notices ?? []
		approvalRule.value = fresh.booking_approval_rule ?? 'default'
	}
	if (!takesCng.value && gasUnit.value?.id === followed?.gas_unit) {
		gasUnit.value = chosen(gases.value, fresh.gas_unit) ?? gasUnit.value
	}
	if (hours && consumptionUnit.value?.id === followed?.consumption_unit) {
		consumptionUnit.value = chosen(consumptions.value, fresh.consumption_unit) ?? consumptionUnit.value
	}
	followed = fresh
	if (untouched) {
		untyped.value = typed()
	}
}
// The screen's copy, read again after the first grant (granted()) or by a refresh. The re-read of a
// refused save follows in the watch on `held` below.
watch(() => props.vehicle, (fresh) => followHidden(fresh, odoUnit.value?.id === 'h'), { flush: 'sync' })
// The default a new entry takes, of the owner's list (docs/api.md#cost-centres). Asked only where the
// owner uses cost centres; hidden, it saves as it was read.
const offersCentres = computed(() => props.vehicle?.uses_cost_centres === true)
const costCentre = ref(props.vehicle?.cost_centre_uuid ?? null)
/** Every cost-centre list the session reads; empty until read. @type {import('vue').Ref<import('../services/api.types.js').CostCentre[]>} */
const centres = ref([])
const centreChoices = computed(() => centreOptions(centres.value, props.vehicle?.user_id, props.vehicle?.cost_centre_uuid ?? null))
const centreChoice = computed(() => centreChoices.value.find((one) => one.id === costCentre.value) ?? null)

/**
 * Whether switching the mode off has been confirmed. The switch itself is not intercepted: the
 * question stands before the save, the moment anything is written.
 */
const confirmedOff = ref(false)

// Switching the mode off ends the period its trips are read under (docs/architecture.md#logbook-mode),
// so it is asked about; switching on takes nothing away. Derived, so putting the switch back
// answers it. Checked against `held`, not the prop: somebody else switching the mode on meanwhile
// turns a plain save into a switch-off.
const askingOff = computed(() => held.value?.logbook_mode === true && !logbookMode.value && !confirmedOff.value)

// A confirmation does not outlive the switch going back on: a second switch-off is asked again.
watch(logbookMode, (on) => {
	if (on) {
		confirmedOff.value = false
	}
})

/**
 * The units the edit refuses (docs/api.md, `units_frozen`): shown read-only. Only the server knows
 * the deleted rows that hold them.
 */
const frozen = computed(() => held.value?.units_frozen ?? { odo_unit: false, volume_unit: false, gas_unit: false })
// The gas field hides without CNG, and the line would point at nothing.
const showsFrozen = computed(() => frozen.value.odo_unit || frozen.value.volume_unit || (takesCng.value && frozen.value.gas_unit))
/** Whether the type last chosen suggested a counter unit that a frozen counter kept from it. */
const keptCounter = ref(false)

// A frozen unit goes back as the vehicle now held has it: its field is read-only, and a value from
// before a re-read would be refused again. A hidden field follows too (followHidden()). Sync, so
// the save right after the re-read sends both.
watch(held, (fresh) => {
	const hours = odoUnit.value?.id === 'h'
	for (const [field, [select, options]] of Object.entries(UNIT_FIELDS)) {
		if (fresh?.units_frozen?.[/** @type {'odo_unit'|'volume_unit'|'gas_unit'} */ (field)] === true) {
			select.value = chosen(options.value, /** @type {any} */ (fresh)[field]) ?? select.value
		}
	}
	followHidden(fresh, hours || odoUnit.value?.id === 'h')
}, { flush: 'sync' })

/**
 * The type, and the unit it suggests: hours for a tractor or a generator, kilometres otherwise.
 * Never on a frozen counter, nor beside an hour counter that holds values.
 *
 * @param {{ id: string, label: string }|null} option - the type chosen
 */
function chooseType(option) {
	vehicleType.value = option
	keptCounter.value = false
	if (option === null) {
		return
	}

	// A car in miles stays in miles as a van; only hours give way, to the owner's distance.
	const distance = odoUnit.value?.id === 'h' ? preferences.unitDefaults?.odo_unit ?? 'km' : odoUnit.value?.id
	const suggested = ['tractor', 'generator'].includes(option.id) ? 'h' : distance
	if (frozen.value.odo_unit || (held.value?.second_value ?? null) !== null) {
		keptCounter.value = suggested !== odoUnit.value?.id
		return
	}
	odoUnit.value = chosen(units.value, suggested)
}

/**
 * The category, and the type it makes plain - which the user may still change. A type it agrees
 * with is left alone, and with it the unit chosen for it. Nothing flows back from the type: an M2
 * says bus, and the app has no bus.
 *
 * @param {{ id: string, label: string }|null} option - the category chosen
 */
function chooseCategory(option) {
	category.value = option
	// A hidden switch holds nothing.
	if (!offersOffRoad.value) {
		offRoad.value = false
	}
	const type = typeOfCategory(option?.id)
	if (type !== null && type !== vehicleType.value?.id) {
		chooseType(chosen(types.value, type))
	}
}

/**
 * What the fields hold, raw: the import takes this sheet's place (src/views/VehicleView.vue), so it
 * waits until nothing typed would be lost. Not fields(), which throws on a half-typed decimal.
 *
 * @return {string} the fields, comparable
 */
function typed() {
	return JSON.stringify([
		plate.value, displayName.value, manufacturer.value, model.value, vin.value, tank.value, battery.value,
		purchasePrice.value, residualEst.value, currency.value, color.value, notes.value,
		formatDay(firstReg.value), formatDay(disposedAt.value), reminderMail.value,
		vehicleType.value?.id, engine.value?.id, energyTypes.value.map((/** @type {{ id: string }} */ one) => one.id),
		odoUnit.value?.id, volumeUnit.value?.id, gasUnit.value?.id, consumptionUnit.value?.id, lifecycle.value?.id, jurisdiction.value, countsHours.value, logbookMode.value,
		category.value?.id, offRoad.value, body.value?.id, addOn.value?.id, costsShared.value, bookingNotices.value,
		approvalRule.value, costCentre.value,
	])
}
const untyped = ref(typed())
const pristine = computed(() => typed() === untyped.value)

// The disposal day belongs to a disposed vehicle only; fields() clears it for any other.
const disposing = computed(() => lifecycle.value?.id === 'disposed')

const country = computed(() => jurisdictions.value.find((one) => one.id === jurisdiction.value) ?? null)

/**
 * The inspection template the vehicle's jurisdiction offers, or null where it requires none.
 *
 * @type {import('vue').Ref<import('../services/api.types.js').ReminderTemplate|null>}
 */
const inspection = ref(null)
/**
 * The open HU/AU reminder, at the token the interval is written against. Moves on when that
 * write lands, so a retry of the vehicle does not write it twice.
 *
 * @type {import('vue').Ref<import('../services/api.types.js').Reminder|null>}
 */
const inspected = ref(null)
/** Whether the sticker question is open in the sheet. */
const adding = ref(false)

/**
 * @param {number} months - an inspection interval
 * @return {{ id: number, label: string }} it as the dropdown offers it
 */
function intervalOption(months) {
	return { id: months, label: t('nextfleet', '{months} months', { months }) }
}

// Yearly or every two years is what the law sets by weight and use, which the vehicle does not
// carry (lib/Jurisdiction/De/InspectionScheme.php); an interval set elsewhere is kept on offer.
const intervals = computed(() => [...new Set([12, 24, inspected.value?.recur_months ?? 12])]
	.sort((a, b) => a - b)
	.map(intervalOption))
const interval = ref(null)
// A reminder by counter alone has no interval in months to show.
const showsInterval = computed(() => inspected.value !== null && inspected.value.mode !== 'odo')

// Says what the click does: while the token is stale it overwrites somebody's change, whatever else
// failed on top.
const action = computed(() => {
	if (refused.value !== null) {
		return t('nextfleet', 'Save anyway')
	}

	if (failure.value) {
		return t('nextfleet', 'Try again')
	}

	return editing.value ? t('nextfleet', 'Save') : t('nextfleet', 'Add vehicle')
})

// An error is something the user has to answer for; a warning cost them nothing. What a create
// that landed adds comes after (note).
const said = computed(() => {
	// Only the second write of a create can be repeated: the vehicle is already there.
	if (failure.value) {
		return created.value && !creations.reading.landed.value
			? { type: 'warning', text: t('nextfleet', 'The vehicle was added, but its counter reading was not: {reason}', { reason: failure.value }) }
			: { type: 'error', text: failure.value }
	}

	// The server's English names a column; this says what happened and what repeating the click now
	// does, which differs for a save and a delete.
	if (refused.value === 'save') {
		return { type: 'warning', text: t('nextfleet', 'This vehicle was changed somewhere else while you had it open. Saving again writes your values over that change.') }
	}

	if (refused.value === 'delete') {
		return { type: 'warning', text: t('nextfleet', 'This vehicle was changed somewhere else while you had it open. Deleting again removes it as it now stands.') }
	}

	return { type: 'error', text: '' }
})

// A refused correction after the retry, whatever refused it, leaves the vehicle or the first Reading
// the lost try wrote standing.
const note = computed(() => (said.value.text !== '' && (creations.vehicle.behind.value || creations.reading.behind.value)
	? { ...said.value, text: `${said.value.text} ${t('nextfleet', 'This was saved already, without your last changes.')}` }
	: said.value))

/**
 * The countries an edit picks from and the owner's default, read from the settings route. The
 * vehicle's own key is added: a country a later release dropped is still the one it is kept under,
 * and what the dropdown says is what the next save writes.
 */
onMounted(async () => {
	if (!editing.value) {
		await startFromDefaults()
		return
	}

	readInspection()
	readCentres()
	try {
		const settings = await getPreferences()
		countries.value = settings.jurisdictions
		if (typeof settings.preferences.booking_approval === 'boolean') {
			freshApproval.value = settings.preferences.booking_approval
		}
	} catch {
		// A convenience; the vehicle's own country is added below.
	}

	const own = jurisdiction.value
	if (own !== '' && !countries.value.some((one) => one.key === own)) {
		countries.value = [...countries.value, { key: own, name: own }]
	}
})

/**
 * Only a sheet opened before the app read the preferences waits for them. Unread, the server
 * applies them (unitsToSend()).
 */
async function startFromDefaults() {
	if (guessed === null) {
		return
	}
	try {
		await preferences.load()
	} catch {
		return
	}
	// A unit the owner picked meanwhile stays.
	for (const [field, [held, options]] of Object.entries(UNIT_FIELDS)) {
		if (held.value?.id === guessed[field]) {
			held.value = chosen(options.value, preferences.unitDefaults?.[field]) ?? held.value
		}
	}
	guessed = null
}

/** @return {Record<string, string>} the units a create sends: each one picked or known */
function unitsToSend() {
	return Object.fromEntries(Object.entries(UNIT_FIELDS)
		.filter(([field, [held]]) => guessed === null || held.value?.id !== guessed[field])
		.map(([field, [held]]) => [field, held.value?.id ?? '']))
}

/**
 * Reads whether the vehicle needs an HU/AU and which reminder carries it. It answers for the
 * vehicle as saved: a country changed in this sheet counts once it is.
 */
async function readInspection() {
	try {
		const [offered, reminders] = await Promise.all([reminderTemplates(props.vehicle.uuid), listReminders(props.vehicle.uuid)])
		inspection.value = offered.find((one) => one.key === INSPECTION) ?? null
		inspected.value = inspectionOf(reminders)
		interval.value = inspected.value?.recur_months ? intervalOption(inspected.value.recur_months) : null
	} catch {
		// A convenience; the vehicle's own fields are what the sheet is for.
	}
}

/** The cost centres the default is picked from. Without them the default stays as it was read. */
async function readCentres() {
	if (!offersCentres.value) {
		return
	}
	try {
		centres.value = await listCostCentres()
	} catch {
		// A convenience, as the countries are.
	}
}

/** The first grant changes `ever_granted`, which the vehicle screen shows Bookings by. */
function granted() {
	if (!props.vehicle.ever_granted) {
		store.refresh(props.vehicle.uuid)
	}
}

/** The question in the sheet wrote the reminder; its interval now belongs here. */
function added() {
	adding.value = false
	readInspection()
}

/**
 * The interval is the HU/AU reminder's recurrence, so a change is an edit of that reminder - a
 * full replace, with the rest of it as it stands (docs/architecture.md#reminder-engine).
 */
async function writeInterval() {
	const reminder = inspected.value
	if (reminder === null || interval.value === null || interval.value.id === reminder.recur_months) {
		return
	}

	try {
		inspected.value = await store.revise(props.vehicle.uuid, 'reminder', reminder, { ...rewrite(reminder), recur_months: interval.value.id }, editions.interval)
	} catch (error) {
		if (!(error instanceof ConflictError)) {
			throw error
		}
		// Read back so the next save goes out under the current token; the interval on screen wins,
		// as every other field of this sheet does.
		inspected.value = inspectionOf(await listReminders(props.vehicle.uuid))
		throw new Error(t('nextfleet', 'The HU/AU reminder was changed somewhere else while you had it open. Saving again writes this interval over that change.'))
	}
}

/**
 * Every writable column, as the API spells it. Sent whole rather than as a diff: `apply()` writes
 * what the payload names, so an emptied field travels empty to be cleared. `retention_months` is
 * not asked, since nothing purges yet (docs/legal.md); it travels as it was read.
 *
 * @param {import('../services/api.types.js').Vehicle} read - the vehicle as current() read it
 * @return {Record<string, unknown>} the vehicle's new state
 */
function fields(read) {
	return {
		plate: plate.value,
		display_name: displayName.value,
		manufacturer: manufacturer.value,
		model: model.value,
		vehicle_type: vehicleType.value?.id ?? '',
		eu_category: registrationTouched.value ? joinCategory(category.value?.id ?? null, offRoad.value) : text(read.eu_category),
		body_type: registrationTouched.value ? joinBody(body.value?.id ?? null, addOn.value?.id ?? null) : text(read.body_type),
		engine: engine.value?.id ?? '',
		energy_types: energyTypes.value.map((/** @type {{ id: string }} */ one) => one.id),
		tank_ml: decimal(tank, 3, t('nextfleet', 'That is not a tank size.')),
		battery_wh: decimal(battery, 3, t('nextfleet', 'That is not a battery capacity.')),
		first_reg: formatDay(firstReg.value),
		// Cleared here rather than by a watcher, so that toggling the lifecycle twice does not
		// throw away a day the user typed in between.
		disposed_at: disposing.value ? formatDay(disposedAt.value) : '',
		vin: vin.value,
		odo_unit: odoUnit.value?.id ?? '',
		volume_unit: volumeUnit.value?.id ?? '',
		gas_unit: gasUnit.value?.id ?? '',
		consumption_unit: consumptionUnit.value?.id ?? '',
		second_unit: offersHours.value && countsHours.value ? 'h' : '',
		purchase_price: money(purchasePrice, t('nextfleet', 'That is not a purchase price.'), props.vehicle?.purchase_price),
		residual_est: money(residualEst, t('nextfleet', 'That is not a residual value.'), props.vehicle?.residual_est),
		currency: currencyCode(currency.value),
		jurisdiction: jurisdiction.value,
		logbook_mode: logbookMode.value,
		lifecycle: lifecycle.value?.id ?? '',
		color: color.value,
		notes: notes.value,
		reminder_mail: reminderMail.value,
		...(offersCentres.value ? { cost_centre_uuid: costCentre.value } : {}),
		// Left out for anyone else: the save spreads the vehicle current() read, which carries it as stored.
		...(may(props.vehicle, 'own') ? { costs_shared: costsShared.value, booking_notices: bookingNotices.value, booking_approval_rule: approvalRule.value } : {}),
	}
}

/**
 * @param {string} field - the field's label
 * @param {number} max - VehicleService::WRITABLE's length
 * @return {string} the refusal of a text too long for its column
 */
function tooLong(field, max) {
	return t('nextfleet', 'The field {field} takes {max} characters at most.', { field, max: formatCount(max) })
}

/**
 * Why a unit stays, by the column a `unit_in_use` refusal names.
 *
 * @type {Record<string, () => string>}
 */
const UNITS_KEPT = {
	odo_unit: () => t('nextfleet', 'The counter unit cannot change any more: readings, trips, reminders or handovers are already recorded in it for this vehicle.'),
	volume_unit: () => t('nextfleet', 'The volume unit cannot change any more: fill-ups or a tank size are already recorded in it for this vehicle.'),
	gas_unit: () => t('nextfleet', 'The gas unit cannot change any more: CNG fill-ups are already recorded in it for this vehicle.'),
}

/**
 * VehicleService's refusals a person can run into, by its English words; the rest show as sent.
 *
 * @type {Record<string, () => string>}
 */
const REFUSALS = {
	'plate is longer than 32 characters': () => tooLong(t('nextfleet', 'Registration plate'), 32),
	'display_name is longer than 64 characters': () => tooLong(t('nextfleet', 'Display name'), 64),
	'manufacturer is longer than 64 characters': () => tooLong(t('nextfleet', 'Manufacturer'), 64),
	'model is longer than 64 characters': () => tooLong(t('nextfleet', 'Model'), 64),
	'vin is longer than 32 characters': () => tooLong(t('nextfleet', 'VIN'), 32),
	'color is longer than 32 characters': () => tooLong(t('nextfleet', 'Colour'), 32),
	'notes is longer than 10000 characters': () => tooLong(t('nextfleet', 'Notes'), 10000),
}

/**
 * One attempt at a write this sheet asks for. A failure leaves the sheet open with every value
 * intact and offers the retry - the open sheet is the queue (docs/ui.md#the-entry-sheet-in-detail).
 *
 * @param {() => Promise<void>} work - the write to try
 * @param {'save'|'delete'} kind - which write it is, for the message a refusal gets
 */
async function attempt(work, kind) {
	saving.value = true
	failure.value = ''
	try {
		await work()
	} catch (error) {
		if (error instanceof ConflictError) {
			refused.value = kind
		} else if (error instanceof RefusedError && error.reason === 'currency_in_use') {
			failure.value = t('nextfleet', 'The currency cannot change any more: costs or a budget are already recorded in it for this vehicle. If only a budget holds it, the owner can delete the budget.')
		} else if (error instanceof RefusedError && error.reason === 'unit_in_use') {
			// The server's words start with the column it kept (VehicleService::update()).
			const kept = error.message.split(' ')[0]
			// The vehicle the sheet opened with did not know yet; the field locks at what is held.
			if (held.value !== null && kept in UNITS_KEPT) {
				held.value = { ...held.value, units_frozen: { ...frozen.value, [kept]: true } }
			}
			failure.value = [
				UNITS_KEPT[kept]?.() ?? UNITS_KEPT.odo_unit(),
				props.vehicle && may(props.vehicle, 'own') ? t('nextfleet', 'Cancel, then use "Change units…" instead.') : '',
			].filter(Boolean).join(' ')
		} else {
			failure.value = REFUSALS[error.message]?.() ?? failureWords(error)
		}
	} finally {
		saving.value = false
	}
}

/**
 * The edit or the create. An unanswered question holds it; the greyed button only shows this rule.
 */
function save() {
	if (askingOff.value) {
		return Promise.resolve()
	}

	return attempt(editing.value ? write : add, 'save')
}

/**
 * Nothing asks "are you sure?": the way back is the undo toast the screen shows
 * (docs/ui.md#the-entry-sheet-in-detail).
 */
function remove() {
	return attempt(erase, 'delete')
}

/**
 * The vehicle the next write is checked against. After a refused one it is read back first, so
 * the attempt goes out under the token that is actually current.
 *
 * @return {Promise<import('../services/api.types.js').Vehicle>} the vehicle as the server now holds it
 */
async function current() {
	if (refused.value !== null) {
		// Not through the store: the answer may be a vehicle the overview no longer lists, and
		// storing it would take this screen away under the open sheet (src/App.vue).
		held.value = await getVehicle(held.value.uuid)
		refused.value = null
	}

	return held.value
}

/**
 * The edit: one write, checked against `updated_at`. What is on screen wins. The question is asked
 * again after current(): a vehicle read back may now be under the mode.
 */
async function write() {
	const vehicle = await current()
	// Read before anything is written: a field nobody can read stops the save before the interval.
	const changed = fields(vehicle)
	if (askingOff.value) {
		return
	}

	await writeInterval()
	const saved = await editions.vehicle.send(
		changed,
		vehicle,
		(row, sent) => store.save({ ...row, ...sent }),
		() => getVehicle(vehicle.uuid),
	)
	// A lost try that landed is answered by the read back, which store.save() did not see.
	store.upsert(saved)
	if ((vehicle.logbook_mode === true) !== (saved.logbook_mode === true)) {
		// A flip answers the overview's logbook question too (src/components/CompleteHint.vue).
		// Silent: an unstored answer costs one more question.
		preferences.dismissLogbook(saved.uuid).catch(() => {})
	}
	emit('saved', saved)
}

/**
 * The delete. It emits nothing: the vehicle leaving the fleet unmounts this sheet (src/App.vue),
 * and the way back is the store's undo (src/components/UndoToast.vue).
 */
async function erase() {
	await store.remove(await current())
}

/** The create: five fields, then the counter as a first Reading. */
async function add() {
	// Nothing to read back, unlike current() (docs/ui.md#the-entry-sheet-in-detail).
	refused.value = null
	// Judged before anything is written: an unreadable counter is a question for the driver, not a
	// vehicle created without it.
	const number = counter.value.trim() === '' ? null : parseWhole(counter.value)
	if (counter.value.trim() !== '' && number === null) {
		throw new Error(t('nextfleet', 'That is not a counter reading.'))
	}

	if (created.value === null) {
		created.value = await creations.vehicle.send(
			{
				plate: plate.value,
				display_name: displayName.value,
				manufacturer: manufacturer.value,
				model: model.value,
				engine: engine.value?.id ?? '',
				vehicle_type: vehicleType.value?.id ?? '',
				...unitsToSend(),
			},
			(sent) => store.create(sent),
			(row, corrected) => store.save({ ...row, ...corrected }),
		)
	}

	if (number !== null) {
		const vehicle = created.value.uuid
		if (readingTaken === null || !creations.reading.unsure.value) {
			readingTaken = { at: Math.floor(Date.now() / 1000), off: -new Date().getTimezoneOffset() }
		}
		await creations.reading.send(
			{ value: number, read_at: readingTaken.at, read_at_off: readingTaken.off },
			(sent) => store.createReading(vehicle, sent),
			(row, corrected) => store.revise(vehicle, 'odometer', row, corrected),
		)
	}

	emit('created', created.value)
}

/**
 * Carries the `.stop` for the Escape that dismisses a native date picker: Chromium also delivers
 * the keydown to the input, which would close the sheet. Nothing says whether a picker is open, so
 * the field always keeps the key.
 */
function keepPicker() {}

/** A sheet that is mid-save has values nobody has an answer for yet, so it does not close. */
function requestClose() {
	if (!saving.value) {
		emit('close')
	}
}

/**
 * @param {unknown} value - a column as the API stated it
 * @return {string} it as a field holds it; an absent column is an empty field
 */
function text(value) {
	return value === null || value === undefined ? '' : String(value)
}

/**
 * @param {number|null|undefined} value - the column's integer: thousandths of a volume, watt-hours, cents
 * @param {number} places - how many of its digits are decimals
 * @return {string} the field's text, in the volume unit, kWh or the currency
 */
function decimalText(value, places) {
	return value === null || value === undefined ? '' : formatDecimal(value, places)
}

/**
 * A decimal as typed, as the integer its column keeps. Checked here: the server would refuse `55,5`
 * in words about thousandths the field does not show.
 *
 * @param {import('vue').Ref<string>} input - the field
 * @param {number} places - how many decimals the column keeps
 * @param {string} complaint - what to say when it cannot be read
 * @return {number|string} the number, or the empty field that clears the column
 * @throws {Error} when the field says something that is not a number
 */
function decimal(input, places, complaint) {
	return readField(input, (text) => parseDecimal(text, places), (text) => decimalComplaint(text, complaint))
}

/**
 * Money as typed, in the decimals of the currency field as it stands, so an amount typed beside a
 * new code takes that code's decimals. A field still showing what the vehicle was opened with
 * saves that (parseMoney()).
 *
 * @param {import('vue').Ref<string>} input - the field
 * @param {string} complaint - what to say when it cannot be read
 * @param {number|null|undefined} stored - the column as the sheet opened on it
 * @return {number|string} the hundredths, or the empty field that clears the column
 * @throws {Error} when the field says something that is not a number
 */
function money(input, complaint, stored) {
	return readField(input, (text) => parseMoney(text, currency.value, stored ?? null), (text) => moneyComplaint(text, currency.value, complaint))
}

/**
 * @param {import('vue').Ref<string>} input - the field
 * @param {(text: string) => number|null} parse - what reads it
 * @param {(text: string) => string} complain - what to say when it cannot be read
 * @return {number|string} the number, or the empty field that clears the column
 * @throws {Error} when the field says something that is not a number
 */
function readField(input, parse, complain) {
	if (input.value.trim() === '') {
		return ''
	}

	const number = parse(input.value)
	if (number === null) {
		throw new Error(complain(input.value))
	}

	return number
}

/**
 * The currency as the server keeps it (lib/Service/Entries/VehicleService.php), asked about here so a sign
 * gets words rather than the server's English. One stored before that check goes back untouched.
 *
 * @param {string} typed - the field
 * @return {string} the code in capitals, or the empty field that clears the column
 * @throws {Error} when the field is not three letters
 */
function currencyCode(typed) {
	if (typed !== '' && typed === text(props.vehicle?.currency)) {
		return typed
	}
	const code = typed.trim().toUpperCase()
	if (code !== '' && !/^[A-Z]{3}$/.test(code)) {
		throw new Error(t('nextfleet', 'That is not a currency code such as EUR.'))
	}

	return code
}

/**
 * @param {{ id: string, label: string }[]} options - what the dropdown offers
 * @param {string|null|undefined} id - the code the vehicle carries
 * @return {{ id: string, label: string }|null} the option for it, or nothing
 */
function chosen(options, id) {
	return options.find((one) => one.id === id) ?? null
}
</script>

<template>
	<NcDialog :name="editing ? t('nextfleet', 'Edit vehicle') : t('nextfleet', 'New vehicle')"
		:open="true"
		:size="editing ? 'normal' : 'small'"
		@update:open="requestClose">
		<!-- NcDialog's Escape is a useHotKey, which skips keystrokes in text fields, and the sheet
		     opens with the caret in one. Caught here, it keeps the mid-save guard; an open
		     NcSelect stops it first. -->
		<div class="sheet"
			:class="{ 'sheet--roomy': editing }"
			@keydown.esc.stop="requestClose">
			<NcNoteCard v-if="note.text"
				class="sheet__wide"
				:type="note.type"
				:text="note.text" />

			<!-- Creating asks for five fields, not twelve: the rest arrives through the vehicle's
			     own edit sheet and the hint that points at it
			     (docs/ui.md#details-that-decide-whether-it-feels-easy). Only the edit has sections
			     to tell apart. -->
			<section class="sheet__section">
				<h3 v-if="editing" class="sheet__wide sheet__heading">
					{{ t('nextfleet', 'Vehicle') }}
				</h3>
				<NcTextField v-model="plate"
					:label="t('nextfleet', 'Registration plate')"
					:disabled="saving || !!created"
					autofocus />
				<NcTextField v-model="displayName"
					:label="t('nextfleet', 'Display name')"
					:disabled="saving || !!created" />
				<NcTextField v-model="manufacturer"
					:label="t('nextfleet', 'Manufacturer')"
					:disabled="saving || !!created" />
				<NcTextField v-model="model"
					:label="t('nextfleet', 'Model')"
					:disabled="saving || !!created" />
				<NcSelect v-model="engine"
					:options="engines"
					:input-label="t('nextfleet', 'Engine')"
					:disabled="saving || !!created || creations.vehicle.unsure.value"
					:searchable="false"
					:calculate-position="placeDropdown"
					label="label" />
				<!-- The retry's edit derives no energies from the engine (VehicleService::insert()),
				     so an engine changed after a lost answer would leave the lost try's. -->
				<p v-if="creations.vehicle.unsure.value" class="sheet__wide sheet__hint">
					{{ t('nextfleet', 'The last save may have gone through, so the engine stays until a save succeeds.') }}
				</p>
				<!-- Type and unit sit with the counter on a create, because the number means
				     nothing without them. Both come prefilled, so they cost no field
				     (docs/ui.md#details-that-decide-whether-it-feels-easy). -->
				<NcSelect :model-value="vehicleType"
					:options="types"
					:input-label="t('nextfleet', 'Vehicle type')"
					:disabled="saving || !!created"
					:clearable="false"
					label="label"
					:searchable="false"
					:calculate-position="placeDropdown"
					@update:model-value="chooseType" />
				<p v-if="keptCounter" class="sheet__wide sheet__hint">
					{{ t('nextfleet', 'The counter stays in {unit}: values are already recorded in it.', { unit: unitInSentence(odoUnit?.id ?? '') }) }}
				</p>
				<!-- The registration codes are data beside the type, which drives the rules; choosing one
				     may pre-fill the type. Edited only: nobody has the certificate at hand on a create. -->
				<fieldset v-if="editing" class="sheet__wide sheet__registration">
					<legend>{{ t('nextfleet', 'Registration') }}</legend>
					<NcSelect :model-value="category"
						:options="categories"
						:input-label="t('nextfleet', 'EU vehicle category')"
						:disabled="saving"
						:filter="filterOptions"
						:selectable="(option) => !option.header"
						label="label"
						searchable
						:calculate-position="placeDropdown"
						@update:model-value="chooseCategory">
						<template #option="option">
							<strong v-if="option.header">{{ option.label }}</strong>
							<NcEllipsisedOption v-else :name="option.label" />
						</template>
					</NcSelect>
					<NcFormBoxSwitch v-if="offersOffRoad"
						v-model="offRoad"
						:label="t('nextfleet', 'Off-road vehicle (G)')"
						:description="t('nextfleet', 'Adds the letter G to the category, for a vehicle that is built to drive off the road.')"
						:disabled="saving" />
					<a class="sheet__help"
						:href="REGISTRATION_HELP"
						target="_blank"
						rel="noopener noreferrer">{{ t('nextfleet', 'Field J on the registration certificate') }}</a>
					<!-- Closed without a category, and for one that has no body codes (L, T, C, R, S). -->
					<NcSelect v-model="body"
						:options="bodies"
						:input-label="t('nextfleet', 'EU body type')"
						:disabled="saving || bodies.length === 0"
						:filter="filterOptions"
						:selectable="(option) => !option.header"
						searchable
						:calculate-position="placeDropdown"
						label="label">
						<template #option="option">
							<strong v-if="option.header">{{ option.label }}</strong>
							<NcEllipsisedOption v-else :name="option.label" />
						</template>
					</NcSelect>
					<NcSelect v-if="offersAddOn"
						v-model="addOn"
						:options="addOns"
						:input-label="t('nextfleet', 'Body add-on')"
						:disabled="saving"
						:filter="filterOptions"
						searchable
						:calculate-position="placeDropdown"
						label="label">
						<template #option="option">
							<NcEllipsisedOption :name="option.label" />
						</template>
					</NcSelect>
					<a class="sheet__help"
						:href="REGISTRATION_HELP"
						target="_blank"
						rel="noopener noreferrer">{{ t('nextfleet', 'Field 4 on the registration certificate (EU body code)') }}</a>
				</fieldset>
				<NcSelect v-model="odoUnit"
					:options="units"
					:input-label="t('nextfleet', 'Counter unit')"
					:disabled="saving || !!created || frozen.odo_unit"
					:clearable="false"
					:searchable="false"
					:calculate-position="placeDropdown"
					label="label" />
				<NcTextField v-if="!editing"
					v-model="counter"
					:label="t('nextfleet', 'Counter reading')"
					:disabled="saving"
					inputmode="numeric" />

				<!-- Switching off hides the hour field and keeps the hour Readings. Beside the unit,
				     whose second counter it is. -->
				<NcFormBoxSwitch v-if="editing && offersHours"
					v-model="countsHours"
					:label="t('nextfleet', 'Also counts engine hours')"
					:description="t('nextfleet', 'Energy, maintenance and odometer entries also ask for the engine hours. If you switch this off, the recorded hours stay.')"
					:disabled="saving" />
				<!-- The other units beside the counter's, in the create sheet too. Each one freezes with
				     its first value; the server says so (UNITS_KEPT). -->
				<NcSelect v-model="volumeUnit"
					:options="volumes"
					:input-label="t('nextfleet', 'Volume unit')"
					:disabled="saving || !!created || frozen.volume_unit"
					:clearable="false"
					:searchable="false"
					:calculate-position="placeDropdown"
					label="label" />
				<NcSelect v-if="takesCng"
					v-model="gasUnit"
					:options="gases"
					:input-label="t('nextfleet', 'Gas unit')"
					:disabled="saving || !!created || frozen.gas_unit"
					:clearable="false"
					:searchable="false"
					:calculate-position="placeDropdown"
					label="label" />
				<!-- A counter of hours has no consumption unit: its figure is per hour. -->
				<NcSelect v-if="odoUnit?.id !== 'h'"
					v-model="consumptionUnit"
					:options="consumptions"
					:input-label="t('nextfleet', 'Consumption unit')"
					:disabled="saving || !!created"
					:clearable="false"
					:searchable="false"
					:calculate-position="placeDropdown"
					label="label" />
				<p v-if="showsFrozen" class="sheet__wide sheet__hint">
					{{ may(props.vehicle, 'own')
						? t('nextfleet', 'A unit that already holds values is read-only here. To change it, use "Change units…".')
						: t('nextfleet', 'A unit that already holds values is read-only here. The owner can change it with "Change units…".') }}
				</p>

				<template v-if="editing">
					<NcSelect v-model="energyTypes"
						:options="energies"
						:input-label="t('nextfleet', 'Energy types')"
						:disabled="saving"
						:multiple="true"
						:searchable="false"
						:calculate-position="placeDropdown"
						label="label" />
					<NcTextField v-model="vin"
						:label="t('nextfleet', 'VIN')"
						:disabled="saving" />
					<NcDateTimePickerNative v-model="firstReg"
						type="date"
						:label="t('nextfleet', 'First registration')"
						:disabled="saving"
						@keydown.esc.stop="keepPicker" />
					<!-- The interval is stored on the HU/AU reminder, so without one there is
					     nothing to set it on yet (docs/ui.md#one-timeline-not-a-tab-per-table, the
					     due banner). -->
					<NcSelect v-if="inspection !== null && showsInterval"
						v-model="interval"
						:options="intervals"
						:input-label="t('nextfleet', 'Inspection interval')"
						:disabled="saving"
						:clearable="false"
						:searchable="false"
						:calculate-position="placeDropdown"
						label="label" />
					<div v-else-if="inspection !== null && inspected === null" class="sheet__wide">
						<InspectionSticker v-if="adding"
							:vehicle="held"
							:template="inspection"
							@saved="added" />
						<NcButton v-else :disabled="saving" @click="adding = true">
							{{ t('nextfleet', 'Add HU/AU reminder') }}
						</NcButton>
					</div>
					<!-- The list takes `edit` (docs/ui.md#screens-follow-the-role). Re-keyed on a
					     revoke, which prunes it server side. -->
					<ReminderRecipients v-if="may(props.vehicle, 'edit')"
						:key="recipientsRead"
						v-model:cadence="reminderMail"
						class="sheet__wide"
						:vehicle="props.vehicle.uuid"
						:disabled="saving" />
					<!-- Asked in the volume unit, kWh and the vehicle's currency, kept as thousandths,
					     watt-hours and cents (docs/contributing.md) - decimal() converts. -->
					<NcTextField v-model="tank"
						:label="t('nextfleet', 'Tank size ({unit})', { unit: volumeUnitSymbol(volumeUnit?.id ?? 'l') })"
						:disabled="saving"
						inputmode="decimal" />
					<NcTextField v-model="battery"
						:label="t('nextfleet', 'Battery capacity (kWh)')"
						:disabled="saving"
						inputmode="decimal" />
					<!-- The jurisdiction is not a create field: it defaults from the personal
					     setting and is changed here
					     (docs/ui.md#details-that-decide-whether-it-feels-easy). -->
					<NcSelect :model-value="country"
						:options="jurisdictions"
						:input-label="t('nextfleet', 'Country')"
						:disabled="saving"
						:clearable="false"
						label="label"
						:searchable="false"
						:calculate-position="placeDropdown"
						@update:model-value="jurisdiction = $event?.id ?? jurisdiction" />
					<!-- The switch the vehicle's logbook rules hang off (docs/architecture.md#logbook-mode),
					     beside the country whose ruleset it invokes. -->
					<NcFormBoxSwitch v-model="logbookMode"
						class="sheet__wide"
						:label="t('nextfleet', 'Logbook mode')"
						:description="`${t('nextfleet', 'Trips are recorded with an audit trail, and a delete voids the trip instead of removing it.')} ${t('nextfleet', 'Not reviewed by a lawyer.')}`"
						:disabled="saving" />
					<div v-if="askingOff" class="sheet__wide sheet__question">
						<NcNoteCard type="warning"
							:text="t('nextfleet', 'Switching Logbook mode off ends the audited period for this vehicle. What is already recorded stays as it is.')" />
						<div class="sheet__answers">
							<NcButton :disabled="saving" @click="logbookMode = true">
								{{ t('nextfleet', 'Keep it on') }}
							</NcButton>
							<NcButton variant="warning" :disabled="saving" @click="confirmedOff = true">
								{{ t('nextfleet', 'Switch it off') }}
							</NcButton>
						</div>
					</div>
					<NcSelect v-model="lifecycle"
						:options="lifecycles"
						:input-label="t('nextfleet', 'Lifecycle')"
						:disabled="saving"
						:clearable="false"
						:searchable="false"
						:calculate-position="placeDropdown"
						label="label" />
					<NcDateTimePickerNative v-if="disposing"
						v-model="disposedAt"
						type="date"
						:label="t('nextfleet', 'Disposed on')"
						:disabled="saving"
						@keydown.esc.stop="keepPicker" />
					<NcTextField v-model="color"
						:label="t('nextfleet', 'Colour')"
						:disabled="saving" />
					<NcTextArea v-model="notes"
						class="sheet__wide"
						:label="t('nextfleet', 'Notes')"
						:disabled="saving" />
				</template>
			</section>

			<template v-if="editing">
				<section class="sheet__section">
					<h3 class="sheet__wide sheet__heading">
						{{ t('nextfleet', 'Costs') }}
					</h3>
					<NcTextField v-model="purchasePrice"
						:label="t('nextfleet', 'Purchase price')"
						:helper-text="moneySaved(purchasePrice, currency)"
						:disabled="saving"
						inputmode="decimal" />
					<NcTextField v-model="residualEst"
						:label="t('nextfleet', 'Residual value')"
						:helper-text="moneySaved(residualEst, currency)"
						:disabled="saving"
						inputmode="decimal" />
					<NcTextField v-model="currency"
						:label="t('nextfleet', 'Currency')"
						:disabled="saving"
						maxlength="3" />
					<!-- One cell, so the hint stays under its field in the two-column grid. -->
					<div v-if="offersCentres">
						<NcSelect :model-value="centreChoice"
							:options="centreChoices"
							searchable
							:input-label="t('nextfleet', 'Default cost centre')"
							:disabled="saving"
							label="label"
							:calculate-position="placeDropdown"
							@update:model-value="(one) => costCentre = one?.id ?? null" />
						<p class="sheet__hint">
							{{ t('nextfleet', 'New entries take this cost centre. Entries already there keep theirs.') }}
						</p>
					</div>
					<!-- Written on each change, like the access list below; whoever sees the costs reads it. -->
					<VehicleBudgets v-if="offersCentres && may(props.vehicle, 'costs')"
						class="sheet__wide"
						:vehicle="props.vehicle"
						:disabled="saving" />
					<!-- Saved with the vehicle, unlike the access list below, which saves on each change. -->
					<NcFormBoxSwitch v-if="may(props.vehicle, 'own') && everShared"
						v-model="costsShared"
						class="sheet__wide"
						:label="t('nextfleet', 'Drivers and viewers see costs')"
						:description="t('nextfleet', 'Switched off, they see only the amounts they entered: no sums, no prices, no expenses of others. Managers always see the costs.')"
						:disabled="saving" />
				</section>
				<!-- Shown on an unshared vehicle too: it is how a vehicle becomes shared. Written on each
				     change, like the recipients; the owner's alone. -->
				<section v-if="may(props.vehicle, 'own')" class="sheet__section">
					<h3 class="sheet__wide sheet__heading">
						{{ t('nextfleet', 'Access') }}
					</h3>
					<VehicleGrants class="sheet__wide"
						:vehicle="props.vehicle"
						:disabled="saving"
						:approval="approves"
						@granted="granted"
						@revoked="recipientsRead++" />
				</section>
				<section v-if="may(props.vehicle, 'own') && everShared" class="sheet__section">
					<h3 class="sheet__wide sheet__heading">
						{{ t('nextfleet', 'Bookings') }}
					</h3>
					<NcSelect :model-value="approvalChoice"
						class="sheet__wide"
						:options="approvalRules"
						:input-label="t('nextfleet', 'Bookings need approval')"
						:disabled="saving"
						:clearable="false"
						label="label"
						:searchable="false"
						:calculate-position="placeDropdown"
						@update:model-value="(one) => approvalRule = one?.id ?? approvalRule" />
					<p class="sheet__wide sheet__hint">
						{{ t('nextfleet', 'A booking by a driver waits until you or a manager approve it. Bookings by you and the managers are approved at once.') }}
						<!-- A new tab, as the sheet has no guard for its unsaved edits. -->
						<a class="sheet__help"
							:href="settingsUrl()"
							target="_blank"
							rel="noopener noreferrer">{{ t('nextfleet', 'Set it for all your vehicles in the settings') }}</a>
					</p>
					<!-- The list is written on each pick; the events are a column, saved with the vehicle. -->
					<BookingRecipients v-model:events="bookingNotices"
						class="sheet__wide"
						:vehicle="props.vehicle.uuid"
						:disabled="saving" />
				</section>
				<!-- Importing is `edit`, and a disposed vehicle takes none (docs/architecture.md#import).
				     The screen swaps this sheet for the import's (src/views/VehicleView.vue). -->
				<div v-if="may(props.vehicle, 'edit') && props.vehicle.lifecycle !== 'disposed'" class="sheet__wide sheet__import">
					<NcButton :disabled="saving || !pristine" @click="emit('import')">
						{{ t('nextfleet', 'Import from a file…') }}
					</NcButton>
					<span v-if="!pristine" class="sheet__hint">
						{{ t('nextfleet', 'Save or cancel your changes first.') }}
					</span>
				</div>
				<!-- Changing a unit that holds values is the owner's, in a sheet of its own
				     (docs/architecture.md#the-unit-change). The screen swaps this sheet for it. -->
				<div v-if="may(props.vehicle, 'own')" class="sheet__wide sheet__import">
					<NcButton :disabled="saving || !pristine" @click="emit('units')">
						{{ t('nextfleet', 'Change units…') }}
					</NcButton>
					<span v-if="!pristine" class="sheet__hint">
						{{ t('nextfleet', 'Save or cancel your changes first.') }}
					</span>
				</div>
				<!-- Last in the body and away from *Cancel*, so a thumb aiming at one does not land
				     on the other; it has a way back all the same
				     (docs/ui.md#the-edit-sheets-sections). The owner's alone. -->
				<div v-if="may(props.vehicle, 'own')" class="sheet__wide">
					<NcButton variant="error"
						:disabled="saving"
						@click="remove">
						{{ t('nextfleet', 'Delete vehicle') }}
					</NcButton>
				</div>
			</template>
		</div>

		<template #actions>
			<NcButton :disabled="saving" @click="requestClose">
				{{ t('nextfleet', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary" :disabled="saving || askingOff" @click="save">
				{{ action }}
			</NcButton>
		</template>
	</NcDialog>
</template>

<style scoped>
.sheet {
	display: grid;
	gap: calc(var(--default-grid-baseline) * 2);
}

/* A section groups by its heading, not by a box of its own: its fields stay in the sheet's grid. */
.sheet__section {
	display: contents;
}

.sheet__heading {
	margin: calc(var(--default-grid-baseline) * 4) 0 0;
	font-size: 1.1em;
	font-weight: bold;
}

.sheet__section:first-of-type .sheet__heading {
	margin-top: 0;
}

/* The question and the two answers to it read as one block, whatever the grid does around them. */
.sheet__question {
	display: grid;
	gap: calc(var(--default-grid-baseline) * 2);
}

.sheet__answers {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
	justify-content: end;
}

.sheet__import {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
}

.sheet__hint {
	color: var(--color-text-maxcontrast);
}

/* A group by its legend, not by a frame: the dialog is the frame. */
.sheet__registration {
	display: grid;
	gap: calc(var(--default-grid-baseline) * 2);
	margin: 0;
	padding: 0;
	border: none;
	min-width: 0;
}

.sheet__registration legend {
	padding: 0;
	font-weight: bold;
}

.sheet__help {
	color: var(--color-text-maxcontrast);
	text-decoration: underline;
}

/* One column on a phone; two once there is room, so twenty fields are not twenty screens. */
@media (min-width: 480px) {
	.sheet--roomy {
		grid-template-columns: 1fr 1fr;
	}

	.sheet--roomy .sheet__wide {
		grid-column: 1 / -1;
	}
}
</style>
