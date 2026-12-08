<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Support;

use OCA\NextFleet\AppInfo\Application;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IUser;
use OCP\L10N\IFactory;

/**
 * The app's words in a language named outside the request's own: mail, notices, the data export.
 * Every such load goes through here; the fallbacks are in docs/ui.md, "Background jobs have no
 * request locale".
 */
final class Catalogues {
	private ?bool $loadsRegional = null;

	public function __construct(
		private IFactory $factory,
		private IConfig $config,
	) {
	}

	public function of(IUser $user): IL10N {
		return $this->ofLanguage($this->factory->getUserLanguage($user), $user->getUID());
	}

	/**
	 * Each fallback is asked by name, because core's own (`Factory::findLanguage()`,
	 * `findLocale()`) take the request account's first, and a push is prepared in the request of
	 * whoever caused it.
	 *
	 * Only a code core will load is asked. Any other falls to `findLanguage()`, and core caches
	 * that language's catalogue with this reader's locale for every later reader of it.
	 */
	public function ofLanguage(string $language, string $uid): IL10N {
		$locale = $this->locale($uid);
		$default = $this->config->getSystemValueString('default_language', '');
		foreach (array_unique([$language, self::base($language), $default, self::base($default)]) as $code) {
			if ($code === '' || !$this->factory->languageExists(Application::APP_ID, $code)
				|| (str_contains($code, '_') && !$this->loadsRegional())) {
				continue;
			}
			$l = $this->factory->get(Application::APP_ID, $code, $locale ?? $code);
			// A forced language (`force_language`) answers every ask.
			if ($l->getLanguageCode() === $code) {
				return $l;
			}
		}

		return $this->factory->get(Application::APP_ID, 'en', $locale ?? 'en');
	}

	/** `Factory::findLocale()` without its session step; `get()` applies `force_locale` itself. */
	private function locale(string $uid): ?string {
		foreach ([$this->config->getUserValue($uid, 'core', 'locale', ''), $this->config->getSystemValueString('default_locale', '')] as $locale) {
			if ($locale !== '' && $this->factory->localeExists($locale)) {
				return $locale;
			}
		}

		return null;
	}

	/**
	 * NC 31's factory strips the underscore from the code it is given
	 * (`L10N\Factory::cleanLanguage()`), so `de_DE` is never found by name there. Asked once of
	 * core's own catalogue, with no locale, so what the probe caches is what core would.
	 */
	private function loadsRegional(): bool {
		return $this->loadsRegional ??= $this->factory->get('lib', 'de_DE')->getLanguageCode() === 'de_DE';
	}

	private static function base(string $code): string {
		$base = strstr($code, '_', true);

		return $base === false ? '' : $base;
	}
}
