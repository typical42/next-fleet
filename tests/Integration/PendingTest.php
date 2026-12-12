<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Service\Account\Pending;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/**
 * The marks of passes that run at once, against the real app config: which a pass takes over, and
 * which stay for the one that set them.
 *
 * It writes to the instance it runs against (docs/development.md#testing).
 */
class PendingTest extends TestCase {
	private const ID = 'nextfleet-test-pending-pass';

	private Pending $pending;

	protected function setUp(): void {
		$this->pending = \OCP\Server::get(Pending::class);
		$this->forget();
	}

	protected function tearDown(): void {
		$this->forget();
	}

	/** A pass reaching now takes over every mark of the id; its end leaves none. */
	private function forget(): void {
		foreach ([Pending::ERASURE, Pending::GROUP] as $kind) {
			$this->pending->end($this->pending->begin($kind, self::ID));
		}
	}

	/** The deletion's pass ends first: the job's pass, begun after it, is still marked until it ends. */
	public function testAPassThatEndsFirstLeavesTheMarkOfOneBegunAfterIt(): void {
		$first = $this->pending->begin(Pending::ERASURE, self::ID);
		$second = $this->pending->begin(Pending::ERASURE, self::ID);

		$this->pending->end($first);
		$this->assertTrue($this->pending->marks(Pending::ERASURE, self::ID), 'the pass still running is not marked');

		$this->pending->end($second);
		$this->assertFalse($this->pending->marks(Pending::ERASURE, self::ID));
	}

	/**
	 * A finish reaches only as far as the first deletion of a group: a later deletion's grants are
	 * not its work, so that deletion's mark stays when the finish ends.
	 */
	public function testAPassThatReachesLessFarLeavesALaterMark(): void {
		$this->pending->begin(Pending::GROUP, self::ID, 2 * 86400);
		$finish = $this->pending->begin(Pending::GROUP, self::ID, 86400);

		$this->pending->end($finish);

		$this->assertSame([['id' => self::ID, 'since' => 2 * 86400]], $this->ours(Pending::GROUP));
	}

	/** A pass that fails again and again leaves one mark, and the time of the first. */
	public function testPassesThatFailLeaveOneMark(): void {
		foreach ([86400, 86400, 86400] as $since) {
			$this->pending->begin(Pending::ERASURE, self::ID, $since);
		}
		$this->pending->begin(Pending::ERASURE, self::ID);

		$this->assertCount(1, $this->marked(Pending::ERASURE)['marks']);
	}

	/** A mark from before the marks per pass is the id's hash alone: still found, and taken over. */
	public function testAMarkFromBeforeIsFoundAndTakenOver(): void {
		\OCP\Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'pending_erasure_' . md5(self::ID), json_encode(['id' => self::ID, 'since' => 86400], JSON_THROW_ON_ERROR), lazy: true);
		$this->assertSame([['id' => self::ID, 'since' => 86400]], $this->ours(Pending::ERASURE));

		$this->pending->end($this->pending->begin(Pending::ERASURE, self::ID));

		$this->assertFalse($this->pending->marks(Pending::ERASURE, self::ID));
	}

	/**
	 * A retry that takes over an erasure's mark renames under its pseudonym. A mark that holds
	 * none, as an older one, leaves the retry its own; so does an ended pass.
	 */
	public function testARetryTakesOverThePseudonymOfTheMarkItTakesOver(): void {
		\OCP\Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'pending_erasure_' . md5(self::ID), json_encode(['id' => self::ID, 'since' => 86400], JSON_THROW_ON_ERROR), lazy: true);

		[, $first] = $this->pending->beginErasure(self::ID, 'erased:first', 2 * 86400, true);
		[$mark, $retried] = $this->pending->beginErasure(self::ID, 'erased:retry', null, true);
		$this->pending->end($mark);
		[, $later] = $this->pending->beginErasure(self::ID, 'erased:later', null, true);

		$this->assertSame(['erased:first', 'erased:first', 'erased:later'], [$first, $retried, $later]);
	}

	/** A new deletion of the uid takes over the marks, but may be another person: its own pseudonym. */
	public function testANewDeletionTakesOverTheMarksButNotThePseudonym(): void {
		$this->pending->beginErasure(self::ID, 'erased:first', null, false);

		[, $second] = $this->pending->beginErasure(self::ID, 'erased:second', null, false);

		$this->assertSame('erased:second', $second);
		$this->assertCount(1, $this->marked(Pending::ERASURE)['marks']);
	}

	/**
	 * @param Pending::ERASURE|Pending::GROUP $kind
	 * @return list<array{id: string, since: int}>
	 */
	private function ours(string $kind): array {
		$ours = array_values(array_filter($this->pending->of($kind), static fn (array $mark): bool => $mark['id'] === self::ID));

		return array_map(static fn (array $mark): array => ['id' => $mark['id'], 'since' => $mark['since']], $ours);
	}

	/**
	 * @param Pending::ERASURE|Pending::GROUP $kind
	 * @return array{id: string, since: int, marks: list<string>}
	 */
	private function marked(string $kind): array {
		foreach ($this->pending->of($kind) as $mark) {
			if ($mark['id'] === self::ID) {
				return $mark;
			}
		}
		$this->fail('nothing is marked');
	}
}
