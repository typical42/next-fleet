<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Command;

use OCA\NextFleet\Command\RemindersCommand;
use OCA\NextFleet\Service\Reminders\BudgetWarnings;
use OCA\NextFleet\Service\Reminders\MailService;
use OCA\NextFleet\Service\Reminders\NotificationService;
use OCA\NextFleet\Service\Reminders\ReminderService;
use OCP\IUser;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A `--send` step that throws, which the container's services cannot be made to do. The happy
 * paths are Integration\RemindersCommandTest's.
 */
class RemindersCommandTest extends TestCase {
	/** As in ReminderJob, no digest follows a failed sweep: it would mail states never persisted. */
	public function testAFailedSweepSendsNoDigest(): void {
		$notifications = $this->createMock(NotificationService::class);
		$notifications->expects($this->once())->method('sweep')->willThrowException(new \RuntimeException('the database broke'));
		$mail = $this->createMock(MailService::class);
		$mail->expects($this->never())->method('digest');

		$command = $this->command($notifications, $mail);
		$this->assertSame(1, $command->execute(['--send' => true], ['capture_stderr_separately' => true]));

		$this->assertSame('', $command->getDisplay());
		$this->assertSame("notifications: the database broke\n", $command->getErrorOutput());
	}

	public function testAFailedDigestPrintsItsMessageAndExitsOne(): void {
		$notifications = $this->createMock(NotificationService::class);
		$notifications->expects($this->once())->method('sweep');
		$mail = $this->createMock(MailService::class);
		$mail->expects($this->once())->method('digest')->willThrowException(new \RuntimeException('the mail server went away'));

		$command = $this->command($notifications, $mail);
		$this->assertSame(1, $command->execute(['--send' => true], ['capture_stderr_separately' => true]));

		$this->assertSame("digest: the mail server went away\n", $command->getErrorOutput());
	}

	/** --output promises one JSON document, so --send alone prints one: whether the round went through. */
	public function testSendWithJsonPrintsOneDocument(): void {
		$command = $this->command($this->createMock(NotificationService::class), $this->createMock(MailService::class));
		$this->assertSame(0, $command->execute(['--send' => true, '--output' => 'json']));
		$this->assertSame(['sent' => true], json_decode($command->getDisplay(), true));

		$failing = $this->createMock(MailService::class);
		$failing->method('digest')->willThrowException(new \RuntimeException('down'));
		$command = $this->command($this->createMock(NotificationService::class), $failing);
		$this->assertSame(1, $command->execute(['--send' => true, '--output' => 'json'], ['capture_stderr_separately' => true]));
		$this->assertSame(['sent' => false], json_decode($command->getDisplay(), true));
	}

	/** The budgets are checked in the same round, before the digest, as ReminderJob checks them. */
	public function testSendChecksTheBudgetsBetweenTheSweepAndTheDigest(): void {
		$steps = [];
		$notifications = $this->createMock(NotificationService::class);
		$notifications->method('sweep')->willReturnCallback(static function () use (&$steps): void {
			$steps[] = 'reminders';
		});
		$budgets = $this->createMock(BudgetWarnings::class);
		$budgets->method('sweep')->willReturnCallback(static function () use (&$steps): void {
			$steps[] = 'budgets';
		});
		$mail = $this->createMock(MailService::class);
		$mail->method('digest')->willReturnCallback(static function () use (&$steps): void {
			$steps[] = 'digest';
		});

		$this->assertSame(0, $this->command($notifications, $mail, budgets: $budgets)->execute(['--send' => true]));
		$this->assertSame(['reminders', 'budgets', 'digest'], $steps);
	}

	/** Owned and user-granted vehicles carry the uid as stored, which a binary collation compares exactly. */
	public function testAUidTypedInAnotherCaseListsTheAccountsReminders(): void {
		$reminders = $this->createMock(ReminderService::class);
		$reminders->expects($this->once())->method('due')->with('alice')->willReturn([]);
		$alice = $this->createMock(IUser::class);
		$alice->method('getUID')->willReturn('alice');
		$users = $this->createMock(IUserManager::class);
		// As the backends do: a uid is found in any case.
		$users->method('userExists')->willReturnCallback(static fn (string $uid): bool => strtolower($uid) === 'alice');
		$users->method('get')->willReturnCallback(static fn (string $uid): ?IUser => strtolower($uid) === 'alice' ? $alice : null);

		$command = $this->command($this->createMock(NotificationService::class), $this->createMock(MailService::class), $reminders, $users);

		$this->assertSame(0, $command->execute(['uid' => 'Alice']));
	}

	public function testAUidNoAccountHasIsRefused(): void {
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn(null);

		$command = $this->command($this->createMock(NotificationService::class), $this->createMock(MailService::class), users: $users);

		$this->assertSame(2, $command->execute(['uid' => 'mallory'], ['capture_stderr_separately' => true]));
		$this->assertSame("No such user: mallory\n", $command->getErrorOutput());
	}

	private function command(NotificationService $notifications, MailService $mail, ?ReminderService $reminders = null, ?IUserManager $users = null, ?BudgetWarnings $budgets = null): CommandTester {
		return new CommandTester(new RemindersCommand(
			$reminders ?? $this->createMock(ReminderService::class),
			$notifications,
			$mail,
			$this->createMock(IFactory::class),
			$users ?? $this->createMock(IUserManager::class),
			$budgets ?? $this->createMock(BudgetWarnings::class),
		));
	}
}
