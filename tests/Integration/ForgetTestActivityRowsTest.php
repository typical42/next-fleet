<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\Activity\EntrySetting;
use OCA\NextFleet\Activity\Publisher;
use OCA\NextFleet\AppInfo\Application;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * After each class, the Activity Rows its test accounts got are gone (ForgetTestActivityRows), and
 * only those: the dev servers' own accounts keep theirs, as does every other app.
 */
class ForgetTestActivityRowsTest extends TestCase {
	use ActivityRows;

	private const TESTER = 'nextfleet-test-forget-reader';
	/** Not a test account: no case may make one under this uid. */
	private const KEPT = 'nextfleet-forget-kept';

	protected function setUp(): void {
		$this->assertTrue(\OCP\Server::get(IDBConnection::class)->tableExists('activity'), 'the activity app was never installed on this server');
	}

	protected function tearDown(): void {
		self::forgetActivityRows([self::TESTER, self::KEPT]);
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete('activity')->where($qb->expr()->eq('app', $qb->createNamedParameter('files')))
			->andWhere($qb->expr()->eq('affecteduser', $qb->createNamedParameter(self::TESTER)));
		$qb->executeStatement();
	}

	public function testOnlyNextFleetRowsOfTestAccountsGo(): void {
		$this->insertRow(Application::APP_ID, self::TESTER);
		$this->insertRow('files', self::TESTER);
		$this->insertRow(Application::APP_ID, self::KEPT);
		$this->insertMail(self::TESTER);
		$this->insertMail(self::KEPT);

		ForgetTestActivityRows::forget();

		$this->assertSame([self::KEPT], array_column(self::activityRows([self::TESTER, self::KEPT]), 'reader'));
		$this->assertSame(1, $this->rowsOf('activity', 'app', 'affecteduser', 'files', self::TESTER));
		$this->assertSame(0, $this->rowsOf('activity_mq', 'amq_appid', 'amq_affecteduser', Application::APP_ID, self::TESTER));
		$this->assertSame(1, $this->rowsOf('activity_mq', 'amq_appid', 'amq_affecteduser', Application::APP_ID, self::KEPT));
	}

	private function rowsOf(string $table, string $appColumn, string $readerColumn, string $app, string $reader): int {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from($table)
			->where($qb->expr()->eq($appColumn, $qb->createNamedParameter($app)))
			->andWhere($qb->expr()->eq($readerColumn, $qb->createNamedParameter($reader)));

		return (int)$qb->executeQuery()->fetchOne();
	}

	private function insertRow(string $app, string $reader): void {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->insert('activity')->values([
			'timestamp' => $qb->createNamedParameter(1_750_000_000, $qb::PARAM_INT),
			'priority' => $qb->createNamedParameter(30, $qb::PARAM_INT),
			'type' => $qb->createNamedParameter(EntrySetting::TYPE),
			'user' => $qb->createNamedParameter('nextfleet-test-forget-author'),
			'affecteduser' => $qb->createNamedParameter($reader),
			'app' => $qb->createNamedParameter($app),
			'subject' => $qb->createNamedParameter(Publisher::ENTRY),
			'subjectparams' => $qb->createNamedParameter('[]'),
			'message' => $qb->createNamedParameter(''),
			'messageparams' => $qb->createNamedParameter('[]'),
			'file' => $qb->createNamedParameter(''),
			'link' => $qb->createNamedParameter(''),
			'object_type' => $qb->createNamedParameter(Publisher::OBJECT),
			'object_id' => $qb->createNamedParameter(1, $qb::PARAM_INT),
		]);
		$qb->executeStatement();
	}

	private function insertMail(string $reader): void {
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->insert('activity_mq')->values([
			'amq_timestamp' => $qb->createNamedParameter(1_750_000_000, $qb::PARAM_INT),
			'amq_latest_send' => $qb->createNamedParameter(1_750_000_000, $qb::PARAM_INT),
			'amq_type' => $qb->createNamedParameter(EntrySetting::TYPE),
			'amq_affecteduser' => $qb->createNamedParameter($reader),
			'amq_appid' => $qb->createNamedParameter(Application::APP_ID),
			'amq_subject' => $qb->createNamedParameter(Publisher::ENTRY),
			'amq_subjectparams' => $qb->createNamedParameter('[]'),
			'object_type' => $qb->createNamedParameter(Publisher::OBJECT),
			'object_id' => $qb->createNamedParameter(1, $qb::PARAM_INT),
		]);
		$qb->executeStatement();
	}
}
