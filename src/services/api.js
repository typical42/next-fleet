/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { getRequestToken } from '@nextcloud/auth'
import { generateOcsUrl, generateUrl, imagePath } from '@nextcloud/router'

import { t } from '../utils/l10n.js'

/**
 * A vehicle as it travels: the JSON keys are the column names, so what a client reads is what it
 * may send back (docs/architecture.md#data-model).
 *
 * @typedef {object} Vehicle
 * @property {string} uuid - identity; the plate is only a label
 * @property {number} updated_at - the token the next write is checked against
 * @property {string} [plate] - as registered, free to change
 * @property {string|null} [display_name] - a second label beside the plate; the name without one
 * @property {string|null} [eu_category] - field J of the registration certificate (src/utils/registration.js)
 * @property {string|null} [body_type] - field 4, the EU body code with its add-on
 * @property {string} [manufacturer] - who built it
 * @property {string} [model] - what they call it
 * @property {string} [engine] - the drivetrain classification (CONTEXT.md)
 * @property {number|null} [odo_value] - the newest Reading, cached; null until one exists
 * @property {string} [odo_unit] - `km`, `mi` or `h`, the vehicle's own
 * @property {string} [volume_unit] - `l`, `us_gal` or `uk_gal`, what a liquid is filled in
 * @property {string} [gas_unit] - `kg`, `m3` or `gge`, what CNG is filled in
 * @property {string} [consumption_unit] - `l_100km`, `km_l`, `mpg_us` or `mpg_uk`, how a liquid's consumption is shown
 * @property {string|null} [second_unit] - `h` when engine hours are counted beside the kilometres
 * @property {number|null} [second_value] - the newest hour Reading, cached; null until one exists
 * @property {string} [lifecycle] - `active`, `laid_up` or `disposed` (CONTEXT.md)
 * @property {string} [jurisdiction] - the country whose rules it is kept under (CONTEXT.md)
 * @property {boolean|null} [logbook_mode] - under its jurisdiction's logbook rules; null is off
 * @property {string|null} [vin] - the vehicle's identity as its maker stamped it
 * @property {string|null} [first_reg] - the day it was first registered, `YYYY-MM-DD`
 * @property {string[]|null} [energy_types] - the energy it actually accepts (CONTEXT.md)
 * @property {number|null} [tank_ml] - the tank, in thousandths of `volume_unit`
 * @property {number|null} [battery_wh] - the battery, in watt-hours
 * @property {string|null} [currency] - the code its costs are in; null leaves them unsummed
 * @property {string} [reminder_mail] - how often the reminder digest covers it: `off`, `daily`,
 *   `weekly` or `monthly`
 * @property {boolean} [costs_shared] - drivers and viewers see what it costs; the owner's to change
 * @property {string[]} [booking_notices] - the booking events the owner hears while the notice
 *   list is empty, and a new recipient starts with: `booked`, `taken`, `returned`, `cancelled`,
 *   `changed`; the owner's to change
 * @property {boolean} [booking_approval] - whether a driver's booking waits for an answer, as
 *   `booking_approval_rule` makes it
 * @property {'default'|'always'|'never'} [booking_approval_rule] - whether it does as the owner's
 *   default says, always or never; the owner's to change
 * @property {number} [created_at] - when it was created, seconds
 * @property {string[]} [may] - what the session may do on it: `view`, `log`, `edit`, `delete`,
 *   `own`, `costs`, `take_now` (CONTEXT.md, Vehicle Access), and `book` - `log` on a car in service; the
 *   server's answer, never a field a client sends
 * @property {string|null} [owned_by] - the owner's display name when the session reached it through
 *   a grant; null on the session's own
 * @property {{user_id: string, user_name: string, ends_at: number, ends_at_off: number}|null} [out_with]
 *   - who has the car checked out, and the end of their booking; null while it is not out
 * @property {{uuid: string, starts_at: number, starts_at_off: number, ends_at: number, ends_at_off: number, approval?: string|null}|null} [my_next_booking]
 *   - the session's own next booking of it within seven days, not yet taken; null when none
 * @property {boolean} [ever_granted] - whether anybody but the owner has or had access: the rule
 *   "Entered by" follows, and the screen shows Bookings by it
 * @property {string} [user_id] - the owner, whose cost-centre list its entries name
 * @property {string|null} [cost_centre_uuid] - the cost centre a new entry takes; null for none
 * @property {boolean} [uses_cost_centres] - whether the owner uses cost centres, so the sheets ask
 *   for one; the server's answer
 * @property {{odo_unit: boolean, volume_unit: boolean, gas_unit: boolean}} [units_frozen] - the
 *   units the edit refuses, because values are recorded in them
 */

/**
 * One reading of a vehicle's counter (docs/architecture.md#odometer-rules). `origin` and `flagged`
 * are the server's answer, never a field a client fills in.
 *
 * @typedef {object} Reading
 * @property {string} uuid - identity
 * @property {number} read_at - the instant it was read, seconds
 * @property {number} read_at_off - the UTC offset it was read at, minutes
 * @property {number} value - in the unit of its counter: `odo_unit` on `main`, `second_unit` on `second`
 * @property {string} origin - `observed` when somebody read it, `derived` when it was computed
 * @property {boolean} flagged - it contradicts the reading before it on the same counter
 * @property {'reading'|'reset'} kind - `reset` once somebody answered that the counter was replaced
 * @property {'main'|'second'} counter - which of the vehicle's chains it is on
 * @property {number} updated_at - the token a write to it is checked against
 */

/**
 * One journey (CONTEXT.md). It carries `end_odo` or `distance`, never both, and neither is computed
 * from the other (docs/architecture.md#odometer-rules).
 *
 * @typedef {object} Trip
 * @property {string} uuid - identity
 * @property {number} started_at - when it set off, seconds
 * @property {number} started_at_off - the UTC offset it set off at, minutes
 * @property {number} ended_at - when it arrived, seconds
 * @property {number} ended_at_off - the UTC offset it arrived at, minutes
 * @property {number|null} start_odo - the counter the driver claims it set off on
 * @property {number|null} end_odo - the counter it ended on
 * @property {number|null} distance - the kilometres it covered, when no counter was read
 * @property {string|null} from_label - where it set off
 * @property {string|null} to_label - where it arrived
 * @property {string|null} purpose - why it was driven
 * @property {string|null} partner - the business contact it visited, as entered; what the logbook prints
 * @property {string|null} partner_uuid - the record in the owner's list that `partner` links; the server sets it
 * @property {string|null} [cost_centre_uuid] - the cost centre of the vehicle owner's list it counts to; null for none
 * @property {string} category - `business`, `private` or `commute` (CONTEXT.md)
 * @property {boolean} reconciled - the app wrote it to close a Gap; never a field a client fills in
 */

/**
 * One fill-up or charging session (docs/architecture.md#data-model): `amount` in thousandths of
 * its unit by `energy` (amountUnit() in format.js), money in gross cents.
 *
 * @typedef {object} Energy
 * @property {string} uuid - identity
 * @property {string} energy - petrol, diesel, lpg, cng or electric
 * @property {number} amount - thousandths of its unit (amountUnit() in format.js)
 * @property {number|null} total - what it cost, cents
 * @property {boolean} full_tank - filled to the brim
 * @property {boolean} missed_previous - a fill-up before it was not recorded
 * @property {string|null} station - where it was bought
 * @property {string|null} [cost_centre_uuid] - the cost centre of the vehicle owner's list it counts to; null for none
 */

/**
 * One Maintenance Record (CONTEXT.md).
 *
 * @typedef {object} Maintenance
 * @property {string} uuid - identity
 * @property {string} title - what was done
 * @property {string|null} type - one of MAINTENANCE_TYPES (src/utils/format.js)
 * @property {string|null} vendor - who did it
 * @property {number|null} cost - gross cents
 * @property {string|null} [cost_centre_uuid] - the cost centre of the vehicle owner's list it counts to; null for none
 */

/**
 * One Expense (CONTEXT.md).
 *
 * @typedef {object} Expense
 * @property {string} uuid - identity
 * @property {string|null} category - one of EXPENSE_CATEGORIES (src/utils/format.js)
 * @property {number} amount - gross cents
 * @property {string|null} [cost_centre_uuid] - the cost centre of the vehicle owner's list it counts to; null for none
 */

/**
 * One timeline row, whatever table it came from (docs/architecture.md#the-timeline). The Entry sits
 * under its kind's key and carries the Readings it wrote: Entry and counter are one row on screen
 * (docs/architecture.md#odometer-rules, rule 5).
 *
 * @typedef {object} Entry
 * @property {'trip'|'odometer'|'energy'|'maintenance'|'expense'} type - which key the Entry is under
 * @property {number} occurred_at - when it happened, seconds; a trip is placed where it set off
 * @property {number} occurred_at_off - the UTC offset it happened at, minutes
 * @property {Trip} [trip] - the journey, when that is what this row is
 * @property {Reading} [odometer] - the counter reading, when that is what this row is
 * @property {Energy} [energy] - the fill-up, when that is what this row is
 * @property {Maintenance} [maintenance] - the Maintenance Record, when that is what this row is
 * @property {Expense} [expense] - the expense, when that is what this row is
 * @property {Reading|null} [reading] - the Reading a trip left on the counter
 * @property {Reading[]} [readings] - the Readings a fill-up or maintenance record left, one per
 *   counter it was given
 * @property {string[]} [flags] - what a fill-up is flagged for: `foreign_energy`, `no_price`,
 *   `overfilled`; what a trip is: `overlap`, `overtaken`
 * @property {string[]} [missing] - what a trip's jurisdiction requires and it leaves unstated,
 *   measured on every vehicle
 * @property {Consumption|null} [consumption] - the segment a fill-up closes, or null when it closes
 *   none
 * @property {Consumption|null} [consumption_per_hour] - the segment it closes against the engine
 *   hours, or null; only on a vehicle that counts them
 * @property {string|null} [closes] - the uuid of the reminder a maintenance record closed, sent back
 *   as `closes` when the record is saved (docs/architecture.md#reminder-engine)
 * @property {string[]} [may] - what the session may do to this Entry: `edit`, `delete`, or neither
 * @property {string|null} [entered_by] - who entered it, by display name, on a vehicle anybody else
 *   was ever given access to; null on any other
 */

/**
 * A full-to-full segment (docs/architecture.md#numbers-consumption-cost-emissions), measured on one
 * counter: the main one, or the engine hours.
 *
 * @typedef {object} Consumption
 * @property {string} energy - the energy both ends were filled with
 * @property {string} closes - the uuid of the fill-up that closes it
 * @property {number} filled_at - when that fill-up was, seconds
 * @property {number} amount - thousandths of its unit that went in after the opening fill-up
 * @property {number} distance - how far the counter moved, in its unit
 * @property {'km'|'mi'|'h'} per - the counter's unit
 * @property {number} value - in `unit`, or where it is null the amount's unit per 100 of `per`, or per hour
 * @property {string|null} unit - the vehicle's `consumption_unit` for a liquid on a distance counter
 */

