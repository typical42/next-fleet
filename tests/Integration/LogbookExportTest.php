<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\AppInfo\Application;
use OCA\NextFleet\Db\Audit;
use OCA\NextFleet\Db\AuditMapper;
use OCA\NextFleet\Db\PartnerMapper;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\TripMapper;
use OCA\NextFleet\Service\Account\GrantService;
use OCA\NextFleet\Service\Account\TransferService;
use OCA\NextFleet\Service\Entries\TripService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Figures\LogbookExport;
use OCA\NextFleet\Service\Pool\CostCentreService;
use OCA\NextFleet\Service\Pool\PartnerService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;

/**
 * The Fahrtenbuch export against the real database, trips and mode flips written through the
 * services. It checks what the unit tests take on trust: that the year's query selects voided
 * trips, and that the flips come back off the trail as the periods.
 *
 * It writes to the instance it runs against (docs/development.md#testing).
 */
class LogbookExportTest extends TestCase {
	/** Not a Nextcloud account: `created_by` is a string column with no key on it. */
	private const AUTHOR = 'nextfleet-test-alice';
	/** An account, since a grantee has to exist on the instance. */
	private const DRIVER = 'nextfleet-test-logbook-ben';

	private LogbookExport $export;
	private TripService $trips;
	private VehicleService $vehicles;
	private GrantService $grants;
	/** The year the server is in, so the flips written now fall into the year exported. */
	private int $year;
	private int $now;

	public static function setUpBeforeClass(): void {
		$users = \OCP\Server::get(IUserManager::class);
		$users->get(self::DRIVER)?->delete();
		$users->createUser(self::DRIVER, bin2hex(random_bytes(16)))?->setDisplayName('Ben Fahrer');
	}

	public static function tearDownAfterClass(): void {
		\OCP\Server::get(IUserManager::class)->get(self::DRIVER)?->delete();
	}

	protected function setUp(): void {
		$this->export = \OCP\Server::get(LogbookExport::class);
		$this->trips = \OCP\Server::get(TripService::class);
		$this->vehicles = \OCP\Server::get(VehicleService::class);
		$this->grants = \OCP\Server::get(GrantService::class);
		$this->now = \OCP\Server::get(ITimeFactory::class)->getTime();
		$this->year = (int)gmdate('Y', $this->now);

		$this->forgetTestRows();
	}

	protected function tearDown(): void {
		$this->forgetTestRows();
	}

