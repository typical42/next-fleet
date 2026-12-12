<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Service\Account;

use OCA\NextFleet\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\Security\ISecureRandom;

/**
 * Work an event starts and nothing would start again: an account's erasure, a deleted group's
 * revokes. Each pass is marked before it begins and unmarked once done, so a run a crash or a
 * database error cut short is still marked, and PendingJob finishes it.
 *
 * A mark per pass, not per id: two passes of one id run at once, the deletion's and the job's,
 * and the first to end would otherwise clear the mark the other relies on. A mark's time is what
 * the pass's work reaches to (GrantService::forgetGroup()'s `$since`). A pass takes over the marks
 * it finds that reach no later than its own: its work includes theirs, and its own mark stands for
 * them until it ends. So a pass that fails again and again leaves one mark, not one per try.
 */
class Pending {
	public const ERASURE = 'erasure';
	public const GROUP = 'group';
	/** An erasure's part in the Activity tables, which a job works after the pass (ActivityErasure). */
	public const ACTIVITY = 'activity';

	public function __construct(
		private IAppConfig $config,
		private ITimeFactory $time,
		private ISecureRandom $random,
	) {
	}

	/**
	 * Marks a pass, and drops the marks it takes over.
	 *
	 * @param self::ERASURE|self::GROUP $kind
	 * @param int|null $since what the work reaches to, now where null
	 * @return string the pass's mark, for end()
	 */
	public function begin(string $kind, string $id, ?int $since = null): string {
		return $this->mark($kind, $id, $since, null, false)[0];
	}

	/**
	 * Marks an erasure's pass, with the pseudonym it renames under. A retry that takes over a mark
	 * takes over its pseudonym too: it finishes that pass's work, whose renamed rows already carry
	 * it. A new deletion of the uid takes over the marks but not their pseudonym: an account made
	 * again under the uid may be another person. The pseudonym stays next to the uid only while
	 * the mark does, while the uid is still on a row.
	 *
	 * @param string $drawn the pseudonym, unless a retry takes over a mark that has one
	 * @param bool $retry whether the pass finishes the work of a pass before it
	 * @return array{string, string} the pass's mark, for end(), and its pseudonym
	 */
	public function beginErasure(#[\SensitiveParameter] string $uid, #[\SensitiveParameter] string $drawn, ?int $since, bool $retry): array {
		[$key, $pseudonym] = $this->mark(self::ERASURE, $uid, $since, $drawn, $retry);

		return [$key, $pseudonym ?? $drawn];
	}

	/**
	 * Marks what a pass leaves in the Activity tables: the rows up to `$bound`, under its
	 * pseudonym. It takes over no mark: each covers the rows up to its own bound under its own
	 * pseudonym, and activity() hands them out in the order their bounds were taken.
	 *
	 * @param array<string, int> $bound each table's highest row id when the pass ran
	 * @return string the mark, for advance(), failed() and end()
	 */
	public function beginActivity(#[\SensitiveParameter] string $uid, #[\SensitiveParameter] string $pseudonym, array $bound): string {
		$key = $this->key($this->prefix(self::ACTIVITY, $uid));
		$this->store($key, ['id' => $uid, 'since' => $this->time->getTime(), 'pseudonym' => $pseudonym, 'bound' => $bound, 'cursor' => [], 'failures' => 0]);

		return $key;
	}

	/**
	 * The Activity marks of the uid, or of every uid, each uid's in the order their bounds were
	 * taken.
	 *
	 * @return list<array{key: string, id: string, pseudonym: string, bound: array<string, int>, cursor: array<string, int>, failures: int}>
	 */
	public function activity(#[\SensitiveParameter] ?string $uid = null): array {
		$marks = [];
		foreach ($this->config->getAllValues(Application::APP_ID, $uid === null ? 'pending_' . self::ACTIVITY . '_' : $this->prefix(self::ACTIVITY, $uid)) as $key => $value) {
			$mark = json_decode((string)$value, true);
			if (is_array($mark) && is_string($mark['id'] ?? null) && is_string($mark['pseudonym'] ?? null) && is_array($mark['bound'] ?? null)) {
				$marks[] = [
					'key' => (string)$key,
					'id' => $mark['id'],
					'pseudonym' => $mark['pseudonym'],
					'bound' => array_map('intval', $mark['bound']),
					'cursor' => array_map('intval', is_array($mark['cursor'] ?? null) ? $mark['cursor'] : []),
					'failures' => (int)($mark['failures'] ?? 0),
				];
			}
		}
		// Each pass stores its bounds in the same table order (Erasure::bounds()), and they only grow.
		usort($marks, static fn (array $a, array $b): int => [$a['id'], array_values($a['bound'])] <=> [$b['id'], array_values($b['bound'])]);

		return $marks;
	}

	/** Moves an Activity mark's cursor in a table: the rows up to it are done. */
	public function advance(string $key, string $table, int $cursor): void {
		$this->change($key, static function (array $mark) use ($table, $cursor): array {
			$mark['cursor'] = [$table => $cursor] + (array)($mark['cursor'] ?? []);

			return $mark;
		});
	}

