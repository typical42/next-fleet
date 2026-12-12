<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Listener;

use OCA\NextFleet\Listener\UserDeletedListener;
use OCA\NextFleet\Service\Account\ErasureService;
use OCA\NextFleet\Service\Account\Pending;
use OCP\IUser;
use OCP\User\Events\UserDeletedEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class UserDeletedListenerTest extends TestCase {
	/**
	 * The account is gone by now, and core's own clean-up and the other apps' listeners run after
	 * this one: an erasure that fails must not cut them off. It stays pending for PendingJob, and
	 * the line tells the admin so.
	 */
	public function testAnErasureThatFailsLeavesTheDeletionToFinishAndIsLogged(): void {
		$failure = new \RuntimeException('the activity table changed');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('critical');
		$logger->expects($this->once())->method('error')->with(
			$this->logicalAnd($this->stringContains('pending'), $this->stringContains('occ nextfleet:pending --finish')),
			['app' => 'nextfleet', 'account' => 'dora', 'exception' => $failure],
		);

		$this->listener($failure, marked: true, logger: $logger)->handle($this->deletionOf('dora'));
	}

	public function testAnErasureThatWorksLogsNothing(): void {
		$erasure = $this->createMock(ErasureService::class);
		$erasure->expects($this->once())->method('erase')->with('dora');
		$pending = $this->createMock(Pending::class);
		$pending->expects($this->never())->method('marks');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method($this->anything());

		(new UserDeletedListener($erasure, $pending, $logger))->handle($this->deletionOf('dora'));
	}

	/** A failure before the mark is stored leaves nothing for the hourly job, so no retry comes. */
	public function testAnErasureThatFailsBeforeItIsMarkedSaysNothingRetriesIt(): void {
		$failure = new \RuntimeException('the database went away');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->never())->method('error');
		$logger->expects($this->once())->method('critical')->with(
			$this->logicalAnd($this->stringContains('not marked pending'), $this->logicalNot($this->stringContains('--finish'))),
			['app' => 'nextfleet', 'account' => 'dora', 'exception' => $failure],
		);

		$this->listener($failure, marked: false, logger: $logger)->handle($this->deletionOf('dora'));
	}

	/** The database that failed the erasure can fail the look at the marks too; still nothing escapes. */
	public function testAnErasureWhoseMarkCannotBeReadIsLoggedAsUnknown(): void {
		$failure = new \RuntimeException('the database went away');
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('critical')->with(
			$this->logicalAnd($this->stringContains('unknown'), $this->stringContains('occ nextfleet:pending')),
			['app' => 'nextfleet', 'account' => 'dora', 'exception' => $failure],
		);

		$this->listener($failure, marked: null, logger: $logger)->handle($this->deletionOf('dora'));
	}

	/** @param bool|null $marked whether a mark is stored; null: reading the marks fails */
	private function listener(\Throwable $failure, ?bool $marked, LoggerInterface $logger): UserDeletedListener {
		$erasure = $this->createMock(ErasureService::class);
		$erasure->method('erase')->willThrowException($failure);
		$pending = $this->createMock(Pending::class);
		$answer = $pending->method('marks')->with(Pending::ERASURE, 'dora');
		$marked === null ? $answer->willThrowException(new \RuntimeException('still away')) : $answer->willReturn($marked);

		return new UserDeletedListener($erasure, $pending, $logger);
	}

	private function deletionOf(string $uid): UserDeletedEvent {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);

		return new UserDeletedEvent($user);
	}
}
