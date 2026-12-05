<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\Audit;
use OCA\NextFleet\Db\AuditMapper;
use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Db\ReminderRecipient;
use OCA\NextFleet\Db\ReminderRecipientMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Exception\AccessDeniedException;
use OCA\NextFleet\Exception\CurrencyInUseException;
use OCA\NextFleet\Exception\StaleUpdateException;
use OCA\NextFleet\Exception\UnitInUseException;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;

/**
 * Everything a vehicle is written under, so the controller carries none of it: which columns a
 * request may decide, what they have to look like, and what the ones it leaves out become.
 */
class VehicleService {
	use TTransactional;

	/** CONTEXT.md's vocabulary, and the only words these columns take. */
	public const VEHICLE_TYPES = ['car', 'motorcycle', 'van', 'truck', 'trailer', 'tractor', 'generator'];
	private const ENGINES = ['petrol', 'diesel', 'lpg', 'cng', 'electric', 'hybrid'];
	public const ENERGIES = ['petrol', 'diesel', 'lpg', 'cng', 'electric'];
	/** What a new vehicle takes when the request names no energy: a gas car starts on petrol. */
	private const ENGINE_ENERGIES = [
		'petrol' => ['petrol'],
		'diesel' => ['diesel'],
		'lpg' => ['petrol', 'lpg'],
		'cng' => ['petrol', 'cng'],
		'electric' => ['electric'],
		'hybrid' => ['petrol', 'electric'],
	];
	/** A distance (Units::DISTANCE), or engine hours for a tractor, which counts no distance. */
	public const ODO_UNITS = ['km', 'mi', 'h'];
	/** A second counter is engine hours beside a distance, and nothing else. */
	private const SECOND_UNITS = ['h'];
	private const LIFECYCLES = [Vehicle::ACTIVE, Vehicle::LAID_UP, Vehicle::DISPOSED];

	/**
	 * The columns a request may set, each with the setter it reaches and what it has to look
	 * like: `text` with the column's own length, `word` and `set` against a vocabulary,
	 * `number` and `count` (never negative) as integers, `date` as one calendar day, `currency`
	 * as an ISO 4217 code in capitals, `category` as a field J code and `body` as a field 4 code
	 * (Registration), `volume`, `gas` and `consumption` as a unit of that kind in the unit table (Units).
	 *
	 * What is missing is the point. `uuid` is the identity and `user_id`/`created_by` the
	 * provenance, so a request cannot choose them; `odo_value` and `second_value` are caches
	 * recomputed from the Readings (docs/architecture.md#odometer-rules); and `folder_file_id` is
	 * reserved, never set (docs/architecture.md#nextcloud-integration).
	 *
	 * @var array<string, array{string, string, int|list<string>|null}>
	 */
	private const WRITABLE = [
		'plate' => ['setPlate', 'text', 32],
		'display_name' => ['setDisplayName', 'text', 64],
		'manufacturer' => ['setManufacturer', 'text', 64],
		'model' => ['setModel', 'text', 64],
		'vehicle_type' => ['setVehicleType', 'word', self::VEHICLE_TYPES],
		'eu_category' => ['setEuCategory', 'category', null],
		'body_type' => ['setBodyType', 'body', null],
		'engine' => ['setEngine', 'word', self::ENGINES],
		'energy_types' => ['setEnergyTypes', 'set', self::ENERGIES],
		'tank_ml' => ['setTankMl', 'count', Field::CAPACITY],
		'battery_wh' => ['setBatteryWh', 'count', Field::CAPACITY],
		'first_reg' => ['setFirstReg', 'date', null],
		'disposed_at' => ['setDisposedAt', 'date', null],
		'vin' => ['setVin', 'text', 32],
		'odo_unit' => ['setOdoUnit', 'word', self::ODO_UNITS],
		'volume_unit' => ['setVolumeUnit', 'volume', null],
		'gas_unit' => ['setGasUnit', 'gas', null],
		'consumption_unit' => ['setConsumptionUnit', 'consumption', null],
		'second_unit' => ['setSecondUnit', 'word', self::SECOND_UNITS],
		'purchase_price' => ['setPurchasePrice', 'number', Field::MONEY],
		'residual_est' => ['setResidualEst', 'number', Field::MONEY],
		'currency' => ['setCurrency', 'currency', null],
		'jurisdiction' => ['setJurisdiction', 'text', 8],
		'logbook_mode' => ['setLogbookMode', 'flag', null],
		'lifecycle' => ['setLifecycle', 'word', self::LIFECYCLES],
		'retention_months' => ['setRetentionMonths', 'count', Field::MONTHS],
		'color' => ['setColor', 'text', 32],
		'notes' => ['setNotes', 'text', Field::TEXT],
		'reminder_mail' => ['setReminderMail', 'word', self::MAIL_CADENCES],
		// These two, and approval (approval()), are the owner's alone to change (update()).
		'costs_shared' => ['setCostsShared', 'flag', null],
		'booking_notices' => ['setBookingNotices', 'set', Vehicle::NOTICES],
	];

