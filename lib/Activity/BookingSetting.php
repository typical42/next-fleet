<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Activity;

class BookingSetting extends Setting {
	public const TYPE = 'nextfleet_bookings';

	public function getIdentifier(): string {
		return self::TYPE;
	}

	public function getName(): string {
		return $this->l->t('Bookings');
	}

	public function getPriority(): int {
		return 70;
	}
}
