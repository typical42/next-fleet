<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Support;

use OCA\NextFleet\Service\Support\Catalogues;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IUser;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;

/**
 * The app's words in a language named outside a request: mail, notices, the data export. What
 * core would fill in itself (`Factory::findLanguage()`, `findLocale()`) is the request account's,
 * so every fallback is the reader's or the instance's, asked explicitly. A code core cannot load
 * is never asked: core would cache the language it falls to with this reader's locale.
 */
class CataloguesTest extends TestCase {
	/** @var list<array{string, ?string, ?string}> the app's catalogues asked */
	private array $asked = [];
	/** @var list<array{string, ?string, ?string}> core's own, asked to learn what it loads */
	private array $probed = [];

	public function testARegionalCodeCoreCannotLoadIsNotAskedButItsLanguage(): void {
		$l = $this->catalogues(stripsUnderscore: true, locale: 'de_AT')->ofLanguage('de_DE', 'bea');

		$this->assertSame('de', $l->getLanguageCode());
		$this->assertSame([['nextfleet', 'de', 'de_AT']], $this->asked);
		$this->assertSame([['lib', 'de_DE', null]], $this->probed);
	}

	public function testARegionalCodeCoreLoadsIsKept(): void {
		$l = $this->catalogues(stripsUnderscore: false, locale: 'de_AT')->ofLanguage('de_DE', 'bea');

		$this->assertSame('de_DE', $l->getLanguageCode());
		$this->assertSame([['nextfleet', 'de_DE', 'de_AT']], $this->asked);
	}

	public function testCoreIsProbedOncePerProcess(): void {
		$catalogues = $this->catalogues(stripsUnderscore: true);
		$catalogues->ofLanguage('de_DE', 'bea');
		$catalogues->ofLanguage('de_DE', 'bea');

		$this->assertCount(1, $this->probed);
	}

	public function testACodeWithNoRegionNeedsNoProbe(): void {
		$this->catalogues(stripsUnderscore: true)->ofLanguage('de', 'bea');

		$this->assertSame([], $this->probed);
	}

	/** Left to core, a language with no words reads as the request account's (`findLanguage()`). */
	public function testALanguageWithNoWordsGetsTheInstancesDefaultNotTheActors(): void {
		$l = $this->catalogues(stripsUnderscore: false, actor: 'de_DE', defaultLanguage: 'de', locale: 'fr_FR')->ofLanguage('fr', 'bea');

		$this->assertSame('de', $l->getLanguageCode());
		$this->assertSame([['nextfleet', 'de', 'fr_FR']], $this->asked);
	}

	public function testALanguageWithNoWordsAndNoInstanceDefaultGetsEnglish(): void {
		$l = $this->catalogues(stripsUnderscore: false, actor: 'de_DE', locale: 'fr_FR')->ofLanguage('fr', 'bea');

		$this->assertSame('en', $l->getLanguageCode());
		$this->assertSame([['nextfleet', 'en', 'fr_FR']], $this->asked);
	}

	/** Neither the code nor its language has words: the instance's default, itself by its base. */
	public function testARegionalCodeWithNoWordsAtAllGetsTheDefaultByItsBase(): void {
		$l = $this->catalogues(stripsUnderscore: true, defaultLanguage: 'de_DE', locale: 'pt_BR')->ofLanguage('pt_BR', 'bea');

		$this->assertSame('de', $l->getLanguageCode());
		$this->assertSame([['nextfleet', 'de', 'pt_BR']], $this->asked);
	}

	/** A forced language (`force_language`) answers every ask, the last one too. */
	public function testAForcedLanguageIsAnswered(): void {
		$l = $this->catalogues(stripsUnderscore: false, forced: 'de', locale: 'fr_FR')->ofLanguage('pt_BR', 'bea');

		$this->assertSame('de', $l->getLanguageCode());
		$this->assertSame([['nextfleet', 'en', 'fr_FR']], $this->asked);
	}