/**
 * One energy's consumption over the segments that close in a period: their amounts over their
 * distances (lib/Service/ConsumptionService.php).
 *
 * @typedef {object} PeriodConsumption
 * @property {string} energy - the energy
 * @property {number} amount - thousandths of its unit (amountUnit() in format.js)
 * @property {number} distance - in the measuring counter's unit
 * @property {'km'|'mi'|'h'} per - the measuring counter's unit
 * @property {number} value - as a Consumption's
 * @property {string|null} unit - as a Consumption's
 */

/**
 * What a vehicle cost in a period (lib/Service/CostService.php). Money is cents; `value`,
 * `energy_value` and `tco` are cents per 100 km, or per hour. Every sum is null on a vehicle without
 * a currency, and in a period with no fill-up, record or expense.
 *
 * @typedef {object} Cost
 * @property {string|null} currency - null when the vehicle has none
 * @property {boolean} net - whether rows count net of their VAT rate
 * @property {'km'|'mi'|'h'} per - the main counter's unit
 * @property {number|null} distance - how far the main counter moved in the period
 * @property {number|null} hours - how far the second counter moved in it; null without one
 * @property {number|null} total - every cost in the period
 * @property {number|null} energy - the fill-ups' share of it
 * @property {number|null} maintenance - the maintenance records' share of it
 * @property {{category: string|null, total: number}[]|null} expenses - the expenses' share, per
 *   category in the sheet's order, then any word it does not offer, then the uncategorised
 * @property {number|null} value - total per 100 km or per hour; null without a distance
 * @property {number|null} energy_value - energy per 100 km or per hour
 * @property {number|null} value_per_hour - total per engine hour; null without engine hours
 * @property {number|null} energy_value_per_hour - energy per engine hour
 * @property {number|null} tco - value plus depreciation; null unless purchase and residual are set
 * @property {boolean} incomplete - a fill-up in the period has no price
 * @property {boolean} unstated - under `net`, a row without a stated rate counted gross
 */

/**
 * The vehicle header's figures for one period.
 *
 * @typedef {object} Kpis
 * @property {PeriodConsumption[]} consumption - one per energy that closed a segment in it
 * @property {PeriodConsumption[]|null} consumption_per_hour - the same against the engine hours,
 *   from segments with engine hours at both ends; null on a vehicle that counts none, empty when
 *   no such segment closed in the period
 * @property {string[]} measured - the energies that ever closed a segment, in any period
 * @property {string[]|null} measured_per_hour - the same against the engine hours; null on a vehicle
 *   that counts none
 * @property {{amount: number, distance: number, per: 'km'|'mi'|'h', value: number}|null} wall_side - the
 *   rolling electric figure, counted at the charger
 * @property {Cost} cost - what it cost
 * @property {number|null} hours - how far the second counter moved; null on a vehicle without one
 */

/**
 * A period's cost added up over the vehicles of one currency; the sums are null where none of them
 * recorded anything, as a Cost's are.
 *
 * @typedef {object} CostSum
 * @property {number|null} total - every cost in the period
 * @property {number|null} energy - the fill-ups' share of it
 * @property {number|null} maintenance - the maintenance records' share of it
 * @property {{category: string|null, total: number}[]|null} expenses - the expenses' share, per
 *   category as a Cost has them
 * @property {boolean} incomplete - a fill-up in the period has no price
 * @property {boolean} unstated - under `net`, a row without a stated rate counted gross
 */

/**
 * @typedef {object} CostSeries
 * @property {string} currency - what every sum in it is in
 * @property {CostSum[]} buckets - one per bucket, in order
 * @property {CostSum} range - the whole range's
 */

/**
 * A period's costs over its distance. The sums count everything; the rate only what had a
 * distance, and what moved without a cost at 0 (docs/api.md#statistics).
 *
 * @typedef {object} DistanceCost
 * @property {number|null} total - cents, null where nothing was recorded
 * @property {number|null} distance - in the series' unit, null where no counter moved
 * @property {number|null} value - cents per 100 km or per hour; null without a distance
 */

/**
 * @typedef {object} PerDistance
 * @property {string} currency - what every sum in it is in
 * @property {'km'|'mi'|'h'} per - the unit the counters count
 * @property {DistanceCost[]} buckets - one per bucket, in order
 * @property {DistanceCost} range - the whole range's
 * @property {{uuid: string, range: DistanceCost}[]} vehicles - each vehicle's whole range
 */

/**
 * One vehicle's consumption of one energy, over the segments that close in the range.
 *
 * @typedef {object} ConsumptionLine
 * @property {string} uuid - the vehicle's
 * @property {string} energy - which energy
 * @property {'km'|'mi'|'h'} per - the counter's unit
 * @property {number} amount - thousandths of the amount's unit (amountUnit() in format.js), summed
 * @property {number} distance - the segments' distances, summed
 * @property {number} value - the amount over the distance, as a Consumption's
 * @property {string|null} unit - as a Consumption's
 * @property {string|null} amount_unit - what `amount` and its segments' count thousandths of; null for watt-hours
 * @property {Consumption[]|null} segments - oldest first; null when every vehicle is read
 */

/**
 * A period's trips and the distance of each category, in the series' unit.
 *
 * @typedef {object} TripDistance
 * @property {number} trips - how many set off in it, with a distance or without
 * @property {number} business - distance
 * @property {number} private - distance
 * @property {number} commute - distance
 */

/**
 * @typedef {object} DistanceSeries
 * @property {'km'|'mi'|'h'} per - the unit the counters count
 * @property {TripDistance[]} buckets - one per bucket, in order
 * @property {TripDistance} range - the whole range's
 */

/**
 * One driver's range, by who entered the trips.
 *
 * @typedef {object} Driver
 * @property {string} user_id - an erased driver's pseudonym
 * @property {string} name - the display name; the pseudonym for an erased driver
 * @property {number} trips - how many
 * @property {number} distance - in the series' unit
 * @property {number} business - the business trips' distance
 */

/**
 * @typedef {object} DriverSeries
 * @property {'km'|'mi'|'h'} per - the unit the counters count
 * @property {Driver[]} drivers - by name
 */

/**
 * The Statistics screen's range (lib/Service/StatisticsService.php), cut at the reader's midnight.
 *
 * @typedef {object} Statistics
 * @property {number} from - the range's first midnight, unix seconds
 * @property {number} to - the midnight after its last day
 * @property {'month'|'year'} bucket - what each bucket is
 * @property {{from: number, to: number}[]} buckets - the first and the last cut to the range
 * @property {{uuid: string, costs: boolean, drivers: boolean}[]} vehicles - the vehicles counted,
 *   whether their costs are, and whether every driver's figures are or only the reader's
 * @property {CostSeries[]} costs - one per currency, by its code
 * @property {PerDistance[]} per_distance - one per currency and unit
 * @property {ConsumptionLine[]} consumption - by vehicle, then the energy's first segment in the
 *   range
 * @property {DistanceSeries[]} distance - one per unit
 * @property {DriverSeries[]} by_driver - one per unit
 * @property {CostCentreSum[]} by_cost_centre - by code and name, the entries naming none last
 * @property {Co2|null} co2 - one vehicle's for the range; null for all of them, or where its
 *   country states no factors
 * @property {BudgetUse|null} budget - one vehicle's for a calendar year, where it has one and the
 *   reader sees its costs
 */

/**
 * What the entries naming one cost centre cost and drove over the range. Each row holds every
 * currency and unit any row has.
 *
 * @typedef {object} CostCentreSum
 * @property {string|null} uuid - null for the entries that name none
 * @property {string|null} code - the record's
 * @property {string|null} name - the record's; null for none
 * @property {{currency: string, total: number}[]} costs - cents, by currency
 * @property {{per: 'km'|'mi'|'h', trips: number, distance: number}[]} distance - by unit
 */

/**
 * A budget against the costs of its year, both counted as the budget says.
 *
 * @typedef {object} BudgetUse
 * @property {number} year - the calendar year
 * @property {number} amount - cents
 * @property {boolean} net - whether it counts net of VAT
 * @property {string} currency - the vehicle's
 * @property {number} spent - cents, the year's costs in the owner's zone
 */

/**
 * A period's CO₂ estimate (lib/Service/EmissionService.php).
 *
 * @typedef {object} Co2
 * @property {number|null} grams - null when nothing was burnt
 * @property {boolean} unstated - a fill-up had no factor and is left out
 * @property {string} source - where the fuel factors are written down
 * @property {number|null} year - the year that source came out, null where it is not stated
 * @property {{grams: number, year: number|null, source: string|null}|null} grid - the factor the
 *   charges were read at, null without a charge; the reader's own has no year and no source
 */

/**
 * A paper on a vehicle: a file in somebody's Files, referenced by id (docs/architecture.md#documents).
 *
 * @typedef {object} Document
 * @property {string} uuid - identity
 * @property {'registration'|'insurance'|'manual'|'receipt'|'photo'} kind - what it is
 * @property {number} file_id - the file in Files
 * @property {string|null} name - the file's name now; null once it is deleted
 * @property {string|null} mime - its type; null once it is deleted
 * @property {'energy'|'maintenance'|'expense'|'booking'|null} linked_type - the kind of entry it belongs to, or a booking
 * @property {string|null} linked_uuid - that entry or booking; null when it belongs to the vehicle itself
 * @property {string[]} may - `detach` where the session may take it off, by the rule of the row it hangs on
 */

/**
 * Something coming due on a vehicle (docs/architecture.md#reminder-engine). Not an Entry: nothing
 * has happened yet.
 *
 * @typedef {object} Reminder
 * @property {string} uuid - identity
 * @property {number} updated_at - the token the next write is checked against
 * @property {string|null} template_key - the template it was made from; its title translates
 * @property {string|null} title - the user's own title, when there is no template
 * @property {'date'|'odo'|'either'} mode - due by date, by the main counter, or by whichever is first
 * @property {string|null} due_date - a plain day, `YYYY-MM-DD`
 * @property {number|null} due_odo - on the main counter, in its unit
 * @property {number|null} lead_odo - how far before `due_odo` it warns
 * @property {boolean} warn_month_before - warns a month before the due date
 * @property {boolean} warn_month_start - warns at the start of the month it is due
 * @property {boolean} warn_due_date - warns on the due date
 * @property {number|null} recur_months - the recurrence by date
 * @property {number|null} recur_odo - the recurrence by counter
 * @property {'planned'|'warned'|'due'|'overdue'|'done'|'snoozed'|'dismissed'} state - where it
 *   stands today; the list evaluates it, a write answers what is stored
 * @property {string|null} snoozed_until - the day a snooze ends
 * @property {string|null} [estimate] - the day the counter is expected to reach `due_odo`, or null
 *   without enough data; only the list carries it
 */

/**
 * What a Reminder Template (CONTEXT.md) fills in.
 *
 * @typedef {object} ReminderTemplate
 * @property {string} key - what the reminder's `template_key` becomes
 * @property {'date'|'odo'|'either'} mode - how it comes due
 * @property {number|null} recur_months - its recurrence by date
 * @property {number|null} recur_odo - its recurrence by counter
 * @property {number|null} lead_odo - how far before the due km it warns
 * @property {number|null} first_due_months - on the inspection only: how long after the first
 *   registration the first one falls
 */

