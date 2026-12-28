<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Db;

use OCP\DB\Types;

/**
 * One vehicle's master data, one property per column of `fleet_vehicles`
 * (docs/architecture.md#data-model). Money is integer cents, volumes thousandths of
 * `volumeUnit`, CNG thousandths of `gasUnit`, energy watt-hours; `odoValue` is a cache of the newest Reading and is written by the odometer, never
 * by a client.
 *
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method string|null getPlate()
 * @method void setPlate(?string $plate)
 * @method string|null getManufacturer()
 * @method void setManufacturer(?string $manufacturer)
 * @method string|null getModel()
 * @method void setModel(?string $model)
 * @method string getVehicleType()
 * @method void setVehicleType(string $vehicleType)
 * @method string|null getEngine()
 * @method void setEngine(?string $engine)
 * @method list<string>|null getEnergyTypes()
 * @method void setEnergyTypes(?array $energyTypes)
 * @method int|null getTankMl()
 * @method void setTankMl(?int $tankMl)
 * @method int|null getBatteryWh()
 * @method void setBatteryWh(?int $batteryWh)
 * @method \DateTime|null getFirstReg()
 * @method void setFirstReg(\DateTime|string|null $firstReg)
 * @method \DateTime|null getDisposedAt()
 * @method void setDisposedAt(\DateTime|string|null $disposedAt)
 * @method string|null getVin()
 * @method void setVin(?string $vin)
 * @method int|null getOdoValue()
 * @method void setOdoValue(?int $odoValue)
 * @method string getOdoUnit()
 * @method void setOdoUnit(string $odoUnit)
 * @method string getVolumeUnit()
 * @method void setVolumeUnit(string $volumeUnit)
 * @method string getGasUnit()
 * @method void setGasUnit(string $gasUnit)
 * @method string getConsumptionUnit()
 * @method void setConsumptionUnit(string $consumptionUnit)
 * @method int|null getPurchasePrice()
 * @method void setPurchasePrice(?int $purchasePrice)
 * @method int|null getResidualEst()
 * @method void setResidualEst(?int $residualEst)
 * @method string|null getCurrency()
 * @method void setCurrency(?string $currency)
 * @method string getJurisdiction()
 * @method void setJurisdiction(string $jurisdiction)
 * @method bool|null getLogbookMode()
 * @method void setLogbookMode(?bool $logbookMode)
 * @method string getLifecycle()
 * @method void setLifecycle(string $lifecycle)
 * @method int|null getFolderFileId()
 * @method void setFolderFileId(?int $folderFileId)
 * @method int|null getRetentionMonths()
 * @method void setRetentionMonths(?int $retentionMonths)
 * @method string|null getColor()
 * @method void setColor(?string $color)
 * @method string|null getNotes()
 * @method void setNotes(?string $notes)
 * @method string|null getSecondUnit()
 * @method void setSecondUnit(?string $secondUnit)
 * @method int|null getSecondValue()
 * @method void setSecondValue(?int $secondValue)
 * @method string getReminderMail()
 * @method void setReminderMail(string $reminderMail)
 * @method string|null getDisplayName()
 * @method void setDisplayName(?string $displayName)
 * @method string|null getEuCategory()
 * @method void setEuCategory(?string $euCategory)
 * @method string|null getBodyType()
 * @method void setBodyType(?string $bodyType)
 * @method bool|null getCostsShared()
 * @method void setCostsShared(?bool $costsShared)
 * @method void setBookingNotices(?array $bookingNotices)
 * @method void setBookingApproval(?bool $bookingApproval)
 *
 * @psalm-import-type NextFleetVehicle from \OCA\NextFleet\ResponseDefinitions
 * @psalm-import-type NextFleetVehicleStatus from \OCA\NextFleet\ResponseDefinitions
 */
class Vehicle extends BaseEntity implements \JsonSerializable, CostCentred {
	use NamesCostCentre;