	/** How often the reminder digest goes out for this vehicle (docs/architecture.md#reminder-engine). */
	private const MAIL_CADENCES = [Vehicle::MAIL_OFF, Vehicle::MAIL_DAILY, Vehicle::MAIL_WEEKLY, Vehicle::MAIL_MONTHLY];

	/**
	 * The columns a null does not clear: the database will not default them, or, for the owner's
	 * switches and the booking events, a null is no choice. A request that empties one keeps what
	 * the row already has rather than being refused: the sheet never blocks on validation
	 * (docs/ui.md). The booking events take `[]` as a choice of their own (apply()).
	 */
	private const REQUIRED = ['vehicle_type', 'odo_unit', 'volume_unit', 'gas_unit', 'consumption_unit', 'jurisdiction', 'lifecycle', 'reminder_mail', 'costs_shared', 'booking_notices'];

	/**
	 * What the create sheet does not ask for (docs/ui.md) and no country decides: neither a car
	 * nor being in service is a German fact. Units and currency are the owner's defaults
	 * (UnitDefaults).
	 */
	private const VEHICLE_TYPE_FALLBACK = 'car';
	private const LIFECYCLE_FALLBACK = 'active';

	/**
	 * What kind of change the audit row records, a key in `diff_json` rather than a column
	 * (docs/architecture.md#data-model): the Logbook Mode switch being flipped, or one of the
	 * vehicle's `FACTS` changed without one.
	 */
	private const SWITCHED = 'switched';
	private const EDITED = 'edited';

	/**
	 * The columns a logbook or a cost is read under, each with its getter: their history is kept
	 * mode or not, because the Fahrtenbuch prints the plate valid in each period and an auditor
	 * asks when the country or the currency changed. In `WRITABLE`'s order, which is the order a row
	 * lists them in.
	 */
	private const FACTS = [
		'plate' => 'getPlate',
		'vehicle_type' => 'getVehicleType',
		'currency' => 'getCurrency',
		'jurisdiction' => 'getJurisdiction',
	];

	/** How far ahead the reader's own next booking is named (docs/ui.md). */
	private const WEEK = 7 * 86400;

	public function __construct(
		private VehicleMapper $mapper,
		private VehicleAccess $access,
		private IConfig $config,
		private AuditMapper $audit,
		private IDBConnection $db,
		private ReminderRecipientMapper $recipients,
		private ReminderMapper $reminders,
		private NotificationService $notifications,
		private GrantNotices $grantNotices,
		private BookingNotices $bookingNotices,
		private BookingMapper $bookings,
		private ITimeFactory $time,
		private IUserManager $users,
		private MoneyRows $money,
		private AccessMapper $grants,
		private SyncEpoch $epoch,
		private CostCentreLinks $costCentres,
		private UnitRows $units,
		private UnitDefaults $defaults,
	) {
	}

	/**
	 * @param array<string, mixed> $fields
	 * @throws \OCP\DB\Exception
	 */
	public function create(string $userId, array $fields): Vehicle {
		$once = Once::of(
			$fields,
			$this->mapper,
			// Answered to its owner only: a uuid is no way into somebody else's vehicle.
			static fn (Vehicle $row): bool => $row->getUserId() === $userId,
			function (Vehicle $row) use ($userId): Vehicle {
				$row->setMay($this->access->operations($userId, $row));

				return $row;
			},
		);

		$vehicle = $once->run(fn (): Vehicle => $this->insert($userId, $fields, $once));
		// A tank given here, or a retry of a vehicle that has values since.
		$this->units->frozen([$vehicle]);

		return $vehicle;
	}

	/**
	 * What create() writes once it knows the request is no retry.
	 *
	 * @param array<string, mixed> $fields
	 * @param Once<Vehicle> $once
	 * @throws \InvalidArgumentException
	 * @throws \OCP\DB\Exception
	 */
	private function insert(string $userId, array $fields, Once $once): Vehicle {
		$vehicle = new Vehicle();
		$once->stamp($vehicle);
		$vehicle->setUserId($userId);
		$vehicle->setCreatedBy($userId);
		$defaults = $this->defaults->of($userId);
		$jurisdiction = $this->jurisdictionOf($fields, $defaults['jurisdiction']);
		// Before the request, so a payload value wins; and set even where the property default
		// agrees, because QBMapper leaves a clean property out of the INSERT.
		$vehicle->setVehicleType(self::VEHICLE_TYPE_FALLBACK);
		$vehicle->setLifecycle(self::LIFECYCLE_FALLBACK);
		$vehicle->setJurisdiction($jurisdiction);
		// The owner's defaults (UnitDefaults), each one a value these columns take. A null
		// currency is an answer - the vehicle states its own (docs/contributing.md).
		$vehicle->setOdoUnit($defaults['odo_unit']);
		$vehicle->setVolumeUnit($defaults['volume_unit']);
		$vehicle->setGasUnit($defaults['gas_unit']);
		$vehicle->setConsumptionUnit($defaults['consumption_unit']);
		$vehicle->setCurrency($this->defaults->currency($userId, $jurisdiction));
		// What a `booking_approval` in the request is measured against (approval()).
		$vehicle->setOwnerApproval($this->mapper->ownerApproval($userId));
		$this->apply($vehicle, $fields);
		// The create sheet asks for the engine only; without energies *Energy* has nothing to
		// offer. An edit derives nothing: there the owner chose, emptying included.
		$engine = $vehicle->getEngine();
		if (($vehicle->getEnergyTypes() ?? []) === [] && $engine !== null) {
			$vehicle->setEnergyTypes(self::ENGINE_ENERGIES[$engine] ?? null);
		}

		// The owner is where the reminders go until somebody edits the list.
		return $this->atomic(function () use ($userId, $vehicle): Vehicle {
			// A partner merge or delete holds every vehicle of the owner (PartnerService::hold());
			// one written meanwhile could carry a trip that links the record past it. Before the
			// cost centre's hold, as an entry takes its vehicle's before it.
			$this->mapper->holdOwner($userId);
			$this->costCentres->hold($vehicle);
			$written = $this->mapper->insert($vehicle);
			$owner = new ReminderRecipient();
			$owner->setVehicleId((int)$written->getId());
			$owner->setUserId($userId);
			$owner->setCreatedBy($userId);
			$this->recipients->insert($owner);
			$written->setMay($this->access->operations($userId, $written));
			$written->setUsesCostCentres($this->usesCostCentres($userId));

			return $written;
		}, $this->db);
	}

