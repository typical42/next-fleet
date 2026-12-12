<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Activity;

use OCP\Activity\ActivitySettings;
use OCP\IL10N;

/**
 * One type of Activity Row, as the reader chooses it in the Activity app's settings: always in the
 * stream, by mail only if they ask, and never as a push. NextFleet's own notifications already are
 * the push, and a second one of the same event would be noise.
 */
abstract class Setting extends ActivitySettings {
	public function __construct(
		protected IL10N $l,
	) {
	}

	public function getGroupIdentifier(): string {
		return 'nextfleet';
	}

	public function getGroupName(): string {
		// A product name, the same in every language.
		return 'NextFleet';
	}

	public function canChangeNotification(): bool {
		return false;
	}

	public function isDefaultEnabledNotification(): bool {
		return false;
	}
}