/**
 * One account a vehicle's reminders go to.
 *
 * @typedef {object} Recipient
 * @property {string} user_id - the account
 * @property {string} display_name - its name, or the account where it has none any more
 */

/**
 * @typedef {object} TimelinePage
 * @property {Entry[]} rows - at most fifty, newest first
 * @property {string|null} next - the cursor the next page starts at, null on the last page
 */

/**
 * Kilometres before a trip that no trip accounts for (CONTEXT.md), bracketed by the Reading the last
 * trip left and the trip's start.
 *
 * @typedef {object} Gap
 * @property {string} trip - the uuid of the trip whose `start_odo` opened it
 * @property {number} distance - how far, in the vehicle's `odo_unit`
 * @property {number} from_at - when the Reading it is measured against was read, seconds
 * @property {number} from_at_off - the UTC offset that Reading was read at, minutes
 * @property {number} to_at - when the trip set off, seconds
 * @property {number} to_at_off - the UTC offset it set off at, minutes
 */

/**
 * A plan to use a vehicle for a span (CONTEXT.md, Booking). Not an Entry: it is on no timeline. The
 * span is half-open, and only `booked` and `out` hold the vehicle.
 *
 * @typedef {object} Booking
 * @property {string} uuid - identity
 * @property {number} updated_at - the token the next write is checked against
 * @property {string} user_id - the booker
 * @property {string} user_name - the booker's display name, or the account where it has none
 * @property {number} starts_at - the first second, unix
 * @property {number} starts_at_off - the UTC offset it was planned at, minutes
 * @property {number} ends_at - the second after the last
 * @property {number} ends_at_off - the UTC offset it was planned at, minutes
 * @property {string|null} purpose - what it is for
 * @property {'booked'|'out'|'returned'|'cancelled'} state - where it stands
 * @property {number|null} out_at - when the car was taken, seconds
 * @property {number|null} out_at_off - the UTC offset it was taken at, minutes
 * @property {number|null} out_odo - the main counter as it was taken
 * @property {number|null} out_level - the tank or battery as it was taken, percent
 * @property {string|null} out_notes - what the driver noted on taking it
 * @property {number|null} in_at - when it was given back, seconds
 * @property {number|null} in_at_off - the UTC offset it was given back at, minutes
 * @property {number|null} in_odo - the main counter as it was given back
 * @property {number|null} in_level - the tank or battery as it was given back, percent
 * @property {string|null} in_notes - what the driver noted on giving it back
 * @property {string|null} trip_uuid - the trip logged from it
 * @property {boolean} trip_voided - whether that trip was voided since; it stays tied
 * @property {TripDraft|null} trip_draft - the trip the handover describes, while a returned booking has none
 * @property {('odo_below'|'late')[]} flags - what the handover is in question for, computed on read
 * @property {'requested'|'asked'|'approved'|'declined'|null} approval - where its answer stands, null
 *   where the vehicle asks for none (docs/api.md#booking-approval)
 * @property {string|null} approval_comment - the last answer's comment
 * @property {string|null} approval_by - who gave the last answer
 * @property {string} created_by - who made it: the booker, or the approver who booked it for them
 * @property {string} created_by_name - their display name, or the account where it has none
 * @property {number|null} seen_at - when the booker confirmed a booking made for them; null until
 *   then, and to anyone but the booker and the approvers
 * @property {string[]} may - what the session may do to it: `edit`, `cancel`, `check_out`, `check_in`,
 *   `log_trip`, `attach` (a handover photo, once handed over), `open_trip` where the trip it
 *   became is the session's to open, as its timeline row says, and `approve`, `ask` and `decline`
 *   where it waits for the session's answer
 */

/**
 * The booking a refused span or check-out collides with, as the 409 names it: `out` when the car is
 * still with its booker, `approval` `requested` or `asked` while it waits for an answer.
 *
 * @typedef {Pick<Booking, 'uuid'|'user_id'|'user_name'|'starts_at'|'starts_at_off'|'ends_at'|'ends_at_off'|'state'|'approval'>} BookingHeld
 */

/**
 * What a check-out or check-in states about the car. The moment is the server's; the offset is the
 * client's (docs/architecture.md#time).
 *
 * @typedef {object} Handover
 * @property {number} odo - the main counter, in its unit
 * @property {number} [level] - the tank or battery, percent
 * @property {string} [notes] - anything worth telling the next driver or the owner
 * @property {number} at_off - the UTC offset now, minutes
 * @property {ShownUnits} [units] - the counter unit the sheet showed
 */

/**
 * The vehicle's units as a sheet showed them, only those its numbers count in
 * (docs/api.md#units-the-sheet-showed).
 *
 * @typedef {{odo_unit?: string, volume_unit?: string, gas_unit?: string}} ShownUnits
 */

/**
 * The trip a returned booking suggests, from the two handovers, while it has none. No category:
 * that is the driver's word.
 *
 * @typedef {object} TripDraft
 * @property {number} started_at - when the car was taken, seconds
 * @property {number} started_at_off - minutes
 * @property {number} ended_at - when it was given back, seconds
 * @property {number} ended_at_off - minutes
 * @property {number} start_odo - the counter as it was taken
 * @property {number} end_odo - the counter as it was given back
 * @property {string|null} purpose - the booking's
 * @property {string|null} [cost_centre_uuid] - the vehicle's default cost centre
 */

/**
 * The personal settings screen's whole state: what this user chose, and what each choice may be.
 * The options travel with the values because a dropdown needs both.
 *
 * @typedef {object} Settings
 * @property {{ jurisdiction: string, odo_unit: string, volume_unit: string, gas_unit: string, consumption_unit: string, dismissed_hints: string[], dismissed_logbook_hints: string[], dismissed_unit_hints?: string[], reclaim_vat: boolean, kpi_period: string, figure_units: string, grid_factor: number|null, inbox_folder: number|null, booking_approval?: boolean, cost_centres?: boolean }} preferences -
 *   this user's own choices: the country and the four units new vehicles take, stored or from
 *   the region of their locale, the vehicles whose "complete
 *   this vehicle" hint, Logbook Mode question and unit question they have answered, whether cost figures are net of VAT, the period the
 *   vehicle header shows, their electricity's grams of CO₂ per kWh (null for the country's),
 *   the file id of their inbox folder (null for none; kept even once the folder is gone), and
 *   whether bookings wait for an answer on their vehicles that follow this default, and whether
 *   they use cost centres and budgets although they share no vehicle
 * @property {boolean} [owns_shared] - whether they own a vehicle somebody else uses or used, the
 *   vehicles that default is for
 * @property {number|null} [units_since] - when vehicles began to name their units, seconds: one
 *   created earlier took kilometres and litres, whatever its owner measured in
 * @property {{ key: string, name: string, logbook_export: boolean, mileage_claim: boolean, logbook_rules: boolean, grid_factor: {grams: number, year: number, source: string}|null }[]} jurisdictions -
 *   the registered countries, English, whether each prints a logbook and a mileage claim, and its grid average
 */

/**
 * A file in the inbox folder that no paper references yet.
 *
 * @typedef {object} Waiting
 * @property {number} file_id - the file in Files, what attaching it names
 * @property {string} name - its name
 * @property {string} mime - an image type or `application/pdf`
 * @property {number} mtime - when it last changed, seconds
 * @property {number} size - bytes
 */

/**
 * @typedef {object} Inbox
 * @property {{file_id: number, path: string}|null} folder - the inbox folder and its path in the
 *   person's Files; null when none is chosen or it is gone
 * @property {Waiting[]} files - the newest hundred, newest first
 * @property {number} count - all of them, the hundred or not
 */

/**
 * What an import preview and the import itself are asked with (docs/api.md). `units` is
 * `{distance: km|mi, volume: l|us_gal|uk_gal}`; `tz` is the zone a date without a time is local to.
 *
 * @typedef {object} ImportAsked
 * @property {number} file_id - the file in the person's own Files
 * @property {string} importer - `lubelogger` or `spritmonitor`
 * @property {string} record_type - one of the importer's
 * @property {{distance: string, volume: string, gas?: string}} units - what the file does not say, which each value converts from to the vehicle's units
 * @property {string} tz - an IANA zone
 * @property {string} [date_order] - `dmy` or `mdy`
 * @property {string} [energy] - one of the vehicle's energy types
 * @property {Record<string, string>} [category_map] - text => `skip`, `expense.…` or `maintenance.…`
 * @property {boolean} [include_duplicates] - whether rows already there are created again; not by default
 */

/**
 * One row of the file as the import would take it. `outcome` is null for a new entry.
 *
 * @typedef {object} ImportProposal
 * @property {number} row - the spreadsheet row; the header is 1
 * @property {string} kind - `energy`, `maintenance`, `expense` or `odometer`
 * @property {Record<string, unknown>} fields - the entry's fields in the vehicle's units; empty when unreadable
 * @property {'duplicate'|'unreadable'|null} outcome - what becomes of it
 * @property {string|null} reason - why it is not new
 * @property {string|null} column - the header blamed
 */

/**
 * @typedef {object} ImportCounts
 * @property {number} new - rows that become entries
 * @property {number} duplicate - rows already there
 * @property {number} unreadable - rows that cannot be read
 * @property {number} creates - what an import with these answers writes
 */

/**
 * @typedef {object} ImportPreview
 * @property {{placed: {header: string, field: string}[], ignored: string[]}} columns - which header became which field
 * @property {{name: string, choices: string[]}[]} questions - what is still to be answered
 * @property {string[]} categories - a costs file's distinct category texts, all of them
 * @property {{text: string, meaning: string}[]} category_defaults - what a text the format gives a meaning becomes unless answered
 * @property {ImportCounts} counts - every row by outcome
 * @property {{reason: string, count: number}[]} reasons - how many rows each reason left out
 * @property {ImportProposal[]} proposals - the first fifty rows, in file order
 * @property {string} etag - the file as it was read; the import is checked against it
 */

/**
 * @typedef {object} ImportResult
 * @property {ImportCounts} counts - as the preview counted them
 * @property {{type: string, uuid: string}[]} created - what was created, which is what an undo names
 */

/**
 * The row moved on since it was read (docs/architecture.md#concurrency). Its own class because the
 * sheet answers it differently: the values are fine, the version is not.
 */
export class ConflictError extends Error {}

/**
 * The vehicle's units changed since the sheet read it, so every number on it may mean something
 * else (docs/api.md#units-the-sheet-showed). Not a ConflictError: here the values are in doubt,
 * and the same values sent again would be wrong.
 */
export class UnitsChangedError extends Error {}

/**
 * Something the request named is not there for this user. Its own class because the server's
 * message is English and names only the kind of record, and attaching a document means something
 * else by it (src/components/VehicleDocuments.vue).
 */
export class NotFoundError extends Error {}

