<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Jurisdiction\De;

use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Jurisdiction\IReportRenderer;
use OCA\NextFleet\Jurisdiction\LogbookReport;
use OCA\NextFleet\Jurisdiction\PrintedPage;
use OCA\NextFleet\Notification\VehicleWords;
use OCA\NextFleet\Service\Units\Units;

/**
 * A Fahrtenbuch as the browser prints it: one line per trip, voided ones included, the periods
 * Logbook Mode was on above the table and the requirement it claims to meet below it.
 *
 * Written in German whatever the reader's language, and not marked for translation: it is a
 * document for a German tax office, and the language of the proceedings there is German (section
 * 87 AO, https://www.gesetze-im-internet.de/ao_1977/__87.html). The words are part of the layout,
 * which is the country's (docs/architecture.md#logbook-mode).
 *
 * @psalm-import-type LateChange from LogbookReport
 * @psalm-import-type CounterUnitChange from LogbookReport
 */
class FahrtenbuchRenderer implements IReportRenderer {
	/**
	 * What each column is called, and so what a missing field is called on its line - here and on
	 * the mileage claim.
	 */
	public const WORDS = [
		'plate' => 'Kennzeichen',
		'started_at' => 'Datum',
		'started_at_off' => 'Zeitzone Abfahrt',
		'ended_at' => 'Ankunft',
		'ended_at_off' => 'Zeitzone Ankunft',
		'start_odo' => 'Km-Stand Beginn',
		'end_odo' => 'Km-Stand Ende',
		'distance' => 'Kilometer',
		'from_label' => 'Abfahrtsort',
		'to_label' => 'Reiseziel',
		'purpose' => 'Zweck',
		'partner' => 'Geschäftspartner',
		'category' => 'Art',
	];

	/** WORDS for a counter in miles: a column of miles headed "Kilometer" misreads every line. */
	private const MILES = [
		'start_odo' => 'Meilenstand Beginn',
		'end_odo' => 'Meilenstand Ende',
		'distance' => 'Meilen',
	];

	/** WORDS for a counter of engine hours, as a tractor or a boat counts: none of it is kilometres. */
	private const HOURS = [
		'start_odo' => 'Betriebsstundenstand Beginn',
		'end_odo' => 'Betriebsstundenstand Ende',
		'distance' => 'Betriebsstunden',
	];

	/** The header's terms for the vehicle (`PrintedPage::vehicle()`), here and on the mileage claim. */
	public const VEHICLE = ['plate' => self::WORDS['plate'], 'display' => 'Anzeigename', 'vehicle' => 'Fahrzeug'];

	/** A vehicle with no plate, display name, make or model; the app's German word for it. */
	public const UNNAMED = 'Fahrzeug ohne Namen';

	/** The mileage claim's terms; a commute as § 9 (1) 3 Nr. 4 EStG names it. */
	private const CATEGORIES = [
		Trip::BUSINESS => 'Geschäftlich',
		Trip::PRIVATE => 'Privat',
		Trip::COMMUTE => 'Wohnung – erste Tätigkeitsstätte',
	];

	/**
	 * WORDS for a vehicle whose counter counts `$unit`.
	 *
	 * @return array<string, string>
	 */
	public static function words(string $unit): array {
		return match ($unit) {
			'mi' => self::MILES + self::WORDS,
			'h' => self::HOURS + self::WORDS,
			default => self::WORDS,
		};
	}

	/** A counter unit after "von", and after "in", in "von Kilometern in Meilen umgerechnet". */
	private const FROM = ['km' => 'Kilometern', 'mi' => 'Meilen'];
	private const INTO = ['km' => 'Kilometer', 'mi' => 'Meilen'];

