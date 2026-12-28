<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Command;

use OCA\NextFleet\Db\Budget;
use OCA\NextFleet\Db\Outage;
use OCA\NextFleet\Db\Vehicle;
use OCA\NextFleet\Notification\VehicleWords;
use OCA\NextFleet\Service\Account\GrantService;
use OCA\NextFleet\Service\Entries\BookingService;
use OCA\NextFleet\Service\Entries\DocumentService;
use OCA\NextFleet\Service\Entries\EnergyService;
use OCA\NextFleet\Service\Entries\ExpenseService;
use OCA\NextFleet\Service\Entries\MaintenanceService;
use OCA\NextFleet\Service\Entries\OdometerService;
use OCA\NextFleet\Service\Entries\OutageService;
use OCA\NextFleet\Service\Entries\TripService;
use OCA\NextFleet\Service\Entries\VehicleService;
use OCA\NextFleet\Service\Pool\BudgetService;
use OCA\NextFleet\Service\Pool\CostCentreService;
use OCA\NextFleet\Service\Reminders\BudgetWarnings;
use OCA\NextFleet\Service\Reminders\RecipientService;
use OCA\NextFleet\Service\Reminders\ReminderService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The demo fleet of docs/development.md#testing: what E2E runs against, what the app store's
 * screenshots show, and what there is to click on a fresh install.
 *
 * It writes through the services the sheet writes through, so a fleet it cannot produce is a
 * fleet the app cannot hold - and the odometer rules decide the flags here as they do anywhere
 * else.
 *
 * @psalm-type Paper = array{kind: string, name: string, says: string, belongs_to?: string}
 * @psalm-type Handover = array{out: int, in: int, purpose: string}
 * @psalm-type OutOfUse = array{days: int, until?: int, back_in_days?: int, status: string, workshop?: string, note?: string}
 * @psalm-type Seeded = array{vehicle: array<string, mixed>, outages?: list<OutOfUse>, disposed?: int, readings: list<array<string, int|string>>, fill?: array<string, mixed>, energy?: list<array<string, mixed>>, maintenance?: list<array<string, mixed>>, expenses?: list<array<string, mixed>>, trips?: list<array<string, mixed>>, papers?: list<Paper>, reminders?: list<array<string, mixed>>, handover?: Handover}
 */
class SeedCommand extends Command {
	/**
	 * Where the demo fleet is registered. Real enough to screenshot, distinctive enough that a
	 * re-run recognises its own rows - and not the `E2E-` the Playwright specs clear out
	 * (tests/e2e/app.js), so the two can share an instance.
	 */
	private const DISTRICT = 'NF-';

