<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Account;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Db\HeldPreferences;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Jurisdiction\IJurisdiction;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Migration\Version000014Date20261204000000;
use OCA\NextFleet\Service\Entries\OwnFiles;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Units\FigureUnits;
use OCA\NextFleet\Service\Units\UnitDefaults;
use OCA\NextFleet\Service\Units\Units;
use OCP\Files\Folder;
use OCP\IAppConfig;
use OCP\IConfig;

/**
 * One user's own choices, as the personal settings screen reads and writes them. Nothing here is
 * per instance: a jurisdiction belongs to a person and to the vehicles they create afterwards,
 * never to the server (CONTEXT.md).
 *
 * @psalm-import-type NextFleetPreferences from \OCA\NextFleet\ResponseDefinitions as Settings
 */
class PreferencesService {
	/**
	 * The vehicles whose "complete this vehicle" hint this user has answered
	 * (docs/ui.md#details-that-decide-whether-it-feels-easy). A preference rather than browser
	 * state, so the hint stays gone on the next machine - and per vehicle, because the question is
	 * about one vehicle's missing fields and not about hints.
	 */
	private const DISMISSED = 'dismissed_hints';
	/**
	 * The vehicles whose Logbook Mode question this user has answered, kept apart
	 * from the missing details: one says nothing about the other.
	 */
	private const DISMISSED_LOGBOOK = 'dismissed_logbook_hints';
	/**
	 * The vehicles whose question about their units this user has answered
	 * (docs/ui.md#changing-units), likewise.
	 */
	private const DISMISSED_UNITS = 'dismissed_unit_hints';
	/** One config value holds each list, so it has a bound like any field (docs/security.md). */
	private const MAX_DISMISSED = 1_000;

	/**
	 * Whether this user's cost figures are net of VAT (docs/architecture.md). A person's answer
	 * about their own taxes, so it follows them to every vehicle rather than sitting on one.
	 */
	private const RECLAIM_VAT = 'reclaim_vat';

	/**
	 * The period the vehicle header last showed. Kept here rather than in the browser so the next
	 * machine opens on the same figures.
	 */
	private const KPI_PERIOD = 'kpi_period';

	/**
	 * Grams of CO₂ per kWh of the electricity this person charges, or unset for their vehicle's
	 * country average (`IRateProvider::gridFactor()`). A person's own, because the tariff is:
	 * a green one is not the country's mix.
	 */
	private const GRID_FACTOR = 'grid_factor';

	/**
	 * The file id of the folder the Inbox screen lists, or unset. An id rather than a path, so a
	 * folder renamed or moved in Files is still the inbox; the path is only its label.
	 */
	private const INBOX = 'inbox_folder';

	/** Above the dirtiest lignite plant, so a figure past it is a typo rather than a grid. */
	private const GRID_MAX = 2000;

	/**
	 * The units the Statistics and Partners screens show their figures in (FigureUnits), the default
	 * first: a person reads a fleet in the units they think in.
	 */
	private const FIGURE_UNITS = 'figure_units';
	private const FIGURE_CHOICES = [FigureUnits::MINE, FigureUnits::VEHICLE];

	/** What the header offers, the default first. Mirrors `PERIODS` in src/utils/period.js. */
	private const PERIODS = ['last-12', 'this-year', 'last-year', 'month'];

	public function __construct(
		private IConfig $config,
		private Jurisdictions $jurisdictions,
		private OwnFiles $files,
		private VehicleService $vehicles,
		private UnitDefaults $defaults,
		private IAppConfig $appConfig,
		private HeldPreferences $held,
	) {
	}

