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
use OCA\NextFleet\Jurisdiction\MileageClaim;
use PHPUnit\Framework\TestCase;

/**
 * How Germany prints a mileage claim. What is valued is the core's (`MileageClaim`); that the page
 * loads nothing and escapes everything is the shared kit's. This is the layout, in German whatever
 * the reader's language: it goes to a German tax office.
 */
class MileageClaimRendererTest extends TestCase {
	/** 2026-03-02 07:00 UTC, which is 08:00 in Berlin in winter. */
	private const MONDAY = 1772434800;
	private const SOURCE = 'https://www.gesetze-im-internet.de/estg/__9.html';

	private int $nextId = 1;

	/**
	 * @param array<string, mixed> $row
	 * @return array{trip: Trip, read: ?int, distance: ?int, rate: ?int, amount: ?int}
	 */
	private function line(?int $kilometres, ?int $rate, ?int $amount, array $row = [], ?int $read = null): array {
		$id = $this->nextId++;
		$trip = Trip::fromRow($row + [
			'id' => $id,
			'uuid' => sprintf('0195e2f1-0000-4000-8000-%012d', $id),
			'vehicle_id' => 7,
			'started_at' => self::MONDAY,
			'started_at_off' => 60,
			'ended_at' => self::MONDAY + 5400,
			'ended_at_off' => 60,
			'distance' => $read ?? $kilometres,
			'from_label' => 'Berlin, Büro',
			'to_label' => 'Hamburg, Hafenstraße 1',
			'purpose' => 'Abnahme',
			'partner' => 'Muster GmbH',
			'category' => Trip::BUSINESS,
		]);

		return ['trip' => $trip, 'read' => $read ?? $kilometres, 'distance' => $kilometres, 'rate' => $rate, 'amount' => $amount];
	}

	/**
	 * @param list<array{trip: Trip, read: ?int, distance: ?int, rate: ?int, amount: ?int, missing?: list<string>, reconciled?: bool}> $lines
	 * @param array<string, string> $names the vehicle's plate, display name, make and model
	 * @param list<array{at: int, from: string, to: string, converted: bool, stands: bool}> $unitChanges
	 */
	private function render(array $lines, ?int $total, ?int $kilometres, array $names = ['plate' => 'B-XY 123', 'manufacturer' => 'VW', 'model' => 'Caddy'], string $odoUnit = 'km', array $unitChanges = []): \DOMXPath {
		$vehicle = Vehicle::fromRow(['id' => 7, 'jurisdiction' => 'de', 'odo_unit' => $odoUnit] + $names);
		$html = (new De\MileageClaimRenderer())->render(new MileageClaim($vehicle, 2026, $lines, $total, $kilometres, self::SOURCE, 'km', $unitChanges, new \DateTimeZone('Europe/Berlin')));

		$document = new \DOMDocument();
		$this->assertTrue($document->loadHTML($html, LIBXML_NOERROR));

		return new \DOMXPath($document);
	}

	/** @return list<array<string, string>> each body row's cells under the column headers */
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

	/** The sum row's non-empty cells, space-separated. */
	private static function sum(\DOMXPath $page): string {
		$cells = [];
		foreach ($page->query('//table/tfoot/tr/*') ?: [] as $cell) {
			$text = trim($cell->textContent);
			if ($text !== '') {
				$cells[] = $text;
			}
		}

		return implode(' ', $cells);
	}

	private static function text(\DOMXPath $page, string $path): string {
		return trim((string)preg_replace('/\s+/u', ' ', (string)$page->evaluate('string(' . $path . ')')));
	}

	/** A line is the trip as the tax office asks for it, then kilometres × rate = amount. */
	public function testALineIsTheTripAndWhatItIsWorth(): void {
		$page = $this->render([$this->line(120, 300, 3600)], 3600, 120);

		$this->assertSame([[
			'Datum' => '02.03.2026',
			'Abfahrtsort' => 'Berlin, Büro',
			'Reiseziel' => 'Hamburg, Hafenstraße 1',
			'Zweck' => 'Abnahme',
			'Geschäftspartner' => 'Muster GmbH',
			'Kilometer' => '120',
			'Satz je km' => '0,30 €',
			'Betrag' => '36,00 €',
		]], $this->rows($page));
		$this->assertSame('de', $page->evaluate('string(/html/@lang)'));
		$this->assertStringContainsString('B-XY 123', self::text($page, '//header'));
		$this->assertStringContainsString('VW Caddy', self::text($page, '//header'));
	}