	/**
	 * What both papers say about the counter below the table, or null where there is nothing to say.
	 * The tax office reads kilometres, and a counter in miles cannot be read in them, so the page
	 * keeps what was read and names the factor each trip's kilometres come from: an officer can
	 * check any line by hand. A counter of hours has no kilometres at all, and the page says so
	 * rather than leave its numbers to be read as distance. A conversion that stands made numbers
	 * nobody read, so they are not called read, and the day it made them is named.
	 *
	 * @param list<CounterUnitChange> $changes the page's (LogbookReport)
	 */
	public static function counterNote(string $unit, array $changes, \DateTimeZone $zone): ?string {
		$conversions = array_filter($changes, static fn (array $change): bool => $change['stands']);
		$notes = [];
		if ($unit === 'mi') {
			$notes[] = 'Der Zähler dieses Fahrzeugs zählt Meilen. Zählerstände und Strecken stehen in Meilen'
				. ($conversions === [] ? ', wie abgelesen.' : '.');
		}
		if ($unit === 'h') {
			$notes[] = 'Der Zähler dieses Fahrzeugs zählt Betriebsstunden, keine Kilometer. Zählerstände und Betriebsstunden je Fahrt stehen in Stunden'
				. ($conversions === [] ? ', wie abgelesen.' : '.');
		}
		// By when a trip was entered, not when it set off: that is what a conversion reached
		// (LogbookPeriods::onPage()), and the Fahrtenbuch's "Erfasst" says it for each line.
		foreach ($conversions as $change) {
			$notes[] = 'Die bis zum ' . self::stampIn($change['at'], $zone) . ' erfassten Zählerstände und Strecken wurden dann von '
				. (self::FROM[$change['from']] ?? PrintedPage::text($change['from']))
				. ' in ' . (self::INTO[$change['to']] ?? PrintedPage::text($change['to']))
				. ' umgerechnet; sie sind nicht abgelesen.';
		}
		if ($unit === 'mi') {
			$notes[] = 'Die Kilometer einer Fahrt sind ihre Meilen × ' . str_replace('.', ',', Units::factor(Units::DISTANCE, 'mi'))
				. ', kaufmännisch auf ganze Kilometer gerundet.';
		}

		return $notes === [] ? null : implode(' ', $notes);
	}

	/**
	 * Each change of the counter's unit the page states, dated; both papers print it above their
	 * table. The lines below print in today's unit: a relabel said the numbers always were in it,
	 * and a conversion is refused for a kept logbook.
	 *
	 * @param list<CounterUnitChange> $changes the page's (LogbookReport)
	 */
	public static function unitChanges(array $changes, \DateTimeZone $zone): string {
		if ($changes === []) {
			return '';
		}

		$html = '<section id="einheiten"><h2>Einheiten</h2><ul>';
		foreach ($changes as $change) {
			$html .= '<li>' . self::stampIn($change['at'], $zone) . ': Einheiten geändert von ' . PrintedPage::text($change['from'])
				. ' auf ' . PrintedPage::text($change['to']) . '. '
				. ($change['converted'] ? 'Jeder Zählerstand wurde umgerechnet.' : 'Die Zahlen blieben, wie sie abgelesen wurden.') . '</li>';
		}

		return $html . '</ul></section>';
	}

	/** The reader's time zone, which stamp() writes the server's instants in; render() sets it. */
	private \DateTimeZone $zone;

	/** What the vehicle's counter counts, which words() and kilometres() follow; render() sets it. */
	private string $unit;

	/** @var array<string, string> words() for the vehicle's counter; render() sets it. */
	private array $words;

	public function render(LogbookReport $report): string {
		$this->zone = $report->zone;
		$this->unit = $report->vehicle->getOdoUnit();
		$this->words = self::words($this->unit);
		$vehicle = $report->vehicle;

		return '<!DOCTYPE html>'
			. '<html lang="de"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<title>Fahrtenbuch ' . PrintedPage::text(VehicleWords::nameOr($vehicle, self::UNNAMED)) . ' ' . $report->year . '</title>'
			. '<style>' . PrintedPage::LOGBOOK_STYLE . '</style></head><body>'
			. '<header><h1>Fahrtenbuch ' . $report->year . '</h1><dl>'
			. PrintedPage::vehicle($vehicle, self::VEHICLE, self::UNNAMED)
			. '</dl></header>'
			. $this->periods($report)
			. self::unitChanges($report->unitChanges, $this->zone)
			. $this->table($report)
			. $this->counter($report)
			. $this->footer($report)
			. '</body></html>';
	}

	/**
	 * When the mode was on, or that it was not (docs/adr/0003-logbook-mode-does-not-lock-the-past.md).
	 * A trip outside every period was recorded without an audit trail, and the page says that too
	 * rather than leaving an auditor to infer it.
	 */
	private function periods(LogbookReport $report): string {
		$html = '<section id="modus"><h2>Fahrtenbuchmodus</h2>';
		if ($report->periods === []) {
			return $html . '<p>Der Fahrtenbuchmodus war ' . $report->year . ' nicht eingeschaltet. '
				. 'Keine Fahrt dieses Jahres ist gegen unbemerkte Änderungen gesichert.</p></section>';
		}

		$html .= '<p>Eingeschaltet – Änderungen und Annullierungen wurden protokolliert:</p><ul>';
		foreach ($report->periods as $period) {
			$html .= '<li>' . ($period['to'] === null
				? 'seit dem ' . $this->stamp($period['from'])
				: 'vom ' . $this->stamp($period['from']) . ' bis zum ' . $this->stamp($period['to']))
				. $this->plates($period['plates'] ?? []) . '</li>';
		}

		return $html . '</ul><p>Fahrten außerhalb dieser Zeiträume wurden ohne Änderungsprotokoll erfasst.</p></section>';
	}

