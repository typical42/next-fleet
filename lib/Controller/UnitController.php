<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Controller;

use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Service\Units\UnitChange;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * A vehicle's unit change for the web UI: its preview, the change and its undo
 * (docs/architecture.md#the-unit-change). The rules live in UnitChange.
 */
class UnitController extends Controller {
	use EntryAnswers;

	public function __construct(
		string $appName,
		IRequest $request,
		private UnitChange $service,
		private IUserSession $session,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	public function preview(string $uuid): DataResponse {
		return $this->answer(fn (): DataResponse => new DataResponse($this->service->preview($this->userId(), $uuid, $this->request->getParams())));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function change(string $uuid): DataResponse {
		return $this->checked(fn (int $token): array => $this->service->change($this->userId(), $uuid, $token, $this->request->getParams()));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function undo(string $uuid): DataResponse {
		return $this->checked(fn (int $token): Vehicle => $this->service->undo($this->userId(), $uuid, $token, $this->unitChange()));
	}
}
