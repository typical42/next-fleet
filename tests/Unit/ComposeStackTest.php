<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * `docker compose config` validates the file against the compose schema without the daemon,
 * so the dev stack is checked on a machine that cannot run it.
 */
class ComposeStackTest extends TestCase {
	private const FILE = __DIR__ . '/../../.docker/compose.yml';

	/** @var array<string, mixed> */
	private static array $config;

	public static function setUpBeforeClass(): void {
		if (self::capture('command -v docker')['status'] !== 0) {
			self::markTestSkipped('the docker CLI is not installed');
		}

		$compose = self::capture(
			'docker compose -f ' . escapeshellarg(self::FILE) . ' config --format json',
		);

		// Only an absent CLI is a skip. A CLI that read the file and rejected it is the
		// failure this test exists to report.
		self::assertSame(0, $compose['status'], "docker refused the compose file:\n" . $compose['stderr']);

		self::$config = (array)json_decode($compose['stdout'], true, 512, JSON_THROW_ON_ERROR);
	}

	/**
	 * Separate pipes rather than `2>&1`: docker writes its deprecation notices to stderr,
	 * and merging them into stdout would leave json_decode parsing a warning.
	 *
	 * @return array{status: int, stdout: string, stderr: string}
	 */
	private static function capture(string $command): array {
		$pipes = [];
		$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		self::assertIsResource($process, "could not run: $command");

		$stdout = (string)stream_get_contents($pipes[1]);
		$stderr = (string)stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);

		return ['status' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
	}

	/** @return array<string, mixed> */
	private function service(string $name): array {
		$services = (array)(self::$config['services'] ?? []);
		$this->assertArrayHasKey($name, $services, "the stack declares no '$name' service");

		return (array)$services[$name];
	}

	/** As docs/development.md lists them: two Nextcloud majors, a cron runner each, db, mail. */
	public function testTheStackDeclaresTheServicesTheDocsDescribe(): void {
		$this->assertSame(
			['app', 'app31', 'cron', 'cron31', 'db', 'mail'],
			$this->sortedServiceNames(),
		);
	}

	/**
	 * The E2E reaches each major by its port, so a typo here silently swaps the majors.
	 */
	public function testBothNextcloudMajorsArePublishedOnTheirOwnPort(): void {
		$this->assertSame('nextcloud:35-apache', $this->service('app')['image']);
		$this->assertSame([8080], $this->publishedPorts('app'));

		$this->assertSame('nextcloud:31-apache', $this->service('app31')['image']);
		$this->assertSame([8081], $this->publishedPorts('app31'));
	}

	/**
	 * Edit in WSL, reload the browser. cron needs it too, or the job it runs every five
	 * minutes executes a different copy of the app than the one being edited.
	 *
	 * @dataProvider nextcloudServices
	 */
	public function testEveryNextcloudServiceBindMountsTheRepoAsTheApp(string $name): void {
		$repo = (string)realpath(__DIR__ . '/../..');

		$mounted = array_filter(
			(array)($this->service($name)['volumes'] ?? []),
			static fn (array $v): bool => ($v['target'] ?? null) === '/var/www/html/custom_apps/nextfleet',
		);

		$this->assertCount(1, $mounted, "$name does not mount the app exactly once");
		$this->assertSame($repo, rtrim((string)reset($mounted)['source'], '/'));
	}

	/**
	 * Without it Nextcloud refuses the request outright, which reads as a broken app
	 * rather than as a missing setting. cron is exempt: its entrypoint bypasses the
	 * image's, so nothing there reads the environment at all.
	 *
	 * @dataProvider webServices
	 */
	public function testEveryNextcloudServiceTrustsLocalhost(string $name): void {
		$this->assertSame(
			'localhost',
			(string)((array)$this->service($name)['environment'])['NEXTCLOUD_TRUSTED_DOMAINS'],
		);
	}

	/**
	 * Docker creates the bind mount's parent as root and the image only takes ownership of
	 * it while it is still empty, so without this NC 31 refuses to install.
	 *
	 * @dataProvider webServices
	 */
	public function testEveryNextcloudServiceTakesOwnershipOfTheAppDirectory(string $name): void {
		$entrypoint = implode(' ', (array)($this->service($name)['entrypoint'] ?? []));

		$this->assertStringContainsString('chown www-data:www-data /var/www/html/custom_apps', $entrypoint);
		$this->assertStringContainsString('/entrypoint.sh', $entrypoint, 'the image never gets to install');
	}