	/**
	 * Which country's rules the new vehicle is written under: what the request states, else the
	 * owner's default (UnitDefaults), else the generic profile. An unknown key is kept rather than
	 * corrected - the registration list answers for it.
	 *
	 * @param array<string, mixed> $fields
	 */
	private function jurisdictionOf(array $fields, string $default): string {
		return $this->jurisdictionIn($fields['jurisdiction'] ?? null)
			?? $this->jurisdictionIn($default)
			?? Jurisdictions::FALLBACK;
	}

	/**
	 * One candidate key, or null where it is no key at all. A stored setting reaches no validator
	 * on its way in, so one the column cannot hold would otherwise fail every create; a request
	 * stating it is refused by `apply()` a moment later, which is where a 400 belongs.
	 */
	private function jurisdictionIn(mixed $value): ?string {
		[, $kind, $limit] = self::WRITABLE['jurisdiction'];
		try {
			$jurisdiction = $this->read('jurisdiction', $kind, $limit, $value);
		} catch (\InvalidArgumentException) {
			return null;
		}

		return is_string($jurisdiction) ? $jurisdiction : null;
	}

	/**
	 * What the request sends is written; what it leaves out stays as the row has it, including
	 * the jurisdiction - it belongs to the vehicle, not to whoever is editing it.
	 *
	 * @param array<string, mixed> $fields
	 * @param int $expectedUpdatedAt the `updated_at` the client read
	 * @throws DoesNotExistException
	 * @throws AccessDeniedException if the user may not edit this vehicle, or changes one of the
	 *                               owner's switches without owning it
	 * @throws StaleUpdateException if the row has changed since
	 * @throws CurrencyInUseException if the currency changes on a vehicle with amounts in it
	 * @throws UnitInUseException if the counter, volume or gas unit changes on a vehicle with values in it
	 * @throws \InvalidArgumentException if a field is not what its column holds
	 * @throws \OCP\DB\Exception
	 */
	public function update(string $userId, string $uuid, int $expectedUpdatedAt, array $fields): Vehicle {
		$vehicle = $this->reach($userId, VehicleAccess::EDIT, $uuid);
		$was = clone $vehicle;
		$this->apply($vehicle, $fields);
		// Judged on the change, not on the field: a manager's sheet sends the switch back as it was.
		$flipped = $was->sharesCosts() !== $vehicle->sharesCosts();
		$ticked = self::sorted($was->bookingNotices()) !== self::sorted($vehicle->bookingNotices());
		$gated = $was->approvalRule() !== $vehicle->approvalRule();
		if (($flipped || $ticked || $gated) && !in_array(VehicleAccess::OWN, $vehicle->getMay(), true)) {
			// Read before the owner flipped it, the sheet only sends it back: stale, so it reads again.
			if ($was->getUpdatedAt() !== $expectedUpdatedAt) {
				throw new StaleUpdateException('fleet_vehicles row ' . (string)$vehicle->getId() . ' has changed since it was read');
			}
			throw new AccessDeniedException();
		}

		$approved = [];
		$written = $this->atomic(function () use ($userId, $vehicle, $expectedUpdatedAt, $was, &$approved): Vehicle {
			// docs/architecture.md#data-model. Only a code is frozen: amounts under none, or under a
			// sign from before the check, are labelled by naming one, which the import asks for.
			// Under the hold every money write takes, so one racing this edit is seen.
			$frozen = $was->getCurrency();
			if ($frozen !== null && Field::isCurrency($frozen) && $vehicle->getCurrency() !== $frozen) {
				$this->mapper->hold((int)$vehicle->getId());
				if ($this->money->exist((int)$vehicle->getId())) {
					throw new CurrencyInUseException('currency stays once the vehicle has costs recorded in it');
				}
			}
			// The same for the counter (docs/adr/0014-a-measured-value-keeps-its-unit.md): every
			// Reading and trip takes this hold too. Each refusal starts with the column it keeps,
			// which the edit sheet words.
			if ($vehicle->getOdoUnit() !== $was->getOdoUnit()) {
				$this->mapper->hold((int)$vehicle->getId());
				if ($this->units->counter((int)$vehicle->getId())) {
					throw new UnitInUseException('odo_unit stays once the vehicle has a value on its counter');
				}
			}
			// And for the volume, which every fill-up holds the vehicle for. The tank counts as it was
			// on file: that number is in the old unit, whatever this request sends beside it.
			if ($vehicle->getVolumeUnit() !== $was->getVolumeUnit()) {
				$this->mapper->hold((int)$vehicle->getId());
				if ($was->getTankMl() !== null || $this->units->volume((int)$vehicle->getId())) {
					throw new UnitInUseException('volume_unit stays once the vehicle has a liquid fill-up or a tank capacity in it');
				}
			}
			if ($vehicle->getGasUnit() !== $was->getGasUnit()) {
				$this->mapper->hold((int)$vehicle->getId());
				if ($this->units->gas((int)$vehicle->getId())) {
					throw new UnitInUseException('gas_unit stays once the vehicle has a CNG fill-up in it');
				}
			}
			// A new default is held as an entry holds the one it names, in the same order.
			if ($vehicle->getCostCentreId() !== $was->getCostCentreId()) {
				$this->mapper->hold((int)$vehicle->getId());
				$this->costCentres->hold($vehicle);
			}
			$written = $this->mapper->updateChecked($vehicle, $expectedUpdatedAt);
			$this->trail($userId, $written, $was);
			// With nobody left to ask, whatever waited is the owner's yes. The write above holds
			// the vehicle's row, and a booking reads approval under that hold
			// (BookingService::asksApproval()), so no request slips in behind. Judged on what
			// waits, not on $was: the default this request read may be older than the hold.
			if ($written->approvalRule() === Vehicle::APPROVAL_DEFAULT) {
				$this->mapper->refreshOwnerApproval($written);
			}
			if (!$written->needsApproval()) {
				$approved = $this->approveWaiting($userId, $written);
			}

			return $written;
		}, $this->db);
		$this->tellApproved($userId, $written, $approved);
		// Rows already synced carry or lack amounts by the old switch, and none of them changed.
		if ($flipped) {
			$this->epoch->reset();
		}
		// The screen replaces the vehicle it holds with this answer (src/store/index.js).
		$this->pool($userId, [$written]);

		return $written;
	}

