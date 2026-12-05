<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Migration;

use Closure;
use OCA\NextFleet\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * A vehicle names the units its values were measured in
 * ([ADR 0014](docs/adr/0014-a-measured-value-keeps-its-unit.md)). Each new unit column defaults to
 * what the vehicles already there count in, so no stored number changes and none needs a backfill.
 */
class Version000014Date20261204000000 extends SimpleMigrationStep {
	/**
	 * When the vehicles began to name their units. A vehicle created before took kilometres and
	 * litres whatever its owner measured in, so its page asks its owner once (docs/ui.md).
	 */
	public const UNITS_SINCE = 'units_since';

	public function __construct(
		private IAppConfig $config,
		private ITimeFactory $time,
	) {
	}

	/**
	 * @param Closure():ISchemaWrapper $schemaClosure
	 * @param array<array-key, mixed> $options
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$vehicles = $schema->getTable('fleet_vehicles');

		// Guarded for the reason the first migration is guarded: a re-install meets its own
		// leftover columns. As long as `odo_unit`.
		if (!$vehicles->hasColumn('volume_unit')) {
			$vehicles->addColumn('volume_unit', Types::STRING, ['notnull' => true, 'length' => 8, 'default' => 'l']);
		}
		// The fill-ups of CNG read kilograms from here on, which is what CNG is sold by; their
		// numbers stay as entered.
		if (!$vehicles->hasColumn('gas_unit')) {
			$vehicles->addColumn('gas_unit', Types::STRING, ['notnull' => true, 'length' => 8, 'default' => 'kg']);
		}
		if (!$vehicles->hasColumn('consumption_unit')) {
			$vehicles->addColumn('consumption_unit', Types::STRING, ['notnull' => true, 'length' => 8, 'default' => 'l_100km']);
		}

		return $schema;
	}

	/**
	 * Stamped once: a step run again, as a re-install does, must not move it past the vehicles
	 * the first run found.
	 *
	 * @param Closure():ISchemaWrapper $schemaClosure
	 * @param array<array-key, mixed> $options
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		if (!$this->config->hasKey(Application::APP_ID, self::UNITS_SINCE)) {
			$this->config->setValueInt(Application::APP_ID, self::UNITS_SINCE, $this->time->getTime());
		}
	}
}
