<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Figures;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\TripMapper;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Jurisdiction\MileageClaim;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCA\NextFleet\Service\Support\LocalYear;
use OCA\NextFleet\Service\Units\Units;
use OCP\IDateTimeZone;
use Psr\Log\LoggerInterface;

/**
 * One reader's mileage claim on one vehicle for one year: the business trips they entered, each
 * valued at its jurisdiction's rate on the day it set off. What is valued and how is decided
 * here; the country only lays it out (`IClaimRenderer`, docs/architecture.md#the-mileage-claim).
 */
class MileageClaimExport {
	public function __construct(
		private VehicleGate $gate,
		private TripMapper $trips,
		private Jurisdictions $jurisdictions,
		private Completeness $completeness,
		private LoggerInterface $logger,
		private LogbookPeriods $modePeriods,
		private IDateTimeZone $zone,
	) {
	}

	/**
	 * The printable page, or null where there is no claim: the jurisdiction states no rate or
	 * prints no claim, or the vehicle counts hours. A trip in another distance than the rate pays
	 * for is valued by its own distance converted and rounded alone, so the lines add up. Reading it takes seeing the costs, because it
	 * puts a money value on the trips.
	 *
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not see this vehicle's costs
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 */
	public function year(string $userId, string $vehicleUuid, int $year): ?string {
		$vehicle = $this->modePeriods->ofYear($this->gate->reach($userId, VehicleAccess::COSTS, $vehicleUuid), $year);
		$jurisdiction = $this->jurisdictions->get($vehicle->getJurisdiction());
		$rates = $jurisdiction->rates();
		$renderer = $jurisdiction->claimRenderer();
		if ($rates === null || $renderer === null || !Units::hasFactor(Units::DISTANCE, $vehicle->getOdoUnit())) {
			return null;
		}

		// Logged as the logbook is (docs/security.md): it lists where the driver went.
		$this->logger->info('Mileage claim export', [
			'app' => Application::APP_ID,
			'user' => $userId,
			'vehicle' => $vehicleUuid,
			'year' => $year,
		]);

		[$start, $end] = LocalYear::window($year);
		// Voided trips were not driven as far as a claim goes, and a commute is a different
		// deduction under different rules: a sum mixing them is wrong where nobody can see it. A
		// claim is personal, so on a shared car the owner's must not carry the partner's trips.
		$trips = array_filter(
			$this->trips->findAnyStartedBetween((int)$vehicle->getId(), $start, $end),
			static fn (Trip $trip): bool => $trip->getDeletedAt() === null
				&& $trip->getCategory() === Trip::BUSINESS
				&& $trip->getCreatedBy() === $userId
				&& LocalYear::holds($year, $trip->getStartedAt(), $trip->getStartedAtOff()),
		);

		$lines = [];
		$total = null;
		$sum = null;
		$unit = $rates->mileageUnit();
		$missingOf = $this->completeness->missing($vehicle);
		foreach ($trips as $trip) {
			$read = $trip->travelled();
			$distance = $read === null ? null : Units::whole($read, Units::DISTANCE, $vehicle->getOdoUnit(), $unit);
			$rate = $rates->mileageRateAt($vehicle->getVehicleType(), Jurisdictions::localTime($trip->getStartedAt(), $trip->getStartedAtOff()));
			// Rounded per line, so the lines printed add up to the sum printed.
			$amount = $distance === null || $rate === null ? null : self::cents($distance * $rate);
			// The Finanzamt takes neither a trip that leaves a required field unstated nor one
			// worked out from the counter rather than recorded as driven: listed, never summed.
			$missing = $missingOf($trip);
			$reconciled = $trip->getReconciled();
			if ($amount !== null && $missing === [] && !$reconciled) {
				$total = ($total ?? 0) + $amount;
				$sum = ($sum ?? 0) + $distance;
			}
			$lines[] = ['trip' => $trip, 'read' => $read, 'distance' => $distance, 'rate' => $rate, 'amount' => $amount, 'missing' => $missing, 'reconciled' => $reconciled];
		}

		$zone = $this->zone->getTimeZone();
		$unitChanges = LogbookPeriods::onPage($this->modePeriods->counterUnits($vehicle), $year, $zone, array_values($trips));

		return $renderer->render(new MileageClaim($vehicle, $year, $lines, $total, $sum, $rates->mileageSourceUrl(), $unit, $unitChanges, $zone));
	}

	/**
	 * Tenths of a cent to cents, half up on the absolute value: `intdiv` alone truncates towards
	 * zero, which rounds a negative half the other way.
	 */
	private static function cents(int $tenths): int {
		$cents = intdiv(abs($tenths) + 5, 10);

		return $tenths < 0 ? -$cents : $cents;
	}
}
