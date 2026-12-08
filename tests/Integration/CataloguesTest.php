<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\Service\Support\Catalogues;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

/**
 * The fallbacks against the real factory: the unit test fakes which languages the app has words
 * for, and this is where core answers it.
 */
class CataloguesTest extends TestCase {
	use FormalGerman;

	public function testALanguageWithNoWordsReadsEnglishWhereTheInstanceNamesNoDefault(): void {
		if (\OCP\Server::get(IConfig::class)->getSystemValueString('default_language', '') !== '') {
			$this->markTestSkipped('The instance names a default language.');
		}

		$l = \OCP\Server::get(Catalogues::class)->ofLanguage('fr', 'nextfleet-test-nobody');

		$this->assertSame('en', $l->getLanguageCode());
	}

	public function testARegionalCodeReadsItsLanguageWhereCoreCannotLoadIt(): void {
		$l = \OCP\Server::get(Catalogues::class)->ofLanguage('de_DE', 'nextfleet-test-nobody');

		$this->assertSame(self::formalOr('de_DE', 'de'), $l->getLanguageCode());
	}
}