	/**
	 * Writes the owner's default for the bookings of every vehicle of theirs that follows it
	 * (Vehicle::APPROVAL_DEFAULT). Turned off, what waits on those vehicles is approved, as update()
	 * does for one. The default is written under the holds of all the owner's vehicles, where a
	 * booking reads it (BookingService::asksApproval()), taken by id, so two writers cannot wait on
	 * each other. The trashed ones are held too: restore() reads the default under its vehicle's
	 * hold, so a vehicle coming back meanwhile is either seen live here or sees the new default.
	 *
	 * @throws \OCP\DB\Exception
	 */
	public function approveByDefault(string $userId, bool $on): void {
		/** @var list<array{Vehicle, list<array{Booking, bool}>}> $approved */
		$approved = $this->atomic(function () use ($userId, $on): array {
			$owned = $this->mapper->findAnyOwnedBy($userId);
			foreach ($owned as $vehicle) {
				$this->mapper->hold((int)$vehicle->getId());
			}
			// Read again under the holds, for a choice nobody moves meanwhile.
			$following = array_values(array_filter(
				$this->liveOwnedBy($userId),
				static fn (Vehicle $vehicle): bool => $vehicle->approvalRule() === Vehicle::APPROVAL_DEFAULT,
			));
			$changed = $this->mapper->storedOwnerApproval($userId) !== $on;
			// IConfig skips a write that matches what this request read before the holds, though
			// another may have changed it since. The delete drops that read, so the write is made,
			// and IConfig answers the stored value for the rest of the request (PreferencesService).
			// Without a vehicle nothing is held: two deletes at once would leave both to insert the
			// key, and no vehicle reads it anyway.
			if ($owned !== []) {
				$this->config->deleteUserValue($userId, Application::APP_ID, Vehicle::OWNER_APPROVAL);
			}
			$this->config->setUserValue($userId, Application::APP_ID, Vehicle::OWNER_APPROVAL, $on ? '1' : '0');
			$approved = [];
			foreach ($following as $vehicle) {
				$vehicle->setOwnerApproval($on);
				// Each now answers differently: its token moves, so sync sends it and a client
				// that read the old answer saves into a 412 rather than pinning it.
				if ($changed) {
					$this->mapper->updateChecked($vehicle, $vehicle->getUpdatedAt());
				}
				if (!$on) {
					$approved[] = [$vehicle, $this->approveWaiting($userId, $vehicle)];
				}
			}

			return $approved;
		}, $this->db);
		foreach ($approved as [$vehicle, $bookings]) {
			$this->tellApproved($userId, $vehicle, $bookings);
		}
	}

