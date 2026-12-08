<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests\Country\De;

use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Jurisdiction\De;
use OCA\NextFleet\Jurisdiction\LogbookReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * How Germany prints a Fahrtenbuch. What goes into it is the core's (`LogbookReport`); that the page
 * loads nothing and escapes everything is the shared kit's. This is the layout: what an auditor
 * reads on each line, and in which words.
 *
 * @psalm-import-type LateChange from LogbookReport
 */
class FahrtenbuchRendererTest extends TestCase {
	/** 2026-03-02 07:00 UTC, which is 08:00 in Berlin in winter. */
	private const MONDAY = 1772434800;
	private const SOURCE = 'https://www.gesetze-im-internet.de/estg/__6.html';

	private int $nextId = 1;

	/** @param array<string, mixed> $row */
	private function trip(array $row = []): Trip {
		$id = $this->nextId++;

		return Trip::fromRow($row + [
			'id' => $id,
			'uuid' => sprintf('0195e2f1-0000-4000-8000-%012d', $id),
			'vehicle_id' => 7,
			'started_at' => self::MONDAY,
			'started_at_off' => 60,
			'ended_at' => self::MONDAY + 5400,
			'ended_at_off' => 60,
			'start_odo' => 120000,
			'end_odo' => 120450,
			'from_label' => 'Berlin, Büro',
			'to_label' => 'Hamburg, Hafenstraße 1',
			'purpose' => 'Abnahme',
			'partner' => 'Muster GmbH',
			'category' => Trip::BUSINESS,
			'created_at' => self::MONDAY + 6000,
			'created_by' => 'alice',
		]);
	}

	/**
	 * @param list<array{trip: Trip, missing: list<string>, late: list<LateChange>, unlogged?: ?int}> $trips
	 * @param list<array{from: int, to: ?int}> $periods
	 * @param ?array<string, string> $enteredBy
	 * @param array<string, string> $names the vehicle's plate, display name, make and model
	 * @param list<array{at: int, from: string, to: string, converted: bool, stands: bool}> $unitChanges
	 */
	private function render(array $trips, array $periods = [], ?string $source = self::SOURCE, ?array $enteredBy = null, array $names = ['plate' => 'B-XY 123', 'manufacturer' => 'VW', 'model' => 'Caddy'], string $odoUnit = 'km', array $unitChanges = []): \DOMXPath {
		$vehicle = Vehicle::fromRow(['id' => 7, 'jurisdiction' => 'de', 'odo_unit' => $odoUnit] + $names);
		$html = (new De\FahrtenbuchRenderer())->render(new LogbookReport($vehicle, 2026, $trips, $periods, $source, $enteredBy, new \DateTimeZone('Europe/Berlin'), $unitChanges));

		$document = new \DOMDocument();
		$this->assertTrue($document->loadHTML($html, LIBXML_NOERROR));

		return new \DOMXPath($document);
	}

	/**
	 * The table's rows, each as its cells' text under the column headers.
	 *
	 * @return list<array<string, string>>
	 */
	private function rows(\DOMXPath $page): array {
		$headers = [];
		foreach ($page->query('//table/thead/tr/th') ?: [] as $th) {
			$headers[] = trim($th->textContent);
		}

		$rows = [];
		foreach ($page->query('//table/tbody/tr') ?: [] as $tr) {
			$cells = [];
			foreach ($page->query('td', $tr) ?: [] as $td) {
				$cells[] = trim(preg_replace('/\s+/u', ' ', $td->textContent) ?? '');
			}
			$rows[] = array_combine($headers, $cells);
		}

		return $rows;
	}

	private function text(\DOMXPath $page, string $query): string {
		$text = '';
		foreach ($page->query($query) ?: [] as $node) {
			$text .= ' ' . $node->textContent;
		}

		return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
	}

