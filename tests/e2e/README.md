<!--
  - SPDX-FileCopyrightText: 2026 Johannes Kolb
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# End-to-end tests

Playwright, one project per supported Nextcloud major, against the dev stack in `.docker/`. The
stack has to be up and `js/` built. See [development](../../docs/development.md#local-dev-environment)
for the two commands and for what to run where Chromium's system libraries are missing.

`accounts.js` makes the run's own account, which every spec signs in as
([development](../../docs/development.md#testing)). `demo-fleet.spec.js` and `units.spec.js` read
the fleet `occ nextfleet:seed admin --grant-to anna --grant-to ben` writes, so seed both instances
first: without a driver the vehicles in their own units have no handover to show. `units.spec.js`
also makes a `unitse2e-` account per test, with the locale `en_US`; its sheet left open across a
unit change is a `UNITS-OPEN-` vehicle of the run account's, driven by a `unitse2e-` account it
deletes afterwards. The other specs make their own
vehicles under a plate prefix each of them owns — `E2E-` for `m1-slice.spec.js`, `M2-E2E-` for
`m2-slice.spec.js`, and so on, `ROLES-` for `roles.spec.js`, which signs in as each role on a
vehicle — and delete what they find under it before they start. The prefixes are disjoint on
purpose: the files run at once. The demo fleet's `NF-` survives all of them, so they share an
instance. `pool.spec.js`, the newcomer's path through a pool car, keeps `POOL-` but deletes
nothing: its owner is an account it makes each run, so no earlier run's vehicle is in its fleet.
`status.spec.js` (`STATUS-`, accounts `statuse2e-`) ends with the newcomer's path through a visit
to the workshop, on a desktop and on a phone.
`activity.spec.js` (`STREAM-`, accounts `streame2e-`) reads Nextcloud's Activity app. Nextcloud
ships it enabled, and the spec needs it so on every instance it runs against.

`app.js` holds what more than one file needs: signing in, the app's API from inside the page, and
the few locators every file reaches for. `server.js` and `job.php` run the reminder job at a moved
clock inside the container ([development](../../docs/development.md#local-dev-environment)).
`age.php` backdates a vehicle, so it counts as one from before vehicles named their units.