	/**
	 * Two years of readings and one of costs before the moment it runs, so the demo is never
	 * dated. A reading is days back plus either the counter as it was read or the distance driven
	 * since the one before it - which is what makes half of them `derived`. `disposed` counts back
	 * the same way, and is a day rather than an instant.
	 *
	 * A cost row is days back plus what the sheet would post; a fill-up adds what it leaves out
	 * to self::FILL. Every counter a cost row reads sits between the Readings around it, so the
	 * only flags are the ones the comments promise.
	 *
	 * A reminder is days or months ahead instead, since what a reminder is worth is that it has
	 * not fallen due yet. Its interval is the template's, never written down here.
	 *
	 * An outage counts its start and its end, `until`, back like a reading, the oldest first; one
	 * without an end is the vehicle's Status. The day it is expected back is ahead.
	 *
	 * @var list<Seeded>
	 */
	private const FLEET = [
		[
			'vehicle' => [
				'plate' => self::DISTRICT . 'DE 100',
				'display_name' => 'Außendienst Stuttgart',
				'manufacturer' => 'Volkswagen',
				'model' => 'Passat Variant',
				'vehicle_type' => 'car',
				'eu_category' => 'M1',
				'body_type' => 'AC',
				'engine' => 'diesel',
				'energy_types' => ['diesel'],
				'tank_ml' => 66000,
				'first_reg' => '2019-03-14',
				'vin' => 'WVWZZZ3CZKE000100',
				'odo_unit' => 'km',
				'purchase_price' => 2850000,
				'residual_est' => 2200000,
				'currency' => 'EUR',
				'jurisdiction' => self::HOME_COUNTRY,
				'lifecycle' => 'active',
				// The car one driver uses for their field work: their bookings need no answer,
				// whatever the owner's default for the pool says.
				'booking_approval_rule' => Vehicle::APPROVAL_NEVER,
			],
			// A reading below the one derived before it, so the derived row is the one in question
			// and the number somebody read stands (rule 6). The last three fall inside the 45 days
			// before the run and span more than 30, which is the pace the oil change below is
			// estimated from (rule 5) - and still is 45 days later, when the first of them leaves
			// the 90-day window and the two left are 25 days apart.
			'readings' => [
				['days' => 730, 'value' => 84210],
				['days' => 640, 'value' => 88900],
				['days' => 545, 'distance' => 5100],
				['days' => 450, 'distance' => 4800],
				['days' => 360, 'value' => 101250],
				['days' => 270, 'distance' => 3900],
				['days' => 180, 'value' => 108400],
				['days' => 90, 'distance' => 4100],
				['days' => 45, 'value' => 111600],
				['days' => 30, 'value' => 111900],
				['days' => 5, 'value' => 112180],
			],
			// One partial, summed into the segment it falls in, and one after a fill-up nobody
			// recorded, whose segment yields no number (docs/architecture.md#numbers-consumption-cost-emissions).
			'energy' => [
				['days' => 350, 'odo' => 101700, 'amount' => 45200, 'total' => 7639, 'station' => 'Aral Hauptstraße'],
				['days' => 335, 'odo' => 102300, 'amount' => 18000, 'total' => 3060, 'station' => 'Shell Ringstraße', 'full_tank' => false],
				['days' => 320, 'odo' => 103000, 'amount' => 60500, 'total' => 10346, 'station' => 'Aral Hauptstraße'],
				['days' => 300, 'odo' => 104000, 'amount' => 41000, 'total' => 7011, 'station' => 'Aral Hauptstraße', 'missed_previous' => true],
				['days' => 280, 'odo' => 104900, 'amount' => 53100, 'total' => 9133, 'station' => 'Shell Ringstraße'],
				['days' => 250, 'odo' => 105800, 'amount' => 52200, 'total' => 8874, 'station' => 'Aral Hauptstraße'],
				['days' => 225, 'odo' => 106700, 'amount' => 54000, 'total' => 9234, 'station' => 'Aral Hauptstraße'],
				['days' => 200, 'odo' => 107600, 'amount' => 51300, 'total' => 8618, 'station' => 'Shell Ringstraße'],
				['days' => 175, 'odo' => 108500, 'amount' => 53100, 'total' => 9027, 'station' => 'Aral Hauptstraße'],
				['days' => 150, 'odo' => 109400, 'amount' => 52200, 'total' => 8770, 'station' => 'Aral Hauptstraße'],
				['days' => 125, 'odo' => 110300, 'amount' => 53900, 'total' => 9163, 'station' => 'Shell Ringstraße'],
				['days' => 100, 'odo' => 111100, 'amount' => 46400, 'total' => 7888, 'station' => 'Aral Hauptstraße'],
				// The newest month has a bar too (SeedTest, Statistics).
				['days' => 20, 'odo' => 112050, 'amount' => 57000, 'total' => 9690, 'station' => 'Aral Hauptstraße'],
			],
			'maintenance' => [
				['days' => 240, 'type' => 'service', 'title' => 'Oil change and inspection', 'vendor' => 'Autohaus Becker', 'cost' => 38950, 'vat_rate' => 1900, 'odo' => 106100],
				['days' => 160, 'type' => 'tyres', 'title' => 'Winter tyres fitted', 'vendor' => 'Reifen Müller', 'cost' => 8900, 'vat_rate' => 1900],
				['days' => 45, 'type' => 'inspection', 'title' => 'HU/AU', 'vendor' => 'Prüfstelle Lindner', 'cost' => 14700, 'vat_rate' => 1900],
			],
			// Insurance, tax and the fine carry no VAT and state 0, as the sheet prefills them. Nobody
			// stated the toll's rate, so the net figure counts it gross and says so.
			'expenses' => [
				['days' => 340, 'category' => 'insurance', 'amount' => 68400, 'vat_rate' => 0, 'notes' => 'Liability and partial cover'],
				['days' => 330, 'category' => 'tax', 'amount' => 21400, 'vat_rate' => 0],
				['days' => 200, 'category' => 'parking', 'amount' => 1850, 'vat_rate' => 1900],
				['days' => 140, 'category' => 'toll', 'amount' => 1150, 'notes' => 'Brenner motorway'],
				['days' => 60, 'category' => 'fine', 'amount' => 3000, 'vat_rate' => 0, 'notes' => '11 km/h too fast'],
			],
			// One business trip for the mileage claim to value and one private trip it leaves out.
			// The first sets off where the fill-up left the counter and the second where the first
			// ended, so the logbook shows no Gap (lib/Service/Figures/Gaps.php).
			'trips' => [
				['days' => 12, 'minutes' => 75, 'start_odo' => 112050, 'end_odo' => 112140, 'category' => 'business', 'from_label' => 'Stuttgart, Büro', 'to_label' => 'Pforzheim, Müller Maschinenbau', 'purpose' => 'Kundentermin', 'partner' => 'Müller Maschinenbau GmbH'],
				['days' => 8, 'minutes' => 30, 'start_odo' => 112140, 'end_odo' => 112165, 'category' => 'private', 'from_label' => 'Stuttgart, Büro', 'to_label' => 'Stuttgart, Wochenmarkt', 'purpose' => 'Einkauf'],
			],
			// Files in the seeding account's own Files, as the picker would have found them.
			// `belongs_to` names a maintenance record by title, so its row has a paperclip.
			'papers' => [
				['kind' => 'registration', 'name' => 'Fahrzeugschein NF-DE 100.svg', 'says' => 'Zulassungsbescheinigung Teil I'],
				['kind' => 'receipt', 'name' => 'Rechnung HU-AU NF-DE 100.svg', 'says' => 'Rechnung HU/AU', 'belongs_to' => 'HU/AU'],
			],
			// 720 km ahead of the newest Reading, so it stands inside the template's lead: the
			// banner shows it warned, with the day the pace above reaches it, and the maintenance
			// sheet has an open reminder to close.
			'reminders' => [
				['template_key' => 'oil_change', 'mode' => 'odo', 'due_odo' => 112900],
			],
			// The breakdown that led to the service above: two outages, end to start.
			'outages' => [
				['days' => 243, 'until' => 241, 'status' => Outage::DEFECTIVE, 'note' => 'Loses oil'],
				['days' => 241, 'until' => 240, 'status' => Outage::WORKSHOP, 'workshop' => 'Autohaus Becker'],
			],
		],
		[
			'vehicle' => [
				'plate' => self::DISTRICT . 'PH 200',
				'display_name' => 'Poolwagen Geschäftsleitung',
				'manufacturer' => 'Volvo',
				'model' => 'XC60 Recharge',
				'vehicle_type' => 'car',
				'eu_category' => 'M1',
				'body_type' => 'AF',
				'engine' => 'hybrid',
				'energy_types' => ['petrol', 'electric'],
				'tank_ml' => 60000,
				'battery_wh' => 18800,
				'first_reg' => '2022-06-01',
				'vin' => 'YV1UZK5V9N1000200',
				'odo_unit' => 'km',
				'purchase_price' => 4990000,
				'currency' => 'EUR',
				'jurisdiction' => self::HOME_COUNTRY,
				'lifecycle' => 'active',
				'notes' => 'Cluster replaced under warranty; the counter starts over.',
				// The pool car: its drivers see what it used, not what it cost, and wait for the
				// owner's answer before they have it, as the owner's default says (self::POOL).
				'costs_shared' => false,
			],
			// A counter that goes backwards because the instrument cluster was swapped: the row
			// is kept and flagged, and the timeline asks about it (rule 3). The swap and a reading
			// of the new counter after it are more than a year back, so the header's default
			// period starts on the new counter and has a distance to divide by: an unanswered swap
			// inside it would leave the period no distance at all.
			'readings' => [
				['days' => 700, 'value' => 18400],
				['days' => 600, 'value' => 24950],
				['days' => 510, 'distance' => 3200],
				['days' => 450, 'value' => 31020],
				['days' => 390, 'value' => 9800],
				['days' => 375, 'value' => 10300],
				['days' => 300, 'value' => 12400],
				['days' => 210, 'distance' => 3600],
				['days' => 120, 'value' => 19700],
				['days' => 30, 'value' => 23100],
				['days' => 5, 'distance' => 640],
			],
			// Both energies, so the header has two figures and never a blended one. Charges come
			// in pairs a day or two apart, each pair a segment; the charge between pairs has no
			// counter, as a charge at home usually has not, and closes no segment.
			'energy' => [
				['days' => 298, 'energy' => 'electric', 'odo' => 12480, 'amount' => 15600, 'total' => 499, 'location_kind' => 'home'],
				['days' => 296, 'energy' => 'electric', 'odo' => 12590, 'amount' => 14300, 'total' => 458, 'location_kind' => 'home'],
				['days' => 290, 'energy' => 'petrol', 'odo' => 12800, 'amount' => 38000, 'total' => 6650, 'station' => 'Esso Leopoldstraße'],
				['days' => 284, 'energy' => 'electric', 'amount' => 16200, 'total' => 518, 'location_kind' => 'home'],
				['days' => 270, 'energy' => 'electric', 'odo' => 13600, 'amount' => 12800, 'total' => 704, 'location_kind' => 'public', 'station' => 'EnBW Marienplatz'],
				['days' => 268, 'energy' => 'electric', 'odo' => 13700, 'amount' => 14200, 'total' => 966, 'location_kind' => 'public', 'is_dc' => true, 'station' => 'Ionity Irschenberg'],
				['days' => 262, 'energy' => 'petrol', 'odo' => 13900, 'amount' => 46000, 'total' => 8050, 'station' => 'Esso Leopoldstraße'],
				['days' => 250, 'energy' => 'electric', 'amount' => 16000, 'total' => 512, 'location_kind' => 'home'],
				['days' => 230, 'energy' => 'petrol', 'odo' => 15200, 'amount' => 20000, 'total' => 3560, 'station' => 'Aral Kreuzstraße', 'full_tank' => false],
				['days' => 222, 'energy' => 'electric', 'odo' => 15500, 'amount' => 15800, 'total' => 506, 'location_kind' => 'home'],
				['days' => 220, 'energy' => 'electric', 'odo' => 15620, 'amount' => 16400, 'total' => 525, 'location_kind' => 'home'],
				['days' => 200, 'energy' => 'petrol', 'odo' => 16400, 'amount' => 40000, 'total' => 7000, 'station' => 'Esso Leopoldstraße'],
				['days' => 185, 'energy' => 'electric', 'amount' => 18000, 'total' => 1224, 'location_kind' => 'public', 'is_dc' => true, 'station' => 'Ionity Irschenberg'],
				['days' => 160, 'energy' => 'electric', 'odo' => 17800, 'amount' => 15000, 'total' => 480, 'location_kind' => 'home'],
				['days' => 158, 'energy' => 'electric', 'odo' => 17900, 'amount' => 13600, 'total' => 435, 'location_kind' => 'home'],
				['days' => 150, 'energy' => 'petrol', 'odo' => 18200, 'amount' => 47000, 'total' => 8225, 'station' => 'Esso Leopoldstraße'],
				['days' => 95, 'energy' => 'petrol', 'odo' => 20000, 'amount' => 50000, 'total' => 8800, 'station' => 'Esso Leopoldstraße'],
				['days' => 60, 'energy' => 'electric', 'amount' => 15500, 'total' => 496, 'location_kind' => 'home'],
				['days' => 45, 'energy' => 'electric', 'odo' => 21900, 'amount' => 15200, 'total' => 486, 'location_kind' => 'home'],
				['days' => 43, 'energy' => 'electric', 'odo' => 22000, 'amount' => 14000, 'total' => 448, 'location_kind' => 'home'],
			],
			'maintenance' => [
				['days' => 175, 'type' => 'service', 'title' => 'Annual service', 'vendor' => 'Volvo Car Center', 'cost' => 42000, 'vat_rate' => 1900, 'odo' => 17200],
			],
			'expenses' => [
				['days' => 320, 'category' => 'insurance', 'amount' => 92000, 'vat_rate' => 0],
				['days' => 110, 'category' => 'parking', 'amount' => 2400, 'notes' => 'Airport, three days'],
			],
			// Three weeks out: a month past its first warning point, so the banner is amber and
			// the job has a notification to send. Not a month's end, as a sticker names: the demo
			// must stand three weeks out whichever day it is seeded on, and a due date the sheet
			// writes falls on any day anyway.
			'reminders' => [
				['template_key' => 'hu_au', 'due_in_days' => 21],
			],
		],
		[
			'vehicle' => [
				'plate' => self::DISTRICT . 'LW 300',
				'manufacturer' => 'Fendt',
				'model' => '313 Vario',
				'vehicle_type' => 'tractor',
				'eu_category' => 'T1b',
				'engine' => 'diesel',
				'energy_types' => ['diesel'],
				'tank_ml' => 200000,
				'first_reg' => '2017-08-09',
				'vin' => 'WFFG313V0H1000300',
				'odo_unit' => 'h',
				'currency' => 'EUR',
				'jurisdiction' => self::HOME_COUNTRY,
				'lifecycle' => 'active',
			],
			// Engine hours, not kilometres: no column is named after a unit it might not hold
			// (docs/architecture.md#data-model).
			'readings' => [
				['days' => 700, 'value' => 1180],
				['days' => 500, 'value' => 1355],
				['days' => 300, 'distance' => 120],
				['days' => 120, 'value' => 1602],
				['days' => 20, 'value' => 1668],
			],
			// Counted in hours, so its figures are l/h and €/h.
			'energy' => [
				['days' => 260, 'odo' => 1500, 'amount' => 150000, 'total' => 20250, 'station' => 'Raiffeisen Agrar'],
				['days' => 230, 'odo' => 1520, 'amount' => 190000, 'total' => 25460, 'station' => 'Raiffeisen Agrar'],
				['days' => 200, 'odo' => 1538, 'amount' => 172000, 'total' => 23220, 'station' => 'Raiffeisen Agrar'],
				['days' => 160, 'odo' => 1557, 'amount' => 185000, 'total' => 24790, 'station' => 'Raiffeisen Agrar'],
				['days' => 130, 'odo' => 1575, 'amount' => 176000, 'total' => 23410, 'station' => 'Raiffeisen Agrar'],
			],
			'maintenance' => [
				['days' => 140, 'type' => 'service', 'title' => '500-hour service', 'vendor' => 'Landtechnik Huber', 'cost' => 86000, 'vat_rate' => 1900, 'odo' => 1566],
			],
			'expenses' => [
				['days' => 300, 'category' => 'insurance', 'amount' => 41000, 'vat_rate' => 0],
			],
			'outages' => [
				['days' => 1, 'status' => Outage::DEFECTIVE, 'note' => 'Front hydraulics leak. Do not use.'],
			],
		],
		[
			'vehicle' => [
				'plate' => self::DISTRICT . 'AH 400',
				'manufacturer' => 'Humbaur',
				'model' => 'HA 752513',
				'vehicle_type' => 'trailer',
				'eu_category' => 'O1',
				'body_type' => 'DC02',
				'odo_unit' => 'km',
				'first_reg' => '2015-04-20',
				'vin' => 'W09HA752513F00400',
				'jurisdiction' => self::HOME_COUNTRY,
				'lifecycle' => 'laid_up',
				'notes' => 'Off the road for the winter.',
			],
			// A trailer counts neither kilometres nor hours (rule 4), so its odometer is empty
			// and the vehicle screen has to say so rather than show a zero - and its costs are a
			// total for the period, with no distance to divide them by.
			'readings' => [],
			'expenses' => [
				['days' => 330, 'category' => 'insurance', 'amount' => 12400, 'vat_rate' => 0],
				['days' => 325, 'category' => 'tax', 'amount' => 3730, 'vat_rate' => 0],
			],
		],
		[
			'vehicle' => [
				'plate' => self::DISTRICT . 'XY 500',
				'manufacturer' => 'Opel',
				'model' => 'Astra Caravan',
				'vehicle_type' => 'car',
				'engine' => 'petrol',
				'energy_types' => ['petrol'],
				'tank_ml' => 52000,
				'first_reg' => '2008-05-02',
				'vin' => 'W0L0AHL3585000500',
				'odo_unit' => 'km',
				'purchase_price' => 190000,
				'currency' => 'EUR',
				'jurisdiction' => self::HOME_COUNTRY,
				'lifecycle' => 'disposed',
				'notes' => 'Sold; kept for the retention period.',
			],
			'disposed' => 120,
			'readings' => [
				['days' => 900, 'value' => 214800],
				['days' => 400, 'value' => 231500],
				['days' => 130, 'value' => 238900],
			],
		],
		[
			// The vehicle somebody added last week and has not finished: no VIN, no first
			// registration, and no capacity for the energy it was told it takes - the three
			// things the "complete this vehicle" hint asks about (src/utils/complete.js), and the
			// only vehicle here it has a question for. Every other one answers them.
			'vehicle' => [
				'plate' => self::DISTRICT . 'NE 600',
				'manufacturer' => 'Renault',
				'model' => 'Kangoo',
				'vehicle_type' => 'van',
				'engine' => 'petrol',
				'energy_types' => ['petrol'],
				'odo_unit' => 'km',
				'jurisdiction' => self::HOME_COUNTRY,
				'lifecycle' => 'active',
			],
			'readings' => [
				['days' => 40, 'value' => 62310],
			],
		],
		[
			// Kilometres and engine hours on two chains that never mix (rule 4): a fill-up reads
			// both, and the header states the hours beside the kilometres and a figure per engine
			// hour beside each one per 100 km. Its display name takes all 64 characters the field
			// allows, so the navigation has a line to truncate.
			'vehicle' => [
				'plate' => self::DISTRICT . 'LK 700',
				'display_name' => 'Koffer-Lkw Tour Nord: Hamburg, Bremen, Hannover, Kiel und Lübeck',
				'manufacturer' => 'MAN',
				'model' => 'TGL 12.250',
				'vehicle_type' => 'truck',
				'eu_category' => 'N2',
				'body_type' => 'BA03',
				'engine' => 'diesel',
				'energy_types' => ['diesel'],
				'tank_ml' => 150000,
				'first_reg' => '2020-02-11',
				'vin' => 'WMA08ZZZ0LY000700',
				'odo_unit' => 'km',
				'second_unit' => 'h',
				'currency' => 'EUR',
				'jurisdiction' => self::HOME_COUNTRY,
				'lifecycle' => 'active',
			],
			'readings' => [
				['days' => 360, 'value' => 182000],
				['days' => 360, 'value' => 6120, 'counter' => 'second'],
				['days' => 20, 'value' => 189300],
				['days' => 20, 'value' => 6368, 'counter' => 'second'],
			],
			'energy' => [
				['days' => 340, 'odo' => 183200, 'second_odo' => 6155, 'amount' => 110000, 'total' => 18150, 'station' => 'Aral Autohof Nord'],
				['days' => 325, 'odo' => 183900, 'second_odo' => 6178, 'amount' => 128000, 'total' => 21120, 'station' => 'Aral Autohof Nord'],
				['days' => 300, 'odo' => 184650, 'second_odo' => 6204, 'amount' => 60000, 'total' => 9900, 'station' => 'Aral Autohof Nord', 'full_tank' => false],
				['days' => 290, 'odo' => 185000, 'second_odo' => 6216, 'amount' => 135000, 'total' => 22275, 'station' => 'Aral Autohof Nord'],
				['days' => 250, 'odo' => 185700, 'second_odo' => 6240, 'amount' => 126000, 'total' => 20790, 'station' => 'Aral Autohof Nord'],
				['days' => 200, 'odo' => 186500, 'second_odo' => 6268, 'amount' => 142000, 'total' => 23430, 'station' => 'Aral Autohof Nord'],
				['days' => 150, 'odo' => 187300, 'second_odo' => 6297, 'amount' => 146000, 'total' => 24090, 'station' => 'Aral Autohof Nord'],
				['days' => 100, 'odo' => 188000, 'second_odo' => 6322, 'amount' => 128000, 'total' => 21120, 'station' => 'Aral Autohof Nord'],
				['days' => 50, 'odo' => 188800, 'second_odo' => 6350, 'amount' => 140000, 'total' => 23100, 'station' => 'Aral Autohof Nord'],
			],
			'maintenance' => [
				['days' => 180, 'type' => 'service', 'title' => 'Oil and filter change', 'vendor' => 'MAN Truck & Bus Service', 'cost' => 124000, 'vat_rate' => 1900, 'odo' => 186900, 'second_odo' => 6283],
			],
			// Whether a toll carries VAT depends on who levies it, so nobody stated a rate.
			'expenses' => [
				['days' => 335, 'category' => 'insurance', 'amount' => 245000, 'vat_rate' => 0],
				['days' => 275, 'category' => 'toll', 'amount' => 38450, 'notes' => 'Truck toll, one quarter'],
			],
			// A truck is inspected every 12 months where a car has 24, which the scheme decides
			// and this reminder carries: the interval is a vehicle's, not a country's constant.
			'reminders' => [
				['template_key' => 'hu_au', 'due_in_months' => 5],
			],
			'outages' => [
				['days' => 2, 'back_in_days' => 5, 'status' => Outage::WORKSHOP, 'workshop' => 'MAN Truck & Bus Service', 'note' => 'New brake discs, front axle'],
			],
		],
		// Four vehicles that measure the way their owners' pumps and dashboards do, each in units of
		// its own (docs/adr/0014-a-measured-value-keeps-its-unit.md), and a car brought in from
		// abroad whose counter still reads miles under German law. Every number below is in the
		// vehicle's own units: counters in its odo_unit, amounts in thousandths of its volume_unit,
		// money in hundredths of its currency. Each has full fill-ups a consumption is worked out
		// between, two trips from where the counter stood, and an oil change by the counter ahead of
		// them. Once somebody else may drive them (--grant-to), each also has a handover of the
		// owner's, taken out where the last trip ended.
		[
			'vehicle' => [
				'plate' => self::DISTRICT . 'SD 801',
				'display_name' => 'Sales truck Denver',
				'manufacturer' => 'Ford',
				'model' => 'F-150',
				'vehicle_type' => 'car',
				'engine' => 'petrol',
				'energy_types' => ['petrol'],
				'tank_ml' => 26000,
				'first_reg' => '2022-04-11',
				'vin' => '1FTFW1E50NFA00801',
				'odo_unit' => 'mi',
				'volume_unit' => 'us_gal',
				'consumption_unit' => 'mpg_us',
				'currency' => 'USD',
				'jurisdiction' => self::NO_COUNTRY,
				'lifecycle' => 'active',
			],
			'fill' => self::UNSTATED,
			'readings' => [
				['days' => 200, 'value' => 31200],
				['days' => 30, 'value' => 34600],
			],
			// About 20 mpg, at $3.40 to $3.52 a gallon.
			'energy' => [
				['days' => 90, 'odo' => 33000, 'amount' => 17800, 'total' => 6050, 'station' => 'Conoco Colfax Ave'],
				['days' => 80, 'odo' => 33370, 'amount' => 18500, 'total' => 6399, 'station' => 'Conoco Colfax Ave'],
				['days' => 70, 'odo' => 33745, 'amount' => 18750, 'total' => 6598, 'station' => 'Shell Federal Blvd'],
				['days' => 60, 'odo' => 34110, 'amount' => 18250, 'total' => 6367, 'station' => 'Conoco Colfax Ave'],
			],
			'trips' => [
				['days' => 12, 'minutes' => 70, 'start_odo' => 34600, 'end_odo' => 34648, 'category' => 'business', 'from_label' => 'Denver, Office', 'to_label' => 'Golden, Miller Supply', 'purpose' => 'Customer visit'],
				['days' => 8, 'minutes' => 25, 'start_odo' => 34648, 'end_odo' => 34661, 'category' => 'private', 'from_label' => 'Denver, Office', 'to_label' => 'Denver, Union Station', 'purpose' => 'Errand'],
			],
			'reminders' => [
				['template_key' => 'oil_change', 'mode' => 'odo', 'due_odo' => 35500],
			],
			'handover' => ['out' => 34661, 'in' => 34702, 'purpose' => 'Site visit'],
		],
		[
			'vehicle' => [
				'plate' => self::DISTRICT . 'SL 802',
				'display_name' => 'Delivery van Leeds',
				'manufacturer' => 'Ford',
				'model' => 'Transit Custom',
				'vehicle_type' => 'van',
				'engine' => 'diesel',
				'energy_types' => ['diesel'],
				'tank_ml' => 80000,
				'first_reg' => '2021-09-01',
				'vin' => 'WF0XXXTTGXNA00802',
				'odo_unit' => 'mi',
				'consumption_unit' => 'mpg_uk',
				'currency' => 'GBP',
				'jurisdiction' => self::NO_COUNTRY,
				'lifecycle' => 'active',
			],
			'fill' => self::UNSTATED,
			'readings' => [
				['days' => 200, 'value' => 58400],
				['days' => 30, 'value' => 61800],
			],
			// About 35 UK mpg out of litres, at £1.42 to £1.45 a litre.
			'energy' => [
				['days' => 90, 'odo' => 60000, 'amount' => 55000, 'total' => 7805, 'station' => 'Esso Kirkstall Road'],
				['days' => 80, 'odo' => 60460, 'amount' => 60100, 'total' => 8588, 'station' => 'Esso Kirkstall Road'],
				['days' => 70, 'odo' => 60925, 'amount' => 60800, 'total' => 8749, 'station' => 'BP Armley'],
				['days' => 60, 'odo' => 61380, 'amount' => 59400, 'total' => 8607, 'station' => 'Esso Kirkstall Road'],
			],
			'trips' => [
				['days' => 12, 'minutes' => 55, 'start_odo' => 61800, 'end_odo' => 61842, 'category' => 'business', 'from_label' => 'Leeds, Depot', 'to_label' => 'Bradford, Hall & Sons', 'purpose' => 'Delivery'],
				['days' => 8, 'minutes' => 30, 'start_odo' => 61842, 'end_odo' => 61861, 'category' => 'private', 'from_label' => 'Leeds, Depot', 'to_label' => 'Leeds, Market', 'purpose' => 'Errand'],
			],
			'reminders' => [
				['template_key' => 'oil_change', 'mode' => 'odo', 'due_odo' => 62600],
			],
			'handover' => ['out' => 61861, 'in' => 61890, 'purpose' => 'Collection'],
		],
		[
			'vehicle' => [
				'plate' => self::DISTRICT . 'SC 803',
				'display_name' => 'Site pickup Calgary',
				'manufacturer' => 'Ram',
				'model' => '1500',
				'vehicle_type' => 'car',
				'engine' => 'petrol',
				'energy_types' => ['petrol'],
				'tank_ml' => 98000,
				'first_reg' => '2022-02-15',
				'vin' => '1C6SRFFT3NN000803',
				'odo_unit' => 'km',
				'consumption_unit' => 'mpg_uk',
				'currency' => 'CAD',
				'jurisdiction' => self::NO_COUNTRY,
				'lifecycle' => 'active',
			],
			'fill' => self::UNSTATED,
			'readings' => [
				['days' => 200, 'value' => 74000],
				['days' => 30, 'value' => 79000],
			],
			// About 14 l/100 km, which reads 20 UK mpg, at C$1.58 to C$1.61 a litre.
			'energy' => [
				['days' => 90, 'odo' => 76500, 'amount' => 72000, 'total' => 11441, 'station' => 'Petro-Canada 16 Ave'],
				['days' => 80, 'odo' => 77070, 'amount' => 80100, 'total' => 12808, 'station' => 'Petro-Canada 16 Ave'],
				['days' => 70, 'odo' => 77640, 'amount' => 79200, 'total' => 12506, 'station' => 'Shell Crowchild Trail'],
				['days' => 60, 'odo' => 78215, 'amount' => 81000, 'total' => 13033, 'station' => 'Petro-Canada 16 Ave'],
			],
			'trips' => [
				['days' => 12, 'minutes' => 65, 'start_odo' => 79000, 'end_odo' => 79085, 'category' => 'business', 'from_label' => 'Calgary, Yard', 'to_label' => 'Airdrie, Prairie Builders', 'purpose' => 'Site inspection'],
				['days' => 8, 'minutes' => 35, 'start_odo' => 79085, 'end_odo' => 79112, 'category' => 'private', 'from_label' => 'Calgary, Yard', 'to_label' => 'Calgary, Hardware store', 'purpose' => 'Errand'],
			],
			'reminders' => [
				['template_key' => 'oil_change', 'mode' => 'odo', 'due_odo' => 80500],
			],
			'handover' => ['out' => 79112, 'in' => 79160, 'purpose' => 'Material run'],
		],
		[
			'vehicle' => [
				'plate' => self::DISTRICT . 'SO 804',
				'display_name' => 'Delivery van Osaka',
				'manufacturer' => 'Suzuki',
				'model' => 'Every',
				'vehicle_type' => 'van',
				'engine' => 'petrol',
				'energy_types' => ['petrol'],
				'tank_ml' => 37000,
				'first_reg' => '2021-11-30',
				'vin' => 'JS3DA17V0N4000804',
				'odo_unit' => 'km',
				'consumption_unit' => 'km_l',
				'currency' => 'JPY',
				'jurisdiction' => self::NO_COUNTRY,
				'lifecycle' => 'active',
			],
			'fill' => self::UNSTATED,
			'readings' => [
				['days' => 200, 'value' => 21000],
				['days' => 30, 'value' => 24300],
			],
			// About 15 km/l, at ¥175 or ¥176 a litre: whole yen, as a yen amount is.
			'energy' => [
				['days' => 90, 'odo' => 22500, 'amount' => 28000, 'total' => 490000, 'station' => 'ENEOS Namba'],
				['days' => 80, 'odo' => 22950, 'amount' => 30000, 'total' => 528000, 'station' => 'ENEOS Namba'],
				['days' => 70, 'odo' => 23400, 'amount' => 29600, 'total' => 518000, 'station' => 'Idemitsu Tennoji'],
				['days' => 60, 'odo' => 23860, 'amount' => 30400, 'total' => 532000, 'station' => 'ENEOS Namba'],
			],
			'trips' => [
				['days' => 12, 'minutes' => 50, 'start_odo' => 24300, 'end_odo' => 24335, 'category' => 'business', 'from_label' => 'Osaka, Shop', 'to_label' => 'Sakai, Tanaka Shoten', 'purpose' => 'Delivery'],
				['days' => 8, 'minutes' => 20, 'start_odo' => 24335, 'end_odo' => 24342, 'category' => 'private', 'from_label' => 'Osaka, Shop', 'to_label' => 'Osaka, Market', 'purpose' => 'Errand'],
			],
			'reminders' => [
				['template_key' => 'oil_change', 'mode' => 'odo', 'due_odo' => 25500],
			],
			'handover' => ['out' => 24342, 'in' => 24370, 'purpose' => 'Delivery round'],
		],
		[
			// Readings in miles beside a kilometres column on the Fahrtenbuch, and a claim that
			// values the kilometres (docs/legal.md).
			'vehicle' => [
				'plate' => self::DISTRICT . 'SM 805',
				'display_name' => 'Importwagen Stuttgart',
				'manufacturer' => 'Ford',
				'model' => 'Mustang GT',
				'vehicle_type' => 'car',
				'engine' => 'petrol',
				'energy_types' => ['petrol'],
				'tank_ml' => 61000,
				'first_reg' => '2022-07-19',
				'vin' => '1FA6P8CF5N5000805',
				'odo_unit' => 'mi',
				'currency' => 'EUR',
				'jurisdiction' => self::HOME_COUNTRY,
				'lifecycle' => 'active',
			],
			'readings' => [
				['days' => 200, 'value' => 46000],
				['days' => 30, 'value' => 49000],
			],
			// About 12.6 l/100 km over miles, at €1.74 to €1.77 a litre.
			'energy' => [
				['days' => 90, 'odo' => 48000, 'amount' => 55000, 'total' => 9620, 'station' => 'Aral Hauptstraße'],
				['days' => 75, 'odo' => 48280, 'amount' => 57000, 'total' => 10026, 'station' => 'Aral Hauptstraße'],
				['days' => 60, 'odo' => 48560, 'amount' => 58000, 'total' => 10086, 'station' => 'Shell Ringstraße'],
				['days' => 45, 'odo' => 48830, 'amount' => 56000, 'total' => 9906, 'station' => 'Aral Hauptstraße'],
			],
			'trips' => [
				['days' => 12, 'minutes' => 60, 'start_odo' => 49000, 'end_odo' => 49052, 'category' => 'business', 'from_label' => 'Stuttgart, Büro', 'to_label' => 'Heilbronn, Weber Logistik', 'purpose' => 'Kundentermin', 'partner' => 'Weber Logistik GmbH'],
				['days' => 8, 'minutes' => 30, 'start_odo' => 49052, 'end_odo' => 49070, 'category' => 'private', 'from_label' => 'Stuttgart, Büro', 'to_label' => 'Stuttgart, Wochenmarkt', 'purpose' => 'Einkauf'],
			],
			'reminders' => [
				['template_key' => 'oil_change', 'mode' => 'odo', 'due_odo' => 49900],
			],
			'handover' => ['out' => 49070, 'in' => 49112, 'purpose' => 'Werkstattfahrt'],
		],
	];