/**
 * Another live booking holds part of the span, or the booking a trip is logged from is not back or
 * was logged already. It carries that booking, so the sheet says whose it is and when without a
 * second read.
 */
export class BookingConflictError extends Error {

	/**
	 * @param {string} message - the server's words
	 * @param {BookingHeld} booking - the booking in the way
	 */
	constructor(message, booking) {
		super(message)
		this.booking = booking
	}

}

/**
 * What a request stood on moved since it was read: an import's file since its preview, or the
 * entries an undo names since their import. Unlike ConflictError there is no token to read anew;
 * the screen previews again, or lets the undo go.
 */
export class ChangedError extends Error {}

/**
 * Somebody's client is writing the file right now; a moment later it serves
 * (DocumentController::download()).
 */
export class LockedError extends Error {}

/**
 * The request never reached the server: no signal, or no network at all. Its message is already the
 * person's words, since every screen shows it as a refusal's.
 */
export class OfflineError extends Error {}

/**
 * The server failed, or something between answered in its place. Either can come after the write
 * landed, so neither proves the write was refused (docs/api.md#retried-creates).
 */
export class UnansweredError extends Error {}

/**
 * A request the server refused for a reason it names (`currency_in_use`, `end_below_start`,
 * `ends_in_future`, `not_in_question`, `no_energy`), which the screen puts into words; the message is the
 * server's, English, for a log.
 */
export class RefusedError extends Error {

	/**
	 * @param {string} message - the server's words
	 * @param {string} reason - the reason word
	 * @param {'entry'|'edit'|'vehicle'|null} [ended] - with `not_undoable`, what came after the unit change
	 */
	constructor(message, reason, ended = null) {
		super(message)
		this.reason = reason
		this.ended = ended
	}

}

/**
 * A file an import will not read at all (docs/security.md). It carries the server's reason word
 * and the row reading stopped at, which the screen puts into words (src/utils/imports.js).
 */
export class ImportRefusedError extends Error {

	/**
	 * @param {string} message - the server's words, English, for a log
	 * @param {string} reason - `too_large`, `binary`, `encoding`, …
	 * @param {number|null} row - where reading stopped, null when no row is to blame
	 */
	constructor(message, reason, row) {
		super(message)
		this.reason = reason
		this.row = row
	}

}

/**
 * Every vehicle the session may see - their own and the ones granted to them
 * (docs/adr/0001-own-access-table.md).
 *
 * @return {Promise<Vehicle[]>} the fleet, as the server ordered it
 */
export async function listVehicles() {
	return request('GET', '/api/vehicles')
}

/**
 * One vehicle as the server now holds it.
 *
 * @param {string} uuid - the vehicle's identity
 * @return {Promise<Vehicle>} the vehicle, with its current token
 */
export async function getVehicle(uuid) {
	return request('GET', `/api/vehicles/${uuid}`)
}

/**
 * What a create may carry besides its fields.
 *
 * @typedef {object} Retried
 * @property {string} [client_uuid] - the uuid the client picked for the new row: a create sent
 *   again under it answers that row instead of writing another (docs/api.md#retried-creates)
 */

/**
 * Add a vehicle. What the sheet leaves out the server decides, so the answer is what the client
 * keeps rather than what it sent.
 *
 * @param {Partial<Vehicle> & Retried} fields - the four the create sheet asks for (docs/ui.md)
 * @return {Promise<Vehicle>} the vehicle as the server made it, identity and token included
 */
export async function createVehicle(fields) {
	return request('POST', '/api/vehicles', fields)
}

/**
 * Write a vehicle back, checked against the `updated_at` it was read with.
 *
 * @param {Vehicle} vehicle - the vehicle as the sheet has it, `uuid` and `updated_at` included
 * @return {Promise<Vehicle>} the vehicle as the server now holds it, with its next token
 * @throws {ConflictError} when another writer got there first
 */
export async function updateVehicle(vehicle) {
	return request('PUT', `/api/vehicles/${vehicle.uuid}`, vehicle)
}

/**
 * Delete a vehicle. Soft, so it is undone rather than confirmed (docs/ui.md); the answer's token is
 * the only one `restoreVehicle` accepts.
 *
 * @param {Vehicle} vehicle - the vehicle as it was read, `uuid` and `updated_at` included
 * @return {Promise<Vehicle>} the vehicle as the delete left it
 * @throws {ConflictError} when it moved on since it was read
 */
export async function deleteVehicle(vehicle) {
	// No body on a DELETE, so the token travels in the query (docs/architecture.md#concurrency).
	return request('DELETE', `/api/vehicles/${vehicle.uuid}?updated_at=${vehicle.updated_at}`)
}

/**
 * Undo a delete, checked against the token the delete answered with. The answer carries the token
 * the next edit needs.
 *
 * @param {Vehicle} vehicle - the vehicle as the delete answered with it
 * @return {Promise<Vehicle>} the vehicle, back in the fleet, under its new token
 * @throws {ConflictError} when it moved on since, or was never deleted
 */
export async function restoreVehicle(vehicle) {
	return request('POST', `/api/vehicles/${vehicle.uuid}/restore`, { updated_at: vehicle.updated_at })
}

/**
 * Record one reading of a vehicle's counter. A new Reading carries no token: nothing was read that
 * it could lose a race against (docs/architecture.md#concurrency). Its edits do (updateEntry()).
 *
 * @param {string} uuid - the vehicle the counter belongs to
 * @param {object} entry - `value` or `distance`, never both, plus `read_at_off`, and `counter`
 *   (`main` by default, `second` for engine hours)
 * @return {Promise<Reading>} the reading as the server judged it, `origin` and `flagged` included
 */
export async function recordReading(uuid, entry) {
	return request('POST', `/api/vehicles/${uuid}/readings`, entry)
}

/**
 * Answer a Reading in question with "the counter was replaced": it becomes a `reset` and starts a
 * new segment (docs/architecture.md#odometer-rules, rule 3). Any Entry's Reading.
 *
 * @param {string} uuid - the vehicle the counter belongs to
 * @param {{uuid: string, updated_at: number}} reading - the Reading as it was read
 * @return {Promise<Reading>} the Reading as a reset, under its new token
 * @throws {ConflictError} when it moved on since it was read
 * @throws {RefusedError} `not_in_question` when the chain no longer questions it
 */
export async function resetReading(uuid, reading) {
	return request('POST', `/api/vehicles/${uuid}/readings/${reading.uuid}/reset`, { updated_at: reading.updated_at })
}

/**
 * Record one trip. No token, as with a Reading (docs/architecture.md#concurrency).
 *
 * @param {string} uuid - the vehicle that drove it
 * @param {object} trip - what the sheet holds: the two instants with their offsets, the category,
 *   an end counter or a distance, whatever of the route the driver typed, and `booking_uuid` when
 *   it is a returned booking's trip
 * @return {Promise<Trip>} the trip as the server wrote it
 * @throws {BookingConflictError} when that booking is not back yet, or was logged already
 */
export async function recordTrip(uuid, trip) {
	return request('POST', `/api/vehicles/${uuid}/trips`, trip)
}

/**
 * What the entry sheet completes a trip's route, purpose and partner from (docs/ui.md).
 *
 * @param {string} uuid - the vehicle the trip is for
 * @return {Promise<TripPrefill>} the words of this vehicle's own trips, and the owner's partners
 */
export async function tripPrefill(uuid) {
	return request('GET', `/api/vehicles/${uuid}/trips/prefill`)
}

/**
 * @typedef {object} TripPrefill
 * @property {string[]} places - starting points and destinations in one list, each once, latest first
 * @property {string[]} purposes - as places
 * @property {string[]} partners - the owner's list: the ones this vehicle named first, latest first, then the rest by name
 * @property {string|null} category - the one the caller last entered on this vehicle, or none
 * @property {{end_odo: number|null, ended_at: number, ended_at_off: number}|null} last - how the
 *   vehicle's last trip ended: its end counter as stated, none for one logged by distance
 */

/**
 * Record one fill-up or charging session, and a Reading per counter it carries
 * (docs/architecture.md#odometer-rules). No token, as with a trip.
 *
 * @param {string} uuid - the vehicle that took it
 * @param {object} fill - what the sheet holds: the moment with its offset, the energy and amount,
 *   and whatever of price, VAT, counters and station the driver gave
 * @return {Promise<object>} the fill-up as the server wrote it, its `flags` included
 */
export async function recordEnergy(uuid, fill) {
	return request('POST', `/api/vehicles/${uuid}/energy`, fill)
}

/**
 * What the entry sheet prefills a fill-up with (docs/ui.md).
 *
 * @param {string} uuid - the vehicle the fill-up is for
 * @param {number} at - the moment the sheet is on, seconds
 * @param {number} off - the UTC offset of that moment, minutes
 * @return {Promise<EnergyPrefill>} the rate on that day and this vehicle's stations
 */
export async function energyPrefill(uuid, at, off) {
	return request('GET', `/api/vehicles/${uuid}/energy/prefill?${new URLSearchParams({ at: String(at), off: String(off) })}`)
}

/**
 * @typedef {object} EnergyPrefill
 * @property {number|null} vat_rate - the jurisdiction's standard rate on the day, basis points, or
 *   null where it states none
 * @property {{ station: string, energy: string, unit_price: number|null }[]} stations - where this
 *   vehicle filled up, latest first, with the price each last charged per energy
 */

/**
 * Record one Maintenance Record, and a Reading per counter it carries, as a fill-up does.
 *
 * @param {string} uuid - the vehicle the work was done on
 * @param {object} work - what the sheet holds: the moment with its offset, the title, and whatever
 *   of type, vendor, cost, VAT, notes and counters the person gave
 * @return {Promise<object>} the record as the server wrote it
 */
export async function recordMaintenance(uuid, work) {
	return request('POST', `/api/vehicles/${uuid}/maintenance`, work)
}

/**
 * What the entry sheet prefills a Maintenance Record with (docs/ui.md).
 *
 * @param {string} uuid - the vehicle the work is for
 * @param {number} at - the moment the sheet is on, seconds
 * @param {number} off - the UTC offset of that moment, minutes
 * @return {Promise<MaintenancePrefill>} the rate on that day and this vehicle's vendors
 */
export async function maintenancePrefill(uuid, at, off) {
	return request('GET', `/api/vehicles/${uuid}/maintenance/prefill?${new URLSearchParams({ at: String(at), off: String(off) })}`)
}

/**
 * @typedef {object} MaintenancePrefill
 * @property {number|null} vat_rate - as in EnergyPrefill
 * @property {string[]} vendors - the vendors this vehicle has used, each once, latest first
 */

/**
 * Record one Expense. It carries no counter, so it writes no Reading.
 *
 * @param {string} uuid - the vehicle the money was spent on
 * @param {object} expense - what the sheet holds: the moment with its offset, the amount, and
 *   whatever of category, VAT and notes the person gave
 * @return {Promise<object>} the expense as the server wrote it
 */
export async function recordExpense(uuid, expense) {
	return request('POST', `/api/vehicles/${uuid}/expenses`, expense)
}