	/**
	 * What the settings screen shows: this user's choices, and the vocabulary each one is picked
	 * from. One answer rather than two routes, because a value without its options is a dropdown
	 * with nothing in it.
	 *
	 * @return Settings
	 */
	public function forUser(string $userId): array {
		$dismissed = $this->held->read($userId, [self::DISMISSED, self::DISMISSED_LOGBOOK, self::DISMISSED_UNITS]);

		return [
			'preferences' => [
				// The Country and the units a new vehicle takes, stored or from the locale. A stored
				// Country the offered ones no longer hold is shown as stored: it is still what the
				// next vehicle is written under, and a dropdown showing nothing selected says that
				// more honestly than a silent default would.
				...$this->defaults->of($userId),
				self::DISMISSED => self::listed($dismissed[self::DISMISSED] ?? ''),
				self::DISMISSED_LOGBOOK => self::listed($dismissed[self::DISMISSED_LOGBOOK] ?? ''),
				self::DISMISSED_UNITS => self::listed($dismissed[self::DISMISSED_UNITS] ?? ''),
				self::RECLAIM_VAT => $this->config->getUserValue($userId, Application::APP_ID, self::RECLAIM_VAT, '0') === '1',
				self::KPI_PERIOD => $this->period($userId),
				self::FIGURE_UNITS => $this->figureUnits($userId),
				self::GRID_FACTOR => $this->gridFactor($userId),
				// As stored, even once the folder is gone: GET /api/inbox is what says so.
				self::INBOX => $this->inboxId($userId),
				// VehicleMapper reads it too, with every vehicle of this owner's.
				Vehicle::OWNER_APPROVAL => $this->config->getUserValue($userId, Application::APP_ID, Vehicle::OWNER_APPROVAL, '0') === '1',
				// As switched: sharing a vehicle turns them on too (VehicleService::usesCostCentres()).
				Vehicle::OWNER_COST_CENTRES => $this->config->getUserValue($userId, Application::APP_ID, Vehicle::OWNER_COST_CENTRES, '0') === '1',
			],
			// The vehicles the default for bookings is for: the screen offers it only where one is.
			'owns_shared' => $this->vehicles->ownsShared($userId),
			// The screen asks about the units of a vehicle created before
			// (docs/ui.md#changing-units).
			'units_since' => $this->appConfig->hasKey(Application::APP_ID, Version000014Date20261204000000::UNITS_SINCE)
				? $this->appConfig->getValueInt(Application::APP_ID, Version000014Date20261204000000::UNITS_SINCE)
				: null,
			'jurisdictions' => array_map(
				// The name is English; the screen translates it (docs/ui.md#languages) and falls
				// back to this. The export flags let the Reports screen offer each only where its
				// route would not answer 404; the grid average lets the settings screen say what an
				// empty grid factor means.
				static fn (IJurisdiction $profile): array => [
					'key' => $profile->key(),
					'name' => $profile->displayName(),
					'logbook_export' => $profile->logbookRenderer() !== null,
					'mileage_claim' => $profile->claimRenderer() !== null && $profile->rates() !== null,
					// A ruleset means a tax office to keep the logbook for, so the overview asks
					// whether to switch Logbook Mode on (src/components/CompleteHint.vue).
					'logbook_rules' => $profile->logbookRules() !== null,
					'grid_factor' => $profile->rates()?->gridFactor(),
				],
				$this->jurisdictions->all(),
			),
		];
	}