	public const ACTIVE = 'active';
	public const LAID_UP = 'laid_up';
	public const DISPOSED = 'disposed';

	public const MAIL_OFF = 'off';
	public const MAIL_DAILY = 'daily';
	public const MAIL_WEEKLY = 'weekly';
	public const MAIL_MONTHLY = 'monthly';

	/** The booking events a notice list can hear (BookingNotices), and what a new vehicle's hears. */
	public const NOTICE_BOOKED = 'booked';
	public const NOTICE_TAKEN = 'taken';
	public const NOTICE_RETURNED = 'returned';
	public const NOTICE_CANCELLED = 'cancelled';
	public const NOTICE_CHANGED = 'changed';
	public const NOTICES = [self::NOTICE_BOOKED, self::NOTICE_TAKEN, self::NOTICE_RETURNED, self::NOTICE_CANCELLED, self::NOTICE_CHANGED];
	public const DEFAULT_NOTICES = [self::NOTICE_BOOKED, self::NOTICE_TAKEN];

	/** Whether bookings wait for an answer: as the owner's default says, always, or never. */
	public const APPROVAL_DEFAULT = 'default';
	public const APPROVAL_ALWAYS = 'always';
	public const APPROVAL_NEVER = 'never';
	public const APPROVAL_RULES = [self::APPROVAL_DEFAULT, self::APPROVAL_ALWAYS, self::APPROVAL_NEVER];
	/** The owner's default, a preference of theirs (PreferencesService) under this key. */
	public const OWNER_APPROVAL = 'booking_approval';
	/** The owner's switch for cost centres and budgets, a preference of theirs under this key. */
	public const OWNER_COST_CENTRES = 'cost_centres';

	protected string $userId = '';
	protected ?string $plate = null;
	protected ?string $manufacturer = null;
	protected ?string $model = null;
	protected string $vehicleType = '';
	protected ?string $engine = null;
	/** @var list<string>|null */
	protected ?array $energyTypes = null;
	protected ?int $tankMl = null;
	protected ?int $batteryWh = null;
	protected ?\DateTime $firstReg = null;
	protected ?\DateTime $disposedAt = null;
	protected ?string $vin = null;
	protected ?int $odoValue = null;
	protected string $odoUnit = '';
	/** What `tankMl` and a liquid fill-up count thousandths of; the column defaults to it too. */
	protected string $volumeUnit = 'l';
	/** What a CNG fill-up counts thousandths of; the column defaults to it too. */
	protected string $gasUnit = 'kg';
	/** How a liquid's consumption is shown (Units::consumption()); it holds no value. */
	protected string $consumptionUnit = 'l_100km';
	protected ?int $purchasePrice = null;
	protected ?int $residualEst = null;
	protected ?string $currency = null;
	protected string $jurisdiction = '';
	protected ?bool $logbookMode = null;
	protected string $lifecycle = '';
	protected ?int $folderFileId = null;
	protected ?int $retentionMonths = null;
	protected ?string $color = null;
	protected ?string $notes = null;
	/** Null, or `h` when engine hours are counted beside the kilometres. */
	protected ?string $secondUnit = null;
	/** The second chain's `odoValue`: a cache, written by the odometer. */
	protected ?int $secondValue = null;
	/** How often the reminder digest covers this vehicle; the column's default. */
	protected string $reminderMail = self::MAIL_WEEKLY;
	/** Shown as the second label; the plate stays the name everywhere a vehicle is named. */
	protected ?string $displayName = null;
	/** Field J of the registration certificate, the EU vehicle category. */
	protected ?string $euCategory = null;
	/** Field 4, the EU body code with its add-on. */
	protected ?string $bodyType = null;
	/**
	 * Whether drivers and viewers see what the car costs (VehicleAccess::COSTS). Null reads as
	 * shared, the column's default: a boolean column cannot be NOT NULL on every database.
	 */
	protected ?bool $costsShared = true;
	/**
	 * The booking events the owner hears while the notice list is empty, and those a new row of
	 * the list starts with (BookingNotices). Null reads as `DEFAULT_NOTICES`: a JSON column takes
	 * no default on every database.
	 *
	 * @var list<string>|null
	 */
	protected ?array $bookingNotices = null;
	/**
	 * Whether a booking ahead waits for the owner or a manager to answer it
	 * (BookingService::book()): yes, no, or null for as the owner's default says (`ownerApproval`).
	 */
	protected ?bool $bookingApproval = null;