	/**
	 * What the first `--grant-to` adds: the Passat as a car two people use, with one business trip
	 * the other account entered - so the timeline, the Fahrtenbuch and their mileage claim each
	 * have somebody else's row to show. It sets off where the Passat's last Reading left the
	 * counter, so no Gap opens before it, and ends short of the oil change's 112900. Its partner is
	 * the owner's in another spelling, so the Partners page has two records to merge.
	 *
	 * And one booking of theirs, tomorrow morning in Berlin's hours: ahead of any day it is
	 * seeded on, so the Bookings section has a coming one and the overview a pool.
	 *
	 * And the Volvo, whose costs are kept from its drivers, so the account sees a car without them,
	 * with a booking of theirs that afternoon waiting for the owner's answer.
	 */
	private const GRANTED = [
		'plate' => self::DISTRICT . 'DE 100',
		'costs_kept' => self::DISTRICT . 'PH 200',
		'trip' => ['days' => 3, 'minutes' => 45, 'start_odo' => 112180, 'end_odo' => 112236, 'category' => 'business', 'from_label' => 'Stuttgart, Büro', 'to_label' => 'Pforzheim, Müller Maschinenbau', 'purpose' => 'Lieferung', 'partner' => 'Müller Maschinenbau'],
		'booking' => ['from' => 9, 'to' => 12, 'purpose' => 'Kundentermin Esslingen'],
		'request' => ['from' => 14, 'to' => 17, 'purpose' => 'Messe Stuttgart'],
	];

