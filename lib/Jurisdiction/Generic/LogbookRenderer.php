<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Jurisdiction\Generic;

use OCA\NextFleet\Db\Trip;
use OCA\NextFleet\Jurisdiction\IReportRenderer;
use OCA\NextFleet\Jurisdiction\Jurisdictions;
use OCA\NextFleet\Jurisdiction\LogbookReport;
use OCA\NextFleet\Jurisdiction\PrintedPage;
use OCA\NextFleet\Notification\VehicleWords;
use OCP\IL10N;

/**
 * A plain trip listing for a country nobody has written: what was entered, and no requirement
 * laid over it, because stating one would be inventing that country's law.
 *
 * In the reader's language, unlike the Fahrtenbuch: no authority is named, so none sets the
 * language (docs/ui.md#languages).
 */
class LogbookRenderer implements IReportRenderer {
	public function __construct(
		private IL10N $l,
	) {
	}

	public function render(LogbookReport $report): string {
		$vehicle = $report->vehicle;

		return '<!DOCTYPE html>'
			. '<html lang="' . PrintedPage::text($this->l->getLanguageCode()) . '"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			// TRANSLATORS: the printed logbook's title: %1$s is the vehicle's plate or name, %2$s the year
			. '<title>' . PrintedPage::text($this->l->t('Logbook %1$s %2$s', [VehicleWords::name($this->l, $vehicle), (string)$report->year])) . '</title>'
			. '<style>' . PrintedPage::LOGBOOK_STYLE . '</style></head><body>'
			. '<header><h1>' . PrintedPage::text($this->l->t('Logbook %1$s', [(string)$report->year])) . '</h1><dl>'
			. PrintedPage::vehicle($vehicle, [
				'plate' => $this->l->t('Plate'),
				'display' => $this->l->t('Display name'),
				'vehicle' => $this->l->t('Vehicle'),
			], $this->l->t('Unnamed vehicle'))
			. '</dl></header>'
			. $this->split($report)
			. $this->units($report)
			. $this->table($report)
			// docs/legal.md, as on the Fahrtenbuch.
			. '<footer><p>' . PrintedPage::text($this->l->t('Made with NextFleet. An aid for keeping a logbook, not a certification.'))
			. ' ' . PrintedPage::text($this->l->t('Not reviewed by a lawyer.')) . '</p></footer>'
			. '</body></html>';
	}

	/**
	 * The distance per category over the year. A voided trip drove nothing. A trip whose distance is
	 * not stated adds nothing and is counted aloud, so the sum does not pass for the whole; a
	 * category with only such trips is not stated rather than zero.
	 */
	private function split(LogbookReport $report): string {
		/** @var array<string, ?int> $sums */
		$sums = [Trip::BUSINESS => null, Trip::PRIVATE => null, Trip::COMMUTE => null];
		$trips = [Trip::BUSINESS => 0, Trip::PRIVATE => 0, Trip::COMMUTE => 0];
		$unstated = 0;
		foreach ($report->trips as ['trip' => $trip]) {
			$category = $trip->getCategory();
			if ($trip->getDeletedAt() !== null || !isset($trips[$category])) {
				continue;
			}
			$trips[$category]++;
			if ($trip->travelled() === null) {
				$unstated++;
			} else {
				$sums[$category] = ($sums[$category] ?? 0) + $trip->travelled();
			}
		}

		// TRANSLATORS: a heading over the trips' sums per category; %1$s is the counter's unit, as "Miles"
		$html = '<section id="split"><h2>' . PrintedPage::text($this->l->t('%1$s by category', [$this->unit($report)])) . '</h2><dl>';
		foreach ($sums as $category => $sum) {
			$sum ??= $trips[$category] === 0 ? 0 : null;
			$html .= '<dt>' . PrintedPage::text($this->category($category)) . '</dt><dd>'
				. ($sum === null ? PrintedPage::text($this->l->t('Not stated')) : $this->count($sum)) . '</dd>';
		}
		$html .= '</dl>';
		if ($unstated > 0) {
			$html .= '<p>' . PrintedPage::text($this->l->t('Trips with no distance stated, not counted above: %1$s', [(string)$unstated])) . '</p>';
		}

		return $html . '</section>';
	}

	/**
	 * Each change of the counter's unit the page states (LogbookReport), dated as a void is. The
	 * trips print in today's unit.
	 */
	private function units(LogbookReport $report): string {
		if ($report->unitChanges === []) {
			return '';
		}

		$html = '<section id="units"><h2>' . PrintedPage::text($this->l->t('Units')) . '</h2><ul>';
		foreach ($report->unitChanges as $change) {
			$at = \DateTime::createFromImmutable((new \DateTimeImmutable('@' . $change['at']))->setTimezone($report->zone));
			$html .= '<li>' . PrintedPage::text($this->date($at) . ', ' . $this->time($at) . ' UTC' . $at->format('P') . ': '
				// TRANSLATORS: a dated line on the printed logbook; %1$s and %2$s are counter units, as "km" and "mi"
				. $this->l->t('Units changed from %1$s to %2$s.', [$change['from'], $change['to']]) . ' '
				. ($change['converted'] ? $this->l->t('Each reading was converted.') : $this->l->t('The numbers stayed as they were read.'))) . '</li>';
		}

		return $html . '</ul></section>';
	}