	/**
	 * What whoever asked may do on the vehicle (VehicleAccess::operations()). Not a column:
	 * private and outside the magic accessors, so no write can mark it and no mapper sees it.
	 *
	 * @var list<string>
	 */
	private array $may = [];
	/**
	 * The owner's display name, to whoever reaches the vehicle through a grant; null to the owner,
	 * whose own vehicle needs no name beneath it. Not a column, like `may`.
	 */
	private ?string $ownedBy = null;
	/**
	 * Who has the car: the booker it is out with and when they planned to bring it back
	 * (VehicleService::pool()). Not a column, like `may`.
	 *
	 * @var array{user_id: string, user_name: string, ends_at: int, ends_at_off: int}|null
	 */
	private ?array $outWith = null;
	/**
	 * Its Status (CONTEXT.md), or null while it is Ready. Not a column, like `may`.
	 *
	 * @var NextFleetVehicleStatus|null
	 */
	private ?array $status = null;
	/**
	 * The reader's own next booking of it within a week, its uuid, span and answer. Not a column, like `may`.
	 *
	 * @var array{uuid: string, starts_at: int, starts_at_off: int, ends_at: int, ends_at_off: int, approval: ?string}|null
	 */
	private ?array $myNextBooking = null;
	/**
	 * Whether anybody but the owner has or had access (AccessMapper::everGranted()): the rule
	 * *Entered by* follows, and the screen shows Bookings by. Not a column, like `may`.
	 */
	private bool $everGranted = false;
	/**
	 * Whether the owner uses cost centres and budgets: switched on, or a vehicle of theirs shared
	 * (ADR 0012). The sheets show the cost-centre field by it. Not a column, like `may`.
	 */
	private bool $usesCostCentres = false;
	/**
	 * Which units the edit refuses, because a value is recorded in them (UnitRows::frozen()). The
	 * sheet shows those read-only. Not a column, like `may`.
	 *
	 * @var array{odo_unit: bool, volume_unit: bool, gas_unit: bool}
	 */
	private array $unitsFrozen = ['odo_unit' => false, 'volume_unit' => false, 'gas_unit' => false];
	/**
	 * The id of the newest unit change (AuditMapper::lastUnitChanges()), null where that is an
	 * undo, for the owner, who makes them: after a lost answer the client recognises its own change
	 * by it. Not a column, like `may`.
	 */
	private ?int $unitChange = null;
	/**
	 * The owner's default for their vehicles' bookings, which a null `bookingApproval` follows
	 * (VehicleMapper reads it with the row). Not a column, like `may`.
	 */
	private bool $ownerApproval = false;

