<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Entries;

use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Db\VehicleMapper;
use OCA\NextFleet\Exception\AccessDeniedException;
use OCA\NextFleet\Service\Entries\VehicleAccess;
use OCA\NextFleet\Service\Entries\VehicleGate;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Who gets through to a vehicle and to an Entry on it. The rules themselves are VehicleAccess's
 * (VehicleAccessTest); here it stands for the answer.
 */
class VehicleGateTest extends TestCase {
	private const UUID = '0195e2f1-0000-4000-8000-000000000001';
	private const OWNER = 'alice';
	private const DRIVER = 'carol';
	private const STRANGER = 'bob';

	private VehicleMapper&MockObject $mapper;
	private VehicleAccess&MockObject $access;
	private IUserManager&MockObject $users;

	protected function setUp(): void {
		$this->mapper = $this->createMock(VehicleMapper::class);
		$this->users = $this->createMock(IUserManager::class);
		$this->access = $this->createMock(VehicleAccess::class);
		$this->access->method('operations')->willReturnCallback(
			static fn (string $userId): array => match ($userId) {
				self::OWNER => ['view', 'log', 'edit', 'delete', 'own'],
				self::DRIVER => ['view', 'log'],
				default => [],
			},
		);
		// The driver may change only what they wrote themselves.
		$this->access->method('mayChange')->willReturnCallback(
			static fn (string $userId, string $operation, Vehicle $vehicle, ?string $createdBy): bool => $userId === self::OWNER || $userId === $createdBy,
		);
	}

	private function gate(): VehicleGate {
		return new VehicleGate($this->mapper, $this->access, $this->users);
	}

	private function stored(): Vehicle {
		return Vehicle::fromRow([
			'id' => 7,
			'uuid' => self::UUID,
			'user_id' => self::OWNER,
			'plate' => 'B-XY 123',
			'vehicle_type' => 'car',
			'odo_unit' => 'km',
			'created_at' => 1749000000,
			'updated_at' => 1750000000,
			'created_by' => self::OWNER,
		]);
	}

	/** The vehicle leaves the gate carrying what the caller may do on it: the screen hides by it. */
	public function testAReachedVehicleSaysWhatTheCallerMay(): void {
		$this->mapper->method('findByUuid')->with(self::UUID)->willReturn($this->stored());

		$this->assertSame(['view', 'log'], $this->gate()->reach(self::DRIVER, VehicleAccess::LOG, self::UUID)->getMay());
	}

	public function testAnOperationTheCallerLacksIsRefused(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());

		$this->expectException(AccessDeniedException::class);
		$this->gate()->reach(self::DRIVER, VehicleAccess::EDIT, self::UUID);
	}

	public function testAStrangerDoesNotReachAVehicle(): void {
		$this->mapper->method('findByUuid')->willReturn($this->stored());

		$this->expectException(AccessDeniedException::class);
		$this->gate()->reach(self::STRANGER, VehicleAccess::VIEW, self::UUID);
	}

	public function testAVehicleThatIsNotThereIsNotFound(): void {
		$this->mapper->method('findByUuid')->willThrowException(new DoesNotExistException(''));

		$this->expectException(DoesNotExistException::class);
		$this->gate()->reach(self::OWNER, VehicleAccess::VIEW, self::UUID);
	}

	/** A grantee sees whose car it is; the owner needs no name for their own. */
	public function testAGranteeSeesTheOwnersName(): void {
		$this->mapper->method('findByUuid')->willReturnCallback(fn (): Vehicle => $this->stored());
		$this->users->method('getDisplayName')->with(self::OWNER)->willReturn('Alice Adler');

		$this->assertSame('Alice Adler', $this->gate()->reach(self::DRIVER, VehicleAccess::VIEW, self::UUID)->getOwnedBy());
		$this->assertNull($this->gate()->reach(self::OWNER, VehicleAccess::VIEW, self::UUID)->getOwnedBy());
	}

	/** A restore finds a trashed row its own way; the same rule still refuses it. */
	public function testARowInHandIsRefusedByTheSameRule(): void {
		$this->assertSame(['view', 'log'], $this->gate()->permit(self::DRIVER, VehicleAccess::VIEW, $this->stored())->getMay());

		$this->expectException(AccessDeniedException::class);
		$this->gate()->permit(self::DRIVER, VehicleAccess::OWN, $this->stored());
	}

	public function testAnEntryOfSomeoneElseIsRefusedAtTheSecondGate(): void {
		$this->gate()->change(self::DRIVER, VehicleAccess::EDIT, $this->stored(), self::DRIVER);

		$this->expectException(AccessDeniedException::class);
		$this->gate()->change(self::DRIVER, VehicleAccess::EDIT, $this->stored(), self::OWNER);
	}

	/** The row offers an edit or a delete by the answer the second gate refuses by. */
	public function testAnEntrySaysWhatTheSecondGateLetsThrough(): void {
		$this->assertSame(['edit', 'delete'], $this->gate()->changes(self::DRIVER, $this->stored(), self::DRIVER));
		$this->assertSame([], $this->gate()->changes(self::DRIVER, $this->stored(), self::OWNER));
	}
}
