# NextFleet

A Nextcloud app for keeping a vehicle logbook. The glossary below is the language the code, the UI
and the docs all use. It holds terms only; the design lives in [plan.md](plan.md) and
[docs/](docs/).

## Language

### Vehicle and its records

**Vehicle**:
A car, motorcycle, van, truck, trailer, tractor or generator someone keeps records for. Identified
by its `uuid`; the plate is a mutable label.
_Avoid_: Car, asset

**Display Name**:
An optional free-text label of a Vehicle, seen by everyone with access to it. The plate stays the
Vehicle's name in mails, notices, exports, the audit trail and the logbook; there a Vehicle without
a plate is called by its Display Name, else by make and model. Not a Nextcloud account's display
name, which names a person.
_Avoid_: Nickname, alias

**Second Label**:
The line under a Vehicle's name on screen and in search: its Display Name, else make and model with
the Body Type, leaving out what already reads as the name. Search leaves out the Body Type.
_Avoid_: Subtitle (the Second Label with a lifecycle other than active)

**Vehicle Type**:
The coarse class of a Vehicle: car, motorcycle, van, truck, trailer, tractor or generator. The
rules read it — the mileage rate, the inspection, the default counter unit
([ADR 0010](docs/adr/0010-the-vehicle-type-drives-rules-the-eu-codes-are-data.md)).
_Avoid_: Category, kind

**EU Category**:
Field J of the registration certificate, a vehicle category of EU type approval: `M1`, `N3G`,
`L3e-A2`, `T1b`. Data beside the Vehicle Type, which it may pre-fill; no rule reads it.
_Avoid_: Vehicle class, type (alone)

**Body Type**:
The EU body code of a Vehicle, with its two-digit add-on where it takes one: `AC`, `BA03`. Fits its
EU Category or is refused. Data, as the EU Category is.
_Avoid_: Bodywork, Aufbau (in code)

**Entry**:
Anything a person creates through the entry sheet: a Trip, an Energy Entry, a Maintenance Record, an
Odometer Entry or an Expense.
_Avoid_: Record, item

**Odometer Entry**:
The one Entry that is its own Reading — a `fleet_odo_readings` row with `source_type: manual`,
carrying no content beyond the number. Every other Reading is written by an Entry that has content
of its own.

**Trip**:
One journey with a start and an end, categorised business, private or commute.
_Avoid_: Journey, drive, ride

**Energy Entry**:
One fill-up or one charging session. Table `fleet_energy`.
_Avoid_: Fuel entry, refuel, fill-up (as the type name), charge

**Maintenance Record**:
One piece of work done on a vehicle — service, repair, inspection, tyres or upgrade. Table
`fleet_maintenance`; "service" is one of its types, never the whole class.
_Avoid_: Service record, job, work order

**Expense**:
A money row that is neither energy nor maintenance: insurance, tax, toll, parking, fine, lease.
_Avoid_: Cost (see below)

**Cost**:
Any money figure, whatever its source. Energy, maintenance and expenses are all costs; only
`fleet_expenses` rows are Expenses.

**Document**:
A Nextcloud file linked to a vehicle, to one of its entries, or to one of its bookings (a handover
photo). Referenced by `file_id`; its path is a label, exactly as a plate is.

**Inbox**:
A folder of a user's own Files, chosen by them, whose images and PDFs that no Document references
yet wait to be attached. The app only lists it; it never moves a file out of it.
_Avoid_: Upload folder, queue

**Import**:
Entries written at once from another tool's CSV export, a file from the user's own Files, after a
preview of what it would write. Energy Entries, Maintenance Records, Expenses and Odometer Entries;
never a Trip. Undone as a whole, or Entry by Entry.
_Avoid_: Upload, migration, sync

**Engine**:
A vehicle's drivetrain classification — petrol, diesel, lpg, cng, electric, hybrid. For display,
filtering only; the CO₂ Estimate reads each Energy Entry's energy instead.

**Energy Types**:
The set of energy a vehicle actually accepts. Authoritative: it decides which options the entry
sheet offers and which consumption figures exist. A plug-in hybrid is `hybrid` / `[petrol,
electric]`.