	/**
	 * Whether the user owns a live vehicle that anybody else has or had access to: the vehicles
	 * the owner's default for bookings is offered for (docs/ui.md).
	 *
	 * @throws \OCP\DB\Exception
	 */
	public function ownsShared(string $userId): bool {
		$ids = array_map(static fn (Vehicle $vehicle): int => (int)$vehicle->getId(), $this->liveOwnedBy($userId));

		return $ids !== [] && $this->grants->everGrantedAmong($ids) !== [];
	}

	/**
	 * Whether the owner uses cost centres and budgets: they switched them on, or they share a
	 * vehicle, where a pool needs them (ADR 0012).
	 *
	 * @throws \OCP\DB\Exception
	 */
	public function usesCostCentres(string $owner): bool {
		return $this->config->getUserValue($owner, Application::APP_ID, Vehicle::OWNER_COST_CENTRES, '0') === '1'
			|| $this->ownsShared($owner);
	}

	/**
	 * @return list<Vehicle> the user's vehicles not in the trash, by id
	 * @throws \OCP\DB\Exception
	 */
	private function liveOwnedBy(string $userId): array {
		return array_values(array_filter(
			$this->mapper->findAnyOwnedBy($userId),
			static fn (Vehicle $vehicle): bool => $vehicle->getDeletedAt() === null,
		));
	}

	/**
	 * After the commit, the reason NotificationService::sweep() gives.
	 *
	 * @param list<array{Booking, bool}> $approved what approveWaiting() answered
	 */
	private function tellApproved(string $userId, Vehicle $vehicle, array $approved): void {
		foreach ($approved as [$booking, $heard]) {
			$this->bookingNotices->tellAnswered($vehicle, $booking, $userId);
			$this->bookingNotices->tellSettled($vehicle, $booking, $heard, $userId);
		}
	}

	/**
	 * Approves every booking of the vehicle that waits for an answer, as the owner. A question
	 * asked back is moot once nobody needs to answer. One over already is past answering, and
	 * BookingService::declineUnanswered() declines it.
	 *
	 * @return list<array{Booking, bool}> each booking as approved, and whether its list had
	 *                                    heard of it before (Booking::heard())
	 * @throws \OCP\DB\Exception
	 */
	private function approveWaiting(string $userId, Vehicle $vehicle): array {
		$approved = [];
		foreach ($this->bookings->findWaiting((int)$vehicle->getId(), $this->time->getTime()) as $booking) {
			$heard = $booking->heard();
			$booking->approve($userId);
			$booking->setApprovalComment(null);
			$approved[] = [$this->bookings->updateChecked($booking, $booking->getUpdatedAt()), $heard];
		}

		return $approved;
	}

	/**
	 * A sheet may send the ticked events in its own order.
	 *
	 * @param list<string> $words
	 * @return list<string>
	 */
	private static function sorted(array $words): array {
		sort($words);

		return $words;
	}

	/**
	 * The audit row a save leaves on the vehicle when it flipped the Logbook Mode or changed one of
	 * its `FACTS`. The export reads the mode's periods off these rows
	 * (docs/architecture.md#logbook-mode); an unrecorded flip leaves trips it cannot place.
	 *
	 * Only a change: a sheet sends every column on every save (docs/ui.md), and a recorded mode it
	 * already had makes an auditor count periods that never began. `null` and `false` are both off
	 * here - the column is three-valued (docs/architecture.md#data-model), but a vehicle nobody
	 * ever switched is off.
	 *
	 * A vehicle created with the mode on has been under it since `created_at`; that needs no row.
	 *
	 * Inside the caller's transaction on purpose, the reason TripService::trail() gives.
	 *
	 * @param Vehicle $was the row as it was before the request was applied
	 * @throws \OCP\DB\Exception
	 */
	private function trail(string $userId, Vehicle $vehicle, Vehicle $was): void {
		$fields = [];
		foreach (self::FACTS as $column => $getter) {
			if ($was->$getter() !== $vehicle->$getter()) {
				$fields[$column] = [$was->$getter(), $vehicle->$getter()];
			}
		}
		$before = $was->getLogbookMode() === true;
		$now = $vehicle->getLogbookMode() === true;
		if ($before !== $now) {
			$fields['logbook_mode'] = [$before, $now];
		}
		if ($fields === []) {
			return;
		}

		$row = new Audit();
		$row->setCreatedBy($userId);
		$row->setEntity(Audit::VEHICLE);
		$row->setEntityId((int)$vehicle->getId());
		$row->setDiffJson(['change' => $before !== $now ? self::SWITCHED : self::EDITED, 'fields' => $fields]);
		$this->audit->insert($row);
	}

