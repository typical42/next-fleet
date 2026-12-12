<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCP\IDBConnection;

/**
 * How many statements a read runs, and which. OCP counts none, so this asks the connection behind it, which
 * every supported major keeps. A server without the counter fails the test: a skip reads as green,
 * and the bound would go unmeasured on exactly the major that changed.
 */
trait CountsQueries {
	private static function queriesOf(callable $read): int {
		$db = \OCP\Server::get(IDBConnection::class);
		$inner = method_exists($db, 'getInner') ? $db->getInner() : $db;
		if (!method_exists($inner, 'getStats')) {
			self::fail('this server counts no queries: find its counter, or measure another way');
		}
		$before = (int)$inner->getStats()['executed'];
		$read();

		return (int)$inner->getStats()['executed'] - $before;
	}

	/**
	 * The statements a call runs, as Doctrine hands them to the database, with the table prefix
	 * filled in. Nextcloud 31 to 35 run Doctrine DBAL 3, which still calls a configured SQL logger.
	 * Its successor, a middleware, is set when the connection is made, which a test cannot reach.
	 *
	 * @psalm-suppress DeprecatedInterface, DeprecatedMethod
	 * @return list<string>
	 */
	private static function statementsOf(callable $run): array {
		$db = \OCP\Server::get(IDBConnection::class);
		$inner = method_exists($db, 'getInner') ? $db->getInner() : $db;
		if (!$inner instanceof \Doctrine\DBAL\Connection) {
			self::fail('this server has no Doctrine connection: find its statements another way');
		}
		$config = $inner->getConfiguration();
		$before = $config->getSQLLogger();
		$statements = [];
		$config->setSQLLogger(new class($statements) implements \Doctrine\DBAL\Logging\SQLLogger {
			/** @param list<string> $statements */
			public function __construct(
				private array &$statements,
			) {
			}

			public function startQuery($sql, ?array $params = null, ?array $types = null) {
				$this->statements[] = (string)$sql;
			}

			public function stopQuery() {
			}
		});
		try {
			$run();
		} finally {
			$config->setSQLLogger($before);
		}

		return $statements;
	}
}