	public function __construct() {
		parent::__construct();
		$this->addType('userId', Types::STRING);
		$this->addType('plate', Types::STRING);
		$this->addType('manufacturer', Types::STRING);
		$this->addType('model', Types::STRING);
		$this->addType('vehicleType', Types::STRING);
		$this->addType('engine', Types::STRING);
		$this->addType('energyTypes', Types::JSON);
		$this->addType('tankMl', Types::INTEGER);
		$this->addType('batteryWh', Types::INTEGER);
		$this->addType('firstReg', Types::DATE);
		$this->addType('disposedAt', Types::DATE);
		$this->addType('vin', Types::STRING);
		$this->addType('odoValue', Types::BIGINT);
		$this->addType('odoUnit', Types::STRING);
		$this->addType('volumeUnit', Types::STRING);
		$this->addType('gasUnit', Types::STRING);
		$this->addType('consumptionUnit', Types::STRING);
		$this->addType('purchasePrice', Types::BIGINT);
		$this->addType('residualEst', Types::BIGINT);
		$this->addType('currency', Types::STRING);
		$this->addType('jurisdiction', Types::STRING);
		$this->addType('logbookMode', Types::BOOLEAN);
		$this->addType('lifecycle', Types::STRING);
		$this->addType('folderFileId', Types::BIGINT);
		$this->addType('retentionMonths', Types::INTEGER);
		$this->addType('color', Types::STRING);
		$this->addType('notes', Types::STRING);
		$this->addType('costCentreId', Types::BIGINT);
		$this->addType('secondUnit', Types::STRING);
		$this->addType('secondValue', Types::BIGINT);
		$this->addType('reminderMail', Types::STRING);
		$this->addType('displayName', Types::STRING);
		$this->addType('euCategory', Types::STRING);
		$this->addType('bodyType', Types::STRING);
		$this->addType('costsShared', Types::BOOLEAN);
		$this->addType('bookingNotices', Types::JSON);
		$this->addType('bookingApproval', Types::BOOLEAN);
	}

	public function needsApproval(): bool {
		return $this->bookingApproval ?? $this->ownerApproval;
	}

	/** One of APPROVAL_RULES. */
	public function approvalRule(): string {
		return match ($this->bookingApproval) {
			true => self::APPROVAL_ALWAYS,
			false => self::APPROVAL_NEVER,
			null => self::APPROVAL_DEFAULT,
		};
	}

	/** @param string $rule one of APPROVAL_RULES */
	public function setApprovalRule(string $rule): void {
		$this->setBookingApproval(match ($rule) {
			self::APPROVAL_ALWAYS => true,
			self::APPROVAL_NEVER => false,
			default => null,
		});
	}

	public function setOwnerApproval(bool $ownerApproval): void {
		$this->ownerApproval = $ownerApproval;
	}

	public function sharesCosts(): bool {
		return $this->costsShared !== false;
	}

	/** @return list<string> */
	public function bookingNotices(): array {
		return $this->bookingNotices ?? self::DEFAULT_NOTICES;
	}

	/**
	 * Whether whoever asked sees what the car costs: `costs` in `may`. `'costs'` is
	 * VehicleAccess::COSTS, spelt out as `'log'` is in wiredMay().
	 */
	public function showsCosts(): bool {
		return in_array('costs', $this->may, true);
	}

	/** @return list<string> */
	public function getMay(): array {
		return $this->may;
	}

	/** @param list<string> $may */
	public function setMay(array $may): void {
		$this->may = $may;
	}

	public function getOwnedBy(): ?string {
		return $this->ownedBy;
	}

	public function setOwnedBy(?string $ownedBy): void {
		$this->ownedBy = $ownedBy;
	}

	/** @param array{user_id: string, user_name: string, ends_at: int, ends_at_off: int}|null $outWith */
	public function setOutWith(?array $outWith): void {
		$this->outWith = $outWith;
	}

	/** @param NextFleetVehicleStatus|null $status */
	public function setStatus(?array $status): void {
		$this->status = $status;
	}

	public function setEverGranted(bool $everGranted): void {
		$this->everGranted = $everGranted;
	}

	public function setUsesCostCentres(bool $usesCostCentres): void {
		$this->usesCostCentres = $usesCostCentres;
	}

	/** @param array{odo_unit: bool, volume_unit: bool, gas_unit: bool} $unitsFrozen */
	public function setUnitsFrozen(array $unitsFrozen): void {
		$this->unitsFrozen = $unitsFrozen;
	}

	public function setUnitChange(?int $unitChange): void {
		$this->unitChange = $unitChange;
	}

	/** @return array{uuid: string, starts_at: int, starts_at_off: int, ends_at: int, ends_at_off: int, approval: ?string}|null */
	public function getMyNextBooking(): ?array {
		return $this->myNextBooking;
	}