	/**
	 * Every column the business trip's line is judged on (docs/architecture.md#logbook-mode), counters
	 * written the way a German reads a number, and the category in words.
	 */
	public function testABusinessTripReadsAsOneLineOfTheLogbook(): void {
		$rows = $this->rows($this->render([['trip' => $this->trip(), 'missing' => [], 'late' => []]]));

		$this->assertSame([[
			'Datum' => '02.03.2026',
			'Zeit' => '08:00–09:30',
			'Km-Stand Beginn' => '120.000',
			'Km-Stand Ende' => '120.450',
			'Kilometer' => '450',
			'Abfahrtsort' => 'Berlin, Büro',
			'Reiseziel' => 'Hamburg, Hafenstraße 1',
			'Zweck' => 'Abnahme',
			'Geschäftspartner' => 'Muster GmbH',
			'Art' => 'Geschäftlich',
			'Erfasst' => '02.03.2026, 09:40 UTC+01:00',
			'Vermerk' => '',
		]], $rows);
	}

	/**
	 * On a vehicle others were given access to, each line says who entered it, by name; an account
	 * the core could not name - one erased to a pseudonym - reads as its id. Before the note, which
	 * stays the last column.
	 */
	public function testALineSaysWhoEnteredItWhenTheCoreNamesThem(): void {
		$rows = $this->rows($this->render([
			['trip' => $this->trip(), 'missing' => [], 'late' => []],
			['trip' => $this->trip(['created_by' => 'erased:k3x9']), 'missing' => [], 'late' => []],
		], enteredBy: ['alice' => 'Alice Muster', 'erased:k3x9' => 'erased:k3x9']));

		$this->assertSame(['Alice Muster', 'erased:k3x9'], array_column($rows, 'Eingetragen von'));
		$this->assertSame(['Eingetragen von', 'Vermerk'], array_slice(array_keys($rows[0]), -2));
	}

	/**
	 * A Fahrtenbuch is judged on local calendar dates (docs/adr/0007-time-is-an-instant-plus-an-offset.md):
	 * a trip setting off at half past midnight in Berlin set off on that day, not on the UTC one
	 * before it. A journey ending on a later day says which.
	 */
	public function testATripIsDatedWhereItSetOff(): void {
		$rows = $this->rows($this->render([['trip' => $this->trip([
			'started_at' => 1774996200, // 2026-03-31 22:30 UTC
			'started_at_off' => 120,
			'ended_at' => 1775001600, // 2026-04-01 00:00 UTC
			'ended_at_off' => 120,
		]), 'missing' => [], 'late' => []]]));

		$this->assertSame('01.04.2026', $rows[0]['Datum']);
		$this->assertSame('00:30–02:00', $rows[0]['Zeit']);

		$rows = $this->rows($this->render([['trip' => $this->trip([
			'ended_at' => self::MONDAY + 86400,
		]), 'missing' => [], 'late' => []]]));

		$this->assertSame('08:00–03.03.2026 08:00', $rows[0]['Zeit']);
	}

	/**
	 * A counter in miles: Readings and distances as read, each trip's own kilometres beside them,
	 * rounded half up alone, and the factor named below the table. 450 mi are 724.2048 km and 311 mi
	 * are 500.505984 km.
	 */
	public function testACounterInMilesKeepsItsMilesAndShowsEachTripsKilometres(): void {
		$page = $this->render([
			['trip' => $this->trip(), 'missing' => [], 'late' => []],
			['trip' => $this->trip(['start_odo' => null, 'end_odo' => null, 'distance' => 311, 'category' => Trip::PRIVATE]), 'missing' => [], 'late' => []],
		], odoUnit: 'mi');
		$rows = $this->rows($page);

		$this->assertSame(['120.000', '120.450', '450', '724'], [$rows[0]['Meilenstand Beginn'], $rows[0]['Meilenstand Ende'], $rows[0]['Meilen'], $rows[0]['Kilometer']]);
		$this->assertSame(['', '', '311', '501'], [$rows[1]['Meilenstand Beginn'], $rows[1]['Meilenstand Ende'], $rows[1]['Meilen'], $rows[1]['Kilometer']]);
		$this->assertStringContainsString(
			'Der Zähler dieses Fahrzeugs zählt Meilen. Zählerstände und Strecken stehen in Meilen, wie abgelesen. '
			. 'Die Kilometer einer Fahrt sind ihre Meilen × 1,609344, kaufmännisch auf ganze Kilometer gerundet.',
			$this->text($page, '//body'),
		);
	}

