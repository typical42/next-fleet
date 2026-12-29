<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Controller;

use OCA\NextFleet\Service\Entries\OutageService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * A vehicle's Status and its Outages. Every rule lives in OutageService, including who may read and
 * who may write.
 */
class OutageController extends Controller {
	use EntryAnswers;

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

	#[NoAdminRequired]
	public function index(string $uuid): DataResponse {
		return $this->answer(fn (): DataResponse => new DataResponse($this->service->list($this->userId(), $uuid)));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function create(string $uuid): DataResponse {
		return $this->answer(fn (): DataResponse => new DataResponse(
			$this->service->set($this->userId(), $uuid, $this->request->getParams()),
			Http::STATUS_CREATED,
		));
	}

	/**
	 * @param string $outage the outage's uuid
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function update(string $uuid, string $outage): DataResponse {
		return $this->checked(fn (int $token): array => $this->service->update($this->userId(), $uuid, $outage, $token, $this->request->getParams()));
	}

	/**
	 * @param string $outage the outage's uuid
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function end(string $uuid, string $outage): DataResponse {
		return $this->checked(fn (int $token): array => $this->service->end($this->userId(), $uuid, $outage, $token, $this->request->getParams()));
	}

	/**
	 * @param string $outage the outage's uuid
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function delete(string $uuid, string $outage): DataResponse {
		return $this->checked(fn (int $token): array => $this->service->delete($this->userId(), $uuid, $outage, $token));
	}

	/**
	 * @param string $outage the outage's uuid
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function restore(string $uuid, string $outage): DataResponse {
		return $this->checked(fn (int $token): array => $this->service->restore($this->userId(), $uuid, $outage, $token));
	}
}
