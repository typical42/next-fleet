<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Units;

use OCA\NextFleet\Db\Energy;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Figures\ConsumptionService;

/**
 * The units a reader's Worked-out Figures are shown in (CONTEXT.md): each vehicle's own, or the
 * reader's Unit Defaults, the Statistics and Partners screens' "My units". Only figures pass
 * through here; a stored value is never converted.
 *
 * @psalm-type Target = array{odo_unit: string, volume_unit: string, gas_unit: string, consumption_unit: string}
 * @psalm-type Figures = array{amount: int, distance: int, per: string, value: float, unit: ?string}
 */
final class FigureUnits {
	/** The reader's Unit Defaults. */
	public const MINE = 'mine';
	/** Each vehicle's own units. */
	public const VEHICLE = 'vehicle';

	/** @param ?Target $to null for each vehicle's own */
	private function __construct(
		private ?array $to,
	) {
	}

	public static function each(): self {
		return new self(null);
	}

	/** @param array{odo_unit: string, volume_unit: string, gas_unit: string, consumption_unit: string, ...} $defaults the reader's, as UnitDefaults::of() gives them */
	public static function of(array $defaults): self {
		return new self([
			'odo_unit' => $defaults['odo_unit'],
			'volume_unit' => $defaults['volume_unit'],
			'gas_unit' => $defaults['gas_unit'],
			'consumption_unit' => $defaults['consumption_unit'],
		]);
	}

	/**
	 * What a counter's distance is shown in. Hours have no distance to convert to, so a counter
	 * of hours stays its own.
	 *
	 * @param string $per what the counter counts
	 */
	public function counter(string $per): string {
		return $this->to === null || !Units::hasFactor(Units::DISTANCE, $per) ? $per : $this->to['odo_unit'];
	}

	/**
	 * A whole distance in counter(), converted alone and rounded half up, as the German papers
	 * convert a trip: a sum of such distances equals the sum of the lines shown.
	 */
	public function distance(int $value, string $per): int {
		$shown = $this->counter($per);

		return $shown === $per ? $value : Units::whole($value, Units::DISTANCE, $per, $shown);
	}

	/**
	 * What a figure's `amount` counts thousandths of: a liquid's volume unit, CNG's gas unit, none
	 * for electricity, which counts watt-hours. A cubic metre of gas holds no fixed mass, so it
	 * stays a cubic metre.
	 */
	public function amountUnit(string $energy, Vehicle $vehicle): ?string {
		if (in_array($energy, Energy::LIQUIDS, true)) {
			return $this->to['volume_unit'] ?? $vehicle->getVolumeUnit();
		}
		if ($energy !== Energy::GAS) {
			return null;
		}
		$own = $vehicle->getGasUnit();

		return $this->to !== null && Units::hasFactor(Units::GAS, $own) && Units::hasFactor(Units::GAS, $this->to['gas_unit'])
			? $this->to['gas_unit']
			: $own;
	}

	/**
	 * A segment's or a period's figures re-expressed: its amount and distance in amountUnit() and
	 * counter(), rounded to whole thousandths and units for the screen, and its figure worked out
	 * from them unrounded, a liquid's on a distance in the reader's consumption unit. `$figure` is
	 * as ConsumptionService works it out for `$vehicle`; the caller lays the answer over it. Null
	 * where the reader's form has no figure for it, such as km/l of nothing burnt.
	 *
	 * @param array{energy: string, amount: int, distance: int, per: string, value: ?float, unit: ?string, ...} $figure
	 * @return ?Figures
	 */
	public function consumption(array $figure, Vehicle $vehicle): ?array {
		if ($this->to === null) {
			$value = $figure['value'];

			return $value === null ? null : ['amount' => $figure['amount'], 'distance' => $figure['distance'], 'per' => $figure['per'], 'value' => $value, 'unit' => $figure['unit']];
		}
		$energy = $figure['energy'];
		$per = $figure['per'];
		$counter = $this->counter($per);
		$distance = $counter === $per ? (float)$figure['distance'] : Units::convert($figure['distance'], Units::DISTANCE, $per, $counter);
		$amount = (float)$figure['amount'];
		$kind = in_array($energy, Energy::LIQUIDS, true) ? Units::VOLUME : ($energy === Energy::GAS ? Units::GAS : null);
		$unit = $this->amountUnit($energy, $vehicle);
		$own = $kind === Units::VOLUME ? $vehicle->getVolumeUnit() : $vehicle->getGasUnit();
		if ($kind !== null && $unit !== null && $unit !== $own) {
			$amount = Units::convert($amount, $kind, $own, $unit);
		}
		$raw = ConsumptionService::raw($amount, $distance, $counter);
		$form = $kind === Units::VOLUME && $counter !== 'h' ? $this->to['consumption_unit'] : null;
		$value = $form === null ? $raw : Units::consumption($raw, (string)$unit, $counter, $form);
		if ($value === null) {
			return null;
		}

		return ['amount' => (int)round($amount), 'distance' => (int)round($distance), 'per' => $counter, 'value' => $value, 'unit' => $form];
	}
}