	/** @param array{uuid: string, starts_at: int, starts_at_off: int, ends_at: int, ends_at_off: int, approval: ?string}|null $myNextBooking */
	public function setMyNextBooking(?array $myNextBooking): void {
		$this->myNextBooking = $myNextBooking;
	}

	/**
	 * The wire form is the column names: what a client reads back is what it may send. The
	 * numeric `id` stays inside - the uuid is the identity - and `updated_at` goes out because
	 * the next write has to carry it back (docs/architecture.md#concurrency).
	 *
	 * @return NextFleetVehicle
	 */
	public function jsonSerialize(): array {
		return [
			'uuid' => $this->uuid,
			'user_id' => $this->userId,
			'plate' => $this->plate,
			'manufacturer' => $this->manufacturer,
			'model' => $this->model,
			'vehicle_type' => $this->vehicleType,
			'engine' => $this->engine,
			'energy_types' => $this->energyTypes,
			'tank_ml' => $this->tankMl,
			'battery_wh' => $this->batteryWh,
			'first_reg' => $this->firstReg?->format('Y-m-d'),
			'disposed_at' => $this->disposedAt?->format('Y-m-d'),
			'vin' => $this->vin,
			'odo_value' => $this->odoValue,
			'odo_unit' => $this->odoUnit,
			'volume_unit' => $this->volumeUnit,
			'gas_unit' => $this->gasUnit,
			'consumption_unit' => $this->consumptionUnit,
			// What the car cost and is still worth are costs.
			'purchase_price' => $this->showsCosts() ? $this->purchasePrice : null,
			'residual_est' => $this->showsCosts() ? $this->residualEst : null,
			'currency' => $this->currency,
			'jurisdiction' => $this->jurisdiction,
			'logbook_mode' => $this->logbookMode,
			'lifecycle' => $this->lifecycle,
			'folder_file_id' => $this->folderFileId,
			'retention_months' => $this->retentionMonths,
			'color' => $this->color,
			'notes' => $this->notes,
			'cost_centre_uuid' => $this->getCostCentreUuid(),
			'second_unit' => $this->secondUnit,
			'second_value' => $this->secondValue,
			'reminder_mail' => $this->reminderMail,
			'display_name' => $this->displayName,
			'eu_category' => $this->euCategory,
			'body_type' => $this->bodyType,
			'costs_shared' => $this->sharesCosts(),
			'booking_notices' => $this->bookingNotices(),
			'booking_approval' => $this->needsApproval(),
			'booking_approval_rule' => $this->approvalRule(),
			'created_at' => $this->createdAt,
			'updated_at' => $this->updatedAt,
			'deleted_at' => $this->deletedAt,
			'created_by' => $this->createdBy,
			// Read-only: the service writes only the columns it lists, so one sent back is dropped.
			'may' => $this->wiredMay(),
			'owned_by' => $this->ownedBy,
			'out_with' => $this->outWith,
			'status' => $this->status,
			'my_next_booking' => $this->myNextBooking,
			'ever_granted' => $this->everGranted,
			'uses_cost_centres' => $this->usesCostCentres,
			'units_frozen' => $this->unitsFrozen,
			'unit_change' => $this->unitChange,
		];
	}

	/**
	 * `may`, and `book` where BookingService takes a new booking: `log`, and in service, as its
	 * mayStillBook() asks under the hold. A word the screen hides by, not an operation -
	 * VehicleAccess never sees it. Derived here, at the last moment, so an edit that lays the car
	 * up answers without it. `'log'` is VehicleAccess::LOG, spelt out so an entity does not reach
	 * into the service layer.
	 *
	 * @return list<string>
	 */
	private function wiredMay(): array {
		return in_array('log', $this->may, true) && $this->lifecycle === self::ACTIVE
			? [...$this->may, 'book']
			: $this->may;
	}
}