	/**
	 * The Volvo as a small firm's pool car, with each booking rule a pool has
	 * (docs/user/access.md#approve-bookings): it asks for approval because the owner's default
	 * does; the first account asks for each Take it now too; the owner hears of everything and
	 * each driver only that the car was taken; and the owner booked it tomorrow evening for the
	 * last account, who has not pressed Seen yet.
	 */
	private const POOL = [
		'heard' => [Vehicle::NOTICE_TAKEN],
		// After the first account's request, so even a single account is never booked twice at once.
		'booked_for' => ['from' => 18, 'to' => 20, 'purpose' => 'Abendtermin Waiblingen'],
	];

	/**
	 * The owner's cost centres, which a shared fleet uses. The first is the Passat's default from
	 * the start, so each of its entries names it and the other vehicles' entries none.
	 */
	private const COST_CENTRES = [
		['code' => '4711', 'name' => 'Vertrieb'],
		['code' => '4712', 'name' => 'Service'],
	];

	/**
	 * What the Passat's costs this year are of its budget, in percent: past the warning's first
	 * share, short of the second.
	 */
	private const BUDGET_USED = 85;

	/** The budget of a year with no costs yet: nothing to warn of. */
	private const BUDGET_UNUSED = 500000;

	/** One account to drive the Passat, and a second to share the pool car with. */
	private const MAX_GRANTEES = 2;