	/**
	 * Numbers a conversion made were never read. Each conversion that stands is dated in the note;
	 * an undone one and a relabel are only listed. Back to kilometres, the note still says so.
	 */
	public function testNumbersAConversionMadeAreDatedAndNotCalledRead(): void {
		$trip = [['trip' => $this->trip(), 'missing' => [], 'late' => []]];
		$changes = [
			['at' => 1764932400, 'from' => 'km', 'to' => 'mi', 'converted' => true, 'stands' => false],
			['at' => 1767610800, 'from' => 'mi', 'to' => 'km', 'converted' => true, 'stands' => false],
			['at' => 1780000000, 'from' => 'km', 'to' => 'mi', 'converted' => false, 'stands' => false],
			['at' => 1799105400, 'from' => 'mi', 'to' => 'km', 'converted' => true, 'stands' => true],
		];

		$body = $this->text($this->render($trip, unitChanges: $changes), '//body');

		$this->assertStringContainsString('28.05.2026, 22:26 UTC+02:00: Einheiten geändert von km auf mi. Die Zahlen blieben, wie sie abgelesen wurden.', $body);
		$this->assertSame(
			'Die bis zum 05.01.2027, 00:30 UTC+01:00 erfassten Zählerstände und Strecken wurden dann von Meilen in Kilometer umgerechnet; sie sind nicht abgelesen.',
			$this->text($this->render($trip, unitChanges: $changes), '//section[@id="zaehler"]'),
		);
		$this->assertStringNotContainsString('wie abgelesen.', $body);
	}

	/**
	 * Under a counter in miles, every word the line uses for a counter speaks miles: what it lacks,
	 * what was derived, and what a field said before a late change.
	 */
	public function testACounterInMilesIsNamedInMilesEverywhereOnTheLine(): void {
		$rows = $this->rows($this->render([
			['trip' => $this->trip(['end_odo' => null]), 'missing' => ['end_odo'], 'late' => []],
			['trip' => $this->trip(['start_odo' => null, 'end_odo' => null, 'distance' => 20, 'reconciled' => true]), 'missing' => [], 'late' => [
				['change' => 'edited', 'at' => 1775469600, 'fields' => ['distance' => [25, 20]], 'offsets' => ['started_at_off' => 60, 'ended_at_off' => 60]],
			]],
		], odoUnit: 'mi'));

		$this->assertSame('Unvollständig, es fehlt: Meilenstand Ende', $rows[0]['Vermerk']);
		$this->assertStringStartsWith('Abgleich: Meilen aus dem Zählerstand abgeleitet, nicht abgelesen', $rows[1]['Vermerk']);
		$this->assertStringEndsWith('Vorher: Meilen 25', $rows[1]['Vermerk']);
	}