	/**
	 * withdraw() takes the vehicle's notices back. A restore asks again only what waits for an
	 * answer (restore()); the reminders' next round tells whatever else is still due.
	 *
	 * @param int $expectedUpdatedAt the `updated_at` the client read
	 * @throws DoesNotExistException
	 * @throws AccessDeniedException if the user does not own this vehicle
	 * @throws StaleUpdateException if the row has changed since
	 * @throws \OCP\DB\Exception
	 */
	public function delete(string $userId, string $uuid, int $expectedUpdatedAt): Vehicle {
		$deleted = $this->mapper->softDelete(
			$this->reach($userId, VehicleAccess::OWN, $uuid),
			$expectedUpdatedAt,
		);
		$this->withdraw($deleted);
		$this->units->frozen([$deleted]);

		return $deleted;
	}

	/**
	 * Takes back what a deleted vehicle's reminders have sent: the job no longer reads a deleted
	 * vehicle, so nothing else ever would. Its live grants' and its bookings' notices go
	 * too, as litter of the same kind. After the delete stands, the reason
	 * NotificationService::sweep() gives.
	 *
	 * @throws \OCP\DB\Exception
	 */
	public function withdraw(Vehicle $deleted): void {
		foreach ($this->reminders->findByVehicle((int)$deleted->getId()) as $reminder) {
			$this->notifications->withdraw($reminder);
		}
		$this->grantNotices->withdrawAll($deleted);
		$this->bookingNotices->withdrawAll($deleted);
	}

	/**
	 * Undo, and it takes the right the delete took: only the owner brings a vehicle back. The
	 * lookup ignores `deleted_at`, so a stranger gets the same refusal as on every other route, not
	 * a 404 that would tell which uuids are in somebody's trash. After the commit, the bookings that
	 * wait for an answer are asked again (BookingNotices::tellRestored()).
	 *
	 * @param int $expectedUpdatedAt the `updated_at` the delete answered with
	 * @throws DoesNotExistException
	 * @throws AccessDeniedException if the user does not own this vehicle
	 * @throws StaleUpdateException if the row has changed since, or was never deleted
	 * @throws \OCP\DB\Exception
	 */
	public function restore(string $userId, string $uuid, int $expectedUpdatedAt): Vehicle {
		$vehicleId = $this->permit($userId, VehicleAccess::OWN, $this->mapper->findAnyByUuid($uuid))->getId();
		$approved = [];
		$restored = $this->atomic(function () use ($userId, $vehicleId, $expectedUpdatedAt, &$approved): Vehicle {
			// An erasure renames the owner and leaves `updated_at` alone, so the token cannot tell.
			// Read again under the hold: an erasure that committed meanwhile is seen and refused.
			$this->mapper->hold($vehicleId);
			$restored = $this->mapper->restoreChecked(
				$this->permit($userId, VehicleAccess::OWN, $this->mapper->findAnyById($vehicleId)),
				$expectedUpdatedAt,
			);
			// From the database, under the hold, for the reason approveByDefault() gives.
			$this->mapper->refreshOwnerApproval($restored);
			if (!$restored->needsApproval()) {
				$approved = $this->approveWaiting($userId, $restored);
			}

			return $restored;
		}, $this->db);
		$this->tellApproved($userId, $restored, $approved);
		$this->bookingNotices->tellRestored($restored);
		$this->pool($userId, [$restored]);

		return $restored;
	}

	/**
	 * @throws DoesNotExistException
	 * @throws AccessDeniedException if the user holds nothing on this vehicle
	 * @throws \OCP\DB\Exception
	 */
	public function find(string $userId, string $uuid): Vehicle {
		$vehicle = $this->reach($userId, VehicleAccess::VIEW, $uuid);
		$this->pool($userId, [$vehicle]);

		return $vehicle;
	}

	/**
	 * The one gate every uuid-addressed route goes through (docs/adr/0001-own-access-table.md):
	 * the row, or the reason there is none for this user. Public because everything hanging off a
	 * vehicle passes through it too; a second copy is a second place to forget an operation.
	 *
	 * @throws DoesNotExistException
	 * @throws AccessDeniedException
	 * @throws \OCP\DB\Exception
	 */
	public function reach(string $userId, string $operation, string $uuid): Vehicle {
		return $this->permit($userId, $operation, $this->mapper->findByUuid($uuid));
	}

	/**
	 * The second gate an Entry passes, once reach() let the vehicle through with `log` and the
	 * Entry is found on it (VehicleAccess::mayChange()). Here once, for the five Entry services.
	 *
	 * @throws AccessDeniedException
	 */
	public function change(string $userId, string $operation, Vehicle $vehicle, ?string $createdBy): void {
		if (!$this->access->mayChange($userId, $operation, $vehicle, $createdBy)) {
			throw new AccessDeniedException();
		}
	}

	/**
	 * What change() would let through on one Entry, for its timeline row to carry as `may`: the
	 * screen offers an edit or a delete by the same answer the second gate refuses by.
	 *
	 * @return list<string>
	 */
	public function changes(string $userId, Vehicle $vehicle, ?string $createdBy): array {
		return array_values(array_filter(
			[VehicleAccess::EDIT, VehicleAccess::DELETE],
			fn (string $operation): bool => $this->access->mayChange($userId, $operation, $vehicle, $createdBy),
		));
	}

