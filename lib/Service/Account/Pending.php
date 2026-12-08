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
		$since ??= $this->time->getTime();
		$prefix = $this->prefix($kind, $id);
		$found = $this->config->getAllValues(Application::APP_ID, $prefix);
		// 48 characters before it, and the key column holds 64.
		$key = $prefix . '_' . $this->random->generate(12, ISecureRandom::CHAR_LOWER . ISecureRandom::CHAR_DIGITS);
		// Lazy: no request but PendingJob's reads it, and getAllValues() loads lazy keys too.
		$this->config->setValueString(Application::APP_ID, $key, json_encode(['id' => $id, 'since' => $since], JSON_THROW_ON_ERROR), lazy: true);
		// After the own mark is stored: a crash in between leaves both, never neither.
		foreach ($found as $other => $value) {
			$mark = self::parsed($value);
			if ($mark !== null && $mark['since'] <= $since) {
				$this->config->deleteKey(Application::APP_ID, (string)$other);
			}
		}

		return $key;
	}

	/** @param self::ERASURE|self::GROUP $kind */
	public function marks(string $kind, string $id): bool {
		return $this->config->getAllValues(Application::APP_ID, $this->prefix($kind, $id)) !== [];
	}

	/** Clears marks begin() or of() answered. One another pass took over meanwhile is gone already. */
	public function end(string ...$marks): void {
		foreach ($marks as $key) {
			$this->config->deleteKey(Application::APP_ID, $key);
		}
	}

	/**
	 * @param self::ERASURE|self::GROUP $kind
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

	/** @return array{id: string, since: int}|null */
	private static function parsed(mixed $value): ?array {
		$mark = json_decode((string)$value, true);

		return is_array($mark) && is_string($mark['id'] ?? null) && is_int($mark['since'] ?? null)
			? ['id' => $mark['id'], 'since' => $mark['since']]
			: null;
	}

	/**
	 * By a hash: the key column holds 64 characters, and a uid may take as many. A mark from
	 * before the marks per pass is the prefix alone, so it is found with them.
	 */
	private function prefix(string $kind, string $id): string {
		return 'pending_' . $kind . '_' . md5($id);
	}
}