	/**
	 * A counter of engine hours is headed in hours, on the line and below the table, and has no
	 * kilometres to add: no rate turns hours into distance.
	 */
	public function testACounterOfHoursIsNamedInHoursEverywhere(): void {
		$page = $this->render([
			['trip' => $this->trip(['start_odo' => 1200, 'end_odo' => 1206]), 'missing' => [], 'late' => []],
			['trip' => $this->trip(['end_odo' => null]), 'missing' => ['end_odo'], 'late' => []],
			['trip' => $this->trip(['start_odo' => null, 'end_odo' => null, 'distance' => 3, 'reconciled' => true]), 'missing' => [], 'late' => [
				['change' => 'edited', 'at' => 1775469600, 'fields' => ['distance' => [4, 3]], 'offsets' => ['started_at_off' => 60, 'ended_at_off' => 60]],
			]],
		], odoUnit: 'h');
		$rows = $this->rows($page);

		$this->assertSame(
			['Datum', 'Zeit', 'Betriebsstundenstand Beginn', 'Betriebsstundenstand Ende', 'Betriebsstunden', 'Abfahrtsort'],
			array_slice(array_keys($rows[0]), 0, 6),
		);
		$this->assertSame(['1.200', '1.206', '6'], [$rows[0]['Betriebsstundenstand Beginn'], $rows[0]['Betriebsstundenstand Ende'], $rows[0]['Betriebsstunden']]);
		$this->assertSame('Unvollständig, es fehlt: Betriebsstundenstand Ende', $rows[1]['Vermerk']);
		$this->assertStringStartsWith('Abgleich: Betriebsstunden aus dem Zählerstand abgeleitet, nicht abgelesen', $rows[2]['Vermerk']);
		$this->assertStringEndsWith('Vorher: Betriebsstunden 4', $rows[2]['Vermerk']);
		$this->assertSame(
			'Der Zähler dieses Fahrzeugs zählt Betriebsstunden, keine Kilometer. Zählerstände und Betriebsstunden je Fahrt stehen in Stunden, wie abgelesen.',
			$this->text($page, '//section[@id="zaehler"]'),
		);
		$this->assertNotContains('Kilometer', array_keys($rows[0]));
		$this->assertStringNotContainsString('Km-Stand', $this->text($page, '//body'));
	}

	/**
	 * A counter relabelled to hours after a conversion that stands: the numbers that conversion
	 * made are not called read, in hours as in miles.
	 */
	public function testACounterOfHoursAfterAConversionDoesNotCallItsNumbersRead(): void {
		$note = $this->text($this->render([['trip' => $this->trip(), 'missing' => [], 'late' => []]], odoUnit: 'h', unitChanges: [
			['at' => 1764932400, 'from' => 'km', 'to' => 'mi', 'converted' => true, 'stands' => true],
			['at' => 1767610800, 'from' => 'mi', 'to' => 'h', 'converted' => false, 'stands' => false],
		]), '//section[@id="zaehler"]');

		$this->assertStringStartsWith('Der Zähler dieses Fahrzeugs zählt Betriebsstunden, keine Kilometer. Zählerstände und Betriebsstunden je Fahrt stehen in Stunden. Die bis zum', $note);
		$this->assertStringNotContainsString('wie abgelesen', $note);
	}

	/** A counter in kilometres needs no second column and no note. */
	public function testACounterInKilometresNeedsNoNote(): void {
		$page = $this->render([['trip' => $this->trip(), 'missing' => [], 'late' => []]]);

		$this->assertStringNotContainsString('Meilen', $this->text($page, '//body'));
	}

	/** A distance trip states its kilometres and no counter it never read. */
	public function testADistanceTripStatesItsKilometres(): void {
		$rows = $this->rows($this->render([['trip' => $this->trip([
			'start_odo' => null,
			'end_odo' => null,
			'distance' => 1234,
			'category' => Trip::PRIVATE,
		]), 'missing' => [], 'late' => []]]));

		$this->assertSame('', $rows[0]['Km-Stand Beginn']);
		$this->assertSame('', $rows[0]['Km-Stand Ende']);
		$this->assertSame('1.234', $rows[0]['Kilometer']);
		$this->assertSame('Privat', $rows[0]['Art']);
	}

	/** A commute in the words of § 9 (1) 3 Nr. 4 EStG, which the mileage claim uses too. */
	public function testACommuteIsNamedAsTheLawNamesIt(): void {
		$rows = $this->rows($this->render([['trip' => $this->trip(['category' => Trip::COMMUTE]), 'missing' => [], 'late' => []]]));

		$this->assertSame('Wohnung – erste Tätigkeitsstätte', $rows[0]['Art']);
	}

