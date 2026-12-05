<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Exception;

/**
 * A vehicle's unit changed after a value was recorded in it
 * (docs/adr/0014-a-measured-value-keeps-its-unit.md).
 */
class UnitInUseException extends RefusedException {
	public const REASON = 'unit_in_use';

	public function __construct(string $message) {
		parent::__construct($message, self::REASON);
	}
}