	/**
	 * The gate itself, once a row is in hand. Separate from reach() only because a restore looks
	 * the row up differently and must still be refused by the same rule.
	 *
	 * @throws AccessDeniedException
	 * @throws \OCP\DB\Exception
	 */
	private function permit(string $userId, string $operation, Vehicle $vehicle): Vehicle {
		// The whole list rather than may(): the same one query, and the vehicle leaves carrying
		// the answer the screen hides by.
		$may = $this->access->operations($userId, $vehicle);
		if (!in_array($operation, $may, true)) {
			throw new AccessDeniedException();
		}
		$vehicle->setMay($may);
		$this->nameOwner($userId, $vehicle);

		return $vehicle;
	}

	/**
	 * @return list<Vehicle>
	 * @throws \OCP\DB\Exception
	 */
	public function list(string $userId): array {
		$reachable = $this->access->reachable($userId);
		$vehicles = $this->mapper->findAllVisible($userId, array_keys($reachable));
		// One lookup per owner rather than per vehicle: core does not promise to cache them.
		$names = [];
		foreach ($vehicles as $vehicle) {
			$vehicle->setMay($this->access->listed($userId, $vehicle, $reachable));
			$this->nameOwner($userId, $vehicle, $names);
		}
		$this->pool($userId, $vehicles, $names);

		return $vehicles;
	}

	/**
	 * Who has each car, the reader's own next booking of it within a week, and whether anybody was
	 * ever given access, the rule its Bookings show by (docs/ui.md), and which units are frozen: a
	 * fixed number of queries for the whole list rather than per vehicle. A booking is seen with `view`, which every vehicle handed out is.
	 *
	 * @param list<Vehicle> $vehicles
	 * @param array<string, string> $names the names already looked up, by uid
	 * @throws \OCP\DB\Exception
	 */
	private function pool(string $userId, array $vehicles, array &$names = []): void {
		$byId = [];
		foreach ($vehicles as $vehicle) {
			$byId[(int)$vehicle->getId()] = $vehicle;
		}
		$shared = [];
		foreach ($this->grants->everGrantedAmong(array_keys($byId)) as $id) {
			$byId[$id]->setEverGranted(true);
			$shared[$byId[$id]->getUserId()] = true;
		}
		$uses = [];
		foreach ($vehicles as $vehicle) {
			$owner = $vehicle->getUserId();
			$uses[$owner] ??= isset($shared[$owner]) || $this->usesCostCentres($owner);
			$vehicle->setUsesCostCentres($uses[$owner]);
		}
		$this->units->frozen($vehicles);
		$now = $this->time->getTime();
		foreach ($this->bookings->findPooled(array_keys($byId), $userId, $now, $now + self::WEEK) as $booking) {
			$vehicle = $byId[$booking->getVehicleId()];
			if ($booking->getState() === Booking::OUT) {
				$booker = $booking->getUserId();
				$names[$booker] ??= $this->users->getDisplayName($booker) ?? $booker;
				$vehicle->setOutWith([
					'user_id' => $booker,
					'user_name' => $names[$booker],
					'ends_at' => $booking->getEndsAt(),
					'ends_at_off' => $booking->getEndsAtOff(),
				]);
			} elseif ($vehicle->getMyNextBooking() === null) {
				// By start, so the first is the next.
				$vehicle->setMyNextBooking([
					'uuid' => $booking->getUuid(),
					'starts_at' => $booking->getStartsAt(),
					'starts_at_off' => $booking->getStartsAtOff(),
					'ends_at' => $booking->getEndsAt(),
					'ends_at_off' => $booking->getEndsAtOff(),
					'approval' => $booking->getApproval(),
				]);
			}
		}
	}

	/**
	 * Whose vehicle a grantee is looking at. An owner with no account - an erased one's pseudonym
	 * (docs/adr/0008-erasing-a-driver-pseudonymises.md) - reads as the uid the row carries.
	 *
	 * @param array<string, string> $names the names already looked up, by uid
	 */
	private function nameOwner(string $userId, Vehicle $vehicle, array &$names = []): void {
		$owner = $vehicle->getUserId();
		if ($owner === $userId) {
			return;
		}
		$names[$owner] ??= $this->users->getDisplayName($owner) ?? $owner;
		$vehicle->setOwnedBy($names[$owner]);
	}

