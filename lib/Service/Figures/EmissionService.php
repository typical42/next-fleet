<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Figures;

use OCA\NextFleet\Db\Energy;
use OCA\NextFleet\Db\EnergyMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Service\Units\Units;

/**
 * The CO₂ a vehicle's fill-ups gave off in a period, always an estimate
 * (docs/architecture.md#numbers-consumption-cost-emissions).
 *
 * @psalm-import-type NextFleetCo2 from \OCA\NextFleet\ResponseDefinitions as Co2
 */
class EmissionService {
	public function __construct(
		private EnergyMapper $energy,
		private Jurisdictions $jurisdictions,
	) {
	}

	/**
	 * Grams of CO₂, or null for a vehicle whose country states no factors: unavailable, never
	 * zero. `grams` is null for a period with nothing burnt. A fill-up whose factor is not stated
	 * leaves the sum and sets `unstated`. `grid` is the factor the charges were read at, null when
	 * there were none; a person's own has no year and no source.
	 *
	 * @param ?int $personalGrid grams per kWh this person stated, or null for the country's
	 * @return ?Co2
	 */
	public function of(Vehicle $vehicle, int $from, int $to, ?int $personalGrid): ?array {
		$rates = $this->jurisdictions->get($vehicle->getJurisdiction())->rates();
		if ($rates === null) {
			return null;
		}
		$grid = $personalGrid !== null
			? ['grams' => $personalGrid, 'year' => null, 'source' => null]
			: $rates->gridFactor();

		$grams = null;
		$unstated = false;
		$charged = false;
		foreach ($this->energy->findBetween((int)$vehicle->getId(), $from, $to) as $fill) {
			if ($fill->getEnergy() === 'electric') {
				$charged = true;
				$factor = $grid['grams'] ?? null;
			} elseif ($fill->getEnergy() === Energy::GAS && !Units::hasFactor(Units::GAS, $vehicle->getGasUnit())) {
				// A volume of gas has no mass without its pressure, so no factor applies to it.
				$factor = null;
			} else {
				$factor = $rates->emissionFactorAt($fill->getEnergy(), Jurisdictions::localTime($fill->getFilledAt(), $fill->getFilledAtOff()));
			}
			if ($factor === null) {
				$unstated = true;
				continue;
			}
			// Thousandths of a litre × grams per litre, thousandths of a kilogram × grams per
			// kilogram, or watt-hours × grams per kWh: a thousandth each way. A liquid or a gas in
			// another unit is worked out in litres or kilograms first.
			$grams = ($grams ?? 0) + match (true) {
				in_array($fill->getEnergy(), Energy::LIQUIDS, true) => (int)round(Units::convert($fill->getAmount(), Units::VOLUME, $vehicle->getVolumeUnit(), 'l') * $factor / 1000),
				$fill->getEnergy() === Energy::GAS => (int)round(Units::convert($fill->getAmount(), Units::GAS, $vehicle->getGasUnit(), 'kg') * $factor / 1000),
				default => intdiv($fill->getAmount() * $factor + 500, 1000),
			};
		}

		return [
			'grams' => $grams,
			'unstated' => $unstated,
			'source' => $rates->emissionSourceUrl(),
			'year' => $rates->emissionSourceYear(),
			'grid' => $charged ? $grid : null,
		];
	}
}
