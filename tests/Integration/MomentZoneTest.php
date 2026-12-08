<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Integration;

use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\EnergyService;
use OCA\NextFleet\Service\Entries\ExpenseService;
use OCA\NextFleet\Service\Entries\MaintenanceService;
use OCA\NextFleet\Service\Entries\TripService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

/**
 * Each moment a sheet can move names the zone it was stated in, so a later move reads its offset
 * from that zone (docs/architecture.md#time). The server keeps a zone only where it gives the
 * stated offset.
 *
 * It writes to the instance it runs against (docs/development.md#testing).
 */
class MomentZoneTest extends TestCase {
	/** Not a Nextcloud account: `user_id` is a string column with no key on it. */
	private const OWNER = 'nextfleet-test-zones';
	/** 10 January 2026, 12:00 in Lisbon, at +0. */
	private const WINTER = 1_768_046_400;
	/** 10 July 2026, 11:00 UTC: 12:00 in Lisbon, at +60. */
	private const SUMMER = 1_783_681_200;
	private const LISBON = 'Europe/Lisbon';

	private string $vehicle;

	protected function setUp(): void {
		$this->forget();
		$this->vehicle = \OCP\Server::get(VehicleService::class)->create(self::OWNER, ['plate' => 'B-TZ 1'])->getUuid();
	}

	protected function tearDown(): void {
		$this->forget();
	}

	private function forget(): void {
		$db = \OCP\Server::get(IDBConnection::class);
		$tables = ['fleet_audit', 'fleet_odo_readings', 'fleet_trips', 'fleet_energy', 'fleet_maintenance', 'fleet_expenses', 'fleet_bookings'];
		foreach (array_merge(array_fill_keys($tables, 'created_by'), ['fleet_vehicles' => 'user_id']) as $table => $column) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter(self::OWNER)));
			$qb->executeStatement();
		}
	}

	public function testEachEntryNamesTheZoneItsMomentWasStatedIn(): void {
		$trip = \OCP\Server::get(TripService::class)->record(self::OWNER, $this->vehicle, [
			'started_at' => self::WINTER, 'started_at_off' => 0, 'started_at_tz' => self::LISBON,
			'ended_at' => self::WINTER + 3600, 'ended_at_off' => 60, 'ended_at_tz' => 'Europe/Berlin',
			'start_odo' => 1000, 'end_odo' => 1080, 'category' => 'private',
		])->jsonSerialize();
		$energy = \OCP\Server::get(EnergyService::class)->record(self::OWNER, $this->vehicle, [
			'filled_at' => self::WINTER, 'filled_at_off' => 0, 'filled_at_tz' => self::LISBON, 'energy' => 'petrol', 'amount' => 40000,
		]);
		$record = \OCP\Server::get(MaintenanceService::class)->record(self::OWNER, $this->vehicle, [
			'done_at' => self::WINTER, 'done_at_off' => 0, 'done_at_tz' => self::LISBON, 'title' => 'Oil',
		]);
		$expense = \OCP\Server::get(ExpenseService::class)->record(self::OWNER, $this->vehicle, [
			'spent_at' => self::WINTER, 'spent_at_off' => 0, 'spent_at_tz' => self::LISBON, 'amount' => 1200,
		]);

		$this->assertSame([self::LISBON, 'Europe/Berlin'], [$trip['started_at_tz'], $trip['ended_at_tz']]);
		$this->assertSame([self::LISBON, self::LISBON, self::LISBON], [$energy['filled_at_tz'], $record['done_at_tz'], $expense['spent_at_tz']]);
	}

	public function testAZoneThatGivesAnotherOffsetIsStoredAsNone(): void {
		$expense = \OCP\Server::get(ExpenseService::class)->record(self::OWNER, $this->vehicle, [
			'spent_at' => self::WINTER, 'spent_at_off' => 60, 'spent_at_tz' => self::LISBON, 'amount' => 1200,
		]);

		$this->assertNull($expense['spent_at_tz']);
	}

	/** Left out, an edit keeps the zone while the moment's offset still is the zone's. */
	public function testAMovedMomentKeepsItsZoneOnlyWhileTheZoneGivesItsOffset(): void {
		$records = \OCP\Server::get(MaintenanceService::class);
		$written = $records->record(self::OWNER, $this->vehicle, ['done_at' => self::WINTER, 'done_at_off' => 0, 'done_at_tz' => self::LISBON, 'title' => 'Oil']);

		$moved = $records->update(self::OWNER, $this->vehicle, $written['uuid'], $written['updated_at'], ['done_at' => self::SUMMER, 'done_at_off' => 60, 'title' => 'Oil']);
		$this->assertSame(self::LISBON, $moved['done_at_tz']);

		$kept = $records->update(self::OWNER, $this->vehicle, $written['uuid'], $moved['updated_at'], ['done_at' => self::SUMMER, 'done_at_off' => 0, 'title' => 'Oil']);
		$this->assertNull($kept['done_at_tz']);
	}

	/** A booking's ends, and the handover's, which the returned booking's trip opens on. */
	public function testABookingAndItsHandoverNameTheirZones(): void {
		$bookings = \OCP\Server::get(BookingService::class);
		$now = time();
		$berlin = static fn (int $at): int => intdiv((new \DateTimeZone('Europe/Berlin'))->getOffset(new \DateTimeImmutable('@' . $at)), 60);
		$ends = $now + 2 * 3600;
		$booked = $bookings->book(self::OWNER, $this->vehicle, [
			'starts_at' => $now, 'starts_at_off' => $berlin($now), 'starts_at_tz' => 'Europe/Berlin',
			'ends_at' => $ends, 'ends_at_off' => $berlin($ends), 'ends_at_tz' => 'Europe/Berlin',
		]);
		$this->assertSame(['Europe/Berlin', 'Europe/Berlin'], [$booked['starts_at_tz'], $booked['ends_at_tz']]);

		$bookings->checkOut(self::OWNER, $this->vehicle, $booked['uuid'], ['odo' => 1000, 'at_off' => $berlin(time()), 'at_tz' => 'Europe/Berlin']);
		$in = $bookings->checkIn(self::OWNER, $this->vehicle, $booked['uuid'], ['odo' => 1040, 'at_off' => $berlin(time()), 'at_tz' => 'Europe/Berlin']);

		$this->assertSame(['Europe/Berlin', 'Europe/Berlin'], [$in['out_at_tz'], $in['in_at_tz']]);
		$this->assertNotNull($in['trip_draft']);
		$this->assertSame(['Europe/Berlin', 'Europe/Berlin'], [$in['trip_draft']['started_at_tz'], $in['trip_draft']['ended_at_tz']]);
	}
}
