<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Entries;

use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Db\BaseEntity;
use OCA\NextFleet\Db\BaseMapper;
use OCA\NextFleet\Db\Energy;
use OCA\NextFleet\Db\EnergyMapper;
use OCA\NextFleet\Db\Expense;
use OCA\NextFleet\Db\ExpenseMapper;
use OCA\NextFleet\Db\Maintenance;
use OCA\NextFleet\Db\MaintenanceMapper;
use OCA\NextFleet\Db\OdoReading;
use OCA\NextFleet\Db\OdoReadingMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Exception\FileChangedException;
use OCA\NextFleet\Exception\ImportChangedException;
use OCA\NextFleet\Exception\ImportRefusedException;
use OCA\NextFleet\Exception\StaleUpdateException;
use OCA\NextFleet\Exception\UnitsChangedException;
use OCA\NextFleet\Import\CsvReader;
use OCA\NextFleet\Import\Duplicates;
use OCA\NextFleet\Import\IImporter;
use OCA\NextFleet\Import\Importers;
use OCA\NextFleet\Import\Proposal;
use OCA\NextFleet\Import\Proposals;
use OCA\NextFleet\Service\Support\Field;
use OCA\NextFleet\Service\Units\Units;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use Psr\Log\LoggerInterface;

/**
 * Another tool's export, read from the caller's own Files into the entries it would become
 * (docs/architecture.md#import). Stateless: the preview stores nothing, and the import reads the
 * file again, checked against the etag the preview answered.
 *
 * @psalm-import-type NextFleetImportPreview from \OCA\NextFleet\ResponseDefinitions as Preview
 * @psalm-import-type NextFleetImportResult from \OCA\NextFleet\ResponseDefinitions as Result
 * @psalm-import-type NextFleetImportUndone from \OCA\NextFleet\ResponseDefinitions as Undone
 */
class ImportService {
	/** What a preview shows of the rows; the counts cover them all. */
	public const SAMPLE = 50;

	/** How long the same request sent again is a retry; later it is a new import. */
	private const RETRIED = 3600;

	public function __construct(
		private VehicleGate $gate,
		private Importers $importers,
		private OwnFiles $files,
		private EnergyMapper $energyRows,
		private MaintenanceMapper $maintenanceRows,
		private ExpenseMapper $expenseRows,
		private OdoReadingMapper $readingRows,
		private EnergyService $energy,
		private MaintenanceService $maintenance,
		private ExpenseService $expenses,
		private OdometerService $odometer,
		private VehicleMapper $vehicles,
		private AfterCommit $after,
		private LoggerInterface $logger,
		private ITimeFactory $time,
		private Publisher $activity,
	) {
	}

