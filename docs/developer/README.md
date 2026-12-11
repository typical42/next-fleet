# Developer guide

For people who change the code.
Start a dev server, run the checks, find your way in the code, and send a change.
Then follow the reading path at the end.

## Read first

1. [CONTEXT.md](../../CONTEXT.md): the glossary.
   Code, screens and docs use these words and no others.
2. [plan.md](../../plan.md): the purpose of the app and its milestones.
3. [adr/](../adr/): the decisions that are hard to reverse.
   Where a document and an ADR disagree, the ADR wins.

## Start a development server

You need PHP 8.1+ with Composer, Node.js 22.22+ or 24+, and Docker with Compose.

1. Install and build:

   ```bash
   composer install
   npm ci
   npm run build
   ```

2. Start Nextcloud 35 and 31:

   ```bash
   docker compose -f .docker/compose.yml up -d
   ```

3. Enable the app and add the demo fleet, on `app` (NC 35) and `app31` (NC 31):

   ```bash
   docker compose -f .docker/compose.yml exec -u www-data app php occ app:enable nextfleet
   docker compose -f .docker/compose.yml exec -u www-data app php occ nextfleet:seed admin
   docker compose -f .docker/compose.yml exec -u www-data app31 php occ app:enable nextfleet
   docker compose -f .docker/compose.yml exec -u www-data app31 php occ nextfleet:seed admin
   ```

4. Open <http://localhost:8080> (NC 35) or <http://localhost:8081> (NC 31) and log in as `admin` with the password `admin`.

The servers run your working copy.
A PHP change shows on reload, after up to a minute.
`npm run watch` rebuilds the frontend on save.
Mailpit shows the sent mail at <http://localhost:8025>.
[Local dev environment](../development.md#local-dev-environment) explains the stack.

## Run the checks

| Command | Checks | Where |
|---|---|---|
| `composer test` | PHP unit tests | Host |
| `composer lint` | Code style and Psalm | Host |
| `npm test` | Frontend unit tests (Vitest) | Host |
| `npm run lint` | ESLint, Stylelint, TypeScript | Host |
| `phpunit -c phpunit.integration.xml` | PHP against a real Nextcloud and database | Container |
| `phpunit -c phpunit.api.xml` | The OCS API over HTTP | Container |
| `npm run test:e2e:docker` | Playwright in a browser, on both servers | Host, with Docker |
| `npm run docs:diagrams` | Every Mermaid diagram under `docs/` renders | Host, with Docker |

> [!WARNING]
> Run the integration tests only on a development server.
> They drop the app's tables.

[Testing](../development.md#testing) explains each layer and the CI jobs.

## Where the code is

| Folder | Holds |
|---|---|
| `lib/Controller/` | The routes of the web UI and the OCS API. Thin: they call a service. |
| `lib/Service/` | The rules. Every write goes through a service. One folder per area ([services by area](../design/components.md#services-by-area)). |
| `lib/Db/` | Entities and mappers, one per table. |
| `lib/Migration/` | Database migrations. Never change one after a release. |
| `lib/Jurisdiction/` | Country rules: logbook, inspection, rates, reports. |
| `lib/Import/` | The CSV importers. |
| `lib/Command/` | The `occ` commands. |
| `src/` | The Vue 3 frontend. |
| `l10n/` | English, German informal (`de`) and formal (`de_DE`). |
| `tests/` | PHPUnit, Vitest helpers, Playwright (`tests/e2e/`). |
| `tools/` | Packaging, the upgrade check, screenshots. |

## Send a change

Changes come as merge requests.
There is no plugin system ([contributing](../contributing.md)).
Each merge request:

- has a test that fails without the change,
- passes every check above,
- updates the docs and `CHANGELOG.md` in the same request, the user manual included,
- adds each new UI text to all translation files,
- runs `composer openapi` after a change in `lib/Controller/` and commits `openapi.json`,
- gives a new feature its OCS route next to the internal one, and only adds to API v1 ([ADR 0009](../adr/0009-the-ocs-api-v1-is-the-public-contract.md)),
- adds a new table that names an account to `AccountTables`, so the erasure and the personal data export reach it ([deleting and erasing](../architecture.md#deleting-and-erasing)),
- adds a new table with a `vehicle_id` to `VehicleTables`, and says how sync hands out its rows ([sync](../api.md#sync)),
- names each AI tool that helped ([AI assistance](../contributing.md#ai-assistance)).

Report a security problem privately, as [SECURITY.md](../../SECURITY.md) says.

## The reading path

Read these in order: the map first, then the rules.
Each one ends with a link to the next.
Between Components and Architecture the links follow the design pages: Domain, Data model, Flows and Lifecycles.

1. [Components](../design/components.md): which part calls which, and one request through all of them.
2. [Flows](../design/flows.md): the key requests and jobs, step by step.
3. [Architecture](../architecture.md): layers, data model, the counter rules, the figures, reminders, access.
4. [Interface and languages](../ui.md): the screens and the rules for English and German.
5. [The OCS API](../api.md): what a client is built against.
6. [Security](../security.md): the threat model and its rules.
7. [Licensing and legal](../legal.md): the licence, trademarks and data protection.
8. [Contributing](../contributing.md): how to add a country, an importer or a report.
9. [Development](../development.md): testing, CI, the dev stack and the release.
10. The other [design diagrams](../design/README.md) and the [decision records](../adr/).

To follow one trip through the code:
`src/components/EntrySheet.vue` → `src/store/index.js` → `src/services/api.js`,
then `lib/Controller/TripController.php` → `lib/Service/Entries/TripService.php`,
which writes the trip, and `lib/Service/Entries/OdometerService.php`, which writes its Reading.

The [features](../features.md) page holds the prior art.
The [issues](https://github.com/typical42/next-fleet/issues) hold what is not built yet.

Next: [Components](../design/components.md)