	/**
	 * Store what the screen chose and answer with the screen's whole state, so one round trip
	 * leaves the client holding the truth. A field this app keeps no preference for is passed
	 * over rather than refused: Nextcloud merges its own routing parameters into every request.
	 *
	 * @param array<string, mixed> $fields
	 * @return Settings
	 * @throws \InvalidArgumentException if a preference is not one of the answers it may take
	 */
	public function write(string $userId, array $fields): array {
		// Read whole, then stored: one request is one answer, and a payload the second preference
		// makes a bad request must not leave the first one changed behind a 400.
		$values = [];
		if (array_key_exists(UnitDefaults::JURISDICTION, $fields)) {
			$values[UnitDefaults::JURISDICTION] = $this->registeredKey($fields[UnitDefaults::JURISDICTION]);
		}
		foreach (UnitDefaults::UNITS as $key => $kind) {
			if (array_key_exists($key, $fields)) {
				$unit = $fields[$key];
				if (!is_string($unit) || !in_array($unit, Units::of($kind), true)) {
					throw new \InvalidArgumentException($key . ' is one of ' . implode(', ', Units::of($kind)));
				}
				$values[$key] = $unit;
			}
		}
		$dismissals = [];
		foreach ([self::DISMISSED, self::DISMISSED_LOGBOOK, self::DISMISSED_UNITS] as $key) {
			if (array_key_exists($key, $fields)) {
				$dismissals[$key] = $this->uuids($key, $fields[$key]);
			}
		}
		foreach ([self::RECLAIM_VAT, Vehicle::OWNER_COST_CENTRES] as $key) {
			if (array_key_exists($key, $fields)) {
				// A JSON boolean and nothing looser: "no", 0 or "false" would each read as some answer.
				if (!is_bool($fields[$key])) {
					throw new \InvalidArgumentException($key . ' is true or false');
				}
				$values[$key] = $fields[$key] ? '1' : '0';
			}
		}
		$approval = $fields[Vehicle::OWNER_APPROVAL] ?? null;
		if (array_key_exists(Vehicle::OWNER_APPROVAL, $fields) && !is_bool($approval)) {
			throw new \InvalidArgumentException(Vehicle::OWNER_APPROVAL . ' is true or false');
		}
		if (array_key_exists(self::KPI_PERIOD, $fields)) {
			if (!in_array($fields[self::KPI_PERIOD], self::PERIODS, true)) {
				throw new \InvalidArgumentException(self::KPI_PERIOD . ' is one of ' . implode(', ', self::PERIODS));
			}
			$values[self::KPI_PERIOD] = $fields[self::KPI_PERIOD];
		}
		if (array_key_exists(self::FIGURE_UNITS, $fields)) {
			if (!in_array($fields[self::FIGURE_UNITS], self::FIGURE_CHOICES, true)) {
				throw new \InvalidArgumentException(self::FIGURE_UNITS . ' is one of ' . implode(', ', self::FIGURE_CHOICES));
			}
			$values[self::FIGURE_UNITS] = $fields[self::FIGURE_UNITS];
		}
		if (array_key_exists(self::GRID_FACTOR, $fields)) {
			// Null clears it, and 0 is an answer: a tariff from nothing but wind.
			$grams = $fields[self::GRID_FACTOR];
			if ($grams !== null && (!is_int($grams) || $grams < 0 || $grams > self::GRID_MAX)) {
				throw new \InvalidArgumentException(self::GRID_FACTOR . ' is whole grams per kWh from 0 to ' . self::GRID_MAX . ', or null');
			}
			$values[self::GRID_FACTOR] = $grams === null ? '' : (string)$grams;
		}
		if (array_key_exists(self::INBOX, $fields)) {
			$folderId = $fields[self::INBOX];
			if ($folderId !== null && (!is_int($folderId) || $this->ownFolder($userId, $folderId) === null)) {
				throw new \InvalidArgumentException(self::INBOX . ' is a folder of your own Files, or null');
			}
			$values[self::INBOX] = $folderId === null ? '' : (string)$folderId;
		}

		foreach ($values as $key => $value) {
			$this->config->setUserValue($userId, Application::APP_ID, $key, $value);
		}
		foreach ($dismissals as $key => $sent) {
			$this->held->change($userId, $key, static fn (string $stored): string => json_encode(self::grown(self::listed($stored), $sent), JSON_THROW_ON_ERROR));
		}
		// Written by the vehicles: turned off, it answers what waits on them.
		if (is_bool($approval)) {
			$this->vehicles->approveByDefault($userId, $approval);
		}

		return $this->forUser($userId);
	}

	/**
	 * The stored list with the sent one added. A request names the vehicles it answers, and a
	 * replace would drop what another tab stored meanwhile; no screen takes a dismissal back. Past
	 * the bound the oldest give way: a hint answered long ago may ask again, rather than no hint
	 * ever being dismissed again. Run with the row held (HeldPreferences), so two tabs dismissing
	 * at once each keep the other's.
	 *
	 * @param list<string> $stored
	 * @param list<string> $sent
	 * @return list<string>
	 */
	private static function grown(array $stored, array $sent): array {
		$all = array_values(array_unique([...$stored, ...$sent]));

		return array_slice($all, -self::MAX_DISMISSED);
	}

