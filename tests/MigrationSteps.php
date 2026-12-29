<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests;

use OCA\NextFleet\Db\PartnerBackfill;
use OCA\NextFleet\Db\ReminderRecipientMapper;
use OCA\NextFleet\Migration\Version000001Date20260101000000;
use OCA\NextFleet\Migration\Version000002Date20260909000000;
use OCA\NextFleet\Migration\Version000003Date20260919000000;
use OCA\NextFleet\Migration\Version000004Date20260922000000;
use OCA\NextFleet\Migration\Version000005Date20260923000000;
use OCA\NextFleet\Migration\Version000006Date20261002000000;
use OCA\NextFleet\Migration\Version000007Date20261003000000;
use OCA\NextFleet\Migration\Version000008Date20261010000000;
use OCA\NextFleet\Migration\Version000009Date20261011000000;
use OCA\NextFleet\Migration\Version000010Date20261101000000;
use OCA\NextFleet\Migration\Version000011Date20261104000000;
use OCA\NextFleet\Migration\Version000012Date20261106000000;
use OCA\NextFleet\Migration\Version000013Date20261125000000;
use OCA\NextFleet\Migration\Version000014Date20261204000000;
use OCA\NextFleet\Migration\Version000015Date20261207000000;
use OCA\NextFleet\Migration\Version000016Date20261227000000;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\SimpleMigrationStep;

/**
 * Every migration the app ships, in the order MigrationService runs them. Named here rather
 * than discovered from the directory, so a step that is added and not wired into the schema
 * tests fails them instead of being silently skipped.
 */
final class MigrationSteps {
	/**
	 * The fourth step writes rows after its schema change, so it is handed what it writes them
	 * with; a schema test calls only changeSchema() and can pass stand-ins. The ninth asks the
	 * connection which database it is on; the eleventh writes rows after its schema change too, and
	 * the thirteenth asks the database and writes rows with what it is handed, and the fourteenth
	 * stamps the app's config.
	 *
	 * @return list<SimpleMigrationStep>
	 */
	public static function inOrder(IDBConnection $db, ReminderRecipientMapper $recipients, PartnerBackfill $partners, IAppConfig $config, ITimeFactory $time): array {
		return [
			new Version000001Date20260101000000(),
			new Version000002Date20260909000000(),
			new Version000003Date20260919000000(),
			new Version000004Date20260922000000($db, $recipients),
			new Version000005Date20260923000000(),
			new Version000006Date20261002000000(),
			new Version000007Date20261003000000(),
			new Version000008Date20261010000000(),
			new Version000009Date20261011000000($db),
			new Version000010Date20261101000000(),
			new Version000011Date20261104000000($db),
			new Version000012Date20261106000000(),
			new Version000013Date20261125000000($db, $partners),
			new Version000014Date20261204000000($config, $time),
			new Version000015Date20261207000000(),
			new Version000016Date20261227000000($db),
		];
	}

	/**
	 * The tables those steps create. The schema tests drop them before running the steps, and a
	 * table missing from this list would be measured as the previous run left it.
	 *
	 * @return list<string>
	 */
	public static function tables(): array {
		return [
			'fleet_vehicles', 'fleet_odo_readings', 'fleet_access', 'fleet_trips', 'fleet_audit',
			'fleet_energy', 'fleet_maintenance', 'fleet_expenses', 'fleet_reminders',
			'fleet_reminder_receipts', 'fleet_reminder_recipients', 'fleet_documents', 'fleet_bookings',
			'fleet_booking_recipients', 'fleet_partners', 'fleet_cost_centres', 'fleet_budgets',
			'fleet_outages',
		];
	}
}
