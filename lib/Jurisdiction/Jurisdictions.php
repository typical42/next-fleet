<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Jurisdiction;

use Psr\Container\ContainerInterface;

/**
 * The one registration list docs/contributing.md promises: adding a country is a directory and a
 * line here, and nothing else in the core learns its name.
 */
class Jurisdictions {
	/** The profile every key nobody has written resolves to. */
	public const FALLBACK = 'generic';

	/**
	 * One line per country (docs/contributing.md). A country's key is its ISO 3166 region code in
	 * lower case, which is how the region of a user's locale finds it (ofRegion()).
	 *
	 * @var array<string, class-string<IJurisdiction>>
	 */
	private const PROFILES = [
		'de' => De\Profile::class,
		'generic' => Generic\Profile::class,
	];

	/**
	 * A language whose locale without a region counts as one country, by that country's key. Only
	 * a language spoken in one country above all others: English names none.
	 *
	 * @var array<string, key-of<self::PROFILES>>
	 */
	private const LANGUAGES = [
		'de' => 'de',
	];

	/**
	 * The template keys due by the end of a month, not on a day: an inspection sticker names only
	 * a month, and the vehicle may run to its end. A key names one template wherever it is used
	 * (`ReminderWords` titles it without a vehicle), so the reminder engine asks by key alone.
	 * A reminder keeps the rule when its vehicle changes jurisdiction: it is still that inspection.
	 */
	public const MONTH_END = [
		De\InspectionScheme::KEY,
	];

	/**
	 * Profiles are built by the container rather than by `new`, so the first one that needs an
	 * `IL10N`, a clock or a rate table takes it in its constructor and no caller changes.
	 */
	public function __construct(
		private ContainerInterface $container,
	) {
	}

	/**
	 * The profile a vehicle is read under. A key this release has never heard of - a country
	 * removed since the row was written, or a typo in the user's config - is the generic
	 * profile, never an exception: a vehicle must open whatever its column says.
	 */
	public function get(string $key): IJurisdiction {
		/** @var IJurisdiction */
		return $this->container->get(self::PROFILES[$key] ?? self::PROFILES[self::FALLBACK]);
	}

	/**
	 * The key a new vehicle takes in a region: the country registered for it, else the generic
	 * profile. A region is no guess at a country that has no profile.
	 */
	public function ofRegion(?string $region): string {
		$key = strtolower($region ?? '');

		return $key !== self::FALLBACK && isset(self::PROFILES[$key]) ? $key : self::FALLBACK;
	}

	public static function endsMonth(?string $templateKey): bool {
		return in_array($templateKey, self::MONTH_END, true);
	}

	/** The region a locale without one counts as, from its language alone, or null. */
	public function regionOfLanguage(string $language): ?string {
		return isset(self::LANGUAGES[$language]) ? strtoupper(self::LANGUAGES[$language]) : null;
	}

	/**
	 * The VAT rate a cost is prefilled with, in basis points, or null where the profile states
	 * none. Read on the moment's local day (localTime()).
	 */
	public function vatRateAt(string $key, int $at, int $off): ?int {
		return $this->get($key)->rates()?->vatRateAt(self::localTime($at, $off));
	}

	/**
	 * A moment at the offset it was entered at, in minutes: what a rate table is asked with, since
	 * a rate changes on a day and the day is the person's, not UTC's (docs/architecture.md#time).
	 */
	public static function localTime(int $at, int $off): \DateTimeImmutable {
		$zone = sprintf('%s%02d:%02d', $off < 0 ? '-' : '+', intdiv(abs($off), 60), abs($off) % 60);

		return (new \DateTimeImmutable('@' . $at))->setTimezone(new \DateTimeZone($zone));
	}

	/**
	 * Every profile this release ships, in registration order - what a screen offers and what
	 * the country test kit runs against.
	 *
	 * @return list<IJurisdiction>
	 */
	public function all(): array {
		return array_map(fn (string $key): IJurisdiction => $this->get($key), array_keys(self::PROFILES));
	}
}