	/**
	 * The vehicles a dismissal names. Everything in it has to look like the identity of a vehicle
	 * (CONTEXT.md), because a preference is not a place to keep whatever a client sends.
	 *
	 * @return list<string>
	 * @throws \InvalidArgumentException
	 */
	private function uuids(string $key, mixed $value): array {
		if (!is_array($value)) {
			throw new \InvalidArgumentException($key . ' is a list of vehicle uuids');
		}
		if (count($value) > self::MAX_DISMISSED) {
			throw new \InvalidArgumentException($key . ' holds ' . self::MAX_DISMISSED . ' vehicles at most');
		}

		$uuids = [];
		foreach ($value as $uuid) {
			if (!is_string($uuid) || preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $uuid) !== 1) {
				throw new \InvalidArgumentException($key . ' holds something that is no vehicle uuid');
			}

			$uuids[] = $uuid;
		}

		return array_values(array_unique($uuids));
	}

	/**
	 * The dismissed hints as they are stored: one JSON array in one config value, because they are
	 * read and written as a whole and a key per vehicle would be a row per vehicle forever. Read
	 * from the table, as they are written (HeldPreferences): IConfig would answer what it read
	 * before this request's own dismissal. Anything but a JSON list is read as nothing: a value
	 * nobody can parse is not a dismissal.
	 *
	 * @return list<string>
	 */
	private static function listed(string $stored): array {
		$list = json_decode($stored, true);

		return is_array($list) ? array_values(array_filter($list, is_string(...))) : [];
	}

	/**
	 * This user's grid factor, or null for their vehicle's country average. Stored as `''` when
	 * cleared, since a config value is a string; anything not a whole number reads as unset.
	 */
	public function gridFactor(string $userId): ?int {
		$stored = $this->config->getUserValue($userId, Application::APP_ID, self::GRID_FACTOR, '');

		return preg_match('/^\d+$/', $stored) === 1 ? (int)$stored : null;
	}

	/**
	 * The folder the Inbox screen lists, or null when none is chosen or it is no longer a folder of
	 * this user's own.
	 */
	public function inbox(string $userId): ?Folder {
		$folderId = $this->inboxId($userId);

		return $folderId === null ? null : $this->ownFolder($userId, $folderId);
	}

	private function inboxId(string $userId): ?int {
		$stored = $this->config->getUserValue($userId, Application::APP_ID, self::INBOX, '');

		return preg_match('/^\d+$/', $stored) === 1 ? (int)$stored : null;
	}

	/**
	 * A folder in the user's own Files - their home storage, not a share or a group folder, which
	 * are somebody else's (docs/architecture.md#the-inbox). Asked again on every read, since a
	 * folder moves.
	 */
	private function ownFolder(string $userId, int $folderId): ?Folder {
		$node = $this->files->mine($userId, $folderId);

		return $node instanceof Folder ? $node : null;
	}

	/**
	 * Anything but each vehicle's own reads as the default, as an unknown period does.
	 *
	 * @return 'mine'|'vehicle'
	 */
	private function figureUnits(string $userId): string {
		$stored = $this->config->getUserValue($userId, Application::APP_ID, self::FIGURE_UNITS, FigureUnits::MINE);

		return $stored === FigureUnits::VEHICLE ? FigureUnits::VEHICLE : FigureUnits::MINE;
	}

	/**
	 * A period a later release no longer offers reads as the default. Unlike a jurisdiction it
	 * writes nothing under its name, so there is nothing to be honest about.
	 */
	private function period(string $userId): string {
		$stored = $this->config->getUserValue($userId, Application::APP_ID, self::KPI_PERIOD, self::PERIODS[0]);

		return in_array($stored, self::PERIODS, true) ? $stored : self::PERIODS[0];
	}

	/**
	 * The screen offers the registration list, so the list is also what it may send back. An
	 * unknown key would not throw on the way out - `Jurisdictions::get()` answers generically for
	 * anything - and would quietly leave every later vehicle without a currency.
	 *
	 * @throws \InvalidArgumentException
	 */
	private function registeredKey(mixed $value): string {
		$keys = array_map(
			static fn (IJurisdiction $profile): string => $profile->key(),
			$this->jurisdictions->all(),
		);

		if (!is_string($value) || !in_array($value, $keys, true)) {
			throw new \InvalidArgumentException(UnitDefaults::JURISDICTION . ' is one of ' . implode(', ', $keys));
		}

		return $value;
	}
}
