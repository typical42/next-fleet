<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Units;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Service\Units\UnitDefaults;
use OCA\NextFleet\Tests\Stub\RegisteredProfiles;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;

/**
 * What a new vehicle takes when its request names nothing: the units, the currency and the
 * Jurisdiction of the region of its owner's locale, unless the owner stored a choice
 * (docs/adr/0014-a-measured-value-keeps-its-unit.md).
 */
class UnitDefaultsTest extends TestCase {
	private const USER = 'alice';

	/** Nextcloud's own settings, as the double holds them. @var array<string, string> */
	private array $system = [];
	/** The user's `core` settings: `locale` and `lang`. @var array<string, string> */
	private array $core = [];
	/** The user's settings in this app. @var array<string, string> */
	private array $own = [];
	/** What Nextcloud answers for the user's language with none stored. */
	private string $language = 'en';

	private function defaults(): UnitDefaults {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(
			fn (string $key, mixed $default): mixed => $this->system[$key] ?? $default,
		);
		$config->method('getSystemValueString')->willReturnCallback(
			fn (string $key, string $default): string => $this->system[$key] ?? $default,
		);
		$config->method('getUserValue')->willReturnCallback(
			function (string $userId, string $appId, string $key, mixed $default): mixed {
				$this->assertSame(self::USER, $userId);

				return match ($appId) {
					'core' => $this->core[$key] ?? $default,
					Application::APP_ID => $this->own[$key] ?? $default,
				};
			},
		);
		$user = $this->createMock(IUser::class);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->with(self::USER)->willReturn($user);
		$l10n = $this->createMock(IFactory::class);
		$l10n->method('getUserLanguage')->with($user)->willReturnCallback(fn (): string => $this->core['lang'] ?? $this->language);

		return new UnitDefaults($config, $l10n, $users, RegisteredProfiles::jurisdictions());
	}

	/** @return iterable<string, array{string, array<string, string>, ?string}> locale, defaults, currency */
	public static function locales(): iterable {
		yield 'the United States' => ['en_US', ['jurisdiction' => 'generic', 'odo_unit' => 'mi', 'volume_unit' => 'us_gal', 'gas_unit' => 'kg', 'consumption_unit' => 'mpg_us'], 'USD'];
		yield 'the United Kingdom' => ['en_GB', ['jurisdiction' => 'generic', 'odo_unit' => 'mi', 'volume_unit' => 'l', 'gas_unit' => 'kg', 'consumption_unit' => 'mpg_uk'], 'GBP'];
		yield 'Canada in French' => ['fr_CA', ['jurisdiction' => 'generic', 'odo_unit' => 'km', 'volume_unit' => 'l', 'gas_unit' => 'kg', 'consumption_unit' => 'mpg_uk'], 'CAD'];
		yield 'Japan' => ['ja_JP', ['jurisdiction' => 'generic', 'odo_unit' => 'km', 'volume_unit' => 'l', 'gas_unit' => 'kg', 'consumption_unit' => 'km_l'], 'JPY'];
		yield 'Germany' => ['de_DE', ['jurisdiction' => 'de', 'odo_unit' => 'km', 'volume_unit' => 'l', 'gas_unit' => 'kg', 'consumption_unit' => 'l_100km'], 'EUR'];
		yield 'Austria, in German, is no Germany' => ['de_AT', ['jurisdiction' => 'generic', 'odo_unit' => 'km', 'volume_unit' => 'l', 'gas_unit' => 'kg', 'consumption_unit' => 'l_100km'], 'EUR'];
		yield 'a script between language and region' => ['sr_Latn_RS', ['jurisdiction' => 'generic', 'odo_unit' => 'km', 'volume_unit' => 'l', 'gas_unit' => 'kg', 'consumption_unit' => 'l_100km'], 'RSD'];
		yield 'Kosovo, which Nextcloud offers in a code left to private use' => ['sr_Latn_XK', ['jurisdiction' => 'generic', 'odo_unit' => 'km', 'volume_unit' => 'l', 'gas_unit' => 'kg', 'consumption_unit' => 'l_100km'], 'EUR'];
		yield 'a pseudo-region has no currency' => ['en_XA', ['jurisdiction' => 'generic', 'odo_unit' => 'km', 'volume_unit' => 'l', 'gas_unit' => 'kg', 'consumption_unit' => 'l_100km'], null];
		yield 'German without a region counts as Germany' => ['de', ['jurisdiction' => 'de', 'odo_unit' => 'km', 'volume_unit' => 'l', 'gas_unit' => 'kg', 'consumption_unit' => 'l_100km'], 'EUR'];
		yield 'English without a region is no United States' => ['en', ['jurisdiction' => 'generic', 'odo_unit' => 'km', 'volume_unit' => 'l', 'gas_unit' => 'kg', 'consumption_unit' => 'l_100km'], null];
		yield 'a region that is a continent has no currency' => ['es_419', ['jurisdiction' => 'generic', 'odo_unit' => 'km', 'volume_unit' => 'l', 'gas_unit' => 'kg', 'consumption_unit' => 'l_100km'], null];
		yield 'a locale Nextcloud does not write names nothing' => ['C.UTF-8', ['jurisdiction' => 'generic', 'odo_unit' => 'km', 'volume_unit' => 'l', 'gas_unit' => 'kg', 'consumption_unit' => 'l_100km'], null];
		yield 'the unknown region has no currency' => ['en_ZZ', ['jurisdiction' => 'generic', 'odo_unit' => 'km', 'volume_unit' => 'l', 'gas_unit' => 'kg', 'consumption_unit' => 'l_100km'], null];
	}