	/**
	 * A voided trip stays in the logbook, as voided (docs/architecture.md#logbook-mode) - with the day it
	 * was voided, because a line that simply ended would say nothing about when.
	 */
	public function testAVoidedTripIsListedAsVoided(): void {
		$rows = $this->rows($this->render([
			['trip' => $this->trip(['deleted_at' => 1772740800]), 'missing' => [], 'late' => []], // 2026-03-05 20:00 UTC
			['trip' => $this->trip(), 'missing' => [], 'late' => []],
		]));

		$this->assertCount(2, $rows);
		$this->assertSame('Annulliert am 05.03.2026, 21:00 UTC+01:00', $rows[0]['Vermerk']);
		$this->assertSame('Abnahme', $rows[0]['Zweck'], 'a voided line is still readable');
		$this->assertSame('', $rows[1]['Vermerk']);
	}

	/** Incomplete is a flag, and the line names what it lacks in the words of its column headers. */
	public function testAnIncompleteTripSaysWhatItLacks(): void {
		$rows = $this->rows($this->render([['trip' => $this->trip(['purpose' => null, 'partner' => null]), 'missing' => ['purpose', 'partner'], 'late' => []]]));

		$this->assertSame('Unvollständig, es fehlt: Zweck, Geschäftspartner', $rows[0]['Vermerk']);
	}

	/**
	 * A Reconciliation Trip says its kilometres were derived, not read off the counter - the honest
	 * entry an auditor is meant to find (docs/architecture.md#logbook-mode).
	 */
	public function testAReconciliationTripSaysItWasDerived(): void {
		$rows = $this->rows($this->render([['trip' => $this->trip([
			'start_odo' => null,
			'end_odo' => null,
			'distance' => 200,
			'from_label' => null,
			'to_label' => null,
			'purpose' => null,
			'partner' => null,
			'category' => Trip::PRIVATE,
			'reconciled' => true,
		]), 'missing' => [], 'late' => []]]));

		$this->assertSame('Abgleich: Kilometer aus dem Zählerstand abgeleitet, nicht abgelesen', $rows[0]['Vermerk']);
	}

	/**
	 * A late change is documented on the line it changed (docs/architecture.md#logbook-mode): when, and
	 * what each field said before, in the words of the column headers and the way the line itself
	 * writes the value. Free text is quoted, so an empty field cannot pass for one reading "leer".
	 */
	public function testALateChangeSaysWhenAndWhatEachFieldSaidBefore(): void {
		$page = $this->render([[
			'trip' => $this->trip(),
			'missing' => [],
			'late' => [
				['change' => 'edited', 'at' => 1775469600, 'fields' => [ // 2026-04-06 10:00 UTC
					'started_at' => [self::MONDAY - 86400, self::MONDAY],
					'end_odo' => [120100, 120450],
					'purpose' => ['Besuch', 'Abnahme'],
					'partner' => [null, 'Muster GmbH'],
					'category' => [Trip::PRIVATE, Trip::BUSINESS],
				], 'offsets' => ['started_at_off' => 120, 'ended_at_off' => 60]],
				['change' => 'edited', 'at' => 1775556000, 'fields' => [ // 2026-04-07 10:00 UTC
					'ended_at' => [self::MONDAY + 1800, self::MONDAY + 5400],
					'started_at_off' => [120, 60],
				], 'offsets' => ['started_at_off' => 120, 'ended_at_off' => -90]],
			],
		]]);

		$this->assertSame([
			// A time before is read with the offset in force before, not the line's own.
			'Nachträglich geändert am 06.04.2026, 12:00 UTC+02:00. Vorher: Datum 01.03.2026, 09:00; '
				. 'Km-Stand Ende 120.100; Zweck „Besuch“; Geschäftspartner leer; Art Privat',
			'Nachträglich geändert am 07.04.2026, 12:00 UTC+02:00. Vorher: Ankunft 02.03.2026, 06:00; Zeitzone Abfahrt UTC+02:00',
		], $this->notes($page));
	}