/**
 * What the entry sheet prefills an Expense with (docs/ui.md).
 *
 * @param {string} uuid - the vehicle the money is spent on
 * @param {number} at - the moment the sheet is on, seconds
 * @param {number} off - the UTC offset of that moment, minutes
 * @param {string|null} [category] - the category picked, since some carry no VAT
 * @return {Promise<{vat_rate: number|null}>} the rate on that day, as in EnergyPrefill
 */
export async function expensePrefill(uuid, at, off, category = null) {
	const query = new URLSearchParams({ at: String(at), off: String(off), ...(category === null ? {} : { category }) })
	return request('GET', `/api/vehicles/${uuid}/expenses/prefill?${query}`)
}

/**
 * What an edit, a delete and an undo reach below a vehicle: every kind of Entry, and a Reminder,
 * which is not an Entry but is written the same way.
 *
 * @typedef {Entry['type']|'reminder'} Written
 */

const COLLECTIONS = { trip: 'trips', odometer: 'readings', energy: 'energy', maintenance: 'maintenance', expense: 'expenses', reminder: 'reminders' }

/**
 * One Entry as its timeline row, read back after an edit lost a race: its token is the one the
 * next write is checked against (docs/ui.md).
 *
 * @param {string} uuid - the vehicle it hangs off
 * @param {Entry['type']} type - which kind of Entry it is
 * @param {string} entryUuid - the Entry's own identity
 * @return {Promise<Entry>} the row as it now stands
 */
export async function readEntry(uuid, type, entryUuid) {
	return request('GET', `/api/vehicles/${uuid}/timeline/${type}/${entryUuid}`)
}

/**
 * Rewrite one Entry or Reminder, checked against the `updated_at` it was read with. The fields are
 * the whole row, as its create takes them: one left out is one the person emptied.
 *
 * @param {string} uuid - the vehicle it hangs off
 * @param {Written} type - which kind it is
 * @param {{uuid: string, updated_at: number}} entry - the Entry as it was read
 * @param {object} fields - what the sheet holds
 * @return {Promise<object>} the Entry as the server now holds it
 * @throws {ConflictError} when it moved on since it was read
 */
export async function updateEntry(uuid, type, entry, fields) {
	return request('PUT', `/api/vehicles/${uuid}/${COLLECTIONS[type]}/${entry.uuid}`, { ...fields, updated_at: entry.updated_at })
}

/**
 * Delete one Entry or Reminder - a trip under Logbook Mode is voided
 * (docs/architecture.md#logbook-mode). The answer carries the token the undo is checked against, as a
 * vehicle's does.
 *
 * @param {string} uuid - the vehicle it hangs off
 * @param {Written} type - which kind it is
 * @param {{uuid: string, updated_at: number}} entry - the Entry as it was read
 * @return {Promise<{uuid: string, updated_at: number, closes?: string|null}>} the Entry as the delete left it
 * @throws {ConflictError} when it moved on since it was read
 */
export async function deleteEntry(uuid, type, entry) {
	return request('DELETE', `/api/vehicles/${uuid}/${COLLECTIONS[type]}/${entry.uuid}?updated_at=${entry.updated_at}`)
}

/**
 * Undo a delete, on the token the delete answered with.
 *
 * @param {string} uuid - the vehicle it hangs off
 * @param {Written} type - which kind it is
 * @param {{uuid: string, updated_at: number}} entry - the row as the delete answered with it
 * @return {Promise<object>} the row, back
 * @throws {ConflictError} when it moved on since, or was never deleted
 */
export async function restoreEntry(uuid, type, entry) {
	return request('POST', `/api/vehicles/${uuid}/${COLLECTIONS[type]}/${entry.uuid}/restore`, { updated_at: entry.updated_at })
}

/**
 * One vehicle's reminders, live ones only, in the server's order (src/utils/reminders.js sorts
 * them). The state is where each stands today, and only this read carries the estimate, so a
 * screen reads it again after a write.
 *
 * @param {string} uuid - the vehicle they hang off
 * @return {Promise<Reminder[]>} the reminders
 */
export async function listReminders(uuid) {
	return request('GET', `/api/vehicles/${uuid}/reminders`)
}

/**
 * Every reminder on the vehicles the overview lists, as `listReminders` answers each.
 *
 * @return {Promise<Array<Reminder & {vehicle: string}>>} each naming the vehicle's uuid
 */
export async function listFleetReminders() {
	return request('GET', '/api/reminders')
}

/**
 * What the reminder sheet may start from on this vehicle, and what each fills in.
 *
 * @param {string} uuid - the vehicle
 * @return {Promise<ReminderTemplate[]>} the service intervals, then the inspection where there is one
 */
export async function reminderTemplates(uuid) {
	return request('GET', `/api/vehicles/${uuid}/reminder-templates`)
}

/**
 * Add a reminder. No token, as with a Reading.
 *
 * @param {string} uuid - the vehicle it hangs off
 * @param {object} fields - what the sheet holds: a template key or a title, the mode and what it reads
 * @return {Promise<Reminder>} the reminder as the server wrote it
 */
export async function createReminder(uuid, fields) {
	return request('POST', `/api/vehicles/${uuid}/reminders`, fields)
}

/**
 * Silence a reminder until a day; its due date stays (docs/architecture.md#reminder-engine).
 *
 * @param {string} uuid - the vehicle it hangs off
 * @param {{uuid: string, updated_at: number}} reminder - as it was read
 * @param {string} until - a plain day still to come, `YYYY-MM-DD`
 * @return {Promise<Reminder>} the reminder as it now stands
 * @throws {ConflictError} when it moved on since it was read
 */
export async function snoozeReminder(uuid, reminder, until) {
	return request('POST', `/api/vehicles/${uuid}/reminders/${reminder.uuid}/snooze`, { until, updated_at: reminder.updated_at })
}

/**
 * Skip this occurrence; a recurring reminder moves on to its next one.
 *
 * @param {string} uuid - the vehicle it hangs off
 * @param {{uuid: string, updated_at: number}} reminder - as it was read
 * @return {Promise<Reminder>} the reminder as it now stands
 * @throws {ConflictError} when it moved on since it was read
 */
export async function dismissReminder(uuid, reminder) {
	return request('POST', `/api/vehicles/${uuid}/reminders/${reminder.uuid}/dismiss`, { updated_at: reminder.updated_at })
}

/**
 * Who the vehicle's reminders go to. Only someone who may edit the vehicle reads it; anyone else
 * is refused.
 *
 * @param {string} uuid - the vehicle
 * @return {Promise<Recipient[]>} the list, in the order it was added to
 */
export async function listRecipients(uuid) {
	return request('GET', `/api/vehicles/${uuid}/recipients`)
}

/**
 * Put an account on the list. No token: adding and removing one person commute.
 *
 * @param {string} uuid - the vehicle
 * @param {string} userId - the account
 * @return {Promise<Recipient[]>} the list as it now stands
 */
export async function addRecipient(uuid, userId) {
	return request('POST', `/api/vehicles/${uuid}/recipients`, { user_id: userId })
}

/**
 * Take an account off the list, the owner's included.
 *
 * @param {string} uuid - the vehicle
 * @param {string} userId - the account
 * @return {Promise<Recipient[]>} the list as it now stands
 */
export async function removeRecipient(uuid, userId) {
	return request('DELETE', `/api/vehicles/${uuid}/recipients/${encodeURIComponent(userId)}`)
}

/**
 * One account or group that hears of a vehicle's bookings (docs/architecture.md#booking-notices).
 *
 * @typedef {object} BookingRecipient
 * @property {string} recipient - the account or the group
 * @property {'user'|'group'} recipient_type - which of the two
 * @property {string} display_name - its name, or the recipient where it has none any more
 * @property {string[]} events - the booking events it hears, of the five a vehicle's `booking_notices` names
 */

/**
 * Who hears of the vehicle's bookings; empty means the owner. The owner and managers read it.
 *
 * @param {string} uuid - the vehicle
 * @return {Promise<BookingRecipient[]>} the list, in the order it was added to
 */
export async function listBookingRecipients(uuid) {
	return request('GET', `/api/vehicles/${uuid}/booking-recipients`)
}

/**
 * Put an account or a group on the list, or set the events of one on it; the owner's alone. No
 * token, as addRecipient() sends none. Without events, a new one hears the vehicle's and one on
 * the list keeps its own.
 *
 * @param {string} uuid - the vehicle
 * @param {{ recipient: string, recipient_type: 'user'|'group', events?: string[] }} whom - the account or the group
 * @return {Promise<BookingRecipient[]>} the list as it now stands
 */
export async function addBookingRecipient(uuid, whom) {
	return request('POST', `/api/vehicles/${uuid}/booking-recipients`, {
		recipient: whom.recipient,
		recipient_type: whom.recipient_type,
		...(whom.events === undefined ? {} : { events: whom.events }),
	})
}

/**
 * @param {string} uuid - the vehicle
 * @param {{ recipient: string, recipient_type: 'user'|'group' }} whom - the account or the group
 * @return {Promise<BookingRecipient[]>} the list as it now stands
 */
export async function removeBookingRecipient(uuid, whom) {
	// A group id may hold a slash. Sent encoded, a web server refuses it by default; the route
	// takes the rest of the path as the name.
	const name = whom.recipient.split('/').map(encodeURIComponent).join('/')
	return request('DELETE', `/api/vehicles/${uuid}/booking-recipients/${whom.recipient_type}/${name}`)
}

/**
 * What the session holds on a vehicle through grants: a grant in their own name they may leave,
 * and the groups only the owner can change. The owner holds no grant and gets neither.
 *
 * @typedef {object} Held
 * @property {string|null} role - the role of their own grant, null when they have none
 * @property {{grantee: string, display_name: string, role: string}[]} groups - each group that
 *   reaches the vehicle, with its role
 * @property {Holder[]} [holders] - who reads the vehicle; empty for the owner and for a caller who
 *   holds nothing
 */

/**
 * @typedef {object} Holder
 * @property {string} display_name - the uid is not sent
 * @property {'user'|'group'} grantee_type - an account or a group
 * @property {string} role - a grant's role, or `owner`
 */

/**
 * @param {string} uuid - the vehicle
 * @return {Promise<Held>} what the session holds on it
 */
export async function readHeld(uuid) {
	return request('GET', `/api/vehicles/${uuid}/access`)
}

/**
 * Give back the session's own grant. A group's grant stays: only the owner changes that.
 *
 * @param {string} uuid - the vehicle
 * @return {Promise<Held>} what the session still holds on it
 */
export async function leaveVehicle(uuid) {
	return request('DELETE', `/api/vehicles/${uuid}/access`)
}

/** Core's share types, as its autocomplete takes them. */
const USERS = '0'
const GROUPS = '1'

/**
 * Accounts matching what was typed, for the recipient picker. Core's search, because it applies
 * the instance's rules on who may find whom.
 *
 * @param {string} term - what was typed
 * @return {Promise<Recipient[]>} at most ten accounts
 */
