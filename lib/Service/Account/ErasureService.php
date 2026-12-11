<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Account;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\BackgroundJob\ErasureAgainJob;
use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\AccountTables;
use OCA\NextFleet\Db\BaseMapper;
use OCA\NextFleet\Db\Booking;
use OCA\NextFleet\Db\BookingMapper;
use OCA\NextFleet\Db\BookingRecipientMapper;
use OCA\NextFleet\Db\CostCentreMapper;
use OCA\NextFleet\Db\PartnerMapper;
use OCA\NextFleet\Db\ReminderRecipientMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Reminders\GrantNotices;
use OCA\NextFleet\Service\Reminders\Names;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

/**
 * What a deleted account leaves behind (docs/adr/0008-erasing-a-driver-pseudonymises.md): its
 * uid replaced on every row and no row deleted, except the notice lists it was on and its own
 * copies of the Activity Rows (docs/adr/0015-an-activity-row-holds-ids.md); the vehicles it owned
 * closed. When it renamed a row, every sync cursor handed out before it starts over
 * (SyncService::EPOCH).
 */
class ErasureService {
	use TTransactional;

	/** `:` is outside what Nextcloud allows in a uid (IUserManager::validateUserId()), so no account can take a pseudonym. */
	public const PREFIX = 'erased:';
	private const OLD_PREFIX = 'erased-';
	/**
	 * Seconds until the late pass: far longer than a request that asked after the account before
	 * it went takes to commit. A process that lives longer, such as a background worker, can keep
	 * its cached answer beyond it.
	 */
	public const AGAIN_AFTER = 900;

	/** @var list<BaseMapper> */
	private array $tables;

	public function __construct(
		private IDBConnection $db,
		private ISecureRandom $random,
		private ReminderRecipientMapper $recipients,
		private BookingRecipientMapper $bookingRecipients,
		private PartnerMapper $partners,
		private CostCentreMapper $costCentres,
		private VehicleMapper $vehicles,
		AccountTables $tables,
		private SyncEpoch $epoch,
		private IUserManager $users,
		private GrantService $grants,
		private VehicleService $vehicleService,
		private GrantNotices $grantNotices,
		private Pending $pending,
		private LoggerInterface $logger,
		private AccessMapper $access,
		private BookingMapper $bookings,
		private BookingService $pool,
		private IJobList $jobs,
		private ITimeFactory $time,
		private Names $names,
		private ActivityErasure $activity,
	) {
		$this->tables = $tables->all();
	}

	/**
	 * One pseudonym per pass, so the owner can still tell one former driver's trips from
	 * another's. Random rather than a hash of the uid: a uid is guessable, and a hash of it is
	 * the uid again to anyone who tries. A finish, and a late pass, that take over a pass a
	 * failure left pending rename under its pseudonym (Pending::beginErasure()); a new deletion of
	 * the uid draws its own. The late pass draws its own once the first has ended, so nothing has
	 * to keep the first next to the uid until it comes.
	 *
	 * The account's own vehicles close in the same transaction, each under its hold: nobody is
	 * left who may decide over them, so nobody keeps using them. Their rows stay for the
	 * retention docs/legal.md states; `occ nextfleet:transfer` hands a pool over before this. Its
	 * bookings on other vehicles that are not yet taken end with it (BookingService::lapse()).
	 *
	 * Pending until done (docs/architecture.md, "Both finish, whatever fails"), marked before
	 * anything else can fail. A deletion queues the late pass before the work, so it comes even
	 * when the work fails. A finish queues none: by then the writes in flight at the deletion are
	 * over, and the finish renames what they left.
	 *
	 * @param int|null $since for a finish, when the erasure was first marked: the mark keeps it
	 */
	public function erase(#[\SensitiveParameter] string $uid, ?int $since = null): void {
		[$mark, $pseudonym] = $this->pending->beginErasure($uid, $this->pseudonym(), $since, retry: $since !== null);
		if ($since === null) {
			$this->jobs->scheduleAfter(ErasureAgainJob::class, $this->time->getTime() + self::AGAIN_AFTER, ['uid' => $uid]);
		}
		$this->sweep($uid, $mark, $pseudonym);
	}