	/**
	 * What importing the file would do, row by row, and what is still to be answered first.
	 * Importing is `edit`: it writes many entries at once, other people's history among them.
	 *
	 * @param array<string, mixed> $fields `file_id`, `importer`, `record_type`, `units`, `tz`, and
	 *                                     the answers `date_order`, `energy`, `category_map`,
	 *                                     `include_duplicates`
	 * @return Preview
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not edit this vehicle
	 * @throws DoesNotExistException if the vehicle, or the file in the user's own Files, is not there
	 * @throws ImportRefusedException if the file is not one an import reads
	 * @throws \OCP\Lock\LockedException while somebody writes the file
	 * @throws \InvalidArgumentException if a field or an answer is not one the request takes
	 */
	public function preview(string $userId, string $vehicleUuid, array $fields): array {
		[$vehicle, $importer, $recordType, $file, $includeDuplicates] = $this->target($userId, $vehicleUuid, $fields);
		[$columns, $proposals] = $this->propose($vehicle, $importer, $recordType, $file, $fields);
		$all = $this->marked($vehicle, $proposals->all);
		[$counts, $reasons] = self::outcomeCounts($all, $includeDuplicates);
		$open = $proposals->open;

		// Lists, not maps: PHP turns a header or a reason such as `2024` into an integer key, and
		// an empty map would leave as a JSON list. Hence the casts back to string, too.
		return [
			'importer' => $importer->key(),
			'record_type' => $recordType,
			'columns' => [
				'placed' => array_map(
					static fn (string|int $header, string $field): array => ['header' => (string)$header, 'field' => $field],
					array_keys($columns['placed']),
					array_values($columns['placed']),
				),
				'ignored' => $columns['ignored'],
			],
			'questions' => array_map(
				static fn (string $name, array $choices): array => ['name' => $name, 'choices' => $choices],
				array_keys($open),
				array_values($open),
			),
			'categories' => $proposals->categories,
			'category_defaults' => array_map(
				static fn (string|int $text, string $meaning): array => ['text' => (string)$text, 'meaning' => $meaning],
				array_keys($proposals->defaults),
				array_values($proposals->defaults),
			),
			'counts' => $counts,
			'reasons' => array_map(
				static fn (string|int $reason, int $count): array => ['reason' => (string)$reason, 'count' => $count],
				array_keys($reasons),
				array_values($reasons),
			),
			'proposals' => array_map(
				static fn (Proposal $proposal): array => $proposal->wire(),
				array_slice($all, 0, self::SAMPLE),
			),
			'etag' => $file->getEtag(),
		];
	}

	/**
	 * Writes what the preview with the same answers counted as created (docs/architecture.md#import).
	 *
	 * @param array<string, mixed> $fields the preview's, and the `etag` it answered
	 * @return Result
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not edit this vehicle
	 * @throws DoesNotExistException if the vehicle, or the file in the user's own Files, is not there
	 * @throws FileChangedException if the file is not the one the preview read
	 * @throws ImportRefusedException if the file is not one an import reads
	 * @throws \OCP\Lock\LockedException while somebody writes the file
	 * @throws UnitsChangedException if the vehicle's units changed while the file was read
	 * @throws StaleUpdateException if its currency changed while the file was read
	 * @throws \InvalidArgumentException if a field or an answer is not one the request takes, a
	 *                                   question is still open, or an entry service refuses a row
	 */
	public function import(string $userId, string $vehicleUuid, array $fields): array {
		[$vehicle, $importer, $recordType, $file, $includeDuplicates] = $this->target($userId, $vehicleUuid, $fields);
		$etag = $fields['etag'] ?? null;
		if (!is_string($etag) || $etag === '') {
			throw new \InvalidArgumentException('etag is the one the preview answered');
		}
		if ($etag !== $file->getEtag()) {
			throw new FileChangedException('The file changed since the preview');
		}
		// The same request about the same file at the same etag: a retry of an answer that got
		// lost, not a second import. The file's etag is in the request, so a file written since
		// imports anew; another answer to a question is another request.
		try {
			$request = hash('sha256', json_encode([$userId, $fields], JSON_THROW_ON_ERROR));
		} catch (\JsonException) {
			// A decoded request nests no deeper than JSON allows, so only its bytes can fail here.
			throw new \InvalidArgumentException('a field is not UTF-8 text');
		}
		[, $proposals] = $this->propose($vehicle, $importer, $recordType, $file, $fields);
		// Looked up again: the node found before the read keeps the etag it was found with.
		if ($etag !== $this->files->find($userId, OwnFiles::id($fields['file_id'] ?? null))->getEtag()) {
			throw new FileChangedException('The file changed while it was read');
		}
		if ($proposals->open !== []) {
			throw new \InvalidArgumentException('Still to be answered: ' . implode(', ', array_keys($proposals->open)));
		}

		// Marked under the hold, so a row somebody entered since the preview is a duplicate here.
		// Through AfterCommit: a maintenance row's reminder withdrawals wait for this commit.
		[$answer, $imported] = $this->after->run(function () use ($userId, $vehicle, $proposals, $includeDuplicates, $request): array {
			$this->vehicles->hold((int)$vehicle->getId());
			$since = $this->time->getTime();
			[$uuids, $landed] = $this->own($vehicle, $userId, $request, $proposals->all, $since - self::RETRIED);
			$all = $this->marked($vehicle, $proposals->all, $uuids);
			$counts = self::outcomeCounts($all, $includeDuplicates)[0];
			// A retry, or a twin that waited here for the first try's commit. That import landed,
			// so no unit change since refuses it. Its rows say what it created, whatever was entered
			// or deleted since; with duplicates left out, the other readable rows were duplicates.
			if ($landed !== null) {
				$counts['creates'] = count($landed);
				if (!$includeDuplicates) {
					$counts['duplicate'] += $counts['new'] - count($landed);
					$counts['new'] = count($landed);
				}

				return [['counts' => $counts, 'created' => $landed], false];
			}
			$this->refuseMovedUnits($vehicle);
			$created = $this->odometer->batch($vehicle, function () use ($vehicle, $userId, $all, $uuids, $includeDuplicates): array {
				$created = [];
				foreach ($all as $index => $proposal) {
					if ($proposal->creates($includeDuplicates)) {
						$created[] = ['type' => $proposal->kind, 'uuid' => $this->write($vehicle, $userId, $proposal, $uuids[$index])];
					}
				}

				return $created;
			});
			$this->restamp($vehicle, $since);

			return [['counts' => $counts, 'created' => $created], true];
		});

		if ($imported) {
			// docs/security.md#what-is-logged
			$this->logger->info('Import', [
				'app' => Application::APP_ID,
				'user' => $userId,
				'vehicle' => $vehicleUuid,
				'importer' => $importer->key(),
				'record_type' => $recordType,
				'rows' => count($answer['created']),
			]);
			$this->published($vehicle, $userId, $answer['created']);
		}

		return $answer;
	}

