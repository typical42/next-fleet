<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Activity;

class StatusSetting extends Setting {
	public const TYPE = 'nextfleet_status';

	public function getIdentifier(): string {
		return self::TYPE;
	}

	public function getName(): string {
		return $this->l->t('Vehicle status');
	}

	public function getPriority(): int {
		return 74;
	}
}