	/**
	 * The plates a period was kept under, each from when it took over: the header names the year's
	 * plates, and only a period says which trips ran under which.
	 *
	 * @param list<array{plate: ?string, from: int}> $plates
	 */
	private function plates(array $plates): string {
		$named = [];
		foreach ($plates as $i => $plate) {
			$named[] = ($i === 0 ? '' : 'ab dem ' . $this->stamp($plate['from']) . ' ')
				. ($plate['plate'] === null || $plate['plate'] === '' ? 'ohne Kennzeichen' : PrintedPage::text($plate['plate']));
		}

		return $named === [] ? '' : ', Kennzeichen ' . implode(', ', $named);
	}

	private function table(LogbookReport $report): string {
		$columns = ['Datum', 'Zeit', $this->words['start_odo'], $this->words['end_odo'], $this->words['distance'],
			...($this->converts() ? ['Kilometer'] : []),
			self::WORDS['from_label'], self::WORDS['to_label'], self::WORDS['purpose'], self::WORDS['partner'],
			self::WORDS['category'], 'Erfasst',
			...($report->enteredBy === null ? [] : ['Eingetragen von']),
			'Vermerk'];
		$html = '<table><thead><tr>';
		foreach ($columns as $column) {
			$html .= '<th scope="col">' . $column . '</th>';
		}
		$html .= '</tr></thead><tbody>';

		if ($report->trips === []) {
			return $html . '<tr><td colspan="' . count($columns) . '">Keine Fahrten in ' . $report->year . '.</td></tr></tbody></table>';
		}

		foreach ($report->trips as $line) {
			$html .= $this->line($line['trip'], $line['missing'], $line['late'], $line['unlogged'] ?? null, $report->enteredBy);
		}

		return $html . '</tbody></table>';
	}

	/**
	 * @param list<string> $missing
	 * @param list<LateChange> $late
	 * @param ?array<string, string> $enteredBy
	 */
	private function line(Trip $trip, array $missing, array $late, ?int $unlogged, ?array $enteredBy): string {
		$started = $trip->getStartedAt() + $trip->getStartedAtOff() * 60;
		$ended = $trip->getEndedAt() + $trip->getEndedAtOff() * 60;
		$sameDay = gmdate('Y-m-d', $started) === gmdate('Y-m-d', $ended);

		$cells = [
			['', gmdate('d.m.Y', $started)],
			['', gmdate('H:i', $started) . '–' . ($sameDay ? '' : gmdate('d.m.Y ', $ended)) . gmdate('H:i', $ended)],
			['number', $this->count($trip->getStartOdo())],
			['number', $this->count($trip->getEndOdo())],
			['number', $this->count($trip->travelled())],
			...($this->converts() ? [['number', $this->count($this->kilometres($trip->travelled()))]] : []),
			['', PrintedPage::text($trip->getFromLabel())],
			['', PrintedPage::text($trip->getToLabel())],
			['', PrintedPage::text($trip->getPurpose())],
			['', PrintedPage::text($trip->getPartner())],
			['', PrintedPage::text(self::CATEGORIES[$trip->getCategory()] ?? $trip->getCategory())],
			// The server's instant, not the driver's: timeliness is the gap between the two
			// (docs/architecture.md#time). With its offset - a bare date beside `Datum` in the
			// trip's own offset can read as entered before driven.
			['', $this->stamp($trip->getCreatedAt())],
			...($enteredBy === null ? [] : [['', PrintedPage::text($enteredBy[$trip->getCreatedBy()] ?? $trip->getCreatedBy())]]),
			['note', $this->notes($trip, $missing, $late, $unlogged)],
		];

		return PrintedPage::row($trip->getDeletedAt() !== null, $cells);
	}

	/**
	 * @param list<string> $missing
	 * @param list<LateChange> $late
	 */
	private function notes(Trip $trip, array $missing, array $late, ?int $unlogged): string {
		$notes = [];
		// A void made late is noted with the late changes, and it is the one the line shows.
		$voidedLate = array_filter($late, static fn (array $change): bool => $change['change'] === 'voided'
			&& ($change['fields']['deleted_at'][1] ?? null) === $trip->getDeletedAt()) !== [];
		if ($trip->getDeletedAt() !== null && !$voidedLate) {
			$notes[] = 'Annulliert am ' . $this->stamp($trip->getDeletedAt());
		}
		if ($missing !== []) {
			$notes[] = 'Unvollständig, es fehlt: ' . PrintedPage::text(implode(', ', array_map(
				fn (string $field): string => $this->words[$field] ?? $field,
				$missing,
			)));
		}
		if ($trip->getReconciled()) {
			$notes[] = 'Abgleich: ' . $this->words['distance'] . ' aus dem Zählerstand abgeleitet, nicht abgelesen';
		}
		foreach ($late as $change) {
			$notes[] = $this->lateChange($change);
		}
		if ($unlogged !== null) {
			$notes[] = 'Geändert ohne Protokoll am ' . $this->stamp($unlogged);
		}

		return implode('<br>', $notes);
	}

