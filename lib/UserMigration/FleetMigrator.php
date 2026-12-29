<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\UserMigration;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\AccountTables;
use OCA\NextFleet\Db\Audit;
use OCA\NextFleet\Db\AuditMapper;
use OCA\NextFleet\Db\BaseEntity;
use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\BookingRecipient;
use OCA\NextFleet\Db\Budget;
use OCA\NextFleet\Db\CostCentre;
use OCA\NextFleet\Db\Maintenance;
use OCA\NextFleet\Db\Outage;
use OCA\NextFleet\Db\Partner;
use OCA\NextFleet\Db\Reminder;
use OCA\NextFleet\Db\ReminderRecipient;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Support\Catalogues;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IL10N;
use OCP\IUser;
use OCP\L10N\IFactory;
use OCP\UserMigration\IExportDestination;
use OCP\UserMigration\IImportSource;
use OCP\UserMigration\IMigrator;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The personal data export (Art. 15, 20 GDPR) through Nextcloud's user migration
 * (docs/architecture.md#personal-data-export). Export only - see import().
 */
class FleetMigrator implements IMigrator {
	/**
	 * What the account wrote about its own doing: a trip it drove, a fill-up it paid. Theirs in
	 * full, whoever may see the vehicle now - but for a booking that is not its own (ANSWER).
	 */
	private const AUTHORED = ['fleet_trips', 'fleet_energy', 'fleet_maintenance', 'fleet_expenses', 'fleet_odo_readings', 'fleet_bookings', 'fleet_documents', 'fleet_reminder_receipts'];

	/**
	 * What is left of somebody else's booking the account made, answered or handed over: that it
	 * made it, for when, its answer, and what it stated at the handover. Each part only while the
	 * account wrote it (WRITTEN_BY).
	 */
	private const ANSWER = [
		'uuid', 'created_at', 'created_by', 'starts_at', 'starts_at_off', 'starts_at_tz', 'ends_at', 'ends_at_off', 'ends_at_tz', 'approval', 'approval_comment', 'approval_by',
		...self::OUT, ...self::IN,
	];

	private const OUT = ['out_at', 'out_at_off', 'out_at_tz', 'out_odo', 'out_level', 'out_notes', 'out_by'];

	private const IN = ['in_at', 'in_at_off', 'in_at_tz', 'in_odo', 'in_level', 'in_notes', 'in_by'];

	/**
	 * The columns of ANSWER that name an account, each with what that account wrote. Somebody
	 * else's answer may follow the account's: a driver's move asks again, another approver answers.
	 */
	private const WRITTEN_BY = ['created_by' => ['created_by'], 'approval_by' => ['approval', 'approval_comment', 'approval_by'], 'out_by' => self::OUT, 'in_by' => self::IN];

	/** The vehicle's columns that only `costs` shows, as Vehicle::jsonSerialize() hides them. */
	private const PRICES = ['purchase_price', 'residual_est'];

	/**
	 * The fields of an audit row's diff that hold money, by kind, as Energy::withoutCost() drops
	 * them: a unit change converts a fill-up's price. It converts no expense, but a row about one
	 * would hold its amount.
	 */
	private const MONEY = [Audit::ENERGY => ['unit_price', 'total'], Audit::EXPENSE => ['amount']];

	/** @var array<string, list<string>> by uid and vehicle id: one instance may export several accounts */
	private array $held = [];

	public function __construct(
		private AccountTables $tables,
		private VehicleMapper $vehicles,
		private AuditMapper $audit,
		private VehicleAccess $access,
		private IFactory $l10n,
		private Catalogues $catalogues,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @throws \OCP\UserMigration\UserMigrationException
	 */
	public function export(IUser $user, IExportDestination $exportDestination, OutputInterface $output): void {
		$output->writeln('Exporting NextFleet rows…');
		// No request to take a language from: user_migration exports under occ or a background job.
		$l = $this->catalogues->of($user);
		$count = 0;
		foreach ($this->tables->all() as $table) {
			$uid = $user->getUID();
			$rows = array_map(fn (BaseEntity $entity): array => $this->rowFor($uid, $table->getTableName(), $entity, $l), $table->findNaming($uid));
			$count += count($rows);
			// Substituted, not thrown: one bad byte in a note would fail every app's export.
			$json = json_encode($rows, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
			$exportDestination->addFileContents($this->getId() . '/' . $table->getTableName() . '.json', $json);
		}

		// docs/security.md#what-is-logged
		$this->logger->info('User data export', ['app' => Application::APP_ID, 'user' => $user->getUID(), 'rows' => $count]);
	}

	/**
	 * Restoring would mean deciding whose vehicle a row belongs to on a server where the people
	 * and vehicles differ, so it is not done. Said rather than thrown: a throw fails every other
	 * app's import with it.
	 */
	public function import(IUser $user, IImportSource $importSource, OutputInterface $output): void {
		$output->writeln('NextFleet does not restore from an export; its rows stay in the archive for reading.');
	}

	public function getId(): string {
		return Application::APP_ID;
	}

	public function getDisplayName(): string {
		return 'NextFleet';
	}

	public function getDescription(): string {
		return $this->l10n->get(Application::APP_ID)->t('Every NextFleet row that names you: vehicles, entries, reminders, bookings and access');
	}

	public function getVersion(): int {
		return 1;
	}

	/** Any version: import() reads nothing, so no archive can be one it fails on. */
	public function canImport(IImportSource $importSource): bool {
		return true;
	}

	/**
	 * The row in full, or only that it exists. A row that mirrors a vehicle's shared state - the
	 * vehicle, its reminders, its grants, its audit trail - and names the account only as its
	 * writer shows that state as it is now, which may be somebody else's: a vehicle handed to a
	 * new owner, a reminder edited after the account lost its grant. Art. 15(4) GDPR: the copy
	 * must not reach into other people's data, so such a row stays whole only while the account
	 * may still read it in the app (readWith()). The columns of a maintenance record that hold its
	 * reminder's state (Maintenance::KEPT) stay only while it sees the vehicle: other people's
	 * records write them too.
	 *
	 * Bookings and prices: docs/architecture.md#personal-data-export.
	 *
	 * @return array<string, mixed>
	 */
	private function rowFor(string $uid, string $table, BaseEntity $entity, IL10N $l): array {
		$row = self::row($entity);
		// Made or answered for somebody else, it holds the booker's purpose, counter and notes.
		if ($entity instanceof Booking && $row['user_id'] !== $uid) {
			if (!$this->may($uid, VehicleAccess::VIEW, $entity->getVehicleId())) {
				return self::answer($uid, $row);
			}
			// Whether the booker read their notice is the booker's and their approvers' to know; an
			// answer stays its writer's.
			if (!$this->may($uid, VehicleAccess::EDIT, $entity->getVehicleId())) {
				$row['seen_at'] = null;
				if ($row['approval_by'] !== $uid) {
					$row['approval_comment'] = null;
				}
			}

			return $row;
		}
		// Set by somebody else and ended by the account: the note, the workshop and who set it are theirs.
		if ($entity instanceof Outage && $row['created_by'] !== $uid && !$this->may($uid, VehicleAccess::VIEW, $entity->getVehicleId())) {
			return [
				'uuid' => $row['uuid'],
				'ended_by' => $uid,
				'ended_at' => $row['ended_at'],
				'withheld' => $l->t('The rest of this row belongs to a vehicle you can no longer see.'),
			];
		}
		// The account's own lists: no vehicle holds them, so no grant decides over them.
		if (($entity instanceof Partner || $entity instanceof CostCentre) && $entity->getUserId() === $uid) {
			return $row;
		}
		if ($entity instanceof Maintenance && !$this->may($uid, VehicleAccess::VIEW, $entity->getVehicleId())) {
			$row = array_merge($row, array_fill_keys(array_map($entity->propertyToColumn(...), Maintenance::KEPT), null));
		}
		$vehicle = $entity instanceof Vehicle ? $entity : null;
		$about = $entity instanceof Audit ? $this->audit->aboutOf($entity) : null;
		$vehicleId = $entity instanceof Audit ? ($about['vehicle_id'] ?? null) : $this->vehicleOf($entity);
		if (in_array($table, self::AUTHORED, true) || ($row['created_by'] ?? null) !== $uid || $this->may($uid, self::readWith($uid, $entity), $vehicleId, $vehicle)) {
			if ($vehicle !== null && !$this->may($uid, VehicleAccess::COSTS, (int)$vehicle->getId(), $vehicle)) {
				$row = array_merge($row, array_fill_keys(self::PRICES, null));
			}
			// An entry's money shows with costs, or to whoever entered it (VehicleAccess::mayCost()).
			$money = $entity instanceof Audit ? self::MONEY[$entity->getEntity()] ?? [] : [];
			if ($money !== [] && ($about['created_by'] ?? null) !== $uid && !$this->may($uid, VehicleAccess::COSTS, $vehicleId)) {
				$row['diff_json']['fields'] = array_diff_key($row['diff_json']['fields'] ?? [], array_flip($money));
			}

			return $row;
		}

		return [
			'uuid' => $row['uuid'] ?? null,
			'created_by' => $uid,
			'created_at' => $row['created_at'] ?? null,
			'withheld' => $this->may($uid, VehicleAccess::VIEW, $vehicleId, $vehicle)
				? $l->t('Your access to this vehicle no longer shows the rest of this row.')
				: $l->t('The rest of this row belongs to a vehicle you can no longer see.'),
		];
	}

	/**
	 * The operation the app asks before it shows such a row: a budget needs `costs`, the grants
	 * `own` (GrantService::list()), the recipient lists `edit` (RecipientService::list()). A list
	 * row that names the account itself is about it, so seeing the vehicle is enough there. A
	 * grant needs no such case: one that names its grantee was written by somebody else.
	 */
	private static function readWith(string $uid, BaseEntity $entity): string {
		return match (true) {
			$entity instanceof Budget => VehicleAccess::COSTS,
			($entity instanceof ReminderRecipient || $entity instanceof BookingRecipient) && $entity->getUserId() === $uid => VehicleAccess::VIEW,
			$entity instanceof Access => VehicleAccess::OWN,
			$entity instanceof ReminderRecipient, $entity instanceof BookingRecipient => VehicleAccess::EDIT,
			default => VehicleAccess::VIEW,
		};
	}

	private function vehicleOf(BaseEntity $entity): ?int {
		return match (true) {
			$entity instanceof Vehicle => (int)$entity->getId(),
			// The rest of the tables that mirror shared state; AUTHORED took the others.
			$entity instanceof Access, $entity instanceof Reminder, $entity instanceof ReminderRecipient, $entity instanceof BookingRecipient, $entity instanceof Budget, $entity instanceof Outage => $entity->getVehicleId(),
			default => null,
		};
	}

	/**
	 * @param Vehicle|null $vehicle the vehicle itself when the row is one, to read it no second time
	 */
	private function may(string $uid, string $operation, ?int $vehicleId, ?Vehicle $vehicle = null): bool {
		if ($vehicleId === null) {
			return false;
		}
		$key = $uid . "\0" . $vehicleId;
		if (!array_key_exists($key, $this->held)) {
			try {
				$vehicle ??= $this->vehicles->findAnyById($vehicleId);
				// The trash is its owner's alone: every route finds a trashed vehicle gone for the
				// rest (VehicleGate::reach()), and only the owner restores it.
				$this->held[$key] = $vehicle->getDeletedAt() !== null && $vehicle->getUserId() !== $uid
					? []
					: $this->access->operations($uid, $vehicle);
			} catch (DoesNotExistException) {
				$this->held[$key] = [];
			}
		}

		return in_array($operation, $this->held[$key], true);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function answer(string $uid, array $row): array {
		$kept = array_intersect_key($row, array_flip(self::ANSWER));
		foreach (self::WRITTEN_BY as $writer => $columns) {
			if ($row[$writer] !== $uid) {
				$kept = array_diff_key($kept, array_flip($columns));
			}
		}

		return $kept;
	}

	/** @return array<string, mixed> column => value, as the table holds it */
	private static function row(BaseEntity $entity): array {
		$row = [];
		foreach (array_keys($entity->getFieldTypes()) as $property) {
			$value = $entity->{'get' . ucfirst($property)}();
			// A DATE column comes back as a DateTime, which JSON would spell as an object.
			$row[$entity->propertyToColumn($property)] = $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
		}

		return $row;
	}
}