	/**
	 * The run's Activity Row. It names the first and the last entry of each kind it made, not each
	 * entry: every reader holds a copy of it, and an undo takes all or nothing, so one of them
	 * living says the run stands. Those deleted one by one take the row along, though entries
	 * between them live. Each kind is named, as the reader's view of the row hangs on whether it
	 * made expenses (Provider).
	 *
	 * @param list<array{type: value-of<Proposal::KINDS>, uuid: string}> $created
	 */
	private function published(Vehicle $vehicle, string $userId, array $created): void {
		if ($created === []) {
			return;
		}
		$ends = [];
		foreach ($created as ['type' => $kind, 'uuid' => $uuid]) {
			$ends[$kind][0] ??= $uuid;
			$ends[$kind][1] = $uuid;
		}
		$entries = [];
		foreach ($ends as $kind => $uuids) {
			foreach (array_unique($uuids) as $uuid) {
				$entries[] = ['kind' => $kind, 'uuid' => $uuid];
			}
		}
		$this->activity->publish($vehicle, Publisher::IMPORTED, ['count' => count($created), 'entries' => $entries], $userId);
	}

	/**
	 * The proposals were converted into the units the vehicle had when it was read. A unit change
	 * that committed since gives each number the meaning of another unit, so nothing is written.
	 * Their amounts were checked against its currency, which no write changes once the vehicle
	 * has costs: one changed since is a 412, and a new import reads the file against it.
	 *
	 * @throws UnitsChangedException
	 * @throws StaleUpdateException if the currency changed
	 */
	private function refuseMovedUnits(Vehicle $read): void {
		/** @var Vehicle $held */
		$held = $this->vehicles->findAnyByUuid($read->getUuid());
		if ([$held->getOdoUnit(), $held->getVolumeUnit(), $held->getGasUnit()] !== [$read->getOdoUnit(), $read->getVolumeUnit(), $read->getGasUnit()]) {
			throw new UnitsChangedException('The units of the vehicle changed while the file was read');
		}
		if ($held->getCurrency() !== $read->getCurrency()) {
			throw new StaleUpdateException('The currency of the vehicle changed while the file was read');
		}
	}