**Lifecycle**:
A vehicle is `active`, `laid_up` (seasonal or off the road — reminders pause) or `disposed` (sold or
scrapped — reminders stop, records stay).
_Avoid_: Active flag, archived, inactive

**Status**:
Whether a Vehicle can be used now: Ready, In the workshop (`workshop`) or Defective (`defective`).
It is the Vehicle's open Outage, and Ready is none. Set by the owner or a manager, seen by everyone
who sees the Vehicle, and never changed by the clock. A disposed Vehicle has none.
_Avoid_: Lifecycle, availability, in service (that is the Lifecycle `active`)

**Outage**:
One stay of a Vehicle out of use, with a start, an end once it is over, and why. Table
`fleet_outages`. A Vehicle has one open at most, and two never overlap; a switch of the Status ends
one and starts the next at the same moment.
_Avoid_: Downtime, workshop visit (a Defective Vehicle is at none), Maintenance Record

### Odometer

**Reading**:
One row in `fleet_odo_readings`: a vehicle's counter at a moment in time. Written by an Entry, never
edited directly. Apart from an Odometer Entry, a Reading is not an Entry.
_Avoid_: Mileage, km stand

**Observed Reading**:
A Reading whose value a person actually read off the counter.

**Derived Reading**:
A Reading computed rather than read — the one a distance-only Trip writes. An Observed Reading always
wins over a Derived one; contradicted Derived Readings are Flagged, never corrected silently.

**Value**:
What a Reading holds — kilometres, miles or engine hours: `odo_unit` on the main counter, `second_unit` on
the second. Each counter is a chain of its own. Never called "km".

**Segment**:
The span between two Observed Readings that consumption may be computed over. A Gap, a Flag or a
Reset ends one.

**Reset**:
A Flagged Reading answered "the counter was replaced" (`kind = reset`): the Reading, not the swap
of the cluster behind it. It is never Flagged, and the counter's Segments start over at it; a
distance adds up the Segments on either side.

**Gap**:
Distance before a Trip that no Trip accounts for: its `start_odo` above the Reading the last Trip
before it left. A Reading with no journey around it proves the counter moved and accounts for no
distance. Closed one at a time by a Reconciliation Trip, never in bulk.

**Reconciliation Trip**:
A private Trip created to close a Gap. Marked in the audit trail as derived rather than observed.

**Flag**:
A "check this" marker on a record that is implausible but saved anyway. Never a rejection.
_Avoid_: Error, warning, validation failure

**Voided**:
A record deleted under Logbook Mode: soft-deleted, kept, audited, and listed as voided in the
export. Only outside Logbook Mode does a delete eventually disappear.

### Reminders

**Reminder**:
One thing that will come due for one vehicle, by date, by odometer, or by whichever comes first.
_Avoid_: Due item, task, alert

**Reminder Template**:
A translatable definition a Reminder can be created from (oil change, HU/AU, tyre swap): mode,
recurrence and lead, never a due date. Service templates are the same everywhere; the inspection
is the Jurisdiction's.
_Avoid_: Preset, rule

**Occurrence**:
One round of a recurring Reminder. Closing or dismissing it moves the same Reminder to the next;
deleting the Reminder ends them all.

