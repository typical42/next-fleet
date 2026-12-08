<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/*
 * Moves one vehicle's `created_at` back to the instant given in seconds, so its page takes it for a
 * vehicle made before vehicles named their units and asks its owner about them
 * (docs/ui.md#changing-units):
 *
 *   php custom_apps/nextfleet/tests/e2e/age.php <vehicle uuid> 1767225600
 *
 * No route writes `created_at`. units.spec.js runs this inside the container (tests/e2e/server.js).
 */

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;

if ($argc !== 3 || !ctype_digit($argv[2])) {
	fwrite(STDERR, "usage: php age.php <vehicle uuid> <unix seconds>\n");
	exit(2);
}

// tests/e2e/ → nextfleet → custom_apps → the server root, which exists only in the container.
/** @psalm-suppress MissingFile */
require_once __DIR__ . '/../../../../lib/base.php';

$query = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
$changed = $query->update('fleet_vehicles')
	->set('created_at', $query->createNamedParameter((int)$argv[2], IQueryBuilder::PARAM_INT))
	->where($query->expr()->eq('uuid', $query->createNamedParameter($argv[1])))
	->executeStatement();
if ($changed !== 1) {
	fwrite(STDERR, "No vehicle {$argv[1]}\n");
	exit(1);
}

// An install that never ran an older version has no `units_since`: an app installed fresh gets its
// schema without its migrations' steps, and has no vehicle from before to ask about. Stamped one
// second after this vehicle, it makes this one alone older, so the vehicles other specs made are
// not asked about.
$config = \OCP\Server::get(IAppConfig::class);
if (!$config->hasKey('nextfleet', 'units_since')) {
	$config->setValueInt('nextfleet', 'units_since', (int)$argv[2] + 1);
}
echo "{$argv[1]} was created at {$argv[2]}\n";
