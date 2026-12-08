<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Unit\Service\Figures;

use OCA\NextFleet\Db\Audit;
use OCA\NextFleet\Db\AuditMapper;
use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Jurisdiction\IJurisdiction;
use OCA\NextFleet\Jurisdiction\ILogbookRules;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Service\Figures\Completeness;
use OCA\NextFleet\Service\Figures\LogbookPeriods;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * Which of the fields a ruleset requires a trip leaves unstated. The ruleset here is a stub: what
 * Germany requires is tests/Country/De's, and the core measuring it must not know
 * (docs/contributing.md#rules-that-keep-the-seam-honest).
 */
class CompletenessTest extends TestCase {
	/** Every name a ruleset may require, so each case below can leave out the one it is about. */
	private const REQUIRED = ['plate', 'started_at', 'start_odo', 'end_odo', 'to_label', 'purpose', 'partner'];
	/** When trip() sets off. */
	private const STARTED_AT = 1750000000;
	private const DAY = 86400;

	/** @var list<Audit> the vehicle's trail */
	private array $trail = [];
	private AuditMapper&MockObject $audit;

	protected function setUp(): void {
		$this->trail = [];
		$this->audit = $this->createMock(AuditMapper::class);
		$this->audit->method('findForEntity')->willReturnCallback(fn (): array => $this->trail);
	}

	/**
	 * @param ?ILogbookRules $rules what every jurisdiction answers, null for one with no logbook
	 */
	private function completeness(?ILogbookRules $rules): Completeness {
		$profile = $this->createMock(IJurisdiction::class);
		$profile->method('logbookRules')->willReturn($rules);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($profile);

		return new Completeness(new Jurisdictions($container), new LogbookPeriods($this->audit));
	}

	/** A ruleset that requires REQUIRED of a business trip and nothing of any other. */
	private function rules(): ILogbookRules {
		$rules = $this->createMock(ILogbookRules::class);
		$rules->method('mandatoryFields')->willReturnCallback(
			static fn (string $category): array => $category === Trip::BUSINESS ? self::REQUIRED : [],
		);

		return $rules;
	}

	private function vehicle(?string $plate = 'M-AB 1234'): Vehicle {
		// Any key: the container above hands every jurisdiction the same stub.
		return Vehicle::fromRow(['id' => 7, 'plate' => $plate, 'jurisdiction' => 'somewhere', 'created_at' => self::STARTED_AT - 365 * self::DAY]);
	}

	/** A business trip that states everything, over which a case unsets what it is about. */
	private function trip(string $category = Trip::BUSINESS, int $startedAt = self::STARTED_AT): Trip {
		$trip = new Trip();
		$trip->setStartedAt($startedAt);
		$trip->setStartOdo(120000);
		$trip->setEndOdo(120082);
		$trip->setToLabel('Augsburg');
		$trip->setPurpose('Kundentermin');
		$trip->setPartner('Muster GmbH');
		$trip->setCategory($category);

		return $trip;
	}

	/** One plate change on the vehicle, as VehicleService::trail() writes it. */
	private function renamed(?string $from, ?string $to, int $at): void {
		$this->trail[] = Audit::fromRow([
			'id' => count($this->trail) + 1,
			'entity' => Audit::VEHICLE,
			'entity_id' => 7,
			'diff_json' => json_encode(['change' => 'edited', 'fields' => ['plate' => [$from, $to]]]),
			'created_at' => $at,
			'created_by' => 'alice',
		]);
	}

	/** @return list<string> */
	private function missing(?ILogbookRules $rules, Vehicle $vehicle, Trip $trip): array {
		return ($this->completeness($rules)->missing($vehicle))($trip);
	}

	public function testATripThatStatesEverythingMissesNothing(): void {
		$this->assertSame([], $this->missing($this->rules(), $this->vehicle(), $this->trip()));
	}

	/** In the order the ruleset names them, which is the order the question asks them in. */
	public function testATripMissesWhatItLeftUnstated(): void {
		$trip = $this->trip();
		$trip->setPurpose(null);
		$trip->setToLabel(null);

		$this->assertSame(['to_label', 'purpose'], $this->missing($this->rules(), $this->vehicle(), $trip));
	}

	/**
	 * A distance trip has no counters by construction (docs/architecture.md#odometer-rules, rule
	 * 6), so a ruleset that asks for both finds both missing - the question is then to add them.
	 */
	public function testADistanceTripMissesBothCounters(): void {
		$trip = $this->trip();
		$trip->setStartOdo(null);
		$trip->setEndOdo(null);
		$trip->setDistance(82);

		$this->assertSame(['start_odo', 'end_odo'], $this->missing($this->rules(), $this->vehicle(), $trip));
	}

	/** The plate lives on the vehicle and is free text there, so an empty one is no plate. */
	public function testThePlateIsReadOffTheVehicle(): void {
		$this->assertSame(['plate'], $this->missing($this->rules(), $this->vehicle(null), $this->trip()));
		$this->assertSame(['plate'], $this->missing($this->rules(), $this->vehicle(''), $this->trip()));
	}

	/**
	 * A trip states the plate the vehicle carried when it set off, as the trail records it: a plate
	 * cleared since leaves a past trip complete, and one set again since does not complete a trip
	 * that set off without one.
	 */
	public function testATripIsMeasuredAgainstThePlateItSetOffUnder(): void {
		$this->renamed('M-AB 1234', null, self::STARTED_AT + 30 * self::DAY);
		$this->assertSame([], $this->missing($this->rules(), $this->vehicle(null), $this->trip()));

		$this->trail = [];
		$this->renamed('M-AB 1', null, self::STARTED_AT - self::DAY);
		$this->renamed(null, 'M-AB 2', self::STARTED_AT + 30 * self::DAY);
		$this->assertSame(['plate'], $this->missing($this->rules(), $this->vehicle('M-AB 2'), $this->trip()));
	}

	/**
	 * The first plate ever stated counts from the start: no car drives on business without one, so
	 * a plate typed in late fills a gap in the record, not a time without a plate.
	 */
	public function testAFirstPlateCountsFromTheStart(): void {
		$this->renamed(null, 'M-AB 1234', self::STARTED_AT + 30 * self::DAY);

		$this->assertSame([], $this->missing($this->rules(), $this->vehicle(), $this->trip()));
	}

	/** A change counts from its instant on. */
	public function testAChangeCountsFromItsInstant(): void {
		$this->renamed('M-AB 1', '', self::STARTED_AT);
		$this->renamed('', 'M-AB 2', self::STARTED_AT + self::DAY);
		$missing = $this->completeness($this->rules())->missing($this->vehicle('M-AB 2'));

		$this->assertSame([], $missing($this->trip(startedAt: self::STARTED_AT - 1)));
		$this->assertSame(['plate'], $missing($this->trip(startedAt: self::STARTED_AT)));
		$this->assertSame(['plate'], $missing($this->trip(startedAt: self::STARTED_AT + self::DAY - 1)));
		$this->assertSame([], $missing($this->trip(startedAt: self::STARTED_AT + self::DAY)));
	}

	/**
	 * A page measures many trips of one vehicle, so the trail is read once for them all, and not at
	 * all where no ruleset asks.
	 */
	public function testTheTrailIsReadOncePerVehicle(): void {
		$this->audit->expects($this->once())->method('findForEntity');
		$missing = $this->completeness($this->rules())->missing($this->vehicle());
		$missing($this->trip());
		$missing($this->trip());

		$this->setUp();
		$this->audit->expects($this->never())->method('findForEntity');
		$this->completeness(null)->missing($this->vehicle())($this->trip());
	}

	/** What the ruleset asks of the category is what is measured - here, nothing. */
	public function testACategoryThatRequiresNothingMissesNothing(): void {
		$trip = $this->trip(Trip::PRIVATE);
		$trip->setPartner(null);
		$trip->setPurpose(null);

		$this->assertSame([], $this->missing($this->rules(), $this->vehicle(null), $trip));
	}

	public function testAJurisdictionWithNoRulesetMissesNothing(): void {
		$trip = $this->trip();
		$trip->setPartner(null);

		$this->assertSame([], $this->missing(null, $this->vehicle(), $trip));
	}
}