	/**
	 * A counter in miles: each trip keeps its miles as read, and beside them the kilometres the
	 * core valued. A note names the factor, so a tax officer can check each line.
	 */
	public function testMilesAreReadAsReadAndValuedInKilometres(): void {
		$miles = ['plate' => 'B-US 1776', 'manufacturer' => 'Ford', 'model' => 'F-150'];
		$page = $this->render([$this->line(501, 300, 15030, [], 311), $this->line(null, 300, null, [], null)], 15030, 501, $miles, 'mi');
		$rows = $this->rows($page);

		$this->assertSame('311', $rows[0]['Meilen']);
		$this->assertSame('501', $rows[0]['Kilometer']);
		$this->assertSame('0,30 €', $rows[0]['Satz je km']);
		$this->assertSame('150,30 €', $rows[0]['Betrag']);
		$this->assertSame('nicht angegeben', $rows[1]['Meilen']);
		$this->assertSame('nicht angegeben', $rows[1]['Kilometer']);
		$this->assertSame('Summe 501 150,30 €', self::sum($page));
		$this->assertStringContainsString(
			'Der Zähler dieses Fahrzeugs zählt Meilen. Zählerstände und Strecken stehen in Meilen, wie abgelesen. '
			. 'Die Kilometer einer Fahrt sind ihre Meilen × 1,609344, kaufmännisch auf ganze Kilometer gerundet.',
			self::text($page, '//body'),
		);
	}

	/**
	 * Miles a conversion made from kilometres were never read: the claim dates the conversion
	 * and says so. 2027-01-04 23:30 UTC is already 5 January in Berlin, where the reader is.
	 */
	public function testMilesAConversionMadeAreDatedAndNotCalledRead(): void {
		$body = self::text($this->render([$this->line(501, 300, 15030, [], 311)], 15030, 501, odoUnit: 'mi', unitChanges: [
			['at' => 1799105400, 'from' => 'km', 'to' => 'mi', 'converted' => true, 'stands' => true],
		]), '//body');

		$this->assertStringContainsString('05.01.2027, 00:30 UTC+01:00: Einheiten geändert von km auf mi. Jeder Zählerstand wurde umgerechnet.', $body);
		$this->assertStringContainsString(
			'Der Zähler dieses Fahrzeugs zählt Meilen. Zählerstände und Strecken stehen in Meilen. '
			. 'Die bis zum 05.01.2027, 00:30 UTC+01:00 erfassten Zählerstände und Strecken wurden dann von Kilometern in Meilen umgerechnet; sie sind nicht abgelesen. '
			. 'Die Kilometer einer Fahrt sind ihre Meilen × 1,609344',
			$body,
		);
	}

	/** A derived trip on a counter in miles was worked out from what the counter read: miles. */
	public function testADerivedTripInMilesSaysItCameFromTheMiles(): void {
		$derived = $this->line(16, 300, 480, [], 10) + ['missing' => [], 'reconciled' => true];
		$body = self::text($this->render([$derived], null, null, odoUnit: 'mi'), '//body');

		$this->assertStringContainsString('1 Fahrt ist abgeleitet: aus dem Meilenstand erschlossen', $body);
		$this->assertStringNotContainsString('Kilometerstand', $body);
	}

	/** A counter in kilometres needs no second column and no note. */
	public function testKilometresNeedNoNote(): void {
		$page = $this->render([$this->line(120, 300, 3600)], 3600, 120);

		$this->assertArrayNotHasKey('Meilen', $this->rows($page)[0]);
		$this->assertStringNotContainsString('Meilen', self::text($page, '//body'));
	}

	public function testTheSumIsTheTotalOfWhatWasValued(): void {
		$page = $this->render([$this->line(1234, 300, 37020), $this->line(10, 305, 305)], 37325, 1244);

		$this->assertSame('Summe 1.244 373,25 €', self::sum($page));
		$this->assertSame('0,305 €', $this->rows($page)[1]['Satz je km']);
	}

	/**
	 * A trip the table has no rate for, or whose kilometres nobody stated, says so, and the page
	 * says the sum leaves it out: a reader must not take the sum for the year's.
	 */
	public function testWhatWasNotValuedSaysSoAndIsCountedOut(): void {
		$page = $this->render([$this->line(120, null, null), $this->line(null, 300, null), $this->line(40, 300, 1200)], 1200, 40);
		$rows = $this->rows($page);

		$this->assertSame('nicht angegeben', $rows[0]['Satz je km']);
		$this->assertSame('nicht angegeben', $rows[0]['Betrag']);
		$this->assertSame('nicht angegeben', $rows[1]['Kilometer']);
		$this->assertSame('nicht angegeben', $rows[1]['Betrag']);
		$this->assertStringContainsString('2 Fahrten ohne Betrag sind in der Summe nicht enthalten', self::text($page, '//body'));
	}

