<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Entries;

use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\Db\Maintenance;
use OCA\NextFleet\Db\MaintenanceMapper;
use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Db\Reminder;
use OCA\NextFleet\Db\ReminderMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Service\Pool\CostCentreLinks;
use OCA\NextFleet\Service\Reminders\ReminderCloses;
use OCA\NextFleet\Service\Reminders\ReplayRefused;
use OCA\NextFleet\Service\Support\Field;
use OCA\NextFleet\Service\Units\ShownUnits;

/**
 * Everything a Maintenance Record is written under. Its counters follow the fill-up's rules
 * (docs/architecture.md#odometer-rules), and the Readings they leave are OdometerService's.
 *
 * @psalm-import-type NextFleetMaintenance from \OCA\NextFleet\ResponseDefinitions
 */
class MaintenanceService {
	/** The kinds of work a record can be (CONTEXT.md). "service" is one of them, never the class. */
	public const TYPES = ['service', 'repair', 'inspection', 'tyres', 'upgrade'];

	/**
	 * The columns a request may set, in the shape EnergyService::WRITABLE has. The counters are
	 * not among them: each is a Reading as well as a column.
	 *
	 * @var array<string, array{string, string, int|list<string>|null}>
	 */
	private const WRITABLE = [
		'done_at' => ['setDoneAt', 'count', Field::MOMENT],
		'done_at_off' => ['setDoneAtOff', 'offset', null],
		'type' => ['setType', 'word', self::TYPES],
		'title' => ['setTitle', 'text', 255],
		'vendor' => ['setVendor', 'text', 255],
		'cost' => ['setCost', 'count', Field::MONEY],
		'vat_rate' => ['setVatRate', 'count', Field::RATE],
		'notes' => ['setNotes', 'text', Field::TEXT],
	];

	/**
	 * The columns the database will not default. The sheet requires the title and prefills the
	 * moment, so a request without one is a client that did not.
	 */
	private const REQUIRED = ['done_at', 'done_at_off', 'title'];

	/** How far back prefill() looks for vendors: decades of a vehicle's workshop visits. */
	private const VENDOR_HISTORY = 200;

	public function __construct(
		private MaintenanceMapper $records,
		private OdometerService $odometer,
		private VehicleGate $gate,
		private VehicleMapper $vehicles,
		private Jurisdictions $jurisdictions,
		private ReminderCloses $reminderCloses,
		private ReminderMapper $reminderRows,
		private AfterCommit $after,
		private CostsShown $costs,
		private CostCentreLinks $costCentres,
		private Publisher $activity,
	) {
	}