	/**
	 * @dataProvider locales
	 * @param array<string, string> $expected
	 */
	public function testTheRegionOfTheLocaleGivesTheDefaults(string $locale, array $expected, ?string $currency): void {
		$this->core['locale'] = $locale;
		$defaults = $this->defaults();

		$this->assertSame($expected, $defaults->of(self::USER));
		$this->assertSame($currency, $defaults->currency(self::USER, $expected['jurisdiction']));
	}

	/** Nextcloud reads the locale in this order; the last step, a guess at en_US, is not ours. */
	public function testTheLocaleIsResolvedAsNextcloudResolvesIt(): void {
		$this->language = 'de';
		$this->assertSame('de', $this->defaults()->of(self::USER)['jurisdiction'], 'without a locale, the language');

		$this->core['lang'] = 'en_GB';
		$this->assertSame('mi', $this->defaults()->of(self::USER)['odo_unit'], 'the language may name a region');

		$this->system['default_locale'] = 'ja_JP';
		$this->assertSame('km_l', $this->defaults()->of(self::USER)['consumption_unit'], 'the instance default before the language');

		$this->core['locale'] = 'en_US';
		$this->assertSame('mi', $this->defaults()->of(self::USER)['odo_unit'], 'the user\'s own before the instance default');

		$this->system['force_locale'] = 'de_DE';
		$this->assertSame('km', $this->defaults()->of(self::USER)['odo_unit'], 'a forced locale before everything');
	}

	public function testAStoredChoiceWinsOverTheLocale(): void {
		$this->core['locale'] = 'en_US';
		$this->own = ['jurisdiction' => 'de', 'odo_unit' => 'km', 'volume_unit' => 'uk_gal', 'gas_unit' => 'gge', 'consumption_unit' => 'l_100km'];

		$this->assertSame(
			['jurisdiction' => 'de', 'odo_unit' => 'km', 'volume_unit' => 'uk_gal', 'gas_unit' => 'gge', 'consumption_unit' => 'l_100km'],
			$this->defaults()->of(self::USER),
		);
	}

	/** Units and Jurisdiction are independent: Germany chosen keeps the American units. */
	public function testAStoredCountryLeavesTheUnitsToTheLocale(): void {
		$this->core['locale'] = 'en_US';
		$this->own = ['jurisdiction' => 'de'];

		$this->assertSame('mi', $this->defaults()->of(self::USER)['odo_unit']);
	}

	/** A value no vehicle can take would fail every create; the counter of hours is a vehicle's, not a person's. */
	public function testAStoredUnitNoVehicleTakesIsTheLocales(): void {
		$this->core['locale'] = 'en_US';
		$this->own = ['odo_unit' => 'h', 'volume_unit' => 'barrel', 'gas_unit' => '', 'consumption_unit' => 'l_100mi'];

		$this->assertSame(
			['jurisdiction' => 'generic', 'odo_unit' => 'mi', 'volume_unit' => 'us_gal', 'gas_unit' => 'kg', 'consumption_unit' => 'mpg_us'],
			$this->defaults()->of(self::USER),
		);
	}

	/** A Jurisdiction that states a currency wins over the region's; one that states none leaves it. */
	public function testTheCurrencyIsTheJurisdictionsElseTheRegions(): void {
		$this->core['locale'] = 'en_US';

		$this->assertSame('EUR', $this->defaults()->currency(self::USER, 'de'));
		$this->assertSame('USD', $this->defaults()->currency(self::USER, 'generic'));
	}

	/** "My units" are these defaults; without a choice, figures stay in each vehicle's units, as v1 answered. */
	public function testTheChoiceOfUnitsForFiguresIsMineOrEachVehiclesOwn(): void {
		$this->core['locale'] = 'en_US';
		$defaults = $this->defaults();

		$this->assertSame('mi', $defaults->figures(self::USER, 'mine')->counter('km'));
		$this->assertSame('km', $defaults->figures(self::USER, 'vehicle')->counter('km'));
		$this->assertSame('km', $defaults->figures(self::USER, null)->counter('km'));
		$this->assertSame('km', $defaults->figures(self::USER, '')->counter('km'));
		$this->expectException(\InvalidArgumentException::class);
		$defaults->figures(self::USER, 'yours');
	}
}
