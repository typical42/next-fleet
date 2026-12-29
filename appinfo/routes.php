<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// `routes` are the web UI's; `ocs` is their public twin (docs/api.md).
return [
	'routes' => [
		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],

		// A vehicle is reached by its uuid; the plate is a label (CONTEXT.md).
		['name' => 'vehicle#index', 'url' => '/api/vehicles', 'verb' => 'GET'],
		['name' => 'vehicle#create', 'url' => '/api/vehicles', 'verb' => 'POST'],
		['name' => 'vehicle#show', 'url' => '/api/vehicles/{uuid}', 'verb' => 'GET'],
		['name' => 'vehicle#update', 'url' => '/api/vehicles/{uuid}', 'verb' => 'PUT'],
		['name' => 'vehicle#delete', 'url' => '/api/vehicles/{uuid}', 'verb' => 'DELETE'],
		// Undo, the only way out of the trash in v1 (docs/ui.md#the-entry-sheet-in-detail). Its own
		// verb and path: it writes whether there is a vehicle, not the vehicle.
		['name' => 'vehicle#restore', 'url' => '/api/vehicles/{uuid}/restore', 'verb' => 'POST'],
		// A frozen unit changed after all, by the owner (docs/architecture.md#the-unit-change). The
		// preview writes nothing, so it is a read; the undo takes back the newest change.
		['name' => 'unit#preview', 'url' => '/api/vehicles/{uuid}/units/preview', 'verb' => 'GET'],
		['name' => 'unit#change', 'url' => '/api/vehicles/{uuid}/units', 'verb' => 'POST'],
		['name' => 'unit#undo', 'url' => '/api/vehicles/{uuid}/units/undo', 'verb' => 'POST'],

		// A Reading belongs to a vehicle and is reached through it, so one access check covers
		// both (docs/adr/0001-own-access-table.md).
		['name' => 'odometer#index', 'url' => '/api/vehicles/{uuid}/readings', 'verb' => 'GET'],
		['name' => 'odometer#create', 'url' => '/api/vehicles/{uuid}/readings', 'verb' => 'POST'],
		// An Odometer Entry is edited, deleted and undone like any Entry. A Reading another Entry
		// wrote is not one: it follows that Entry (docs/architecture.md#odometer-rules, rule 5).
		['name' => 'odometer#update', 'url' => '/api/vehicles/{uuid}/readings/{reading}', 'verb' => 'PUT'],
		['name' => 'odometer#delete', 'url' => '/api/vehicles/{uuid}/readings/{reading}', 'verb' => 'DELETE'],
		['name' => 'odometer#restore', 'url' => '/api/vehicles/{uuid}/readings/{reading}/restore', 'verb' => 'POST'],
		// The answer "the counter was replaced" to any Reading in question, whichever Entry wrote
		// it (docs/architecture.md#odometer-rules, rule 3).
		['name' => 'odometer#reset', 'url' => '/api/vehicles/{uuid}/readings/{reading}/reset', 'verb' => 'POST'],

		// A Trip is reached the same way, and writes the one Reading it left on the counter
		// (docs/architecture.md#odometer-rules).
		['name' => 'trip#create', 'url' => '/api/vehicles/{uuid}/trips', 'verb' => 'POST'],
		// What the sheet completes route, purpose and partner from
		// (docs/ui.md#the-entry-sheet-in-detail).
		['name' => 'trip#prefill', 'url' => '/api/vehicles/{uuid}/trips/prefill', 'verb' => 'GET'],
		['name' => 'trip#update', 'url' => '/api/vehicles/{uuid}/trips/{trip}', 'verb' => 'PUT'],
		// A delete voids under Logbook Mode (docs/architecture.md#logbook-mode); undo has its own verb
		// and path: it writes whether there is a trip, not the trip.
		['name' => 'trip#delete', 'url' => '/api/vehicles/{uuid}/trips/{trip}', 'verb' => 'DELETE'],
		['name' => 'trip#restore', 'url' => '/api/vehicles/{uuid}/trips/{trip}/restore', 'verb' => 'POST'],

		// A fill-up is reached the same way, and writes a Reading per counter it was given
		// (docs/architecture.md#odometer-rules).
		['name' => 'energy#create', 'url' => '/api/vehicles/{uuid}/energy', 'verb' => 'POST'],
		// What the sheet prefills a fill-up with: the VAT rate on its day, and this vehicle's
		// stations with their last price (docs/ui.md#the-entry-sheet-in-detail).
		['name' => 'energy#prefill', 'url' => '/api/vehicles/{uuid}/energy/prefill', 'verb' => 'GET'],
		// Edit, delete and undo as a trip's, with its Readings following it - but a delete is a
		// soft delete under Logbook Mode too, since the mode covers trips only. Not `{energy}`:
		// that is a field of the body, and the body's value would win (tests/Unit/RoutesTest.php).
		['name' => 'energy#update', 'url' => '/api/vehicles/{uuid}/energy/{fillUp}', 'verb' => 'PUT'],
		['name' => 'energy#delete', 'url' => '/api/vehicles/{uuid}/energy/{fillUp}', 'verb' => 'DELETE'],
		['name' => 'energy#restore', 'url' => '/api/vehicles/{uuid}/energy/{fillUp}/restore', 'verb' => 'POST'],
		// A Maintenance Record, with the counter rules of a fill-up; its prefill is the VAT rate
		// and the vendors this vehicle has used.
		['name' => 'maintenance#create', 'url' => '/api/vehicles/{uuid}/maintenance', 'verb' => 'POST'],
		['name' => 'maintenance#prefill', 'url' => '/api/vehicles/{uuid}/maintenance/prefill', 'verb' => 'GET'],
		['name' => 'maintenance#update', 'url' => '/api/vehicles/{uuid}/maintenance/{record}', 'verb' => 'PUT'],
		['name' => 'maintenance#delete', 'url' => '/api/vehicles/{uuid}/maintenance/{record}', 'verb' => 'DELETE'],
		['name' => 'maintenance#restore', 'url' => '/api/vehicles/{uuid}/maintenance/{record}/restore', 'verb' => 'POST'],
		// An Expense knows no counter, so it writes no Reading; its prefill is the VAT rate alone.
		['name' => 'expense#create', 'url' => '/api/vehicles/{uuid}/expenses', 'verb' => 'POST'],
		['name' => 'expense#prefill', 'url' => '/api/vehicles/{uuid}/expenses/prefill', 'verb' => 'GET'],
		['name' => 'expense#update', 'url' => '/api/vehicles/{uuid}/expenses/{expense}', 'verb' => 'PUT'],
		['name' => 'expense#delete', 'url' => '/api/vehicles/{uuid}/expenses/{expense}', 'verb' => 'DELETE'],
		['name' => 'expense#restore', 'url' => '/api/vehicles/{uuid}/expenses/{expense}/restore', 'verb' => 'POST'],
		// A Reminder is not an Entry - nothing happened yet - but it is reached the same way. Its
		// state is the engine's (docs/architecture.md#reminder-engine), so an edit cannot set it.
		['name' => 'reminder#index', 'url' => '/api/vehicles/{uuid}/reminders', 'verb' => 'GET'],
		// The overview's: every visible vehicle's in one read, rather than one read per vehicle.
		['name' => 'reminder#fleet', 'url' => '/api/reminders', 'verb' => 'GET'],
		['name' => 'reminder#create', 'url' => '/api/vehicles/{uuid}/reminders', 'verb' => 'POST'],
		// Beside the collection rather than below it, so no reminder uuid can ever read as a word.
		['name' => 'reminder#templates', 'url' => '/api/vehicles/{uuid}/reminder-templates', 'verb' => 'GET'],
		['name' => 'reminder#update', 'url' => '/api/vehicles/{uuid}/reminders/{reminder}', 'verb' => 'PUT'],
		['name' => 'reminder#delete', 'url' => '/api/vehicles/{uuid}/reminders/{reminder}', 'verb' => 'DELETE'],
		['name' => 'reminder#restore', 'url' => '/api/vehicles/{uuid}/reminders/{reminder}/restore', 'verb' => 'POST'],
		['name' => 'reminder#snooze', 'url' => '/api/vehicles/{uuid}/reminders/{reminder}/snooze', 'verb' => 'POST'],
		['name' => 'reminder#dismiss', 'url' => '/api/vehicles/{uuid}/reminders/{reminder}/dismiss', 'verb' => 'POST'],
		// Who the reminders go to. A recipient is named by their account, which is what the list
		// holds; not `{user_id}`, the field an add sends (tests/Unit/RoutesTest.php).
		['name' => 'recipient#index', 'url' => '/api/vehicles/{uuid}/recipients', 'verb' => 'GET'],
		['name' => 'recipient#create', 'url' => '/api/vehicles/{uuid}/recipients', 'verb' => 'POST'],
		['name' => 'recipient#delete', 'url' => '/api/vehicles/{uuid}/recipients/{recipient}', 'verb' => 'DELETE'],
		// Who hears of the bookings: an account or a group, named by its type and its name. A group
		// id may hold a slash, so the name is the rest of the path.
		['name' => 'bookingRecipient#index', 'url' => '/api/vehicles/{uuid}/booking-recipients', 'verb' => 'GET'],
		['name' => 'bookingRecipient#create', 'url' => '/api/vehicles/{uuid}/booking-recipients', 'verb' => 'POST'],
		['name' => 'bookingRecipient#delete', 'url' => '/api/vehicles/{uuid}/booking-recipients/{type}/{recipient}', 'verb' => 'DELETE', 'requirements' => ['recipient' => '.+']],

		// Who else may use the vehicle, and in which role - the owner's alone to read and write
		// (CONTEXT.md, Vehicle Access). A grant is named by its uuid, since a user and a group may
		// share a name; not `{grantee}`, the field a grant sends (tests/Unit/RoutesTest.php).
		['name' => 'grant#index', 'url' => '/api/vehicles/{uuid}/grants', 'verb' => 'GET'],
		['name' => 'grant#create', 'url' => '/api/vehicles/{uuid}/grants', 'verb' => 'POST'],
		['name' => 'grant#update', 'url' => '/api/vehicles/{uuid}/grants/{grant}', 'verb' => 'PUT'],
		['name' => 'grant#delete', 'url' => '/api/vehicles/{uuid}/grants/{grant}', 'verb' => 'DELETE'],
		// The caller's own access: what they hold, and leaving their grant. Its own path, since
		// `…/grants/mine` would be a grant's uuid to the route above.
		['name' => 'grant#held', 'url' => '/api/vehicles/{uuid}/access', 'verb' => 'GET'],
		['name' => 'grant#leave', 'url' => '/api/vehicles/{uuid}/access', 'verb' => 'DELETE'],

		// A vehicle's papers. Attaching names a file the user picked in Files, so there is no upload;
		// not `{file_id}`, the field an attach sends (tests/Unit/RoutesTest.php).
		['name' => 'document#index', 'url' => '/api/vehicles/{uuid}/documents', 'verb' => 'GET'],
		['name' => 'document#create', 'url' => '/api/vehicles/{uuid}/documents', 'verb' => 'POST'],
		['name' => 'document#delete', 'url' => '/api/vehicles/{uuid}/documents/{document}', 'verb' => 'DELETE'],
		['name' => 'document#restore', 'url' => '/api/vehicles/{uuid}/documents/{document}/restore', 'verb' => 'POST'],

		// Another tool's export, from a file picked in Files as a paper is. The preview is a POST
		// that writes nothing, since its answers ride in a body (docs/architecture.md#import).
		['name' => 'import#preview', 'url' => '/api/vehicles/{uuid}/import/preview', 'verb' => 'POST'],
		['name' => 'import#import', 'url' => '/api/vehicles/{uuid}/import', 'verb' => 'POST'],
		// A POST, not a DELETE: it names many entries in a body (docs/architecture.md#import).
		['name' => 'import#undo', 'url' => '/api/vehicles/{uuid}/import/undo', 'verb' => 'POST'],

		// The pool: who plans to drive the vehicle when (CONTEXT.md, Pool). Not an Entry, so not on
		// the timeline; a cancel is a DELETE although the row stays, `cancelled`. Not `{uuid}` again
		// or a body field: `{booking}`, which no body sends (tests/Unit/RoutesTest.php).
		['name' => 'booking#index', 'url' => '/api/vehicles/{uuid}/bookings', 'verb' => 'GET'],
		['name' => 'booking#create', 'url' => '/api/vehicles/{uuid}/bookings', 'verb' => 'POST'],
		['name' => 'booking#update', 'url' => '/api/vehicles/{uuid}/bookings/{booking}', 'verb' => 'PUT'],
		['name' => 'booking#delete', 'url' => '/api/vehicles/{uuid}/bookings/{booking}', 'verb' => 'DELETE'],
		// The handover: taking the car and giving it back, each a moment the server stamps.
		['name' => 'booking#check_out', 'url' => '/api/vehicles/{uuid}/bookings/{booking}/check-out', 'verb' => 'POST'],
		['name' => 'booking#check_in', 'url' => '/api/vehicles/{uuid}/bookings/{booking}/check-in', 'verb' => 'POST'],
		// The answers to a booking that waits for one, each with an optional comment.
		['name' => 'booking#approve', 'url' => '/api/vehicles/{uuid}/bookings/{booking}/approve', 'verb' => 'POST'],
		['name' => 'booking#ask', 'url' => '/api/vehicles/{uuid}/bookings/{booking}/ask', 'verb' => 'POST'],
		['name' => 'booking#decline', 'url' => '/api/vehicles/{uuid}/bookings/{booking}/decline', 'verb' => 'POST'],
		// The booker confirms a booking an approver made for them.
		['name' => 'booking#seen', 'url' => '/api/vehicles/{uuid}/bookings/{booking}/seen', 'verb' => 'POST'],
		// Whom an approver may book for.
		['name' => 'booking#bookers', 'url' => '/api/vehicles/{uuid}/bookers', 'verb' => 'GET'],

		// What happened to the vehicle, every table at once and a page at a time
		// (docs/architecture.md#the-timeline). `odometer#index` stays where it is: the counter on
		// its own is a different question from the vehicle's history.
		['name' => 'timeline#index', 'url' => '/api/vehicles/{uuid}/timeline', 'verb' => 'GET'],
		// Unpaged, beside it: a month header states the whole month's Gaps, not the page's.
		['name' => 'timeline#gaps', 'url' => '/api/vehicles/{uuid}/gaps', 'verb' => 'GET'],
		// One row of it, read back when an edit lost a race: the sheet writes what is on screen
		// under the token this answers with (docs/ui.md#the-entry-sheet-in-detail, "Save anyway").
		['name' => 'timeline#show', 'url' => '/api/vehicles/{uuid}/timeline/{type}/{entry}', 'verb' => 'GET'],
		// The header's figures for one period the client names, since where a year starts is the
		// person's midnight, not the server's (docs/ui.md#one-timeline-not-a-tab-per-table).
		['name' => 'kpi#index', 'url' => '/api/vehicles/{uuid}/kpis', 'verb' => 'GET'],
		// The Statistics screen's: one vehicle or all, so the vehicle is a filter in the query
		// rather than a path. The client names the range's days and its zone, since a day is cut
		// at its midnight.
		['name' => 'statistics#index', 'url' => '/api/statistics', 'verb' => 'GET'],
		// A Gap is named by the trip whose claim opened it, and closing one writes a trip - so it is
		// the trips' controller that answers (docs/architecture.md#logbook-mode).
		['name' => 'trip#reconcile', 'url' => '/api/vehicles/{uuid}/gaps/{trip}/close', 'verb' => 'POST'],

		// A page the browser prints, not an answer the app reads, so it sits outside `/api`
		// (docs/adr/0005-no-pdf-library.md).
		['name' => 'report#logbook', 'url' => '/vehicles/{uuid}/logbook/{year}', 'verb' => 'GET'],
		['name' => 'report#mileage', 'url' => '/vehicles/{uuid}/mileage/{year}', 'verb' => 'GET'],
		// A file the browser saves, beside the page for the same reason: a link, not a read.
		['name' => 'report#csv', 'url' => '/vehicles/{uuid}/csv/{year}/{table}', 'verb' => 'GET'],
		// A paper's file, served by us so access follows the vehicle (docs/architecture.md#documents).
		['name' => 'document#download', 'url' => '/vehicles/{uuid}/documents/{document}', 'verb' => 'GET'],

		// The session user's own settings - no identity in the URL, because there is only ever
		// one set of them to reach (lib/Service/Account/PreferencesService.php).
		['name' => 'preferences#index', 'url' => '/api/preferences', 'verb' => 'GET'],
		['name' => 'preferences#update', 'url' => '/api/preferences', 'verb' => 'PUT'],
		// What waits in the folder the preferences name (lib/Service/Entries/InboxService.php).
		['name' => 'inbox#index', 'url' => '/api/inbox', 'verb' => 'GET'],

		// The caller's partner list, one per owner and no vehicle in the path (ADR 0013). Not
		// `{partner}`, the field a trip sends (tests/Unit/RoutesTest.php).
		['name' => 'partner#index', 'url' => '/api/partners', 'verb' => 'GET'],
		['name' => 'partner#show', 'url' => '/api/partners/{record}', 'verb' => 'GET'],
		['name' => 'partner#update', 'url' => '/api/partners/{record}', 'verb' => 'PUT'],
		['name' => 'partner#delete', 'url' => '/api/partners/{record}', 'verb' => 'DELETE'],
		// Its own verb and path: it writes two records and every trip that links the one.
		['name' => 'partner#merge', 'url' => '/api/partners/{record}/merge', 'verb' => 'POST'],
		['name' => 'partner#trips', 'url' => '/api/partners/{record}/trips', 'verb' => 'GET'],
		// A file the browser saves, outside `/api`: a link, not a read.
		['name' => 'partner#csv', 'url' => '/partners/{record}/csv', 'verb' => 'GET'],

		// The owner's cost centres, and those of every owner whose vehicle the caller reaches.
		// `{record}`: a placeholder shares one namespace with the body (tests/Unit/RoutesTest.php).
		['name' => 'costCentre#index', 'url' => '/api/cost-centres', 'verb' => 'GET'],
		['name' => 'costCentre#create', 'url' => '/api/cost-centres', 'verb' => 'POST'],
		['name' => 'costCentre#update', 'url' => '/api/cost-centres/{record}', 'verb' => 'PUT'],
		['name' => 'costCentre#delete', 'url' => '/api/cost-centres/{record}', 'verb' => 'DELETE'],

		// What the owner plans for a vehicle per calendar year. No restore: a delete is undone by
		// setting the year again.
		['name' => 'budget#index', 'url' => '/api/vehicles/{uuid}/budgets', 'verb' => 'GET'],
		['name' => 'budget#create', 'url' => '/api/vehicles/{uuid}/budgets', 'verb' => 'POST'],
		['name' => 'budget#update', 'url' => '/api/vehicles/{uuid}/budgets/{budget}', 'verb' => 'PUT'],
		['name' => 'budget#delete', 'url' => '/api/vehicles/{uuid}/budgets/{budget}', 'verb' => 'DELETE'],

		// A vehicle's status: the outage without an end. Setting one is a create, back to ready is
		// its end.
		['name' => 'outage#index', 'url' => '/api/vehicles/{uuid}/outages', 'verb' => 'GET'],
		['name' => 'outage#create', 'url' => '/api/vehicles/{uuid}/outages', 'verb' => 'POST'],
		['name' => 'outage#update', 'url' => '/api/vehicles/{uuid}/outages/{outage}', 'verb' => 'PUT'],
		['name' => 'outage#end', 'url' => '/api/vehicles/{uuid}/outages/{outage}/end', 'verb' => 'POST'],
		['name' => 'outage#delete', 'url' => '/api/vehicles/{uuid}/outages/{outage}', 'verb' => 'DELETE'],
		['name' => 'outage#restore', 'url' => '/api/vehicles/{uuid}/outages/{outage}/restore', 'verb' => 'POST'],
	],

	// The public API, at /ocs/v2.php/apps/nextfleet/api/v1 (docs/api.md). Each route twins the
	// internal one at the same path under /api, through a controller of the same name under
	// lib/Controller/Ocs/ over the same service call (tests/Unit/OcsRoutesTest.php). The comments
	// above say why each path is what it is.
	'ocs' => [
		['name' => 'Ocs\Vehicle#index', 'url' => '/api/v1/vehicles', 'verb' => 'GET'],
		['name' => 'Ocs\Vehicle#create', 'url' => '/api/v1/vehicles', 'verb' => 'POST'],
		['name' => 'Ocs\Vehicle#show', 'url' => '/api/v1/vehicles/{uuid}', 'verb' => 'GET'],
		['name' => 'Ocs\Vehicle#update', 'url' => '/api/v1/vehicles/{uuid}', 'verb' => 'PUT'],
		['name' => 'Ocs\Vehicle#delete', 'url' => '/api/v1/vehicles/{uuid}', 'verb' => 'DELETE'],
		['name' => 'Ocs\Vehicle#restore', 'url' => '/api/v1/vehicles/{uuid}/restore', 'verb' => 'POST'],
		['name' => 'Ocs\Unit#preview', 'url' => '/api/v1/vehicles/{uuid}/units/preview', 'verb' => 'GET'],
		['name' => 'Ocs\Unit#change', 'url' => '/api/v1/vehicles/{uuid}/units', 'verb' => 'POST'],
		['name' => 'Ocs\Unit#undo', 'url' => '/api/v1/vehicles/{uuid}/units/undo', 'verb' => 'POST'],

		['name' => 'Ocs\Odometer#index', 'url' => '/api/v1/vehicles/{uuid}/readings', 'verb' => 'GET'],
		['name' => 'Ocs\Odometer#create', 'url' => '/api/v1/vehicles/{uuid}/readings', 'verb' => 'POST'],
		['name' => 'Ocs\Odometer#update', 'url' => '/api/v1/vehicles/{uuid}/readings/{reading}', 'verb' => 'PUT'],
		['name' => 'Ocs\Odometer#delete', 'url' => '/api/v1/vehicles/{uuid}/readings/{reading}', 'verb' => 'DELETE'],
		['name' => 'Ocs\Odometer#restore', 'url' => '/api/v1/vehicles/{uuid}/readings/{reading}/restore', 'verb' => 'POST'],
		['name' => 'Ocs\Odometer#reset', 'url' => '/api/v1/vehicles/{uuid}/readings/{reading}/reset', 'verb' => 'POST'],

		['name' => 'Ocs\Trip#create', 'url' => '/api/v1/vehicles/{uuid}/trips', 'verb' => 'POST'],
		['name' => 'Ocs\Trip#prefill', 'url' => '/api/v1/vehicles/{uuid}/trips/prefill', 'verb' => 'GET'],
		['name' => 'Ocs\Trip#update', 'url' => '/api/v1/vehicles/{uuid}/trips/{trip}', 'verb' => 'PUT'],
		['name' => 'Ocs\Trip#delete', 'url' => '/api/v1/vehicles/{uuid}/trips/{trip}', 'verb' => 'DELETE'],
		['name' => 'Ocs\Trip#restore', 'url' => '/api/v1/vehicles/{uuid}/trips/{trip}/restore', 'verb' => 'POST'],
		['name' => 'Ocs\Trip#reconcile', 'url' => '/api/v1/vehicles/{uuid}/gaps/{trip}/close', 'verb' => 'POST'],

		['name' => 'Ocs\Energy#create', 'url' => '/api/v1/vehicles/{uuid}/energy', 'verb' => 'POST'],
		['name' => 'Ocs\Energy#prefill', 'url' => '/api/v1/vehicles/{uuid}/energy/prefill', 'verb' => 'GET'],
		['name' => 'Ocs\Energy#update', 'url' => '/api/v1/vehicles/{uuid}/energy/{fillUp}', 'verb' => 'PUT'],
		['name' => 'Ocs\Energy#delete', 'url' => '/api/v1/vehicles/{uuid}/energy/{fillUp}', 'verb' => 'DELETE'],
		['name' => 'Ocs\Energy#restore', 'url' => '/api/v1/vehicles/{uuid}/energy/{fillUp}/restore', 'verb' => 'POST'],

		['name' => 'Ocs\Maintenance#create', 'url' => '/api/v1/vehicles/{uuid}/maintenance', 'verb' => 'POST'],
		['name' => 'Ocs\Maintenance#prefill', 'url' => '/api/v1/vehicles/{uuid}/maintenance/prefill', 'verb' => 'GET'],
		['name' => 'Ocs\Maintenance#update', 'url' => '/api/v1/vehicles/{uuid}/maintenance/{record}', 'verb' => 'PUT'],
		['name' => 'Ocs\Maintenance#delete', 'url' => '/api/v1/vehicles/{uuid}/maintenance/{record}', 'verb' => 'DELETE'],
		['name' => 'Ocs\Maintenance#restore', 'url' => '/api/v1/vehicles/{uuid}/maintenance/{record}/restore', 'verb' => 'POST'],

		['name' => 'Ocs\Expense#create', 'url' => '/api/v1/vehicles/{uuid}/expenses', 'verb' => 'POST'],
		['name' => 'Ocs\Expense#prefill', 'url' => '/api/v1/vehicles/{uuid}/expenses/prefill', 'verb' => 'GET'],
		['name' => 'Ocs\Expense#update', 'url' => '/api/v1/vehicles/{uuid}/expenses/{expense}', 'verb' => 'PUT'],
		['name' => 'Ocs\Expense#delete', 'url' => '/api/v1/vehicles/{uuid}/expenses/{expense}', 'verb' => 'DELETE'],
		['name' => 'Ocs\Expense#restore', 'url' => '/api/v1/vehicles/{uuid}/expenses/{expense}/restore', 'verb' => 'POST'],

		['name' => 'Ocs\Timeline#index', 'url' => '/api/v1/vehicles/{uuid}/timeline', 'verb' => 'GET'],
		['name' => 'Ocs\Timeline#gaps', 'url' => '/api/v1/vehicles/{uuid}/gaps', 'verb' => 'GET'],
		['name' => 'Ocs\Timeline#show', 'url' => '/api/v1/vehicles/{uuid}/timeline/{type}/{entry}', 'verb' => 'GET'],
		['name' => 'Ocs\Kpi#index', 'url' => '/api/v1/vehicles/{uuid}/kpis', 'verb' => 'GET'],
		// A year's figures and each month's cost. v1 promised it; the web UI reads Statistics, so it
		// has no internal twin. The client names the zone, since a month is cut at its midnight.
		['name' => 'Ocs\Kpi#year', 'url' => '/api/v1/vehicles/{uuid}/costs/{year}', 'verb' => 'GET'],
		['name' => 'Ocs\Statistics#index', 'url' => '/api/v1/statistics', 'verb' => 'GET'],

		['name' => 'Ocs\Reminder#index', 'url' => '/api/v1/vehicles/{uuid}/reminders', 'verb' => 'GET'],
		['name' => 'Ocs\Reminder#fleet', 'url' => '/api/v1/reminders', 'verb' => 'GET'],
		['name' => 'Ocs\Reminder#create', 'url' => '/api/v1/vehicles/{uuid}/reminders', 'verb' => 'POST'],
		['name' => 'Ocs\Reminder#templates', 'url' => '/api/v1/vehicles/{uuid}/reminder-templates', 'verb' => 'GET'],
		['name' => 'Ocs\Reminder#update', 'url' => '/api/v1/vehicles/{uuid}/reminders/{reminder}', 'verb' => 'PUT'],
		['name' => 'Ocs\Reminder#delete', 'url' => '/api/v1/vehicles/{uuid}/reminders/{reminder}', 'verb' => 'DELETE'],
		['name' => 'Ocs\Reminder#restore', 'url' => '/api/v1/vehicles/{uuid}/reminders/{reminder}/restore', 'verb' => 'POST'],
		['name' => 'Ocs\Reminder#snooze', 'url' => '/api/v1/vehicles/{uuid}/reminders/{reminder}/snooze', 'verb' => 'POST'],
		['name' => 'Ocs\Reminder#dismiss', 'url' => '/api/v1/vehicles/{uuid}/reminders/{reminder}/dismiss', 'verb' => 'POST'],
		['name' => 'Ocs\Recipient#index', 'url' => '/api/v1/vehicles/{uuid}/recipients', 'verb' => 'GET'],
		['name' => 'Ocs\Recipient#create', 'url' => '/api/v1/vehicles/{uuid}/recipients', 'verb' => 'POST'],
		['name' => 'Ocs\Recipient#delete', 'url' => '/api/v1/vehicles/{uuid}/recipients/{recipient}', 'verb' => 'DELETE'],
		['name' => 'Ocs\BookingRecipient#index', 'url' => '/api/v1/vehicles/{uuid}/booking-recipients', 'verb' => 'GET'],
		['name' => 'Ocs\BookingRecipient#create', 'url' => '/api/v1/vehicles/{uuid}/booking-recipients', 'verb' => 'POST'],
		['name' => 'Ocs\BookingRecipient#delete', 'url' => '/api/v1/vehicles/{uuid}/booking-recipients/{type}/{recipient}', 'verb' => 'DELETE', 'requirements' => ['recipient' => '.+']],

		['name' => 'Ocs\Grant#index', 'url' => '/api/v1/vehicles/{uuid}/grants', 'verb' => 'GET'],
		['name' => 'Ocs\Grant#create', 'url' => '/api/v1/vehicles/{uuid}/grants', 'verb' => 'POST'],
		['name' => 'Ocs\Grant#update', 'url' => '/api/v1/vehicles/{uuid}/grants/{grant}', 'verb' => 'PUT'],
		['name' => 'Ocs\Grant#delete', 'url' => '/api/v1/vehicles/{uuid}/grants/{grant}', 'verb' => 'DELETE'],
		['name' => 'Ocs\Grant#held', 'url' => '/api/v1/vehicles/{uuid}/access', 'verb' => 'GET'],
		['name' => 'Ocs\Grant#leave', 'url' => '/api/v1/vehicles/{uuid}/access', 'verb' => 'DELETE'],

		// The file itself stays at `document#download`, a link the app password opens as it is
		// (docs/api.md#downloads).
		['name' => 'Ocs\Document#index', 'url' => '/api/v1/vehicles/{uuid}/documents', 'verb' => 'GET'],
		['name' => 'Ocs\Document#create', 'url' => '/api/v1/vehicles/{uuid}/documents', 'verb' => 'POST'],
		['name' => 'Ocs\Document#delete', 'url' => '/api/v1/vehicles/{uuid}/documents/{document}', 'verb' => 'DELETE'],
		['name' => 'Ocs\Document#restore', 'url' => '/api/v1/vehicles/{uuid}/documents/{document}/restore', 'verb' => 'POST'],

		['name' => 'Ocs\Import#preview', 'url' => '/api/v1/vehicles/{uuid}/import/preview', 'verb' => 'POST'],
		['name' => 'Ocs\Import#import', 'url' => '/api/v1/vehicles/{uuid}/import', 'verb' => 'POST'],
		['name' => 'Ocs\Import#undo', 'url' => '/api/v1/vehicles/{uuid}/import/undo', 'verb' => 'POST'],

		['name' => 'Ocs\Booking#index', 'url' => '/api/v1/vehicles/{uuid}/bookings', 'verb' => 'GET'],
		['name' => 'Ocs\Booking#create', 'url' => '/api/v1/vehicles/{uuid}/bookings', 'verb' => 'POST'],
		['name' => 'Ocs\Booking#update', 'url' => '/api/v1/vehicles/{uuid}/bookings/{booking}', 'verb' => 'PUT'],
		['name' => 'Ocs\Booking#delete', 'url' => '/api/v1/vehicles/{uuid}/bookings/{booking}', 'verb' => 'DELETE'],
		['name' => 'Ocs\Booking#check_out', 'url' => '/api/v1/vehicles/{uuid}/bookings/{booking}/check-out', 'verb' => 'POST'],
		['name' => 'Ocs\Booking#check_in', 'url' => '/api/v1/vehicles/{uuid}/bookings/{booking}/check-in', 'verb' => 'POST'],
		['name' => 'Ocs\Booking#approve', 'url' => '/api/v1/vehicles/{uuid}/bookings/{booking}/approve', 'verb' => 'POST'],
		['name' => 'Ocs\Booking#ask', 'url' => '/api/v1/vehicles/{uuid}/bookings/{booking}/ask', 'verb' => 'POST'],
		['name' => 'Ocs\Booking#decline', 'url' => '/api/v1/vehicles/{uuid}/bookings/{booking}/decline', 'verb' => 'POST'],
		['name' => 'Ocs\Booking#seen', 'url' => '/api/v1/vehicles/{uuid}/bookings/{booking}/seen', 'verb' => 'POST'],
		['name' => 'Ocs\Booking#bookers', 'url' => '/api/v1/vehicles/{uuid}/bookers', 'verb' => 'GET'],

		['name' => 'Ocs\Preferences#index', 'url' => '/api/v1/preferences', 'verb' => 'GET'],
		['name' => 'Ocs\Preferences#update', 'url' => '/api/v1/preferences', 'verb' => 'PUT'],
		['name' => 'Ocs\Inbox#index', 'url' => '/api/v1/inbox', 'verb' => 'GET'],

		['name' => 'Ocs\Partner#index', 'url' => '/api/v1/partners', 'verb' => 'GET'],
		['name' => 'Ocs\Partner#show', 'url' => '/api/v1/partners/{record}', 'verb' => 'GET'],
		['name' => 'Ocs\Partner#update', 'url' => '/api/v1/partners/{record}', 'verb' => 'PUT'],
		['name' => 'Ocs\Partner#delete', 'url' => '/api/v1/partners/{record}', 'verb' => 'DELETE'],
		['name' => 'Ocs\Partner#merge', 'url' => '/api/v1/partners/{record}/merge', 'verb' => 'POST'],
		['name' => 'Ocs\Partner#trips', 'url' => '/api/v1/partners/{record}/trips', 'verb' => 'GET'],

		['name' => 'Ocs\CostCentre#index', 'url' => '/api/v1/cost-centres', 'verb' => 'GET'],
		['name' => 'Ocs\CostCentre#create', 'url' => '/api/v1/cost-centres', 'verb' => 'POST'],
		['name' => 'Ocs\CostCentre#update', 'url' => '/api/v1/cost-centres/{record}', 'verb' => 'PUT'],
		['name' => 'Ocs\CostCentre#delete', 'url' => '/api/v1/cost-centres/{record}', 'verb' => 'DELETE'],
		['name' => 'Ocs\Budget#index', 'url' => '/api/v1/vehicles/{uuid}/budgets', 'verb' => 'GET'],
		['name' => 'Ocs\Budget#create', 'url' => '/api/v1/vehicles/{uuid}/budgets', 'verb' => 'POST'],
		['name' => 'Ocs\Budget#update', 'url' => '/api/v1/vehicles/{uuid}/budgets/{budget}', 'verb' => 'PUT'],
		['name' => 'Ocs\Budget#delete', 'url' => '/api/v1/vehicles/{uuid}/budgets/{budget}', 'verb' => 'DELETE'],
		['name' => 'Ocs\Outage#index', 'url' => '/api/v1/vehicles/{uuid}/outages', 'verb' => 'GET'],
		['name' => 'Ocs\Outage#create', 'url' => '/api/v1/vehicles/{uuid}/outages', 'verb' => 'POST'],
		['name' => 'Ocs\Outage#update', 'url' => '/api/v1/vehicles/{uuid}/outages/{outage}', 'verb' => 'PUT'],
		['name' => 'Ocs\Outage#end', 'url' => '/api/v1/vehicles/{uuid}/outages/{outage}/end', 'verb' => 'POST'],
		['name' => 'Ocs\Outage#delete', 'url' => '/api/v1/vehicles/{uuid}/outages/{outage}', 'verb' => 'DELETE'],
		['name' => 'Ocs\Outage#restore', 'url' => '/api/v1/vehicles/{uuid}/outages/{outage}/restore', 'verb' => 'POST'],

		// The client's alone, with no internal twin: what changed since its last call, every table
		// at once (docs/api.md#sync).
		['name' => 'Ocs\Sync#index', 'url' => '/api/v1/sync', 'verb' => 'GET'],
	],
];
