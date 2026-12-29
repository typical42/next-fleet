# Architecture

How NextFleet works inside, and why.
The words are defined in [CONTEXT.md](../CONTEXT.md).
The pictures are in [design/](design/README.md).

## Stack and layers

NextFleet is a standard Nextcloud app with no external service.
It uses the public `OCP` API only, as the app store asks.

- **Backend.**
  Controller → Service → QBMapper → Entity.
  Controllers are thin.
  Every rule lives in a service.
  `lib/Service` has one sub-namespace per area ([services by area](design/components.md#services-by-area)).
- **Frontend.**
  Vue 3, Vite, Pinia and `@nextcloud/vue`.
  One bundle runs on Nextcloud 31 to 35.
  The settings block is a second bundle: mounting the fleet in a settings section would load every view for one dropdown.
- **Two doors, one rule.**
  The web UI uses internal routes.
  The OCS API under `/api/v1` twins them and is the public contract ([ADR 0009](adr/0009-the-ocs-api-v1-is-the-public-contract.md), [api.md](api.md)).
  Both doors make the same service call.
  The JSON keys are the column names, so a client reads back what it may send.
  What it may not send is stated once, in the service.

## Data model

The odometer is not a field you edit.
Each Entry that knows a counter writes a Reading, and the vehicle caches the newest value.
So trips, fill-ups and maintenance cannot drift apart.

**Partners and cost centres are lists of the vehicle owner**, shared by all their vehicles ([ADR 0013](adr/0013-a-partner-is-a-record-the-trip-keeps-its-text.md)).
A record's `user_id` is the owner, whoever typed the entry that made it.
An entry links a record by id; a trip also keeps its partner text, which the logbook prints.
Partner names go to whoever may `log` on one of the owner's vehicles (`PartnerService::ownersLoggedFor`), the cost centres to whoever reaches one, a viewer too ([API](api.md#sync)).
A budget belongs to one vehicle and one calendar year.

**A vehicle's Status is its open Outage**, the `fleet_outages` row without an end (`OutageService`).
Two never overlap, checked under the vehicle's hold, since no index says so on every database.
The vehicle's `status` carries it with the `updated_at` its next write names; the list reads them all in one query.
Overdue is the client's to say, by the reader's day.
**A Status affects a booking** that starts on or before the day the vehicle is expected back, on the day of the booking's own offset.
Defective, no day or an overdue one affects every booking.
The client warns by this rule (`affects()` in `src/utils/status.js`) and the server [tells the bookers](#status-notices) by it (`Outage::affects()`); `tests/Fixture/affected-bookings.json` holds both to the same cases.
Disposing of the vehicle ends the open one in the same transaction, in the user's own zone (`UserZone`), since the request names no offset; making it active again reopens nothing.
A past one can be changed and deleted, with no audit row.
An undo that would overlap another by now, or give a disposed vehicle a Status, is refused.

[design/data-model.md](design/data-model.md) draws every table and column, and [design/lifecycles.md](design/lifecycles.md) the states.
Tables start with `fleet_`.
Names stay under 27 characters, because Nextcloud adds `oc_`.

### Values

- **Integers only:** cents, whole counter units, thousandths of a volume, watt-hours.
  No floats.
- **A measured value keeps its unit** ([ADR 0014](adr/0014-a-measured-value-keeps-its-unit.md)).
  `odo_unit` names what the main counter counts: `km`, `mi` or `h`.
  Readings, trip distances and a reminder's counter points are in it, and no stored value is converted, except by [the unit change](#the-unit-change).
  `volume_unit` names what a liquid is filled in: `l`, `us_gal` or `uk_gal`.
  A liquid fill-up's `amount` and the vehicle's `tank_ml` count thousandths of it, and the fill-up's `unit_price` tenths of a cent per one.
  `gas_unit` names what CNG is filled in: `kg`, `m3` or `gge`, the same way.
  The tank does not measure CNG, so a CNG fill-up is never flagged as overfilled.
  `consumption_unit` names how a liquid's consumption is shown: `l_100km`, `km_l`, `mpg_us` or `mpg_uk`.
  It holds no value, so it never freezes.
  Only a worked-out figure converts, through the one table of factors (`Units`, `src/utils/units.js`).
- **Statistics and Partners show figures in the reader's units or each vehicle's** (`FigureUnits`; `units` in the query, `figure_units` the screen's stored choice).
  The reader's are their Unit Defaults.
  A trip's distance converts alone, half up to a whole unit (`Units::whole()`), as on the German papers, so a sum equals the sum of the rows shown.
  A vehicle's rated distances convert per bucket, and its range is its buckets plus what no bucket counts, so the range still lies between its buckets.
  A consumption is worked out again from the unconverted amount and distance; the rounded ones only go to the screen, with the unit the amount counts (`amount_unit`).
  Hours have no factor and stay their own series, and cubic metres of gas stay cubic metres.
- **A new vehicle takes its owner's defaults** (`UnitDefaults`): what the owner stored in the personal settings, else what the region of their Nextcloud locale gives.
  The locale is read as Nextcloud reads it: forced, the user's, the instance's, then the user's language, but never Nextcloud's last resort `en_US`.
  The region's counter, volume and consumption units come from `RegionUnits`, which `tools/cldr-units.mjs` writes from CLDR's unit preferences ([development](development.md#the-units-of-a-region)).
  The gas unit is `kg` everywhere, because CLDR has none.
  The currency is the Jurisdiction's, else the region's from ICU where PHP's `intl` is loaded, else none.
  Nothing else needs `intl`, which Nextcloud only recommends: the locale is read with a pattern.
  The Jurisdiction is the one registered under the region's code (`Jurisdictions::ofRegion()`), else `generic`.
  A locale without a region names no country, except a language `Jurisdictions::LANGUAGES` lists: German counts as Germany.
- **A unit freezes** with its first value, deleted ones included: 400 `unit_in_use` (`UnitRows`).
  The counter unit freezes with the first value on the main counter: a Reading, a trip, a reminder's point or interval, a due a maintenance record kept, or a handover's counter.
  A reminder or a handover may come before the first Reading.
  The volume unit with the first liquid fill-up or a tank capacity, the gas unit with the first CNG fill-up.
  Every vehicle answer carries `units_frozen` by the same rules, read for the whole list in a fixed number of queries (`UnitRows::frozen()`).
  `unit_price` counts tenths of a cent, because pumps price to a tenth.
- **Money carries a `currency` and a `vat_rate`.**
  A report that mixes net and gross is useless.
  The column keeps hundredths whatever the currency's decimals: the screen reads and writes yen without decimals and dinars with three, rounded half up to two ([ui](ui.md#the-entry-sheet-in-detail)).
  The server refuses no amount for its currency.
- **The currency freezes** once an amount is recorded in it, voided ones included.
  A new code would relabel every amount without converting one: 400 `currency_in_use`.
  A vehicle without a valid code can still take one, because naming a currency only labels the amounts.
- **`vat_rate` null means "not stated"**, never zero.
  A receipt without a VAT line and a zero-rated cost are different facts.
  A category the country charges no VAT on (`IRateProvider::vatFreeCategories()`) is prefilled with 0.
- **No column is named after a unit it might not hold.**
  `odo`, not `km`, because a tractor counts hours.
  `fleet_energy.amount` is thousandths of a volume, thousandths of a gas unit or watt-hours, as `energy` says.
  `tank_ml` is the one exception: API v1 has the name, and it counts thousandths of `volume_unit`.
- **`engine` classifies, `energy_types` decides.**
  `engine` is for display and defaults.
  `energy_types` decides which entries and figures exist.
  A create without energies takes them from the engine (`VehicleService::ENGINE_ENERGIES`).
  An update derives nothing.
- **Flags are computed on read, never stored.**
  A fill-up of an energy outside the set, one without a price, and one above `tank_ml` or `battery_wh` are saved and flagged (`EnergyService::flags()`).
  The capacities never refuse a save.
- **`vehicle_type` drives the rules, the EU codes are data** ([ADR 0010](adr/0010-the-vehicle-type-drives-rules-the-eu-codes-are-data.md)).
  The server refuses a code outside the EU lists and a body type that does not fit the category.
  It judges the pair only when the pair changes, so a stored misfit does not block other edits.
- **The plate is a label, the `uuid` is the identity.**
  A new plate renames the vehicle, leaves an audit row, and breaks no history.
  Papers point at files by `file_id` for the same reason.
- **`lifecycle`, not an `active` flag:** `active`, `laid_up` (reminders pause) and `disposed` (reminders stop, the vehicle leaves the fleet list).
  A boolean cannot tell a seasonal plate from a scrapyard.
- **No `hu_due` column.**
  The next inspection is a reminder from the country's scheme.
  A German date in a core table would be a second truth, and a country the core must not know.

### What every table carries

- `uuid`, `created_at`, `updated_at`, `deleted_at` and `created_by`.
  The `uuid` is the identity, `updated_at` the token for [concurrency](#concurrency) and [sync](api.md#sync), `deleted_at` the trash.
- A `<name>_off` beside each instant a user entered ([Time](#time)).
- No catch-all JSON blob.
  A country that needs a field adds a column in a reviewed migration.
  A field outside the schema is a field nobody maintains.
  This is why notification receipts are a table.
- **Booleans are nullable with a default.**
  Nextcloud's schema check refuses a `NOT NULL` boolean, and NC 31 enforces it.
  A boolean where null is an answer of its own has no default: `booking_approval`, `took_back`.
- **Typed text is 4n long on Oracle.**
  Oracle's `VARCHAR2(n)` counts bytes, and UTF-8 needs up to four per character.
  The bounds stay in characters.
  `Db\TypedText` lists these columns, and `TypedTextTest` and `OracleSchemaTest` guard the list.
  Migration 9 keeps its own frozen copy, and a later step that adds such a column its own length, because a shipped step never changes.
  Codes the app makes stay at n: they are ASCII.
- **Indexes are part of the schema, not an optimisation.**
  A unique `uuid` everywhere, `(vehicle_id, <time>)` on child tables, `(vehicle_id, updated_at, id)` for sync, `(created_by)` for erasure and export.
  Index names stay under 27 characters and unique across tables, because PostgreSQL and Oracle name them per schema.
- **A list in a query goes through `Db\InList`.**
  Oracle refuses an `IN` of more than 1 000 items ([Oracle](development.md#oracle)).

### The audit trail

- **It sees only changes made through the app** ([what that means in a tax audit](legal.md#a-german-tax-audit-can-reject-the-logbook)).
- A row's author and instant are its `created_by` and `created_at`.
  It is written in the same transaction as the change and never updated.
- **What kind of change it was lives in `diff_json`, not in a column.**
  The trail must describe tables that do not exist yet.
- `diff_json` is `{"change": …, "fields": {name: [before, after]}}`.
  A creation starts at null.
  A field nobody stated is left out, because a diff that lists what did not change buries what did.
  Facts the change carried, such as `late` or `derived`, are keys beside these two.
- The words: on a trip `created`, `edited`, `voided`, `restored`; on a vehicle `switched`, `edited`, `transferred`, `units`; on any row a unit change converted, `converted`.
  A Reconciliation Trip is `created` with `derived: true`.
- **An undo is a change too.**
  A trail that stopped at the void would say "voided" over a trip the export lists as driven.
- An edit that changes nothing writes no row and moves no token.
- It is written for a trip under [Logbook mode](#logbook-mode), and for each mode flip and each change of a vehicle's plate, jurisdiction, currency or type.
  A [unit change](#the-unit-change) writes one for the vehicle and one for each row it converts.

### The unit change

A frozen unit changes only through `UnitChange`, by the owner or `occ nextfleet:units` ([ADR 0014](adr/0014-a-measured-value-keeps-its-unit.md)).
The app cannot know what a number typed before meant, so the owner says it, unit by unit:

- **A relabel** says the numbers already are in the new unit.
  Only the vehicle's column changes; no row and no token moves.
- **A conversion** changes each value once, through `Units::whole()`, half up to the whole unit or thousandth it is stored in.
  Counter: every Reading of the main chain, a trip's counters and distance, an entry's counter, a maintenance record's, a reminder's point and interval, a handover's counters.
  Volume or gas: a fill-up's `amount` and `unit_price`, and for the volume the tank.
  A total in cents never changes.
  Hours and cubic metres of gas have no factor and are only relabelled.
- **A trip keeps fitting its counters.**
  With both, its distance is the difference of the converted counters; otherwise it converts alone.
  The preview lists each trip whose distance then no longer fits its Reading, since rule 6 counted that Reading off the one before.
- **Deleted rows convert too**, because an undo of the delete brings them back.
  They keep their token, so that undo still matches; a live row's token moves.
- **One transaction under the vehicle's hold.**
  It reads the vehicle again under the hold and decides on that copy alone.
  After the owner, a token that moved since the sheet read it is 412 before anything else is decided, so a change or a vehicle edit made in between is never answered as `not_undoable` or `logbook_kept`.
  The main chain is settled afterwards: two Readings that differed may now read the same.
  An import converts its rows before it holds the vehicle, so under the hold it reads the units again and gives up with a stale write if they moved.
- **A form left open across a change is refused, not saved in the wrong unit.**
  Each write of a counter, volume or gas value reads the vehicle's units again under the hold (`VehicleMapper::holdUnits()`), and works in those.
  It compares them with the `units` its form showed (`ShownUnits`): 412 `units_changed` ([api](api.md#units-the-sheet-showed)).
  A relabel moves no row token, and a conversion none of a row whose measured columns are empty, so the token alone would let such a form through.
- **Nothing is stored beside the audit rows.**
  The vehicle's row holds the units before and after, which columns converted, the highest id per table of the vehicle's rows, and a hash of every value in a unit on them.
  Each converted row's holds its values before and after, the token it was left with, and the id of the vehicle's row.
- **The undo reads them back**, until a value in a unit changes.
  A new row that holds one, a hash that no longer matches, or a unit or tank edited since ends it: 400 `not_undoable`, with `ended` naming which.
  Such a value written since is in the new unit, and the undo would give it the old one's meaning.
  The undo names its change by the id of the vehicle's audit row, which the change answered: a newer change ends it too (`ended: vehicle`).
  A token read again after a 412 cannot tell, since every change moves it.
  When the newest change is the undo of the one named, a retry whose answer was lost, it writes nothing and answers the vehicle.
  Without an id, as `occ nextfleet:units --undo`, the undo takes the newest change.
  A write that changes none leaves it open: the sweep moving a reminder's state, a booking cancelled or seen, a trip's purpose, a delete.
  The undo writes only the columns the change wrote, under each row's token as it is now.
  The way back passes what a change passes: under Logbook mode it converts nothing.
  A reminder's mail receipts follow its converted due both ways, so no mail goes twice.
  Its app notice goes again in the new unit, because the notifier drops one whose due moved.
  It writes rows of its own, the vehicle's naming the change it `undoes`.
- **A change whose answer was lost is found by a read.**
  The vehicle tells its owner the id of its newest change as `unit_change`, null where that is an undo (`AuditMapper::lastUnitChanges()`, one query for a whole list, which the undo reads too).
  The client reads the vehicle at once, on the retry's 412, or finds it read meanwhile.
  A new id, with the units the vehicle had and those it sent put in, is its change, and that id is its undo's.
  A unit not asked that changed too, or an undo, means the newest change is another's, so the answer stays unknown.
  Another tab's change to the same units looks the same; its undo is as good.
- **A written logbook is not converted.**
  Under Logbook mode, or for a counter whose trips set off in a period the mode was on, a conversion is 400 `logbook_kept`.
  A relabel is taken, and the [printed logbook](#the-fahrtenbuch-export) dates it in a line of its own.
  A converted trip is no late change: a conversion never reaches a trip the logbook vouched for.
- **The hint** asks the owner of a vehicle created before the vehicles named their units, whose units differ from the owner's defaults ([ui](ui.md)).
  Step 14 stamped that moment once, as the app's `units_since`.
- **CNG recorded before 1.1.0 reads as kilograms.**
  Step 14 gave every vehicle `gas_unit = kg` and changed no number, though the app had shown CNG in litres ([data](admin/data.md)).
  CNG is sold by the kilogram, so the numbers most likely are kilograms; an owner who filled in another unit relabels or converts them here.

### Deleting and erasing

**Nothing purges yet.**
Deleting a vehicle stamps its `deleted_at` and touches no child row, so an undo brings it back whole.
No route, command or job removes a row.
Two hard deletes exist: taking a recipient off a list, and a grant whose grantee was gone at its commit.
Opt-in retention will be the first purge, and must then take the child rows with it.

**Deleting a partner erases it in place** ([ADR 0013](adr/0013-a-partner-is-a-record-the-trip-keeps-its-text.md)).
A partner can be a private person, and the delete is how their erasure request is met.
The row stays as a tombstone for sync, with `Partner::ERASED` for a name and no address or note.
Each trip keeps the text and the tombstone's id, and answers no `partner_uuid`.
The id marks the trip as linked, so `nextfleet:check` and the backfill do not link it again; an edit that keeps the text keeps it.

**A cost centre is deleted only while nothing names it** (`CostCentreService`).
An entry in any state, a voided trip too, or a vehicle's default keeps it; the owner archives it instead.
The delete holds the record's row first, and so does every write that comes to name it (`CostCentreLinks::hold()`): that write either came first and keeps it, or waits and is refused.

**Deleting an account pseudonymises, it purges nothing** ([ADR 0008](adr/0008-erasing-a-driver-pseudonymises.md)).
`UserDeletedListener` hands the uid to `ErasureService`.
In one transaction, one random `erased:…` pseudonym replaces it in every account column: `created_by`, the owner, receipts, bookings and user grants.

- Ownership and grants are renamed too, because Nextcloud lets a deleted uid be taken again.
  The new account must inherit nothing.
  A uid cannot hold `:`, so no account can take the pseudonym.
- The account's reminder-list entries are deleted: a deleted account receives nothing.
  Nothing new goes under its pseudonym: a Reading that a write adds, restates or brings back on its Entries is the writer's ([rule 5](#odometer-rules)), and a booking it made for a driver tells it nothing.
- The account's partner list is deleted, each record as a delete of one takes it (above).
  The trips keep their texts and are not touched, so no token moves.
  The cost-centre list goes the same way: each record keeps no code and no name, and each entry keeps its id as a mark.
- A new table that names an account declares `accountColumns()` and joins `AccountTables`.
  The erasure and the [personal data export](#personal-data-export) share that list.
- Most accounts never used the app, so the erasure first asks each table for one row, and touches only the tables that answer.
- The Activity app's tables are renamed by a job, not in the deletion request ([ADR 0015](adr/0015-an-activity-row-holds-ids.md)).
  Those tables are large and have no index on the author or the parameters, and a busy driver has thousands of rows: the request would time out.
  After the commit the pass asks each table for its highest row id, an index lookup, and stores it with its pseudonym in a pending mark of its own (`Pending::beginActivity()`).
  `ActivityErasureJob` then renames the rows up to that id, in batches of 500 by id, each batch in its own transaction (`Activity\Erasure::batch()`).
  The mark keeps the batch cursor, so a run that is cut short resumes where it stood.
  A row above the stored id is no row of the erased person: an account made again under the uid wrote it, and keeps it.
  Only NextFleet's rows are touched, and only if the tables exist.
  The pseudonym replaces the uid as author (the column and the `actor` parameter, in one write per row) and as an access row's grantee, in `activity` and in the mails `activity_mq` still holds.
  It reads only the account's own rows (by the `actor` parameter, or by the author column) and the access rows that name it as grantee; the match on the decoded value decides.
  The copies the account held as reader are deleted: the Activity app deletes them itself, but not while it is off.
  This part runs even when no NextFleet table names the account: a person who gave up their access and wrote nothing is still named in the owner's row.
  Every uid and pseudonym parameter of NextFleet's on the erasure's path is `#[\SensitiveParameter]`, so from PHP 8.2 a logged failure shows neither in NextFleet's frames; PHP 8.1 ignores the attribute.
  The frames inside Nextcloud carry no such attribute: a database error still shows the statement's values, and a failed write of the mark shows the mark.
- `UserDeletedListener` logs a failed erasure and throws nothing: the account is gone by then, and a throw would skip core's clean-up and the other apps' listeners.
  The pending mark brings the retry (below).
- Renamed rows keep their `updated_at`, so every sync starts over (`SyncEpoch`).
- Pseudonyms from before 0.3.0 (`erased-…`) are renamed by the repair step `ErasedPseudonyms`.
  One that a live account carries stays and is reported: it may be a real person.

**An erased owner's vehicles close.**
Nobody is left who may decide over them.
In the same transaction, each one loses its grants and goes to the trash.
An admin who wants a pool to outlive its owner runs `occ nextfleet:transfer` first (`TransferService`).
The grants stand, the former owner keeps `viewer`, the new owner joins the recipients, and an audit row records it.
The partners the vehicle's trips link go into the new owner's list: a record of the same name there is taken, any other is copied with its address and note.
Each trip, voided ones too, then links the new owner's record through `TripService::relink()`, as a merge does.
A deleted record is not copied: the trip keeps it as its mark.
The cost centres the vehicle's entries and its default name follow the same way: a record of the same code there is taken, else one of the same name, any other is copied.
A trip's move is on its trail; a fill-up, a maintenance record and an expense are on none, and keep their tokens, since the transfer starts every sync over.
The former owner's lists stay.

**Deleting a group revokes its grants and takes it off the booking lists.**
A group made later with the same id must reach nothing.
`GroupDeletedListener` hands the id to `GrantService::forgetGroup`, which revokes one vehicle at a time under its hold and clears the lists in one statement, both under one pending mark of its pass.
The members are gone by then, so `BeforeGroupDeletedEvent` notes which recipients were members first.
A grant whose grantee vanished during the grant is removed after the commit.
That erases nothing: an LDAP backend briefly out of reach says "no such user" for a live account, and an erasure cannot be undone.

**Both finish, whatever fails.**
Nothing asks again once the event has passed.
So each pass is marked pending in the app config before it starts (`Service\Account\Pending`) and unmarked when done.
The hourly `PendingJob` runs a marked one again, and `occ nextfleet:pending --finish` runs it now.
A second run changes only what the first left.

- Each pass has a mark of its own, since two passes of one id can run at once: the deletion's and the job's.
  A pass that ends clears only its own, so a failure of the other is still finished.
- A pass takes over the marks it finds that reach no later than its own, because its work includes theirs.
  A group's finish reaches to the group's first deletion, so it leaves the mark of a later deletion of a group made again under the id.
  So a pass that fails again and again leaves one mark.
- An erasure's mark keeps its pseudonym, and a retry that takes the mark over renames under it: the job's finish, and the late pass.
  So a retry leaves one pseudonym in NextFleet's rows and in the Activity rows, as one pass would.
  A new deletion of the uid takes over the marks but draws its own pseudonym: an account made again under the uid may be another person.
  The pseudonym stays next to the uid only while the mark does.
  The mark is not stored as sensitive: Nextcloud 31 would read it back encrypted.

- An erasure's Activity part has marks of its own, one per pass, which take over nothing.
  The job, and the hourly retry, work a uid's marks in the order of their bounds, and the first that fails holds the later ones back: a later pass must not rename an earlier pass's rows under its own pseudonym.
  A failure retries with the hourly job, not sooner: the job a later pass queues leaves a mark that failed alone.
  Nothing locks a mark, so the job and the hourly retry can work one at once; renaming twice gives the same rows.
  After 24 failures, a day, the hourly job gives up on the mark and logs once, at critical, that `occ nextfleet:pending --finish` runs it; the command still lists it.
- A pending erasure whose uid an account holds again is dropped with a warning: that may be a real person.
  Its Activity marks still run: each reaches only to the rows that were there when its pass ran.
- A pending group is revoked even if the id exists again.
  A grant the owner can give again costs less than a new group that inherits the old one's cars.

Every write that names an account asks again, under the vehicle's hold, whether the account exists: a grant, a booking for a driver, a transfer, a notice list.
It asks each backend past the managers' caches (`Names::existsNow()`), which each process keeps and which miss what another did since.
Core's own backend caches too, so its table is read.
The late pass and a pending erasure ask the same way: a job worker lives long enough to keep a stale answer, and a stale "no" would erase a new account under the uid.
The erasure holds every vehicle it owns, whose lists it is on, or where it has a grant in its own name or a booking not yet back. A booking for it there either commits first and is renamed and cancelled, or finds the grant renamed.
It takes all its holds in one id order, so two erasures never deadlock.

**The erasure runs once more, fifteen minutes later** (`ErasureAgainJob`, `ErasureService::again()`).
No hold keeps out every write that is in flight as the account goes.
A group reaches a vehicle through members Nextcloud removes before the erasure starts.
And Nextcloud deletes the account outside this app's holds, so a write that asked just before can still commit.
Such a write can commit the uid after the erasure: a booking for a driver whom a group lets book, a Reading under the author of the fill-up it follows, a transfer to the account.
The late pass renames what it left under a pseudonym of its own, cancels its bookings and closes its vehicles.
If the first pass is still pending, the late pass takes over its mark and its pseudonym.
It reads the marks past the app config's cache, as `PendingJob` does: a job worker holds what it read hours ago.
Only a deletion queues it; the hourly finish of a pending pass does not, since the writes in flight at the deletion are over by then.
An account made again under the uid in between keeps its rows, as with a pending erasure.

### Bookings

**A booking is a plan, not an Entry.**
It writes no Reading and is on no timeline, logbook or report.

- **Its span is half-open**, `[starts_at, ends_at)`, so noon to noon does not collide.
  Only a `booked` or `out` booking holds the vehicle.
  An `out` one holds it from the earlier of start and check-out until it is back, however overdue.
- **A double booking is refused, not flagged.**
  Preventing it is what a pool is for.
  Under the vehicle's hold, an overlap is a 409 that names the booking and its booker.
- Only an `active` vehicle takes a booking, and only one that ends in the future.
  A new booking on any other is refused as not in service before its fields or whom it is for are asked.
  A past booking is a trip.
  Only a `booked` booking changes or is cancelled.
  A cancel keeps the row.
- **A booking stands on its booker's `log`.**
  A write that takes `log` from a person cancels their `booked` bookings on the vehicle that are not over, requests included (`BookingService::lapse()`).
  These writes: a grant given again or changed without `log`, a revoke, a leave, a member out of a group, a group deleted, a transfer for the former owner, and the booker's erasure.
  The cancel is in the same transaction, under the vehicle's hold.
  It asks every booker, so whoever keeps `log` through another grant or a group keeps theirs.
  An `out` booking stays out: the car is with the driver, and the owner or a manager checks it in.
  An erased owner's vehicles cancel nothing: they close.
- **A booking and an approval ask the booker's `log` under the hold**, so neither outlives a revoke that commits first.
  A new booking asks there too that the car is in service, so none slips in beside a lay-up.
  The upgrade from before 1.1.0 runs `lapse()` on every vehicle with a booking still to come (repair step `LapsedBookings`), and tells each booker as such a write does.
  A booking whose booker lacks `log` still stands until `ForgetMemberJob` runs for a member who left a group.
  It is only cancelled or declined: an approve, an ask back, a move and a check-out refuse it (`BookingService::approve()`, `refuseLapsed()`), and its `may` offers none of them.
  Approval turned off cancels it, as `lapse()` does.
- **The handover is two moments of the booking**, so it is columns, not a table: `out_*` and `in_*`.
  `out_by` and `in_by` name who handed the car over and who took it back.
  Its `updated_at` token is optional: without it, what counts is the state when the car changes hands.
  With it, the retry of a handover whose answer was lost hears 412, and its writer's name on the booking read back says it landed.
  The instant is the server's.
  Check-in works on any vehicle: a car laid up while out still comes back.
- Its `flags` (`odo_below`, `late`) are computed on read and never refuse.
  `BookingMapper::findCountersAtOut` reads a whole page in three queries: a `MAX` in a join condition grew with the square of the bookings.
- **A returned booking becomes a trip only through the driver.**
  `trip_draft` prefills the entry sheet, and `POST …/trips` with `booking_uuid` ties the two (`BookingService::tie`).
  The check-in logs no trip itself: a business trip needs a purpose and a partner the app would be inventing.
- **A vehicle says who has it:** `out_with`, `my_next_booking` and `ever_granted`.
  The list fills them for all vehicles with one query each, never one per vehicle.
  Overdue is the client's to say.

### Booking approval

The owner may make a vehicle's bookings wait for an answer ([ADR 0011](adr/0011-a-small-firm-may-opt-into-approval-and-hidden-costs.md)).

- **A vehicle follows its owner, or not.**
  The column `booking_approval` is true for always, false for never, and null for as the owner's default says.
  The default is the owner's preference `booking_approval`, off until set ([ADR 0012](adr/0012-nextfleet-also-serves-a-small-fleet.md): one switch for a small fleet).
  `VehicleMapper` reads it with every vehicle, so `Vehicle::needsApproval()` answers alone.
- **Off approves what waits**, as the owner, whichever way approval turns off: the vehicle's rule (`VehicleService::update()`) or the owner's default (`VehicleService::approveByDefault()`).
  The default approves nothing in the trash, so a vehicle restored without approval approves what waits on it then (`VehicleService::restore()`).
  All three go through `BookingService::approveWaiting()`, which cancels a waiting booking whose booker lacks `log` by `lapse()`'s rule, and approves the rest ([Bookings](#bookings)).
  It touches only what waits: an edit while approval is off cancels no booking that stands.
  The default is written under the holds of all the owner's vehicles, trashed ones too, and a booking or a restore reads it again under its vehicle's hold, from the database: `IConfig` keeps what it read for the rest of a request.
  A new default moves the `updated_at` of each vehicle that follows it, so sync sends them and a client that read the old answer saves into a 412.
  A transfer and the vehicle's own switch read the default from the database too, under their hold.
- **A transfer pins the rule** to what it was, since the new owner's default is not the one the drivers booked under.
- **The answer sits beside the state, not in it.**
  A booking waiting for one is `booked` with `approval: requested`, so a client that knows the four states still reads it.
  `approval` is null where the vehicle asks for none.
- **The owner and the managers answer** (`VehicleAccess::mayApprove`): approve, ask back, or decline, each with an optional comment.
  A booking they make is approved by making it.
  Declined is `cancelled`, so the span is free; asked back waits for the booker and can still be answered.
  Each answer takes the `updated_at` the approver read, so nobody answers a booking that moved since.
- **A request holds its span**, as any `booked` booking does, and the 409 says so with `approval`.
  It is not checked out until it is approved.
  Approvers may answer it until its end; then `PendingJob` declines it within the hour, by nobody and with no comment.
- **An answer is to a span.**
  A new start or end makes the booking a request again, unless an approver moves it; a new purpose keeps the answer.
  The booker moving their own booking to a span *Take it now* asks nobody for keeps it as it was, unless it waits for an answer: a request is answered, not taken back (`BookingService::takesNow()`).
  Asked back, the booker answers by changing the booking, a new purpose too: it is a request again.
- **A cancel keeps the last `approval`** as history, so a client reads `approval` with the state.
- ***Take it now* asks nobody** while the car is back by midnight on the booker's clock.
  Midnight is the next one after the server's now, not after the start, which may lie five minutes ahead.
  The clock is the booker's Nextcloud time zone, or the offset the sheet sends when they set none.
  Kept longer, it is a request, and the sheet leaves it booked.
  The owner may block it per driver: `fleet_access.take_now` false takes `VehicleAccess::TAKE_NOW` off that grant, and the driver's take-now is a request like any booking.
  Widest wins, as for roles; a role that covers `edit` approves its own anyway, so its value narrows nothing.
  The vehicle's `may` carries the word, so the sheet foresees the request by the server's answer.
- **The comment is the booker's and the approvers'.**
  Everyone else reads `approval_comment` as null.
- **Notices:** a request goes to the owner and the managers whatever the list says; each answer goes to the booker, in place of the one before.
  A question carries the comment, shortened to 200 characters, and only the booker gets it.
  A new owner and a new manager are asked the requests that wait already, after `TransferService::transfer` and a grant that gives `edit` (`BookingNotices::tellWaiting`).
  A notice shows only while the booking's approval is still the one it was sent for, and a request asked again takes the earlier notices back.
  The list hears of a booking once it is approved: `booked` the first time, `changed` after a new span is approved again (`fleet_bookings.announced`).
  It hears `cancelled` only of a booking it heard of; a request declined or never answered is no news to it.

### Booking notices

Nextcloud notifications only, sent after the commit by `BookingNotices`.

- **The booker hears of a cancel by somebody else**, and of one that their lost `log` made, with that reason ([Bookings](#bookings)).
  Whoever leaves is told too: leaving names no booking. A deleted account has nobody to tell, so it gets none.
- **The vehicle's list hears five events**: `booked`, `taken`, `returned`, `cancelled`, `changed`.
  A booking that starts within five minutes of now is *Take it now*, so it is `taken`, not `booked`; one that waits for approval is `booked` once approved.
  Only a new start or end is `changed`; a new purpose alone is not.
- **The list is `fleet_booking_recipients`**: accounts and groups, the owner's to write, a manager's to read.
  A group is its members when the event happens.
- **Each row hears its own `events`.**
  Somebody on two rows, by name and through a group, hears what either row hears, one notice per event.
  An empty list means the owner, who hears the vehicle's `booking_notices`; a new vehicle's are `booked` and `taken`.
  A new row starts with the vehicle's `booking_notices`, so they are also the list's default.
- **Nobody hears of their own action**, but the leaver's notice above, and a booker never hears of a cancel twice.
- **Only those who see the vehicle are told**, then and when they read it.
  Being on the list grants nothing, so a member who lost the car needs no pruning.
  The one exception is a booker's notice of a booking their lost `log` cancelled: it shows without the vehicle, and keeps the vehicle's name as it was then, so it tells nothing of later plates.
- **A notice stores no person's name.**
  It carries the span, or the counter and level of a return, as they were.
  A return's counter keeps the unit it was sent in: a notice states what was true when it went out, so no later relabel or conversion rewrites it.
  The notifier names the booker from the booking when the list is read, so an erasure reaches it.
- Deleting the vehicle takes back every notice of its bookings.
  Undoing the delete asks again what waits for an answer: each request of the approvers, each question of its booker.

### Status notices

A booker is told when the vehicle's Status [affects](#data-model) their booking.
`OutageNotices` chooses whom inside the write, under the vehicle's hold, and sends after the commit.

- **Told are the bookers of `booked` bookings not over yet**, requests included, who still see the vehicle.
  Whoever sets the Status is not told of it.
- **One notice per booker and Outage.**
  `fleet_outages.told` keeps the ids of the bookings it was sent for, and a switch carries them over: those bookers know the car is out.
  Ids and no uid, so an erasure has nothing to find there.
- **A switch tells every affected booker not told yet**, also one who booked since and was warned: it is a new Status.
- **A booking that somebody else makes for a driver, or moves, tells that driver**, if the Status affects it and they were not told yet: whoever wrote it saw the warning, they did not.
  A move from one affected start to another tells nobody.
  Whoever set the Status is not told here either.
  Noting it in `told` moves no `updated_at`, so an open sheet still saves (`OutageMapper::keepTold()`).
- **A moved day tells only whom it newly affects.**
  The old day counts as it was written, not as overdue: that it passed told nobody, so the next day has to.
  A booking made since on a day already affected is not new: whoever made it was warned.
- **Nothing is sent** when the day passes or moves to one already past, on any other change, on an undo, or when the vehicle is Ready again.
- **The notice stores ids and the start it was sent for.**
  `Notifier` words it from the Status and the booker's first affected booking as they stand when it is read.
  It drops it once the vehicle is Ready, or once the booker has cancelled, taken or moved what was affected.
  It keeps it when the day moves before the booking, since no second notice comes should the day move again.
- **Deleting the vehicle takes the notices back**, and undoing that sends none again.
  Nor does undoing the delete of an open Outage: a notice whose reader's list was read in between is gone.

### Booking for a driver

The owner or a manager may book a vehicle for somebody else ([ADR 0012](adr/0012-nextfleet-also-serves-a-small-fleet.md)).

- **The booking is the driver's.**
  `user_id` is the driver, `created_by` the approver (`Booking::madeByAnother()`).
  The driver changes, cancels and takes it as their own; a move by them asks for an answer again, as any of theirs does.
- **Only somebody who may book the vehicle** is named: `log` on it, through a grant or a group, or the owner.
  The name is stored as the instance spells it (`Names::spelled()`), whatever case the request sends.
  A viewer, an account without access and a group are refused, so a booking hands out nothing.
  `…/bookers` lists them by the same rule (`VehicleAccess::holders()`), which also finds the approvers a request goes to.
- **It stands at once.**
  The approver made it, so it is approved by them where the vehicle asks for approval, *Take it now* too; overlaps are refused as for any booking.
  A retry under the same `client_uuid` asks nothing about the booker again.
- **`seen_at` is the booker's and the approvers'**, as `approval_comment` is; anybody else reads null.
- **The driver confirms it.**
  Their notice has a **Seen** button, which posts `…/bookings/{uuid}/seen`; `seen_at` is the first confirmation.
  Nothing waits on it, and the maker hears nothing of it.
  The notice goes once confirmed, or once the booking is cancelled.
  The trash takes it back, and a restore sends it again while the booking is still to come and not confirmed.
- **Notices:** the list hears `booked`, without the driver, whose own notice is the one with the button.
  It hears `booked` also for a booking that starts now: nobody took the car yet, and the check-out tells nobody.
  A cancel by the driver tells whoever made the booking, also outside the list, once; a maker with no account, erased or not renamed yet, is not told.
- An erasure reaches `user_id` and `created_by` as it reaches every account column ([ADR 0008](adr/0008-erasing-a-driver-pseudonymises.md)); `seen_at` names nobody.

## Time

Every user-facing instant is two facts: the UTC instant and `<name>_off`, the offset in minutes where it happened ([ADR 0007](adr/0007-time-is-an-instant-plus-an-offset.md)).
A Fahrtenbuch is judged on local dates, and a trip that ends 00:30 in Berlin is on the day before in UTC.

- Reports derive the local date from the pair.
  Order and durations use the instant.
- The entry's own instant is the user's and editable.
  A plain date such as `first_reg` takes no offset.
- A moment keeps the offset it was stored at.
  A sheet shows it as the wall clock of that offset, as the timeline does, and an edit sends that offset back, changed or not.
  Otherwise an edit from another zone would move a trip into another day, or another logbook year (`toPicker()`/`fromPicker()` in `src/utils/dates.js`).
  A new moment takes the browser's offset, and names the browser's zone in `<name>_tz`.
- **A moved moment takes its offset from the zone it names.**
  The browser reads the picked wall clock in that zone, so a trip stated in Lisbon in January and moved to July is at Lisbon's summer time, wherever the editor is.
  A wall clock the zone skips reads an hour later, and of two it repeats the first, as a clock there would.
  The picker holds a time on the browser's clock, so one picked in the hour the browser's own zone skips has moved an hour before it is read.
  A moment that names no zone, from before 1.1.0 or from a browser that named none, keeps the old rule: the browser's offset where the stored one is the browser's at that instant, else the stored offset.
  The server keeps a zone only where it gives the stated offset at the instant (`Field::momentZone()`); a name it does not know is stored as none, never refused.
  Left out of an edit, the stored zone stays while it still gives the offset.
  A Reading names no zone: no sheet moves it. A handover names the browser's, and a returned booking's trip opens on it.
- `created_at` is the server's, from `ITimeFactory`, never from a client.
  Timeliness is the gap between the two.
- **"Today" is the user's where they picked a day or a deadline**: their Nextcloud time zone, else the offset the client sends.
  *Take it now* must be back by its midnight ([booking approval](#booking-approval)).
- **A snooze ends at midnight where the snoozer was.**
  It stores its day and the snoozer's offset, `snoozed_off` (`ReminderService::snoozeOf()`, `Snooze`): the zone's offset at the start of that day, or the one the client sends for it, which the browser knows across a change to summer time.
  Each is read off the instant the day starts, so where summer time starts at midnight, the day starts at 01:00.
  Where both are known, the later of the two midnights: away from their zone, the sheet offers the browser's tomorrow, and a snooze to either day ends none in the past.
  A snooze that would end by now is refused.
  A client that sends no offset, from a user with no zone, snoozes until midnight UTC.
  So does a snooze from before 1.1.0, which has no offset.
  The later of two snoozes is the one that ends later, and a maintenance record keeps each snooze with its offset.
- **The reminder engine reads every due on the server's day**, which is UTC, because a reminder has recipients in many zones.
  A due is the vehicle's, not one person's, so one day counts for every recipient.
- Never call `time()` or `new DateTime()` in app code ([testing](development.md#testing)).

## Concurrency

An update sends the `updated_at` it read.
A stale one gets **412**, never a silent overwrite.
Two browser tabs are the case today, and sync stands on the same rule.

- **One statement checks and writes:** `UPDATE … WHERE id = ? AND updated_at = ? AND deleted_at IS NULL`.
  The token always moves at least one second on.
  Otherwise two writes in one second would leave the second token looking fresh.
  `uuid`, `created_at` and `created_by` are never writable.
- **A row deleted since it was read is gone, not changed:** when the statement matches nothing, the row is read once more, and a deleted or purged one is a 404 (`BaseMapper::updateChecked()`).
  A delete can commit between the gate's read and the write; an edit read after it would hear 404 too.
  A delete that finds the row deleted by another keeps the 412, and its retry answers the deleted row ([retried deletes](api.md#retried-deletes)).
- **An undo moves the token too.**
  Otherwise a client that syncs by `updated_at` never sees a restore.
  The delete's token is spent.
  A restore that matches nothing is a 412.
- **Writing what a record keeps for its close moves no token** (`MaintenanceMapper::writeKept()`).
  The kept columns are off the wire, so a moved token would refuse a change nobody can see.
- **No write to a deleted row moves its token.**
  Its undo must still match the token its delete answered with, and moves it then.
  A close that moves a deleted reminder (`ReminderMapper::writeWhileDeleted()`), a link a merge, a partner's delete or a transfer moves on a voided trip (`TripMapper::relink()`), and a unit change (`MeasuredRows::rewrite()`) keep it.
- **A delete may arrive twice** ([retried deletes](api.md#retried-deletes)).
  Each delete looks its row up in any state, behind the same gate, and answers a deleted one as it stands without writing.
  So a retry answers the token its undo needs.
- **An undo that replays later deletes moves none of their tokens** (`MaintenanceMapper::writeDeletedAt()`, `writeKept()`), so each replayed record's own undo still matches.
  The reminder keeps its token on the way (`ReminderMapper::writeOnTheWay()`).
  It moves once, at the end, if the reminder ends at another due, occurrence, snooze or state.
- **Recomputed columns check no token.**
  `odo_value` and a Reading's `flagged` follow from the readings.
  Two entries saved together would otherwise tell the second it lost a race it was never in.
  `odo_value` does not move the vehicle's token, or an entry would refuse an open vehicle sheet.
- **A changed flag moves the Reading's token**, so sync sends exactly those Readings.
  The price: a sheet open on such a Reading saves into a 412.
  That is rare, and honest.
- **On the wire**, a `PUT` carries the token in the body and a `DELETE` in the query.
  No token is a
  400. Nextcloud's failed CSRF check is a 412 too, so ours carries `"conflict": true`.
       The client raises its own error for it, and the sheet stays open with the values ([ui](ui.md#the-entry-sheet-in-detail)).
- **A create may arrive twice** ([retried creates](api.md#retried-creates)).
  `Once` looks up the `client_uuid` before validation and again under the vehicle's hold, a cost centre's under its owner's.
  Only the gate comes before it: a caller who can no longer reach the vehicle is refused, as on every route. No state of the vehicle is asked first, so a car laid up since still answers its booking.
  The row it finds is answered through the code a fresh create answers with, so a retry tells the reader what the first try did: a fill-up is flagged by its own row, then its amounts hidden as the reader's role asks.
  The unique `uuid` index catches twins that the hold does not order.
- **A write under a hold is retried on a deadlock** (`atomicRetry`).
  A deadlock the hold does not order would otherwise be a 500 that loses the write: an entry may take the owner's hold after its vehicle's, for a new name, while a merge takes them the other way round (`VehicleMapper::holdOwner()`).
  The replay runs the whole step again.
  A fill-up or an expense builds a fresh row; a trip inserts again the row the rolled-back attempt built, with its id (`TripService::insert()`).
- **The owner's writes on the vehicle itself and a unit change are not retried** (`atomic`): `VehicleService`'s create, edit, restore and `approveByDefault()`, and `UnitChange`.
  Each is the owner's own act, or an admin's through `occ`, with the person in front of the screen.
  `approveByDefault()`, which holds every vehicle of the owner in id order, can still meet an entry that holds one of them and waits for the owner's hold.
  The database breaks such a deadlock by failing one side.
  A failed entry is retried; a failed owner's write leaves nothing written, and the sheet shows the error and keeps its values, or `occ` reports it.
  The jobs' sweeps (`NotificationService`, `MailService`, `BudgetWarnings`) need no retry either: a vehicle, budget or digest that fails is logged and rolled back, and the next run takes it up again.
- **A new name in an owner's list waits for the owner's hold** (`VehicleMapper::holdOwner()`, their first vehicle's row).
  Two drivers who type one new partner at once on two vehicles then make one record: the second looks again under the hold and finds the first's.
  No unique index does this, because a MariaDB server set to a case-blind collation would merge names that differ in case.
  For the same reason each lookup by name, code or trip text keeps only the rows of what SQL matched whose value and owner are byte-identical, as the step-13 backfill groups names (`PartnerMapper`, `CostCentreMapper::findBy()`).
  A rename takes the same hold, so it cannot race a new trip onto a taken name.
- **A merge or a delete of a partner holds every vehicle of the owner**, and any other whose trips link the record, in id order (`PartnerService`).
  The owner's first vehicle comes first, as for a new name.
  It reads the set again under the holds and holds what came meanwhile (a transfer in, a new vehicle, a trip that links the record), until the set stands.
  A new vehicle and a transfer in take the owner's hold first, so none comes once the set stands.
  A trip written meanwhile waits, then finds the record as the merge or delete left it.
  Each moved link goes through `TripService::relink()`: a new token (a voided trip keeps its own, see [Concurrency](#concurrency)) and an audit row, in the same transaction.
  It writes only the link it moves, so it cannot undo the other link an edit set.
- **A transfer holds the vehicle and the new owner's first vehicle**, lower id first (`VehicleMapper::holdBeside()`), because it adds names to the new owner's list.
  A cost centre of the new owner's list that it reuses, it holds and reads again, as an entry write does; past one deleted meanwhile, it looks on by name, else copies the record afresh.
- **A write decides under its hold on what it read there**, where a write that committed before the hold would leave a state no order of the two allows.
  A grant asks the owner again (a transfer to the grantee would leave the new owner holding a grant), a reminder recipient asks whether the caller may add them (a revoke would have pruned them), and an import compares the currency (it is fixed once costs exist).
  A unit change and its undo read the whole vehicle again ([the unit change](#the-unit-change)).
  A copy read before the hold may still decide where the result equals one order of the two writes: an entry that meets a change of its vehicle's hour counter, jurisdiction or roles ends as if written just before that change.
- **A dismissal holds its list's row in `preferences`** (`Db\HeldPreferences`), reads it there and writes the list grown.
  IConfig would answer what this process read before, skip a write equal to that, and offers no compare-and-set.
  So two tabs dismissing at once each keep the other's dismissal ([api](api.md#the-unit-change)).
- The server time header is a diagnostic.
  It warns about a wrong device clock and never rewrites what the user typed.

## Odometer rules

This is where logbooks quietly break.
Six rules:

1. **Readings are ordered by `(read_at, id)`, never by value.**
   A trip entered three days late is dated three days back.
2. **`odo_value` caches the newest Reading**, and each write to the chain recomputes it.
   Nothing is incremented in place.
   Each such write first holds the vehicle's row with an `UPDATE` that changes nothing, so a second writer waits and then reads the first one's Reading.
   No read writes the cache and no nightly job rewrites it: that would only hide a bug.
   `occ nextfleet:check` finds drift, and `occ nextfleet:recompute` settles it under the same hold.
3. **A lower reading is a flag, not an error.**
   Cluster swaps, engine changes and imports really reset counters, and the app cannot tell them from a typo.
   The Reading is saved and flagged, and the timeline asks: *Counter replaced* or *Typo*.
   *Counter replaced* writes `kind = reset`, which starts a new segment.
   A distance adds up its segments.
   A consumption segment over a reset gives no number, and a Gap is measured from the reset.
   An edit that changes the number asks again.
4. **`value` is in the vehicle's `odo_unit`**: kilometres, miles or engine hours.
   `second_unit = h` adds a second chain of engine hours with its own order, flags and cache (`second_value`).
   Switching hours off keeps that chain: the sheet hides the hours, and an edit that leaves out an Entry's `second_odo` keeps it and its Reading, whether hours are on by then or not; an Odometer Entry edit that names no `counter` keeps its own.
   Only a create defaults to the main chain, and switching hours on shows them as they were.
   A main counter of hours drops `second_unit`, since hours beside hours would be one chain counted twice; the hour chain's Readings stay.
   Trips, Gaps, Logbook mode and the Fahrtenbuch read the main chain only.
   The main unit freezes with its first value ([Values](#values)): the numbers mean what the unit meant when they were read.
   Only [the unit change](#the-unit-change) moves it, as a relabel or a conversion with an audit row per row.
5. **An Entry writes its Readings at its own moment:** a trip one, at `ended_at`, on the main chain; a fill-up or maintenance record one per counter given.
   A trip's `start_odo` is a claim, not a Reading.
   Comparing it with the Reading the last trip left is gap detection.
   A Reading no trip wrote accounts for no distance.
   The Reading goes where its Entry goes: a void or an undo takes both, in one transaction.
   An edit restates the same Reading, and counts its number again only when the counter, the distance or the start changed.
   An Odometer Entry is its own Reading.
   The Reading of a trip, a fill-up or a maintenance record is its author's, whoever wrote, so rule 3 asks the author.
   A pseudonym answers nothing: where the author is erased, a Reading that a write adds, restates or brings back is the writer's (`OdometerService::owner()`).
   A write that leaves the Reading as it was moves nothing.
   The Entry stays the author's, and so does an Odometer Entry, which is its own Reading.
   Before 1.1.0 an edit wrote a fill-up's or a record's Reading under the editor; the upgrade gives it to the author by this rule (repair step `ReadingAuthors`), and moves its token.
6. **Observed beats derived.**
   A trip with a distance but no counters writes a derived Reading: the latest Reading before the start, plus the distance.
   Consumption needs observed Readings at both ends.
   When a later observed Reading contradicts the derived ones, it wins, and the derived ones are flagged, never silently corrected.
   If it is still below the last Reading left standing, it is flagged too.

## The timeline

One vehicle, one timeline: every dated table merged, newest first, 50 rows a page.

- **The server merges, because the server pages.**
  A client would need every table's rows to know which 50 come first.
- **The order is `(occurred_at, kind, id)`.**
  Two rows can share an instant, and a page boundary without a total order drops or repeats a row.
  `kind` ranks by its place in a fixed list.
  A new kind goes at the end, because reordering would reorder pages someone is scrolling.
- **The cursor is that key, handed back.**
  One the client invented is refused.
  Each table is asked for 51 rows, which says whether a next page exists.
- **A row is an Entry, not a written row.**
  A trip carries the Reading it wrote, so the Readings query lists only Odometer Entries.
  Voided rows are left out.
- A row carries what is computed on read: a trip's `missing` fields and `flags` (`overlap`, `overtaken`), a fill-up's `flags` and `consumption`.
  The consumption reads the whole chain, since the fill-up that opened the segment may be pages away.
- One row reads back alone, for *Save anyway* after a lost race.
- **The Gaps are a route of their own, not paged.**
  A month header states the whole month.
  A figure that grew as rows scrolled in would state a number that is not true yet.
- **Closing a Gap** sends the distance and the two moments the driver saw.
  The server finds the Gap again and closes it only if all three still match, else 412.
  It holds the vehicle first, so two confirmations close it once.

## Numbers: consumption, cost, emissions

Every fuel tracker gets this wrong once, so here it is before the code.

**Consumption exists only between two full tanks.**
From full fill-up A to the next full fill-up B: the amounts after A up to B, divided by `odo(B) − odo(A)`, times 100.
Partial fill-ups go into the segment.
The first fill-up gives no number.

- `missed_previous`, a flagged or derived end, an end without a counter, or a reset in between gives no number.
  A gap must produce no number rather than a wrong one.
- A full fill-up at A's own reading is not a B.
  It measured no distance.
- Each energy is its own chain.
  The distance is always the main counter's.
  `ConsumptionService` is the one place this is computed.
- **A liquid's figure is in the vehicle's consumption unit**, worked out from the summed amount and distance in their own units (`Units::consumption()`).
  `unit` names it.
  Electricity stays kWh per 100 of the counter unit, and a figure per hour stays the amount's unit per hour; their `unit` is null.
  A form of distance per volume has no figure for a segment that burnt nothing.
  Its amount and distance still count in the period's sum, so the form never moves a period's figure.
- A vehicle that also counts engine hours gets a figure per hour on the second counter.
  Both figures can rest on different segments.
- `measured` names the energies that ever closed a segment, so the header can say what a figure needs instead of staying silent.
- **Electric gets a second figure, not a broken first one.**
  Nobody charges to a "full tank".
  Beside the segment rule, a wall-side kWh per 100 of the counter unit over all charges in the period is shown as approximate, charging losses included.
  Two honest numbers beat one that is wrong on most rows.
- **Hybrids show both figures side by side.**
  A blended number means nothing.

**A period's distance** runs from the counter at its start to the counter at its end: the newest unflagged Reading at or before each, or at the start the first one after.
So the months add up to the year.
Resets split it into segments that add up.
A segment that ran backwards hides an unanswered question, so the period has no distance.
`ConsumptionService::distance()` reads the ends and the resets with indexed lookups, never the whole chain; the Statistics screen is the exception below.

**Cost per 100 of the counter unit** (100 km or 100 mi) is energy plus maintenance plus expenses, divided by the distance, times 100, shown beside the energy-only cost (`CostService`).

- A fill-up without a price makes the figure incomplete.
- Without a distance, the cost is the period's total.
- A period with no rows has no cost, not zero.
  Zero would mean both "nothing spent" and "nothing recorded".
  The header shows it as zero and compares nothing with it.
- Under "I reclaim VAT", each row counts net of its own rate.
  A row without a rate counts gross, and the figure says so.
- The Statistics screen shows the same figure per month or year of its range (`StatisticsService`, [API](api.md#statistics)).
  One exception: a bucket with a distance and no rows rates 0, so the line has a point wherever the vehicle moved.
  The range is its buckets' rated costs over their distances (`CostService::rated()`), so it lies between the lowest and highest point.
  The year route rates its year the same way over its months.
  The client names its time zone, and the server cuts the buckets at that zone's midnight.
  Its buckets may be many, so it reads each vehicle's counter over the range and its fill-ups once, and finds the bucket edges among them (`CostService::lean()`, `ConsumptionService::distancesAlong()`).
  It skips engine hours and TCO, which it does not show.
  The query count does not grow with the buckets (`StatisticsTest::testTheQueriesDoNotGrowWithTheBuckets`).

**By cost centre, a figure goes where its own entry says** (`CostCentreSums`).

- A trip counts its distance to its cost centre; an energy entry, a maintenance record or an expense counts its cost to its own.
  A cost is never shared out by distance.
- The costs are the rows of the costs series: only vehicles with a currency whose costs the reader sees, net or gross as the reader asks.
  The distance is every live trip the reader sees, except a reconciled one.
- An entry whose record was erased counts to the row without a cost centre.
- For one vehicle and a calendar year, Statistics shows the budget with the sum the warning holds against it (`BudgetWarnings::spent()`, [the budget warning](#reminder-engine)).
  That sum is in the owner's zone and net or gross as the budget says, so it can differ from the bars.

**TCO** adds depreciation: (purchase − residual) ÷ distance over the holding.
An empty field hides it.
Neither price has a VAT rate, so both count as entered.

**Nothing is summed across currencies.**
No exchange rates, ever.
Distances of different units are summed only once converted to the reader's ([Values](#values)); else each unit is its own series.
The labels come from the vehicle: `€/100 km`, `$/100 mi`, `€/h`.

**CO₂** is the amount times a versioned factor on the fill-up's day (`IRateProvider::emissionFactorAt()`).
A fuel factor counts grams per litre, or per kilogram for CNG, so a liquid in gallons is worked out in litres first and CNG in GGE in kilograms.
Electricity uses the person's own grid factor, or the country's newest average with its year, because a grid average is published years late.
`de` gives CNG 2620 g/kg, an estimate from the UBA publication it cites for every fuel: that source states no factor per kilogram, so the figure is the carbon share of the gas make-up it measured, weighted by its national split of H-gas and L-gas.
CNG in cubic metres has no CO₂: a volume of gas has no mass without its pressure.
Under `generic` there are no factors, so the figure is unavailable, not zero.
It is always labelled an estimate.

## Logbook mode

A per-vehicle switch, off by default: private users do not need the friction.
The rules are a *ruleset*, and Germany's is the first.
A German tax office accepts an electronic logbook only if entries are timely, complete and [protected against unnoticed later changes](https://www.haufe.de/personal/entgelt/nachbesserungen-im-fahrtenbuch-sind-unzulaessig_78_170740.html).

Under the mode, trips are append-only.
An edit rewrites the trip in place and writes an audit row with the diff.

- **The trail follows the trip, not the switch.**
  A change is recorded while the mode is on, and later for any trip that set off inside a period the mode was on.
  A trail that followed the switch could be switched off to change a kept logbook unseen.
- **The logbook's questions are computed for every vehicle and shown only under the mode.**
  One rule for completeness and gaps.
  A vehicle that switches on shows at once what its trips lack.
- **Incomplete is a flag.**
  A trip without a required field is saved and listed as incomplete.
  It is computed on read, so a changed ruleset changes it for every trip on screen; a past year's papers keep their year's ([the export](#the-fahrtenbuch-export)).
- **A Gap is a claim above where the last trip left the counter.**
  A trip's `start_odo` is measured against the newest Reading a trip wrote before its start ([rule 5](#odometer-rules)).
  A higher claim leaves the difference unaccounted.
  A Reading without a journey, such as a fill-up, proves the counter moved, not who drove.
  So it accounts for no distance.
  But a question between the two (a flagged Reading, one above the claim) opens no Gap until it is answered.
- **A Gap is closed by one confirmation, one Gap at a time.**
  It creates one private trip marked `reconciled`, and its audit row says derived.
  Never a batch, never a business trip: the app knows how far, not why.
  An auditor who finds honest reconciliations is better off than one who finds invented business trips.
- **A delete voids.**
  The row stays, an audit row records it, and the export lists it as voided.
  Undo still works everywhere and is recorded too.
- **Switching on locks nothing retroactively** ([ADR 0003](adr/0003-logbook-mode-does-not-lock-the-past.md)).
  The export states when the mode began.
- **Every flip is an audit row**, on and off.
  The export reads the periods from them.
  Switching off is allowed, because a mode that only goes on is a trap.
  It asks first.
- **The lock delay belongs to the ruleset** (`ILogbookRules`, with its source URL).
  Germany's is seven days, and its records are kept ten years.
  A late change is allowed and shown on the export.
  The delay runs from the earliest of when the trip was entered and every end it ever had (`LockDelay`).
  So moving an old trip to yesterday does not reset the clock, and an end the entry placed ahead does not stop it.
  The trail stores each change's flag by this rule, and the export decides late again by the same function.
- **What is German:** the required fields, the lock delay, the retention and the export layout, in `lib/Jurisdiction/De/`.
  Append-only, voiding and the audit trail are core.
  Under `generic` the mode works and requires no fields.

It is an aid, not a certification, and no lawyer reviewed it ([legal](legal.md)).

## Reports and exports

### The Fahrtenbuch export

`GET /apps/nextfleet/vehicles/{uuid}/logbook/{year}` answers with the page itself ([ADR 0005](adr/0005-no-pdf-library.md)), so it is outside `/api`.
The browser navigates to it, and a navigation carries no request token.
So the route takes none, writes nothing, and still needs the same-site cookie.
It is rate-limited and logged by ids ([security](security.md)).
Its CSP allows inline style and nothing else.

- **The core decides what is in it, the country how it reads.**
  `LogbookExport` hands a `LogbookReport` to the country's `IReportRenderer`: the year's trips by local date, voided ones included, what each lacks, its late changes, the mode periods with their plates, and the changes of the counter unit the page states.
  A country without a renderer answers 404, not an empty page that passes for a logbook.
- **A trip lacks the plate by the plate it set off under** (`Completeness`), read off the trail as the periods name it (`LogbookPeriods::plates()`).
  The timeline and the mileage claim measure it the same way, so a plate cleared or changed later changes no past line.
  The first plate ever stated counts from the start: no car drives on business without one, so a plate typed in late fills a gap in the record.
- **A page reads the vehicle as it stood in its year** (`LogbookPeriods::ofYear()`), so a change made later leaves a past year's papers as they were.
  The year is every instant a row of it can fall at (`LocalYear::window()`), so no plate a line names is missing from the header.
  The header and the CSV file name carry every plate the vehicle had in it, oldest first, and a plate given back is named again.
  The ruleset (fields, lock delay, source, renderer), the rate table and the vehicle type are the ones in force when it ended: a change inside the year counts for all of it, as a correction would.
  The trail has recorded each of them since the first release ([the audit trail](#the-audit-trail)), and the value before the first change counts from the start, as for the plate; so no year falls before the record.
  The currency freezes once an amount exists ([values](#values)).
- **A late change is on its trip's line**, with what each field said before.
  Late is decided at export, against the export's rules, not by the flag the row stored.
- **A link is no logbook field** ([ADR 0013](adr/0013-a-partner-is-a-record-the-trip-keeps-its-text.md)).
  The trail records `partner_uuid` and `cost_centre_uuid` like any column, but the line shows only the columns it prints (`Trip::LINKS`).
  A row that moved only a link, such as a merge's, is no late change.
- **A unit change is a dated line of its own**, not a late change on each trip ([the unit change](#the-unit-change)).
  The trips print in today's unit.
  A page states each change made in its year, and each conversion that still stands and was made no earlier than one of its trips was entered, whatever year that is (`LogbookPeriods::onPage()`).
  An undo and the change it took back do not stand: the numbers are as read again.
- **A change that left no audit row** was made around the app.
  The line says *Geändert ohne Protokoll am*.
  Defence in depth, not a rule anything relies on.
- **Outside the mode**, every trip is listed, but only trips that set off inside a period say what they lack.
  An auditor must not read "incomplete" on months no logbook was kept.
  Server instants print in the reader's time zone with the offset written beside them.
- **Under `generic`** it is a plain listing in the reader's language, with no periods, missing fields or late changes, and the dated unit changes.

### The mileage claim

`GET /apps/nextfleet/vehicles/{uuid}/mileage/{year}` is served like the logbook.
It takes `costs`, not `view`: it puts a money value on the trips.
It exists where the country has rates and a renderer, for a vehicle on a distance counter.

- **The core values, the country prints.**
  Each business trip of the year is its distance times `IRateProvider::mileageRateAt()` for the page's vehicle type on that day, rounded half up once.
  No rate or no distance: "not stated", left out of the total.
- **A distance in another unit than the rate's is converted trip by trip.**
  `Units::whole()` turns each trip's distance into whole units of `IRateProvider::mileageUnit()`, half up, worked in decimal digits with no float.
  `MileageClaim` carries both: `read`, as the counter read it, and `distance`, what was valued.
  The lines add up to the sums printed.
- **German papers for a counter in miles** keep the miles as read and show each trip's kilometres beside them, the same `Units::whole()` figure on the Fahrtenbuch and the claim.
  A note under the table names the factor ([legal](legal.md#a-german-tax-audit-can-reject-the-logbook)).
  A Fahrtenbuch for a counter of hours heads its columns in *Betriebsstunden* and says under the table that the counter counts no kilometres; there is no claim for it.
  The claim's headings and its factor note say kilometres, because the one claim renderer is Germany's, which pays per km; a country that pays per mile brings its own words with its renderer.
  The generic logbook prints the vehicle's unit and converts nothing.
- **The claim states the unit changes the Fahrtenbuch would**, by the same rule for its own lines.
  The German note calls numbers read only where no conversion that stands reached them, and dates each one that did.
- **What the tax office would not accept is listed, not summed.**
  A trip with missing fields or a Reconciliation Trip keeps its amount out of the total, and the page says why.
- **Commutes are not on it.**
  They are a different deduction.
- **A claim is the reader's.**
  It lists only the trips the reader entered.

### CSV export

`GET /apps/nextfleet/vehicles/{uuid}/csv/{year}/{table}`, for `trips`, `energy`, `maintenance` or `expenses`.
A link like the logbook: no token, rate-limited, logged by ids, `view` access.

- A row is in the year of its own offset (`LocalYear`).
  A voided trip is included, with `voided` 1.
- The figures are the stored integers under the field's name, with `currency` beside money and the vehicle's unit beside a measured value: `odo_unit` in each file with a counter.
  `second_odo` always counts engine hours (`second_unit`), whatever `odo_unit` says.
  An instant is its local time plus its offset.
  So nothing depends on the reader's decimal separator.
- The file is for a spreadsheet (`Csv`): UTF-8 with a BOM, comma, CRLF, and formula injection defused ([security](security.md#hostile-content)).
- Each file has `cost_centre_code` and `cost_centre_name`, so a spreadsheet groups by either.
  They name the live record the row's answer names in `cost_centre_uuid`, archived ones too; else they are empty.
  The trip file's `partner` stays the text the logbook prints.
- A column added after 1.0.0 goes at the end of its row, so a reader that finds a column by its place still finds it.
  The fill-up file ends in `volume_unit` and `gas_unit`: the unit of `amount` and `unit_price` for a liquid and for CNG.
  Each row carries both, whatever its energy; electricity counts watt-hours.

`GET /apps/nextfleet/partners/{record}/csv?from=&to=` is one partner's trips across the owner's vehicles, the owner's alone.
It is a link like the others, and has one line per live trip, with its vehicle, its text and its distance.
A line names its vehicle by the plate the trip set off under (`LogbookPeriods::plateAt()`), as the Fahrtenbuch does.

### Personal data export

`FleetMigrator` exports one account for Nextcloud's *user_migration* app: a JSON file per table in `AccountTables`, every row whose account column holds the uid, deleted rows included.

- **A row the account may no longer read in the app is withheld.**
  Shared state, such as a vehicle handed to a new owner, would show somebody else's data.
  Such a row is reduced to its id, its writer and when it was written (Art. 15(4) GDPR).
  An outage somebody else set and the account ended keeps that end instead.
  The export asks what the app asks (`FleetMigrator::readWith()`): `view` for most rows, `costs` for a budget, `own` for a grant, `edit` for a row on a recipient list.
  A list row that names the account itself needs only `view`.
  So a former owner, or a manager made a viewer, keeps the vehicle but not the grants and lists, which others change.
  The row's `withheld` text says whether the account still sees the vehicle, in the account's language: the export runs with no request.
  A program reads that the key is there, not its words.
  A vehicle in the trash is seen by its owner only, as every route finds it gone for the rest.
  What the account wrote itself is exported whole (`FleetMigrator::AUTHORED`).
  A maintenance record's reminder state is not what it wrote, since other records write it too: those columns are null (`Maintenance::KEPT`).
  An audit row is on the vehicle of the row it is about (`AuditMapper::aboutOf()`).
  A unit change converts a fill-up's price, so a fill-up's audit row keeps the price only where the app shows it: with the vehicle's costs, or to whoever entered the fill-up (`FleetMigrator::MONEY`).
- **A booking is the booker's.**
  It is the account's own only where `user_id` names it.
  One it answered (`approval_by`), made for somebody else (`created_by`) or handed over (`out_by`, `in_by`) holds the booker's purpose, counter and notes.
  Such a booking is exported whole while the account holds `edit`.
  With `view` alone it lacks what the app shows only the booker and the approvers: `seen_at`, and `approval_comment` unless the account wrote the answer.
  Without `view` it is reduced to its id, when it was made, its span as it stands, and what the account wrote: that it made it, its answer, what it stated handing the car over or taking it back (`FleetMigrator::ANSWER`).
  An answer somebody else gave later stays out.
- **A vehicle row carries its prices only while the account may see costs** ([costs](api.md#costs)).
  Else `purchase_price` and `residual_est` are null.
- **Export only.**
  An import reads nothing: on a server with other people and vehicles, nobody can decide whose vehicle a row belongs to.
  It does not throw, because that would fail every other app's import.

## Reminder engine

One rule set for the templates (HU/AU, oil change, brake fluid, tyre swap) and for reminders with their own title.

1. A reminder is due by date, by odometer, or by whichever comes first.
2. A date reminder warns at its ticked points: a month before, at the start of the due month, on the due date.
   An odometer reminder warns at `due_odo − lead_odo`.
3. On trigger: an in-app notification and an entry in the mail digest.
4. **Closing it is a maintenance record that names it** (`reminder_id`).
   A recurring reminder then moves to its next occurrence, due from the **actual** work, not the planned due.
   An inspection whose sticker names only a month is due at the end of the month the interval reaches (`Jurisdictions::MONTH_END`): the vehicle may run to its end.
   Every next due the engine counts takes that rule (`ReminderEngine::nextDue()`): a close, a skip, a corrected record. A due the owner types stays as typed.
   Before 1.1.0 a close counted to the day of the work. The upgrade moves each such due to its month's end (`InspectionMonthEnds`): a day a record stored as the due its close set, or for a record from before the occurrence was kept, the day its work gives. That day moves wherever the reminder or its records store it, so on top, the record above and an undo still find each close. A due typed or counted by a skip stays: neither leaves a record. A vehicle the upgrade failed on keeps the day, and the step does not run again, so a close from before the occurrence was kept counts as on top at either day.
5. **Prediction needs data to be honest.**
   The pace comes from the last 90 days and needs 30 days and two Readings.
   Below that, the UI says "not enough data yet".
   No usable pace means no estimated date.
6. **States:** `planned → warned → due → overdue → done`, plus `snoozed` and `dismissed`.
   Dismissing skips this occurrence, and the recurrence goes on.
   Ending a reminder means deleting it.
   A reminder you cannot snooze gets muted for good, and then the app lies to you.
7. **Receipts are per channel** (`fleet_reminder_receipts`).
   A broken mail server does not silence the in-app notification, and "what did we send, when" is a query.

**The state at an instant.**
`ReminderEngine::evaluate()` is pure: a reminder, a day and the newest main Reading in, a state and a point out.
Everything that shows or sends a state asks it, so a test moves the same clock as the job.
A counter reminder has no "day after", so it stays due and never turns overdue.
Dismissing a recurring reminder moves it on from the **planned** due, because nothing was done.

**The estimate** (`ReminderEngine::estimate()`) uses the newest unflagged segment of the last 90 days.
A reset starts the pace again.
The state never reads the estimate.

**The sheet.**
A template fills fields only at creation, so an edit can clear a recurrence.
A template writes its distances in km (`ReminderTemplate::UNIT`).
A vehicle in another distance unit gets them converted and rounded half up to a hundred, because they are a starting point, not a measurement.
Hours have no factor and take the figures as written: no distance says how many hours a service lasts, and the owner sees the figures in the sheet and sets them before saving.
A reading in a notice, a mail or `occ` output carries the vehicle's unit; nothing on the way converts it.
A date reminder refuses counter fields and the other way round: the engine would never read them.
The owner and the managers write reminders.
Drivers and viewers read them.

**A maintenance record closes a reminder** through `closes`, and the records that close one reminder form a stack, oldest close at the bottom.
Each record keeps the due, snooze and occurrence its close replaced and the due its close set (`next_due_*`).
A record from before these were kept counts that due from its own day and counter with today's interval.
Its undo, or a replay, closes it again that way, so from then on it keeps what the reminder held at that point.
Deleting the record, or changing it so it no longer closes the reminder, takes its close back.
On top, where the reminder stands at the due the close set, not dismissed or done since, and no other record's close came after it, the reminder gets back what the record kept, axis by axis, with the later of two snoozes (`ReminderEngine::retreat()`).
A one-off is on top while this close keeps it done, and opens again.
Under the record above, which closed the next occurrence from that due and not as a one-off, the record hands what it kept up with its occurrence, on each axis that record kept one (`ClosedDue::handedFrom()`, `kept_occurrence`), and that record's token does not move.
After a dismissal or a hand edit of the due, nothing changes.
An edit of the record's day or counter moves its close with today's interval (`ReminderEngine::move()`): the reminder keeps its occurrence and snooze, or the record above keeps the due the new day or counter gives.
Undo of a delete gives back what the delete changed (`handed_to`, `next_snoozed_until`), and closes the reminder again at the due the close set (`ReminderEngine::reclose()`).
A one-off made to recur since gets the due a new close would set (`ReminderEngine::recurred()`).
If the close set no due the reminder now recurs by, the undo keeps the link and leaves the reminder where it is, with the later of the two snoozes.
After a delete that changed nothing (`took_back` false), it keeps the link.
It drops the link only in these cases:

- Since the delete, a close or a dismissal changed the reminder, an edit moved a due the record kept, or something changed the record the close was handed up to.
- A record from before, or a one-off's close made to recur by the counter since, lacks the counter the reminder now recurs by.
- The delete changed nothing, and the app did not yet store `took_back` when it was made.
- The reminder is gone for good.

Later deletes on a live reminder do not count, as the undo undoes them newest first and deletes them again oldest first (`ReminderCloses::replay()`); under a deleted reminder they do, and so does one made before `took_back` was stored.
If one of them, or the record itself, would drop its link, the record is restored alone.

**Who is told.**
Each vehicle has a list of recipients, the owner first.
Reading and writing it takes `edit`: who gets told is the managers' business.
An added account must be one the sharing settings let the caller reach (`Sharable`), because a reminder names the plate.
Anyone who already sees the vehicle passes.
Being on the list grants nothing.
Taking someone off withdraws their notices after the commit.

**The job.**
`ReminderJob` runs hourly and hands the round to `NotificationService`.

- One query finds the vehicles with a live reminder.
  Each is held and read again, one transaction each.
- The newest point goes to each recipient once per occurrence and due.
  The receipt is claimed first, and only a new receipt sends.
  So a missed day skips the points between, and a second run sends nothing.
- A receipt keeps the due it was sent for, and counts only for the due on its point's own axis: the counter for the counter points, the date for the rest.
  A take-back can return the reminder below an occurrence that rang, and a later close or skip can reach that occurrence again at another due.
  That due rings: the old receipt gives way.
  An undo closes at the due that rang, so it does not ring twice.
  A receipt from before the due was kept counts for any due.
- Sending waits for the commit, so a rollback cannot leave a notice without its receipt.
  A failed vehicle or send is logged and the round goes on.
  A failed send deletes its receipt, so the next run tries again.
- A notification stores parameters.
  `Notifier::prepare()` translates them in the reader's language when read, and drops a notice that no longer stands.
  Snoozing, dismissing, deleting or closing a reminder withdraws its notice.
- A laid-up vehicle is evaluated but sends nothing.
  A disposed one is not evaluated.
- An edit that moves a point lets it ring again (`NotificationService::rearm()`), on a deleted reminder too, and also where it moves the due a record above kept.
  When either due of a live reminder moves, each notice standing for it rings again too, whatever its point: the notifier drops it, as it no longer stands.

**The digest.**
After the notifications, `MailService` sends each recipient at most one mail a day, from 07:00 in their zone, for the vehicles whose `reminder_mail` falls that day and that have news.
No news, no mail.
Receipts are claimed under each vehicle's hold, and the mail goes after the commits, so no vehicle waits on the mail server.
A failed mail deletes its receipts.
Before it asks whether the day's mail went, a run claims the recipient (`MailService::CLAIMED`, under the row lock of `Db\HeldPreferences`), and gives the claim back when it ends, mailed or not.
A second run at once, such as the hourly job and `occ nextfleet:reminders --send`, finds the claim and skips the recipient, so the vehicle holds cannot split the day's news into two mails.
A claim stands for 15 minutes either side of the reader's clock (`CLAIM_LASTS`), as two runs read the time before they meet at the lock: one left by a run that died is taken over by the next run.
A check that outlasted its claim sends nothing once it finds the claim taken over; its points go with the next mail.

**The budget warning.**
Between the notifications and the digest, the job checks the budgets (`BudgetWarnings::sweep()`).

- A budget is held against the costs of its calendar year in the owner's zone: energy, maintenance and expenses, net or gross as the budget says (`BudgetWarnings::spent()`, through `CostService::total()`, which reads no counter).
  The loss of value does not count, and every author's costs count, whoever reads.
- Only the year it is now in the owner's zone is checked, asked before the vehicle is held, so a budget of another year takes no lock.
  A budget is read again under its vehicle's hold; a deleted or disposed vehicle is skipped, a laid-up one is not: its costs go on.
- The share told last is the budget's `warned`: 0, 80 or 100.
  A share above it is told once, the higher one only, and stored before the commit.
  The token stays, since `warned` is in no answer.
- The owner and the managers hear it (`VehicleAccess::holders()` of `edit`), in a notification that replaces the budget's last one and, unless the vehicle's `reminder_mail` is off, in a mail sent at once.
  It waits for no cadence: it comes twice a year at most.
- A send goes after the commit.
  A failed one is logged and not tried again, as the others have been told.
- An edit lowers `warned` to the share the new amount or net choice reaches (`BudgetWarnings::rearm()`), so a raise arms a share again.
  A cut lowers nothing.
  After the commit, the notice shows the share still reached, or goes; no mail, as that share was mailed (`BudgetWarnings::retell()`).
  A delete withdraws the notice, and the notifier drops one whose share the budget no longer stands at, or whose reader lost `costs`.
  Only an edit arms a share again: costs that fall, a voided expense say, leave `warned` as it is.

## Nextcloud integration

### Access

Every query runs through `VehicleAccess::may`.
Access means being the owner, or holding a row in `fleet_access` with a strong enough role ([ADR 0001](adr/0001-own-access-table.md)).
The strongest row wins, and no row narrows another.

| Operation | Roles | Covers |
|---|---|---|
| `view` | viewer, driver, manager | Read the vehicle and everything on it |
| `log` | driver, manager | Add an entry, change your own |
| `edit` | manager | The vehicle, reminders, recipients, its own documents, any entry; answer a booking; read the booking notice list |
| `delete` | manager | Delete any entry |
| `own` | the owner alone | Access; delete and restore the vehicle; whether the costs are shared, whether bookings need approval, and who hears of bookings |
| `costs` | manager; viewer and driver while `costs_shared` | Every amount, sum and price, and the mileage claim |
| `take_now` | manager; driver while a grant's `take_now` is true | *Take it now* without approval while the car is back by midnight ([booking approval](#booking-approval)) |

- A route about one vehicle asks `may`.
  A list asks `reachable`, one query instead of one per row.
- Without `costs`, a reader still sees the amounts they entered (`VehicleAccess::mayCost`).
  `CostsShown` takes the rest off each door: others' fill-up and record amounts null, others' expenses dropped, every sum null ([API](api.md#costs)).
- An Entry route asks `log`, then `VehicleGate::change`: `edit` or `delete`, or `log` alone for the caller's own Entry.
  A booking does the same with the booker in the author's place (`VehicleAccess::mayBooking`).
  A document takes the rule of the row it hangs on.
- The vehicle JSON carries `may`, and each timeline row its own `edit` and `delete`.
  The screen hides by these ([screens follow the role](ui.md#screens-follow-the-role)).
  The server still refuses on its own.
- **A grantee is someone a share could reach.**
  A user or group the instance has, never the owner, and one the sharing settings let the owner reach, read as core's own share checks read them.
  Anyone else is the same 400 as nobody.
- A grant that gives `log`, and a member joining a group that holds one, resets every client's sync (`GrantService::resync`): the vehicle may be held already, and the owner's partner list comes whole only to a client that starts over.
- A revoke takes off the recipients who no longer reach `view`.
  A member who leaves a group gets the same, through a queued job (`ForgetMemberJob`), so a group admin's click waits on no vehicle.
- A new grant notifies the grantee, or each group member through `GrantNoticeJob`.
  A revoke withdraws the notice.
- `…/access` is the caller's own view: their role, their groups, and who reads the vehicle, by display name.
  Leaving gives back a grant in the caller's own name.
  Through a group there is nothing to leave: a personal opt-out would be a weaker row beating a stronger one.
- A cancel by anyone but the booker notifies the booker, without naming who ([legal](legal.md)).
- Once a vehicle has any `fleet_access` row, revoked ones too, each row names who entered it (`EnteredBy`).

### Activity rows

NextFleet publishes Activity Rows to Nextcloud's Activity app, in `lib/Activity` ([ADR 0015](adr/0015-an-activity-row-holds-ids.md), the user's view in [Activity](user/activity.md)).

- **Each service publishes its own event**, after its transaction, beside the notices: `Publisher::publish()` defers to `AfterCommit`.
  A rolled-back write publishes nothing; a failed publish is logged and swallowed, as the write stands.
  Only a subject `Publisher` does not know throws: that is a bug in the caller.
  A retried create (`client_uuid`) publishes nothing.
  An Entry publishes from `record()`, not `add()`: an import calls `add()` for each row, and is one row with its count.
- **The readers are fixed at publish**: the `view` holders then, groups expanded, minus the actor; for a change the system made, when its job publishes it (below).
  An access row too ([ADR 0015](adr/0015-an-activity-row-holds-ids.md)).
  Another's Expense, and an import that made one, skips a reader without `costs` (`mayCost()`, as `parse` decides it): the Activity app would queue a mail for a skipped copy and send it with nothing in it.
  `VehicleAccess::viewers()` reads what each reader may from the vehicle's grants and its groups' members, so NextFleet asks no query per member.
  Nextcloud's `IGroup::getUsers()` still looks up each member it has not cached.
- **Nextcloud 32 writes all copies at once** (`bulkPublish`); on 31, `publish()` runs once per reader, and a failed copy costs the readers after it nothing.
  `method_exists` picks, so Psalm passes against the OCP of 31.
- **A row holds ids** and what the record cannot tell later: a booking's span then, an import's count, an access row's grantee and role, when a deleted Status was deleted.
  Its parameters name the actor too (`actor`), because the Activity app builds a mail from `activity_mq`, which has no author column.
  A change the system made, a request nobody answered or a booking whose booker lost `log`, has no `actor`.
- **A change the system made waits for a job** (`SystemRowJob`): in a request, Nextcloud makes the session user the author of a row with none, so an owner's revoke would name the owner on the lapse it caused.
  Cron runs the job with no session.
  The rows of one write and vehicle share one job (`publishBySystem()`): in AJAX and webcron mode each request runs one job, so a revoke that cancels 150 bookings would otherwise hold back every other job for 150 requests.
  A job's argument is split only where it would pass the 4000 characters of JSON that Nextcloud 31 takes, about 20 rows.
  The job stamps each row when it runs, not at the change: the stream pages by row id, so a row dated back with a higher id would fall between two pages.
  No system row's text shows the time of the change.
  Its readers are the `view` holders when the job runs (`viewersNow()`), looked up once for all its rows, each group's members read from the group backends (`IGroup::searchUsers()`): Nextcloud keeps a group's members for the life of the process, and a worker can live for hours.
- **`Provider::parse()` asks again on every read**, in the stream, the API and the mail.
  It throws `UnknownActivityException`, which the Activity app drops, when the vehicle is in the trash, the reader lost `view`, the record is deleted or voided, an import was undone, or the row is about another's Expense and the reader lacks `costs`.
  An import that made an Expense counts as one.
  The server keeps one provider per process, so what it looked up - the vehicle, the reader's rights, each record - serves one reader for at most a minute: a background worker mails for hours.
  The rights take the reader's groups from the group backends, once a minute (`groupIdsNow()`), past the group manager's cache, which lasts as long as the process: a member removed in a web request reads no row in a worker's next minute.
  The database backend asks each time; LDAP keeps its own cache, as it does for the whole server.
  It names the vehicle as a notice does (`VehicleWords`), with its uuid as the parameter's id (the row's object id stays the int id, [an accepted risk](security.md#accepted-risks)), a person by display name, and an `erased:` pseudonym, a gone account or a deleted group as a `highlight` parameter with no bubble.
  No such value is written into the rich subject: the Activity mail takes it as HTML and escapes only the parameters.
  A Take It Now row reads as a booking, since a check-out can be refused, until the booker checks the car out within five minutes of booking it while it is still Take It Now (`BookingService::tookAtOnce()`).
  Any other check-out publishes a "taken" row of its own, by the same rule: one by another, a later one, or one after a move or an approval ended Take It Now.
  So exactly one row of a Take It Now booking says "took".
  The mail asks for a PNG icon (`IManager::getRequirePNG()`), so `img/app-dark.png` stands beside the SVG; the provider looks up each icon's URL once.
- **Five types, one filter**, registered in `appinfo/info.xml`: Bookings, Entries, Reminders, Access and Vehicle status, under the group NextFleet.
  Each shows in the stream; mail is off until the reader turns it on, or on NC 31 until an admin's default does (from NC 32 the Activity app reads only the reader's own choice); push is never offered, as NextFleet's own notifications already are the push.
- **No row for** a change, a delete or a void: the stream tells what was made, and the entry shows what it is now.
  **No row for** the approvals of approval switched off, or a reminder's close, which the maintenance record's row covers.
  **No access row for** a group deleted, a member removed, a transfer, an erasure.
  Nobody did these by hand, or another row already tells them.
  A booking that approval switched off or one of these four cancels is a LAPSED row (`BookingService::tellLapsed()`).
- **A Status row tells a change of the present Status**, a backdated one too: set to the workshop, set to Defective, or Ready again.
  A switch is one row, for the Status it sets.
  It holds the Outage's uuid and is skipped while the Outage is deleted; `parse` never reads the note.
  Deleting the open Outage makes the vehicle Ready, so that is a row too, or the newest one left could name the Status before a switch.
  It keeps `deleted_at` and shows while that delete stands, so an undo takes it back.
  **No row for** a corrected or restored Outage, a deleted past one, a new day, or the end that `disposed` causes.
- With the Activity app off, the publisher looks up no reader and queues no job, and every write works as before.
- The erasure reaches these rows ([deleting and erasing](#deleting-and-erasing)).

### The other parts

| Concern | How |
|---|---|
| Push | Our hourly `TimedJob`, then `INotifier`. The Nextcloud app brings it to the phone. |
| Mail | `IMailer` and `IEMailTemplate` on the server's SMTP. A digest, not one mail per item. |
| Files | Papers stay in their owner's Files and are referenced by `file_id` only ([documents](#documents)). The app makes no folder. |
| Downloads | Through our controller, so access follows the vehicle, not the file. |
| Dashboard | `IAPIWidgetV2` over `ReminderService::due()`. Red and amber only: what needs you now. |
| Unified search | `IProvider`, vehicles only, by plate, display name, make or model. Searching trip text would put the access check where nobody tests it. |
| Settings | The personal settings page ([the inbox](#the-inbox)). |
| CLI | Thin `occ` commands, no SQL ([occ commands](admin/occ.md)). `vehicles`, `access` and `audit` read the mappers directly, so trashed vehicles show too. |

**No calendar.**
The public `OCP` API on Nextcloud 31 to 35 can create an event but not change or delete one.
A snoozed or completed reminder would leave an event that still rings.

## Documents

A paper is a Nextcloud file, attached by `file_id` from the file picker (`DocumentService`).
There is no upload path.

- **Who attaches.**
  Listing takes `view`.
  A paper on an Entry whose amounts are kept from the reader is not listed, synced or served (`CostsShown::showsPaper()`, [costs](api.md#costs)): a receipt shows the price.
  So is a receipt on the vehicle itself, where its costs are kept, and a receipt on a booking, except to its booker; the vehicle's other papers and a booking's photos stay, since drivers need them.
  To such a reader the paper is not there: removing or restoring it is a 404, not a 403.
  Attaching, removing and restoring take `log` plus the rule of the row the paper hangs on, or `edit` for the vehicle's own papers.
  A driver files the receipt of their own fill-up.
  The registration stays a manager's.
- **Only the attacher's own file.**
  The download serves the file to everyone who may view the vehicle and list the paper, so attaching is where the file's own access is checked.
  A shared file is refused: the download would outlive a revoked share.
  A group folder or external storage is refused: both name whoever asks as the owner (`OwnFiles::owns`).
- Nothing edits a document, so there is no token.
  A new kind means removing and attaching again.
  Removing soft-deletes the row and leaves the file alone.
- **The name follows the file.**
  It is looked up by id in the attacher's Files and cached five minutes (`OwnFiles::shown()`), because mounting the Files per paper made long lists slow.
  A file that left the attacher lists without a name and is never served from where it went.
- **The download** is outside `/api`, because it is a link.
  It checks the file live, sends it as an attachment with `nosniff`, and finds it through the attacher's `getUserFolder`: `getById` searches only the signed-in account's mounts.
- **On screen**, a paper is a paperclip on its row, never a timeline row of its own: a registration has no date to sort by.

## The inbox

A receipt photographed on the phone reaches an entry without the file picker.
The mobile app's auto-upload fills a folder, and the app lists what in it belongs to no vehicle yet (`InboxService`).

- **The folder is a preference**, `inbox_folder`, held by file id.
  It must be in the user's own Files: what lands in somebody else's folder is not theirs to attach.
- `GET /api/inbox` lists the folder's direct images and PDFs that no live paper references, newest first, 100 at most.
  Direct children only: a recursive walk over a large folder is a slow request.
- **The inbox only lists.**
  The app never moves, renames or deletes a file there.
  A receipt moved out of sight is one the user cannot find.

## Import

Another tool's CSV export becomes entries (`ImportService`).
The file is picked in Files and must be the caller's own (`OwnFiles`).
Importing takes `edit`, because it writes many entries at once.

- **It never creates a trip.**
  Neither format keeps a logbook a ruleset accepts, and trips made up from counters would be the invented trips that closing a Gap refuses to make.
- **The seam.**
  An importer (`IImporter`, [contributing](contributing.md)) places the columns, turns rows into proposals, and writes nothing.
  Neither format states VAT, so `vat_rate` is null.
- **Formats are evidence, not promises.**
  Each importer names where and when its headers were read.
  A header it cannot place is reported as ignored, never guessed.
- **Bounded.**
  `CsvReader` reads under the limits in [security](security.md#hostile-content).
  `Values` judges a decimal mark or a date order on the whole column.
- **The preview writes nothing and keeps nothing.**
  A table would need a migration, and a cache entry would be a second truth.
  The import sends the same body again with the file's `etag`, and the file is read again.
  A file that changed since is a 409.
- **What the vehicle says is not asked.**
  Money is in the vehicle's currency.
  A row in another is unreadable.
  A sign never stands for the euro by default.
- **Into the vehicle's units.**
  The user names the file's units, and each value converts once to the vehicle's (`Values::stored()`): in exact decimal digits through the unit table, rounded half up.
  A file in the vehicle's own units keeps every number as written.
  Hours and cubic metres of gas have no factor, so a row in another unit is unreadable (`unit`).
  Spritmonitor states CNG in kilograms; for LubeLogger the user names the gas unit, and a client that names none gets kilograms.
- **Duplicates** are live entries of the same kind on the same local day with the same counter, or the same amount.
- **One transaction under the hold.**
  Each row goes through its entry service's `add()`.
  A refused row stops the whole import.
  The Readings settle once at the end (`OdometerService::batch()`), because settling per row would be quadratic.
- **The answer is the import's identity:** the counts and every created entry.
  Undoing names that list, and nothing else records it.
  Sent again, it is answered, not imported ([retried creates](api.md#retried-creates)).
  Each entry's uuid is derived from the request and the row's place in the file, so a retry under the hold finds the rows its first try wrote (`ImportService::own()`); no cache takes part.
  An import commits whole, so those uuids are all free or all taken.
  When a row of them is deleted, no longer the caller's, or older than an hour, the request imports anew under the next set of derived uuids.
  The newest whole set answers, so restored rows of an older one never stand in for the import that landed last.
  The answer's counts follow those rows, so the toast counts what the undo takes back.
- **Stamped at the commit** (`BaseMapper::restamp()`).
  A long import would otherwise commit rows older than a sync that ran in between.
- **The undo** deletes the whole list or nothing.
  Each entry must be live, on this vehicle and entered by the caller, or the answer is 409.
  All failures get one answer, so a foreign uuid tells nothing.
  An undo sent again finds every entry deleted, the caller's, and answers as it did without writing (`ImportService::undone()`, [retried deletes](api.md#retried-deletes)).
- `occ nextfleet:import` builds the same request and runs it as the user it names.

Next: [Interface and languages](ui.md)
