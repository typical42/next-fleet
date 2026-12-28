<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Migration;

use Closure;
// Docblock types only, for the reason Version000001Date20260101000000 gives.
use Doctrine\DBAL\Schema\Table;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * A vehicle's stays out of use, each a row; the one without an end is its Status. No row means
 * Ready, so every vehicle starts there and nothing is filled in.
 */
class Version000016Date20261227000000 extends SimpleMigrationStep {
	/**
	 * The workshop's name in characters. Frozen here, as Version000009Date20261011000000 freezes
	 * its list; Db\TypedText holds it for the code.
	 */
	private const WORKSHOP = 255;

	/** What UTF-8 (AL32UTF8) spends on one character at most, where Oracle counts bytes. */
	private const BYTES_PER_CHARACTER = 4;

	public function __construct(
		private IDBConnection $db,
	) {
	}

	/**
	 * @param Closure():ISchemaWrapper $schemaClosure
	 * @param array<array-key, mixed> $options
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		// Guarded for the reason the first migration is guarded: a re-install meets its own
		// leftovers.
		if (!$schema->hasTable('fleet_outages')) {
			$this->outages($schema->createTable('fleet_outages'));
		}

		return $schema;
	}

	/**
	 * The workshop is typed text, so 4n on Oracle. The note is free text of any length.
	 *
	 * @param Table $table
	 */
	private function outages($table): void {
		$bytes = $this->db->getDatabaseProvider() === IDBConnection::PLATFORM_ORACLE ? self::BYTES_PER_CHARACTER : 1;
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$table->addColumn('uuid', Types::STRING, ['notnull' => true, 'length' => 36]);
		$table->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('deleted_at', Types::BIGINT, ['notnull' => false]);
		$table->addColumn('created_by', Types::STRING, ['notnull' => true, 'length' => 64]);
		$table->addColumn('vehicle_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16]);
		$table->addColumn('started_at', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('started_at_off', Types::INTEGER, ['notnull' => true]);
		$table->addColumn('started_at_tz', Types::STRING, ['notnull' => false, 'length' => 64]);
		$table->addColumn('ended_at', Types::BIGINT, ['notnull' => false]);
		$table->addColumn('ended_at_off', Types::INTEGER, ['notnull' => false]);
		$table->addColumn('ended_at_tz', Types::STRING, ['notnull' => false, 'length' => 64]);
		$table->addColumn('ended_by', Types::STRING, ['notnull' => false, 'length' => 64]);
		$table->addColumn('expected_back', Types::DATE, ['notnull' => false]);
		$table->addColumn('workshop', Types::STRING, ['notnull' => false, 'length' => $bytes * self::WORKSHOP]);
		$table->addColumn('note', Types::TEXT, ['notnull' => false]);
		$table->addColumn('told', Types::JSON, ['notnull' => false]);
		$table->setPrimaryKey(['id']);
		$table->addUniqueIndex(['uuid'], 'fleet_otg_uuid_uniq');
		// A vehicle's outages, also those changed since a moment, and an erasure's probe
		// (BaseMapper::names()).
		$table->addIndex(['vehicle_id', 'updated_at', 'id'], 'fleet_otg_veh_upd_idx');
		$table->addIndex(['created_by'], 'fleet_otg_creator_idx');
	}
}