	/**
	 * Writes one Maintenance Record and a Reading per counter it was given.
	 *
	 * @param array<string, mixed> $fields
	 * @return NextFleetMaintenance the row as written, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not log on this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \InvalidArgumentException if a field is not what its column holds
	 */
	public function record(string $userId, string $vehicleUuid, array $fields): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::LOG, $vehicleUuid);
		$once = Once::of(
			$fields,
			$this->records,
			static fn (Maintenance $row): bool => $row->getVehicleId() === (int)$vehicle->getId(),
			// The uuid may name somebody else's row, which the reader sees as the timeline shows it.
			fn (Maintenance $row): array => self::wire($this->costs->amounts($userId, $vehicle, $row), $this->closed($row)),
		);

		// Retried on a deadlock (docs/architecture.md#concurrency). Run through AfterCommit, so
		// closing a reminder takes back its notice only once committed.
		$written = $once->run(fn (): array => $this->after->run(function () use ($userId, $vehicle, $fields, $once): array {
			$this->vehicles->holdUnits($vehicle);
			$once->check();
			ShownUnits::check($vehicle, $fields);

			return $this->add($vehicle, $userId, $fields, $once);
		}));
		$this->activity->publish($vehicle, Publisher::ENTRY, ['kind' => 'maintenance', 'entry' => $written['uuid']], $userId);

		return $written;
	}

	/**
	 * What record() writes, for a caller that has reached the vehicle and holds it: an import
	 * writes many under one hold (ImportService).
	 *
	 * @param array<string, mixed> $fields
	 * @param Once<Maintenance>|null $once the client's uuid for the row, if it sent one
	 * @return NextFleetMaintenance the row as written, in its wire form
	 * @throws \InvalidArgumentException if a field is not what its column holds
	 */
	public function add(Vehicle $vehicle, string $userId, array $fields, ?Once $once = null): array {
		$record = new Maintenance();
		$once?->stamp($record);
		$record->setVehicleId((int)$vehicle->getId());
		$record->setCreatedBy($userId);
		$this->apply($vehicle, $record, $fields);
		$this->costCentres->apply($record, $vehicle, $fields, new: true);
		$closes = $this->reminderCloses->closable((int)$vehicle->getId(), $fields['closes'] ?? null, null);
		$record->setReminderId($closes?->getId());
		// Known before the insert, so closeBy() below sets nothing the row does not hold already.
		ReminderCloses::keep($record, $closes);
		$written = $this->records->insert($record);
		$this->follow($vehicle, $written, $userId, fresh: true);
		if ($closes !== null) {
			$this->reminderCloses->closeBy($closes, $written);
		}

		return self::wire($written, $closes);
	}

	/**
	 * Rewrites one record in place, and its Readings with it. The request is the whole record: a
	 * field it leaves out is one the driver emptied, but for the hours, which a sheet may hide
	 * (OdometerService::entryCounters()), and the cost centre (CostCentreLinks::apply()).
	 *
	 * @param array<string, mixed> $fields
	 * @param int $expectedUpdatedAt the `updated_at` the client read
	 * @return NextFleetMaintenance the row as it now stands, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not edit this record
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if the record has changed since
	 * @throws \InvalidArgumentException if a field is not what its column holds
	 */
	public function update(string $userId, string $vehicleUuid, string $recordUuid, int $expectedUpdatedAt, array $fields): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::LOG, $vehicleUuid);

		return $this->after->run(function () use ($userId, $vehicle, $recordUuid, $expectedUpdatedAt, $fields): array {
			$this->vehicles->holdUnits($vehicle);
			$record = $this->records->findOnVehicle((int)$vehicle->getId(), $recordUuid);
			$this->gate->change($userId, VehicleAccess::EDIT, $vehicle, $record->getCreatedBy());
			ShownUnits::check($vehicle, $fields);
			$before = clone $record;
			$current = $this->closed($record);
			$this->apply($vehicle, $record, $fields);
			$this->costCentres->apply($record, $vehicle, $fields, new: false);
			$closes = $this->reminderCloses->closable((int)$vehicle->getId(), $fields['closes'] ?? null, $current);
			$record->setReminderId($closes?->getId());
			$edited = $this->reminderCloses->writeEdited($before, $record, $current, $closes, function (Maintenance $record) use ($userId, $vehicle, $expectedUpdatedAt): Maintenance {
				$edited = $this->records->updateChecked($record, $expectedUpdatedAt);
				$this->follow($vehicle, $edited, $userId);

				return $edited;
			});

			return self::wire($edited, $closes);
		});
	}

	/**
	 * Soft-deletes one record and its Readings.
	 *
	 * @return NextFleetMaintenance the row as it was left, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not delete this record
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if the record has changed since
	 */
	public function delete(string $userId, string $vehicleUuid, string $recordUuid, int $expectedUpdatedAt): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::LOG, $vehicleUuid);

		return $this->after->run(function () use ($userId, $vehicle, $recordUuid, $expectedUpdatedAt): array {
			$this->vehicles->hold((int)$vehicle->getId());
			$record = $this->records->findAnyOnVehicle((int)$vehicle->getId(), $recordUuid);
			$this->gate->change($userId, VehicleAccess::DELETE, $vehicle, $record->getCreatedBy());

			return $record->getDeletedAt() !== null ? self::wire($record, $this->closed($record)) : $this->remove($vehicle, $userId, $record, $expectedUpdatedAt);
		});
	}

	/**
	 * What delete() writes, for a caller that has reached the vehicle, holds it and found the
	 * record on it: undoing an import takes back many under one hold.
	 *
	 * @return NextFleetMaintenance the row as it was left, in its wire form
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if the record has changed since
	 */
	public function remove(Vehicle $vehicle, string $userId, Maintenance $record, int $expectedUpdatedAt): array {
		$deleted = $this->records->softDelete($record, $expectedUpdatedAt);
		$this->follow($vehicle, $deleted, $userId);
		$closes = $this->closed($deleted);
		if ($closes !== null) {
			$this->reminderCloses->takeBack($closes, $deleted, deleted: true);
		}

		return self::wire($deleted, $closes);
	}

	/**
	 * Undo, on the token the delete answered with (TripService::restore()). Later deletes on the
	 * reminder the record closed are replayed (ReminderCloses::replay()), so two people, or two
	 * tabs, each undoing their own delete get back what was there. If one of them can no longer be
	 * replayed, or the record would then no longer close the reminder, the transaction rolls back
	 * and the record is restored alone in a new one.
	 *
	 * @return NextFleetMaintenance the row as it now stands, in its wire form
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not delete this record
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if the record has changed since, or was never deleted
	 * @throws \LogicException inside another AfterCommit run, which would keep the refused replay's writes
	 */
	public function restore(string $userId, string $vehicleUuid, string $recordUuid, int $expectedUpdatedAt): array {
		if ($this->after->running()) {
			throw new \LogicException('restore() needs a transaction of its own');
		}
		$vehicle = $this->gate->reach($userId, VehicleAccess::LOG, $vehicleUuid);
		$run = fn (bool $replay): array => $this->after->run(function () use ($userId, $vehicle, $recordUuid, $expectedUpdatedAt, $replay): array {
			$this->vehicles->hold((int)$vehicle->getId());
			$record = $this->records->findAnyOnVehicle((int)$vehicle->getId(), $recordUuid);
			$this->gate->change($userId, VehicleAccess::DELETE, $vehicle, $record->getCreatedBy());
			$closes = $this->closed($record);
			// A later delete's take-back leaves a deleted reminder as it is, so deleting it again could
			// not take back what replaying its undo closed.
			$later = $replay && $closes !== null && $closes->getDeletedAt() === null && $record->getDeletedAt() !== null
				? $this->records->findDeletedAfter($record)
				: [];
			if ($closes === null || $later === []) {
				return $this->undelete($vehicle, $userId, $record, $expectedUpdatedAt);
			}

			return $this->reminderCloses->replay($closes, $later, fn (): array => $this->undelete($vehicle, $userId, $record, $expectedUpdatedAt, replaying: true));
		});

		try {
			return $run(replay: true);
		} catch (ReplayRefused) {
			return $run(replay: false);
		}
	}

	/**
	 * What restore() writes for the record itself.
	 *
	 * @param bool $replaying whether the later deletes were undone first (ReminderCloses::replay())
	 * @return NextFleetMaintenance
	 * @throws ReplayRefused if, replaying, the record would no longer close the reminder: restored
	 *                       alone it may still close it
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException if the record has changed since, or was never deleted
	 */
	private function undelete(Vehicle $vehicle, string $userId, Maintenance $record, int $expectedUpdatedAt, bool $replaying = false): array {
		$back = $this->records->restoreChecked($record, $expectedUpdatedAt);
		$this->follow($vehicle, $back, $userId);
		$closes = $this->closed($back);
		if ($back->getReminderId() !== null) {
			if ($closes === null || !$this->reminderCloses->restoreBy($closes, $back)) {
				if ($replaying) {
					throw new ReplayRefused('record ' . (int)$back->getId() . ' would no longer close its reminder');
				}
				// The record can no longer close the reminder (restoreBy() names each case), or the
				// reminder is gone for good. Kept, the link would take back the later changes the next
				// time this record's close is taken back.
				$closes = null;
				$back->setReminderId(null);
				ReminderCloses::keep($back, null);
			}
			// Either way the record changed: it lost the link, or what it kept for its close.
			$back = $this->records->updateChecked($back, $back->getUpdatedAt());
		}

		return self::wire($back, $closes);
	}

	/**
	 * The reminder the record closes, as it now stands, deleted or not.
	 */
	private function closed(Maintenance $record): ?Reminder {
		$id = $record->getReminderId();

		return $id === null ? null : $this->reminderRows->findAnyByIds($record->getVehicleId(), [$id])[$id] ?? null;
	}

	/**
	 * The wire form, with the reminder the record closes named by its uuid: `reminder_id` is an
	 * id and stays off the wire.
	 *
	 * @return NextFleetMaintenance
	 */
	public static function wire(Maintenance $record, ?Reminder $closes): array {
		return $record->jsonSerialize() + ['closes' => $closes?->getUuid()];
	}

	/**
	 * The record's Readings are its author's, as a fill-up's are (EnergyService::follow()).
	 *
	 * @throws \OCA\NextFleet\Exception\StaleUpdateException
	 */
	private function follow(Vehicle $vehicle, Maintenance $record, string $userId, bool $fresh = false): void {
		$this->odometer->followEntry(
			$vehicle,
			$record->getCreatedBy(),
			$userId,
			OdoReading::MAINTENANCE,
			(int)$record->getId(),
			$record->getDoneAt(),
			$record->getDoneAtOff(),
			$record->getOdo(),
			$record->getSecondOdo(),
			$record->getDeletedAt() !== null,
			$fresh,
		);
	}

	/**
	 * What the sheet prefills a record with (docs/ui.md#the-entry-sheet-in-detail): the VAT rate of
	 * the vehicle's jurisdiction on the day of the work, and the vendors this vehicle has used,
	 * each once and the latest first.
	 *
	 * @param array<string, mixed> $fields `at` and `off`: the moment the sheet is on
	 * @return array{vat_rate: ?int, vendors: list<string>}
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not log on this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \InvalidArgumentException if the moment is not one
	 */
	public function prefill(string $userId, string $vehicleUuid, array $fields): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::LOG, $vehicleUuid);
		[$at, $off] = Field::prefillMoment($fields);

		$vendors = array_map(
			static fn (Maintenance $record): string => (string)$record->getVendor(),
			$this->records->findLatestWithVendor((int)$vehicle->getId(), self::VENDOR_HISTORY),
		);

		return [
			'vat_rate' => $this->jurisdictions->vatRateAt($vehicle->getJurisdiction(), $at, $off),
			'vendors' => array_values(array_unique($vendors)),
		];
	}

	/**
	 * @param array<string, mixed> $fields
	 * @throws \InvalidArgumentException if a field is not what its column holds
	 */
	private function apply(Vehicle $vehicle, Maintenance $record, array $fields): void {
		foreach (self::WRITABLE as $column => [$setter, $kind, $limit]) {
			$value = Field::read($column, $kind, $limit, $fields[$column] ?? null);
			if ($value === null && in_array($column, self::REQUIRED, true)) {
				throw new \InvalidArgumentException($column . ' is a field every maintenance record carries');
			}
			$record->$setter($value);
		}
		$record->setDoneAtTz(Field::momentZone('done_at_tz', $fields, $record->getDoneAtTz(), $record->getDoneAt(), $record->getDoneAtOff()));

		[$odo, $secondOdo] = OdometerService::entryCounters($vehicle, $fields, $record->getSecondOdo());
		$record->setOdo($odo);
		$record->setSecondOdo($secondOdo);
	}
}