	/**
	 * @param array<string, mixed> $fields
	 * @throws \InvalidArgumentException if a field is not what its column holds
	 */
	private function apply(Vehicle $vehicle, array $fields): void {
		$registration = [$vehicle->getEuCategory(), $vehicle->getBodyType()];
		foreach (self::WRITABLE as $column => [$setter, $kind, $limit]) {
			if (!array_key_exists($column, $fields)) {
				continue;
			}
			// A sheet sends the whole vehicle back: a currency from before currency() checked it
			// stays until somebody changes it.
			if ($column === 'currency' && $fields[$column] !== null && $fields[$column] === $vehicle->getCurrency()) {
				continue;
			}

			// Ticking no event is a choice, where an empty set elsewhere is none.
			$value = $column === 'booking_notices' && $fields[$column] === []
				? []
				: $this->read($column, $kind, $limit, $fields[$column]);
			if ($value === null && in_array($column, self::REQUIRED, true)) {
				continue;
			}

			$vehicle->$setter($value);
		}
		$this->approval($vehicle, $fields);
		// The default a new entry takes, of the owner's list (CostCentreLinks).
		if (array_key_exists(CostCentreLinks::FIELD, $fields)) {
			$vehicle->linkCostCentre($this->costCentres->defaultNamed($vehicle, $fields[CostCentreLinks::FIELD]));
		}

		// Hours beside hours would be one chain counted twice. Dropped rather than refused, as the
		// sheet never blocks on validation. Its Readings stay (docs/architecture.md).
		if ($vehicle->getOdoUnit() === 'h' && $vehicle->getSecondUnit() !== null) {
			$vehicle->setSecondUnit(null);
		}

		// Refused, not dropped: unlike the hours, nothing here says which of the two was meant.
		// Judged on the row as it ends up, so a new category cannot strand the body type it keeps.
		// Only when the pair changes, as with the currency: a pair stored without this check, by an
		// import or by hand, must not lock every other field.
		$body = $vehicle->getBodyType();
		if ($body !== null && [$vehicle->getEuCategory(), $body] !== $registration
			&& !Registration::fits($vehicle->getEuCategory(), $body)) {
			throw new \InvalidArgumentException('body_type does not fit eu_category');
		}
	}

	/**
	 * Whether bookings wait for an answer: `booking_approval_rule` chooses, and outranks the
	 * effective `booking_approval`. That bool sets always or never, but only where it changes the
	 * answer: a sheet sends the whole vehicle back (docs/ui.md), and one that read "no" off a
	 * vehicle following its owner would pin it to never. A null in either keeps what the row has.
	 *
	 * @param array<string, mixed> $fields
	 * @throws \InvalidArgumentException
	 */
	private function approval(Vehicle $vehicle, array $fields): void {
		$rule = $this->read('booking_approval_rule', 'word', Vehicle::APPROVAL_RULES, $fields['booking_approval_rule'] ?? null);
		if (is_string($rule)) {
			$vehicle->setApprovalRule($rule);

			return;
		}
		$asked = $this->read('booking_approval', 'flag', null, $fields['booking_approval'] ?? null);
		if (is_bool($asked) && $asked !== $vehicle->needsApproval()) {
			$vehicle->setBookingApproval($asked);
		}
	}

	/**
	 * One field, as its column holds it. An absent value and an empty one are the same fact,
	 * so both arrive here as null.
	 *
	 * @param int|list<string>|null $limit
	 * @throws \InvalidArgumentException
	 */
	private function read(string $column, string $kind, int|array|null $limit, mixed $value): string|int|bool|array|\DateTime|null {
		// Before the empty check, as Field::read() does it.
		$bound = in_array($kind, ['text', 'number', 'count'], true) ? Field::bound($column, $limit) : 0;
		if (is_string($value)) {
			$value = trim($value);
		}
		if ($value === null || $value === '' || $value === []) {
			return null;
		}

		return match ($kind) {
			'text' => Field::text($column, $value, $bound),
			'word' => Field::word($column, $value, is_array($limit) ? $limit : []),
			'set' => Field::set($column, $value, is_array($limit) ? $limit : []),
			'number' => $this->number($column, $value, false, $bound),
			'count' => $this->number($column, $value, true, $bound),
			'flag' => Field::flag($column, $value),
			'date' => Field::day($column, $value),
			'currency' => self::currency($column, $value),
			'category' => Registration::category($column, $value),
			'body' => Registration::body($column, $value),
			'volume' => Field::word($column, $value, Units::of(Units::VOLUME)),
			'gas' => Field::word($column, $value, Units::of(Units::GAS)),
			'consumption' => Field::word($column, $value, Units::of(Units::CONSUMPTION)),
			default => throw new \InvalidArgumentException($column . ' has no readable kind'),
		};
	}

	/**
	 * A sign or a name would leave the costs without a currency to add up in and an import
	 * without one to check against (lib/Import/Cells.php). Rows written before this check keep
	 * theirs (apply()).
	 *
	 * @throws \InvalidArgumentException
	 */
	private static function currency(string $column, mixed $value): string {
		$code = is_string($value) ? strtoupper($value) : '';
		if (!Field::isCurrency($code)) {
			throw new \InvalidArgumentException($column . ' is a three-letter ISO 4217 code, such as EUR');
		}

		return $code;
	}

	/** @throws \InvalidArgumentException */
	private function number(string $column, mixed $value, bool $unsigned, int $max): int {
		$number = filter_var($value, FILTER_VALIDATE_INT);
		if ($number === false) {
			throw new \InvalidArgumentException($column . ' is a whole number');
		}
		if ($unsigned && $number < 0) {
			throw new \InvalidArgumentException($column . ' is never negative');
		}
		if (abs($number) > $max) {
			throw new \InvalidArgumentException($column . ' is ' . ($unsigned ? '' : '-' . $max . ' at least and ') . $max . ' at most');
		}

		return $number;
	}
}
