<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Activity;

use OCA\NextFleet\AppInfo\Application;
use OCP\Activity\IFilter;
use OCP\IURLGenerator;

/** "NextFleet" in the Activity app's sidebar: every type of Activity Row, nothing else. */
class Filter implements IFilter {
	private const TYPES = [BookingSetting::TYPE, EntrySetting::TYPE, ReminderSetting::TYPE, AccessSetting::TYPE, StatusSetting::TYPE];

	public function __construct(
		private IURLGenerator $urls,
	) {
	}

	public function getIdentifier(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		// A product name, the same in every language.
		return 'NextFleet';
	}

	public function getPriority(): int {
		return 70;
	}

	public function getIcon(): string {
		return $this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'app-dark.svg'));
	}

	/**
	 * @param string[] $types
	 * @return list<string>
	 */
	public function filterTypes(array $types): array {
		return array_values(array_intersect($types, self::TYPES));
	}

	/** @return list<string> */
	public function allowedApps(): array {
		return [Application::APP_ID];
	}
}
