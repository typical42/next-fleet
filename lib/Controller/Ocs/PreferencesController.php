<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Controller\Ocs;

use OCA\NextFleet\ResponseDefinitions;
use OCA\NextFleet\Service\Account\PreferencesService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The caller's own settings through the OCS door: the twin of the internal PreferencesController
 * (docs/api.md). No token: a user's own setting has no second writer to lose a race against.
 *
 * @psalm-import-type NextFleetPreferences from ResponseDefinitions
 * @psalm-import-type NextFleetRefusal from ResponseDefinitions
 */
class PreferencesController extends OCSController {
	use OcsAnswers;

	public function __construct(
		string $appName,
		IRequest $request,
		private PreferencesService $service,
		private IUserSession $session,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Get the caller's preferences
	 *
	 * And the jurisdictions they may choose from.
	 *
	 * @return DataResponse<Http::STATUS_OK, NextFleetPreferences, array{}>
	 *
	 * 200: the preferences
	 */
	#[NoAdminRequired]
	public function index(): DataResponse {
		return new DataResponse($this->service->forUser($this->userId()));
	}

	/**
	 * Change the caller's preferences
	 *
	 * Writes the preferences the request names and leaves the rest; one refused leaves all
	 * unchanged.
	 *
	 * @param string|null $jurisdiction the country new vehicles are kept under, such as de
	 * @param string|null $odo_unit the counter unit new vehicles take: km or mi
	 * @param string|null $volume_unit the volume unit new vehicles take: l, us_gal or uk_gal
	 * @param string|null $gas_unit the gas unit new vehicles take: kg, m3 or gge
	 * @param string|null $consumption_unit the consumption unit new vehicles take: l_100km, km_l, mpg_us or mpg_uk
	 * @param list<string>|null $dismissed_hints vehicles whose completeness hint is dismissed, by uuid, added to those stored
	 * @param list<string>|null $dismissed_logbook_hints vehicles whose Logbook Mode question is answered, by uuid, added to those stored
	 * @param list<string>|null $dismissed_unit_hints vehicles whose question about their units is answered, by uuid, added to those stored
	 * @param bool|null $reclaim_vat the caller reclaims VAT, so figures are net
	 * @param string|null $kpi_period last-12, this-year, last-year or month
	 * @param string|null $figure_units what Statistics and Partners show figures in: mine or vehicle
	 * @param int|null $grid_factor grams of CO₂ per kWh from the caller's tariff, 0 to 2000; null for the country's
	 * @param int|null $inbox_folder the id of a folder in the caller's Files; null for none
	 * @param bool|null $booking_approval bookings wait for an answer on every vehicle of the caller's whose booking_approval_rule is default; turned off, what waits there is approved
	 * @return DataResponse<Http::STATUS_OK, NextFleetPreferences, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, NextFleetRefusal, array{}>
	 * @throws OCSForbiddenException never: no vehicle is named; listed because every read can answer it
	 * @throws OCSNotFoundException never: no vehicle is named; listed because every read can answer it
	 *
	 * 200: the preferences as they now stand
	 * 400: a preference is not one of the answers it takes; the message names it
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function update(
		mixed $jurisdiction = null,
		mixed $odo_unit = null,
		mixed $volume_unit = null,
		mixed $gas_unit = null,
		mixed $consumption_unit = null,
		mixed $dismissed_hints = null,
		mixed $dismissed_logbook_hints = null,
		mixed $dismissed_unit_hints = null,
		mixed $reclaim_vat = null,
		mixed $kpi_period = null,
		mixed $figure_units = null,
		mixed $grid_factor = null,
		mixed $inbox_folder = null,
		mixed $booking_approval = null,
	): DataResponse {
		return $this->read(fn (): DataResponse => new DataResponse($this->service->write($this->userId(), $this->request->getParams())));
	}
}