	/**
	 * A late void and a late restore are noted with the late edits. The restore says when the trip
	 * had been voided: its line reads as driven again, and the void it undid may not have been late
	 * enough to be noted itself.
	 */
	public function testALateVoidAndALateRestoreSayWhen(): void {
		$page = $this->render([[
			'trip' => $this->trip(),
			'missing' => [],
			'late' => [
				['change' => 'voided', 'at' => 1775469600, 'fields' => [ // 2026-04-06 10:00 UTC
					'deleted_at' => [null, 1775469600],
				], 'offsets' => ['started_at_off' => 60, 'ended_at_off' => 60]],
				['change' => 'restored', 'at' => 1775556000, 'fields' => [ // 2026-04-07 10:00 UTC
					'deleted_at' => [1772740800, null], // 2026-03-05 20:00 UTC
				], 'offsets' => ['started_at_off' => 60, 'ended_at_off' => 60]],
			],
		]]);

		$this->assertSame([
			'Nachträglich annulliert am 06.04.2026, 12:00 UTC+02:00',
			'Nachträglich wiederhergestellt am 07.04.2026, 12:00 UTC+02:00. Vorher: annulliert am 05.03.2026, 21:00 UTC+01:00',
		], $this->notes($page));
	}

	/** A trip the core found changed without a row says so, and when: the trail cannot vouch for it. */
	public function testATripChangedWithoutARowSaysSo(): void {
		$page = $this->render([
			['trip' => $this->trip(), 'missing' => [], 'late' => [], 'unlogged' => 1775469600], // 2026-04-06 10:00 UTC
			['trip' => $this->trip(), 'missing' => [], 'late' => [], 'unlogged' => null],
		]);

		$this->assertSame(['Geändert ohne Protokoll am 06.04.2026, 12:00 UTC+02:00', ''], array_column($this->rows($page), 'Vermerk'));
	}

	/** A line voided late says so once: the late void is the void the line already states. */
	public function testALateVoidIsNotStatedTwice(): void {
		$page = $this->render([[
			'trip' => $this->trip(['deleted_at' => 1775469600]), // 2026-04-06 10:00 UTC
			'missing' => [],
			'late' => [
				['change' => 'voided', 'at' => 1775469601, 'fields' => [
					'deleted_at' => [null, 1775469600],
				], 'offsets' => ['started_at_off' => 60, 'ended_at_off' => 60]],
			],
		]]);

		$this->assertSame(['Nachträglich annulliert am 06.04.2026, 12:00 UTC+02:00'], $this->notes($page));
	}

	/**
	 * Each note in the first line's `Vermerk`, as a line break separates them.
	 *
	 * @return list<string>
	 */
	private function notes(\DOMXPath $page): array {
		return array_map(
			static fn (\DOMNode $text): string => trim($text->textContent),
			iterator_to_array($page->query('//table/tbody/tr[1]/td[last()]/text()') ?: []),
		);
	}

	/**
	 * The periods the mode was on, stated plainly (docs/adr/0003-logbook-mode-does-not-lock-the-past.md):
	 * one that ended and one that has not. The instants are the server's and carry no offset, so
	 * they are stated in the reader's zone with the offset in force on each day.
	 */
	public function testThePeriodsTheModeWasOnAreStated(): void {
		$page = $this->render([], [
			['from' => 1770113100, 'to' => 1781427600], // 2026-02-03 10:05 UTC to 2026-06-14 09:00 UTC
			['from' => 1785578400, 'to' => null], // 2026-08-01 10:00 UTC
		]);

		$this->assertSame(
			[
				'vom 03.02.2026, 11:05 UTC+01:00 bis zum 14.06.2026, 11:00 UTC+02:00',
				'seit dem 01.08.2026, 12:00 UTC+02:00',
			],
			array_map(
				static fn (\DOMNode $li): string => trim($li->textContent),
				iterator_to_array($page->query('//section[@id="modus"]//li') ?: []),
			),
		);
	}