	/**
	 * What a fill-up row leaves out: full, and the German standard rate every day of the year
	 * the costs span (De\RateProvider).
	 */
	private const FILL = ['full_tank' => true, 'vat_rate' => 1900];

	/**
	 * What a fill-up of a vehicle under no country states instead: no VAT rate, since the German
	 * one is not its own, and generic knows none.
	 */
	private const UNSTATED = ['vat_rate' => null];

	/** How long the booking a handover is taken under lasts, in seconds. */
	private const HANDED_FOR = 3600;

	private const DAY = 86400;

	/**
	 * The demo fleet is German, so its readings carry the offset Berlin was on when each one was
	 * taken - which is what `read_at_off` is for and what a constant would hide.
	 */
	private const HOME = 'Europe/Berlin';

	/**
	 * The country every vehicle states, rather than taking the seeding account's own setting: the
	 * plates, the VAT rates and the HU/AU the reminders name are one country's, and a profile with
	 * no inspection scheme offers no `hu_au` to write.
	 */
	private const HOME_COUNTRY = 'de';

	/**
	 * The units the fill-ups are written in, which are not the seeding account's
	 * defaults either (UnitDefaults). Each vehicle states its counter, and one that measures
	 * otherwise states the rest of its units too.
	 */
	private const HOME_UNITS = ['volume_unit' => 'l', 'gas_unit' => 'kg', 'consumption_unit' => 'l_100km'];

