<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Db;

use OCP\DB\Types;

/**
 * One journey, one property per column of `fleet_trips` (docs/architecture.md#data-model). Both
 * ends are the user's own instants, so each carries the offset it was entered at; `startOdo` is a
 * claim about the counter and not a Reading, which is what gap detection measures against.
 *
 * Either `endOdo` or `distance` is what the driver entered, never both, and the other one stays
 * null - the counter is not restated into a distance nor the distance into a counter. What is
 * derived is the Reading written at `endedAt`, whose `origin` says which of the two it came from.
 *
 * @method int getVehicleId()
 * @method void setVehicleId(int $vehicleId)
 * @method int getStartedAt()
 * @method void setStartedAt(int $startedAt)
 * @method int getStartedAtOff()
 * @method void setStartedAtOff(int $startedAtOff)
 * @method int getEndedAt()
 * @method void setEndedAt(int $endedAt)
 * @method int getEndedAtOff()
 * @method void setEndedAtOff(int $endedAtOff)
 * @method string|null getStartedAtTz()
 * @method void setStartedAtTz(?string $startedAtTz)
 * @method string|null getEndedAtTz()
 * @method void setEndedAtTz(?string $endedAtTz)
 * @method int|null getStartOdo()
 * @method void setStartOdo(?int $startOdo)
 * @method int|null getEndOdo()
 * @method void setEndOdo(?int $endOdo)
 * @method int|null getDistance()
 * @method void setDistance(?int $distance)
 * @method string|null getFromLabel()
 * @method void setFromLabel(?string $fromLabel)
 * @method string|null getToLabel()
 * @method void setToLabel(?string $toLabel)
 * @method string|null getPurpose()
 * @method void setPurpose(?string $purpose)
 * @method string|null getPartner()
 * @method void setPartner(?string $partner)
 * @method int|null getPartnerId()
 * @method void setPartnerId(?int $partnerId)
 * @method string getCategory()
 * @method void setCategory(string $category)
 *
 * @psalm-import-type NextFleetTrip from \OCA\NextFleet\ResponseDefinitions
 */
class Trip extends BaseEntity implements \JsonSerializable, CostCentred {
	use NamesCostCentre;

	public const BUSINESS = 'business';
	public const PRIVATE = 'private';
	public const COMMUTE = 'commute';

	/**
	 * The answer's fields that link a record of the owner's lists. Audited like any column, but no
	 * logbook prints them ([ADR 0013](docs/adr/0013-a-partner-is-a-record-the-trip-keeps-its-text.md)).
	 */
	public const LINKS = ['partner_uuid', 'cost_centre_uuid'];

	/**
	 * The answer's fields no logbook prints: the links, and the zone each moment names, which only
	 * says how a later move reads its offset. The line prints the offset itself.
	 */
	public const UNPRINTED = [...self::LINKS, 'started_at_tz', 'ended_at_tz'];

	protected int $vehicleId = 0;
	protected int $startedAt = 0;
	protected int $startedAtOff = 0;
	protected int $endedAt = 0;
	protected int $endedAtOff = 0;
	/** The zone each end was stated in, where the client named one (Field::momentZone()). */
	protected ?string $startedAtTz = null;
	protected ?string $endedAtTz = null;
	protected ?int $startOdo = null;
	protected ?int $endOdo = null;
	protected ?int $distance = null;
	protected ?string $fromLabel = null;
	protected ?string $toLabel = null;
	protected ?string $purpose = null;
	protected ?string $partner = null;
	/** The record `partner` names in the owner's list; never in an answer, which carries its uuid. */
	protected ?int $partnerId = null;
	/**
	 * That record's uuid. Not a column: TripMapper looks it up for a page at once, and it is private
	 * so the entity's magic setter never marks it for an INSERT, as OdoReading::$sourceUuid.
	 */
	private ?string $partnerUuid = null;
	protected string $category = '';
	protected ?bool $reconciled = null;

