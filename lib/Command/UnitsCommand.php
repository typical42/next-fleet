<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Command;

use OCA\NextFleet\Db\Audit;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Exception\RefusedException;
use OCA\NextFleet\Exception\StaleUpdateException;
use OCA\NextFleet\Service\Units\UnitChange;
use OCP\AppFramework\Db\DoesNotExistException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The unit change for an admin (docs/architecture.md#the-unit-change): what the owner's sheet does,
 * on any vehicle out of the trash, whoever owns it. The audit rows name `occ:units` as their
 * author.
 */
class UnitsCommand extends Command {
	public function __construct(
		private VehicleMapper $vehicles,
		private UnitChange $units,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('nextfleet:units')
			->setDescription('Change a vehicle\'s counter, volume or gas unit: relabel the numbers, or convert them')
			->addArgument('vehicle', InputArgument::REQUIRED, 'the vehicle\'s uuid (nextfleet:vehicles)')
			->addOption('odo-unit', null, InputOption::VALUE_REQUIRED, 'the counter unit: km, mi or h')
			->addOption('volume-unit', null, InputOption::VALUE_REQUIRED, 'the volume unit: l, us_gal or uk_gal')
			->addOption('gas-unit', null, InputOption::VALUE_REQUIRED, 'the gas unit: kg, m3 or gge')
			->addOption('convert', null, InputOption::VALUE_REQUIRED, 'the units whose numbers convert, comma-separated, as odo_unit,volume_unit; every other changed unit is relabelled')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'print what would change and change nothing')
			->addOption('undo', null, InputOption::VALUE_NONE, 'take back the vehicle\'s newest unit change, if no value in its units changed since');
		Format::configure($this);
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$format = Format::of($input);
		} catch (\InvalidArgumentException $e) {
			Format::error($output, $e->getMessage());

			return self::INVALID;
		}
		$uuid = (string)$input->getArgument('vehicle');
		try {
			$vehicle = $this->vehicles->findAnyByUuid($uuid);
		} catch (DoesNotExistException) {
			Format::error($output, 'No vehicle has the uuid ' . $uuid);

			return self::INVALID;
		}
		if ($vehicle->getDeletedAt() !== null) {
			// The checked write takes live rows only, as every write of the app does.
			Format::error($output, 'The vehicle ' . $uuid . ' is in the trash; take it out with nextfleet:restore first');

			return self::INVALID;
		}

		$fields = [
			'odo_unit' => $input->getOption('odo-unit'),
			'volume_unit' => $input->getOption('volume-unit'),
			'gas_unit' => $input->getOption('gas-unit'),
			'convert' => $input->getOption('convert') ?? '',
		];
		$undo = $input->getOption('undo') === true;
		if ($undo) {
			if ($input->getOption('dry-run') === true) {
				Format::error($output, '--undo has no dry run; nextfleet:audit shows the change it would take back');

				return self::INVALID;
			}
			foreach (['odo-unit', 'volume-unit', 'gas-unit', 'convert'] as $option) {
				if ($input->getOption($option) !== null) {
					// The undo takes back what the change did; a unit given with it would go unread.
					Format::error($output, '--undo takes no --' . $option . '; undo first, then change the units');

					return self::INVALID;
				}
			}
		}
		try {
			if ($undo) {
				$this->units->undoOf($vehicle, Audit::UNITS_BY, $vehicle->getUpdatedAt());
			} elseif ($input->getOption('dry-run') === true) {
				$format->rows($output, self::lines($this->units->previewOf($vehicle, $fields)), 'Nothing would change.');

				return self::SUCCESS;
			} else {
				$preview = $this->units->previewOf($vehicle, $fields);
				// An entry saved since the preview is converted too: the count is what was written.
				$preview['values'] = $this->units->changeOf($vehicle, Audit::UNITS_BY, $vehicle->getUpdatedAt(), $fields)['values'];
				$format->rows($output, self::lines($preview), 'Nothing changed.');

				return self::SUCCESS;
			}
		} catch (DoesNotExistException) {
			Format::error($output, 'The vehicle ' . $uuid . ' went to the trash meanwhile; take it out with nextfleet:restore first');

			return self::INVALID;
		} catch (StaleUpdateException) {
			Format::error($output, 'Another write to the vehicle raced the unit change; run it again');

			return self::FAILURE;
		} catch (RefusedException|\InvalidArgumentException $e) {
			Format::error($output, $e->getMessage());

			return self::INVALID;
		}

		Format::line($output, 'The newest unit change is undone.');

		return self::SUCCESS;
	}

	/**
	 * The preview as rows: one per changed unit, then what it does to the newest values.
	 *
	 * @param array{units: array<string, array{from: string, to: string, convert: bool}>, reading: ?array{before: int, after: int}, fill_up: ?array{energy: string, before: array{odo: ?int, amount: int, unit_price: ?int}, after: array{odo: ?int, amount: int, unit_price: ?int}}, tank_ml: ?array{before: int, after: int}, values: int, unfit: list<array{uuid: string, started_at: int, started_at_off: int, distance: int, counted: int}>} $preview
	 * @return list<array{what: string, before: string, after: string}>
	 */
	private static function lines(array $preview): array {
		$rows = [];
		foreach ($preview['units'] as $column => $unit) {
			$rows[] = ['what' => $column . ($unit['convert'] ? ' (converted)' : ' (relabelled)'), 'before' => $unit['from'], 'after' => $unit['to']];
		}
		if ($preview['reading'] !== null) {
			$rows[] = ['what' => 'newest reading', 'before' => (string)$preview['reading']['before'], 'after' => (string)$preview['reading']['after']];
		}
		if ($preview['fill_up'] !== null) {
			foreach (['odo', 'amount', 'unit_price'] as $column) {
				$rows[] = ['what' => 'newest fill-up ' . $column, 'before' => (string)$preview['fill_up']['before'][$column], 'after' => (string)$preview['fill_up']['after'][$column]];
			}
		}
		if ($preview['tank_ml'] !== null) {
			$rows[] = ['what' => 'tank_ml', 'before' => (string)$preview['tank_ml']['before'], 'after' => (string)$preview['tank_ml']['after']];
		}
		$rows[] = ['what' => 'values changed', 'before' => '', 'after' => (string)$preview['values']];
		foreach ($preview['unfit'] as $trip) {
			$rows[] = ['what' => 'trip ' . $trip['uuid'] . ' no longer fits its reading', 'before' => (string)$trip['counted'], 'after' => (string)$trip['distance']];
		}

		return $rows;
	}
}
