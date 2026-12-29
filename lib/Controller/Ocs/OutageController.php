<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Controller\Ocs;

use OCA\NextFleet\ResponseDefinitions;
use OCA\NextFleet\Service\Entries\OutageService;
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
 * A vehicle's Status and its Outages through the OCS door: the twin of the internal
 * OutageController (docs/api.md).
 *
 * @psalm-import-type NextFleetOutage from ResponseDefinitions
 * @psalm-import-type NextFleetRefusal from ResponseDefinitions
 * @psalm-import-type NextFleetConflict from ResponseDefinitions
 * @psalm-import-type NextFleetOutageConflict from ResponseDefinitions
 */
class OutageController extends OCSController {
	use OcsAnswers;

	public function __construct(
		string $appName,
		IRequest $request,
		private OutageService $service,
		private IUserSession $session,
	) {
		parent::__construct($appName, $request);
	}

	/** OutageService does not say whether the vehicle or its outage is gone. */
	private function missing(): string {
		return 'No such vehicle or outage';
	}

	/**
	 * List a vehicle's outages
	 *
	 * The newest first. The one without an end is the vehicle's status.
	 *
	 * @param string $uuid the vehicle's uuid
	 * @return DataResponse<Http::STATUS_OK, list<NextFleetOutage>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, NextFleetRefusal, array{}>
	 * @throws OCSForbiddenException the caller may not see this vehicle
	 * @throws OCSNotFoundException no such vehicle
	 *
	 * 200: the outages
	 * 400: the request is not one this route takes
	 */
	#[NoAdminRequired]
	public function index(string $uuid): DataResponse {
		return $this->read(fn (): DataResponse => new DataResponse($this->service->list($this->userId(), $uuid)));
	}