export async function searchUsers(term) {
	// Accounts only: groups, mail addresses and remote accounts are nobody the job can notify.
	return (await autocomplete(term, [USERS]))
		.map((one) => ({ user_id: one.id, display_name: one.label }))
}

/**
 * Who else may use one vehicle: a user or a group, with its role (CONTEXT.md, Vehicle Access).
 *
 * @typedef {object} Grant
 * @property {string} uuid - the grant's identity
 * @property {string} grantee - the account or the group
 * @property {'user'|'group'} grantee_type - which of the two
 * @property {string} display_name - its name, or the grantee where it has none any more
 * @property {'viewer'|'driver'|'manager'} role - what it may do
 * @property {boolean} take_now - whether a driver's Take it now, back by midnight, skips approval
 */

/**
 * @param {string} uuid - the vehicle
 * @return {Promise<Grant[]>} its grants, in the order they were given; the owner alone reads them
 */
export async function listGrants(uuid) {
	return request('GET', `/api/vehicles/${uuid}/grants`)
}

/**
 * Give a user or a group access. Granting to one that already has it changes its role.
 *
 * @param {string} uuid - the vehicle
 * @param {{ grantee: string, grantee_type: 'user'|'group' }} whom - the user or the group
 * @param {string} role - viewer, driver or manager
 * @return {Promise<Grant[]>} the list as it now stands
 */
export async function addGrant(uuid, whom, role) {
	return request('POST', `/api/vehicles/${uuid}/grants`, { grantee: whom.grantee, grantee_type: whom.grantee_type, role })
}

/**
 * @param {string} uuid - the vehicle
 * @param {string} grant - the grant's uuid
 * @param {string} role - its new role
 * @param {boolean} [takeNow] - whether its Take it now skips approval; kept as it is unless given
 * @return {Promise<Grant[]>} the list as it now stands
 */
export async function changeGrant(uuid, grant, role, takeNow) {
	return request('PUT', `/api/vehicles/${uuid}/grants/${grant}`, takeNow === undefined ? { role } : { role, take_now: takeNow })
}

/**
 * Take a grant back. Whoever no longer sees the vehicle leaves its reminder recipients with it.
 *
 * @param {string} uuid - the vehicle
 * @param {string} grant - the grant's uuid
 * @return {Promise<Grant[]>} the list as it now stands
 */
export async function revokeGrant(uuid, grant) {
	return request('DELETE', `/api/vehicles/${uuid}/grants/${grant}`)
}

/**
 * Accounts and groups matching what was typed, for the Access section, by the same core search as
 * searchUsers().
 *
 * @param {string} term - what was typed
 * @return {Promise<{ grantee: string, grantee_type: 'user'|'group', display_name: string }[]>} at
 *   most ten of each
 */
export async function searchGrantees(term) {
	return (await autocomplete(term, [USERS, GROUPS]))
		.map((one) => ({ grantee: one.id, grantee_type: one.source === 'groups' ? 'group' : 'user', display_name: one.label }))
}

/**
 * @param {string} term - what was typed
 * @param {string[]} types - the share types to search
 * @return {Promise<{ id: string, label: string, source: string }[]>} core's matches
 */
async function autocomplete(term, types) {
	const query = new URLSearchParams({ search: term, itemType: 'nextfleet', itemId: '', limit: '10' })
	for (const type of types) {
		query.append('shareTypes[]', type)
	}
	const response = await fetch(`${generateOcsUrl('core/autocomplete/get')}?${query}`, {
		headers: {
			Accept: 'application/json',
			'OCS-APIRequest': 'true',
			requesttoken: getRequestToken() ?? '',
		},
	})
	if (!response.ok) {
		throw new Error(`The server answered ${response.status}`)
	}

	const answer = await response.json()
	return answer?.ocs?.data ?? []
}

/**
 * One page of one vehicle's timeline, newest first; the server merges the tables
 * (docs/architecture.md#the-timeline).
 *
 * @param {string} uuid - the vehicle whose timeline to read
 * @param {object} at - where in it to read
 * @param {string|null} [at.type] - the chip: one kind of Entry, or nothing for all of them
 * @param {string|null} [at.cursor] - what the last page answered with, or nothing for the newest
 * @return {Promise<TimelinePage>} the rows and the cursor the next page starts at
 */
export async function readTimeline(uuid, { type, cursor }) {
	// An empty filter is left out: the server refuses it rather than read it as "everything".
	return request('GET', `/api/vehicles/${uuid}/timeline${queryOf({ type, cursor })}`)
}

/**
 * The vehicle header's figures for one period (lib/Service/KpiService.php). The period is the
 * browser's to name, since a year starts at the person's midnight (src/utils/period.js).
 *
 * @param {string} uuid - the vehicle whose figures to read
 * @param {object} period - what to read them for
 * @param {number} period.from - its first second, unix
 * @param {number} period.to - the second after its last
 * @param {boolean} period.net - whether the person reclaims VAT
 * @return {Promise<Kpis>} the figures
 */
export async function readKpis(uuid, { from, to, net }) {
	const query = new URLSearchParams({ from: String(from), to: String(to), net: String(net) })

	return request('GET', `/api/vehicles/${uuid}/kpis?${query}`)
}

/**
 * The Statistics screen's range (docs/api.md#statistics). The reader names the days and the zone,
 * and the server cuts the buckets at its midnight.
 *
 * @param {object} asked - what to read
 * @param {string} asked.vehicle - a vehicle's uuid; empty for every vehicle
 * @param {string} [asked.from] - the first day, YYYY-MM-DD; with neither end, all of it
 * @param {string} [asked.to] - the day after the last
 * @param {string} asked.tz - the reader's IANA zone
 * @param {boolean} asked.net - whether the person reclaims VAT
 * @param {'mine'|'vehicle'} asked.units - the reader's default units, or each vehicle's own
 * @return {Promise<Statistics>} the range
 */
export async function readStatistics({ vehicle, from, to, tz, net, units }) {
	return request('GET', `/api/statistics${queryOf({ vehicle, from, to, tz, net: String(net), units })}`)
}

/**
 * Every Gap in one vehicle's logbook, oldest first. Not paged: a month header states the whole
 * month's (docs/architecture.md#the-timeline).
 *
 * @param {string} uuid - the vehicle whose Gaps to read
 * @return {Promise<Gap[]>} the Gaps
 */
export async function readGaps(uuid) {
	return request('GET', `/api/vehicles/${uuid}/gaps`)
}

/**
 * Close one Gap as one private trip the server marks reconciled (docs/architecture.md#logbook-mode). The
 * Gap travels as the driver confirmed it, and the server closes nothing that no longer matches.
 *
 * @param {string} uuid - the vehicle the Gap is in
 * @param {Gap} gap - the Gap as it was read and confirmed
 * @return {Promise<Trip>} the trip that closed it
 * @throws {ConflictError} when the Gap has moved or been closed since it was read
 */
export async function closeGap(uuid, gap) {
	return request('POST', `/api/vehicles/${uuid}/gaps/${gap.trip}/close`, {
		distance: gap.distance,
		from_at: gap.from_at,
		to_at: gap.to_at,
	})
}

/**
 * Where the app's own settings are: on the personal settings page (lib/Settings/).
 *
 * @return {string} the page's address
 */
export function settingsUrl() {
	return generateUrl('/settings/user/additional')
}

/**
 * Where one vehicle's Fahrtenbuch for one year is printed. An address rather than a request: the
 * page is opened by navigating to it, which is why the route asks no request token
 * (docs/architecture.md#the-fahrtenbuch-export).
 *
 * @param {string} uuid - the vehicle whose logbook to print
 * @param {string} year - the year as four digits, which is what the route takes
 * @return {string} the page's address
 */
export function logbookUrl(uuid, year) {
	return generateUrl(`/apps/nextfleet/vehicles/${uuid}/logbook/${year}`)
}

/**
 * Where one vehicle's mileage claim for one year is printed; an address for the reason logbookUrl()
 * gives (docs/architecture.md#the-mileage-claim).
 *
 * @param {string} uuid - the vehicle whose business trips to value
 * @param {string} year - the year as four digits
 * @return {string} the page's address
 */
export function mileageClaimUrl(uuid, year) {
	return generateUrl(`/apps/nextfleet/vehicles/${uuid}/mileage/${year}`)
}

/**
 * Where one table of one vehicle's year is saved as CSV; an address for the reason logbookUrl()
 * gives (docs/architecture.md#csv-export).
 *
 * @param {string} uuid - the vehicle whose rows to export
 * @param {string} year - the year as four digits
 * @param {'trips'|'energy'|'maintenance'|'expenses'} table - which file
 * @return {string} the file's address
 */
export function csvUrl(uuid, year, table) {
	return generateUrl(`/apps/nextfleet/vehicles/${uuid}/csv/${year}/${table}`)
}

/**
 * A record in the owner's partner list. Trips link it and keep their own text
 * (docs/adr/0013-a-partner-is-a-record-the-trip-keeps-its-text.md).
 *
 * @typedef {object} Partner
 * @property {string} uuid - identity
 * @property {string} user_id - the owner whose list it is in
 * @property {string} name - unique in the list after trimming and NFC, case kept
 * @property {string|null} address - one free text; only the owner reads it
 * @property {string|null} note - only the owner reads it
 * @property {number} created_at - seconds
 * @property {number} updated_at - the token the next write is checked against
 */

/**
 * @typedef {object} PartnerTrips
 * @property {Partner} partner - the record
 * @property {{vehicle_uuid: string, distance: number|null, per: 'km'|'mi'|'h', trip: Trip}[]} trips - its live trips on the owner's vehicles, by the time
 *   they set off, each with its distance as the sum counts it, in `per`
 * @property {{per: 'km'|'mi'|'h', trips: number, distance: number}[]} distance - their sum per counter unit
 */

/**
 * A period as the partner routes take it: days as for statistics, or neither for all of it.
 *
 * @typedef {{from?: string, to?: string}} Days
 */

/**
 * The caller's own partner list, by name.
 *
 * @return {Promise<Partner[]>} the list
 */
export async function listPartners() {
	return request('GET', '/api/partners')
}

/**
 * Write the whole record back, checked against the token it was read with: a field left out is emptied.
 *
 * @param {Partner} partner - as it was read
 * @param {{name: string, address: string|null, note: string|null}} fields - the record as the form holds it
 * @return {Promise<Partner>} the record under its next token
 * @throws {RefusedError} `name_taken` when another record of the list has the name
 */
export async function updatePartner(partner, fields) {
	return request('PUT', `/api/partners/${partner.uuid}`, { ...fields, updated_at: partner.updated_at })
}

/**
 * Merge a record into another of the list: its trips link the other, their texts stay, and it is gone.
 *
 * @param {Partner} partner - the record that goes, as it was read
 * @param {string} into - the uuid of the record that stays
 * @return {Promise<Partner>} the record that stays
 */
export async function mergePartner(partner, into) {
	return request('POST', `/api/partners/${partner.uuid}/merge`, { into, updated_at: partner.updated_at })
}

