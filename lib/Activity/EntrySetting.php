<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Activity;

class EntrySetting extends Setting {
	public const TYPE = 'nextfleet_entries';

	public function getIdentifier(): string {
		return self::TYPE;
	}

	public function getName(): string {
		return $this->l->t('Entries');
	}

	public function getPriority(): int {
		return 71;
	}
}
