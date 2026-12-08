<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * A booking names who handed the car over and who took it back, so a handover retried after a
 * lost answer knows its own write (docs/api.md#writes-and-tokens). A handover from before names
 * nobody: nothing recorded who gave it.
 *
 * A snooze keeps its snoozer's offset, where it ends at midnight (docs/architecture.md#time), and so
 * does each copy a maintenance record keeps of one. A snooze from before has none and ends at
 * midnight UTC, as it did.
 *
 * A moment a sheet can move names the zone it was stated in, so a move reads its offset there
 * (docs/architecture.md#time). A moment from before names none and keeps the rule it had.
 */
class Version000015Date20261207000000 extends SimpleMigrationStep {
	/** Each moment's zone, beside its `_off`. */
	private const ZONES = [
		'fleet_trips' => ['started_at_tz', 'ended_at_tz'],
		'fleet_energy' => ['filled_at_tz'],
		'fleet_maintenance' => ['done_at_tz'],
		'fleet_expenses' => ['spent_at_tz'],
		'fleet_bookings' => ['starts_at_tz', 'ends_at_tz', 'out_at_tz', 'in_at_tz'],
	];

	/**
	 * @param Closure():ISchemaWrapper $schemaClosure
	 * @param array<array-key, mixed> $options
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$bookings = $schema->getTable('fleet_bookings');

		// Guarded for the reason the first migration is guarded: a re-install meets its own
		// leftover columns. As long as a uid.
		if (!$bookings->hasColumn('out_by')) {
			$bookings->addColumn('out_by', Types::STRING, ['notnull' => false, 'length' => 64]);
		}
		if (!$bookings->hasColumn('in_by')) {
			$bookings->addColumn('in_by', Types::STRING, ['notnull' => false, 'length' => 64]);
		}
		$reminders = $schema->getTable('fleet_reminders');
		if (!$reminders->hasColumn('snoozed_off')) {
			$reminders->addColumn('snoozed_off', Types::INTEGER, ['notnull' => false]);
		}
		$maintenance = $schema->getTable('fleet_maintenance');
		foreach (['closed_snoozed_off', 'next_snoozed_off'] as $column) {
			if (!$maintenance->hasColumn($column)) {
				$maintenance->addColumn($column, Types::INTEGER, ['notnull' => false]);
			}
		}

		// As long as an IANA name, with room: the longest is 32 characters.
		foreach (self::ZONES as $table => $columns) {
			$zoned = $schema->getTable($table);
			foreach ($columns as $column) {
				if (!$zoned->hasColumn($column)) {
					$zoned->addColumn($column, Types::STRING, ['notnull' => false, 'length' => 64]);
				}
			}
		}

		return $schema;
	}
}