	/**
	 * A line the Finanzamt would not accept is printed, its amount in brackets with the reason
	 * beneath, and the page says why the sum leaves it out. Every missing field is named, the plate
	 * and the counters too, which have no column here. A Reconciliation Trip reads as derived even
	 * when it lacks a field: completing it would not make it count.
	 */
	public function testWhatTheFinanzamtWouldNotAcceptIsMarkedAndCountedOut(): void {
		$incomplete = $this->line(40, 300, 1200, ['partner' => null]) + ['missing' => ['plate', 'partner'], 'reconciled' => false];
		$derived = $this->line(10, 300, 300, ['partner' => null]) + ['missing' => ['partner'], 'reconciled' => true];
		$page = $this->render([$this->line(120, 300, 3600), $incomplete, $derived], 3600, 120);
		$rows = $this->rows($page);
		$body = self::text($page, '//body');

		$this->assertSame('(12,00 €) fehlt: Kennzeichen, Geschäftspartner', $rows[1]['Betrag']);
		$this->assertSame('(3,00 €) abgeleitet', $rows[2]['Betrag']);
		$this->assertSame('Summe 120 36,00 €', self::sum($page));
		$this->assertStringContainsString('Beträge in Klammern sind in der Summe nicht enthalten.', $body);
		$this->assertStringContainsString('Einer Fahrt fehlen Angaben, die das Finanzamt für eine geschäftliche Fahrt verlangt', $body);
		$this->assertStringContainsString('Ergänzt zählt sie mit.', $body);
		$this->assertStringContainsString('1 Fahrt ist abgeleitet', $body);
		$this->assertStringContainsString('Als geschäftliche Fahrt belegt das nichts.', $body);
		$this->assertStringNotContainsString('ohne Betrag', $body);
	}

	public function testNoBracketsNoteWithoutABracketedAmount(): void {
		$incomplete = $this->line(null, 300, null, ['partner' => null]) + ['missing' => ['partner'], 'reconciled' => false];
		$page = $this->render([$incomplete], null, null);

		$this->assertSame('nicht angegeben fehlt: Geschäftspartner', $this->rows($page)[0]['Betrag']);
		$this->assertStringNotContainsString('Klammern', self::text($page, '//body'));
	}

	/** Nothing valued is no sum, not 0,00 €. */
	public function testNoTotalIsNotAZeroTotal(): void {
		$page = $this->render([$this->line(120, null, null)], null, null);

		$this->assertSame('Summe nicht angegeben', self::sum($page));
	}

	public function testAYearWithoutBusinessTripsSaysSo(): void {
		$page = $this->render([], null, null);

		$this->assertSame('Keine geschäftlichen Fahrten in 2026, die Sie eingetragen haben.', self::text($page, '//table/tbody/tr'));
	}

	/** The heading uses the category's own word, as the logbook's `Art` column does. */
	public function testTheHeadingNamesTheBusinessTripsAndTheYear(): void {
		$page = $this->render([], null, null);

		$this->assertSame('Fahrtkosten für geschäftliche Fahrten 2026', self::text($page, '//h1'));
	}

	/**
	 * The claim lists only the reader's trips, and says so: on a shared car the logbook holds more,
	 * and a reader comparing the two must not think trips went missing.
	 */
	public function testItSaysTheTripsAreTheReadersOwn(): void {
		$page = $this->render([$this->line(120, 300, 3600)], 3600, 120);

		$this->assertStringContainsString('Nur Fahrten, die Sie eingetragen haben.', self::text($page, '//header'));
	}

	/**
	 * Commutes are not on it, and the page says so, since a reader who kept them in the logbook
	 * would otherwise look for them. The rate is cited, and the page claims no legal standing.
	 */
	public function testItSaysWhatItLeavesOutAndWhereTheRateIsWritten(): void {
		$page = $this->render([$this->line(120, 300, 3600)], 3600, 120);
		$body = self::text($page, '//body');

		$this->assertStringContainsString('Wohnung und erster Tätigkeitsstätte', $body);
		$this->assertStringContainsString('Die Kilometerpauschale gilt nur für Fahrzeuge, die nicht zum Betriebsvermögen gehören.', $body);
		$this->assertSame(self::SOURCE, $page->evaluate('string(//footer//a/@href)'));
		$this->assertStringContainsString('nicht rechtlich geprüft', self::text($page, '//footer'));
	}

	/**
	 * Called by its name as the Fahrtenbuch calls it (FahrtenbuchRendererTest has every case): a
	 * vehicle without a plate is called by its display name, under its own word.
	 */
	public function testAVehicleWithoutAPlateIsCalledByItsName(): void {
		$page = $this->render([], 0, 0, ['display_name' => 'Firmenwagen', 'manufacturer' => 'VW', 'model' => 'Caddy']);

		$this->assertSame('Fahrtkosten Firmenwagen 2026', self::text($page, '//title'));
		$header = array_map(static fn (\DOMNode $node): string => $node->textContent, iterator_to_array($page->query('//header/dl/*') ?: []));
		$this->assertSame(['Anzeigename', 'Firmenwagen', 'Fahrzeug', 'VW Caddy'], $header);
	}
}