	public function __construct() {
		parent::__construct();
		$this->addType('vehicleId', Types::BIGINT);
		$this->addType('startedAt', Types::BIGINT);
		$this->addType('startedAtOff', Types::INTEGER);
		$this->addType('endedAt', Types::BIGINT);
		$this->addType('endedAtOff', Types::INTEGER);
		$this->addType('startedAtTz', Types::STRING);
		$this->addType('endedAtTz', Types::STRING);
		$this->addType('startOdo', Types::BIGINT);
		$this->addType('endOdo', Types::BIGINT);
		$this->addType('distance', Types::BIGINT);
		$this->addType('fromLabel', Types::STRING);
		$this->addType('toLabel', Types::STRING);
		$this->addType('purpose', Types::STRING);
		$this->addType('partner', Types::STRING);
		$this->addType('partnerId', Types::BIGINT);
		$this->addType('category', Types::STRING);
		$this->addType('reconciled', Types::BOOLEAN);
		$this->addType('costCentreId', Types::BIGINT);
	}

	/**
	 * True only of a Reconciliation Trip - one created to close a Gap. Nullable in the database,
	 * as Nextcloud refuses a NOT NULL boolean, and false is what an untouched column means.
	 */
	public function getReconciled(): bool {
		return (bool)$this->reconciled;
	}

	public function setReconciled(bool $reconciled): void {
		$this->setter('reconciled', [$reconciled]);
	}

	/**
	 * The distance the trip accounts for on paper, in its vehicle's counter unit: what the driver stated, or the difference
	 * between the two counters they read. Null where neither says it - a figure worked out from the
	 * odometer chain would be a guess printed as a record. Null too for counters the wrong way round,
	 * kept from before TripService refused them: a negative line would lower every sum it lands in.
	 */
	public function travelled(): ?int {
		if ($this->distance !== null) {
			return $this->distance;
		}
		if ($this->startOdo !== null && $this->endOdo !== null && $this->endOdo >= $this->startOdo) {
			return $this->endOdo - $this->startOdo;
		}

		return null;
	}

	public function getPartnerUuid(): ?string {
		return $this->partnerUuid;
	}

	public function setPartnerUuid(?string $partnerUuid): void {
		$this->partnerUuid = $partnerUuid;
	}

	/**
	 * Links the record, or none. A deleted record is linked by id alone: the trip keeps the mark,
	 * so neither the check nor the backfill takes it for a text never linked, but no answer names
	 * the record any more.
	 */
	public function linkPartner(?Partner $partner): void {
		$this->setPartnerId($partner === null ? null : (int)$partner->getId());
		$this->partnerUuid = $partner?->getDeletedAt() === null ? $partner?->getUuid() : null;
	}

	/**
	 * `reconciled` goes out as a real boolean: the timeline marks a Reconciliation Trip by it.
	 *
	 * @return NextFleetTrip
	 */
	public function jsonSerialize(): array {
		return [
			'uuid' => $this->uuid,
			'started_at' => $this->startedAt,
			'started_at_off' => $this->startedAtOff,
			'ended_at' => $this->endedAt,
			'ended_at_off' => $this->endedAtOff,
			'started_at_tz' => $this->startedAtTz,
			'ended_at_tz' => $this->endedAtTz,
			'start_odo' => $this->startOdo,
			'end_odo' => $this->endOdo,
			'distance' => $this->distance,
			'from_label' => $this->fromLabel,
			'to_label' => $this->toLabel,
			'purpose' => $this->purpose,
			'partner' => $this->partner,
			'partner_uuid' => $this->partnerUuid,
			'category' => $this->category,
			'cost_centre_uuid' => $this->getCostCentreUuid(),
			'reconciled' => $this->getReconciled(),
			'created_at' => $this->createdAt,
			'updated_at' => $this->updatedAt,
			'deleted_at' => $this->deletedAt,
			'created_by' => $this->createdBy,
		];
	}
}
