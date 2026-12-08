<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Units;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\L10N\IFactory;

/**
 * What a new vehicle takes when its request names nothing (CONTEXT.md, Unit Defaults): the owner's
 * stored choice, else what the region of the owner's locale gives. The region's units come from
 * CLDR (RegionUnits), its currency from ICU, its Jurisdiction from the registration list; no
 * country is named here (docs/adr/0014-a-measured-value-keeps-its-unit.md).
 *
 * @psalm-type UnitDefaultsRow = array{jurisdiction: string, odo_unit: string, volume_unit: string, gas_unit: string, consumption_unit: string}
 */
class UnitDefaults {
	/** The stored choice the Country setting writes; PreferencesService checks it on the way in. */
	public const JURISDICTION = 'jurisdiction';

	/**
	 * Each unit a person chooses a default for, stored under the name of the vehicle's field, with
	 * the kind of unit it takes. The counter of hours is no person's default: it comes with a
	 * machine (docs/ui.md#screens).
	 */
	public const UNITS = [
		'odo_unit' => Units::DISTANCE,
		'volume_unit' => Units::VOLUME,
		'gas_unit' => Units::GAS,
		'consumption_unit' => Units::CONSUMPTION,
	];

	/** CLDR states no unit for gas, and CNG is sold by the kilogram where it is sold most. */
	private const GAS = 'kg';

	public function __construct(
		private IConfig $config,
		private IFactory $l10n,
		private IUserManager $users,
		private Jurisdictions $jurisdictions,
	) {
	}

	/**
	 * The defaults for this user's next vehicle. The stored Country is passed on as stored, even a
	 * key no longer registered: the registration list answers for it (Jurisdictions::get()).
	 *
	 * @return UnitDefaultsRow
	 */
	public function of(string $userId): array {
		$region = $this->region($userId);
		$units = RegionUnits::of($region) + ['gas_unit' => self::GAS];
		$stored = $this->stored($userId, self::JURISDICTION);

		$defaults = ['jurisdiction' => $stored === '' ? $this->jurisdictions->ofRegion($region) : $stored];
		foreach (self::UNITS as $field => $kind) {
			$chosen = $this->stored($userId, $field);
			$defaults[$field] = in_array($chosen, Units::of($kind), true) ? $chosen : $units[$field];
		}

		return $defaults;
	}

	/**
	 * The units this user's Worked-out Figures are shown in, as a query's `units` names them. None
	 * named is each vehicle's own, the answer v1 gave before the choice existed.
	 *
	 * @throws \InvalidArgumentException if `$choice` is neither
	 */
	public function figures(string $userId, mixed $choice): FigureUnits {
		return match ($choice) {
			FigureUnits::MINE => FigureUnits::of($this->of($userId)),
			FigureUnits::VEHICLE, null, '' => FigureUnits::each(),
			default => throw new \InvalidArgumentException('units is ' . FigureUnits::MINE . ' or ' . FigureUnits::VEHICLE),
		};
	}

	/**
	 * The currency of a new vehicle under this Jurisdiction: the one it states, else the one of the
	 * region of this user's locale, else none, and the vehicle states its own.
	 */
	public function currency(string $userId, string $jurisdiction): ?string {
		$stated = $this->jurisdictions->get($jurisdiction)->currency();
		if ($stated !== null) {
			return $stated;
		}
		$region = $this->region($userId);
		// Nextcloud only recommends intl. Without it the vehicle states its own currency.
		if ($region === null || !extension_loaded('intl')) {
			return null;
		}
		// ICU answers by the region; the language is only there to make a locale of it.
		$code = (new \NumberFormatter('en_' . $region, \NumberFormatter::CURRENCY))->getTextAttribute(\NumberFormatter::CURRENCY_CODE);

		// XXX is ICU's "no currency", as for Antarctica.
		return is_string($code) && preg_match('/^[A-Z]{3}$/', $code) === 1 && $code !== 'XXX' ? $code : null;
	}

	/**
	 * The region of this user's locale, as Nextcloud resolves the locale - a forced one, the
	 * user's, the instance's, then the user's language - or null. Nextcloud's last resort is
	 * en_US; here it is no region, so no country is guessed.
	 */
	private function region(string $userId): ?string {
		// Nextcloud's form, language[_Script][_REGION], read without intl, which it only recommends.
		if (preg_match('/^([a-z]{2,3})(?:_[A-Z][a-z]{3})?(?:_([A-Z]{2}|\d{3}))?(?:$|[@.])/', $this->locale($userId), $parts) !== 1) {
			return null;
		}
		$region = $parts[2] ?? '';
		if ($region === '') {
			return $this->jurisdictions->regionOfLanguage($parts[1]);
		}

		// A continent (419) or a code ISO 3166 leaves to private use (ZZ, XA…XZ, QM…QZ, AA) is no
		// country; ICU would answer ZZ with silver for a currency. XK is the exception: CLDR and
		// Nextcloud's locales use it for Kosovo, and ICU knows its currency.
		return preg_match('/^(?!AA|Q[M-Z]|X[A-JL-Z]|ZZ)[A-Z]{2}$/', $region) === 1 ? $region : null;
	}

	private function locale(string $userId): string {
		$forced = $this->config->getSystemValue('force_locale', false);
		if (is_string($forced) && $forced !== '') {
			return $forced;
		}
		$own = $this->config->getUserValue($userId, 'core', 'locale', '');
		if (is_string($own) && $own !== '') {
			return $own;
		}
		$instance = $this->config->getSystemValueString('default_locale', '');
		if ($instance !== '') {
			return $instance;
		}
		$user = $this->users->get($userId);

		return $user === null ? '' : $this->l10n->getUserLanguage($user);
	}

	private function stored(string $userId, string $key): string {
		return $this->config->getUserValue($userId, Application::APP_ID, $key, '');
	}
}