	/** A year the mode never reached is said to be one, rather than left to an empty list. */
	public function testAYearWithoutTheModeSaysSo(): void {
		$page = $this->render([['trip' => $this->trip(), 'missing' => [], 'late' => []]]);

		$this->assertStringContainsString('2026 nicht eingeschaltet', $this->text($page, '//section[@id="modus"]'));
		$this->assertSame(0.0, $page->evaluate('count(//section[@id="modus"]//li)'));
	}

	/** A year without a trip prints as one, not as a table with nothing under its headers. */
	public function testAnEmptyYearSaysSo(): void {
		$page = $this->render([]);

		$this->assertSame('Keine Fahrten in 2026.', $this->text($page, '//table/tbody'));
	}

	/**
	 * The footer cites the requirement the logbook claims to meet, as a link and as the address
	 * itself, because a printed link is only its text.
	 */
	public function testTheFooterCitesTheRequirement(): void {
		$page = $this->render([]);

		$this->assertStringContainsString(self::SOURCE, $this->text($page, '//footer'));
		$this->assertSame(self::SOURCE, $this->text($page, '//footer//a/@href'));
	}

	public function testThePageNamesTheVehicleAndTheYear(): void {
		$page = $this->render([]);

		$this->assertSame('Fahrtenbuch 2026', $this->text($page, '//h1'));
		$this->assertStringContainsString('B-XY 123', $this->text($page, '//header'));
		$this->assertStringContainsString('VW Caddy', $this->text($page, '//header'));
	}

	/**
	 * The title calls the vehicle by its name, as a notice does: the plate, else the display name,
	 * else make and model. The header names it by the same fields, each under its own word; a
	 * plated vehicle's display name stays off the page.
	 *
	 * @param array<string, string> $names
	 * @param array<string, string> $header
	 */
	#[DataProvider('names')]
	public function testThePageCallsTheVehicleByItsName(array $names, string $title, array $header): void {
		$page = $this->render([], [], self::SOURCE, null, $names);

		$this->assertSame($title, $this->text($page, '//title'));
		$this->assertSame($header, $this->header($page));
	}

	/** @return array<string, array{array<string, string>, string, array<string, string>}> */
	public static function names(): array {
		return [
			'plated' => [
				['plate' => 'B-XY 123', 'display_name' => 'Firmenwagen', 'manufacturer' => 'VW', 'model' => 'Caddy'],
				'Fahrtenbuch B-XY 123 2026',
				['Kennzeichen' => 'B-XY 123', 'Fahrzeug' => 'VW Caddy'],
			],
			'with a display name' => [
				['display_name' => 'Firmenwagen', 'manufacturer' => 'VW', 'model' => 'Caddy'],
				'Fahrtenbuch Firmenwagen 2026',
				['Anzeigename' => 'Firmenwagen', 'Fahrzeug' => 'VW Caddy'],
			],
			'with make and model' => [
				['manufacturer' => 'VW', 'model' => 'Caddy'],
				'Fahrtenbuch VW Caddy 2026',
				['Fahrzeug' => 'VW Caddy'],
			],
			'with none' => [
				[],
				'Fahrtenbuch Fahrzeug ohne Namen 2026',
				['Fahrzeug' => 'Fahrzeug ohne Namen'],
			],
		];
	}

	/** @return array<string, string> the header's terms and what each says */
	private function header(\DOMXPath $page): array {
		$header = [];
		foreach ($page->query('//header/dl/dt') ?: [] as $dt) {
			$header[trim($dt->textContent)] = trim((string)$dt->nextSibling?->textContent);
		}

		return $header;
	}
}