	/** @return int how often the Activity mark's work has failed, this time included */
	public function failed(string $key): int {
		$failures = 0;
		$this->change($key, static function (array $mark) use (&$failures): array {
			$mark['failures'] = $failures = (int)($mark['failures'] ?? 0) + 1;

			return $mark;
		});

		return $failures;
	}

	/**
	 * Rewrites a mark that is still there: one this process saw ended stays gone. A run in another
	 * process can still write back a mark this one ended; the next run then finds its rows done.
	 *
	 * @param callable(array<string, mixed>): array<string, mixed> $change
	 */
	private function change(string $key, callable $change): void {
		$mark = json_decode($this->config->getValueString(Application::APP_ID, $key, '', lazy: true), true);
		if (is_array($mark)) {
			$this->store($key, $change($mark));
		}
	}

	/**
	 * Lazy: no request but PendingJob's reads it, and getAllValues() loads lazy keys too. Not
	 * sensitive, though it links a uid to its pseudonym: Nextcloud 31's getAllValues() would
	 * answer such a value encrypted.
	 *
	 * @param array<string, mixed> $mark
	 */
	private function store(string $key, #[\SensitiveParameter] array $mark): void {
		$this->config->setValueString(Application::APP_ID, $key, json_encode($mark, JSON_THROW_ON_ERROR), lazy: true);
	}

	/**
	 * @param self::ERASURE|self::GROUP $kind
	 * @return array{string, ?string}
	 */
	private function mark(string $kind, #[\SensitiveParameter] string $id, ?int $since, #[\SensitiveParameter] ?string $pseudonym, bool $retry): array {
		$since ??= $this->time->getTime();
		$prefix = $this->prefix($kind, $id);
		$taken = [];
		foreach ($this->config->getAllValues(Application::APP_ID, $prefix) as $other => $value) {
			$mark = self::parsed($value);
			if ($mark !== null && $mark['since'] <= $since) {
				$taken[(string)$other] = $mark;
			}
		}
		if ($retry) {
			// The earliest pass's, whose rows were renamed first.
			uasort($taken, static fn (array $a, array $b): int => $a['since'] <=> $b['since']);
			foreach ($taken as $mark) {
				if ($mark['pseudonym'] !== null) {
					$pseudonym = $mark['pseudonym'];
					break;
				}
			}
		}
		$key = $this->key($prefix);
		$this->store($key, ['id' => $id, 'since' => $since] + ($pseudonym === null ? [] : ['pseudonym' => $pseudonym]));
		// After the own mark is stored: a crash in between leaves both, never neither.
		foreach (array_keys($taken) as $other) {
			$this->config->deleteKey(Application::APP_ID, $other);
		}

		return [$key, $pseudonym];
	}

	/** @param self::ERASURE|self::GROUP|self::ACTIVITY $kind */
	public function marks(string $kind, #[\SensitiveParameter] string $id): bool {
		return $this->config->getAllValues(Application::APP_ID, $this->prefix($kind, $id)) !== [];
	}

	/** Clears marks begin(), beginErasure() or of() answered. One another pass took over meanwhile is gone already. */
	public function end(string ...$marks): void {
		foreach ($marks as $key) {
			$this->config->deleteKey(Application::APP_ID, $key);
		}
	}

	/**
	 * @param self::ERASURE|self::GROUP|self::ACTIVITY $kind
	 * @return list<array{id: string, since: int, marks: list<string>}> the uids or gids marked, each
	 *                                                                  once, at its earliest mark
	 */
	public function of(string $kind): array {
		$marked = [];
		foreach ($this->config->getAllValues(Application::APP_ID, 'pending_' . $kind . '_') as $key => $value) {
			$mark = self::parsed($value);
			if ($mark === null) {
				continue;
			}
			$id = $mark['id'];
			$marked[$id] ??= ['id' => $id, 'since' => $mark['since'], 'marks' => []];
			$marked[$id]['since'] = min($marked[$id]['since'], $mark['since']);
			$marked[$id]['marks'][] = (string)$key;
		}

		return array_values($marked);
	}

	/** @return array{id: string, since: int, pseudonym: ?string}|null a group's mark, and an older erasure's, hold no pseudonym */
	private static function parsed(mixed $value): ?array {
		$mark = json_decode((string)$value, true);

		return is_array($mark) && is_string($mark['id'] ?? null) && is_int($mark['since'] ?? null)
			? ['id' => $mark['id'], 'since' => $mark['since'], 'pseudonym' => is_string($mark['pseudonym'] ?? null) ? $mark['pseudonym'] : null]
			: null;
	}

	/** A mark of its own for each pass: at most 49 characters before the suffix, and the key column holds 64. */
	private function key(string $prefix): string {
		return $prefix . '_' . $this->random->generate(12, ISecureRandom::CHAR_LOWER . ISecureRandom::CHAR_DIGITS);
	}

	/**
	 * By a hash: the key column holds 64 characters, and a uid may take as many. A mark from
	 * before the marks per pass is the prefix alone, so it is found with them.
	 */
	private function prefix(string $kind, #[\SensitiveParameter] string $id): string {
		return 'pending_' . $kind . '_' . md5($id);
	}
}