	/**
	 * The uuid each proposal's entry takes, and the entries of an earlier try of this request if
	 * one landed. Each try of a request takes its uuids from the request and the row's place in
	 * the file, so a retry finds its own (docs/architecture.md#import). An import commits whole,
	 * so a try's uuids are all free, or all taken by the rows it wrote. Once one of those rows is
	 * deleted, is no longer the caller's, or was written before `$after`, the request is imported
	 * anew under the next try's. Where restored rows make an older try whole again, the newest
	 * whole one is the try that landed last.
	 *
	 * @param list<Proposal> $proposals
	 * @return array{list<string>, list<array{type: value-of<Proposal::KINDS>, uuid: string}>|null}
	 */
	private function own(Vehicle $vehicle, string $userId, string $request, array $proposals, int $after): array {
		$vehicleId = (int)$vehicle->getId();
		$landed = null;
		for ($try = 0; ; $try++) {
			$uuids = [];
			$byKind = [];
			foreach ($proposals as $index => $proposal) {
				$uuids[$index] = self::uuid($vehicleId, $request, $try, $index);
				$byKind[$proposal->kind][] = $uuids[$index];
			}
			$found = [];
			foreach ($byKind as $kind => $ofKind) {
				foreach ($this->rows($kind)->findAnyByUuids($ofKind) as $row) {
					$found[$row->getUuid()] = $row;
				}
			}
			if ($found === []) {
				return $landed ?? [$uuids, null];
			}
			$whole = array_filter($found, static fn (Energy|Maintenance|Expense|OdoReading $row): bool => $row->getVehicleId() === $vehicleId
				&& $row->getDeletedAt() === null && $row->getCreatedBy() === $userId && $row->getCreatedAt() >= $after);
			if (count($whole) === count($found)) {
				$created = [];
				foreach ($proposals as $index => $proposal) {
					if (isset($found[$uuids[$index]])) {
						$created[] = ['type' => $proposal->kind, 'uuid' => $uuids[$index]];
					}
				}
				$landed = [$uuids, $created];
			}
		}
	}

	/**
	 * A uuid in the shape the server's own have, from one try's request and one row's place.
	 * Version 8, RFC 9562's for a uuid built its own way.
	 */
	private static function uuid(int $vehicleId, string $request, int $try, int $index): string {
		$hex = hash('sha256', $vehicleId . ':' . $request . ':' . $try . ':' . $index);
		$hex[12] = '8';
		$hex[16] = '89ab'[hexdec($hex[16]) % 4];

		return implode('-', [
			substr($hex, 0, 8),
			substr($hex, 8, 4),
			substr($hex, 12, 4),
			substr($hex, 16, 4),
			substr($hex, 20, 12),
		]);
	}