	/**
	 * Where the vehicles that measure in other units are kept: no country's law applies to them.
	 * Their entries still keep HOME's offsets, as one account in one zone seeds the whole demo.
	 */
	private const NO_COUNTRY = 'generic';

	public function __construct(
		private IUserManager $users,
		private VehicleService $vehicleService,
		private OdometerService $odometer,
		private EnergyService $energy,
		private MaintenanceService $maintenance,
		private ExpenseService $expenses,
		private ReminderService $reminders,
		private TripService $trips,
		private GrantService $grants,
		private BookingService $bookings,
		private CostCentreService $costCentres,
		private RecipientService $recipients,
		private DocumentService $documents,
		private SeedPapers $papers,
		private ITimeFactory $time,
		private BudgetService $budgets,
		private BudgetWarnings $warnings,
		private OutageService $outages,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('nextfleet:seed')
			->setDescription('Write a demo fleet into one user\'s account')
			->addArgument('user', InputArgument::REQUIRED, 'the uid the fleet belongs to')
			->addOption('grant-to', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'a uid to give vehicles to as a driver, at most twice. The first gets the Passat, with a trip and a booking of theirs, and the Volvo, a pool car whose costs drivers do not see, with a booking of theirs waiting for approval. The first also drives the vehicles that measure in their own units, each with a handover the owner took. A second shares the Volvo. The owner books the Volvo for the last one given');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$asked = (string)$input->getArgument('user');
		// The uid as stored: a backend may find `Anna` for `anna`, and GrantService compares the
		// stored one with the owner's.
		$userId = $this->users->get($asked)?->getUID();
		if ($userId === null) {
			$output->writeln('<error>No such user: ' . $asked . '</error>');

			return self::FAILURE;
		}
		/** @var list<string> $grantTo */
		$grantTo = $input->getOption('grant-to');
		if (count($grantTo) > self::MAX_GRANTEES) {
			$output->writeln('<error>--grant-to takes at most ' . self::MAX_GRANTEES . ' accounts</error>');

			return self::FAILURE;
		}
		$drivers = [];
		foreach ($grantTo as $asked) {
			$driver = $this->users->get($asked)?->getUID();
			if ($driver === null || $driver === $userId || in_array($driver, $drivers, true)) {
				$output->writeln('<error>Cannot give access to ' . $asked . ': not another user, or named twice</error>');

				return self::FAILURE;
			}
			$drivers[] = $driver;
		}

		// Only for a shared fleet: a freelancer's does not use them (docs/adr/0012-nextfleet-also-serves-a-small-fleet.md).
		$default = $drivers === [] ? null : $this->costCentres($userId);
		$named = $default === null ? [] : [self::GRANTED['plate'] => $default];

		$retired = $this->retire($userId);
		if ($retired > 0) {
			$output->writeln('Retired ' . $retired . ' vehicle(s) from an earlier run.');
		}

		$readings = 0;
		$costs = 0;
		$trips = 0;
		$papers = 0;
		$reminders = 0;
		$outages = 0;
		/** @var array<string, Vehicle> $vehicles by plate */
		$vehicles = [];
		/** @var array<string, Handover> $handed by vehicle uuid, taken once somebody else may drive it */
		$handed = [];
		foreach (self::FLEET as $entry) {
			$plate = $entry['vehicle']['plate'];
			$vehicle = $this->vehicleService->create($userId, $this->fields($entry) + (isset($named[$plate]) ? ['cost_centre_uuid' => $named[$plate]] : []));
			$uuid = $vehicle->getUuid();
			$vehicles[(string)$vehicle->getPlate()] = $vehicle;
			// Readings first: a cost row's counter lands between them, and a derived Reading
			// counts from the ones already there when it is written.
			foreach ($entry['readings'] as $reading) {
				$this->odometer->record($userId, $uuid, $this->dated($reading, 'read_at'));
			}
			$fill = ($entry['fill'] ?? []) + self::FILL + ['energy' => ($entry['vehicle']['energy_types'] ?? [null])[0]];
			foreach ($entry['energy'] ?? [] as $row) {
				$this->energy->record($userId, $uuid, $this->dated($row, 'filled_at') + $fill);
			}
			/** @var array<string, string> $maintained uuid by title, for the papers below */
			$maintained = [];
			foreach ($entry['maintenance'] ?? [] as $row) {
				$maintained[$row['title']] = (string)$this->maintenance->record($userId, $uuid, $this->dated($row, 'done_at'))['uuid'];
			}
			foreach ($entry['expenses'] ?? [] as $row) {
				$this->expenses->record($userId, $uuid, $this->dated($row, 'spent_at'));
			}
			// After the cost rows, so a trip's Reading lands in a chain the fill-ups already hold.
			foreach ($entry['trips'] ?? [] as $row) {
				$this->trips->record($userId, $uuid, $this->driven($row));
			}
			foreach ($entry['papers'] ?? [] as $paper) {
				$link = isset($paper['belongs_to'])
					? ['linked_type' => 'maintenance', 'linked_uuid' => $maintained[$paper['belongs_to']]]
					: [];
				$this->documents->attach($userId, $uuid, $link + [
					'file_id' => $this->papers->write($userId, $paper['name'], $paper['says']),
					'kind' => $paper['kind'],
				]);
			}
			// Last, so a reminder by kilometres is planned against the counter as it now reads.
			foreach ($entry['reminders'] ?? [] as $row) {
				$this->reminders->create($userId, $uuid, $this->planned($row));
			}
			$this->takeOut($userId, $uuid, $entry['outages'] ?? []);
			$outages += count($entry['outages'] ?? []);
			if (isset($entry['handover'])) {
				$handed[$uuid] = $entry['handover'];
			}
			$written = count($entry['energy'] ?? []) + count($entry['maintenance'] ?? []) + count($entry['expenses'] ?? []);
			$due = count($entry['reminders'] ?? []);
			$readings += count($entry['readings']);
			$costs += $written;
			$trips += count($entry['trips'] ?? []);
			$papers += count($entry['papers'] ?? []);
			$reminders += $due;
			$output->writeln($this->describe($vehicle, count($entry['readings']), $written, $due));
		}

		$output->writeln(sprintf(
			'Seeded %d vehicles, %d readings, %d costs, %d trips, %d papers, %d reminders and %d outages for %s.',
			count(self::FLEET),
			$readings,
			$costs,
			$trips,
			$papers,
			$reminders,
			$outages,
			$userId,
		));

		if ($drivers === []) {
			return self::SUCCESS;
		}
		$first = $drivers[0];
		$uuid = $vehicles[self::GRANTED['plate']]->getUuid();
		$pool = $vehicles[self::GRANTED['costs_kept']]->getUuid();
		foreach ($drivers as $driver) {
			$granted = $driver === $first ? [$uuid, $pool, ...array_keys($handed)] : [$pool];
			try {
				foreach ($granted as $one) {
					$asksForEachUse = $one === $pool && $driver === $first;
					$this->grants->grant($userId, $one, ['grantee' => $driver, 'grantee_type' => 'user', 'role' => 'driver', 'take_now' => !$asksForEachUse]);
				}
			} catch (\InvalidArgumentException) {
				// Both accounts exist and differ (checked above), so only the admin's sharing
				// settings are left to refuse: GrantService answers "no user you may grant to" alike.
				$output->writeln('<error>Did not give ' . $driver . ' access to the demo vehicles'
					. ': the sharing settings do not let ' . $userId . ' share with ' . $driver
					. '. Sharing is off for ' . $userId . ', or "share only with group members" is on and the two share no group.'
					. ' The fleet is seeded, without a trip or booking of theirs.</error>');

				return self::FAILURE;
			}
		}
		// Before any booking, so the pool car's request waits for an answer.
		$this->vehicleService->approveByDefault($userId, on: true);
		$this->recipients->addBooking($userId, $pool, $userId, 'user', Vehicle::NOTICES);
		foreach ($drivers as $driver) {
			$this->recipients->addBooking($userId, $pool, $driver, 'user', self::POOL['heard']);
		}

		$this->trips->record($first, $uuid, $this->driven(self::GRANTED['trip']));
		$this->bookings->book($first, $uuid, $this->booked(self::GRANTED['booking']));
		$this->bookings->book($first, $pool, $this->booked(self::GRANTED['request']));
		$last = $drivers[count($drivers) - 1];
		$this->bookings->book($userId, $pool, $this->booked(self::POOL['booked_for']) + ['user_id' => $last]);
		foreach ($handed as $one => $handover) {
			$this->handOver($userId, $one, $handover);
		}
		$output->writeln('Gave ' . $first . ' access to ' . self::GRANTED['plate'] . ' as a driver, with one trip and one booking of theirs, and to '
			. self::GRANTED['costs_kept'] . ', a pool car whose costs are kept from drivers, with a booking of theirs waiting for approval.');
		$output->writeln('Gave ' . $first . ' access to the ' . count($handed) . ' vehicles that measure in their own units, each with a handover of ' . $userId . '\'s.');
		$output->writeln('The pool car ' . self::GRANTED['costs_kept'] . ' asks for approval as ' . $userId . '\'s default says; '
			. implode(' and ', $drivers) . ' drive it, ' . $first . ' asks for each Take it now, and ' . $userId . ' booked it for ' . $last . '.');
		$output->writeln('Gave ' . $userId . ' the cost centres ' . implode(' and ', array_column(self::COST_CENTRES, 'name')) . '; '
			. ($named === []
				? self::GRANTED['plate'] . ' has no default, since ' . self::COST_CENTRES[0]['name'] . ' is archived.'
				: self::COST_CENTRES[0]['name'] . ' is the default of ' . self::GRANTED['plate'] . '.'));
		$year = $this->budget($userId, $vehicles[self::GRANTED['plate']]);
		$output->writeln('Gave ' . self::GRANTED['plate'] . ' a budget for ' . $year . ' that its costs have used to ' . self::BUDGET_USED . ' %, if it has costs this year.');
		$output->writeln('"Bookings need approval" is now on for all of ' . $userId . '\'s vehicles that follow the default, not only the demo ones.');

		return self::SUCCESS;
	}

