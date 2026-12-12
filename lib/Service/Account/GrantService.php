<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Account;

use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Db\AccessMapper;
use OCA\NextFleet\Db\BookingRecipientMapper;
use OCA\NextFleet\Db\ReminderRecipient;
use OCA\NextFleet\Db\ReminderRecipientMapper;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\Once;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCA\NextFleet\Service\Reminders\BookingNotices;
use OCA\NextFleet\Service\Reminders\GrantNotices;
use OCA\NextFleet\Service\Reminders\Names;
use OCA\NextFleet\Service\Reminders\NotificationService;
use OCA\NextFleet\Service\Support\Field;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Who else may use a vehicle: the owner grants, re-roles and revokes a user's or a group's role
 * (CONTEXT.md, Vehicle Access), and a grantee reads or leaves their own. What a grant allows is
 * VehicleAccess's to say; this writes the rows it reads, and tells the grantee.
 *
 * @psalm-import-type NextFleetGrant from \OCA\NextFleet\ResponseDefinitions
 * @psalm-import-type NextFleetHeld from \OCA\NextFleet\ResponseDefinitions
 */
class GrantService {
	use TTransactional;

	/** What holders() calls the owner: a role no grant carries. */
	private const OWNER = 'owner';

	/** @var array<string, list<string>> by group id, what noteGroup() found */
	private array $members = [];

	public function __construct(
		private AccessMapper $grants,
		private VehicleGate $gate,
		private VehicleAccess $access,
		private VehicleMapper $vehicles,
		private ReminderRecipientMapper $recipients,
		private BookingRecipientMapper $bookingRecipients,
		private IUserManager $users,
		private IGroupManager $groups,
		private Names $names,
		private Sharable $sharable,
		private GrantNotices $notices,
		private NotificationService $reminderNotices,
		private BookingNotices $bookingNotices,
		private IDBConnection $db,
		private Pending $pending,
		private LoggerInterface $logger,
		private SyncEpoch $epoch,
		private BookingService $pool,
		private Publisher $activity,
	) {
	}

	/**
	 * After a grant changed: what a grantee may read of rows already synced may have changed with
	 * it, and no row did. On a vehicle that keeps its costs, every role reads the amounts its own
	 * way (VehicleAccess::COSTS). Where they are shared, a change across `edit` resets too: a
	 * booking shows its approval comment to the approvers (BookingService). A grant that gives
	 * `log` resets too: the owner's partner list goes to whoever may log (SyncService::partners()),
	 * and the vehicle may be held already, through another grant. One that takes `log` does not: the
	 * client drops the list by `may`, as it drops a vehicle it no longer reaches. A change between
	 * `log` and `view` alters a booking's `may` as well; that waits for the row's next change, as
	 * the server checks each act anyway.
	 *
	 * @param ?string $was the grant's role before, null for no grant
	 * @param ?string $is its role after, null for none
	 */
	private function resync(Vehicle $vehicle, ?string $was, ?string $is): void {
		if (!$vehicle->sharesCosts()
			|| self::covers(VehicleAccess::EDIT, $was) !== self::covers(VehicleAccess::EDIT, $is)
			|| (!self::covers(VehicleAccess::LOG, $was) && self::covers(VehicleAccess::LOG, $is))) {
			$this->epoch->reset();
		}
	}

	/** Whether a grant of this role, null for none, gives its grantees the operation. */
	private static function covers(string $operation, ?string $role): bool {
		return $role !== null && in_array($role, VehicleAccess::rolesCovering($operation), true);
	}

	/**
	 * @return list<NextFleetGrant>
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user does not own this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 */
	public function list(string $userId, string $vehicleUuid): array {
		return $this->of($this->gate->reach($userId, VehicleAccess::OWN, $vehicleUuid));
	}

