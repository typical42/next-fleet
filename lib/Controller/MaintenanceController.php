<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Controller;

use OCA\NextFleet\Service\Entries\MaintenanceService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The Maintenance Records that hang off one vehicle. Every rule lives in MaintenanceService,
 * including the access check.
 */
class MaintenanceController extends Controller {
	use EntryAnswers;

	public function __construct(
		string $appName,
		IRequest $request,
		private MaintenanceService $service,
		private IUserSession $session,
	) {
		parent::__construct($appName, $request);
	}

	/** MaintenanceService does not say whether the vehicle or its maintenance record is gone. */
	private function missing(): string {
		return 'No such vehicle or maintenance record';
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function create(string $uuid): DataResponse {
		return $this->answer(fn (): DataResponse => new DataResponse(
			$this->service->record($this->userId(), $uuid, $this->request->getParams()),
			Http::STATUS_CREATED,
		));
	}

	/**
	 * What the sheet fills in before the person types anything: the VAT rate on the day of the
	 * work, and the vendors this vehicle has used.
	 */
	#[NoAdminRequired]
	public function prefill(string $uuid): DataResponse {
		return $this->answer(fn (): DataResponse => new DataResponse(
			$this->service->prefill($this->userId(), $uuid, $this->request->getParams()),
		));
	}

	/**
	 * @param string $record the record's uuid
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function update(string $uuid, string $record): DataResponse {
		return $this->checked(fn (int $token): array => $this->service->update($this->userId(), $uuid, $record, $token, $this->request->getParams()));
	}

	/**
	 * @param string $record the record's uuid
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function delete(string $uuid, string $record): DataResponse {
		return $this->checked(fn (int $token): array => $this->service->delete($this->userId(), $uuid, $record, $token));
	}

	/**
	 * @param string $record the record's uuid
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function restore(string $uuid, string $record): DataResponse {
		return $this->checked(fn (int $token): array => $this->service->restore($this->userId(), $uuid, $record, $token));
	}
}