	/**
	 * The image's opcache looks at a file again only once a minute, so a web request answers from
	 * the code before an edit, and a suite that reads over HTTP tests what is no longer there.
	 *
	 * @dataProvider webServices
	 */
	public function testEveryNextcloudServiceServesAnEditAtOnce(string $name): void {
		$mounted = array_values(array_filter(
			(array)($this->service($name)['volumes'] ?? []),
			static fn (array $v): bool => str_starts_with((string)($v['target'] ?? ''), '/usr/local/etc/php/conf.d/'),
		));

		$this->assertCount(1, $mounted, "$name mounts no PHP settings of its own");
		$ini = parse_ini_file((string)$mounted[0]['source']);
		$this->assertIsArray($ini, 'the mounted file is no ini file');
		$this->assertSame('0', $ini['opcache.revalidate_freq'] ?? null);
		// After the image's own opcache-recommended.ini, which sets 60: PHP reads them in name order.
		$this->assertGreaterThan(0, strcmp(basename((string)$mounted[0]['target']), 'opcache-recommended.ini'));
	}

	/**
	 * Left to the image, each server may grow to 150 processes with a PHP in each.
	 *
	 * @dataProvider webServices
	 */
	public function testEveryNextcloudServiceBoundsItsApache(string $name): void {
		$mounted = array_values(array_filter(
			(array)($this->service($name)['volumes'] ?? []),
			static fn (array $v): bool => str_starts_with((string)($v['target'] ?? ''), '/etc/apache2/conf-enabled/'),
		));

		$this->assertCount(1, $mounted, "$name mounts no Apache settings of its own");
		$this->assertMatchesRegularExpression('/^MaxRequestWorkers \d{1,2}$/m', (string)file_get_contents((string)$mounted[0]['source']));
	}

	/**
	 * `docker compose up --wait` is what CI waits on, and without a healthcheck it waits for
	 * apache, which starts even when the install failed. status.php says whether it stands.
	 *
	 * @dataProvider webServices
	 */
	public function testEveryNextcloudServiceReportsWhenItIsActuallyInstalled(string $name): void {
		$health = (array)($this->service($name)['healthcheck'] ?? []);
		$test = implode(' ', (array)($health['test'] ?? []));

		$this->assertStringContainsString('status.php', $test);
		$this->assertStringContainsString('installed', $test, 'a running apache is not an install');
	}

	/**
	 * Without its own runner a major's background jobs fall behind: reminders wait for a
	 * page load, and expired file locks pile up until a reused E2E path answers 423.
	 *
	 * @dataProvider cronRunners
	 */
	public function testEveryMajorHasACronRunnerOnItsOwnInstall(string $web, string $cron): void {
		$this->assertSame($this->service($web)['image'], $this->service($cron)['image']);
		$this->assertSame(['/cron.sh'], (array)($this->service($cron)['entrypoint'] ?? []));
		$this->assertSame($this->namedVolumes($web), $this->namedVolumes($cron));
	}

	/** @return iterable<string, list<string>> */
	public static function cronRunners(): iterable {
		yield 'app' => ['app', 'cron'];
		yield 'app31' => ['app31', 'cron31'];
	}

	/**
	 * A shared schema or a shared html volume means whichever major starts second runs
	 * `occ upgrade` against the other's install, and the E2E then tests one version twice.
	 */
	public function testTheTwoMajorsShareNothingButTheDatabaseServer(): void {
		$app = (array)$this->service('app')['environment'];
		$app31 = (array)$this->service('app31')['environment'];

		$this->assertSame($app['MYSQL_HOST'], $app31['MYSQL_HOST']);
		$this->assertNotSame($app['MYSQL_DATABASE'], $app31['MYSQL_DATABASE']);

		$this->assertSame([], array_intersect($this->namedVolumes('app'), $this->namedVolumes('app31')));
	}

	/** @return list<string> */
	private function namedVolumes(string $name): array {
		$volumes = array_filter(
			(array)($this->service($name)['volumes'] ?? []),
			static fn (array $v): bool => ($v['type'] ?? null) === 'volume',
		);

		return array_values(array_map(static fn (array $v): string => (string)$v['source'], $volumes));
	}

	/** @return iterable<string, list<string>> */
	public static function nextcloudServices(): iterable {
		yield from self::webServices();
		foreach (self::cronRunners() as [, $cron]) {
			yield $cron => [$cron];
		}
	}

	/** @return iterable<string, list<string>> */
	public static function webServices(): iterable {
		yield 'app' => ['app'];
		yield 'app31' => ['app31'];
	}

	/** @return list<int> */
	private function publishedPorts(string $name): array {
		$ports = array_map(
			static fn (array $p): int => (int)$p['published'],
			(array)($this->service($name)['ports'] ?? []),
		);
		sort($ports);

		return $ports;
	}

	/** @return list<string> */
	private function sortedServiceNames(): array {
		$names = array_keys((array)(self::$config['services'] ?? []));
		sort($names);

		return array_map('strval', $names);
	}
}
