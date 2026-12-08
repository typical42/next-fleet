<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Controller\Ocs;

use OCA\NextFleet\ResponseDefinitions;
use OCA\NextFleet\Service\Units\UnitChange;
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
 * A vehicle's unit change through the OCS door: the twin of the internal UnitController, over the
 * same service calls (docs/api.md).
 *
 * @psalm-import-type NextFleetVehicle from ResponseDefinitions
 * @psalm-import-type NextFleetUnitPreview from ResponseDefinitions
 * @psalm-import-type NextFleetUnitChange from ResponseDefinitions
 * @psalm-import-type NextFleetRefusal from ResponseDefinitions
 * @psalm-import-type NextFleetConflict from ResponseDefinitions
 */
class UnitController extends OCSController {
	use OcsAnswers;

	public function __construct(
		string $appName,
		IRequest $request,
		private UnitChange $service,
		private IUserSession $session,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * What a unit change would do
	 *
	 * Written nowhere. Only the owner. Each unit left out or unchanged stays.
	 *
	 * @param string $uuid the vehicle
	 * @param string|null $odo_unit the counter unit: km, mi or h
	 * @param string|null $volume_unit l, us_gal or uk_gal
	 * @param string|null $gas_unit kg, m3 or gge
	 * @param string|null $convert the unit columns whose values convert, comma-separated; every other changed unit is relabelled, its numbers kept. Hours and m3 only relabel
	 * @return DataResponse<Http::STATUS_OK, NextFleetUnitPreview, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, NextFleetRefusal, array{}>
	 * @throws OCSForbiddenException the caller does not own this vehicle
	 * @throws OCSNotFoundException no such vehicle
	 *
	 * 200: what the change would do
	 * 400: no unit changes, a unit is not one, or a conversion is refused: `logbook_kept` for a vehicle that keeps a logbook
	 */
	#[NoAdminRequired]
	public function preview(string $uuid, mixed $odo_unit = null, mixed $volume_unit = null, mixed $gas_unit = null, mixed $convert = null): DataResponse {
		return $this->read(fn (): DataResponse => new DataResponse($this->service->preview($this->userId(), $uuid, $this->request->getParams())));
	}

	/**
	 * Change a vehicle's units
	 *
	 * Only the owner. A relabel keeps every number; a conversion changes each value once, rounded
	 * half up to the whole unit or thousandth it is stored in, gives each changed row a new
	 * `updated_at` and an audit row. Under Logbook Mode only a relabel is taken. The answer names
	 * the change by `change`, which its undo sends back.
	 *
	 * @param string $uuid the vehicle
	 * @param int|null $updated_at the vehicle's, as read
	 * @param string|null $odo_unit the counter unit: km, mi or h
	 * @param string|null $volume_unit l, us_gal or uk_gal
	 * @param string|null $gas_unit kg, m3 or gge
	 * @param list<string>|null $convert the unit columns whose values convert; every other changed unit is relabelled
	 * @return DataResponse<Http::STATUS_OK, NextFleetUnitChange, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, NextFleetRefusal, array{}>|DataResponse<Http::STATUS_PRECONDITION_FAILED, NextFleetConflict, array{}>
	 * @throws OCSForbiddenException the caller does not own this vehicle
	 * @throws OCSNotFoundException no such vehicle
	 *
	 * 200: the vehicle in its new units, and the change's id
	 * 400: as for the preview
	 * 412: the vehicle or one of its rows changed since it was read
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function change(string $uuid, mixed $updated_at = null, mixed $odo_unit = null, mixed $volume_unit = null, mixed $gas_unit = null, mixed $convert = null): DataResponse {
		return $this->write(function () use ($uuid): DataResponse {
			['vehicle' => $vehicle, 'change' => $change] = $this->service->change($this->userId(), $uuid, $this->token(), $this->request->getParams());

			return new DataResponse(['vehicle' => $vehicle->jsonSerialize(), 'change' => $change]);
		});
	}

	/**
	 * Undo a vehicle's unit change
	 *
	 * Only the owner, and only until a value in one of the vehicle's units changes: a new row that
	 * holds one, such a value changed, or a unit or the tank edited. `ended` in the refusal says
	 * which. Every converted value gets back what it was. With `change`, only that change is taken
	 * back: a newer one made since ends the undo, as a unit edited does, and one already undone
	 * answers the vehicle as it stands. Without, the newest change.
	 *
	 * @param string $uuid the vehicle
	 * @param int|null $updated_at the vehicle's, as read
	 * @param int|null $change the change to take back, as the change answered it; left out, the newest
	 * @return DataResponse<Http::STATUS_OK, NextFleetVehicle, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, NextFleetRefusal, array{}>|DataResponse<Http::STATUS_PRECONDITION_FAILED, NextFleetConflict, array{}>
	 * @throws OCSForbiddenException the caller does not own this vehicle
	 * @throws OCSNotFoundException no such vehicle
	 *
	 * 200: the vehicle in its former units
	 * 400: `not_undoable`, there is no change to undo or a value in a unit changed since (`ended` says which); `logbook_kept`, as for the change, the way back being a conversion too
	 * 412: the vehicle changed since it was read
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function undo(string $uuid, mixed $updated_at = null, mixed $change = null): DataResponse {
		return $this->write(fn (): DataResponse => new DataResponse(
			$this->service->undo($this->userId(), $uuid, $this->token(), $this->unitChange())->jsonSerialize(),
		));
	}
}
