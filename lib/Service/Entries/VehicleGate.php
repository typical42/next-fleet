<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Entries;

use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Exception\AccessDeniedException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IUserManager;

/**
 * The one gate every uuid-addressed route goes through (docs/adr/0001-own-access-table.md): the
 * vehicle, or the reason there is none for this user, and then the second gate an Entry on it
 * passes. One class, so a second copy is never a second place to forget an operation; the rules
 * themselves are VehicleAccess's.
 */
class VehicleGate {
	public function __construct(
		private VehicleMapper $mapper,
		private VehicleAccess $access,
		private IUserManager $users,
	) {
	}

	/**
	 * @throws DoesNotExistException
	 * @throws AccessDeniedException
	 */
	public function reach(string $userId, string $operation, string $uuid): Vehicle {
		return $this->permit($userId, $operation, $this->mapper->findByUuid($uuid));
	}

	/**
	 * The gate once a row is in hand. Apart from reach() only because a restore looks the row up
	 * differently and must still be refused by the same rule.
	 *
	 * @throws AccessDeniedException
	 */
	public function permit(string $userId, string $operation, Vehicle $vehicle): Vehicle {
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
	 * Refuses a change to an Entry the user may not make; it writes nothing. The second gate an
	 * Entry passes, once reach() let the vehicle through with `log` and the Entry is found on it
	 * (VehicleAccess::mayChange()). Here once, for the five Entry services.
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
	 * Whose vehicle a grantee is looking at. An owner with no account - an erased one's pseudonym
	 * (docs/adr/0008-erasing-a-driver-pseudonymises.md) - reads as the uid the row carries.
	 *
	 * @param array<string, string> $names the names already looked up, by uid
	 */
	public function nameOwner(string $userId, Vehicle $vehicle, array &$names = []): void {
		$owner = $vehicle->getUserId();
		if ($owner === $userId) {
			return;
		}
		$names[$owner] ??= $this->users->getDisplayName($owner) ?? $owner;
		$vehicle->setOwnedBy($names[$owner]);
	}
}
