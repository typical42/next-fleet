<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCP\L10N\IFactory;

/**
 * What an account set to `de_DE` reads where no request gives the language. NC 31 cannot load
 * `de_DE` by name, so it gets the informal German; a newer server the formal one
 * (docs/ui.md, "Background jobs have no request locale").
 */
trait FormalGerman {
	private static function formalOr(string $formal, string $informal): string {
		return \OCP\Server::get(IFactory::class)->get('nextfleet', 'de_DE')->getLanguageCode() === 'de_DE' ? $formal : $informal;
	}
}
