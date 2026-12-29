<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Exception;

/**
 * Another Outage of the vehicle is open, or covers part of the span. Answered with 409 and that
 * Outage, so the sheet can name it without a second read.
 *
 * @psalm-import-type NextFleetOutage from \OCA\NextFleet\ResponseDefinitions
 */
class OutageConflictException extends \RuntimeException {
	/**
	 * @param NextFleetOutage $outage
	 */
	public function __construct(
		string $message,
		public readonly array $outage,
	) {
		parent::__construct($message);
	}
}