**Close**:
What a Maintenance Record does to the Occurrence of the Reminder it names. Deleting the Record, or
changing it so it closes another Reminder or none, takes the Close back. When another Record closed
the next Occurrence from the due this Close set, it hands what it kept up to that Record instead.
_Avoid_: Complete, withdraw (that is a notice), handover or hand-over (that is a Booking's)

**Warning Point**:
A moment a date Reminder tells its Recipients: a month before, at the start of the month it is due,
on the due date. Overdue always tells; an odometer Reminder has one point, `due_odo − lead_odo`.
_Avoid_: Lead days, alert

**Recipient**:
An account on a vehicle's list of whom its Reminders tell. Being on it grants no Vehicle Access.
_Avoid_: Subscriber, watcher

**Digest**:
The one mail a Recipient gets on a day, covering every vehicle on their list with news.

**Notification Receipt**:
The row saying a Warning Point was sent to one Recipient on one channel (`app` or `mail`). Table
`fleet_reminder_receipts`. Not a purchase receipt, which is a Document.

### Access

**Vehicle Access**:
Our own permission to see or change a vehicle: owner, or a grant with role manager, driver or
viewer. It comes as seven operations: `view` (every role), `log` (driver and manager: add an Entry,
change one you entered), `edit` and `delete` (manager: the vehicle's settings and anybody's
Entries), `own` (the owner alone: access, and whether the vehicle exists), `costs` (owner and
manager, and driver and viewer while the owner shares them: every amount, sum and price), and
`take_now` (owner and manager, and a driver unless the owner blocked it on their grant: Take it now
without approval while the car is back by midnight). Decided
in one place, `VehicleAccess::may`. A grant ends when the owner revokes it, its grantee Leaves, its
group is deleted, or the owner's account is deleted.
_Avoid_: Share, permission, ACL

**Leave**:
A grantee giving back the grant in their own name. A group's grant is the owner's to change, so
reaching a vehicle through a group there is nothing to leave.
_Avoid_: Unshare, opt out

**Share**:
Nextcloud's concept, never ours. Reserved for file shares and `OCP\Share`.

**Owner**:
The Nextcloud user a vehicle belongs to. Holds every operation without a grant, so is never a
grantee. Only an admin changes who it is, by a **Transfer** (`occ nextfleet:transfer`).

**Driver**:
The grant role between viewer and manager: `view`, `log` and, unless the owner blocked it on the
grant, `take_now`. A driver adds Entries, changes the ones they entered, and books the vehicle.
Always an account, or a group of them.

**Approver**:
Whoever answers a Booking that waits for Approval: the owner or a manager (`edit`). One step, never
a chain.
_Avoid_: Supervisor, admin

### Pool

**Pool**:
The vehicles of one owner that other people book: a small firm in which one person runs up to about
ten vehicles for several drivers ([ADR 0012](docs/adr/0012-nextfleet-also-serves-a-small-fleet.md)).
A vehicle joins it with its first grant (`ever_granted`) and is then a pool car; a vehicle only its
owner uses shows no Pool setting.
_Avoid_: Car sharing

**Booking**:
One person's plan to use a vehicle from one instant to another, `booked`, `out`, `returned` or
`cancelled`. A plan, not an Entry: it writes no Reading and is on no timeline or report. Only a
`booked` or `out` one holds the vehicle.
_Avoid_: Reservation, appointment, event

**Booker**:
The person a Booking is for (`user_id`): who takes the car and logs the Trip. Usually its Maker.
A Booking stands on its Booker's `log`: a write that takes it cancels their `booked` ones, never an
`out` one (`BookingService::lapse()`). One left without it is only cancelled or declined.

**Maker**:
Who wrote a Booking (`created_by`). An Approver may make one for a driver: it is the driver's, it
needs no Approval, and nothing waits on the driver's Seen.

**Seen**:
The Booker's word that they know of a Booking made for them (`seen_at`). Nothing waits on it; until
it comes or the car is taken, the Approvers read "Not seen yet".
_Avoid_: Accepted (nothing is refused)

**Approval**:
An Approver's answer to a driver's Booking, on a vehicle whose Approval Rule asks for one:
`requested`, then `approved`, `asked` (a question back) or `declined` (which cancels it). Beside
the Booking's state, not one of them: a Booking waiting for it is `booked` and holds the vehicle,
but is not taken. Given to a span: a new start or end asks again. Still waiting at its end, `declined`.
_Avoid_: Confirmation, release

**Approval Rule**:
A vehicle's choice whether its bookings need Approval: `default` (as the owner's default for all
their vehicles says), `always` or `never`. A new vehicle follows the default, which starts off.
_Avoid_: Approval flag

**Take It Now**:
A Booking that starts at once and is taken in the same step. It needs no Approval while the car is
back by midnight, unless the owner blocked the driver's `take_now`.
_Avoid_: Instant booking, walk-up

**Booking Notice**:
A notification of an event on a Booking — booked ahead, taken now, returned, cancelled, moved — to
the people on the vehicle's notice list. Each row of the list hears its own events, and a person on
two rows hears their union once. An empty list means the owner, with the vehicle's own events. The
list grants no Vehicle Access and is not a Reminder's Recipient list.
_Avoid_: Subscription, alert