	/** What the vehicle's counter counts, as a column heads it: a trip's distance is in the same unit. */
	private function unit(LogbookReport $report): string {
		return match ($report->vehicle->getOdoUnit()) {
			'h' => $this->l->t('Hours'),
			'mi' => $this->l->t('Miles'),
			default => $this->l->t('Kilometres'),
		};
	}

	private function table(LogbookReport $report): string {
		$columns = [$this->l->t('Date'), $this->l->t('Time'),
			// TRANSLATORS: where a trip set off
			$this->l->t('From'),
			// TRANSLATORS: where a trip went
			$this->l->t('To'),
			$this->l->t('Purpose'), $this->l->t('Odometer start'), $this->l->t('Odometer end'),
			$this->unit($report),
			$this->l->t('Category'),
			...($report->enteredBy === null ? [] : [$this->l->t('Entered by')]),
			$this->l->t('Note')];
		$html = '<table><thead><tr>';
		foreach ($columns as $column) {
			$html .= '<th scope="col">' . PrintedPage::text($column) . '</th>';
		}
		$html .= '</tr></thead><tbody>';

		if ($report->trips === []) {
			return $html . '<tr><td colspan="' . count($columns) . '">'
				. PrintedPage::text($this->l->t('No trips in %1$s.', [(string)$report->year])) . '</td></tr></tbody></table>';
		}

		foreach ($report->trips as $line) {
			$html .= $this->line($line['trip'], $report->enteredBy, $report->zone);
		}

		return $html . '</tbody></table>';
	}

	/** @param ?array<string, string> $enteredBy */
	private function line(Trip $trip, ?array $enteredBy, \DateTimeZone $zone): string {
		$started = $this->local($trip->getStartedAt(), $trip->getStartedAtOff());
		$ended = $this->local($trip->getEndedAt(), $trip->getEndedAtOff());
		$sameDay = $this->date($started) === $this->date($ended);

		$cells = [
			['', PrintedPage::text($this->date($started))],
			['', PrintedPage::text($this->time($started) . '–' . ($sameDay ? '' : $this->date($ended) . ' ') . $this->time($ended))],
			['', PrintedPage::text($trip->getFromLabel())],
			['', PrintedPage::text($trip->getToLabel())],
			['', PrintedPage::text($trip->getPurpose())],
			['number', $this->count($trip->getStartOdo())],
			['number', $this->count($trip->getEndOdo())],
			['number', $this->count($trip->travelled())],
			['', PrintedPage::text($this->category($trip->getCategory()))],
			...($enteredBy === null ? [] : [['', PrintedPage::text($enteredBy[$trip->getCreatedBy()] ?? $trip->getCreatedBy())]]),
			['note', $this->notes($trip, $zone)],
		];

		return PrintedPage::row($trip->getDeletedAt() !== null, $cells);
	}

	private function notes(Trip $trip, \DateTimeZone $zone): string {
		$notes = [];
		if ($trip->getDeletedAt() !== null) {
			// The server's instant carries no offset: the reader's zone, and its offset said, since
			// the trip's own times are in the trip's offsets.
			$at = \DateTime::createFromImmutable((new \DateTimeImmutable('@' . $trip->getDeletedAt()))->setTimezone($zone));
			// TRANSLATORS: %1$s is a date, %2$s a time, %3$s its offset from UTC, as "UTC+01:00"
			$notes[] = $this->l->t('Voided on %1$s, %2$s %3$s', [$this->date($at), $this->time($at), 'UTC' . $at->format('P')]);
		}
		if ($trip->getReconciled()) {
			$notes[] = $this->l->t('Distance derived from the odometer, not read off it');
		}

		return implode('<br>', array_map(PrintedPage::text(...), $notes));
	}

	private function category(string $category): string {
		return match ($category) {
			Trip::BUSINESS => $this->l->t('Business'),
			Trip::PRIVATE => $this->l->t('Private'),
			Trip::COMMUTE => $this->l->t('Commute'),
			default => $category,
		};
	}

	/** Nextcloud's formatter reads a mutable `DateTime` in its own zone, and nothing else as one. */
	private function local(int $at, int $off): \DateTime {
		return \DateTime::createFromImmutable(Jurisdictions::localTime($at, $off));
	}

	private function date(\DateTime $at): string {
		return (string)$this->l->l('date', $at, ['width' => 'medium']);
	}

	private function time(\DateTime $at): string {
		return (string)$this->l->l('time', $at, ['width' => 'short']);
	}

	/**
	 * Ungrouped: `IL10N` formats dates and no numbers, and plain digits read the same in every
	 * locale, where `1.234` does not (docs/ui.md#languages).
	 */
	private function count(?int $value): string {
		return $value === null ? '' : (string)$value;
	}
}