	/**
	 * Set a vehicle's status
	 *
	 * For the owner and the managers. Starts an outage. To switch from one status to the other,
	 * name the open outage in `replaces`: it ends at the moment the new one starts.
	 *
	 * @param string $uuid the vehicle's uuid
	 * @param string|null $status required: `workshop` or `defective`
	 * @param int|null $started_at unix seconds, not in the future; left out, now
	 * @param int|null $started_at_off required: the offset of the start from UTC, in minutes
	 * @param string|null $started_at_tz the IANA time zone the start was stated in
	 * @param string|null $expected_back the day the vehicle is expected back, YYYY-MM-DD; dropped for `defective`
	 * @param string|null $workshop the workshop's name; dropped for `defective`
	 * @param string|null $note free text, which everyone who sees the vehicle reads
	 * @param string|null $replaces the uuid of the open outage, for a switch
	 * @param int|null $updated_at required with `replaces`: the `updated_at` of the open outage the client read
	 * @param string|null $client_uuid a uuid of the client's for the new outage: a retry under it answers that outage
	 * @return DataResponse<Http::STATUS_CREATED, NextFleetOutage, array{}>|DataResponse<Http::STATUS_OK, NextFleetOutage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, NextFleetRefusal, array{}>|DataResponse<Http::STATUS_CONFLICT, NextFleetOutageConflict, array{}>|DataResponse<Http::STATUS_PRECONDITION_FAILED, NextFleetConflict, array{}>
	 * @throws OCSForbiddenException the caller may not edit the vehicle
	 * @throws OCSNotFoundException no such vehicle
	 *
	 * 201: the outage
	 * 200: the outage an earlier call under the same `client_uuid` wrote
	 * 400: a field is not what it holds, the vehicle is disposed of (`reason` `disposed`) or has this status already (`same_status`), or the start is in the future (`in_future`)
	 * 409: another outage is open and `replaces` does not name it, or one covers part of the time
	 * 412: the outage to replace changed since it was read, or is not the open one
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function create(string $uuid, mixed $status = null, mixed $started_at = null, mixed $started_at_off = null, mixed $started_at_tz = null, mixed $expected_back = null, mixed $workshop = null, mixed $note = null, mixed $replaces = null, mixed $updated_at = null, mixed $client_uuid = null): DataResponse {
		return $this->outOfUse(fn (): DataResponse => $this->created(
			fn (): array => $this->service->set($this->userId(), $uuid, $this->request->getParams()),
			Http::STATUS_CREATED,
		));
	}

	/**
	 * Change an outage
	 *
	 * For the owner and the managers. A field left out stays, and so does the status: to change
	 * that, set a new one.
	 *
	 * @param string $uuid the vehicle's uuid
	 * @param string $outage the outage's uuid
	 * @param int|null $updated_at required: the `updated_at` the client read
	 * @param int|null $started_at unix seconds, not in the future
	 * @param int|null $started_at_off required with `started_at`: the offset of the start from UTC, in minutes
	 * @param string|null $started_at_tz the IANA time zone the start was stated in; read with `started_at`
	 * @param int|null $ended_at unix seconds, not in the future; only for an outage that is over
	 * @param int|null $ended_at_off required with `ended_at`: the offset of the end from UTC, in minutes
	 * @param string|null $ended_at_tz the IANA time zone the end was stated in; read with `ended_at`
	 * @param string|null $expected_back the day the vehicle is expected back, YYYY-MM-DD; dropped for `defective`
	 * @param string|null $workshop the workshop's name; dropped for `defective`
	 * @param string|null $note free text, which everyone who sees the vehicle reads
	 * @return DataResponse<Http::STATUS_OK, NextFleetOutage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, NextFleetRefusal, array{}>|DataResponse<Http::STATUS_CONFLICT, NextFleetOutageConflict, array{}>|DataResponse<Http::STATUS_PRECONDITION_FAILED, NextFleetConflict, array{}>
	 * @throws OCSForbiddenException the caller may not edit the vehicle
	 * @throws OCSNotFoundException no such vehicle or outage
	 *
	 * 200: the outage as it now stands
	 * 400: a field is not what it holds, or the start or the end is in the future (`reason` `in_future`), or the end is before the start (`ends_before_start`)
	 * 409: another outage covers part of the time
	 * 412: the outage changed since it was read
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function update(string $uuid, string $outage, mixed $updated_at = null, mixed $started_at = null, mixed $started_at_off = null, mixed $started_at_tz = null, mixed $ended_at = null, mixed $ended_at_off = null, mixed $ended_at_tz = null, mixed $expected_back = null, mixed $workshop = null, mixed $note = null): DataResponse {
		return $this->outOfUse(fn (): DataResponse => new DataResponse(
			$this->service->update($this->userId(), $uuid, $outage, $this->token(), $this->request->getParams()),
		));
	}

	/**
	 * End an outage
	 *
	 * For the owner and the managers. The vehicle is ready again.
	 *
	 * @param string $uuid the vehicle's uuid
	 * @param string $outage the open outage's uuid
	 * @param int|null $updated_at required: the `updated_at` the client read
	 * @param int|null $ended_at unix seconds, not in the future and not before the start; left out, now
	 * @param int|null $ended_at_off required: the offset of the end from UTC, in minutes
	 * @param string|null $ended_at_tz the IANA time zone the end was stated in
	 * @return DataResponse<Http::STATUS_OK, NextFleetOutage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, NextFleetRefusal, array{}>|DataResponse<Http::STATUS_PRECONDITION_FAILED, NextFleetConflict, array{}>
	 * @throws OCSForbiddenException the caller may not edit the vehicle
	 * @throws OCSNotFoundException no such vehicle or outage
	 *
	 * 200: the outage as it now stands
	 * 400: a field is not what it holds, the outage has ended already (`reason` `ended`), or the end is in the future (`in_future`) or before the start (`ends_before_start`)
	 * 412: the outage changed since it was read
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function end(string $uuid, string $outage, mixed $updated_at = null, mixed $ended_at = null, mixed $ended_at_off = null, mixed $ended_at_tz = null): DataResponse {
		return $this->write(fn (): DataResponse => new DataResponse(
			$this->service->end($this->userId(), $uuid, $outage, $this->token(), $this->request->getParams()),
		));
	}

	/**
	 * Delete an outage
	 *
	 * For the owner and the managers. Without its open outage the vehicle is ready. Answered with
	 * the row it left: its `updated_at` is the token the restore takes.
	 *
	 * @param string $uuid the vehicle's uuid
	 * @param string $outage the outage's uuid
	 * @param int|null $updated_at required: the `updated_at` the client read
	 * @return DataResponse<Http::STATUS_OK, NextFleetOutage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, NextFleetRefusal, array{}>|DataResponse<Http::STATUS_PRECONDITION_FAILED, NextFleetConflict, array{}>
	 * @throws OCSForbiddenException the caller may not edit the vehicle
	 * @throws OCSNotFoundException no such vehicle or outage
	 *
	 * 200: the outage as deleted
	 * 400: `updated_at` is missing
	 * 412: the outage changed since it was read
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function delete(string $uuid, string $outage, mixed $updated_at = null): DataResponse {
		return $this->write(fn (): DataResponse => new DataResponse(
			$this->service->delete($this->userId(), $uuid, $outage, $this->token()),
		));
	}

	/**
	 * Undo an outage's delete
	 *
	 * Checked against the token the delete answered; answers a new one.
	 *
	 * @param string $uuid the vehicle's uuid
	 * @param string $outage the outage's uuid
	 * @param int|null $updated_at required: the `updated_at` the delete answered
	 * @return DataResponse<Http::STATUS_OK, NextFleetOutage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST, NextFleetRefusal, array{}>|DataResponse<Http::STATUS_CONFLICT, NextFleetOutageConflict, array{}>|DataResponse<Http::STATUS_PRECONDITION_FAILED, NextFleetConflict, array{}>
	 * @throws OCSForbiddenException the caller may not edit the vehicle
	 * @throws OCSNotFoundException no such vehicle or outage
	 *
	 * 200: the outage restored, with its new `updated_at`
	 * 400: `updated_at` is missing, or the outage has no end and the vehicle is disposed of (`reason` `disposed`)
	 * 409: another outage covers part of the time by now
	 * 412: the outage changed since the delete, or is not deleted
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function restore(string $uuid, string $outage, mixed $updated_at = null): DataResponse {
		return $this->outOfUse(fn (): DataResponse => new DataResponse(
			$this->service->restore($this->userId(), $uuid, $outage, $this->token()),
		));
	}
}