	/**
	 * A budget for the year it is in the owner's zone, gross, which the costs seeded into that year
	 * have used to BUDGET_USED, so the reminder round warns at 80 %. After every entry, the account's
	 * trip among them: the amount is read off them.
	 *
	 * @return int the year
	 */
	private function budget(string $userId, Vehicle $vehicle): int {
		$year = $this->warnings->currentYear($vehicle);
		$planned = new Budget();
		$planned->setYear($year);
		$planned->setNet(false);
		$spent = $this->warnings->spent($vehicle, $planned);
		$amount = $spent === 0 ? self::BUDGET_UNUSED : intdiv($spent * 100, self::BUDGET_USED);
		$this->budgets->create($userId, $vehicle->getUuid(), ['year' => $year, 'amount' => $amount, 'net' => false]);

		return $year;
	}

	/**
	 * The owner's cost centres, each added unless an earlier run left it: the list outlives the
	 * vehicles retire() deletes, and a second record of a code or a name is refused. One the owner
	 * renamed is found by its code, as a transfer finds it.
	 *
	 * @return ?string the first one's uuid, the Passat's default; null while the owner keeps it
	 *                 archived, since no vehicle takes an archived one as a new default
	 */
	private function costCentres(string $userId): ?string {
		$own = array_values(array_filter(
			$this->costCentres->list($userId),
			static fn (array $one): bool => $one['user_id'] === $userId,
		));
		$default = null;
		foreach (self::COST_CENTRES as $at => $wanted) {
			$found = null;
			foreach (['code', 'name'] as $key) {
				foreach ($own as $one) {
					$found ??= $one[$key] === $wanted[$key] ? $one : null;
				}
			}
			$found ??= $this->costCentres->create($userId, $wanted);
			if ($at === 0 && !$found['archived']) {
				$default = $found['uuid'];
			}
		}

		return $default;
	}

