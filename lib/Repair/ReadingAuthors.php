<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Repair;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Db\OdoReadingMapper;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Service\Account\ErasureService;
use OCP\AppFramework\Db\TTransactional;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Gives each Reading of a fill-up or a maintenance record back to the entry's author: before
 * 1.1.0 an edit that added or changed the counter wrote it under the editor, who then answered its
 * questions in the author's place (docs/architecture.md, rule 5). The Reading names its entry, so
 * the row itself shows whose it is. Where the author is erased it stays with the editor, as rule 5
 * gives it. Only on the upgrade from before 1.1.0: since then every write follows rule 5 itself.
 */
class ReadingAuthors implements IRepairStep {
	use TTransactional;

	public function __construct(
		private OdoReadingMapper $readings,
		private VehicleMapper $vehicles,
		private IAppConfig $config,
		private IDBConnection $db,
	) {
	}

	public function getName(): string {
		return 'Give each counter reading of an energy or maintenance entry back to the entry\'s author';
	}

	public function run(IOutput $output): void {
		$installed = $this->config->getValueString(Application::APP_ID, 'installed_version');
		// Empty on a first install, which has no Reading.
		if ($installed === '' || version_compare($installed, '1.1.0', '>=')) {
			return;
		}
		$given = 0;
		foreach ($this->readings->findVehicleIdsOffAuthor() as $vehicleId) {
			try {
				// Read under the hold, so no write of the Reading or its entry comes in between.
				$given += $this->atomicRetry(function () use ($vehicleId): int {
					$this->vehicles->hold($vehicleId);
					$given = 0;
					foreach ($this->readings->findAnyOffAuthor($vehicleId) as [$reading, $author]) {
						if (!ErasureService::isPseudonym($author)) {
							$this->readings->reown($reading, $author);
							$given++;
						}
					}

					return $given;
				}, $this->db);
			} catch (\Throwable $e) {
				// A failed step fails the upgrade; one vehicle's Readings are not worth that.
				$output->warning('The counter readings of vehicle ' . $vehicleId . ' were not given back: ' . $e->getMessage());
			}
		}
		if ($given > 0) {
			$output->info('Gave ' . $given . ' counter readings back to the author of their entry');
		}
	}
}