	/**
	 * The late pass (ErasureAgainJob). A write in flight as the account went, a booking for a
	 * driver or a Reading under an entry's author, asked whether the account exists before the
	 * erasure and commits its uid after it. No hold keeps every such write out: a group reaches a
	 * vehicle through members Nextcloud has already removed, and a Reading asks nothing of its
	 * author. This pass, in a later process, renames what such a write left, under a pseudonym of
	 * its own, and cancels its bookings.
	 *
	 * An account made again under the uid meanwhile may be a real person: its rows stay, as
	 * finish() leaves them. Asked past the caches (Names::existsNow()): a job worker that found
	 * the account before it went would keep finding it.
	 */
	public function again(#[\SensitiveParameter] string $uid): void {
		// Marked before the account is asked for: a backend out of reach throws, and the job is
		// off the list by then.
		[$mark, $pseudonym] = $this->pending->beginErasure($uid, $this->pseudonym(), null, retry: true);
		if ($this->names->existsNow(Access::USER, $uid)) {
			$this->logger->warning('An erasure\'s late pass was dropped: an account of that uid exists again', ['app' => Application::APP_ID, 'account' => $uid]);
			$this->pending->end($mark);
			return;
		}
		$this->sweep($uid, $mark, $pseudonym);
	}

	private function pseudonym(): string {
		return self::PREFIX . $this->random->generate(20, ISecureRandom::CHAR_LOWER . ISecureRandom::CHAR_DIGITS);
	}

	/**
	 * The work of a pass, which its caller has marked pending.
	 *
	 * @param string $mark what Pending::beginErasure() answered, with the pseudonym
	 */
	private function sweep(#[\SensitiveParameter] string $uid, string $mark, #[\SensitiveParameter] string $pseudonym): void {
		// Retried on a deadlock (docs/architecture.md#concurrency).
		/** @var array{list<Vehicle>, list<string>, int, list<array{Vehicle, list<array{Booking, bool}>}>} $closed */
		$closed = $this->atomicRetry(function () use ($uid, $pseudonym): array {
			$owned = array_map(static fn (Vehicle $vehicle): int => (int)$vehicle->getId(), $this->vehicles->findAnyOwnedBy($uid));
			// The lists it is on, its own grants and its bookings are held so a recipient add, a
			// booking for it or a sweep that asked before the account went commits first, and its row
			// is deleted or renamed here, not left behind; one that waits finds its grant renamed.
			// All in id order, so two erasures at once never hold crosswise.
			$held = array_unique([
				...$owned,
				...$this->recipients->findVehicleIds($uid),
				...$this->bookingRecipients->findVehicleIds($uid),
				...$this->access->findVehicleIdsOf($uid),
				...$this->bookings->findVehicleIdsOf($uid),
			]);
			sort($held);
			foreach ($held as $vehicleId) {
				$this->vehicles->hold($vehicleId);
			}
			$vehicles = [];
			$grants = [];
			$closed = [];
			// Grants on a vehicle already in the trash go too: nobody is left to restore it.
			foreach ($owned as $vehicleId) {
				$vehicle = $this->vehicles->findAnyById($vehicleId);
				// A transfer that committed before the hold made it somebody else's.
				if ($vehicle->getUserId() !== $uid) {
					continue;
				}
				$closed[] = $vehicleId;
				array_push($grants, ...$this->grants->revokeAll($vehicle));
				if ($vehicle->getDeletedAt() === null) {
					$vehicles[] = $this->vehicles->softDelete($vehicle, $vehicle->getUpdatedAt());
				}
			}
			// Most accounts never used the app, so a probe per table spares the rewrites. Asked
			// after the holds, so it sees what a sweep that held first wrote.
			$named = array_values(array_filter($this->tables, static fn (BaseMapper $table): bool => $table->names($uid)));
			if ($named === []) {
				return [$vehicles, $grants, 0, []];
			}
			$this->recipients->deleteAccount($uid);
			$this->bookingRecipients->deleteEverywhere(Access::USER, $uid);
			// Under the holds of every vehicle it owned, so no trip adds a name meanwhile
			// (VehicleMapper::holdOwner()).
			$this->partners->eraseListOf($uid);
			$this->costCentres->eraseListOf($uid);
			$renamed = 0;
			foreach ($named as $table) {
				$renamed += $table->pseudonymise($uid, $pseudonym);
			}
			// After the rename: a pseudonym books nothing, so lapse() finds what was the account's.
			// A vehicle it gave away before the hold is one it may still book on.
			$lapsed = [];
			foreach (array_diff($held, $closed) as $vehicleId) {
				try {
					$vehicle = $this->vehicles->findAnyById($vehicleId);
				} catch (DoesNotExistException) {
					// Vehicles are never deleted for good; a row naming one that is gone holds nothing.
					continue;
				}
				$lapsed[] = [$vehicle, $this->pool->lapse($vehicle)];
			}

			return [$vehicles, $grants, $renamed, $lapsed];
		}, $this->db);

		[$vehicles, $grants, $renamed, $lapsed] = $closed;
		// After the commit: a client reset before it would be handed the uid again, and keep it.
		// Only a renamed row kept its token; a closed vehicle or grant moved its own.
		if ($renamed > 0) {
			$this->epoch->reset();
		}
		foreach ($vehicles as $vehicle) {
			$this->vehicleService->withdraw($vehicle);
		}
		foreach ($grants as $grantUuid) {
			$this->grantNotices->withdraw($grantUuid);
		}
		foreach ($lapsed as [$vehicle, $cancelled]) {
			$this->pool->tellLapsed($vehicle, $cancelled, '');
		}
		// Even when no NextFleet table names the account: one that gave up its access and wrote
		// nothing is still named in the owner's Activity row. Before the end, so a crash in between
		// leaves the pass pending, never the Activity rows unmarked.
		$this->activity->leave($uid, $pseudonym);
		$this->pending->end($mark);
	}