**Handover**:
The two moments a Booking changes hands, Check-out and Check-in, each with the counter, the tank or
battery level, a note and who gave it. Columns of the Booking, not rows of their own.

**Check-out**:
Taking the car: the booker's Booking goes from `booked` to `out`, never while another Booking of
the vehicle is `out`, nor early into another Booking's time. An early Check-out holds the car from
that moment, and an overdue one until the Check-in.
_Avoid_: Pick-up, start

**Check-in**:
Giving it back: `out` to `returned`. It offers the Trip, prefilled from the Handover; the Trip, not
the Check-in, is the record. The driver logs it, choosing the category; a Booking becomes at most
one Trip.
_Avoid_: Drop-off, return (as the type name)

### Jurisdiction

**Jurisdiction**:
The law that applies to one vehicle: currency, logbook requirements, inspection cadence, rates.
It states no unit ([ADR 0014](docs/adr/0014-a-measured-value-keeps-its-unit.md)). One directory under `lib/Jurisdiction/`. Per vehicle, not per instance. The screen
says "Country" (de "Land"): that is the word a user picks it by.
_Avoid_ in code and docs: Country, locale, region, profile

**Generic Jurisdiction**:
The fallback: no currency, no logbook ruleset, no inspection scheme, no rates, and a
plain logbook. A vehicle under it states its own currency. A report that needs a rate is unavailable under it, never
zero.

**Logbook Mode**:
The per-vehicle switch that makes a vehicle's trips append-only and auditable, under its
jurisdiction's ruleset.
_Avoid_: Fahrtenbuch mode (in code), strict mode, compliance mode

### Units

**Unit**:
What the stored numbers of one Vehicle count. A Vehicle names four: the Counter Unit, the Volume
Unit, the Gas Unit and the Consumption Unit. A value is stored in the unit it was measured in and is
never converted, except by a Unit Change ([ADR 0014](docs/adr/0014-a-measured-value-keeps-its-unit.md)).
_Avoid_: Display unit, unit system, metric, imperial

**Counter Unit**:
What the main counter counts: kilometres, miles or engine hours (`odo_unit`). Readings, Trip
distances, a Reminder's points and every other stored counter value are in it.

**Volume Unit**:
What a liquid is filled in: litres, US gallons or imperial gallons. A fill-up's amount, its unit
price and the tank capacity are in it.

**Gas Unit**:
What CNG is filled in: kilograms, cubic metres or gasoline gallon equivalents.

**Consumption Unit**:
How a liquid's consumption is shown. It holds no stored value, so it changes at any time.

**Unit Defaults**:
The units, the currency and the Jurisdiction a new Vehicle takes, from the region of its Owner's
Nextcloud locale. Shown in Personal settings, where the Owner changes the units and the
Jurisdiction; the currency follows the Jurisdiction, else the region. The units are also the
reader's units on Statistics and Partners.

**Figure Units**:
The reader's choice on Statistics and Partners: "My units" converts every Worked-out Figure to the
reader's Unit Defaults; "Each vehicle's units" shows one section per unit. Engine hours stand apart
under both.

