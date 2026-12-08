<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\Db\Access;
use OCA\NextFleet\Service\Reminders\Names;
use OCP\IGroupManager;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

/**
 * An account or group another process deleted or made, as this process sees it: the managers'
 * caches still answer as before. A name of its own per run, since the caches outlive the test.
 */
class NamesTest extends TestCase {
	use Accounts;

	public function testAnAccountAnotherProcessDeletedIsGoneNow(): void {
		$uid = self::fresh();
		$users = \OCP\Server::get(IUserManager::class);
		$users->createUser($uid, bin2hex(random_bytes(16)));

		self::inAnotherProcess([], 'user:delete', $uid);

		$this->assertTrue($users->userExists($uid), 'this process no longer caches the account, so this proves nothing');
		$this->assertFalse(\OCP\Server::get(Names::class)->existsNow(Access::USER, $uid));
	}

	/** The other way round: an erasure must not take the uid for nobody's once it is somebody's. */
	public function testAnAccountAnotherProcessMadeExistsNow(): void {
		$uid = self::fresh();
		$users = \OCP\Server::get(IUserManager::class);
		$this->assertFalse($users->userExists($uid));

		self::inAnotherProcess(['OC_PASS' => bin2hex(random_bytes(16))], 'user:add', '--password-from-env', $uid);

		try {
			$this->assertFalse($users->userExists($uid), 'this process no longer caches the miss, so this proves nothing');
			$this->assertTrue(\OCP\Server::get(Names::class)->existsNow(Access::USER, $uid));
		} finally {
			self::inAnotherProcess([], 'user:delete', $uid);
		}
	}

	public function testAGroupAnotherProcessDeletedIsGoneNow(): void {
		$gid = self::fresh();
		$groups = \OCP\Server::get(IGroupManager::class);
		$groups->createGroup($gid);

		self::inAnotherProcess([], 'group:delete', $gid);

		$this->assertTrue($groups->groupExists($gid), 'this process no longer caches the group, so this proves nothing');
		$this->assertFalse(\OCP\Server::get(Names::class)->existsNow(Access::GROUP, $gid));
	}

	/** A uid in another case is the same account, as core's backend finds it. */
	public function testAnAccountExistsNowInAnyCase(): void {
		$uid = self::fresh();
		\OCP\Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(16)));

		try {
			$this->assertTrue(\OCP\Server::get(Names::class)->existsNow(Access::USER, strtoupper($uid)));
		} finally {
			self::deleteAccounts([$uid]);
		}
	}

	private static function fresh(): string {
		return 'nextfleet-test-names-' . bin2hex(random_bytes(4));
	}
}