	/**
	 * One change made after the lock delay: when, and what each field said before it. The line
	 * already shows what it says now. A restore says since when the trip had been voided, because the
	 * line no longer does.
	 *
	 * @param LateChange $change
	 */
	private function lateChange(array $change): string {
		$voidedAt = $change['fields']['deleted_at'][0] ?? null;
		if ($change['change'] === 'voided') {
			return 'Nachträglich annulliert am ' . $this->stamp($change['at']);
		}
		if ($change['change'] === 'restored') {
			return 'Nachträglich wiederhergestellt am ' . $this->stamp($change['at'])
				. (is_int($voidedAt) ? '. Vorher: annulliert am ' . $this->stamp($voidedAt) : '');
		}

		$before = [];
		foreach ($change['fields'] as $field => [$value]) {
			$before[] = ($this->words[$field] ?? PrintedPage::text($field)) . ' ' . $this->before($field, $value, $change['offsets']);
		}

		return 'Nachträglich geändert am ' . $this->stamp($change['at']) . '. Vorher: ' . implode('; ', $before);
	}

	/**
	 * A value as it stood before a change, written the way its column writes it. A local time is
	 * read with the offset in force before the change, which need not be the line's own.
	 *
	 * @param array{started_at_off: int, ended_at_off: int} $offsets
	 */
	private function before(string $field, mixed $value, array $offsets): string {
		if ($value === null || $value === '') {
			return 'leer';
		}

		return match ($field) {
			'started_at' => $this->local((int)$value, $offsets['started_at_off']),
			'ended_at' => $this->local((int)$value, $offsets['ended_at_off']),
			'started_at_off', 'ended_at_off' => self::offset((int)$value),
			'start_odo', 'end_odo', 'distance' => $this->count((int)$value),
			'category' => PrintedPage::text(self::CATEGORIES[$value] ?? (string)$value),
			default => match (true) {
				is_bool($value) => $value ? 'ja' : 'nein',
				is_int($value) => $this->count($value),
				default => '„' . PrintedPage::text(is_scalar($value) ? (string)$value : (string)json_encode($value)) . '“',
			},
		};
	}

	private function local(int $instant, int $offset): string {
		return gmdate('d.m.Y, H:i', $instant + $offset * 60);
	}

	private static function offset(int $minutes): string {
		return sprintf('UTC%s%02d:%02d', $minutes < 0 ? '−' : '+', intdiv(abs($minutes), 60), abs($minutes) % 60);
	}

	/** Whether the counter is read in another unit than the kilometres the tax office reads. */
	private function converts(): bool {
		return $this->unit === 'mi';
	}

	/** A trip's distance in whole kilometres, as the mileage claim values it. */
	private function kilometres(?int $distance): ?int {
		return $distance === null ? null : Units::whole($distance, Units::DISTANCE, $this->unit, 'km');
	}

	private function counter(LogbookReport $report): string {
		$note = self::counterNote($this->unit, $report->unitChanges, $this->zone);

		return $note === null ? '' : '<section id="zaehler"><p>' . $note . '</p></section>';
	}

	private function footer(LogbookReport $report): string {
		$html = '<footer>';
		if ($report->sourceUrl !== null) {
			$url = PrintedPage::text($report->sourceUrl);
			$html .= '<p>Anforderung: <a href="' . $url . '">' . $url . '</a></p>';
		}

		// docs/legal.md: said wherever the app speaks, and a printed logbook is where it matters.
		return $html . '<p>Erstellt mit NextFleet. Eine Hilfe beim Führen des Fahrtenbuchs, keine '
			. 'Zertifizierung; nicht rechtlich geprüft.</p></footer>';
	}

	/**
	 * A server instant, which carries no offset, in the reader's zone. The offset is written out:
	 * the trips beside it are in their own offsets, which need not be the reader's.
	 */
	private function stamp(int $instant): string {
		return self::stampIn($instant, $this->zone);
	}

	private static function stampIn(int $instant, \DateTimeZone $zone): string {
		$at = (new \DateTimeImmutable('@' . $instant))->setTimezone($zone);

		return $at->format('d.m.Y, H:i') . ' ' . self::offset(intdiv($at->getOffset(), 60));
	}

	private function count(?int $value): string {
		return $value === null ? '' : number_format($value, 0, ',', '.');
	}
}