	/**
	 * Takes back what one import created, named by the list its answer carried: all of it or
	 * nothing, each entry as its delete route would (docs/architecture.md#import). Sent again
	 * after its answer was lost, it finds every entry deleted and answers as it did, writing
	 * nothing (docs/api.md#retried-deletes).
	 *
	 * @param array<string, mixed> $fields `created`, the import's answer's list
	 * @return Undone
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may not edit this vehicle
	 * @throws DoesNotExistException if the vehicle is not there
	 * @throws ImportChangedException if an entry is not one the import left live
	 * @throws \InvalidArgumentException if `created` is not such a list
	 */
	public function undo(string $userId, string $vehicleUuid, array $fields): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::EDIT, $vehicleUuid);
		$created = self::created($fields['created'] ?? null);

		$undone = $this->after->run(function () use ($userId, $vehicle, $created): array {
			$this->vehicles->hold((int)$vehicle->getId());
			if ($this->undone($vehicle, $userId, $created)) {
				return ['undone' => count($created)];
			}
			$since = $this->time->getTime();
			$this->odometer->batch($vehicle, function () use ($userId, $vehicle, $created): void {
				foreach ($created as ['type' => $kind, 'uuid' => $uuid]) {
					$this->remove($vehicle, $userId, $kind, $uuid);
				}
			});
			$this->restamp($vehicle, $since);

			return ['undone' => count($created)];
		});

		// Its entries deleted, the import sent again is a new one (own()).
		return $undone;
	}

	/**
	 * Every row the import or undo wrote, stamped again just before the commit
	 * (BaseMapper::restamp()). The tables an import writes; it closes no reminder.
	 */
	private function restamp(Vehicle $vehicle, int $since): void {
		$now = $this->time->getTime();
		if ($now === $since) {
			return;
		}
		foreach ([$this->energyRows, $this->maintenanceRows, $this->expenseRows, $this->readingRows] as $rows) {
			$rows->restamp((int)$vehicle->getId(), $since, $now);
		}
	}

	/**
	 * The list an undo names, each entry once.
	 *
	 * @return list<array{type: value-of<Proposal::KINDS>, uuid: string}>
	 * @throws \InvalidArgumentException
	 */
	private static function created(mixed $created): array {
		if (!is_array($created) || !array_is_list($created) || $created === [] || count($created) > CsvReader::MAX_ROWS) {
			throw new \InvalidArgumentException('created is the list an import answered');
		}
		$seen = [];
		foreach ($created as $entry) {
			$kind = is_array($entry) ? ($entry['type'] ?? null) : null;
			$uuid = is_array($entry) ? ($entry['uuid'] ?? null) : null;
			if (!in_array($kind, Proposal::KINDS, true) || !is_string($uuid) || $uuid === '') {
				throw new \InvalidArgumentException('created holds {type, uuid} as an import answered them');
			}
			if (isset($seen[$uuid])) {
				throw new \InvalidArgumentException('created names ' . $uuid . ' twice');
			}
			$seen[$uuid] = true;
		}

		/** @var list<array{type: value-of<Proposal::KINDS>, uuid: string}> */
		return $created;
	}

	/**
	 * Whether every entry named is one of the caller's, deleted, that the caller may delete: an
	 * undo that landed. Under the vehicle's hold, so a retry that overlaps the undo finds its
	 * deletes. The first live entry ends the search, so a fresh undo costs one read.
	 *
	 * @param list<array{type: value-of<Proposal::KINDS>, uuid: string}> $created
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user may no longer delete one
	 */
	private function undone(Vehicle $vehicle, string $userId, array $created): bool {
		foreach ($created as ['type' => $kind, 'uuid' => $uuid]) {
			try {
				$entry = $this->rows($kind)->findAnyOnVehicle((int)$vehicle->getId(), $uuid);
			} catch (DoesNotExistException) {
				return false;
			}
			if ($entry->getDeletedAt() === null || $entry->getCreatedBy() !== $userId
				|| ($entry instanceof OdoReading && $entry->getSourceType() !== OdoReading::MANUAL)) {
				return false;
			}
			$this->gate->change($userId, VehicleAccess::DELETE, $vehicle, $entry->getCreatedBy());
		}

		return true;
	}

	/**
	 * One entry the import created, deleted through its own service. The caller holds the vehicle.
	 *
	 * @param value-of<Proposal::KINDS> $kind
	 * @throws ImportChangedException
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException
	 */
	private function remove(Vehicle $vehicle, string $userId, string $kind, string $uuid): void {
		try {
			$entry = $this->rows($kind)->findOnVehicle((int)$vehicle->getId(), $uuid);
		} catch (DoesNotExistException) {
			$entry = null;
		}
		// Somebody else's entry is not this import's, whatever the caller's role would allow, and a
		// Reading a fill-up wrote goes with its fill-up. One answer for every case, so a uuid from
		// another vehicle tells nothing about it.
		if ($entry === null || $entry->getCreatedBy() !== $userId
			|| ($entry instanceof OdoReading && $entry->getSourceType() !== OdoReading::MANUAL)) {
			throw new ImportChangedException($kind . ' ' . $uuid . ' is not a live entry of the caller\'s on this vehicle');
		}
		$this->gate->change($userId, VehicleAccess::DELETE, $vehicle, $entry->getCreatedBy());
		$token = $entry->getUpdatedAt();
		match (true) {
			$entry instanceof Energy => $this->energy->remove($vehicle, $userId, $entry, $token),
			$entry instanceof Maintenance => $this->maintenance->remove($vehicle, $userId, $entry, $token),
			$entry instanceof Expense => $this->expenses->remove($entry, $token),
			$entry instanceof OdoReading => $this->odometer->remove($vehicle, $entry, $token),
		};
	}

	private function rows(string $kind): EnergyMapper|MaintenanceMapper|ExpenseMapper|OdoReadingMapper {
		return match ($kind) {
			Proposal::ENERGY => $this->energyRows,
			Proposal::MAINTENANCE => $this->maintenanceRows,
			Proposal::EXPENSE => $this->expenseRows,
			Proposal::ODOMETER => $this->readingRows,
		};
	}

	/**
	 * The vehicle, the importer, the record type and the file a request names, each checked, and
	 * whether duplicates are to be created.
	 *
	 * @param array<string, mixed> $fields
	 * @return array{Vehicle, IImporter, string, File, bool}
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException
	 * @throws DoesNotExistException
	 * @throws ImportRefusedException
	 * @throws \InvalidArgumentException
	 */
	private function target(string $userId, string $vehicleUuid, array $fields): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::EDIT, $vehicleUuid);
		if ($vehicle->getLifecycle() === Vehicle::DISPOSED) {
			throw new \InvalidArgumentException('A disposed vehicle takes no import');
		}
		$importer = $this->importers->get($fields['importer'] ?? null);
		$recordType = Field::word('record_type', $fields['record_type'] ?? null, $importer->recordTypes());
		$includeDuplicates = Field::flag('include_duplicates', $fields['include_duplicates'] ?? false);
		$file = $this->files->find($userId, OwnFiles::id($fields['file_id'] ?? null));
		// Before a byte is read; the reader counts them too, for a file that grows meanwhile.
		if ($file->getSize() > CsvReader::MAX_BYTES) {
			throw new ImportRefusedException('too_large');
		}

		return [$vehicle, $importer, $recordType, $file, $includeDuplicates];
	}

	/**
	 * The file read into proposals, with the user's answers and what the vehicle says without
	 * being asked.
	 *
	 * @param array<string, mixed> $fields
	 * @return array{array{placed: array<string, string>, ignored: list<string>}, Proposals}
	 * @throws ImportRefusedException
	 * @throws \OCP\Lock\LockedException
	 * @throws DoesNotExistException
	 * @throws \InvalidArgumentException
	 */
	private function propose(Vehicle $vehicle, IImporter $importer, string $recordType, File $file, array $fields): array {
		$answers = [
			'units' => $fields['units'] ?? null,
			'date_order' => $fields['date_order'] ?? null,
			'energy' => $fields['energy'] ?? null,
			'category_map' => $fields['category_map'] ?? [],
			'tz' => $fields['tz'] ?? null,
			'currency' => $vehicle->getCurrency(),
			'energies' => $vehicle->getEnergyTypes() ?? [],
			'vehicle_units' => [
				Units::DISTANCE => $vehicle->getOdoUnit(),
				Units::VOLUME => $vehicle->getVolumeUnit(),
				Units::GAS => $vehicle->getGasUnit(),
			],
		];
		$stream = $this->files->open($file);
		try {
			$reader = CsvReader::open($stream, $importer->escape());

			return [
				$importer->columns($recordType, $reader->header),
				$importer->propose($recordType, $reader->header, $reader->rows(), $answers),
			];
		} finally {
			fclose($stream);
		}
	}

	/**
	 * Every row by outcome, `creates` what an import with these answers writes, and how many rows
	 * each reason left out.
	 *
	 * @param list<Proposal> $all
	 * @return array{array{new: int, duplicate: int, unreadable: int, creates: int}, array<string, int>}
	 */
	private static function outcomeCounts(array $all, bool $includeDuplicates): array {
		$counts = ['new' => 0, 'duplicate' => 0, 'unreadable' => 0, 'creates' => 0];
		$reasons = [];
		foreach ($all as $proposal) {
			match ($proposal->outcome) {
				null => $counts['new']++,
				Proposal::DUPLICATE => $counts['duplicate']++,
				default => $counts['unreadable']++,
			};
			if ($proposal->creates($includeDuplicates)) {
				$counts['creates']++;
			}
			if ($proposal->reason !== null) {
				$reasons[$proposal->reason] = ($reasons[$proposal->reason] ?? 0) + 1;
			}
		}

		return [$counts, $reasons];
	}

	/**
	 * One proposal through its entry service, as the entry sheet would send it.
	 *
	 * @param string $uuid the one own() gave it, found free under this hold
	 * @return string the entry's uuid
	 * @throws \InvalidArgumentException naming the row, if the service refuses it
	 */
	private function write(Vehicle $vehicle, string $userId, Proposal $proposal, string $uuid): string {
		try {
			return match ($proposal->kind) {
				Proposal::ENERGY => $this->energy->add($vehicle, $userId, $proposal->fields, self::named($uuid, $this->energyRows))['uuid'],
				Proposal::MAINTENANCE => $this->maintenance->add($vehicle, $userId, $proposal->fields, self::named($uuid, $this->maintenanceRows))['uuid'],
				Proposal::EXPENSE => $this->expenses->add($vehicle, $userId, $proposal->fields, self::named($uuid, $this->expenseRows))['uuid'],
				Proposal::ODOMETER => $this->odometer->add($vehicle, $userId, $proposal->fields, self::named($uuid, $this->readingRows))->getUuid(),
			};
		} catch (\InvalidArgumentException $e) {
			// An importer that hands a service what it refuses is a bug of the importer's; the
			// whole import stops rather than leave a row out that the preview counted in.
			throw new \InvalidArgumentException('Row ' . $proposal->row . ': ' . $e->getMessage(), 0, $e);
		}
	}

	/**
	 * The uuid as an entry service takes a client's. add() only stamps it, so the checks a
	 * client's retry needs are never asked.
	 *
	 * @template E of BaseEntity
	 * @param BaseMapper<E> $rows
	 * @return Once<E>
	 */
	private static function named(string $uuid, BaseMapper $rows): Once {
		return Once::of(['client_uuid' => $uuid], $rows, static fn (): bool => false, static fn (): mixed => null);
	}

	/**
	 * Each proposal with a row already there marked a duplicate. A fill-up of an energy the
	 * vehicle does not take is not refused: the entry sheet takes it and flags it
	 * (EnergyService::FOREIGN_ENERGY), and so does the import. The rows of this request's own try
	 * are no duplicates of it, so a retry counts as its first try did.
	 *
	 * @param list<Proposal> $proposals
	 * @param list<string> $own the uuids of this request's try
	 * @return list<Proposal>
	 */
	private function marked(Vehicle $vehicle, array $proposals, array $own = []): array {
		$vehicleId = (int)$vehicle->getId();
		$own = array_flip($own);
		$live = [];
		foreach (Duplicates::span($proposals) as $kind => [$from, $to]) {
			$live = [...$live, ...array_filter(
				$this->rows($kind)->findBetween($vehicleId, $from, $to),
				static fn (Energy|Maintenance|Expense|OdoReading $row): bool => !isset($own[$row->getUuid()]),
			)];
		}
		$duplicates = Duplicates::of($live);

		return array_map($duplicates->mark(...), $proposals);
	}
}
