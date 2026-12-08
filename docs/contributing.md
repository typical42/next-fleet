# Contributing a country, an importer, a report

New country rules, import formats and report layouts arrive like everything else: fork, add a directory, open a merge request, get it reviewed.
There is **no plugin system, no registry and no extra app to install**.

That is on purpose:

- No plugin API to keep stable forever.
  The one versioned contract is the [OCS API](api.md), for clients outside the app.
- Third-party code inside the app would run under our name and our release signature.
  A merge request is reviewed first.
- **The price: we maintain every country we merge** ([what a country owes us](#what-a-country-owes-us)).

## Still one directory per country

No `if ($country === 'de')` across the code.
The seams stay, as internal interfaces:

| Seam | Interface | First implementation |
|---|---|---|
| Jurisdiction profile | `IJurisdiction`: key, name, currency, and the parts below. No unit. | `de`, `generic` |
| Logbook ruleset | `ILogbookRules`: required fields per category, lock delay, retention, source URL | German Fahrtenbuch ([Logbook mode](architecture.md#logbook-mode)) |
| Inspection | `IInspectionScheme`: the inspection as a reminder template, by vehicle type | HU/AU |
| Rates | `IRateProvider`: mileage rate and the distance it pays for, VAT, emission factors, **each valid from a date** | German rates |
| Reports | `IReportRenderer`, `IClaimRenderer`: printable HTML ([ADR 0005](adr/0005-no-pdf-library.md)) | Fahrtenbuch, mileage claim, generic logbook |
| Importer | `IImporter` in `lib/Import/` | LubeLogger, Spritmonitor |
| Service templates | `IServiceTemplates`: intervals by market, distances in km. No law sets them, so no country owns them. | Oil, brake fluid, tyres |

A country is `lib/Jurisdiction/<Cc>/` plus one line in `Jurisdictions::PROFILES`.
An inspection due by a month's end, as a sticker names it, also adds its template key to `Jurisdictions::MONTH_END`.
Its key is its ISO 3166 code in lower case, so a user whose locale names that region gets it for a new vehicle.
A language spoken in that country above all others may add a line to `Jurisdictions::LANGUAGES`, for a locale without a region.
Reviewing it means reading one directory.
Removing it means deleting that directory and its line.
A key nobody wrote resolves to `generic`, so a vehicle of a country a later release dropped still opens.

Germany fills every seam.
A new country fills only what its rules need.
A missing seam answers null, and the core asks the vehicle's jurisdiction, never the class.

**`generic` is the other profile.**
No currency, no ruleset, no inspection, no rates, but a plain logbook in the reader's language.
Every seam has to cope with a country that answers "I don't know", and `generic` is the test that it does.
That is why a report that needs a rate is *unavailable* rather than zero.

## Rules that keep the seam honest

- **The core knows no country.**
  If the core needs a German fact, an interface is missing it.
  That is a review comment, not a workaround.
- **Rates are versioned by date, always.**
  A 2024 claim uses the 2024 rate: `IRateProvider::vatRateAt($when)` and its siblings, never a constant.
  The one exception is the grid average, which is published years late: it is the newest figure with its year shown.
- **A measured value keeps its unit** ([ADR 0014](adr/0014-a-measured-value-keeps-its-unit.md)).
  The vehicle names its units, and no country profile states one.
  A rate names the unit it counts in, and the core converts.
  Cents and UTC stay the same for every vehicle.
- **The country is per vehicle**, not per instance.
  A fleet crosses borders.
- **Rules return findings, not exceptions.**
  "This trip has no purpose and your country needs one": the record is still saved, flagged and fixable.
- **A country that needs a column adds a migration**, reviewed like any schema change.
  No JSON blob.

## What a country owes us

- A `CODEOWNERS` entry with a reachable maintainer, who answers when the law changes.
- A green run of the shared kit in `tests/Country/`, the same for every country.
- A source URL for every rate and deadline, linked, not quoted ([legal](legal.md)).
  "45p per mile" without a source is a number nobody can check in three years.
- A `Signed-off-by` on every commit (DCO).
- A country nobody maintains is marked experimental and later removed.
  A silent, wrong tax report is worse.

## The second country is a test

**A test profile is the honest test:** a rate per mile, and an inspection after three years.
It breaks every assumption that the first country hid in the code, before a second country ships.
It lives in `tests/Country/Neutral/`, not in `lib/`, and it carries no real country's name, so nobody reads it as that country's law.
Its currency is `XTS`, the ISO 4217 code for tests, and its sources are on `example.org`.
The kit prints each profile's pages for a vehicle in kilometres and one in miles.
A real second country ships when a maintainer signs up.

## AI assistance

You can use an AI tool.
[Nextcloud's AI policy](https://github.com/nextcloud/.github/blob/master/AI_POLICY.md) applies here:

- **Name the tool in each commit** with a trailer per tool and model: `Assisted-by: AGENT_NAME:MODEL_VERSION`, for example `Assisted-by: ClaudeCode:claude-sonnet-4-6`.
  Git, editors and static analysis need none.
- **Name it in the pull request.**
  The [template](../.github/pull_request_template.md) asks.
- **You are the author.**
  You explain, defend and change each line.
  "The AI wrote it" is no answer.
- **Write issues, descriptions and review comments yourself.**
  A tool may translate or fix spelling.
- **Check security yourself:** each dependency, access check and login path.
- **Only a person sends.**
  An AI tool opens no issue or pull request, writes no review and sends no security report.
  It never adds `Signed-off-by`.
- **Copy nothing the AGPL does not admit** ([legal](legal.md)).
- **Comments describe the code**, not how it was made.
  That goes in the commit message.
- **Test on a live Nextcloud**, at each place a user can reach the change.

Next: [Development](development.md)