	public function testAForcedLanguageThatIsTheBaseIsTakenAtTheBase(): void {
		$l = $this->catalogues(stripsUnderscore: true, forced: 'de', locale: 'fr_FR')->ofLanguage('de_DE', 'bea');

		$this->assertSame('de', $l->getLanguageCode());
		$this->assertSame([['nextfleet', 'de', 'fr_FR']], $this->asked);
	}

	public function testAnAccountReadsItsOwnLanguageAndLocale(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('bea');

		$l = $this->catalogues(stripsUnderscore: false, language: 'de_DE', locale: 'de_CH')->of($user);

		$this->assertSame('de_DE', $l->getLanguageCode());
		$this->assertSame([['nextfleet', 'de_DE', 'de_CH']], $this->asked);
	}

	/** Left to core, an account with no locale reads in the request account's (`findLocale()`). */
	public function testAnAccountWithNoLocaleGetsTheInstancesLocale(): void {
		$this->catalogues(stripsUnderscore: false, defaultLocale: 'de_AT')->ofLanguage('de_DE', 'bea');

		$this->assertSame([['nextfleet', 'de_DE', 'de_AT']], $this->asked);
	}

	public function testWithNoLocaleAnywhereTheLanguageIsTheLocale(): void {
		$this->catalogues(stripsUnderscore: false)->ofLanguage('de_DE', 'bea');

		$this->assertSame([['nextfleet', 'de_DE', 'de_DE']], $this->asked);
	}

	/** English words with French dates would mix two languages in one line. */
	public function testWithNoLocaleTheLocaleIsTheLanguageOfTheWords(): void {
		$this->catalogues(stripsUnderscore: false)->ofLanguage('fr', 'bea');

		$this->assertSame([['nextfleet', 'en', 'en']], $this->asked);
	}

	public function testALocaleCoreDoesNotKnowIsPassedOver(): void {
		$this->catalogues(stripsUnderscore: false, locale: 'xx_YY', defaultLocale: 'de_AT')->ofLanguage('de_DE', 'bea');

		$this->assertSame([['nextfleet', 'de_DE', 'de_AT']], $this->asked);
	}

	/**
	 * @param list<string> $has the languages the app's catalogue holds; English always
	 * @param string $actor what core's `findLanguage()` answers: the request account's language
	 */
	private function catalogues(
		bool $stripsUnderscore,
		array $has = ['de', 'de_DE'],
		string $language = 'en',
		string $locale = '',
		string $defaultLanguage = '',
		string $defaultLocale = '',
		string $actor = 'en',
		?string $forced = null,
	): Catalogues {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnMap([['bea', 'core', 'locale', '', $locale]]);
		$config->method('getSystemValueString')->willReturnMap([
			['default_language', '', $defaultLanguage],
			['default_locale', '', $defaultLocale],
		]);
		$has[] = 'en';
		$factory = $this->createMock(IFactory::class);
		$factory->method('getUserLanguage')->willReturn($language);
		$factory->method('languageExists')->willReturnCallback(static fn (?string $app, string $code): bool => in_array($code, $has, true));
		$factory->method('localeExists')->willReturnCallback(static fn (string $code): bool => $code !== 'xx_YY');
		$factory->method('get')->willReturnCallback(function (string $app, ?string $language = null, ?string $locale = null) use ($stripsUnderscore, $has, $actor, $forced): IL10N {
			if ($app === 'nextfleet') {
				$this->asked[] = [$app, $language, $locale];
			} else {
				$this->probed[] = [$app, $language, $locale];
			}
			$cleaned = $stripsUnderscore ? str_replace('_', '', (string)$language) : $language;
			$l = $this->createMock(IL10N::class);
			$l->method('getLanguageCode')->willReturn($forced ?? (in_array($cleaned, $has, true) ? $cleaned : $actor));

			return $l;
		});

		return new Catalogues($factory, $config);
	}
}
