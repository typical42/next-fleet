<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Db;

use OCP\DB\Types;

/**
 * One stay of a vehicle out of use (CONTEXT.md, Outage), one property per column of
 * `fleet_outages`. `createdBy` set it, `endedBy` ended it; the one with no end is the vehicle's
 * Status.
 *
 * @method int getVehicleId()
 * @method void setVehicleId(int $vehicleId)
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method int getStartedAt()
 * @method void setStartedAt(int $startedAt)
 * @method int getStartedAtOff()
 * @method void setStartedAtOff(int $startedAtOff)
 * @method string|null getStartedAtTz()
 * @method void setStartedAtTz(?string $startedAtTz)
 * @method int|null getEndedAt()
 * @method void setEndedAt(?int $endedAt)
 * @method int|null getEndedAtOff()
 * @method void setEndedAtOff(?int $endedAtOff)
 * @method string|null getEndedAtTz()
 * @method void setEndedAtTz(?string $endedAtTz)
 * @method string|null getEndedBy()
 * @method void setEndedBy(?string $endedBy)
 * @method \DateTime|null getExpectedBack()
 * @method void setExpectedBack(\DateTime|string|null $expectedBack)
 * @method string|null getWorkshop()
 * @method void setWorkshop(?string $workshop)
 * @method string|null getNote()
 * @method void setNote(?string $note)
 * @method list<int>|null getTold()
 * @method void setTold(?array $told)
 *
 * @psalm-import-type NextFleetOutage from \OCA\NextFleet\ResponseDefinitions
 * @psalm-import-type NextFleetVehicleStatus from \OCA\NextFleet\ResponseDefinitions
 */
class Outage extends BaseEntity implements \JsonSerializable {
	public const WORKSHOP = 'workshop';
	public const DEFECTIVE = 'defective';
	public const STATUSES = [self::WORKSHOP, self::DEFECTIVE];
	/** The workshop's name in characters (TypedText). */
	public const WORKSHOP_LENGTH = 255;

	protected int $vehicleId = 0;
	protected string $status = '';
	protected int $startedAt = 0;
	protected int $startedAtOff = 0;
	/** The zone each moment was stated in, where the client named one (Field::momentZone()). */
	protected ?string $startedAtTz = null;
	protected ?int $endedAt = null;
	protected ?int $endedAtOff = null;
	protected ?string $endedAtTz = null;
	protected ?string $endedBy = null;
	/** A day, with no clock and no zone, as the workshop names it. */
	protected ?\DateTime $expectedBack = null;
	protected ?string $workshop = null;
	protected ?string $note = null;
	/**
	 * The ids of the bookings whose bookers were told of it. Ids, so an erasure has no uid to find
	 * here.
	 *
	 * @var list<int>|null
	 */
	protected ?array $told = null;

	public function __construct() {
		parent::__construct();
		$this->addType('vehicleId', Types::BIGINT);
		$this->addType('status', Types::STRING);
		$this->addType('startedAt', Types::BIGINT);
		$this->addType('startedAtOff', Types::INTEGER);
		$this->addType('startedAtTz', Types::STRING);
		$this->addType('endedAt', Types::BIGINT);
		$this->addType('endedAtOff', Types::INTEGER);
		$this->addType('endedAtTz', Types::STRING);
		$this->addType('endedBy', Types::STRING);
		$this->addType('expectedBack', Types::DATE);
		$this->addType('workshop', Types::STRING);
		$this->addType('note', Types::STRING);
		$this->addType('told', Types::JSON);
	}

	/**
	 * Whether a booking that starts then may find the vehicle out of use
	 * (docs/architecture.md#data-model), on the day of the booking's own offset. `affects()` in
	 * src/utils/status.js is the same rule; tests/Fixture/affected-bookings.json holds both to it.
	 *
	 * @param string|null $today an expected day before this one is overdue and says nothing any
	 *                           more; null takes the day at its word
	 */
	public function affects(int $startsAt, int $startsAtOff, ?string $today = null): bool {
		$back = $this->expectedBack?->format('Y-m-d');
		if ($back === null || ($today !== null && $back < $today)) {
			return true;
		}

		return gmdate('Y-m-d', $startsAt + $startsAtOff * 60) <= $back;
	}

	/**
	 * Without `told`: whom the server has told is its own to keep, not a field a client edits.
	 *
	 * @return NextFleetOutage
	 */
	public function jsonSerialize(): array {
		return [
			'uuid' => $this->uuid,
			'status' => $this->status,
			'started_at' => $this->startedAt,
			'started_at_off' => $this->startedAtOff,
			'started_at_tz' => $this->startedAtTz,
			'ended_at' => $this->endedAt,
			'ended_at_off' => $this->endedAtOff,
			'ended_at_tz' => $this->endedAtTz,
			'ended_by' => $this->endedBy,
			'expected_back' => $this->expectedBack?->format('Y-m-d'),
			'workshop' => $this->workshop,
			'note' => $this->note,
			'created_at' => $this->createdAt,
			'updated_at' => $this->updatedAt,
			'deleted_at' => $this->deletedAt,
			'created_by' => $this->createdBy,
		];
	}

	/**
	 * What the vehicle carries of its open Outage. `updated_at` is the Outage's own, which its next
	 * write carries back: the sheet opens on the vehicle and reads nothing more.
	 *
	 * @return NextFleetVehicleStatus
	 */
	public function asStatus(): array {
		return [
			'outage' => $this->uuid,
			'value' => $this->status,
			'started_at' => $this->startedAt,
			'started_at_off' => $this->startedAtOff,
			'started_at_tz' => $this->startedAtTz,
			'expected_back' => $this->expectedBack?->format('Y-m-d'),
			'workshop' => $this->workshop,
			'note' => $this->note,
			'updated_at' => $this->updatedAt,
		];
	}
}