	/**
	 * Finishes every erasure a failure left pending (PendingJob), but none whose uid an account
	 * holds again (docs/architecture.md, "Both finish, whatever fails").
	 *
	 * Their Activity rows are ActivityErasure::finish()'s.
	 *
	 * @return list<array{id: string, error: \Throwable}> the erasures that failed again, still marked
	 */
	public function finish(): array {
		$failed = [];
		foreach ($this->pending->of(Pending::ERASURE) as ['id' => $uid, 'since' => $since, 'marks' => $marks]) {
			try {
				// Past the caches, as again() asks.
				if ($this->names->existsNow(Access::USER, $uid)) {
					$this->logger->warning('A pending erasure was dropped: an account of that uid exists again', ['app' => Application::APP_ID, 'account' => $uid]);
					$this->pending->end(...$marks);
					continue;
				}
				$this->erase($uid, $since);
			} catch (\Throwable $e) {
				$this->logger->error('A pending erasure failed again', ['app' => Application::APP_ID, 'account' => $uid, 'exception' => $e]);
				$failed[] = ['id' => $uid, 'error' => $e];
			}
		}

		return $failed;
	}

	/**
	 * Renames what an erasure before 0.3.0 wrote, `erased-` and the suffix, to `erased:` and the
	 * same suffix: `-` is allowed in a uid, so an account made under the old pseudonym took over
	 * the former driver's rows. The upgrade runs it (lib/Repair/ErasedPseudonyms.php); a second
	 * run finds nothing.
	 *
	 * A pseudonym a live account carries is kept: that account may be a real person, and renaming
	 * its rows would erase them for good. Deleting the account erases them the usual way.
	 *
	 * @return array{renamed: int, kept: list<string>}
	 */
	public function renameOld(): array {
		['old' => $old, 'kept' => $kept] = $this->oldPseudonyms();
		if ($old === []) {
			return ['renamed' => 0, 'kept' => $kept];
		}

		$this->atomic(function () use ($old): void {
			foreach ($old as $account) {
				$pseudonym = self::PREFIX . substr($account, strlen(self::OLD_PREFIX));
				foreach ($this->tables as $table) {
					$table->pseudonymise($account, $pseudonym);
				}
			}
		}, $this->db);
		// Clients hold the rows under the old name, and kept their `updated_at`.
		$this->epoch->reset();

		return ['renamed' => count($old), 'kept' => $kept];
	}

	/**
	 * The pseudonyms from before 0.3.0 still on a row: the ones renameOld() renames, and the
	 * ones it keeps because an account carries them. `occ nextfleet:check` reports both.
	 *
	 * @return array{old: list<string>, kept: list<string>}
	 */
	public function oldPseudonyms(): array {
		$found = [];
		foreach ($this->tables as $table) {
			foreach ($table->accountsStartingWith(self::OLD_PREFIX) as $account) {
				if (self::isOld($account)) {
					$found[$account] = true;
				}
			}
		}
		$old = [];
		$kept = [];
		foreach (array_keys($found) as $account) {
			if ($this->users->userExists($account)) {
				$kept[] = $account;
			} else {
				$old[] = $account;
			}
		}

		return ['old' => $old, 'kept' => $kept];
	}

	/** Whether a row's account column names an erased account, which nobody answers for. */
	public static function isPseudonym(string $account): bool {
		return str_starts_with($account, self::PREFIX);
	}

	/** The prefix alone matches a uid somebody chose, which is no pseudonym. */
	private static function isOld(string $uid): bool {
		return preg_match('/^' . self::OLD_PREFIX . '[a-z0-9]{20}$/', $uid) === 1;
	}
}
