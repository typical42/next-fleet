# Interface and languages

How the screens work, and why.
The user's view of the same screens is the [user manual](user/README.md).
The mockups are in [`design/`](../design/).

## Interface

### Two moments, two interfaces

**Entering** happens at the pump, one-handed, on a phone, in half a minute, often with bad reception.
It wants a few large fields and no navigation.

**Reviewing** happens at a desk: what did this car cost, what is due, where did March go.
It wants density, tables and filters.

One screen for both is how logbooks die.
So entry is mobile-first, in a sheet you reach from anywhere.
Review is desktop-first, in the app shell.

### Look like Nextcloud, not like fleet software

"Intuitive" means the app looks like Files, Deck and Calendar, because the user already knows them.
Use the standard shell (`NcAppNavigation`, `NcAppContent`) and the standard components (`NcButton`, `NcListItem`, `NcEmptyContent`, `NcActions`, `NcDialog`).
No custom chrome, no second design language.

### One timeline, not a tab per table

A tab per table (Trips, Energy, Maintenance, Expenses) mirrors the [data model](architecture.md#data-model) and answers no question people ask.
They ask "what happened with this car?" and "what did March cost?".

So a vehicle has **one timeline** of everything, newest first, with filter chips: `All · Trips · Odometer · Energy · Maintenance · Expenses` ([the timeline](architecture.md#the-timeline)).
Flagged records are resolved on their own row: a counter that went backwards asks "Was the counter replaced, or is this a typo?" there, and does not interrupt the person who entered it.

```
┌─ NextFleet ──────────────────────────────────────────────────────────┐
│ Overview        │  M-AB 1234  [New entry][Status][Costs][Edit][QR]   │
│ Inbox       (3) │  VW Passat Variant                                 │
│                 │  Ready                                             │
│                 │  148 320 km · 6,4 l/100 km · 42,10 €/100 km        │
│ M-AB 1234       │  ┌────────────────────────────────────────────┐   │
│ VW Passat Vari… │  │ ● Coming up · HU/AU · due 24.09.2026 [Done]│   │
│ HH-CD 42        │  │ ● Planned · Oil change · ~02.11.2026 [Done]│   │
│ Blue van        │  └────────────────────────────────────────────┘   │
│                 │  Bookings [Book][Take it now]                      │
│ Statistics      │  Fr., 02.10., 14:00–18:00  Anna  Booked  [Change]  │
│ Reports         │                                                    │
│ Settings        │  Documents [Add document]                          │
│                 │  Fahrzeugschein.pdf                        Remove  │
│                 │                                                    │
│                 │  Timeline [All][Trips][Odo.][Energy][Maint.][Exp.] │
│                 │  03.09.  ⛽ Energy    48,2 l   82,10 €   6,1 l/100 │
│                 │  02.09.  🚗 Munich → Augsburg   82 km   business   │
│                 │  28.08.  🔧 Brake pads 📎 Werkstatt Huber 312,00 € │
└─────────────────┴────────────────────────────────────────────────────┘
```

**The navigation** names each vehicle in two lines: the plate in bold, then the display name, or else make, model and body type.
Without a plate, the display name moves up.

**The header** states the odometer and the period's figures: consumption per energy, cost, energy-only cost and TCO ([the maths](architecture.md#numbers-consumption-cost-emissions)).
The period is the last 12 months by default.
Each figure is compared with the period before as a signed difference, not a colour.
The client names the period, because a year starts at midnight where the person is.
The period and "I reclaim VAT" are preferences, so the next machine opens on the same figures.
A tile that the data can never fill says what it needs instead.

**The due banner** sits between the header and the timeline.
A reminder has not happened yet, so it is never a timeline row.
It lists the open reminders, most urgent first, each with its state in a word.
*Done* opens the entry sheet on a maintenance record for that reminder.
Where the country requires an inspection and none is set, the banner asks "When is the next HU/AU?": the month and year on the sticker.

**The timeline** pages 50 rows at a time, with the month as a sticky header.
Five years of a company car is thousands of rows.
At most four pages stay on screen, and *Show newer entries* brings older pages back from memory.
Under [Logbook mode](architecture.md#logbook-mode), each month header also states its unaccounted distance in the counter unit, for the whole month from the first page on.

**A row states the figure the driver gave**: a trip's distance or its end counter, never both and never one worked out from the other ([odometer rules](architecture.md#odometer-rules)).
Flags are words, not colours.
The one figure worked out is a full fill-up's consumption.

**The vehicle's settings live in the edit sheet**, not on the screen.
That keeps the screen free for what you touch weekly.
Documents are a section of their own above the timeline ([documents](architecture.md#documents)).

### Screens

Drawn in [design/components.md#frontend](design/components.md#frontend).

| Screen | Purpose | Primary action |
|---|---|---|
| **Overview** | All vehicles, sorted by urgency: laid-up ones last, then by the most urgent reminder. A traffic light with its word. Its [status](#the-vehicles-status). A shared vehicle says "Owned by". A car that is out says who has it. Disposed vehicles in a list below. | Open a vehicle |
| **Vehicle** | Header with the status, due banner, bookings, documents, status history, timeline | **New entry** |
| **Entry sheet** | Trip, Energy, Maintenance, Odometer or Expense ([below](#the-entry-sheet-in-detail)) | Save |
| **Vehicle sheet** | Create with a few fields; edit everything, in [four sections](#the-edit-sheets-sections) | Save |
| **Statistics** | Every vehicle or one, over a range ([below](#the-statistics-screen)); the vehicle's *Costs* opens it on that vehicle | Pick a range |
| **Inbox** | The receipts waiting in the inbox folder ([below](#the-inbox-screen)) | Attach |
| **Partners** | The owner's partner list ([ADR 0013](adr/0013-a-partner-is-a-record-the-trip-keeps-its-text.md)); one partner opens with its fields, its trips over a range with a CSV, *Merge…* and *Delete…*. In the navigation for whoever owns a vehicle or keeps a list (the access table below). | Save |
| **Reports** | The logbook and the mileage claim, as a page to print ([ADR 0005](adr/0005-no-pdf-library.md)) | Open |
| **Personal settings** | Country and the four units a new vehicle takes (counter in kilometres or miles, volume, gas, consumption), each from the region of the Nextcloud locale until chosen; "I reclaim VAT", grid factor, inbox folder, *Bookings need approval* under *Bookings* for an owner of a shared vehicle, and under *Cost centres and budgets* the owner's cost-centre list, behind the switch *Use cost centres and budgets* for an owner who shares no vehicle. A block on Nextcloud's settings page, with its own bundle. | Pick, it saves |

**Reports** offers each button only where the country prints it, because any other opens a 404.
Sold vehicles are offered too.
The year is last year's until the end of February, when people print for the tax return.

### The Statistics screen

Reviewing, at a desk: what did the fleet cost this year, and who drove it where.
It reads every vehicle the person sees, or one, picked in *Vehicle*.

**Ranges:** *Calendar year* (the default, with arrows), *Last 12 calendar months* (this month and the eleven before it), *All time* and *Between two days*.
Up to 24 months are cut into months, a longer range into years.
*All time* is always years side by side: that is the year-over-year comparison.

**Units:** *My units* (the default) or *Each vehicle's units*, kept per person as `figure_units`.
A fleet is read in the units its reader thinks in; a vehicle's own are for checking one against its papers.
The Partners page follows the same choice and shows no picker of its own.
A consumption table writes each line's amounts in the unit the line names, not the vehicle's.

**Sections**, each a chart and a table, one per currency, and one per unit under *Each vehicle's units*; nothing is summed across currencies, and hours always stand apart:

- *Costs in {currency}*: energy, maintenance and expenses stacked, and each category's share of the range.
  For one vehicle and a calendar year with a budget, a meter under the chart holds the spent sum against the budget, yellow from 80 %, red from 100 %, where the warnings go out, and says whether it counts net or gross.
  It counts as the budget warning does, so it can differ from the bars.
- *Cost per 100 km*, *per 100 mi* or *per hour*: a line, the vehicle's own or the fleet's; under the fleet's, a table compares the vehicles by cost, distance and rate.
  A note says when a cost in a period without a distance is left out of the rate.
- *Distance by trip category (km)*, *(mi)* (*Hours by …* on an hour meter): business, private and commute stacked.
  The unit is in the heading, so two sections under *Each vehicle's units* are two regions with two names.
- *Distance by driver (km)*, *(mi)* (or *Hours by driver*): trips, distance and business share over the range.
  The owner and managers of a vehicle see every driver, anyone else only themselves, and the screen says so ([legal](legal.md)).
- *By cost centre*: a table only, trips and distance per unit, then costs per currency, *No cost centre* last.
  It shows once an entry in the range names a cost centre; a row of *No cost centre* alone says nothing.
  Its costs are the cost series' rows, so their notes (net, incomplete, counted gross) stand under it too.
- *Consumption*: per fill-up interval for one vehicle, each vehicle's average for all.
- *CO₂ (estimate)*, for one vehicle.

Costs come only from vehicles whose costs the reader may see; a note says when some are left out.
*Export* shows for one vehicle and a calendar year, the CSV export's unit.

The charts are hand-made SVG in the theme's colours, three bands at most: six are unreadable at 320 px.
The table carries every figure, so the drawing is hidden from screen readers.
Depreciation stays out of the series: it is an estimate over the whole holding, not a month's spending.

### The entry sheet, in detail

The app lives or dies by this screen.
One `+` opens one sheet.
A chooser at the top picks one of five kinds, each with **one required field**.
It opens on the trip, because a logbook is for trips.

- **Trip**: end counter *or* distance, whichever the driver knows.
  **Neither counter is prefilled.**
  The start counter is a claim about what the dashboard read, and filling it in would answer the question gap detection asks.
  The sheet *offers* where the last trip ended, and *Use it* makes it the driver's word.
  A trip stored by distance hides its start counter, and an edit keeps it; switching a trip to a distance drops the start the driver saw.
  The category is the one this person last used here, else none: calling a trip business is the claim, and the app does not make it.
  Places and purposes complete from this vehicle's history, which keeps six spellings of one client out of the reports.
  Partners complete from the owner's whole list, since a firm visits the same partner in each car: the ones this vehicle named first, latest first, then the rest by name.
  A name the list does not have links the record another live trip with this text links (a merged or renamed spelling), else becomes a new record ([ADR 0013](adr/0013-a-partner-is-a-record-the-trip-keeps-its-text.md)).
- **Energy**: amount and total price, then the counter, in the order you read them at the pump.
  Only the vehicle's `energy_types` are offered.
  "Full tank" is on by default, because it usually is.
  VAT is the country's rate on that day.
  A unit price nobody typed is not sent beside a total, and the server derives it from the total: a station's last price is a guess.
  An edit sends the price only when the editor typed it, or after a refusal when the fill-up read back holds another, so the server keeps the stored one ([api](api.md#writes-and-tokens)): a pump price beside a discounted total stays.
  Only a price the total gave is derived again, when the amount or the total changes; one typed, or stored without a total, stays.
- **Maintenance**: the title is required.
  *Closes reminder* offers the open reminders as chips and picks the most urgent one that matches the type.
  That keeps recurrence right without anyone thinking about it ([rule 4](architecture.md#reminder-engine)).
- **Odometer**: one number.
  The escape hatch for everything else.
- **Expense**: the amount.
  A category the country charges no VAT on sets the rate to 0.

Each kind but the odometer ends with *Cost centre* where the vehicle's owner uses cost centres (`uses_cost_centres`).
It offers the owner's list without the archived ones, and starts on the vehicle's default; an edit keeps the entry's own, archived or not.
It shows to every driver, costs hidden or not: it names a part of the business, not money.
A new entry sends one only when somebody picked or cleared it, so the server applies the default it holds when the entry arrives.

Rules for all five:

- Everything that can be prefilled **is**, and every prefilled value is visibly editable.
- Decimal fields take `7,2`, `7.2` and a receipt's `1.234,56` ([languages](#languages)).
- **A money field takes the decimals of the vehicle's currency** (`moneyDigits()` in `src/utils/numbers.js`, from `Intl`).
  None for JPY, so `5000,5` is refused in words that name the currency, and `5,000` groups as Intl writes it.
  A field that still shows its stored amount saves it unchanged, even a fraction of a yen from an import.
  Three for KWD, so `1.234` is a dinar and not a thousand: the column keeps cents, so the third decimal rounds half up, and the field shows *Saved as …* under it before the save.
  The edit sheet's money fields and the budgets do the same, by the currency in the sheet.
  Amounts on screen show the same decimals.
- **A field the sheet hides is not the editor's to change.**
  Engine hours switched off hide the hours and the counter chooser; an edit leaves them out and the server keeps them ([rule 4](architecture.md#odometer-rules)), also when hours are switched on again before it saves.
  Shown, an emptied hours field goes out as none.
  An hour Reading opened then is labelled *Engine hours*, as no chooser says which counter it is on.
  A fill-up's charging place and DC switch show only for a charge, and only a public one asks about DC: an edit sends them only where they show, and the server keeps them unless the edit changed the energy or the place ([api](api.md#writes-and-tokens)).
  The undo of an edit names them, and the price, as the sheet opened on them.
- **A moment shows in its own offset.**
  An entry's or a booking's date and time read the wall clock it was stored at, as its timeline row does, in whatever zone the browser is ([time](architecture.md#time)).
  An edit sends that offset back; a new entry or booking takes the browser's offset and zone.
  A moved time takes the offset its own zone has then, so a move across summer time stays on the clock it was stated on; one that names no zone keeps the old rule ([time](architecture.md#time)).
  A returned booking's trip opens on the handovers' moments, with their offsets and zones, as an edit does.
  A wall clock the browser's zone skips shows an hour later, and goes back as stored while nobody touches it; picked, it is read an hour later, whatever zone the moment names.
- **The sheet never blocks on validation.**
  An odd counter is saved and flagged.
  A driver at a pump will not debug a form.
  Only a trip that cannot have been driven is refused.
- **A failed save is never lost.**
  The sheet stays open with every value and offers a retry.
  Nothing goes to `localStorage`: a queue would put destinations and purposes on a phone that may be shared or lost.
  The retry sends the same row again, not a second one ([retried creates](api.md#retried-creates)).
  The server answers it with what the lost try wrote, so a value corrected in between goes out as an edit of that row (`src/utils/retried.js`).
  If that edit, or any later try, is refused, by a clash or a 412 as much as by a refusal, the sheet says the entry is saved already, without the last changes.
  It claims nothing when the edit's own answer is lost: that edit may have gone through.
  After a lost answer the entry type stays until a save succeeds, and the chooser says why: the lost try may have written that kind's row.
  The reminder, booking, take-now, status and vehicle sheets retry the same way, and say the same.
  A reminder saved already shows in the due banner at once, though its sheet stays open.
  The vehicle sheet says it of the vehicle and of its first Reading.
  So does the HU/AU question. An edit replaces every field, so its edit sends the rest of the reminder as the retry answered it.
  An edit changes neither a reminder's template nor whom a booking is for, so after a lost answer each stays, and the sheet says why.
  So does the status that a new outage was started with.
  The new vehicle's engine stays too: only a create derives the energies from it.
  Taking the car now keeps the start the lost try booked; only a changed end goes out as an edit.
  The budget and cost-centre forms send each new row under one uuid until it is answered; a budget for another year is another row, and the list is read again if a lost one may stand.
  A refused edit after a cost centre's or a budget's retry lists the row and says it was saved without the last changes.
  That edit sends the record's `archived` as the retry answered it: the form has no such field.
  A retry answered with a row deleted since, or whose edit after it finds the row gone, is no save: the form says it is gone, keeps what was typed, and its next save writes a new row under a new uuid.
  A booking is never deleted, only cancelled: a retry answers it cancelled, and the booker has the notice that says so.
  Deleting the row a lost try wrote frees its uuid, so adding again writes a new row; so does taking off a paper a lost attach wrote.
  A paper attached again after a lost answer goes under the same uuid when file, kind and entry are the same, from whichever screen; nothing edits a paper, so one that says another thing is a paper of its own, and the list answered shows both.
- **A failure is said in the app's words.**
  The server's messages are English, for a log.
  Each error class `api.js` throws has words in `src/utils/failures.js`: an ended session asks for a reload, a role that does not cover the write says so, a lost answer or the rate limit asks for a retry.
  A screen that knows more says it first: an edit or delete refused with a 404 says the entry, or the reminder, was deleted somewhere else.
  A delete sent again after a lost answer is no such refusal: the server answers the row it deleted ([retried deletes](api.md#retried-deletes)), so the sheet closes and the toast offers the undo.
  A refusal only its message names, a field the screen should have caught, shows that message inside a translated sentence.
  `src/failures.spec.js` fails on a screen that shows a message bare.
- **A refused write offers _Save anyway_.**
  When the row moved on ([concurrency](architecture.md#concurrency)), the sheet says so.
  *Save anyway* reads the row back and writes what is on screen under the new token.
  An edit whose answer was lost may have landed and moved the token, so its retry is refused as if somebody else wrote (`retriedEdit()`, `src/utils/retried.js`).
  After that 412 the sheet reads the row back: if it holds what the retry sends, the edit landed, and the sheet closes as saved; if it holds what any lost try of that row sent, the retry is a correction and goes out under the token read.
  Only a row that holds neither gets the words and *Save anyway*, and the lost tries are forgotten.
  Text is compared as the server stores it, trimmed; a field the server stores in another shape makes no match, so the sheet offers *Save anyway* as before.
  The same holds for the vehicle and its HU/AU interval, a reminder's snooze and skip, a booking change, and a partner; a cost centre's or a budget's row in its list takes the change without a word.
  A snooze is read back by its day, a skip by the next occurrence, or, for a reminder that does not recur, by its dismissal, which refuses the retry as over before the token.
  A cost centre's rename and archive send the rest of the record as the row they are written over holds it, so neither takes back the other.
  A new row's retry has nothing to read back: it answers the row afresh. So the offer and its words last until the next try, which says what refused it, if anything did.
  That retry edits the row though what is on screen equals a lost try: the refusal showed the row holds another write. So it does until an edit goes through, and so after a 412 for a unit change, whose conversion may have rounded the row's numbers.
  A field the sheet hides but still sends goes out as read back, not as the sheet opened on it: it was nobody's choice there, so it does not undo a change made elsewhere.
  These are a trip's start counter beside a distance, the vehicle's gas unit without CNG, its consumption beside an hour counter, and its fleet settings before it was shared.
  A value typed or picked before its field hid is a choice, and stays.
  A field that appears after the read shows the value read.
- **A write in units the vehicle no longer has offers no _Save anyway_.**
  Each sheet with a counter, volume or gas value sends the units it opened on ([api](api.md#units-the-sheet-showed)), and its labels name those, whatever the store reads meanwhile.
  On 412 `units_changed` it keeps every value typed and asks for the numbers to be checked.
  It reads again the vehicle, the row it edits, whose token a conversion moved, and what it prefilled.
  A number it filled in that nobody changed (the edited row's, the counter as it stood, a handover's, a reminder template's) takes the value read again.
  The labels follow the new units; the next *Save* is the person's own click.
  A read that fails leaves the old units on screen, so the next *Save* is refused again and reads again.
  An edit saved after it offers no *Undo*: what the sheet opened on is in the old units.
  The person looking at it knows whether the other change matters.
- **Undo, not "are you sure?".**
  Saving returns to where you were with a toast.
  An edit's toast offers *Undo*.
  `deleted_at` makes undo the cheaper pattern.
- **Tapping a row opens it** in the same sheet, for whoever may change it.
  Under Logbook mode a trip offers *Void trip* instead of *Delete*.
- **The undo outlives what it undoes.**
  The toast hangs in the app shell and carries no timer: a way back that disappears on a timer is a time limit on the only way back.
  A new entry leaves a standing undo alone.
  A new maintenance record drops the undo of a deleted or edited record that closed the same reminder, before or after the edit: that change is no longer the reminder's latest.
  So does a create or an edit that closes, or closed, that reminder and whose answer is lost (offline, a server fault, a page that is not the server's): it may have landed.
  An undo still on its way leaves a toast that came meanwhile as it is: it neither takes it away when it lands nor shows its refusal on it.
- **A new maintenance record offers _Back to Ready_**, in the same toast, while the vehicle is out of use and the person may edit it.
  The status never changes without the click: the record may be of other work.
  The toast names the vehicle, and it waits for an answer where a bare "Saved." leaves on its own.
  It stands beside an undo and does not replace it; the next change that has an undo replaces both.
  An import or an edit offers nothing.
  When somebody else changed the status first, the toast says so and the vehicle is read again; the button stays only while the same outage is still open.
  After a lost answer, a vehicle that reads as ready counts as done.
- **A refused undo takes _Undo_ away**, since the row moved on and the same click would be refused again.
  *Dismiss* stays, and *Back to Ready* where it is offered.
  One rule sorts every failure (`failureKind()`, `src/utils/failures.js`), the same as the sheets use for a lost answer.
  The rate limit took nothing, so *Undo* stays.
  It also stays on a plain 412 for the undo of a unit change or of an import: the store read the vehicle again, or the undo names no token.
  An undo whose answer was lost (offline, a server fault, a page that is not the server's) may have landed, and then the same click would be refused by the token it spent.
  So the store reads the row first: a deleted Entry, reminder, outage or vehicle that is back counts as undone, and the toast closes.
  An edited Entry whose token moved and that holds what the undo writes back was undone.
  One that holds something else was changed by somebody else, before the undo or after it: the toast says both, with only *Dismiss*, and the timeline shows the Entry as it is.
  Otherwise *Undo* stays, and the next click reads again before it sends.
  The undo of an import, a paper or a unit change answers its own retry as it did, so its *Undo* simply stays; a unit change's vehicle is read again first, for its token.
  The undo of a unit change names the change the toast offered, so its retry never takes back one made meanwhile.

### The QR shortcut

A printed code in the glove box opens the entry sheet for that vehicle.
It removes the one step that has nothing to do with the data: picking the car.

*QR sticker* shows it, black on white, about 5 cm wide in print.
The code is `…/apps/nextfleet/?vehicle=<uuid>&entry=new`.
The app drops `entry` after it opens the sheet, so a reload does not open a second one.
`uqr` (MIT) draws it in the browser.
The code is no credential ([security](security.md#things-that-are-visible-in-the-real-world)).

### The edit sheet's sections

*Edit vehicle* has four sections, each under a heading, in this order:

1. *Vehicle*: identity, registration, counter unit and engine hours, volume unit, gas unit (only with CNG), consumption unit (not on a counter of hours), energy, VIN, first registration, the HU/AU with its reminder recipients, tank, battery, country, Logbook mode, lifecycle, colour, notes.
2. *Costs*: purchase price, residual value, currency, *Default cost centre* where the owner uses cost centres, the budgets, and *Drivers and viewers see costs*.
   The budgets show where the owner uses cost centres and budgets and the reader sees the costs: a row per year with its amount, net or gross.
   The owner adds a year, changes an amount and deletes one; each saves at once, like the access list, and a manager only reads.
3. *Access*: the grant list ([below](#the-access-section)).
4. *Bookings*: *Bookings need approval*, and the booking notices with their events.
   Approval is a dropdown, not a switch: *As for all my vehicles (now: on)* or *(now: off)*, *Always*, *Never*.
   "Now" is the owner's default as the sheet reads it on opening, so a change in the settings tab shows the next time the sheet opens.
   Until that read answers, the vehicle says it while it follows the owner, else the app's preferences say it.
   Beneath it, a link to the settings, where *Bookings need approval* under the heading *Bookings* sets the owner's default.
   That heading shows only to an owner of a shared vehicle, as this section does.
   The link opens a new tab, so the sheet keeps its unsaved edits.
   The booking notices show one row per person or group, each with its own five events, saved at once.
   While the list is empty, one row *You (owner)* shows the vehicle's events, saved with the sheet.
   The first one picked takes that row's events as they stand, saved or not; a later one, the vehicle's as saved.
   The picker offers the owner first until they are on the list: Nextcloud's search never finds the one searching.

*Import from a file…* and *Delete vehicle* follow, as the last rows.
Headings only, no tabs and nothing that folds: the sheet is read top to bottom, and a folded section hides the setting somebody looks for.
The create sheet has no sections; its few fields need none.

*Access* and *Bookings* are the owner's alone.
*Drivers and viewers see costs* and the whole *Bookings* section show only once anybody else has or had access (`ever_granted`, as for the [Bookings section](#the-bookings-section)): a vehicle only its owner uses shows no fleet setting ([ADR 0012](adr/0012-nextfleet-also-serves-a-small-fleet.md)).
Hidden, a setting keeps its value and saves as it was last read ([_Save anyway_](#the-entry-sheet-in-detail)).
*Access* always shows to the owner, because it is how a vehicle becomes shared.
Each switch carries a line that says what it does, in plain words.

The switches and the events of *You (owner)* save with the vehicle; the notice list and its rows' events, like the grants, save on each pick and tick.

### The Access section

The third section of the edit sheet, for the owner alone.
It lists each grant with a role picker and *Remove*.
A search finds accounts and groups through core's autocomplete, which applies the instance's rules on who may find whom.
The role picker offers driver first: a car is lent to be driven.
While the sheet's approval choice applies, a driver row also has the switch *{name} may take it now without approval*.
Managers approve their own bookings and viewers book nothing, so their rows have none; a hidden value stays.
Each change saves at once.
*Give access* after a lost answer sends the same grant again ([retried creates](api.md#retried-creates)); a role changed in between follows as a change of role.
A new grant taken back in between is reported gone, and the next click gives a new one; somebody who held a grant before the lost try is simply granted again.
Picking somebody else starts a new grant.
*Remove* asks once, because only the owner can grant again.
It is never called "Share" ([CONTEXT.md](../CONTEXT.md)).

A grantee sees *Who can see this vehicle* on the vehicle screen, read-only, without uids.
A trip's purpose reaches all of them, so a driver should know who they are.

### The Bookings section

Between the due banner and the documents, because who has the car when is what a shared car is checked for.
It shows only once anybody else has or had access (`ever_granted`): alone with a car, there is nobody to book against.

- *Book* asks start, end and purpose.
  A clash keeps the sheet open and names the booking in the way: "Booked by Anna, Fri 02/10, 14:00–18:00", or "With Anna until …" when it is out.
  For an approver, a new booking also asks *For*: "Me" first, then everybody else who may book the car, by name ([booking for a driver](architecture.md#booking-for-a-driver)).
  It shows only when somebody else may book; if the list cannot be read, the sheet says so and books for the approver.
- **A vehicle out of use warns and never blocks.**
  The warning names the Status with its day, and the note.
  *Book* and *Change* show it when the Status [affects](architecture.md#data-model) the booking, and it follows the start as that changes.
  *Take the car* and *Take it now* always show it; *Return the car* never does.
  Opening one of these sheets reads the vehicle again, because the page may be older than the Status.
- A booking made for a driver reads "Booked for you by Anna" to the driver.
  An approver reads "Not seen yet by Ben" on it until the driver presses *Seen* in their notification, and only while the car is still to be taken.
- *Cancel booking* asks once, because a cancel has no undo.
  A cancel or an answer whose reply is lost reads the list again. If the booking changed since it was read and now stands cancelled, or with this approver's answer and comment, the row says so and no failure shows.
- On a vehicle whose bookings need approval, a waiting booking reads "Waiting for approval" to its booker and "Requested" to everyone else, and a clash with it "Requested by Anna, …".
  An asked-back booking reads "Asked back", a declined one "Declined".
  *Answer* opens a comment and *Approve*, *Ask back* and *Decline* in the row, as *Cancel booking* opens its question.
  Where the booker may no longer book the car, *Answer* opens *Decline* alone, and the row offers no *Change* or *Take the car*.
  The answer's comment shows on the row, to the booker and the approvers only.
  A waiting booking offers no *Take the car*.
  *Take it now* kept past midnight is a request: before the save the sheet says so and its button reads *Request*; after it, the sheet stays open with the alert "The booking waits for approval." and focus on *Close*.
  So is every take-now of a driver whose switch is off, which the vehicle's `may` tells the sheet.
- *Take the car* and *Return the car* ask the counter, the tank or battery level, and a note.
  On return the counter starts empty, because a prefilled one would be saved unread.
  On someone else's booking *Take the car* reads "Hand over to Anna", in the button and its sheet: the owner or a manager is not the one who drives.
  A handover carries the booking's token ([writes and tokens](api.md#writes-and-tokens)).
  After a lost answer, the retry's 412, or its refusal by the state the lost try left, reads the booking back.
  If it stands taken or given back under the reader's name (`out_by`, `in_by`), the lost try landed: that is the answer, and a return asks for the trip.
  Who wrote it decides, not the values, so a unit change between the tries changes nothing.
  Nothing edits a handover, so it keeps the lost try's counter, and one corrected since is corrected in the trip. Otherwise the refusal's words stand.
  A 412 with no lost try reads the booking again and says it changed; the next try goes under the token read.
  A unit change converts the counter of a car out and moves its booking's token, so a return refused for the units reads the booking again with the vehicle.
- *Take it now* books from now and checks out in one step.
  Before it books, it checks that the counter is a whole number, the level a percentage and the note within its length, so these refusals book nothing.
  A counter the check-out refuses on the server's side still leaves the booking.
- Returning opens the entry sheet on a trip filled in from the handover.
  The category stays empty: only the driver knows whether the drive was business.

**Who has the car** shows twice, so nobody has to open the section: on the overview row and under the name in the header.
Overdue shows in the warning colour.

### The vehicle's status

Whether the car can be used now shows on the overview row and under the name, beside who has it: a car can be both out and defective.
Amber is the workshop, red is *Defective* or a workshop day that has passed, and the words say the same.
*Ready* has no colour.
The overview's order does not follow it.

- **A sheet of its own**, *Change status*, not a field of *Edit vehicle*.
  It asks only what the chosen status has; everything but the time is optional.
  *Defective* without a note gets a hint, never a refusal.
  Each choice keeps its own draft, so trying another loses nothing.
- **The sheet says who reads it.**
  Everyone who sees the vehicle sees the note.
- **A time nobody touched is the server's now**, since the reader's clock may run ahead and a moment in the future is refused.
- ***Workshop* completes** from this vehicle's maintenance records and past stays, and takes any text.
- **The status history is a list of its own** under the documents, because the timeline holds Entries.
  It opens folded when the vehicle is ready or the list holds more than five, and is absent when there is none.
  *Change* on the present status opens *Change status*, on a past one a sheet with its start and end.
  *Delete* asks nothing and offers *Undo*.
- **An overlap is refused by naming the other stay**, as a booking's clash is.

### The Inbox screen

The person picks an inbox folder in the settings and points the phone's auto-upload at it ([the inbox](architecture.md#the-inbox)).
The navigation then shows *Inbox* with a count.

The screen is a grid of thumbnails, newest first.
A tap opens a small sheet: vehicle, what it is, *Belongs to*, *Attach*.
The common case is two taps.
*New fill-up*, *New maintenance* or *New expense* opens the entry sheet and attaches the file to the new entry.
Nothing here moves, renames or deletes a file.

### Importing

From the vehicle sheet, *Import from a file…* ([import](architecture.md#import)).
The import sheet takes the vehicle sheet's place, so one dialog is open at a time.

1. **The file**, from Nextcloud's picker.
   Nothing is uploaded.
2. **The format**: one choice names the file and its record type, such as "CSV (Spritmonitor format) — costs".
   The units the file does not say follow, preset to the vehicle's; a counter of hours asks none.
3. **The preview**: counts in words ("New: 12. Already there: 3. Not readable: 1."), then only the questions the file leaves open.
   Every answer previews again.
4. **The import**: the result is the undo toast.
   *Undo* takes back the whole import or nothing.
   A file changed since the preview, or 412 `units_changed`, previews again with a line that says which; the latter reads the vehicle first.
   A plain 412 or a 423 says in words that the same click is the retry; so does a plain 412 on *Undo*.

### Changing units

A vehicle created before 1.1.0 took kilometres and litres, whatever its owner measured in ([the unit change](architecture.md#the-unit-change)).
Where its units differ from the owner's defaults, its page shows the owner one hint, "Are these the units you measure in?", with *Change units* and *Keep*.
*Keep* answers it for good, on every machine.
The edit sheet offers *Change units…* to the owner at any time; it takes that sheet's place, as the import does.
The edit sheet shows a unit the vehicle's `units_frozen` names read-only, with a line that points to *Change units…*.
A vehicle type picked there never changes a frozen counter unit; the sheet says the counter stays.
Nor does it make hours the main counter beside an hour counter that holds a value ([rule 4](architecture.md#odometer-rules)).
The sheet knows that value from `second_value`, the newest live hour Reading, so a vehicle with no main value and only deleted hour Readings still takes hours as a tractor, and those Readings stay on a chain the vehicle no longer shows.
Kept: only a vehicle that never had a main value gets there, and closing it would need the server to count deleted hour Readings.

1. **The question**, once for each unit that changes.
   From the hint, each unit is preset to the owner's default; from the edit sheet, to the vehicle's own, so changing one unit asks nothing about the others.
   "The numbers are already miles" relabels; "The numbers are kilometres: convert them" converts.
   A unit inside a sentence is lower case in English (`unitInSentence()`); the dropdowns keep their capitals.
   Under Logbook Mode, and for a unit with no factor, the conversion is offered greyed, with a line that says why only the relabel is left.
2. **The preview**: the last Reading, fill-up and tank before and after, how many values change, and each trip whose converted distance no longer fits its Readings.
3. **The change**: the result is the undo toast, until an entry with a value in a unit ([architecture](architecture.md#the-unit-change)).
   A refused undo says what ended it.
   On 412 the store reads the vehicle again, so the next try carries its token.
   The sheet offers neither the preview nor the change again, since its rows were read off the old copy, and asks to be opened again.
   A change whose answer was lost may have landed: the store reads the vehicle at once, and if that read fails, on the retry's 412 or from any read in between.
   A read that shows the change ([architecture](architecture.md#the-unit-change)) closes the sheet with the undo toast, as an answer would; the 412 is then no other writer's.

### Screens follow the role

A grantee sees the whole vehicle and only the buttons their role allows.
The screen hides by `may`, and the cost-centre fields also by `uses_cost_centres`; the server still refuses on its own.
Drawn in [design/context.md#by-role](design/context.md#by-role).

| Offered | Takes |
|---|---|
| *New entry*, `n`, the QR sticker, *Done* on a reminder, *Close gap*, *Add document* | `log` |
| *Book*, *Take it now* | `book`: `log` on a car in service |
| *Change*, *Cancel booking*, *Take the car*, *Return the car*, *Log the trip*, *Answer* | the booking's own `may` |
| *Edit vehicle*, the reminder sheet, the recipients, the HU/AU question, *For* and "Not seen yet" on a booking | `edit` |
| *Change status*, *Import from a file…* | `edit`, on a vehicle not disposed of |
| *Change* and *Delete* in the status history, *Back to Ready* | `edit` |
| A timeline row that opens | the row's `edit` |
| *Delete* or *Void trip* | the row's `delete` |
| *Delete vehicle*, the Access section, *Drivers and viewers see costs*, *Bookings need approval*, the booking notices, adding and changing a budget | `own` |
| *Partners* in the navigation | `own` on any vehicle in the list; without it, an own partner list read non-empty at start, or `own` held earlier in the session. The list outlives the last vehicle, trashed or transferred away, and an erasure request is answered on it |
| *Costs*, the header's cost tiles, *Open mileage claim*, the budgets | `costs` |
| *Cost centre* on an entry, *Default cost centre* with `edit` | the vehicle's `uses_cost_centres` |
| *Take the car* rather than *Request* on *Take it now*, back by midnight, where approval applies | `take_now` |

A row the reader may not change still says everything, and opens nothing.
Without `costs`, a row somebody else entered comes without its amount, and their expenses not at all ([API](api.md#costs)).

### Who entered it

Once anybody else was given access to a vehicle, every row ends with "Entered by", and the logbook gains an *Eingetragen von* column.
Both read `created_by`; there is no driver field.
A revoked grant counts, because that driver's trips stay.
A vehicle nobody else was given looks as before.

### Leaving a vehicle

A grantee with a grant of their own sees *Leave vehicle* under the name.
It asks once, because only the owner grants again.
Once no group still reaches the vehicle, the toast's undo for it goes too.
Access through a group cannot be left: the screen names the group instead.
A leave refused because the grant is gone, as when its answer was lost, reads the vehicle again, and the vehicle leaves the fleet if that read is refused too.

### Details that decide whether it feels easy

- **Ask for five fields, not twelve.**
  Creating a vehicle asks plate, display name, make, model, engine and counter.
  Its units are offered beside the counter, already set to the owner's defaults: few change them.
  The gas unit shows for a CNG engine only.
  The rest arrives through a dismissible "complete this vehicle" hint.
  A twelve-field wall on first run loses people before their first record.
  The energies are not asked either: the server takes them from the engine.
- **The country is not asked.**
  It comes from the personal setting, else from the region of the owner's locale, and changes in the edit sheet.
  A freelancer's vehicles are all in one country.
- **Only what undo cannot reach asks.**
  Switching Logbook mode off asks: switching back on is a second flip, not a way back.
  Switching on asks nothing.
  Refused on the overview by a 412, the switch reads the vehicle again, so the next click carries its token.
  A partner's merge and delete ask, because a delete is an erasure and a merge cannot be split again.
  A cost centre's delete does not ask: only one that nothing names goes, so adding it again brings all of it back.
  Nor does a budget's: it is one amount, typed again in a moment.
- **Empty states teach.**
  The empty timeline offers *New entry* and *Import from a file…*.
  A list still loading shows a spinner, never "No vehicles yet".
- **Numbers get context.**
  `6,4 l/100 km` alone means nothing.
  Every figure shows its comparison.
- **Status is never colour alone.**
  A traffic light has an icon and a word.
- **Sort by urgency.**
  The overview is a to-do list, not an inventory.
- **Never sum across currencies, nor across units unconverted.**
  Only Statistics and Partners convert, to the reader's units under *My units*.
  Labels come from the vehicle: `€/100 km`, `$/100 mi`, `€/h`.
  A unit word comes from `src/utils/unitWords.js`, never from a component.
  It is Intl's where Intl has the unit, so a US gallon is `gal`, and `US gal` in British English; the same for `mpg` and `mpg US`.
  The litre and the hour keep `l` and `h`, where Intl writes `L` and `hr` in some locales, so kilometres per litre are `km/l`.
  Intl has no UK gallon, so the catalogue names it and its `UK mpg`.
  CNG is `kg` from Intl, `m³` as written in every language, and `GGE` from the catalogue.
  Intl writes a hundred of a unit, so the plural of each language holds: `100 mil` in Polish.
- **One primary button per screen.**
  On the vehicle screen it is **New entry**, not *Edit vehicle*, which people need twice a year.
- **Keyboard:** `n` starts the screen's primary action.
  `Esc` closes the sheet, except in a date field, where it belongs to the browser's picker.
  A vehicle is found through Nextcloud's unified search ([integration](architecture.md#nextcloud-integration)).
- **A short list is not a search field.**
  A tap on it opens the list, not the phone's keyboard, which would hide half the sheet and invite a word the list does not take.
  Only a list that grows with the fleet or its people, or a long code list people search by word, takes typed text.
  Every list opens over the sheet and inside the screen the keyboard leaves (`src/utils/dropdown.js`).
- **Dark mode and 320 px width are acceptance criteria.**
  The timeline is rows, not cards, so it survives both.

## Languages

English and German from the start.
Retrofitting i18n means touching every string.

**Two German variants.**
`de` is informal ("du"), `de_DE` formal ("Sie").
Companies use the app, so `de_DE` matters most, but shipping only `de` would say "du" to company users.
Ship both, worded differently.

- **Mark every string:** PHP `IL10N->t()` and `->n()`, Vue `t('nextfleet', …)` from `src/utils/l10n.js`, which shows a placeholder's value as typed ([security](security.md)).
  Never build a sentence from fragments: German word order is not English word order.
  Use placeholders and a plural form for every count.
  Add `// TRANSLATORS:` notes where a string is ambiguous.
- **Files:** `l10n/en`, `l10n/de` and `l10n/de_DE`, `.json` and `.js` each, edited by hand.
- **Background jobs have no request locale.**
  A mail or notification from cron uses the *recipient's* language (`IFactory::getUserLanguage($user)`) and locale, and the personal data export its account's.
  Each loads them through `Service\Support\Catalogues`: the reader's language, else its base language, else the instance's `default_language`, else English; the reader's locale, else the instance's `default_locale`, else the language the words are in.
  Never the request's account's, which is what core falls back to on its own, and a push is prepared in the request of whoever caused it.
  Where core cannot load a code with an underscore by name, as on Nextcloud 31 (`L10N\Factory::cleanLanguage()` strips it), `de_DE` reads the base language, `de`: German, informal. 35 loads `de_DE`.
  Such a code is not even asked, or core would cache the language it falls to with this reader's locale.
  Getting this wrong sends German mail to English users, and single-user testing never shows it.
- **One date format per language and process.**
  Core keeps one catalogue per language and app for the whole process (`L10N\Factory::get()`, `$this->instances[$lang][$app]`), with the locale it was first loaded with.
  So in one run over many accounts (the digest, core's notification mail job), every reader of a language gets the date format of the first: `Dec 9, 2026` for `en_US` and `en_GB` alike.
  Nextcloud 31 to 35 offer no public way past it: `IDateTimeFormatter` formats through the `IL10N` it is given, and `intl` is only recommended.
- **Notifications translate late,** in `INotifier::prepare()`, which receives the language.
- **Enums are codes, never words:** `petrol`, `diesel`, `electric` in the database, labels from l10n.
- **HU/AU has no English word.**
  Say "Technical inspection (HU/AU)".
  Never "TÜV" ([legal](legal.md)).
- **Formats follow the locale, not the language:** `1.234,5 km` and `03.09.2026` in German.
  Use `IL10N::l()` and `Intl.NumberFormat`, never hand-made formatting.
- **A document for an authority is in that authority's language.**
  The Fahrtenbuch is German whoever prints it, because a German tax office works in German (§ 87 AO).
  Its words live in `lib/Jurisdiction/De/`, not in the catalogues.
- **Units follow the vehicle, not the language.**
  English does not quietly become mpg.
  Each vehicle names its units ([ADR 0014](adr/0014-a-measured-value-keeps-its-unit.md)).
  A string that names no unit shows for every counter, so German says "Zählerstand", never "Kilometerstand".
- **CI checks it.**
  `TranslationsTest` fails when a marked string is missing from a file, when a file holds a string nothing marks, when `de_DE` says "du" or `de` says "Sie", or when German says "Kilometerstand" where English names no unit.

Next: [The OCS API](api.md)