**Unit Change**:
The Owner's change of a unit that already holds values. A Relabel changes the unit and no value. A
Conversion changes each value once and audits it. Under Logbook Mode only the Relabel exists.
_Avoid_: Migration (that is the schema's)

**Worked-out Figure**:
A number computed from stored values and never stored: consumption, cost per distance, CO₂, a
total over several Vehicles. Only a Worked-out Figure is converted between units.

### Money and time

**Occurred At**:
When the thing happened, in the user's hands and editable. Stored as a UTC instant plus the
originating UTC offset, because a logbook is judged on local calendar dates.

**Created At**:
When the server received the record. Set from `ITimeFactory`, never accepted from a client. The gap
between the two is what timeliness means.

**Partner**:
The business contact a Trip visited. A record in its Owner's list, shared by all their Vehicles. The
Trip keeps the text as entered, which the logbook prints, and a link to the record
([ADR 0013](docs/adr/0013-a-partner-is-a-record-the-trip-keeps-its-text.md)). A merge moves one
record's links to another; a delete erases the record. Neither changes a Trip's text.
_Avoid_: Client, customer, contact

**Cost Centre**:
Where a firm books a Trip or a Cost: an optional code and a name, in its Owner's list. Each Vehicle
has a default that new Entries take. A Trip counts its distance to it; Costs are never split over
Cost Centres by distance.
_Avoid_: Department, account, Kostenstelle (in code)

**Budget**:
The amount an Owner plans for one Vehicle in one calendar year, net or gross. Compared with the
year's energy, maintenance and expenses; the loss of value does not count.
_Avoid_: Limit, cap

**Mileage Claim**:
The business Trips one person entered on one vehicle in one year, each valued at its
jurisdiction's statutory rate on its own day. The rate names its distance unit; a Trip in another
converts alone, half up to a whole unit. Commutes are not on it, nor anyone else's
Trips.
_Avoid_: Mileage report, Reisekosten (in code)

**CO₂ Estimate**:
A year's Energy Entries times their emission factor, electricity at a grid factor. Always an
estimate, and unavailable, not zero, where the jurisdiction sets no factor.
_Avoid_: Emissions, carbon footprint

### Activity

**Activity Row**:
A row NextFleet publishes to Nextcloud's Activity app: who did what on which Vehicle, one copy per
reader. It holds ids, not names ([ADR 0015](docs/adr/0015-an-activity-row-holds-ids.md)).
_Avoid_: Event, log entry

## Code words

Words for mechanisms, not for the domain: the code uses them, and no user sees them. Each names the
class that owns it.

- **reach**: find a Vehicle by its uuid, or refuse a user who may not do the operation on it. The
  one gate every uuid-addressed route passes (`VehicleGate::reach()`).
- **hold**: lock a row until the transaction ends, by an `UPDATE` that changes nothing, so a second
  writer waits ([concurrency](docs/architecture.md#concurrency); `VehicleMapper::hold()`,
  `CostCentreMapper::hold()`, which `CostCentreLinks::hold()` calls for an entry's cost centre). In the frontend, `hold()` keeps the settings the server answered.
- **settle**: read one counter's chain back, decide every Flag again, and cache the newest Value on
  the Vehicle (`OdometerService::settle()`). `settleAndFind()` also returns the Reading just written.
- **trail**: write the audit row of a change (`TripService::trail()`, `VehicleService`,
  `UnitChange`).
- **stated**: what a new record says, each field as `[null, value]`, for its audit row
  (`TripService::stated()`). In `BookingSheet.vue`, `stated()` is the moment a date field holds.
- **wired**: rows in their wire form, as their route answers them (`ReminderService::wired()`,
  `BookingService`, `DocumentService`, `GrantService`, `SyncService`).
- **tell / told**: send a notice (`GrantNotices::tell()`, `BookingNotices::tell()`,
  `LookalikeNotices::tell()`, `OutageNotices::tell()`); told are those who hear it
  (`BudgetWarnings::told()`). An Outage's `told` holds the ids of the bookings it was sent for.
- **ring**: a Warning Point falls due: its Notification Receipt is claimed and the notice goes out
  (`NotificationService::sweep()`).
- **rearm**: let a notice ring again after an edit moved where it falls
  (`NotificationService::rearm()` for Warning Points, `BudgetWarnings::rearm()` for a Budget's
  shares).
- **Once**: a create a client may send again under its `client_uuid`: the row that uuid names is
  answered instead of a second one ([retried creates](docs/api.md#retried-creates); `Once`).
- **Pending**: work an event starts that nothing would start again, such as an erasure: marked
  until it is done, so `PendingJob` finishes a run cut short (`Pending`).
- **on top**: a Close is on top while the Reminder stands where that Close left it and no later
  Close came; taking it back gives the Reminder what the record kept
  ([reminder engine](docs/architecture.md#reminder-engine); `ReminderCloses::onTop()`, which asks
  `ReminderEngine::onTop()` whether a recurring Reminder still stands there).
- **the way back**: the undo the frontend offers after a delete, an import, a paper taken off, a
  unit change or an edit: one `offer` at a time, set by the store action that made the change
  (`deleteEntry()`, `runImport()`, `changeUnits()`, …) and taken by `undo()` (`src/store/index.js`).
