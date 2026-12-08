<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Controller;

use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Service\Entries\TripService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The trips that hang off one vehicle. Every rule lives in TripService, including the access
 * check.
 */
class TripController extends Controller {
	use EntryAnswers;

	public function __construct(
		string $appName,
		IRequest $request,
		private TripService $service,
		private IUserSession $session,
	) {
		parent::__construct($appName, $request);
	}

	/** TripService does not say whether the vehicle, the trip or the booking it is logged from is gone. */
	private function missing(): string {
		return 'No such vehicle, trip or booking';
	}

	/**
	 * Answers with the row the server wrote, so the sheet learns what it was given rather than
	 * assuming what it sent - `reconciled` is not a field a client fills in.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function create(string $uuid): DataResponse {
		return $this->answer(fn (): DataResponse => new DataResponse(
			$this->service->record($this->userId(), $uuid, $this->request->getParams()),
			Http::STATUS_CREATED,
		));
	}

	/**
	 * What the sheet completes route and purpose from (this vehicle's own trips) and partner from
	 * (the owner's whole list, this vehicle's first).
	 */
	#[NoAdminRequired]
	public function prefill(string $uuid): DataResponse {
		return $this->answer(fn (): DataResponse => new DataResponse($this->service->prefill($this->userId(), $uuid)));
	}

	/**
	 * An edit, allowed whenever it arrives: under Logbook Mode its audit row says whether it came
	 * after the ruleset's lock delay (docs/architecture.md#logbook-mode), and the answer is the row as
	 * it now stands, with the token the next write is checked against.
	 *
	 * @param string $trip the trip's uuid
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function update(string $uuid, string $trip): DataResponse {
		return $this->checked(fn (int $token): Trip => $this->service->update($this->userId(), $uuid, $trip, $token, $this->request->getParams()));
	}

	/**
	 * A delete voids (docs/architecture.md#logbook-mode), and answers with the row it left behind so
	 * the undo toast holds the token the restore is checked against.
	 *
	 * @param string $trip the trip's uuid
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function delete(string $uuid, string $trip): DataResponse {
		return $this->checked(fn (int $token): Trip => $this->service->delete($this->userId(), $uuid, $trip, $token));
	}

	/**
	 * @param string $trip the trip's uuid
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function restore(string $uuid, string $trip): DataResponse {
		return $this->checked(fn (int $token): Trip => $this->service->restore($this->userId(), $uuid, $trip, $token));
	}

	/**
	 * Closes one Gap as one Reconciliation Trip (docs/architecture.md#logbook-mode), and answers with
	 * that trip. The Gap is named by the trip whose claim opened it; the kilometres and the two
	 * moments are what the driver confirmed, and the service closes nothing that no longer matches
	 * them.
	 *
	 * @param string $trip the uuid of the trip whose claim opened the Gap
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function reconcile(string $uuid, string $trip): DataResponse {
		return $this->answer(fn (): DataResponse => new DataResponse(
			$this->service->reconcile($this->userId(), $uuid, $trip, ...$this->gap()),
			Http::STATUS_CREATED,
		));
	}
}
