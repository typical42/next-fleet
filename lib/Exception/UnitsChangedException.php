<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Exception;

/**
 * The vehicle's units changed since the sheet showed them, so its numbers mean another unit now.
 * A stale write like any other, told apart by its reason so the sheet can say why
 * (docs/api.md#units-the-sheet-showed).
 */
class UnitsChangedException extends StaleUpdateException {
	public const REASON = 'units_changed';

	public readonly string $reason;

	public function __construct(string $message) {
		parent::__construct($message);
		$this->reason = self::REASON;
	}
}