/**
 * Delete a record with its address and note. An erasure, so there is no undo; the trip texts stay.
 *
 * @param {Partner} partner - as it was read
 * @return {Promise<{uuid: string, deleted_at: number}>} what is left of it
 */
export async function deletePartner(partner) {
	return request('DELETE', `/api/partners/${partner.uuid}?updated_at=${partner.updated_at}`)
}

/**
 * One partner's trips across the owner's vehicles, as the logbook dates them.
 *
 * @param {string} uuid - the record
 * @param {Days} days - the period
 * @param {'mine'|'vehicle'} units - the reader's default units, or each vehicle's own
 * @return {Promise<PartnerTrips>} the trips and their distance
 */
export async function readPartnerTrips(uuid, days, units) {
	return request('GET', `/api/partners/${uuid}/trips${queryOf({ ...days, units })}`)
}

/**
 * Where those trips are saved as CSV; an address for the reason logbookUrl() gives.
 *
 * @param {string} uuid - the record
 * @param {Days} days - the period
 * @param {'mine'|'vehicle'} units - as for readPartnerTrips()
 * @return {string} the file's address
 */
export function partnerCsvUrl(uuid, days, units) {
	return generateUrl(`/apps/nextfleet/partners/${uuid}/csv${queryOf({ ...days, units })}`)
}

/**
 * A record in the owner's cost-centre list. An entry names one in `cost_centre_uuid`.
 *
 * @typedef {object} CostCentre
 * @property {string} uuid - identity
 * @property {string} user_id - the owner whose list it is in
 * @property {string|null} code - such as `4711`; unique in the list when given
 * @property {string} name - unique in the list
 * @property {boolean} archived - no longer offered, but kept on the entries that name it
 * @property {number} created_at - seconds
 * @property {number} updated_at - the token the next write is checked against
 */

/**
 * The caller's own list and the lists of the owners whose vehicles the caller reaches, archived
 * records too. A sheet offers the vehicle owner's.
 *
 * @return {Promise<CostCentre[]>} the records, by owner and name
 */
export async function listCostCentres() {
	return request('GET', '/api/cost-centres')
}

/**
 * Add a record to the caller's own list.
 *
 * @param {{code: string|null, name: string}} fields - the record
 * @return {Promise<CostCentre>} the record as stored
 * @throws {RefusedError} `code_taken` or `name_taken` when another record has it
 */
export async function createCostCentre(fields) {
	return request('POST', '/api/cost-centres', fields)
}

/**
 * Write the whole record back, checked against the token it was read with.
 *
 * @param {CostCentre} centre - as it was read
 * @param {{code: string|null, name: string, archived: boolean}} fields - the record as it is to be
 * @return {Promise<CostCentre>} the record under its next token
 * @throws {RefusedError} `code_taken` or `name_taken` when another record has it
 */
export async function updateCostCentre(centre, fields) {
	return request('PUT', `/api/cost-centres/${centre.uuid}`, { ...fields, updated_at: centre.updated_at })
}

/**
 * Delete a record that nothing names.
 *
 * @param {CostCentre} centre - as it was read
 * @return {Promise<{uuid: string, deleted_at: number}>} what is left of it
 * @throws {RefusedError} `in_use` while an entry or a vehicle names it
 */
export async function deleteCostCentre(centre) {
	return request('DELETE', `/api/cost-centres/${centre.uuid}?updated_at=${centre.updated_at}`)
}

/**
 * @typedef {object} Budget
 * @property {string} uuid - identity
 * @property {number} year - the calendar year, in the owner's time zone
 * @property {number} amount - cents in the vehicle's currency
 * @property {boolean} net - whether the amount, and the costs held against it, are net of VAT
 * @property {number} created_at - seconds
 * @property {number} updated_at - the token the next write is checked against
 * @property {number|null} deleted_at - seconds, null while it stands
 * @property {string} created_by - the owner who set it
 */

/**
 * A vehicle's budgets, by year; none for a reader the costs are kept from.
 *
 * @param {string} uuid - the vehicle
 * @return {Promise<Budget[]>} the budgets
 */
export async function listBudgets(uuid) {
	return request('GET', `/api/vehicles/${uuid}/budgets`)
}

/**
 * Set the budget of a year the vehicle has none for. The owner's alone.
 *
 * @param {string} uuid - the vehicle
 * @param {{year: number, amount: number, net: boolean}} fields - the budget
 * @return {Promise<Budget>} the budget as stored
 * @throws {RefusedError} `no_currency` for a vehicle without one, `year_taken` for a year with a budget
 */
export async function createBudget(uuid, fields) {
	return request('POST', `/api/vehicles/${uuid}/budgets`, fields)
}

/**
 * Change the amount and whether it is net, checked against the token it was read with.
 *
 * @param {string} uuid - the vehicle
 * @param {Budget} budget - as it was read
 * @param {{amount: number, net: boolean}} fields - the budget as it is to be
 * @return {Promise<Budget>} the budget under its next token
 */
export async function updateBudget(uuid, budget, fields) {
	return request('PUT', `/api/vehicles/${uuid}/budgets/${budget.uuid}`, { ...fields, updated_at: budget.updated_at })
}

/**
 * Delete a budget. There is no undo: setting the year again is the way back.
 *
 * @param {string} uuid - the vehicle
 * @param {Budget} budget - as it was read
 * @return {Promise<Budget>} the budget as deleted
 */
export async function deleteBudget(uuid, budget) {
	return request('DELETE', `/api/vehicles/${uuid}/budgets/${budget.uuid}?updated_at=${budget.updated_at}`)
}

/**
 * One vehicle's papers (docs/architecture.md#documents).
 *
 * @param {string} uuid - the vehicle
 * @return {Promise<Document[]>} the list
 */
export async function listDocuments(uuid) {
	return request('GET', `/api/vehicles/${uuid}/documents`)
}

/**
 * Attach a file the person picked in Files. No token: nothing edits a document.
 *
 * @param {string} uuid - the vehicle
 * @param {{file_id: number, kind: string, linked_type?: string, linked_uuid?: string}} fields - the
 *   file, what it is, and the entry it belongs to or neither
 * @return {Promise<Document[]>} the list as it now stands
 */
export async function attachDocument(uuid, fields) {
	return request('POST', `/api/vehicles/${uuid}/documents`, fields)
}

/**
 * Take a paper off the vehicle; the file stays in Files.
 *
 * @param {string} uuid - the vehicle
 * @param {string} document - the paper's uuid
 * @return {Promise<Document[]>} the list as it now stands
 */
export async function detachDocument(uuid, document) {
	return request('DELETE', `/api/vehicles/${uuid}/documents/${document}`)
}

/**
 * Put a removed paper back. No token, for the reason detaching takes none.
 *
 * @param {string} uuid - the vehicle
 * @param {string} document - the paper's uuid
 * @return {Promise<Document[]>} the list as it now stands
 */
export async function restoreDocument(uuid, document) {
	return request('POST', `/api/vehicles/${uuid}/documents/${document}/restore`)
}

/**
 * Where one paper is saved from; an address for the reason logbookUrl() gives. Served by us, so a
 * driver reaches the owner's file without a share.
 *
 * @param {string} uuid - the vehicle
 * @param {string} document - the paper's uuid
 * @return {string} the file's address
 */
export function documentUrl(uuid, document) {
	return generateUrl(`/apps/nextfleet/vehicles/${uuid}/documents/${document}`)
}

/**
 * One paper's file, fetched from documentUrl() rather than followed: a refusal is JSON, which a
 * followed link would show in place of the app.
 *
 * @param {string} uuid - the vehicle
 * @param {string} document - the paper's uuid
 * @return {Promise<Blob>} the file
 * @throws {NotFoundError} when the paper or its file is gone
 * @throws {LockedError} when somebody is writing the file
 */
export async function fetchDocument(uuid, document) {
	const response = await fetch(documentUrl(uuid, document))
	if (!response.ok) {
		throw refusal(response, await parse(response))
	}

	return response.blob()
}

/**
 * What importing a file of the person's own would do, row by row (docs/architecture.md#import).
 * Stateless: nothing is kept between this and runImport().
 *
 * @param {string} uuid - the vehicle
 * @param {ImportAsked} asked - the file, the format and the answers
 * @return {Promise<ImportPreview>} the columns, the open questions, the counts and a sample
 * @throws {ImportRefusedError} when the file is not one an import reads
 * @throws {NotFoundError} when the file is not the person's own
 */
export async function previewImport(uuid, asked) {
	return request('POST', `/api/vehicles/${uuid}/import/preview`, asked)
}

/**
 * Create what the preview with the same answers counted, in one go.
 *
 * @param {string} uuid - the vehicle
 * @param {ImportAsked & {etag: string}} asked - the preview's request and the etag it answered
 * @return {Promise<ImportResult>} the counts, and what was created
 * @throws {ChangedError} when the file changed since the preview
 */
export async function runImport(uuid, asked) {
	return request('POST', `/api/vehicles/${uuid}/import`, asked)
}

/**
 * Take back exactly what one import created, all of it or nothing.
 *
 * @param {string} uuid - the vehicle
 * @param {{type: string, uuid: string}[]} created - the import's answer's list, as it came
 * @return {Promise<{undone: number}>} how many went
 * @throws {ChangedError} when one of them is no longer as the import left it
 */
export async function undoImport(uuid, created) {
	return request('POST', `/api/vehicles/${uuid}/import/undo`, { created })
}

/**
 * What a unit change asks for: each unit it changes, and those whose numbers convert. Every other
 * changed unit is relabelled, its numbers kept.
 *
 * @typedef {object} UnitsAsked
 * @property {string} [odo_unit] - the counter unit
 * @property {string} [volume_unit] - the volume unit
 * @property {string} [gas_unit] - the gas unit
 * @property {string[]} convert - the unit columns whose values convert
 */

/**
 * What a unit change would do (docs/architecture.md#the-unit-change). A value is an integer in
 * the unit, or thousandth of it, its column keeps.
 *
 * @typedef {object} UnitPreview
 * @property {Record<string, {from: string, to: string, convert: boolean}>} units - each unit that changes
 * @property {{before: number, after: number}|null} reading - the newest live Reading
 * @property {{energy: string, before: {odo: number|null, amount: number, unit_price: number|null}, after: {odo: number|null, amount: number, unit_price: number|null}}|null} fill_up - the newest live fill-up
 * @property {{before: number, after: number}|null} tank_ml - the tank
 * @property {number} values - how many stored values change
 * @property {{uuid: string, started_at: number, started_at_off: number, distance: number, counted: number}[]} unfit -
 *   the trips with a distance and no counter pair whose converted distance no longer matches the
 *   converted counter; `counted` is what the counter gives
 */

/**
 * What changing a vehicle's units would do. Written nowhere.
 *
 * @param {string} uuid - the vehicle
 * @param {UnitsAsked} asked - the units and what converts
 * @return {Promise<UnitPreview>} the preview
 * @throws {RefusedError} `logbook_kept` when a logbook keeps the numbers
 */
