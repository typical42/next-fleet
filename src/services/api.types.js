/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// The shapes api.js sends and reads, as JSDoc types. Nothing here runs.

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
 * @property {number|null} [deleted_at] - when it went to the trash, seconds; a retry's answer can
 *   carry one (docs/api.md#retried-creates)
 * @property {string[]} [may] - what the session may do on it: `view`, `log`, `edit`, `delete`,
 *   `own`, `costs`, `take_now` (CONTEXT.md, Vehicle Access), and `book` - `log` on a car in service; the
 *   server's answer, never a field a client sends
 * @property {string|null} [owned_by] - the owner's display name when the session reached it through
 *   a grant; null on the session's own
 * @property {{user_id: string, user_name: string, ends_at: number, ends_at_off: number}|null} [out_with]
 *   - who has the car checked out, and the end of their booking; null while it is not out
 * @property {VehicleStatus|null} [status] - why it cannot be used now (CONTEXT.md, Status); null
 *   while it is ready, and on a vehicle disposed of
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
 * @property {number|null} [unit_change] - the id of the newest unit change, null where that is an
 *   undo; told the owner only, else null
 */

/**
 * A vehicle's open outage as the vehicle carries it. Overdue is the reader's to work out: it is by
 * their day.
 *
 * @typedef {object} VehicleStatus
 * @property {string} outage - the outage's uuid
 * @property {'workshop'|'defective'} value - which of the two
 * @property {number} started_at - since when, seconds
 * @property {number} started_at_off - the UTC offset it started at, minutes
 * @property {string|null} [started_at_tz] - the IANA zone that start was stated in
 * @property {string|null} expected_back - the day it is expected back, `YYYY-MM-DD`
 * @property {string|null} workshop - the workshop's name
 * @property {string|null} note - what everyone who sees the vehicle reads
 * @property {number} updated_at - the outage's token, which its next write is checked against
 */

/**
 * One stay of a vehicle out of use (CONTEXT.md, Outage).
 *
 * @typedef {object} Outage
 * @property {string} uuid - identity
 * @property {'workshop'|'defective'} status - which of the two
 * @property {number} started_at - seconds
 * @property {number} started_at_off - the UTC offset it started at, minutes
 * @property {string|null} started_at_tz - the IANA zone that start was stated in
 * @property {number|null} ended_at - seconds; null while it is the vehicle's status
 * @property {number|null} ended_at_off - the UTC offset it ended at, minutes
 * @property {string|null} ended_at_tz - the IANA zone that end was stated in
 * @property {string|null} ended_by - who ended it
 * @property {string|null} expected_back - the day the vehicle is expected back, `YYYY-MM-DD`
 * @property {string|null} workshop - the workshop's name
 * @property {string|null} note - free text
 * @property {number} created_at - seconds
 * @property {number} updated_at - the token the next write is checked against
 * @property {number|null} deleted_at - seconds, null while it stands
 * @property {string} created_by - who set it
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
 * @property {string|null} [started_at_tz] - the IANA zone it set off in, where one was named
 * @property {string|null} [ended_at_tz] - the IANA zone it arrived in, where one was named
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
 * its unit by `energy` (amountUnit() in unitWords.js), money in gross cents.
 *
 * @typedef {object} Energy
 * @property {string} uuid - identity
 * @property {string} energy - petrol, diesel, lpg, cng or electric
 * @property {number} amount - thousandths of its unit (amountUnit() in unitWords.js)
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
 * @property {string|null} type - one of MAINTENANCE_TYPES (src/utils/words.js)
 * @property {string|null} vendor - who did it
 * @property {number|null} cost - gross cents
 * @property {string|null} [cost_centre_uuid] - the cost centre of the vehicle owner's list it counts to; null for none
 */

/**
 * One Expense (CONTEXT.md).
 *
 * @typedef {object} Expense
 * @property {string} uuid - identity
 * @property {string|null} category - one of EXPENSE_CATEGORIES (src/utils/words.js)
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
 * @property {string|null} [occurred_at_tz] - the IANA zone it happened in, where one was named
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
 * distances (lib/Service/Figures/ConsumptionService.php).
 *
 * @typedef {object} PeriodConsumption
 * @property {string} energy - the energy
 * @property {number} amount - thousandths of its unit (amountUnit() in unitWords.js)
 * @property {number} distance - in the measuring counter's unit
 * @property {'km'|'mi'|'h'} per - the measuring counter's unit
 * @property {number} value - as a Consumption's
 * @property {string|null} unit - as a Consumption's
 */

/**
 * What a vehicle cost in a period (lib/Service/Figures/CostService.php). Money is cents; `value`,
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
 * @property {number} amount - thousandths of the amount's unit (amountUnit() in unitWords.js), summed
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
 * The Statistics screen's range (lib/Service/Figures/StatisticsService.php), cut at the reader's midnight.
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
 * A period's CO₂ estimate (lib/Service/Figures/EmissionService.php).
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
 * @property {string|null} [starts_at_tz] - the IANA zone its start was planned in, where one was named
 * @property {string|null} [ends_at_tz] - the IANA zone its end was planned in, where one was named
 * @property {string|null} purpose - what it is for
 * @property {'booked'|'out'|'returned'|'cancelled'} state - where it stands
 * @property {number|null} out_at - when the car was taken, seconds
 * @property {number|null} out_at_off - the UTC offset it was taken at, minutes
 * @property {string|null} [out_at_tz] - the IANA zone it was taken in, where one was named
 * @property {number|null} out_odo - the main counter as it was taken
 * @property {number|null} out_level - the tank or battery as it was taken, percent
 * @property {string|null} out_notes - what the driver noted on taking it
 * @property {string|null} out_by - who handed it over: the booker, or the owner or a manager for them
 * @property {number|null} in_at - when it was given back, seconds
 * @property {number|null} in_at_off - the UTC offset it was given back at, minutes
 * @property {string|null} [in_at_tz] - the IANA zone it was given back in, where one was named
 * @property {number|null} in_odo - the main counter as it was given back
 * @property {number|null} in_level - the tank or battery as it was given back, percent
 * @property {string|null} in_notes - what the driver noted on giving it back
 * @property {string|null} in_by - who took it back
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
 * @property {string|null} [at_tz] - the browser's IANA zone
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
 * @property {string|null} [started_at_tz] - the IANA zone it was taken in, where one was named
 * @property {number} ended_at - when it was given back, seconds
 * @property {number} ended_at_off - minutes
 * @property {string|null} [ended_at_tz] - the IANA zone it was given back in, where one was named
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
 * What a create may carry besides its fields.
 *
 * @typedef {object} Retried
 * @property {string} [client_uuid] - the uuid the client picked for the new row: a create sent
 *   again under it answers that row instead of writing another (docs/api.md#retried-creates)
 */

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
 * @typedef {object} EnergyPrefill
 * @property {number|null} vat_rate - the jurisdiction's standard rate on the day, basis points, or
 *   null where it states none
 * @property {{ station: string, energy: string, unit_price: number|null }[]} stations - where this
 *   vehicle filled up, latest first, with the price each last charged per energy
 */

/**
 * @typedef {object} MaintenancePrefill
 * @property {number|null} vat_rate - as in EnergyPrefill
 * @property {string[]} vendors - the vendors this vehicle has used, each once, latest first
 */

/**
 * What an edit, a delete and an undo reach below a vehicle: every kind of Entry, and a Reminder,
 * which is not an Entry but is written the same way.
 *
 * @typedef {Entry['type']|'reminder'} Written
 */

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
 * A unit change made.
 *
 * @typedef {object} UnitChange
 * @property {Vehicle} vehicle - the vehicle in its new units
 * @property {number} change - the change's id, which its undo names
 */

// Without an export, the file is no module and import('./api.types.js') finds nothing.
export {}