	/** The rows this suite invents, gone for real - a soft delete would outlive the run. */
	private function forgetTestRows(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		// A transfer writes as the admin, on these vehicles and their trips.
		foreach ([Audit::TRIP => 'fleet_trips', Audit::VEHICLE => 'fleet_vehicles'] as $entity => $table) {
			$qb = $db->getQueryBuilder();
			$qb->select('id')->from($table)
				->where($qb->expr()->in($table === 'fleet_trips' ? 'created_by' : 'user_id', $qb->createNamedParameter([self::AUTHOR, self::DRIVER], $qb::PARAM_STR_ARRAY)));
			$ids = array_map('intval', $qb->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
			if ($ids !== []) {
				$qb = $db->getQueryBuilder();
				$qb->delete('fleet_audit')
					->where($qb->expr()->eq('created_by', $qb->createNamedParameter(Audit::TRANSFERRED_BY)))
					->andWhere($qb->expr()->eq('entity', $qb->createNamedParameter($entity)))
					->andWhere($qb->expr()->in('entity_id', $qb->createNamedParameter($ids, $qb::PARAM_INT_ARRAY)));
				$qb->executeStatement();
			}
		}
		$tables = [
			'fleet_trips' => 'created_by',
			'fleet_audit' => 'created_by',
			'fleet_odo_readings' => 'created_by',
			'fleet_access' => 'created_by',
			'fleet_partners' => 'user_id',
			'fleet_cost_centres' => 'user_id',
			'fleet_vehicles' => 'user_id',
		];
		foreach ($tables as $table => $column) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->in($column, $qb->createNamedParameter([self::AUTHOR, self::DRIVER], $qb::PARAM_STR_ARRAY)));
			$qb->executeStatement();
		}
	}

	/** @param array<string, mixed> $fields */
	private function trip(string $uuid, int $startedAt, array $fields): Trip {
		return $this->trips->record(self::AUTHOR, $uuid, $fields + [
			'started_at' => $startedAt,
			'started_at_off' => 60,
			'ended_at' => $startedAt + 5400,
			'ended_at_off' => 60,
			'to_label' => 'Hamburg, Hafenstraße 1',
			'purpose' => 'Abnahme',
			'partner' => 'Muster GmbH',
			'category' => Trip::BUSINESS,
		]);
	}

	private function switchMode(string $uuid, bool $on): void {
		$vehicle = $this->vehicles->find(self::AUTHOR, $uuid);
		$this->vehicles->update(self::AUTHOR, $uuid, $vehicle->getUpdatedAt(), ['logbook_mode' => $on]);
	}

	/** @return array{list<string>, \DOMXPath} one export's trip lines, whitespace collapsed, and its page */
	private function printed(string $uuid, int $year, string $reader = self::AUTHOR): array {
		$html = $this->export->year($reader, $uuid, $year);

		$this->assertNotNull($html);
		$document = new \DOMDocument();
		$this->assertTrue($document->loadHTML($html, LIBXML_NOERROR));
		$page = new \DOMXPath($document);

		$lines = [];
		foreach ($page->query('//table/tbody/tr') ?: [] as $row) {
			$lines[] = trim((string)preg_replace('/\s+/u', ' ', $row->textContent));
		}

		return [$lines, $page];
	}

	/**
	 * The year's trips with the voided one listed as voided, last year's left out, the period the
	 * mode was on stated, and the requirement cited. The flips are written now and the trips in
	 * January, so each trip set off outside the period and none is marked incomplete, not even the
	 * one without a partner.
	 */
	public function testTheYearsLogbookListsWhatHappenedInItAsItHappened(): void {
		$uuid = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-XY 127', 'jurisdiction' => 'de'])->getUuid();
		$this->switchMode($uuid, true);

		$january = gmmktime(8, 0, 0, 1, 10, $this->year);
		$this->trip($uuid, gmmktime(8, 0, 0, 12, 20, $this->year - 1), ['start_odo' => 119000, 'end_odo' => 119500, 'purpose' => 'Last year']);
		$this->trip($uuid, $january, ['start_odo' => 120000, 'end_odo' => 120450]);
		$voided = $this->trip($uuid, $january + 86400, ['start_odo' => 120450, 'end_odo' => 120900, 'purpose' => 'Voided']);
		$this->trips->delete(self::AUTHOR, $uuid, $voided->getUuid(), $voided->getUpdatedAt());
		$this->trip($uuid, $january + 2 * 86400, ['start_odo' => 120450, 'end_odo' => 120700, 'partner' => null]);

		$this->switchMode($uuid, false);

		[$lines, $page] = $this->printed($uuid, $this->year);

		$this->assertCount(3, $lines);
		$this->assertStringNotContainsString('Last year', implode(' ', $lines));
		// Late unless today is within a week of that January trip.
		$this->assertMatchesRegularExpression('/(Nachträglich a|A)nnulliert am/u', $lines[1]);
		$this->assertStringContainsString('Voided', $lines[1]);
		$this->assertStringNotContainsString('Unvollständig', implode(' ', $lines));

		$periods = array_map(
			static fn (\DOMNode $item): string => $item->textContent,
			iterator_to_array($page->query('//section[@id="modus"]//li') ?: []),
		);
		$this->assertCount(1, $periods);
		$this->assertStringContainsString('bis zum', $periods[0]);

		$this->assertStringStartsWith('https://', (string)$page->evaluate('string(//footer//a/@href)'));
	}

	/**
	 * The same route on a car counting kilometres and on one counting miles: the Fahrtenbuch keeps
	 * what each counter read, adds the kilometres of the trip in miles beside them, and names the
	 * factor. 75 mi are 120.7008 km, so 121.
	 */
	public function testTheSameRouteInMilesKeepsItsMilesAndShowsItsKilometres(): void {
		$km = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-XY 134', 'jurisdiction' => 'de', 'odo_unit' => 'km'])->getUuid();
		$mi = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-US 135', 'jurisdiction' => 'de', 'odo_unit' => 'mi'])->getUuid();
		$january = gmmktime(8, 0, 0, 1, 10, $this->year);
		$this->trip($km, $january, ['start_odo' => 1000, 'end_odo' => 1120]);
		$this->trip($mi, $january, ['start_odo' => 1000, 'end_odo' => 1075]);

		[$kmLines, $kmPage] = $this->printed($km, $this->year);
		[$miLines, $miPage] = $this->printed($mi, $this->year);
		$headers = static fn (\DOMXPath $page): array => array_map(
			static fn (\DOMNode $th): string => trim($th->textContent),
			iterator_to_array($page->query('//table/thead/tr/th') ?: []),
		);

		$this->assertSame(['Km-Stand Beginn', 'Km-Stand Ende', 'Kilometer', 'Abfahrtsort'], array_slice($headers($kmPage), 2, 4));
		$this->assertStringContainsString('1.0001.120120', $kmLines[0]);
		$this->assertSame(['Meilenstand Beginn', 'Meilenstand Ende', 'Meilen', 'Kilometer'], array_slice($headers($miPage), 2, 4));
		$this->assertStringContainsString('1.0001.07575121', $miLines[0]);
		$this->assertStringContainsString('Meilen × 1,609344', (string)$miPage->evaluate('string(//body)'));
		$this->assertStringNotContainsString('Meilen', (string)$kmPage->evaluate('string(//body)'));
	}

	/** A German vehicle counting engine hours prints its logbook in hours, with no kilometres. */
	public function testACounterOfHoursPrintsItsLogbookInHours(): void {
		$h = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-TR 136', 'jurisdiction' => 'de', 'odo_unit' => 'h'])->getUuid();
		$this->trip($h, gmmktime(8, 0, 0, 1, 10, $this->year), ['start_odo' => 1200, 'end_odo' => 1206]);

		[$lines, $page] = $this->printed($h, $this->year);
		$headers = array_map(static fn (\DOMNode $th): string => trim($th->textContent), iterator_to_array($page->query('//table/thead/tr/th') ?: []));

		$this->assertSame(['Betriebsstundenstand Beginn', 'Betriebsstundenstand Ende', 'Betriebsstunden', 'Abfahrtsort'], array_slice($headers, 2, 4));
		$this->assertStringContainsString('1.2001.2066', $lines[0]);
		$this->assertStringContainsString('zählt Betriebsstunden, keine Kilometer', (string)$page->evaluate('string(//body)'));
	}

	/**
	 * A country nobody has written prints a plain listing (the generic profile), built by the app's
	 * container with the reader's `IL10N`. Nextcloud's formatter has to read the trip's own offset:
	 * half past midnight on New Year's Day in Berlin is 23:30 UTC the day before.
	 */
	public function testAGenericVehiclePrintsAPlainLogbookOnItsOwnWallClock(): void {
		$uuid = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-XY 133', 'jurisdiction' => 'generic', 'currency' => 'EUR'])->getUuid();
		$this->trip($uuid, gmmktime(23, 30, 0, 12, 31, $this->year - 1), ['start_odo' => 120000, 'end_odo' => 120450, 'purpose' => 'New Year']);

		[$lines, $page] = $this->printed($uuid, $this->year);

		// The app's own, as its container hands one to the export.
		$l = \OCP\Server::get(IFactory::class)->get(Application::APP_ID);
		$local = new \DateTime(sprintf('%d-01-01T00:30:00+01:00', $this->year));
		$this->assertCount(1, $lines);
		$this->assertStringContainsString('New Year', $lines[0]);
		$this->assertStringStartsWith(
			// The row's text runs its cells together, whitespace collapsed as `printed()` does: the
			// date, then the time the trip set off.
			preg_replace('/\s+/u', ' ', $l->l('date', $local, ['width' => 'medium']) . $l->l('time', $local, ['width' => 'short']) . '–'),
			$lines[0],
		);
		$this->assertSame(0.0, $page->evaluate('count(//section[@id="modus"])'), 'no country, so no Logbook Mode section');
	}

	/**
	 * A trip edited past the lock delay shows the change on its line, read off the trail the edit
	 * wrote. A month back is past Germany's seven days whatever today's date is.
	 */
	public function testALateEditShowsOnItsLine(): void {
		$uuid = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-XY 129', 'jurisdiction' => 'de'])->getUuid();
		$this->switchMode($uuid, true);
		$monthAgo = $this->now - 30 * 86400;
		$old = $this->trip($uuid, $monthAgo, ['start_odo' => 120000, 'end_odo' => 120450]);
		$this->trips->update(self::AUTHOR, $uuid, $old->getUuid(), $old->getUpdatedAt(), [
			'started_at' => $old->getStartedAt(),
			'started_at_off' => 60,
			'ended_at' => $old->getEndedAt(),
			'ended_at_off' => 60,
			'start_odo' => 120000,
			'end_odo' => 120450,
			'to_label' => 'Hamburg, Hafenstraße 1',
			'purpose' => 'Besuch',
			'partner' => 'Muster GmbH',
			'category' => Trip::BUSINESS,
		]);

		[$lines] = $this->printed($uuid, (int)gmdate('Y', $monthAgo + 3600));

		$this->assertCount(1, $lines);
		$this->assertMatchesRegularExpression('/Nachträglich geändert am \d\d\.\d\d\.\d{4}, \d\d:\d\d UTC[+−]\d\d:\d\d\. Vorher: Zweck „Abnahme“$/u', $lines[0]);
	}

	/**
	 * A trip voided and restored past the lock delay says both on its line, the restore with when
	 * the trip had been voided - read off the trail the two writes left.
	 */
	public function testALateVoidAndRestoreShowOnTheLine(): void {
		$uuid = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-XY 130', 'jurisdiction' => 'de'])->getUuid();
		$this->switchMode($uuid, true);
		$monthAgo = $this->now - 30 * 86400;
		$old = $this->trip($uuid, $monthAgo, ['start_odo' => 120000, 'end_odo' => 120450]);
		$voided = $this->trips->delete(self::AUTHOR, $uuid, $old->getUuid(), $old->getUpdatedAt());
		$this->trips->restore(self::AUTHOR, $uuid, $old->getUuid(), $voided->getUpdatedAt());

		[$lines] = $this->printed($uuid, (int)gmdate('Y', $monthAgo + 3600));

		$this->assertCount(1, $lines);
		$at = '\d\d\.\d\d\.\d{4}, \d\d:\d\d UTC[+−]\d\d:\d\d';
		$this->assertMatchesRegularExpression(
			"/Nachträglich annulliert am {$at}Nachträglich wiederhergestellt am $at\. Vorher: annulliert am $at$/u",
			$lines[0],
		);
	}

	/**
	 * A far-future `ended_at` does not stop the clock: it runs from when the trip was entered. The
	 * flag the void stored and the line agree (LockDelay).
	 */
	public function testAVoidOfATripEndingFarAheadIsLateFromWhenTheTripWasEntered(): void {
		$uuid = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-XY 138', 'jurisdiction' => 'de'])->getUuid();
		$this->switchMode($uuid, true);
		$monthAgo = $this->now - 30 * 86400;
		$trip = $this->trip($uuid, $monthAgo, ['start_odo' => 120000, 'end_odo' => 120450]);
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('fleet_trips')
			->set('ended_at', $qb->createNamedParameter($this->now + 365 * 86400, $qb::PARAM_INT))
			->set('created_at', $qb->createNamedParameter($monthAgo, $qb::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($trip->getId(), $qb::PARAM_INT)));
		$qb->executeStatement();
		$this->trips->delete(self::AUTHOR, $uuid, $trip->getUuid(), $trip->getUpdatedAt());

		[$lines] = $this->printed($uuid, (int)gmdate('Y', $monthAgo + 3600));

		$this->assertCount(1, $lines);
		$this->assertStringContainsString('Nachträglich annulliert am', $lines[0]);
		$rows = \OCP\Server::get(AuditMapper::class)->findForEntity(Audit::TRIP, (int)$trip->getId());
		$this->assertSame(['voided' => true], array_column(array_map(static fn (Audit $row): array => $row->getDiffJson(), array_slice($rows, -1)), 'late', 'change'));
	}

	/**
	 * The stored flag is not trusted either way: a void inside the delay is on time whatever its
	 * row says.
	 */
	public function testAVoidInsideTheDelayIsOnTimeWhateverItsRowSays(): void {
		$vehicle = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-XY 139', 'jurisdiction' => 'de']);
		$uuid = $vehicle->getUuid();
		$this->switchMode($uuid, true);
		$trip = $this->trip($uuid, $this->now - 7200, ['start_odo' => 120000, 'end_odo' => 120450]);
		$this->trips->delete(self::AUTHOR, $uuid, $trip->getUuid(), $trip->getUpdatedAt());
		// Found through the mapper: PostgreSQL has no LIKE on a json column.
		$voids = array_values(array_filter(
			\OCP\Server::get(AuditMapper::class)->findForEntity('trip', (int)$trip->getId()),
			static fn (Audit $row): bool => ($row->getDiffJson()['change'] ?? null) === 'voided',
		));
		$this->assertCount(1, $voids);
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('fleet_audit')
			->set('diff_json', $qb->createNamedParameter(json_encode(['change' => 'voided', 'fields' => ['deleted_at' => [null, $this->now]], 'late' => true])))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($voids[0]->getId(), $qb::PARAM_INT)));
		$this->assertSame(1, $qb->executeStatement());

		[$lines] = $this->printed($uuid, (int)gmdate('Y', $this->now - 3600));

		$this->assertCount(1, $lines);
		$this->assertStringNotContainsString('Nachträglich', $lines[0]);
		$this->assertStringContainsString('Annulliert am', $lines[0]);
	}

	/** Nobody else ever reached the vehicle, so naming who entered a trip says nothing. */
	public function testALogbookNobodyElseReachesNamesNobody(): void {
		$uuid = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-XY 134', 'jurisdiction' => 'de'])->getUuid();
		$this->trip($uuid, gmmktime(8, 0, 0, 1, 10, $this->year), ['start_odo' => 120000, 'end_odo' => 120450]);

		[, $page] = $this->printed($uuid, $this->year);

		$this->assertSame(0.0, $page->evaluate('count(//th[. = "Eingetragen von"])'));
	}

	/**
	 * Once someone was given access, each line names who entered it - and still does after the
	 * grant is revoked, because the trips that driver entered are still in the year. An author with
	 * no account, as an erased one's pseudonym, reads as the id the row carries.
	 */
	public function testOnceAccessWasGivenEachLineSaysWhoEnteredIt(): void {
		$uuid = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-XY 135', 'jurisdiction' => 'de'])->getUuid();
		$grants = $this->grants->grant(self::AUTHOR, $uuid, ['grantee' => self::DRIVER, 'grantee_type' => 'user', 'role' => 'driver']);
		$january = gmmktime(8, 0, 0, 1, 10, $this->year);
		$this->trip($uuid, $january, ['start_odo' => 120000, 'end_odo' => 120450]);
		$this->trips->record(self::DRIVER, $uuid, [
			'started_at' => $january + 86400,
			'started_at_off' => 60,
			'ended_at' => $january + 86400 + 3600,
			'ended_at_off' => 60,
			'start_odo' => 120450,
			'end_odo' => 120500,
			'category' => Trip::PRIVATE,
		]);
		$this->grants->revoke(self::AUTHOR, $uuid, $grants[0]['uuid']);

		[$lines, $page] = $this->printed($uuid, $this->year);

		$this->assertSame(1.0, $page->evaluate('count(//th[. = "Eingetragen von"])'));
		$this->assertStringContainsString(self::AUTHOR, $lines[0]);
		$this->assertStringContainsString('Ben Fahrer', $lines[1]);
	}

	/**
	 * The vehicle's flips moved to the instants given, oldest first. A flip is stamped with the
	 * server's clock, and a period in the past is what this suite cannot otherwise write.
	 *
	 * @param list<int> $instants
	 */
	private function flippedAt(int $vehicleId, array $instants): void {
		$db = \OCP\Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->select('id')->from('fleet_audit')
			->where($qb->expr()->eq('entity', $qb->createNamedParameter('vehicle')))
			->andWhere($qb->expr()->eq('entity_id', $qb->createNamedParameter($vehicleId, $qb::PARAM_INT)))
			->orderBy('id', 'ASC');
		$ids = array_map('intval', $qb->executeQuery()->fetchAll(\PDO::FETCH_COLUMN));
		$this->assertCount(count($instants), $ids);

		foreach ($ids as $i => $id) {
			$qb = $db->getQueryBuilder();
			$qb->update('fleet_audit')
				->set('created_at', $qb->createNamedParameter($instants[$i], $qb::PARAM_INT))
				->where($qb->expr()->eq('id', $qb->createNamedParameter($id, $qb::PARAM_INT)));
			$qb->executeStatement();
		}
	}

	/**
	 * The trail follows the trip, not the switch: on in March, off, the March trip edited while off,
	 * on again - and the edit is on the March line. A trail that followed the switch could be
	 * switched off to change a kept logbook unseen.
	 */
	public function testAnEditWhileTheModeIsOffIsOnTheLineOfATripSetOffUnderIt(): void {
		$vehicle = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-XY 136', 'jurisdiction' => 'de']);
		$uuid = $vehicle->getUuid();
		$year = $this->year - 1;
		$march = gmmktime(8, 0, 0, 3, 10, $year);
		$this->switchMode($uuid, true);
		$trip = $this->trip($uuid, $march, ['start_odo' => 120000, 'end_odo' => 120450]);
		$this->switchMode($uuid, false);
		$this->flippedAt((int)$vehicle->getId(), [(int)gmmktime(0, 0, 0, 3, 1, $year), (int)gmmktime(0, 0, 0, 4, 1, $year)]);

		$this->trips->update(self::AUTHOR, $uuid, $trip->getUuid(), $trip->getUpdatedAt(), [
			'started_at' => $march,
			'started_at_off' => 60,
			'ended_at' => $march + 5400,
			'ended_at_off' => 60,
			'start_odo' => 120000,
			'end_odo' => 120450,
			'to_label' => 'Hamburg, Hafenstraße 1',
			'purpose' => 'Besuch',
			'partner' => 'Muster GmbH',
			'category' => Trip::BUSINESS,
		]);
		$this->switchMode($uuid, true);

		[$lines] = $this->printed($uuid, $year);

		$this->assertCount(1, $lines);
		$this->assertMatchesRegularExpression('/Nachträglich geändert am \d\d\.\d\d\.\d{4}, \d\d:\d\d UTC[+−]\d\d:\d\d\. Vorher: Zweck „Abnahme“$/u', $lines[0]);
	}

	/**
	 * Each period names the plate the vehicle carried in it, and when a new one took over inside it:
	 * an auditor matches trips to the plate on the receipts.
	 */
	public function testEachPeriodNamesThePlatesValidInIt(): void {
		$vehicle = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-XY 140', 'jurisdiction' => 'de']);
		$uuid = $vehicle->getUuid();
		$year = $this->year - 1;
		$this->switchMode($uuid, true);
		$this->renamed($uuid, 'B-XY 141');
		$this->switchMode($uuid, false);
		$this->renamed($uuid, 'B-XY 142');
		$this->switchMode($uuid, true);
		$this->flippedAt((int)$vehicle->getId(), array_map(
			static fn (int $month): int => (int)gmmktime(0, 0, 0, $month, 1, $year),
			[3, 4, 5, 6, 7],
		));

		[, $page] = $this->printed($uuid, $year);

		$periods = array_map(
			static fn (\DOMNode $item): string => $item->textContent,
			iterator_to_array($page->query('//section[@id="modus"]//li') ?: []),
		);
		$this->assertCount(2, $periods);
		// No session reads it, so the reader's zone is the server's default: UTC on a dev instance.
		$this->assertStringEndsWith('Kennzeichen B-XY 140, ab dem 01.04.' . $year . ', 00:00 UTC+00:00 B-XY 141', $periods[0]);
		$this->assertStringEndsWith('Kennzeichen B-XY 142', $periods[1]);
	}

	/**
	 * A past year reads as the vehicle stood in it: a plate and a country changed this year leave
	 * last year's page German, named by the plate it carried, and its trip still lacking what the
	 * German rules ask for.
	 */
	public function testAPastYearIsPrintedAsTheVehicleStoodInIt(): void {
		$vehicle = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-XY 144', 'jurisdiction' => 'de', 'logbook_mode' => true]);
		$uuid = $vehicle->getUuid();
		$year = $this->year - 1;
		$this->trip($uuid, gmmktime(8, 0, 0, 3, 10, $year), ['start_odo' => 120000, 'end_odo' => 120450, 'purpose' => null]);
		// The mode holds from when the vehicle was created, so the trip set off under it.
		$db = \OCP\Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->update('fleet_vehicles')
			->set('created_at', $qb->createNamedParameter(gmmktime(0, 0, 0, 1, 1, $year), $qb::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$vehicle->getId(), $qb::PARAM_INT)));
		$qb->executeStatement();
		$was = $this->vehicles->find(self::AUTHOR, $uuid);
		$this->vehicles->update(self::AUTHOR, $uuid, $was->getUpdatedAt(), ['plate' => 'B-XY 145', 'jurisdiction' => 'generic']);

		[$lines, $page] = $this->printed($uuid, $year);

		$this->assertSame('Fahrtenbuch ' . $year, (string)$page->evaluate('string(//h1)'));
		$this->assertSame('KennzeichenB-XY 144', trim((string)$page->evaluate('string(//header/dl/dt[1])') . (string)$page->evaluate('string(//header/dl/dd[1])')));
		$this->assertStringContainsString('Unvollständig', $lines[0]);

		[, $now] = $this->printed($uuid, $this->year);
		$this->assertStringContainsString('B-XY 145', (string)$now->evaluate('string(//header/dl)'));
	}

	private function renamed(string $uuid, string $plate): void {
		$vehicle = $this->vehicles->find(self::AUTHOR, $uuid);
		$this->vehicles->update(self::AUTHOR, $uuid, $vehicle->getUpdatedAt(), ['plate' => $plate]);
	}

	/**
	 * A link is no logbook field (ADR 0013). A late edit of the partner text moves the link too, and
	 * its line shows the text alone. A merge moves the links of a locked month, a voided trip's too,
	 * and leaves every line as it was: neither a late change nor a change without a row.
	 */
	public function testAMergeOverALockedMonthChangesNoLine(): void {
		$uuid = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-XY 139', 'jurisdiction' => 'de'])->getUuid();
		$this->switchMode($uuid, true);
		$monthAgo = $this->now - 30 * 86400;
		$mixed = $this->trip($uuid, $monthAgo, ['start_odo' => 120000, 'end_odo' => 120450]);
		$linkOnly = $this->trip($uuid, $monthAgo + 86400, ['start_odo' => 120450, 'end_odo' => 120900]);
		$voided = $this->trip($uuid, $monthAgo + 2 * 86400, ['start_odo' => 120900, 'end_odo' => 121000]);
		$this->trips->delete(self::AUTHOR, $uuid, $voided->getUuid(), $voided->getUpdatedAt());
		$edited = $this->trips->update(self::AUTHOR, $uuid, $mixed->getUuid(), $mixed->getUpdatedAt(), ['partner' => 'Muster AG'] + $mixed->jsonSerialize());
		$this->assertNotSame($mixed->getPartnerUuid(), $edited->getPartnerUuid());
		$year = (int)gmdate('Y', $monthAgo + 3600);
		[$before] = $this->printed($uuid, $year);

		$this->partners()->merge(self::AUTHOR, (string)$linkOnly->getPartnerUuid(), $this->tokenOf((string)$linkOnly->getPartnerUuid()), $edited->getPartnerUuid());

		[$lines] = $this->printed($uuid, $year);
		$this->assertSame($before, $lines);
		$this->assertCount(3, $lines);
		$this->assertMatchesRegularExpression('/Nachträglich geändert am \d\d\.\d\d\.\d{4}, \d\d:\d\d UTC[+−]\d\d:\d\d\. Vorher: Geschäftspartner „Muster GmbH“$/u', $lines[0]);
		$this->assertStringNotContainsString('Nachträglich', $lines[1]);
		// The voided line says when it was voided, and nothing more.
		$this->assertSame(1, substr_count($lines[2], 'Nachträglich'));
		$this->assertStringContainsString('Nachträglich annulliert', $lines[2]);
		foreach ([$lines[1], $lines[2]] as $line) {
			$this->assertStringNotContainsString('ohne Protokoll', $line);
			$this->assertStringContainsString('Muster GmbH', $line);
		}
	}

	/** A delete is an erasure of the record, not of the logbook: every line stays as it was. */
	public function testADeleteOfAPartnerChangesNoLine(): void {
		$uuid = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-XY 143', 'jurisdiction' => 'de'])->getUuid();
		$this->switchMode($uuid, true);
		$monthAgo = $this->now - 30 * 86400;
		$trip = $this->trip($uuid, $monthAgo, ['start_odo' => 120000, 'end_odo' => 120450]);
		$voided = $this->trip($uuid, $monthAgo + 86400, ['start_odo' => 120450, 'end_odo' => 120900]);
		$this->trips->delete(self::AUTHOR, $uuid, $voided->getUuid(), $voided->getUpdatedAt());
		$year = (int)gmdate('Y', $monthAgo + 3600);
		[$before] = $this->printed($uuid, $year);
		$partner = (string)$trip->getPartnerUuid();

		$this->partners()->delete(self::AUTHOR, $partner, $this->tokenOf($partner));

		[$lines] = $this->printed($uuid, $year);
		$this->assertSame($before, $lines);
		foreach ($lines as $line) {
			$this->assertStringContainsString('Muster GmbH', $line);
			$this->assertStringNotContainsString('ohne Protokoll', $line);
		}
	}

	/** A transfer moves each trip's link into the new owner's list, and no line of the year. */
	public function testATransferChangesNoLine(): void {
		$uuid = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-XY 149', 'jurisdiction' => 'de'])->getUuid();
		$this->switchMode($uuid, true);
		$monthAgo = $this->now - 30 * 86400;
		$trip = $this->trip($uuid, $monthAgo, ['start_odo' => 120000, 'end_odo' => 120450]);
		$voided = $this->trip($uuid, $monthAgo + 86400, ['start_odo' => 120450, 'end_odo' => 120900]);
		$this->trips->delete(self::AUTHOR, $uuid, $voided->getUuid(), $voided->getUpdatedAt());
		$year = (int)gmdate('Y', $monthAgo + 3600);
		[$before] = $this->printed($uuid, $year);

		\OCP\Server::get(TransferService::class)->transfer($uuid, self::DRIVER);

		$this->assertNotSame($trip->getPartnerUuid(), \OCP\Server::get(TripMapper::class)->findByUuid($trip->getUuid())->getPartnerUuid());
		[$lines] = $this->printed($uuid, $year, self::DRIVER);
		$this->assertSame($before, $lines);
		foreach ($lines as $line) {
			$this->assertStringContainsString('Muster GmbH', $line);
			$this->assertStringNotContainsString('ohne Protokoll', $line);
		}
	}

	/** A late edit of the cost centre alone moves only a link, so its line stays as it was. */
	public function testALateEditOfTheCostCentreAloneChangesNoLine(): void {
		$sales = \OCP\Server::get(CostCentreService::class)->create(self::AUTHOR, ['name' => 'Vertrieb'])['uuid'];
		$service = \OCP\Server::get(CostCentreService::class)->create(self::AUTHOR, ['name' => 'Service'])['uuid'];
		$uuid = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-XY 151', 'jurisdiction' => 'de'])->getUuid();
		$this->switchMode($uuid, true);
		$monthAgo = $this->now - 30 * 86400;
		$trip = $this->trip($uuid, $monthAgo, ['start_odo' => 120000, 'end_odo' => 120450, 'cost_centre_uuid' => $sales]);
		$year = (int)gmdate('Y', $monthAgo + 3600);
		[$before] = $this->printed($uuid, $year);

		$edited = $this->trips->update(self::AUTHOR, $uuid, $trip->getUuid(), $trip->getUpdatedAt(), ['cost_centre_uuid' => $service] + $trip->jsonSerialize());

		$this->assertSame($service, $edited->getCostCentreUuid());
		[$lines] = $this->printed($uuid, $year);
		$this->assertSame($before, $lines);
		$this->assertStringNotContainsString('Nachträglich', $lines[0]);
	}

	private function partners(): PartnerService {
		return \OCP\Server::get(PartnerService::class);
	}

	private function tokenOf(string $partner): int {
		return \OCP\Server::get(PartnerMapper::class)->findByUuid($partner)->getUpdatedAt();
	}

	/**
	 * Defence in depth: a trip under the mode changed by something that went around the service -
	 * a statement run against the database - says so on its line, with when.
	 */
	public function testATripChangedWithoutARowSaysSoOnItsLine(): void {
		$uuid = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-XY 137', 'jurisdiction' => 'de'])->getUuid();
		$this->switchMode($uuid, true);
		// After the flip, which the server stamped a moment ago.
		$startedAt = $this->now + 60;
		$trip = $this->trip($uuid, $startedAt, ['start_odo' => 120000, 'end_odo' => 120450]);
		$qb = \OCP\Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('fleet_trips')
			->set('purpose', $qb->createNamedParameter('Urlaub'))
			->set('updated_at', $qb->createNamedParameter($trip->getUpdatedAt() + 60, $qb::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($trip->getId(), $qb::PARAM_INT)));
		$qb->executeStatement();

		[$lines] = $this->printed($uuid, (int)gmdate('Y', $startedAt + 3600));

		$this->assertCount(1, $lines);
		$this->assertStringEndsWith('Geändert ohne Protokoll am ' . gmdate('d.m.Y, H:i', $trip->getUpdatedAt() + 60) . ' UTC+00:00', $lines[0]);
	}

	/** A trip set off while the mode is on is marked with what it lacks: the mode went on last New Year. */
	public function testATripSetOffUnderTheModeIsMarkedIncomplete(): void {
		$vehicle = $this->vehicles->create(self::AUTHOR, ['plate' => 'B-XY 128', 'jurisdiction' => 'de']);
		$uuid = $vehicle->getUuid();
		$this->switchMode($uuid, true);
		$this->flippedAt((int)$vehicle->getId(), [(int)gmmktime(0, 0, 0, 1, 1, $this->year - 1)]);
		$this->trip($uuid, gmmktime(8, 0, 0, 1, 10, $this->year - 1), ['start_odo' => 120000, 'end_odo' => 120450, 'partner' => null]);

		[$lines] = $this->printed($uuid, $this->year - 1);

		$this->assertCount(1, $lines);
		$this->assertStringContainsString('Unvollständig, es fehlt: Geschäftspartner', $lines[0]);
	}
}