export async function previewUnits(uuid, asked) {
	const query = new URLSearchParams()
	for (const column of /** @type {('odo_unit'|'volume_unit'|'gas_unit')[]} */ (['odo_unit', 'volume_unit', 'gas_unit'])) {
		const unit = asked[column]
		if (unit) {
			query.set(column, unit)
		}
	}
	query.set('convert', asked.convert.join(','))

	return request('GET', `/api/vehicles/${uuid}/units/preview?${query}`)
}

/**
 * Change a vehicle's units, all its rows in one go. Only the owner.
 *
 * @param {Vehicle} vehicle - the vehicle as read, carrying its token
 * @param {UnitsAsked} asked - the units and what converts
 * @return {Promise<Vehicle>} the vehicle in its new units
 * @throws {ConflictError} when the vehicle or one of its rows moved on since it was read
 */
export async function changeUnits(vehicle, asked) {
	return request('POST', `/api/vehicles/${vehicle.uuid}/units`, { ...asked, updated_at: vehicle.updated_at })
}

/**
 * Take back the vehicle's newest unit change, until a value in one of its units changes.
 *
 * @param {Vehicle} vehicle - the vehicle as read, carrying its token
 * @return {Promise<Vehicle>} the vehicle in its former units
 * @throws {RefusedError} `not_undoable` once such a value changed, `ended` naming how
 */
export async function undoUnits(vehicle) {
	return request('POST', `/api/vehicles/${vehicle.uuid}/units/undo`, { updated_at: vehicle.updated_at })
}

/**
 * One vehicle's bookings from a week ago on, by start: the coming ones and the last week's.
 *
 * @param {string} uuid - the vehicle
 * @param {object} [since] - how far back instead
 * @param {number} [since.from] - the instant, seconds, the bookings reach past; 0 for all of them
 * @return {Promise<Booking[]>} the list
 */
export async function listBookings(uuid, { from } = {}) {
	return request('GET', `/api/vehicles/${uuid}/bookings${from === undefined ? '' : `?from=${from}`}`)
}

/**
 * Whom the owner or a manager may book the vehicle for: everybody who may book it, the session
 * included, by name. Anyone else is refused.
 *
 * @param {string} uuid - the vehicle
 * @return {Promise<Recipient[]>} the accounts, by display name
 */
export async function listBookers(uuid) {
	return request('GET', `/api/vehicles/${uuid}/bookers`)
}

/**
 * Book the vehicle for the session, or, as the owner or a manager, for `user_id`. No token: nothing
 * was read that it could lose a race against.
 *
 * @param {string} uuid - the vehicle
 * @param {object} fields - the span, each end with its offset, the purpose, and whom it is for
 * @return {Promise<Booking>} the booking as the server wrote it
 * @throws {BookingConflictError} when another live booking holds part of the span
 */
export async function createBooking(uuid, fields) {
	return request('POST', `/api/vehicles/${uuid}/bookings`, fields)
}

/**
 * Move the span or rewrite the purpose. It states the whole booking: an absent purpose is cleared.
 *
 * @param {string} uuid - the vehicle
 * @param {{uuid: string, updated_at: number}} booking - as it was read
 * @param {object} fields - the span and the purpose
 * @return {Promise<Booking>} the booking as it now stands
 * @throws {ConflictError} when it moved on since it was read
 * @throws {BookingConflictError} when another live booking holds part of the new span
 */
export async function changeBooking(uuid, booking, fields) {
	return request('PUT', `/api/vehicles/${uuid}/bookings/${booking.uuid}`, { ...fields, updated_at: booking.updated_at })
}

/**
 * Cancel a booking. The row stays, `cancelled`; a booker who did not cancel it is told.
 *
 * @param {string} uuid - the vehicle
 * @param {{uuid: string, updated_at: number}} booking - as it was read
 * @return {Promise<Booking>} the booking as the cancel left it
 * @throws {ConflictError} when it moved on since it was read
 */
export async function cancelBooking(uuid, booking) {
	return request('DELETE', `/api/vehicles/${uuid}/bookings/${booking.uuid}?updated_at=${booking.updated_at}`)
}

/**
 * Answer a booking that waits for one, as the owner or a manager.
 *
 * @param {string} uuid - the vehicle
 * @param {Booking} booking - the booking as read: its token goes along
 * @param {'approve'|'ask'|'decline'} answer - which of the three
 * @param {string} comment - for the booker; empty for none
 * @return {Promise<Booking>} the booking as answered
 * @throws {ConflictError} when the booking changed since it was read
 */
export async function answerBooking(uuid, booking, answer, comment) {
	return request('POST', `/api/vehicles/${uuid}/bookings/${booking.uuid}/${answer}`, { updated_at: booking.updated_at, comment })
}

/**
 * Take the car under a booking. No token: a booking already out refuses a second check-out. The
 * server stamps the moment; the client says only its offset.
 *
 * @param {string} uuid - the vehicle
 * @param {{uuid: string}} booking - the booking it is taken under
 * @param {Handover} handover - what the driver read off the car
 * @return {Promise<Booking>} the booking, now `out`
 * @throws {BookingConflictError} when the car is still out with someone, or booked until then
 */
export async function checkOut(uuid, booking, handover) {
	return request('POST', `/api/vehicles/${uuid}/bookings/${booking.uuid}/check-out`, handover)
}

/**
 * Give the car back. Writes no Reading: the trip it answers a draft of is the evidence
 * (docs/architecture.md, "A booking is a plan").
 *
 * @param {string} uuid - the vehicle
 * @param {{uuid: string}} booking - the booking it was taken under
 * @param {Handover} handover - what the driver read off the car
 * @return {Promise<Booking>} the booking, now `returned`, its trip as a draft
 */
export async function checkIn(uuid, booking, handover) {
	return request('POST', `/api/vehicles/${uuid}/bookings/${booking.uuid}/check-in`, handover)
}

/**
 * The files in the person's inbox folder that no paper references yet (docs/architecture.md#the-inbox).
 *
 * @return {Promise<Inbox>} the folder, the newest of them, and how many wait
 */
export async function readInbox() {
	return request('GET', '/api/inbox')
}

/**
 * Nextcloud's own thumbnail of a file; no preview code of ours. A PDF gets core's icon, since an
 * instance previews PDFs only when its admin enabled that.
 *
 * @param {Pick<Waiting, 'file_id'|'mime'>} file - one waiting in the inbox
 * @return {string} the image's address
 */
export function thumbnailUrl(file) {
	if (file.mime === 'application/pdf') {
		return imagePath('core', 'filetypes/application-pdf')
	}

	return generateUrl(`/core/preview?fileId=${file.file_id}&x=256&y=256&a=1&mimeFallback=true`)
}

/**
 * What the QR sticker carries: the app opened on the vehicle with the entry sheet up (docs/ui.md,
 * "The QR shortcut"). Absolute, because a phone's camera has no page to resolve it against. It
 * names the vehicle and nothing else; opening it still takes a session (docs/security.md).
 *
 * @param {string} uuid - the vehicle
 * @return {string} the address
 */
export function stickerUrl(uuid) {
	const query = new URLSearchParams({ vehicle: uuid, entry: 'new' })
	return new URL(`${generateUrl('/apps/nextfleet/')}?${query}`, window.location.href).href
}

/**
 * This user's settings. No identity in the URL: a session reaches its own and no others
 * (docs/security.md).
 *
 * @return {Promise<Settings>} the choices and the options they are picked from
 */
export async function getPreferences() {
	return request('GET', '/api/preferences')
}

/**
 * Change a preference. It carries no token — a personal setting has one writer, so there is no
 * race to lose (docs/architecture.md#concurrency).
 *
 * @param {Partial<Settings['preferences']>} fields - the preferences to change, the rest untouched
 * @return {Promise<Settings>} the settings as the server now holds them
 */
export async function savePreferences(fields) {
	return request('PUT', '/api/preferences', fields)
}

/**
 * A query string of the values given, in their order. An empty or missing value is left out, and
 * with none left there is no `?` either.
 *
 * @param {Record<string, string|null|undefined>} fields - by parameter name
 * @return {string} `?a=1&b=2`, or nothing
 */
function queryOf(fields) {
	const query = new URLSearchParams()
	for (const [name, value] of Object.entries(fields)) {
		if (value) {
			query.set(name, value)
		}
	}
	const asked = query.toString()

	return asked === '' ? '' : `?${asked}`
}

/**
 * @param {string} method - the HTTP verb
 * @param {string} path - below the app's own route prefix, query string included (queryOf())
 * @param {object} [body] - sent as JSON, which Nextcloud merges into the request parameters
 * @return {Promise<any>} the parsed answer
 */
async function request(method, path, body) {
	let response
	try {
		response = await fetch(generateUrl(`/apps/nextfleet${path}`), {
			method,
			headers: {
				'Content-Type': 'application/json',
				requesttoken: getRequestToken() ?? '',
			},
			// A read sends no body at all.
			body: body === undefined ? undefined : JSON.stringify(body),
		})
	} catch (error) {
		// fetch's one way of saying the network is gone, worded differently by every browser.
		if (error instanceof TypeError) {
			throw new OfflineError(t('nextfleet', 'No connection to the server. Everything you typed is still here — try again when you have signal.'))
		}
		throw error
	}

	const answer = await parse(response)
	if (response.ok) {
		return answer
	}

	throw refusal(response, answer)
}

/**
 * The error a refused request is thrown as, by what the server answered.
 *
 * @param {Response} response - the refusal
 * @param {any} answer - its parsed body, or null
 * @return {Error} the error to throw
 */
function refusal(response, answer) {
	// Nextcloud answers its own failed CSRF check with 412 as well, so the conflict is the one
	// the body claims, not the one the status suggests.
	if (response.status === 412 && answer?.conflict === true) {
		return answer.reason === 'units_changed' ? new UnitsChangedError(answer.message) : new ConflictError(answer.message)
	}
	if (response.status === 404) {
		return new NotFoundError(answer?.message ?? 'Not found')
	}
	if (response.status === 409 && answer?.booking) {
		return new BookingConflictError(answer.message, answer.booking)
	}
	if (response.status === 409) {
		return new ChangedError(answer?.message ?? 'Changed meanwhile')
	}
	if (response.status === 422 && typeof answer?.reason === 'string') {
		return new ImportRefusedError(answer.message, answer.reason, answer.row ?? null)
	}
	if (response.status === 423) {
		return new LockedError(answer?.message ?? 'Locked')
	}
	if (response.status === 400 && typeof answer?.reason === 'string') {
		return new RefusedError(answer.message, answer.reason, answer.ended ?? null)
	}
	if (response.status >= 500 || answer === null) {
		return new UnansweredError(answer?.message ?? `The server answered ${response.status}`)
	}

	return new Error(answer?.message ?? `The server answered ${response.status}`)
}

/**
 * @param {Response} response - the answer to read
 * @return {Promise<any>} its JSON body, or null when it carries none
 */
async function parse(response) {
	try {
		return await response.json()
	} catch {
		// A login page after an expired session is not JSON; the status still tells the failure.
		return null
	}
}