	/**
	 * Gives a user or a group a role on the vehicle. One row per grantee: granting somebody who
	 * already holds a grant changes its role, so no second row is left for "strongest wins" to
	 * quietly pick between.
	 *
	 * @param array<string, mixed> $fields `grantee`, `grantee_type` (`user` or `group`) and `role`;
	 *                                     `take_now` optional: true for a new grant, kept on one given again
	 * @return list<NextFleetGrant> the list as it now stands
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user does not own this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 * @throws \InvalidArgumentException if the grantee does not exist, is the owner, the role is none, or `take_now` no boolean
	 */
	public function grant(string $userId, string $vehicleUuid, array $fields): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::OWN, $vehicleUuid);
		$once = Once::of(
			$fields,
			$this->grants,
			static fn (Access $row): bool => $row->getVehicleId() === (int)$vehicle->getId(),
			fn (): array => $this->of($vehicle),
		);

		return $once->run(fn (): array => $this->insert($userId, $vehicle, $fields, $once));
	}

	/**
	 * What grant() writes once it knows the request is no retry.
	 *
	 * @param array<string, mixed> $fields
	 * @param Once<Access> $once
	 * @return list<NextFleetGrant>
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user no longer owns the vehicle once it is held
	 * @throws \InvalidArgumentException
	 */
	private function insert(string $userId, Vehicle $vehicle, array $fields, Once $once): array {
		$role = Field::word('role', $fields['role'] ?? null, VehicleAccess::roles());
		$takeNow = self::requestedTakeNow($fields);
		[$grantee, $type] = $this->grantee($userId, $fields['grantee'] ?? null, $fields['grantee_type'] ?? null);
		if ($type === Access::USER && $grantee === $vehicle->getUserId()) {
			throw new \InvalidArgumentException('The owner holds every right already');
		}

		// Retried on a deadlock (docs/architecture.md#concurrency).
		/** @var array{?Access, list<string>, ?string, list<array{\OCA\NextFleet\Db\Booking, bool}>} $done */
		$done = $this->atomicRetry(function () use ($userId, $vehicle, $grantee, $type, $role, $takeNow, $once): array {
			$this->vehicles->hold((int)$vehicle->getId());
			// The access check read the owner before the hold. A transfer to the grantee committed
			// in between would leave the new owner holding a grant, live once the vehicle moves on.
			if ($this->vehicles->ownerOf((int)$vehicle->getId()) !== $userId) {
				throw new \OCA\NextFleet\Exception\AccessDeniedException();
			}
			$once->check();
			$answering = $this->answering($vehicle, $grantee, $type, $role);
			foreach ($this->grants->findByVehicle((int)$vehicle->getId()) as $one) {
				if ($one->getGrantee() === $grantee && $one->getGranteeType() === $type) {
					$was = $one->getRole();
					$this->recast($one, $role, $takeNow);
					return [null, $answering, $was, $this->lapse($vehicle, $was, $role)];
				}
			}

			$row = new Access();
			$once->stamp($row);
			$row->setVehicleId((int)$vehicle->getId());
			$row->setGrantee($grantee);
			$row->setGranteeType($type);
			$row->setRole($role);
			$row->setTakeNow($takeNow ?? true);
			$row->setCreatedBy($userId);

			return [$this->grants->insert($row), $answering, null, []];
		}, $this->db);
		[$new, $answering, $was, $lapsed] = $done;
		// After the commit: a notification out before a rollback would go out again.
		if ($new !== null) {
			if (!$this->took($new)) {
				throw new \InvalidArgumentException('grantee is no ' . $type . ' you may grant to');
			}
			$this->notices->tell($vehicle, $new);
			$this->publish($vehicle, Publisher::GIVEN, $grantee, $type, $role, $userId);
		} elseif ($was !== $role) {
			$this->publish($vehicle, Publisher::CHANGED, $grantee, $type, $role, $userId);
		}
		$this->bookingNotices->tellWaiting($vehicle, $answering);
		$this->pool->tellLapsed($vehicle, $lapsed, $userId);
		$this->resync($vehicle, $was, $role);

		return $this->of($vehicle);
	}

	/**
	 * A new role on one grant, and whether it allows Take it now. Every role covers `view`, so a
	 * change takes nobody off the vehicle and nobody off its recipients.
	 *
	 * @param array<string, mixed> $fields `role`; `take_now` optional, kept as it is without it
	 * @return list<NextFleetGrant> the list as it now stands
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user does not own this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if either the vehicle or the grant on it is not there
	 * @throws \InvalidArgumentException if the role is none, or `take_now` no boolean
	 */
	public function change(string $userId, string $vehicleUuid, string $grantUuid, array $fields): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::OWN, $vehicleUuid);
		$role = Field::word('role', $fields['role'] ?? null, VehicleAccess::roles());
		$takeNow = self::requestedTakeNow($fields);

		/** @var list<string> $answering */
		/** @var Access $grant */
		/** @var string $was */
		/** @var list<array{\OCA\NextFleet\Db\Booking, bool}> $lapsed */
		[$answering, $grant, $was, $lapsed] = $this->atomicRetry(function () use ($vehicle, $grantUuid, $role, $takeNow): array {
			$this->vehicles->hold((int)$vehicle->getId());
			$grant = $this->grants->findOnVehicle((int)$vehicle->getId(), $grantUuid);
			$answering = $this->answering($vehicle, $grant->getGrantee(), $grant->getGranteeType(), $role);
			$was = $grant->getRole();
			$this->recast($grant, $role, $takeNow);

			return [$answering, $grant, $was, $this->lapse($vehicle, $was, $role)];
		}, $this->db);
		if ($was !== $role) {
			$this->publish($vehicle, Publisher::CHANGED, $grant->getGrantee(), $grant->getGranteeType(), $role, $userId);
		}
		$this->bookingNotices->tellWaiting($vehicle, $answering);
		$this->pool->tellLapsed($vehicle, $lapsed, $userId);
		$this->resync($vehicle, $was, $role);

		return $this->of($vehicle);
	}

	/**
	 * Takes one grant away. Soft-deleted like every row (docs/architecture.md#data-model), so who
	 * had access when stays on record; granting the same grantee again is a new row.
	 *
	 * @return list<NextFleetGrant> the list as it now stands
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user does not own this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if either the vehicle or the grant on it is not there
	 */
	public function revoke(string $userId, string $vehicleUuid, string $grantUuid): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::OWN, $vehicleUuid);

		/** @var array{list<string>, Access, list<array{\OCA\NextFleet\Db\Booking, bool}>}|null $revoked */
		$revoked = $this->atomicRetry(function () use ($vehicle, $grantUuid): ?array {
			$this->vehicles->hold((int)$vehicle->getId());
			$grant = $this->grants->findAnyOnVehicle((int)$vehicle->getId(), $grantUuid);
			if ($grant->getDeletedAt() !== null) {
				return null;
			}
			$saw = $this->seeing($vehicle);
			$this->grants->softDelete($grant, $grant->getUpdatedAt());

			return [$this->prune($vehicle, $saw), $grant, $this->lapse($vehicle, $grant->getRole(), null)];
		}, $this->db);
		if ($revoked !== null) {
			[$pruned, $grant, $lapsed] = $revoked;
			$was = $grant->getRole();
			$this->notices->withdraw($grantUuid);
			$this->publish($vehicle, Publisher::REVOKED, $grant->getGrantee(), $grant->getGranteeType(), $was, $userId);
			$this->unremind((int)$vehicle->getId(), $pruned);
			$this->pool->tellLapsed($vehicle, $lapsed, $userId);
			$this->resync($vehicle, $was, null);
		}

		return $this->of($vehicle);
	}

	/**
	 * Gives back the caller's own grant: the row in their name, never a group's. A personal
	 * opt-out from a group would be a weaker row beating a stronger one, so a group stays the
	 * owner's to change (CONTEXT.md, Vehicle Access). Revoking's rules apply.
	 *
	 * @return NextFleetHeld what they still hold
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user does not see this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException if no grant names them, the owner included
	 */
	public function leave(string $userId, string $vehicleUuid): array {
		$vehicle = $this->gate->reach($userId, VehicleAccess::VIEW, $vehicleUuid);

		/** @var Access $grant */
		/** @var list<string> $pruned */
		/** @var list<array{\OCA\NextFleet\Db\Booking, bool}> $lapsed */
		[$grant, $pruned, $lapsed] = $this->atomicRetry(function () use ($userId, $vehicle): array {
			$this->vehicles->hold((int)$vehicle->getId());
			// No group ids: only the row in their own name.
			$grant = $this->grants->findGrants((int)$vehicle->getId(), $userId, [])[0]
				?? throw new DoesNotExistException('No grant of your own');
			$saw = $this->seeing($vehicle);
			$this->grants->softDelete($grant, $grant->getUpdatedAt());

			return [$grant, $this->prune($vehicle, $saw), $this->lapse($vehicle, $grant->getRole(), null)];
		}, $this->db);
		$this->notices->withdraw($grant->getUuid());
		$this->publish($vehicle, Publisher::LEFT, $userId, Access::USER, $grant->getRole(), $userId);
		$this->unremind((int)$vehicle->getId(), $pruned);
		$this->pool->tellLapsed($vehicle, $lapsed, $userId);
		$this->resync($vehicle, $grant->getRole(), null);

		return $this->holding($userId, $vehicle);
	}

	/**
	 * An access row, for an act a person did by hand: a group gone, a member out of it, an erasure
	 * or a transfer is none.
	 */
	private function publish(Vehicle $vehicle, string $subject, string $grantee, string $type, string $role, string $actor): void {
		$this->activity->publish($vehicle, $subject, ['grantee' => $grantee, 'grantee_type' => $type, 'role' => $role], $actor);
	}

	/**
	 * Takes every grant off a vehicle whose owner is erased, by revoking's rules. In the caller's
	 * transaction and under its hold, so the vehicle closes with them (ErasureService::erase()).
	 * Whom it prunes needs no withdrawal of its own: the vehicle's close withdraws every notice.
	 * Nor are bookings cancelled (BookingService::lapse()): a closed vehicle is nobody's to book,
	 * and nobody is left who could bring it back.
	 *
	 * @return list<string> the grants revoked, whose notices the caller withdraws after its commit
	 */
	public function revokeAll(Vehicle $vehicle): array {
		$saw = $this->seeing($vehicle);
		$revoked = [];
		foreach ($this->grants->findByVehicle((int)$vehicle->getId()) as $grant) {
			$this->grants->softDelete($grant, $grant->getUpdatedAt());
			$revoked[] = $grant->getUuid();
		}
		$this->prune($vehicle, $saw);

		return $revoked;
	}

	/**
	 * Notes which of its vehicles' recipients a group about to be deleted holds: once it is gone,
	 * nothing tells them from a recipient who never saw the car, and forgetGroup() needs to.
	 */
	public function noteGroup(string $groupId): void {
		$members = [];
		foreach ($this->grants->findByGroup($groupId) as $grant) {
			foreach ($this->recipients->findByVehicle($grant->getVehicleId()) as $recipient) {
				if ($this->groups->isInGroup($recipient->getUserId(), $groupId)) {
					$members[] = $recipient->getUserId();
				}
			}
		}
		$this->members[$groupId] = array_values(array_unique($members));
	}

	/**
	 * Revokes a deleted group's grants and takes it off every booking list: a group made later
	 * under the same id would otherwise inherit every car the old one reached, and its place on the
	 * lists. Revoking's rules apply, one vehicle per transaction under its hold. The members
	 * noteGroup() found count as having seen the car; without it, every recipient who no longer
	 * sees the car comes off. Run once the group is gone, and pending until done
	 * (docs/architecture.md#data-model, "Both finish, whatever fails").
	 *
	 * @param int|null $since when the group went, for a finish: a grant made or changed later, or
	 *                        a place on a list given later, is the owner's for a group made again
	 *                        under the same id
	 */
	public function forgetGroup(string $groupId, ?int $since = null): void {
		$mark = $this->pending->begin(Pending::GROUP, $groupId, $since);
		$this->bookingRecipients->deleteEverywhere(Access::GROUP, $groupId, $since);
		$members = $this->members[$groupId] ?? null;
		unset($this->members[$groupId]);
		foreach ($this->grants->findByGroup($groupId) as $grant) {
			if ($since === null || $grant->getUpdatedAt() <= $since) {
				$this->revokeGone($grant, $members);
			}
		}
		$this->pending->end($mark);
	}

	/**
	 * Finishes every group's revokes a failure left pending (PendingJob), a group of that id made again or not.
	 *
	 * @return list<array{id: string, error: \Throwable}> the groups whose revokes failed again, still marked
	 */
	public function finish(): array {
		$failed = [];
		foreach ($this->pending->of(Pending::GROUP) as ['id' => $groupId, 'since' => $since]) {
			try {
				$this->forgetGroup($groupId, $since);
			} catch (\Throwable $e) {
				$this->logger->error('A deleted group\'s pending revokes failed again', ['app' => Application::APP_ID, 'group' => $groupId, 'exception' => $e]);
				$failed[] = ['id' => $groupId, 'error' => $e];
			}
		}

		return $failed;
	}

	/**
	 * A member just added to a group reads each car the group is granted as its role lets them,
	 * and no row changed: resync() as for a grant to them alone.
	 */
	public function joined(string $groupId): void {
		foreach ($this->grants->findByGroup($groupId) as $grant) {
			try {
				$vehicle = $this->vehicles->findAnyById($grant->getVehicleId());
			} catch (DoesNotExistException) {
				// Gone meanwhile: nobody reads it, and a throw here would fail core's group add.
				continue;
			}
			$this->resync($vehicle, null, $grant->getRole());
		}
	}

	/**
	 * Takes a member just out of a group off the recipients of each car the group reached when
	 * they left, unless they still see it another way: no revoke runs, so prune() would never hear
	 * of them. The group's grants stand. One vehicle per transaction under its hold.
	 *
	 * Queued (ForgetMemberJob), so the group may be gone by then. Its grants revoked since
	 * `$removedAt` still count: forgetGroup() counted only who was still a member. A vehicle that
	 * fails leaves the others done; the first failure is thrown after them, so the job runs again.
	 *
	 * @throws \Throwable
	 */
	public function forgetMember(string $groupId, string $userId, int $removedAt): void {
		$failed = null;
		foreach ($this->grants->findByGroup($groupId, $removedAt) as $grant) {
			try {
				/** @var Vehicle $vehicle */
				/** @var list<string> $pruned */
				/** @var list<array{\OCA\NextFleet\Db\Booking, bool}> $lapsed */
				[$vehicle, $pruned, $lapsed] = $this->atomicRetry(function () use ($grant, $userId): array {
					$vehicleId = $grant->getVehicleId();
					$this->vehicles->hold($vehicleId);
					$vehicle = $this->vehicles->findAnyById($vehicleId);

					return [$vehicle, $this->prune($vehicle, [$userId]), $this->lapse($vehicle, $grant->getRole(), null)];
				}, $this->db);
				$this->unremind($grant->getVehicleId(), $pruned);
				$this->pool->tellLapsed($vehicle, $lapsed, '');
				// The group's grant stands, but no longer for this member.
				$this->resync($vehicle, $grant->getRole(), null);
			} catch (\Throwable $e) {
				$failed ??= $e;
			}
		}
		if ($failed !== null) {
			throw $failed;
		}
	}

	/**
	 * Revokes one grant whose grantee is gone, by revoking's rules, under its vehicle's hold.
	 *
	 * @param ?list<string> $members who saw the vehicle through it though it no longer says so;
	 *                               null for not known, which counts every recipient
	 */
	private function revokeGone(Access $grant, ?array $members): void {
		/** @var Vehicle|null $vehicle */
		/** @var list<string> $pruned */
		/** @var ?string $was */
		/** @var list<array{\OCA\NextFleet\Db\Booking, bool}> $lapsed */
		[$vehicle, $pruned, $was, $lapsed] = $this->atomicRetry(function () use ($grant, $members): array {
			$vehicleId = $grant->getVehicleId();
			$this->vehicles->hold($vehicleId);
			// Read again under the hold, for a token no owner's revoke has moved since.
			try {
				$grant = $this->grants->findOnVehicle($vehicleId, $grant->getUuid());
			} catch (DoesNotExistException) {
				return [null, [], null, []];
			}
			$vehicle = $this->vehicles->findAnyById($vehicleId);
			$saw = $members === null
				? array_map(static fn (ReminderRecipient $recipient): string => $recipient->getUserId(), $this->recipients->findByVehicle($vehicleId))
				: [...$this->seeing($vehicle), ...$members];
			$this->grants->softDelete($grant, $grant->getUpdatedAt());

			return [$vehicle, $this->prune($vehicle, $saw), $grant->getRole(), $this->lapse($vehicle, $grant->getRole(), null)];
		}, $this->db);
		$this->notices->withdraw($grant->getUuid());
		$this->unremind($grant->getVehicleId(), $pruned);
		if ($vehicle !== null) {
			$this->pool->tellLapsed($vehicle, $lapsed, '');
			$this->resync($vehicle, $was, null);
		}
	}

	/**
	 * Whether a new grant's grantee still exists now that the row is in. One deleted since
	 * grantee() found it ran its erasure or forgetGroup() before the row existed, and the grant
	 * would wait for whoever takes the name next - so the row goes, for good: nobody was told of
	 * it or saw it. Asked under the vehicle's hold, so a grant of the same name made meanwhile is
	 * answered for too, not removed behind its back. Never erases the grantee: a backend briefly
	 * out of reach answers "no such user" for a live account (docs/architecture.md#data-model).
	 */
	private function took(Access $grant): bool {
		/** @var list<string>|null $pruned null while the grantee exists */
		$pruned = $this->atomicRetry(function () use ($grant): ?array {
			$vehicleId = $grant->getVehicleId();
			$this->vehicles->hold($vehicleId);
			if ($this->names->existsNow($grant->getGranteeType() === Access::USER ? Access::USER : Access::GROUP, $grant->getGrantee())) {
				return null;
			}
			$vehicle = $this->vehicles->findAnyById($vehicleId);
			$saw = $this->seeing($vehicle);
			$this->grants->discard($grant);

			return $this->prune($vehicle, $saw);
		}, $this->db);
		if ($pruned === null) {
			return true;
		}
		$this->unremind($grant->getVehicleId(), $pruned);

		return false;
	}

	/**
	 * What the caller holds through grants: their own role, which they may leave, and each group
	 * that reaches the vehicle with its role, which only the owner can change. The owner holds no
	 * grant, so nothing - the screen offers them neither.
	 *
	 * @return NextFleetHeld
	 * @throws \OCA\NextFleet\Exception\AccessDeniedException if the user does not see this vehicle
	 * @throws \OCP\AppFramework\Db\DoesNotExistException
	 */
	public function held(string $userId, string $vehicleUuid): array {
		return $this->holding($userId, $this->gate->reach($userId, VehicleAccess::VIEW, $vehicleUuid));
	}

	/**
	 * @return NextFleetHeld
	 */
	private function holding(string $userId, Vehicle $vehicle): array {
		$held = ['role' => null, 'groups' => [], 'holders' => []];
		if ($vehicle->getUserId() === $userId) {
			return $held;
		}

		$user = $this->users->get($userId);
		$groupIds = $user === null ? [] : array_values($this->groups->getUserGroupIds($user));
		foreach ($this->grants->findGrants((int)$vehicle->getId(), $userId, $groupIds) as $grant) {
			if ($grant->getGranteeType() === Access::USER) {
				$held['role'] = $grant->getRole();
			} else {
				$held['groups'][] = ['grantee' => $grant->getGrantee(), 'display_name' => $this->displayName($grant), 'role' => $grant->getRole()];
			}
		}
		// Somebody who just left holds nothing, and is told no more than a stranger.
		if ($held['role'] !== null || $held['groups'] !== []) {
			$held['holders'] = $this->holders($vehicle);
		}

		return $held;
	}

	/**
	 * Who reads the vehicle, as a grantee may know it: whoever they hand a trip's purpose to
	 * (docs/legal.md). Display names only: the one list of people a grantee did not meet through a
	 * row, which carry uids (docs/security.md, accepted risks). An account without a
	 * display name shows its uid as one, as everywhere in Nextcloud. A grantee gone from the
	 * instance reaches nobody, so it is left out rather than shown by the id its row keeps.
	 *
	 * @return list<array{display_name: string, grantee_type: string, role: string}>
	 */
	private function holders(Vehicle $vehicle): array {
		$owner = $this->users->getDisplayName($vehicle->getUserId());
		$holders = $owner === null ? [] : [['display_name' => $owner, 'grantee_type' => Access::USER, 'role' => self::OWNER]];
		foreach ($this->grants->findByVehicle((int)$vehicle->getId()) as $grant) {
			$name = $grant->getGranteeType() === Access::GROUP
				? $this->groups->get($grant->getGrantee())?->getDisplayName()
				: $this->users->getDisplayName($grant->getGrantee());
			if ($name !== null) {
				$holders[] = ['display_name' => $name, 'grantee_type' => $grant->getGranteeType(), 'role' => $grant->getRole()];
			}
		}

		return $holders;
	}

	/**
	 * The vehicle's recipients who see it, asked before a change so prune() can tell whom it took
	 * the car from. Asked per recipient, since each may reach it through a group or a second grant
	 * - and a vehicle has a handful of recipients.
	 *
	 * @return list<string>
	 */
	private function seeing(Vehicle $vehicle): array {
		$seeing = [];
		foreach ($this->recipients->findByVehicle((int)$vehicle->getId()) as $recipient) {
			if ($this->access->may($recipient->getUserId(), VehicleAccess::VIEW, $vehicle)) {
				$seeing[] = $recipient->getUserId();
			}
		}

		return $seeing;
	}

	/**
	 * Takes off the vehicle's recipients whom the change took the car from: a reminder would name a
	 * car its link cannot open. Whoever never saw it - a bookkeeper on the owner's list - lost
	 * nothing and stays. In the caller's transaction, so the list and the grants change together.
	 *
	 * @param list<string> $saw what seeing() answered before the change
	 * @return list<string> whom it took off, for unremind() once the caller has committed
	 */
	private function prune(Vehicle $vehicle, array $saw): array {
		$pruned = [];
		foreach (array_unique($saw) as $userId) {
			if (!$this->access->may($userId, VehicleAccess::VIEW, $vehicle)) {
				$this->recipients->deleteByUser((int)$vehicle->getId(), $userId);
				$pruned[] = $userId;
			}
		}

		return $pruned;
	}

	/**
	 * Takes back the reminders prune() took its recipients off: a notice left standing would still
	 * name the car. After the commit, so a rollback leaves them told.
	 *
	 * @param list<string> $pruned
	 */
	private function unremind(int $vehicleId, array $pruned): void {
		foreach ($pruned as $userId) {
			$this->reminderNotices->withdrawFrom($vehicleId, $userId);
		}
	}

	/**
	 * Cancels what a grant going from role `$was` to `$is` (null for none) takes the right to book
	 * from (BookingService::lapse()). Only one that took `log` can. In the caller's transaction,
	 * after the grant's write.
	 *
	 * @return list<array{\OCA\NextFleet\Db\Booking, bool}> for BookingService::tellLapsed() once the caller has committed
	 */
	private function lapse(Vehicle $vehicle, ?string $was, ?string $is): array {
		return self::covers(VehicleAccess::LOG, $was) && !self::covers(VehicleAccess::LOG, $is) ? $this->pool->lapse($vehicle) : [];
	}

	/**
	 * A user or a group as the instance spells it (Names::spelled()), one the caller may grant to.
	 *
	 * @return array{string, string} the grantee and its type
	 * @throws \InvalidArgumentException
	 */
	private function grantee(string $userId, mixed $name, mixed $type): array {
		$type = Field::word('grantee_type', $type, [Access::USER, Access::GROUP]);
		if (!is_string($name) || $name === '') {
			throw new \InvalidArgumentException('grantee names a user or a group');
		}
		$grantee = $this->names->spelled($type, $name);
		// One answer for both: under "members only", whether somebody outside the owner's groups
		// exists is not the owner's to learn.
		if ($grantee === null || !$this->sharable->reaches($userId, $grantee, $type)) {
			throw new \InvalidArgumentException('grantee is no ' . $type . ' you may grant to');
		}

		return [$grantee, $type];
	}

	/**
	 * Whom a grant about to be written makes an approver (VehicleAccess::mayApprove()): the
	 * accounts it names, a group by its members, that hold no `edit` yet. Asked before the write,
	 * so BookingNotices::tellWaiting() asks nobody twice.
	 *
	 * @return list<string>
	 */
	private function answering(Vehicle $vehicle, string $grantee, string $type, string $role): array {
		if (!self::covers(VehicleAccess::EDIT, $role)) {
			return [];
		}
		$uids = $type === Access::USER ? [$grantee] : $this->names->members($grantee);

		return array_values(array_filter($uids, fn (string $uid): bool => !$this->access->may($uid, VehicleAccess::EDIT, $vehicle)));
	}

	/**
	 * Whether a grant allows Take it now, as the request says, or null where it says nothing: a
	 * client that sends the role alone must not undo the owner's block. A null says nothing too,
	 * as openapi.json offers it.
	 *
	 * @param array<string, mixed> $fields
	 * @throws \InvalidArgumentException
	 */
	private static function requestedTakeNow(array $fields): ?bool {
		return isset($fields['take_now']) ? Field::flag('take_now', $fields['take_now']) : null;
	}

	/**
	 * A new role on a grant the caller holds the vehicle for, and its Take it now unless null.
	 * Checked against the token the row was just read with: the vehicle is held, so nobody moved
	 * it since. The value stays while the role is one the switch is not shown for.
	 */
	private function recast(Access $grant, string $role, ?bool $takeNow): void {
		$takeNow ??= $grant->takesNow();
		if ($grant->getRole() === $role && $grant->takesNow() === $takeNow) {
			return;
		}
		$grant->setRole($role);
		$grant->setTakeNow($takeNow);
		$this->grants->updateChecked($grant, $grant->getUpdatedAt());
	}

	/**
	 * @return list<NextFleetGrant>
	 */
	private function of(Vehicle $vehicle): array {
		return $this->wired($this->grants->findByVehicle((int)$vehicle->getId()));
	}

	/**
	 * Grants in their wire form, each grantee by name.
	 *
	 * @param list<Access> $grants
	 * @return list<NextFleetGrant>
	 */
	public function wired(array $grants): array {
		return array_map(fn (Access $grant): array => [
			'uuid' => $grant->getUuid(),
			'grantee' => $grant->getGrantee(),
			'grantee_type' => $grant->getGranteeType(),
			'display_name' => $this->displayName($grant),
			'role' => $grant->getRole(),
			'take_now' => $grant->takesNow(),
		], $grants);
	}

	/** A grantee deleted since keeps its row, and its id is all there is to show. */
	private function displayName(Access $grant): string {
		$name = $grant->getGranteeType() === Access::GROUP
			? $this->groups->get($grant->getGrantee())?->getDisplayName()
			: $this->users->getDisplayName($grant->getGrantee());

		return $name ?? $grant->getGrantee();
	}
}