	/**
	 * The fleet an earlier run left, deleted the way the app deletes: the rows stay for the
	 * trash, and only the plates this command writes are touched, so a real vehicle parked next
	 * to the demo one survives. Only the account's own: the list holds the vehicles another run
	 * gave it access to, which are that owner's to keep.
	 */
	private function retire(string $userId): int {
		$plates = array_column(array_column(self::FLEET, 'vehicle'), 'plate');

		$retired = 0;
		foreach ($this->vehicleService->list($userId) as $vehicle) {
			if ($vehicle->getUserId() === $userId && in_array($vehicle->getPlate(), $plates, true)) {
				$this->vehicleService->delete($userId, $vehicle->getUuid(), $vehicle->getUpdatedAt());
				$retired++;
			}
		}

		return $retired;
	}

	/**
	 * The vehicle as the create sheet would send it, with the one date the fleet definition
	 * cannot hold: a demo whose dates never move stops looking like a fleet.
	 *
	 * @param Seeded $entry
	 * @return array<string, mixed>
	 */
	private function fields(array $entry): array {
		if (!isset($entry['disposed'])) {
			return $entry['vehicle'] + self::HOME_UNITS;
		}

		return $entry['vehicle'] + self::HOME_UNITS + ['disposed_at' => $this->dayOf($this->instant($entry['disposed']))];
	}

	/**
	 * One row as the entry sheet would send it: its days back become the moment it names in
	 * `$column`, and the offset that moment had in `<column>_off`.
	 *
	 * @param array<string, mixed> $row with `days`
	 * @return array<string, mixed>
	 */
	private function dated(array $row, string $column): array {
		$at = $this->instant((int)$row['days']);
		unset($row['days']);

		return $row + [
			$column => $at,
			$column . '_off' => $this->offsetAt($at),
		];
	}

	/**
	 * One trip as the sheet would send it: its days back are when it set off, and it ends the
	 * stated minutes later.
	 *
	 * @param array<string, mixed> $row with `days` and `minutes`
	 * @return array<string, mixed>
	 */
	private function driven(array $row): array {
		$minutes = (int)$row['minutes'];
		unset($row['minutes']);
		$trip = $this->dated($row, 'started_at');
		$end = (int)$trip['started_at'] + $minutes * 60;

		return $trip + ['ended_at' => $end, 'ended_at_off' => $this->offsetAt($end)];
	}

	/**
	 * One booking as the sheet would send it: tomorrow in Berlin, from one full hour to another.
	 *
	 * @param array{from: int, to: int, purpose: string} $row
	 * @return array<string, mixed>
	 */
	private function booked(array $row): array {
		$tomorrow = $this->berlin($this->time->getTime())->modify('+1 day');
		$starts = $tomorrow->setTime($row['from'], 0)->getTimestamp();
		$ends = $tomorrow->setTime($row['to'], 0)->getTimestamp();

		return [
			'starts_at' => $starts,
			'starts_at_off' => $this->offsetAt($starts),
			'ends_at' => $ends,
			'ends_at_off' => $this->offsetAt($ends),
			'purpose' => $row['purpose'],
		];
	}

	/**
	 * The owner took the car now and brought it back, as the handover sheet sends both steps: Take
	 * it now books from this moment. Only on a vehicle somebody else may drive, since only that one
	 * shows its bookings. No trip is logged from it, so the bookings offer one, prefilled with the
	 * two counters.
	 *
	 * @param Handover $handover
	 */
	private function handOver(string $userId, string $uuid, array $handover): void {
		$now = $this->time->getTime();
		$off = $this->offsetAt($now);
		$booking = $this->bookings->book($userId, $uuid, [
			'starts_at' => $now,
			'starts_at_off' => $off,
			'ends_at' => $now + self::HANDED_FOR,
			'ends_at_off' => $this->offsetAt($now + self::HANDED_FOR),
			'purpose' => $handover['purpose'],
		]);
		$this->bookings->checkOut($userId, $uuid, $booking['uuid'], ['odo' => $handover['out'], 'level' => 80, 'at_off' => $off]);
		$this->bookings->checkIn($userId, $uuid, $booking['uuid'], ['odo' => $handover['in'], 'level' => 70, 'at_off' => $off]);
	}

	/**
	 * A vehicle's outages as the sheet would send them, each ended where it is over. All count back
	 * from one reading of the clock, so two that meet share their moment.
	 *
	 * @param list<OutOfUse> $rows
	 */
	private function takeOut(string $userId, string $uuid, array $rows): void {
		$now = $this->time->getTime();
		foreach ($rows as $row) {
			$start = $now - $row['days'] * self::DAY;
			$fields = array_diff_key($row, ['days' => true, 'until' => true, 'back_in_days' => true])
				+ ['started_at' => $start, 'started_at_off' => $this->offsetAt($start)];
			if (isset($row['back_in_days'])) {
				$fields['expected_back'] = $this->dayOf($now + $row['back_in_days'] * self::DAY);
			}
			$outage = $this->outages->set($userId, $uuid, $fields);
			if (isset($row['until'])) {
				$end = $now - $row['until'] * self::DAY;
				$this->outages->end($userId, $uuid, $outage['uuid'], $outage['updated_at'], ['ended_at' => $end, 'ended_at_off' => $this->offsetAt($end)]);
			}
		}
	}

	/**
	 * One reminder as the sheet would send it: what the fleet states is when it is due, counted
	 * from the moment the command runs - in days, or to the end of the month a sticker would
	 * name (docs/ui.md#one-timeline-not-a-tab-per-table).
	 *
	 * @param array<string, mixed> $row with `due_in_days` or `due_in_months`, or a due counter
	 * @return array<string, mixed>
	 */
	private function planned(array $row): array {
		$days = $row['due_in_days'] ?? null;
		$months = $row['due_in_months'] ?? null;
		unset($row['due_in_days'], $row['due_in_months']);

		if ($days !== null) {
			return $row + ['due_date' => $this->dayOf($this->instant(-(int)$days))];
		}
		if ($months !== null) {
			return $row + ['due_date' => $this->monthEnd((int)$months)];
		}

		return $row;
	}

	/** The last day of the month that many months after this one, where a HU/AU falls due. */
	private function monthEnd(int $monthsAhead): string {
		$now = $this->berlin($this->time->getTime());
		// setDate carries a month past December into the next year, and `t` is the length of
		// whichever month the first lands in.
		$first = $now->setDate((int)$now->format('Y'), (int)$now->format('n') + $monthsAhead, 1);

		return $first->setDate((int)$first->format('Y'), (int)$first->format('n'), (int)$first->format('t'))
			->format('Y-m-d');
	}

	private function instant(int $daysAgo): int {
		return $this->time->getTime() - $daysAgo * self::DAY;
	}

	private function dayOf(int $instant): string {
		return $this->berlin($instant)->format('Y-m-d');
	}

	/** Minutes east of UTC at that instant, so a summer reading differs from a winter one. */
	private function offsetAt(int $instant): int {
		return intdiv((int)$this->berlin($instant)->format('Z'), 60);
	}

	private function berlin(int $instant): \DateTimeImmutable {
		return (new \DateTimeImmutable('@' . $instant))->setTimezone(new \DateTimeZone(self::HOME));
	}

	private function describe(Vehicle $vehicle, int $readings, int $costs, int $reminders): string {
		return sprintf(
			'  %-12s %-28s %2d reading(s) %2d cost(s) %d reminder(s)',
			(string)$vehicle->getPlate(),
			VehicleWords::made($vehicle),
			$readings,
			$costs,
			$reminders,
		);
	}
}
