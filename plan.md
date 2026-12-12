# NextFleet — Plan

A Nextcloud app for keeping a vehicle logbook. Backend: Nextcloud DB, user system,
notifications, mail. Frontend: Nextcloud web UI. An Android client comes later, built against the
[OCS API](docs/api.md) over the same services.

## Documents

| Document | What is in it |
|---|---|
| [CONTEXT.md](CONTEXT.md) | The glossary. Read it first — the code, the UI and these docs use these words and no others |
| [docs/adr/](docs/adr/) | Decisions that are hard to reverse, each with its reasoning. Where a document and an ADR disagree, the ADR wins |
| [docs/architecture.md](docs/architecture.md) | Layers, data model, Logbook Mode, Nextcloud integration, the reminder engine, the maths |
| [docs/api.md](docs/api.md) | The OCS API a client is built against: signing in, answers, tokens, sync, what v1 promises |
| [docs/features.md](docs/features.md) | Prior art |
| [Issues](https://github.com/typical42/next-fleet/issues) | The backlog: what is not built yet |
| [docs/contributing.md](docs/contributing.md) | How someone adds a jurisdiction, an importer or a report — by merge request |
| [docs/ui.md](docs/ui.md) | Screens, the entry flow, English and German |
| [docs/security.md](docs/security.md) | Threat model, and the rules that follow from it |
| [docs/legal.md](docs/legal.md) | Licence, trademarks, data protection |
| [docs/development.md](docs/development.md) | Testing, CI, and the local WSL/Docker setup |
| [docs/user/](docs/user/README.md) | The user manual |
| [docs/admin/](docs/admin/README.md) | For an admin: install, upgrade, data and backups, the `occ` commands, troubleshooting |
| [docs/developer/](docs/developer/README.md) | The entry point for developers: dev server, checks, code layout, how to send a change |
| [design/](design/) | Mockups of the three screens |

## Who it is for

A freelancer first, and beside them a small firm in which one person runs up to about 10 vehicles
for several drivers ([ADR 0012](docs/adr/0012-nextfleet-also-serves-a-small-fleet.md)). The
private owner is already served by two Nextcloud apps.

That choice decides the rest of this document. The features that justify switching apps are the
tax-grade logbook, gap detection and the mileage claim. v1 deferred everything multi-driver, and
M6–M7 added what two or three people sharing the owner's car need.

## Scope

**In scope (v1 = M0–M5):** vehicles, odometer, trips, fuel and charging, maintenance records,
expenses, reminders by date or km with notification + mail, cost overview, CSV export,
HTML/print reports.

**Built after v1 (M6–M9), not released:** access for others with roles, bookings, handover
protocols, the receipt inbox, the OCS API, import from LubeLogger and Spritmonitor CSV exports.

**Later:** the Android client, and the rest of the backlog in the [issues](https://github.com/typical42/next-fleet/issues).

**Out of scope:** telematics/OBD hardware, GPS tracking, route planning, OCR of receipts, and every
fleet feature [ADR 0012](docs/adr/0012-nextfleet-also-serves-a-small-fleet.md) keeps out.

**Germany is the first jurisdiction, not the only one.** v1 ships `de` and a generic profile.
Every country-specific rule lives in one directory that someone else can add by merge request
([contributing](docs/contributing.md)). Units are not a country's: each vehicle names its own
([ADR 0014](docs/adr/0014-a-measured-value-keeps-its-unit.md)).

## Milestones

| # | Content | Done when |
|---|---|---|
| M0 | Repo skeleton, `info.xml`, l10n scaffold (en/de/de_DE), REUSE headers, CI ([matrix](docs/development.md#testing)), dev docker ([dev environment](docs/development.md#local-dev-environment)). **Gate: one frontend bundle builds and runs against NC 31 and NC 34** | App installs and shows an empty page on both ends of the supported range |
| M1 | One vertical slice first (migration → mapper → route → Vue), then vehicles, odometer readings, `fleet_access` and `VehicleAccess::may`, optimistic concurrency, jurisdiction defaulting, personal settings. **Three tables, not eleven** — a migration is easy to add and hard to withdraw | A vehicle can be created, its km updated, a stale write is rejected, and a foreign user is denied |
| M2 | Trips, derived odometer, timeline, filters, gap detection, Logbook Mode with the `de` ruleset (append-only + `fleet_audit`) | Adding a trip moves the vehicle's km; a voided locked trip survives in the export; the German rules sit in `lib/Jurisdiction/De/`, not scattered through services |
| M3 | Energy entries, maintenance records, expenses, VAT, and the [consumption and cost maths](docs/architecture.md#numbers-consumption-cost-emissions) | Per-vehicle cost per 100 km is correct, and a plug-in hybrid shows two consumption figures |
| M4 | Reminder engine, TimedJob, notifications, mail digest, recipients, HU/AU from the sticker, closing a reminder by maintenance record. No calendar (decision 16) | HU/AU due in 4 weeks reaches the phone |
| M5 | Documents, the Costs screen with a CO₂ estimate, CSV export, the mileage claim, a plain logbook for the generic jurisdiction, dashboard widget, search, QR sticker | Feature-complete v1 as 0.2.0, not released |
| M6 | Access: the owner grants a user or a group viewer, driver or manager; a driver logs their own entries; screens follow the caller's role | A partner or an employee logs trips in the owner's car and sees only what their role allows |
| M7 | The pool and the inbox: a grantee who may log books the vehicle, and the server refuses a second booking over it; check-out and check-in with the counter and the tank, the check-in prefilling the trip; who has the car on the overview; a receipt folder the mobile app's auto-upload fills, attached in two taps. No calendar (decision 16) | Two or three people share a car without phoning first, and a photographed receipt reaches its entry without the file picker |
| M8 | The OCS API under `/api/v1`, signed in with an app password; a `sync` delta endpoint with tombstones; a generated `openapi.json` checked in CI; API docs | An Android client can be built against it |
| M9 | Import: a LubeLogger or Spritmonitor CSV export picked from the caller's own Files, previewed with its columns, open questions, duplicates and unreadable rows, imported in one transaction through the entry services, undone as a whole; `occ nextfleet:import` for scripts. Never trips ([architecture](docs/architecture.md#import)) | Someone switching from LubeLogger or Spritmonitor brings their history along, and can take it back straight away |
| M10 | Release-ready, nothing released: the importers checked against their formats' sources, `source_uuid` on Readings and `estimate` on synced reminders, export, sync and import logged alike, M5's small gaps closed, a security review of M6–M9, the package installed fresh and over 0.2.0 by [`tools/upgrade-check.sh`](tools/upgrade-check.sh), every suite green on NC 31 and NC 34 in one pass, and the [release checklist](docs/development.md#release) | The maintainer only commits, signs, tags and uploads |
| M11 | Review fixes, nothing released: a security contact through GitHub's private vulnerability reporting; a linear, capped CSV reader; erasure pseudonyms no account can take; recipients that follow the sharing rules; bookings that keep an overdue car accounted for; papers served only from their attacher's own Files; names shown as typed; a contract test that catches narrowing; an upgrade check that proves every table and index; a first-release CHANGELOG and an executable [release checklist](docs/development.md#release) | 0.3.0 is round and safe to use |
| M12 | Round-two review fixes, nothing released: the trip audit follows the trip's period; late is decided at export; trip arithmetic and counter resets hold; a mileage claim the Finanzamt accepts; an erased owner's vehicles close and `occ nextfleet:transfer` hands a pool over; a personal data export; a bound on every input; reminders that ring again after an edit and survive a failed send; erasures and group revokes that finish; retried creates that do not duplicate; migration 7's indexes and bounded queries; no `IN` list over 1 000, tried on Oracle; Node 24 and a stricter CI; the UX review's wording | 0.3.1, the first release, is round and safe to use |
| M13 | Loose ends, nothing released: a file deleted straight after its download, guarded by the API suite; Oracle green on five fresh stacks, its API suite and an upgrade check from 0.2.0; the personal data export tried on a real *user_migration* and tested weekly; a cron runner for NC 31's dev server | 0.3.1 goes out with no known open question |
| M14 | Admin commands, nothing released: `occ nextfleet:` vehicles, check, recompute, access, audit, pending, reminders, mail-test and restore, each a thin shell over a service, and [docs/admin/](docs/admin/README.md) on where the data lives and what keeps it safe | An admin finds, checks, repairs and undoes without SQL |
| M15 | Nextcloud's [AI policy](https://github.com/nextcloud/.github/blob/master/AI_POLICY.md), nothing released: comments that document the code and not the process behind it; helpers copied in several places shared once; flawed patterns fixed where they recurred; a test for what no suite ran; a licence check for every dependency the app ships; the disclosure in the README, the contributing guide and a pull request template; [`tools/release.sh`](tools/release.sh) for the release steps up to the upload | The release waits only for the app certificate |
| M35 | Units ([#43](https://github.com/typical42/next-fleet/issues/43)): each vehicle keeps its values in the units they were measured in, defaulted from the owner's Nextcloud locale, and the Jurisdiction keeps the law only ([plan](#m35--units)) | A user with the locale `en_US` creates a vehicle and gets miles, US gallons, mpg and USD without choosing; five seeded vehicles (US, UK, Canada, Japan, a German vehicle in miles) show only their own units on every screen; every value comes back as entered; an upgrade from 1.0.0 changes no value; the owner relabels or converts with a preview and an undo |
| Next | Not planned yet: the [issues](https://github.com/typical42/next-fleet/issues) no milestone has claimed | — |

**M0–M15 are built, and none is released.** M0–M5 are 0.2.0, M6–M11 are 0.3.0, M12 to M15 are
0.3.1.
0.3.1 is the first release; neither 0.2.0 nor 0.3.0 goes out alone
([release](docs/development.md#release), step 2).

**v1 is 0.2.0, and it is not released for now** (decided 2026-09-30). M5 is v1 by scope; the
version tracks maturity, and a first release has none yet, so it stays on the 0.x line. Until a
release, later milestones collect under the CHANGELOG's open section — `## 0.3.1 — not released`
since M12's migration raised the version, because Nextcloud runs a migration only after a rise.

**M5 is v1 by scope, and M6 builds on it.** Maintenance records sit in M3 rather than M5 because
they write odometer readings and close reminders — building the reminder engine against a record
type that does not exist yet is the wrong order.

## M35 — Units

Issue [#43](https://github.com/typical42/next-fleet/issues/43), for 1.1.0, in one branch.
[ADR 0014](docs/adr/0014-a-measured-value-keeps-its-unit.md) holds the decision and its reasons.
This section holds what the ADR does not: the details that were decided on 2026-12-04, the order of the work, and what stays out.

### The units of a vehicle

| Field | Values | Stored values in it |
|---|---|---|
| `odo_unit` | `km`, `mi`, `h` | Readings, trip distances, reminder points and intervals, a maintenance record's due, a handover's counters, in whole units |
| `volume_unit` | `l`, `us_gal`, `uk_gal` | A liquid fill-up's `amount` and the tank capacity in thousandths, `unit_price` in tenths of a cent per one |
| `gas_unit` | `kg`, `m3`, `gge` | A CNG fill-up's `amount` in thousandths, `unit_price` in tenths of a cent per one |
| `consumption_unit` | `l_100km`, `km_l`, `mpg_us`, `mpg_uk` | Nothing: it is a display choice |

- Each unit freezes on its own, with its first value, deleted ones included: the refusal is `unit_in_use`.
  Any stored counter value freezes the counter unit, so a reminder before the first Reading does too.
- Electricity stays in watt-hours, and its consumption is kWh per 100 of the counter unit.
- A counter of hours has no consumption unit: its consumption stays per hour.
  The second counter, hours, is allowed beside `mi` as beside `km`.
- CNG consumption is the gas unit per 100 of the counter unit.
  CO₂ is worked out for `kg` and `gge`, which are masses, and is unavailable for `m3`.
  `de` counts 2620 g per kilogram, an estimate from the UBA source it cites for every fuel ([architecture](docs/architecture.md#numbers-consumption-cost-emissions)).
- The tank measures liquids only, so a vehicle with no liquid energy is not asked for one.
- New CSV columns (`volume_unit`, `gas_unit`) go at the end of the row, so a reader that goes by position still finds each column.
- An imperial mpg reads `UK mpg` in every language, British English too: one word per unit for every reader.
- A service template keeps its intervals in km; a vehicle in miles gets them converted and rounded half up to a hundred.

### Defaults

- The region of the owner's locale, as Nextcloud resolves it, gives the units, the currency and the Jurisdiction.
  The table is generated from CLDR's `units.xml`; its `liter-per-kilometer` regions take `km_l`.
- A locale without a region counts as Germany for the language German.
  Any other gives metric units, `generic` and no currency.
- The region `DE` gives the Jurisdiction `de`; every other region gives `generic`.
- `gas_unit` defaults to `kg` in every region, because CLDR has no data for it.
- A Jurisdiction that states a currency wins over the region's.
- Personal settings show the defaults beside Country, and a stored choice wins over the locale.

### German papers for a vehicle in miles

The Fahrtenbuch and the mileage claim keep the Readings and distances in miles, as read.
Each trip also shows its kilometres, converted alone and rounded half up to a whole kilometre.
The claim values these kilometres.
Both papers carry a note that names the factor.

### Statistics and Partners

One control with two options, saved per user.
"My units" converts every worked-out figure to the reader's default units, and is the default.
"Each vehicle's units" shows one section per unit and no total across them.
A counter of hours stays its own section in both.
The Partners page follows the same choice.
The API takes `units=mine`; without it each figure stays in its vehicle's units, as v1 answered before.

### The unit change

An upgrade changes one thing: a CNG fill-up, which was labelled litres, is labelled kilograms, with its number unchanged.
Every other value and unit stays, so no screen of an existing vehicle changes.
A user who wanted other units before 1.1.0 has typed them into the metric fields, or has converted by hand.
The app cannot know which, so it asks, and it helps in four steps.

1. **The hint.**
   A vehicle created before 1.1.0 whose units differ from its owner's defaults shows one hint to the owner on its own page, with "Change units" and "Keep".
   "Keep" dismisses it for this vehicle for good.
2. **The question,** once for each unit that changes.
   "The numbers are already miles" relabels: no value changes.
   "The numbers are kilometres" converts each value once.
   A coarser unit moves a value: a converted Reading by up to 0.8 km.
3. **The preview.**
   It shows the last Reading, the last fill-up and the tank before and after, and how many values change.
   It lists each trip whose converted distance no longer fits its Readings.
4. **The change,** in one transaction: every stored counter value, amounts, unit prices and the tank capacity, deleted rows too.
   A total in cents never changes.
   A converted trip takes its distance from its converted Readings where it has both.
   Each changed row gets an audit row with the value before and after, and a new token.
   The undo reads the audit rows back, and it is offered until the next entry is written.
   A converted reminder's receipts follow its due, so nothing is sent twice.

Any unit changes to any other of its kind.
Only the owner changes units, and `occ nextfleet:units` does the same for an admin.
Under Logbook Mode the conversion is refused and only the relabel is offered.
So is a conversion of the counter when a trip set off in a period the mode was on.
A relabel there writes one dated line into the logbook and its print: "Units changed from km to mi".
The export does not show it as a late change.

### Money

A currency without a minor unit, such as the yen, shows and takes no decimals.
A currency with three decimals, such as the Kuwaiti dinar, is read with three and stored with two, rounded half up.
The field shows the amount that is saved before the user saves.

### Order of work

1. A vehicle counts miles: the migration, the unit table, the freeze.
2. A vehicle fills up in gallons.
3. Consumption in the vehicle's unit.
4. CNG by its own unit.
5. Defaults from the locale.
6. The Jurisdiction keeps the law only, and the country kit gets its test profile.
7. German papers for a vehicle in miles.
8. Reminders, notifications and mails.
9. Statistics and the Partners page.
10. Import converts to the vehicle's unit.
11. The unit change.
12. Money without cents.
13. Five vehicles prove it: US, UK, Canada, Japan, and a German vehicle in miles.
14. Docs and pictures.
15. The close.

### What stays out

- Tenths of a mile or a kilometre, and the third decimal of a currency: both change how every value is stored, which is an API v2.
- Hydrogen as an energy.
- A second tank capacity for a vehicle with petrol and CNG.
- A shipped Jurisdiction for the US, the UK or any other country.
- A conversion of a vehicle under Logbook Mode.
- A choice between kWh per 100 mi and mi per kWh.
- A unit per reader on any screen but Statistics and Partners.
- Any conversion between currencies.

The first three wait in the [issues](https://github.com/typical42/next-fleet/issues).

### What can go wrong

- **A fixed unit that nobody finds.**
  A grep does not catch every "km" in a sentence; the five vehicles of step 13 are the guard.
- **A fill-up in a foreign unit.**
  A US car filled in Canada gets litres on the receipt.
  The owner converts by hand, as for a receipt in a foreign currency today.
- **A new default for some users.**
  Today every new vehicle is `de`.
  A user with another language and no region gets `generic`.
- **CLDR changes.**
  A new CLDR version can change a default.
  It changes new vehicles only, because a vehicle keeps its units.
- **A client that reads every counter as kilometres.**
  API v1 now states amounts in the vehicle's units.
  No client is released yet.

## Decisions taken

Dated 2026-09-03, revised 2026-09-04, 2026-09-23, 2026-10-02, 2026-10-10 and 2026-10-25. Where an ADR exists it carries the reasoning; this list is
the index.

**Shape of the product**

1. **Freelancers first, and a small fleet beside them** —
   [ADR 0012](docs/adr/0012-nextfleet-also-serves-a-small-fleet.md).
2. **Nextcloud 31–35.** Covers older installs; we pay for it with Vue compatibility shims and with
   the M0 gate above, which is where that price becomes visible. `@nextcloud/vue` 9 spans the
   range, so the 31 floor held. NC 35's own APIs (attribute-based occ commands, the typed query
   builder, the `OCP\DB\Schema` types) wait until the floor reaches 35. 31 and 32 are end of life,
   so raising the floor, and dropping the Vue shims it costs, is the next decision about the range.
3. **Logbook Mode in v1 (M2).** Immutability is a property of the data model — an audit trail added
   later cannot reconstruct history that was never recorded.
4. **No plugin system; jurisdictions arrive as merge requests**
   ([contributing](docs/contributing.md)). One directory each, the core knows none of them, review
   is the gate.
5. **The OCS API v1 is the public contract** —
   [ADR 0009](docs/adr/0009-the-ocs-api-v1-is-the-public-contract.md). Two
   doors, one rule: the web UI keeps its internal routes, and both call the same services.
6. **Reports are HTML with a print stylesheet** — [ADR 0005](docs/adr/0005-no-pdf-library.md).

**Data**

7. **Access is our own table, checked in one place** —
   [ADR 0001](docs/adr/0001-own-access-table.md). The *Access* section of the Edit vehicle
   sheet (M6) is its screen.
8. **`uuid`, `updated_at`, `deleted_at`, `created_by` on every table**
   ([data model](docs/architecture.md#data-model)). `uuid` is identity, `updated_at` powers
   optimistic concurrency and sync, `deleted_at` gives undo and gives GDPR erasure
   something explicit to purge.
9. **Odometer readings are ordered by date, and a lower value is a flag, not an error**
   ([odometer rules](docs/architecture.md#odometer-rules)).
10. **Observed readings beat derived ones** ([odometer rules](docs/architecture.md#odometer-rules)).
    A distance-only trip computes its reading from the preceding one and is marked as such.
11. **`value` carries km, miles or engine hours** ([data model](docs/architecture.md#data-model)). One
    nullable column now buys trailers, tractors and generators later.
12. **Time is a UTC instant plus its originating offset** —
    [ADR 0007](docs/adr/0007-time-is-an-instant-plus-an-offset.md).
13. **A measured value keeps its unit, and no cross-currency arithmetic** —
    [ADR 0014](docs/adr/0014-a-measured-value-keeps-its-unit.md). Cents and UTC in the database for
    every vehicle; a report that spans currencies shows sections, never a sum.

**Behaviour**

14. **Switching Logbook Mode on locks nothing retroactively** —
    [ADR 0003](docs/adr/0003-logbook-mode-does-not-lock-the-past.md). A delete under it voids the
    record rather than removing it.
15. **Gaps are closed one at a time, as private trips only**
    ([logbook mode](docs/architecture.md#logbook-mode)).
16. **No calendar** ([Nextcloud integration](docs/architecture.md#nextcloud-integration)). A
    reminder whose event cannot be changed or removed keeps ringing after it is done.
17. **Dismissing a reminder skips one occurrence; deleting it ends the recurrence**
    ([reminder engine](docs/architecture.md#reminder-engine)).
18. **A reminder recurs from the work actually done**, not from its planned due
    ([reminder engine](docs/architecture.md#reminder-engine), rule 4). An oil change done late
    moves the next one late too.
19. **File downloads are proxied through the app**
    ([Nextcloud integration](docs/architecture.md#nextcloud-integration)), and a document is
    resolved by `file_id`, never by path.
20. **Rates are time-versioned** ([contributing](docs/contributing.md)). A report for a past year
    uses that year's rate.
21. **Erasing a driver pseudonymises** —
    [ADR 0008](docs/adr/0008-erasing-a-driver-pseudonymises.md). Retention is opt-in and off by
    default ([data protection](docs/legal.md)).
22. **The vehicle type drives the rules; the EU registration codes are data** —
    [ADR 0010](docs/adr/0010-the-vehicle-type-drives-rules-the-eu-codes-are-data.md).

## Risks

- **Mail depends on server SMTP.** Not every instance has it. Notifications must stand alone, and
  do: each channel has its own receipts, so a refused mail leaves the notification sent
  ([reminder engine](docs/architecture.md#reminder-engine), rule 7).
- **App store compatibility churn.** Nextcloud majors break APIs twice a year; five supported
  majors is a deliberate cost, paid at M0 and again at every release.
- **Entry friction kills logbooks.** If adding a trip takes more than a few seconds, the data rots.
  Treat the [entry sheet](docs/ui.md#the-entry-sheet-in-detail) as a feature, not polish — and the
  QR sticker ([ui](docs/ui.md#the-qr-shortcut)) as its cheapest fix.
- **Retroactive entries are the norm, not the exception.** People log trips days later. Every figure
  must be date-ordered and recomputable from the records; nothing may be incremented in place
  ([data model](docs/architecture.md#data-model)).
- **Eight interfaces before two implementations.** They are internal seams now, not a promised API,
  so the cost of getting one wrong is a refactor rather than a breaking change. Only jurisdiction
  and, since M9, importer have two implementations; the rest earn their shape when a second one
  turns up.
- **We maintain every jurisdiction we merge.** One whose maintainer disappears becomes a wrong tax
  report with our name on it. `CODEOWNERS`, the country test kit, and the willingness to mark one
  experimental are the whole defence ([contributing](docs/contributing.md)).
- **A schema designed before one line of code.** The [data model](docs/architecture.md#data-model)
  was a design, not a migration plan: M1 shipped vehicles, odometer readings and access, and each
  later table arrived with the feature that needed it, thirteen by M7. A new one still waits for its
  feature. Columns written speculatively are columns nobody dares remove.
- **Scope.** The backlog is longer than a side project can finish. Whatever is cut, never the
  reminder engine. That is the one thing nothing else in
  [the prior art](docs/features.md#what-existing-tools-teach-us) offers.
