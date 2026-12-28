<?php

/**
 * SPDX-FileCopyrightText: 2026 Johannes Kolb
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\NextFleet\Tests;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Type;
use OCA\NextFleet\Db\TypedText;
use OCP\DB\Types;

/**
 * The data model of docs/architecture.md#data-model, stated once and asserted twice: against
 * the schema the migrations build, and against the one a real database materialises from it,
 * which may quietly widen or drop a column.
 */
trait SchemaExpectations {
	/**
	 * The app's tables in the schema under test, without the server's prefix.
	 *
	 * @return list<string>
	 */
	abstract protected function fleetTableNames(): array;

	/** @param string $name without the server's prefix */
	abstract protected function table(string $name): Table;

	/**
	 * A column as the data model states it. Only a string's length is a fact about the column;
	 * for the rest MariaDB reports 0 where Doctrine declared nothing.
	 */
	private function describe(string $table, Column $column): string {
		$type = Type::lookupName($column->getType());
		$default = $column->getDefault();
		$autoincrement = $this->autoincrements($table, $column);

		// SQLite has one integer type, so it hands the key back as `integer` where every other
		// platform says `bigint`. That is the platform talking, not the schema.
		if ($autoincrement && $type === Types::INTEGER) {
			$type = Types::BIGINT;
		}

		return implode(', ', array_filter([
			$type === Types::STRING ? $type . '(' . $column->getLength() . ')' : $type,
			$column->getNotnull() ? 'not null' : 'null',
			$autoincrement ? 'autoincrement' : '',
			$default === null ? '' : 'default ' . var_export($type === Types::BOOLEAN ? (bool)$default : $default, true),
		]));
	}

	/** @return array<string, string> column name => its description */
	private function columns(string $table): array {
		$columns = [];
		foreach ($this->table($table)->getColumns() as $column) {
			$columns[$column->getName()] = $this->describe($table, $column);
		}
		ksort($columns);

		return $columns;
	}

	/** Whether the primary key reads back under the database's own name rather than the app's. */
	protected function namesThePrimaryKeyItself(): bool {
		return false;
	}

	/** Whether the database numbers the column itself. Oracle reads back no such flag. */
	protected function autoincrements(string $table, Column $column): bool {
		return $column->getAutoincrement();
	}

	/** Whether the database counts a string column's length in bytes, as Oracle does. */
	protected function countsBytes(): bool {
		return false;
	}

	/**
	 * Where the database counts bytes, each column of typed text is four times its length
	 * (the step that widens them, docs/architecture.md#data-model). The list is held to the data model on every
	 * database, so it cannot name a column at a length the column does not have.
	 *
	 * @param array<string, string> $expected column => its description
	 * @return array<string, string>
	 */
	private function onThisDatabase(string $table, array $expected): array {
		foreach (TypedText::COLUMNS[$table] ?? [] as $column => $length) {
			$declared = 'string(' . $length . ')';
			$this->assertStringStartsWith($declared, $expected[$column] ?? '', $table . '.' . $column . ' is not ' . $declared);
			if ($this->countsBytes()) {
				$expected[$column] = 'string(' . (TypedText::BYTES_PER_CHARACTER * $length) . ')' . substr($expected[$column], strlen($declared));
			}
		}

		return $expected;
	}

	/**
	 * The table's indexes, the primary key aside.
	 *
	 * @return array<string, string> index name => what it covers
	 */
	private function indexes(string $table): array {
		$indexes = [];
		foreach ($this->table($table)->getIndexes() as $index) {
			if ($index->isPrimary()) {
				continue;
			}

			// Oracle hands the columns back quoted, here and in the primary key.
			$indexes[$index->getName()] = ($index->isUnique() ? 'unique(' : 'index(')
				. str_replace('"', '', implode(', ', $index->getColumns())) . ')';
		}
		ksort($indexes);

		return $indexes;
	}

	/**
	 * The five columns every table carries, plus its key. `created_by` is not nullable because
	 * BaseEntity types it `string` and Entity::fromRow skips its cast for null - a null author
	 * would be a TypeError, not an empty one.
	 *
	 * @return array<string, string>
	 */
	private function commonColumns(): array {
		return [
			'id' => 'bigint, not null, autoincrement',
			'uuid' => 'string(36), not null',
			'created_at' => 'bigint, not null',
			'updated_at' => 'bigint, not null',
			'deleted_at' => 'bigint, null',
			'created_by' => 'string(64), not null',
		];
	}

	/**
	 * The table holds the common columns plus these and nothing else, keyed on `id`.
	 *
	 * @param array<string, string> $own
	 */
	private function assertTable(string $table, array $own): void {
		$expected = $this->onThisDatabase($table, array_merge($this->commonColumns(), $own));
		ksort($expected);

		$this->assertSame($expected, $this->columns($table));

		$primary = $this->table($table)->getPrimaryKey();
		$this->assertNotNull($primary, $table . ' has no primary key');
		$this->assertSame(['id'], str_replace('"', '', $primary->getColumns()));
	}

	public function testHoldsTheTablesTheMilestonesSoFarNeedAndNoOthers(): void {
		$tables = $this->fleetTableNames();
		sort($tables);

		$this->assertSame(
			[
				'fleet_access', 'fleet_audit', 'fleet_booking_recipients', 'fleet_bookings', 'fleet_budgets', 'fleet_cost_centres', 'fleet_documents', 'fleet_energy', 'fleet_expenses',
				'fleet_maintenance', 'fleet_odo_readings', 'fleet_outages', 'fleet_partners', 'fleet_reminder_receipts', 'fleet_reminder_recipients',
				'fleet_reminders', 'fleet_trips', 'fleet_vehicles',
			],
			$tables,
		);
	}

	public function testVehiclesHoldsTheDataModelsColumnsAndNoOthers(): void {
		$this->assertTable('fleet_vehicles', [
			'user_id' => 'string(64), not null',
			'plate' => 'string(32), null',
			'manufacturer' => 'string(64), null',
			'model' => 'string(64), null',
			'vehicle_type' => 'string(32), not null',
			'engine' => 'string(16), null',
			// The set of energies the vehicle accepts, so the column is a set too.
			'energy_types' => 'json, null',
			'tank_ml' => 'integer, null',
			'battery_wh' => 'integer, null',
			// Plain calendar dates: one fact each, so neither takes a `_off` companion.
			'first_reg' => 'date, null',
			'disposed_at' => 'date, null',
			'vin' => 'string(32), null',
			// Null until the first reading; a cache, recomputed, never incremented.
			'odo_value' => 'bigint, null',
			'odo_unit' => 'string(8), not null',
			// What a liquid fill-up's amount and the tank count in. Defaulted, so the vehicles
			// already there keep counting litres without a backfill.
			'volume_unit' => "string(8), not null, default 'l'",
			'gas_unit' => "string(8), not null, default 'kg'",
			'consumption_unit' => "string(8), not null, default 'l_100km'",
			'purchase_price' => 'bigint, null',
			'residual_est' => 'bigint, null',
			'currency' => 'string(3), null',
			'jurisdiction' => 'string(8), not null',
			'logbook_mode' => 'boolean, null, default false',
			'lifecycle' => 'string(16), not null',
			'folder_file_id' => 'bigint, null',
			'retention_months' => 'integer, null',
			'color' => 'string(32), null',
			'notes' => 'text, null',
			// Null or `h`: engine hours counted beside the kilometres, on a chain of their own.
			'second_unit' => 'string(8), null',
			// A cache of that chain's newest Reading, as `odo_value` is of the first.
			'second_value' => 'bigint, null',
			// off, daily, weekly or monthly. Defaulted, so the vehicles already there need no
			// backfill.
			'reminder_mail' => "string(8), not null, default 'weekly'",
			// A second label beside the plate, never the identity.
			'display_name' => 'string(64), null',
			// The EU codes of the registration certificate, fields J and 4: data, while
			// `vehicle_type` decides the rules.
			'eu_category' => 'string(8), null',
			'body_type' => 'string(4), null',
			// Whether drivers and viewers see the costs. Defaulted on, so the vehicles already
			// there show what they always showed.
			'costs_shared' => 'boolean, null, default true',
			// The events the owner hears while the list is empty, and what a new recipient starts
			// with; null reads as booked and taken.
			'booking_notices' => 'json, null',
			// Whether a booking ahead waits for an answer: always, never, or null for as the
			// owner's default says, which starts off.
			'booking_approval' => 'boolean, null',
			// The cost centre a new entry on it takes, of the owner's list.
			'cost_centre_id' => 'bigint, null',
		]);
	}

	public function testOdoReadingsHoldsTheDataModelsColumnsAndNoOthers(): void {
		$this->assertTable('fleet_odo_readings', [
			'vehicle_id' => 'bigint, not null',
			// The user's own instant, so it carries the offset it was read at.
			'read_at' => 'bigint, not null',
			'read_at_off' => 'integer, not null',
			// Kilometres or engine hours, per the vehicle's odo_unit. Never called km.
			'value' => 'bigint, not null',
			'kind' => 'string(16), not null',
			'origin' => 'string(16), not null',
			'flagged' => 'boolean, null, default false',
			'source_type' => 'string(16), not null',
			'source_id' => 'bigint, null',
			// `main` or `second`. Null, on a Reading older than the column, reads as `main`.
			'counter' => 'string(8), null',
		]);
	}

	public function testTripsHoldsTheDataModelsColumnsAndNoOthers(): void {
		$this->assertTable('fleet_trips', [
			'vehicle_id' => 'bigint, not null',
			// Both ends are the user's own instants, so each carries the offset it was entered
			// at: a trip ending 00:30 in Berlin belongs to the previous day in UTC.
			'started_at' => 'bigint, not null',
			'started_at_off' => 'integer, not null',
			'ended_at' => 'bigint, not null',
			'ended_at_off' => 'integer, not null',
			// The zone each end was stated in, which a move reads its offset from.
			'started_at_tz' => 'string(64), null',
			'ended_at_tz' => 'string(64), null',
			// A claim, not a Reading - comparing it with the preceding Reading is what produces
			// gap detection.
			'start_odo' => 'bigint, null',
			// One of the two is what the driver entered; the other the service derives.
			'end_odo' => 'bigint, null',
			'distance' => 'bigint, null',
			'from_label' => 'string(255), null',
			'to_label' => 'string(255), null',
			'purpose' => 'string(255), null',
			'partner' => 'string(255), null',
			'category' => 'string(16), not null',
			// A Reconciliation Trip, created to close a Gap.
			'reconciled' => 'boolean, null, default false',
			// The record `partner` names, in the owner's list. The text stays what the logbook
			// prints; null where it names nobody.
			'partner_id' => 'bigint, null',
			// The cost centre of the owner's list it counts its distance to.
			'cost_centre_id' => 'bigint, null',
		]);
	}

	/** One cost centre in its owner's list (CONTEXT.md, Cost Centre). */
	public function testCostCentresHoldsTheDataModelsColumnsAndNoOthers(): void {
		$this->assertTable('fleet_cost_centres', [
			'user_id' => 'string(64), not null',
			// Such as 4711, what the bookkeeping knows it by. Optional.
			'code' => 'string(32), null',
			'name' => 'string(255), not null',
			// No longer offered, but kept on the entries that name it.
			'archived' => 'boolean, null, default false',
		]);
	}

	/** One partner in its owner's list (CONTEXT.md, Partner). */
	public function testPartnersHoldsTheDataModelsColumnsAndNoOthers(): void {
		$this->assertTable('fleet_partners', [
			// The owner whose list it is, not the account that typed it first.
			'user_id' => 'string(64), not null',
			// The trip text it was made from, trimmed and in NFC.
			'name' => 'string(255), not null',
			'address' => 'text, null',
			'note' => 'text, null',
		]);
	}

	public function testEnergyHoldsTheDataModelsColumnsAndNoOthers(): void {
		$this->assertTable('fleet_energy', [
			'vehicle_id' => 'bigint, not null',
			'filled_at' => 'bigint, not null',
			'filled_at_off' => 'integer, not null',
			'filled_at_tz' => 'string(64), null',
			// Optional and never prefilled: without one the fill-up writes no Reading.
			'odo' => 'bigint, null',
			'second_odo' => 'bigint, null',
			'energy' => 'string(16), not null',
			// Millilitres or watt-hours, per `energy`.
			'amount' => 'bigint, not null',
			// Tenths of a cent per litre or kWh: pumps price to the tenth.
			'unit_price' => 'bigint, null',
			// Gross cents. Null is "no price", saved and flagged.
			'total' => 'bigint, null',
			// Basis points. Null is "not stated", never zero.
			'vat_rate' => 'integer, null',
			'full_tank' => 'boolean, null, default false',
			'missed_previous' => 'boolean, null, default false',
			'station' => 'string(255), null',
			'is_dc' => 'boolean, null, default false',
			'location_kind' => 'string(16), null',
			'cost_centre_id' => 'bigint, null',
		]);
	}

	public function testMaintenanceHoldsTheDataModelsColumnsAndNoOthers(): void {
		$this->assertTable('fleet_maintenance', [
			'vehicle_id' => 'bigint, not null',
			'type' => 'string(16), null',
			'done_at' => 'bigint, not null',
			'done_at_off' => 'integer, not null',
			'done_at_tz' => 'string(64), null',
			'odo' => 'bigint, null',
			'second_odo' => 'bigint, null',
			'title' => 'string(255), not null',
			'vendor' => 'string(255), null',
			'cost' => 'bigint, null',
			'vat_rate' => 'integer, null',
			'notes' => 'text, null',
			// The reminder this record closed, if it closed one.
			'reminder_id' => 'bigint, null',
			// What the record kept for its close (Maintenance::KEPT); its docblocks say what each holds.
			'closed_due_date' => 'date, null',
			'closed_due_odo' => 'bigint, null',
			'closed_snoozed_until' => 'date, null',
			'closed_snoozed_off' => 'integer, null',
			'closed_occurrence' => 'integer, null',
			'next_snoozed_until' => 'date, null',
			'next_snoozed_off' => 'integer, null',
			'handed_to' => 'bigint, null',
			'kept_occurrence' => 'integer, null',
			'next_due_date' => 'date, null',
			'next_due_odo' => 'bigint, null',
			'took_back' => 'boolean, null',
			'cost_centre_id' => 'bigint, null',
		]);
	}

	public function testExpensesHoldsTheDataModelsColumnsAndNoOthers(): void {
		$this->assertTable('fleet_expenses', [
			'vehicle_id' => 'bigint, not null',
			'spent_at' => 'bigint, not null',
			'spent_at_off' => 'integer, not null',
			'spent_at_tz' => 'string(64), null',
			'category' => 'string(16), null',
			'amount' => 'bigint, not null',
			'vat_rate' => 'integer, null',
			'notes' => 'text, null',
			'cost_centre_id' => 'bigint, null',
		]);
	}

	/** The amount the owner plans for one vehicle in one calendar year (CONTEXT.md, Budget). */
	public function testBudgetsHoldsTheDataModelsColumnsAndNoOthers(): void {
		$this->assertTable('fleet_budgets', [
			'vehicle_id' => 'bigint, not null',
			'year' => 'integer, not null',
			// Cents in the vehicle's currency.
			'amount' => 'bigint, not null',
			// Whether the amount, and so the costs it is held against, are net of VAT.
			'net' => 'boolean, null, default false',
			// The highest share the warning has told, 0 for none.
			'warned' => 'smallint, not null',
		]);
	}

	/** One stay of a vehicle out of use (CONTEXT.md, Outage). */
	public function testOutagesHoldsTheDataModelsColumnsAndNoOthers(): void {
		$this->assertTable('fleet_outages', [
			'vehicle_id' => 'bigint, not null',
			'status' => 'string(16), not null',
			'started_at' => 'bigint, not null',
			'started_at_off' => 'integer, not null',
			'started_at_tz' => 'string(64), null',
			// Null while the outage is open, which makes it the vehicle's status.
			'ended_at' => 'bigint, null',
			'ended_at_off' => 'integer, null',
			'ended_at_tz' => 'string(64), null',
			'ended_by' => 'string(64), null',
			// A plain calendar date, as the workshop names it.
			'expected_back' => 'date, null',
			'workshop' => 'string(255), null',
			'note' => 'text, null',
			// The ids of the bookings whose bookers were told of it.
			'told' => 'json, null',
		]);
	}

	public function testRemindersHoldsTheDataModelsColumnsAndNoOthers(): void {
		$this->assertTable('fleet_reminders', [
			'vehicle_id' => 'bigint, not null',
			// A template's title translates and is not stored; a user's title is stored as typed.
			'template_key' => 'string(32), null',
			'title' => 'string(255), null',
			'mode' => 'string(8), not null',
			// A plain calendar date: due is a day, not an instant.
			'due_date' => 'date, null',
			'due_odo' => 'bigint, null',
			'lead_odo' => 'bigint, null',
			// The warning points of a date reminder. Each sends once.
			'warn_month_before' => 'boolean, null, default true',
			'warn_month_start' => 'boolean, null, default false',
			'warn_due_date' => 'boolean, null, default true',
			'recur_months' => 'integer, null',
			'recur_odo' => 'bigint, null',
			'state' => 'string(16), not null',
			'snoozed_until' => 'date, null',
			// The snoozer's offset: the snooze ends at that day's midnight there. Null, from before
			// it was stored, ends it at midnight UTC.
			'snoozed_off' => 'integer, null',
			// Counts the recurrences, so a receipt belongs to one of them and the next one sends
			// afresh.
			'occurrence' => 'integer, not null',
		]);
	}

	public function testReminderReceiptsHoldsTheDataModelsColumnsAndNoOthers(): void {
		$this->assertTable('fleet_reminder_receipts', [
			'reminder_id' => 'bigint, not null',
			'occurrence' => 'integer, not null',
			// Which warning point, or overdue.
			'point' => 'string(16), not null',
			'channel' => 'string(8), not null',
			'user_id' => 'string(64), not null',
			'sent_at' => 'bigint, not null',
			// The due it was sent for; both null on a receipt written before they were kept.
			'due_date' => 'date, null',
			'due_odo' => 'bigint, null',
		]);
	}

	public function testReminderRecipientsHoldsTheDataModelsColumnsAndNoOthers(): void {
		$this->assertTable('fleet_reminder_recipients', [
			'vehicle_id' => 'bigint, not null',
			'user_id' => 'string(64), not null',
		]);
	}

	/** A user or a group, the other null. */
	public function testBookingRecipientsHoldsTheDataModelsColumnsAndNoOthers(): void {
		$this->assertTable('fleet_booking_recipients', [
			'vehicle_id' => 'bigint, not null',
			'user_id' => 'string(64), null',
			'group_id' => 'string(64), null',
			'events' => 'json, null',
		]);
	}

	public function testDocumentsHoldsTheDataModelsColumnsAndNoOthers(): void {
		$this->assertTable('fleet_documents', [
			'vehicle_id' => 'bigint, not null',
			// Nextcloud's own file id, which survives a move; no path is stored.
			'file_id' => 'bigint, not null',
			'kind' => 'string(16), not null',
			// The entry the paper belongs to, if any: energy, maintenance or expense.
			'linked_type' => 'string(16), null',
			'linked_id' => 'bigint, null',
		]);
	}

	public function testAuditHoldsTheDataModelsColumnsAndNoOthers(): void {
		$this->assertTable('fleet_audit', [
			// Which table the row is about, and which row in it. No foreign key: the audit
			// outlives what it describes.
			'entity' => 'string(32), not null',
			'entity_id' => 'bigint, not null',
			// What changed, and any fact the change carried - late, derived. Who and when are
			// `created_by` and `created_at`, which every row has.
			'diff_json' => 'json, not null',
		]);
	}

	public function testAccessHoldsTheDataModelsColumnsAndNoOthers(): void {
		$this->assertTable('fleet_access', [
			'vehicle_id' => 'bigint, not null',
			// A user id or a group id, per grantee_type.
			'grantee' => 'string(64), not null',
			'grantee_type' => 'string(8), not null',
			'role' => 'string(16), not null',
			// Whether a driver's Take it now skips approval; null reads as allowed.
			'take_now' => 'boolean, null, default true',
		]);
	}

	public function testBookingsHoldsTheDataModelsColumnsAndNoOthers(): void {
		$this->assertTable('fleet_bookings', [
			'vehicle_id' => 'bigint, not null',
			// The booker.
			'user_id' => 'string(64), not null',
			// The booker's plan, each end with the offset it was planned at.
			'starts_at' => 'bigint, not null',
			'starts_at_off' => 'integer, not null',
			'ends_at' => 'bigint, not null',
			'ends_at_off' => 'integer, not null',
			'starts_at_tz' => 'string(64), null',
			'ends_at_tz' => 'string(64), null',
			'purpose' => 'text, null',
			'state' => 'string(16), not null',
			// The handover's two moments, null until each happens. The level is a percentage of
			// the main tank or battery.
			'out_at' => 'bigint, null',
			'out_at_off' => 'integer, null',
			'out_at_tz' => 'string(64), null',
			'out_odo' => 'bigint, null',
			'out_level' => 'integer, null',
			'out_notes' => 'text, null',
			'in_at' => 'bigint, null',
			'in_at_off' => 'integer, null',
			'in_at_tz' => 'string(64), null',
			'in_odo' => 'bigint, null',
			'in_level' => 'integer, null',
			'in_notes' => 'text, null',
			// The trip logged from it, once one is.
			'trip_id' => 'bigint, null',
			// The answer, where the vehicle asks for one: where it stands, the comment and who
			// gave it.
			'approval' => 'string(16), null',
			'approval_comment' => 'text, null',
			'approval_by' => 'string(64), null',
			'announced' => 'boolean, null, default false',
			// When the booker confirmed a booking somebody else made for them; null until then.
			'seen_at' => 'bigint, null',
			// Who handed the car over and who took it back, null until each happens.
			'out_by' => 'string(64), null',
			'in_by' => 'string(64), null',
		]);
	}

	/**
	 * Indexes are part of the schema, not an optimisation: the unique one on `uuid` is the
	 * database stating the identity, and the rest serve the app's reads.
	 */
	public function testIndexesAreTheOnesTheDataModelNames(): void {
		$this->assertSame([
			'fleet_veh_user_idx' => 'index(user_id)',
			'fleet_veh_uuid_uniq' => 'unique(uuid)',
		], $this->indexes('fleet_vehicles'));

		$this->assertSame([
			'fleet_odo_creator_idx' => 'index(created_by)',
			'fleet_odo_uuid_uniq' => 'unique(uuid)',
			'fleet_odo_veh_read_idx' => 'index(vehicle_id, read_at)',
			'fleet_odo_veh_src_idx' => 'index(vehicle_id, source_type, source_id)',
			'fleet_odo_veh_src_read_idx' => 'index(vehicle_id, source_type, read_at)',
			'fleet_odo_veh_upd_idx' => 'index(vehicle_id, updated_at, id)',
		], $this->indexes('fleet_odo_readings'));

		// Grants listed per vehicle, and a group's revoked across vehicles.
		$this->assertSame([
			'fleet_acc_grantee_idx' => 'index(grantee)',
			'fleet_acc_uuid_uniq' => 'unique(uuid)',
			'fleet_acc_veh_idx' => 'index(vehicle_id)',
			'fleet_acc_veh_upd_idx' => 'index(vehicle_id, updated_at, id)',
		], $this->indexes('fleet_access'));

		$this->assertSame([
			// What a cost centre's delete asks first: whether anything names it.
			'fleet_trip_cc_idx' => 'index(cost_centre_id)',
			'fleet_trip_creator_idx' => 'index(created_by)',
			// A record's trips: the link a spelling finds it by, and what a merge moves.
			'fleet_trip_partner_idx' => 'index(partner_id)',
			'fleet_trip_uuid_uniq' => 'unique(uuid)',
			'fleet_trip_veh_start_idx' => 'index(vehicle_id, started_at)',
			'fleet_trip_veh_upd_idx' => 'index(vehicle_id, updated_at, id)',
		], $this->indexes('fleet_trips'));

		$this->assertSame([
			'fleet_aud_creator_idx' => 'index(created_by)',
			'fleet_aud_entity_idx' => 'index(entity, entity_id)',
			'fleet_aud_uuid_uniq' => 'unique(uuid)',
		], $this->indexes('fleet_audit'));

		$this->assertSame([
			'fleet_nrg_cc_idx' => 'index(cost_centre_id)',
			'fleet_nrg_creator_idx' => 'index(created_by)',
			'fleet_nrg_uuid_uniq' => 'unique(uuid)',
			'fleet_nrg_veh_fill_idx' => 'index(vehicle_id, filled_at)',
			'fleet_nrg_veh_upd_idx' => 'index(vehicle_id, updated_at, id)',
		], $this->indexes('fleet_energy'));

		$this->assertSame([
			'fleet_mnt_cc_idx' => 'index(cost_centre_id)',
			'fleet_mnt_creator_idx' => 'index(created_by)',
			'fleet_mnt_reminder_idx' => 'index(reminder_id)',
			'fleet_mnt_uuid_uniq' => 'unique(uuid)',
			'fleet_mnt_veh_done_idx' => 'index(vehicle_id, done_at)',
			'fleet_mnt_veh_upd_idx' => 'index(vehicle_id, updated_at, id)',
		], $this->indexes('fleet_maintenance'));

		$this->assertSame([
			'fleet_exp_cc_idx' => 'index(cost_centre_id)',
			'fleet_exp_creator_idx' => 'index(created_by)',
			'fleet_exp_uuid_uniq' => 'unique(uuid)',
			'fleet_exp_veh_spent_idx' => 'index(vehicle_id, spent_at)',
			'fleet_exp_veh_upd_idx' => 'index(vehicle_id, updated_at, id)',
		], $this->indexes('fleet_expenses'));

		// What a sync hands over, and an erasure's probe.
		$this->assertSame([
			'fleet_bgt_creator_idx' => 'index(created_by)',
			'fleet_bgt_uuid_uniq' => 'unique(uuid)',
			'fleet_bgt_veh_upd_idx' => 'index(vehicle_id, updated_at, id)',
		], $this->indexes('fleet_budgets'));

		$this->assertSame([
			'fleet_otg_creator_idx' => 'index(created_by)',
			'fleet_otg_uuid_uniq' => 'unique(uuid)',
			'fleet_otg_veh_upd_idx' => 'index(vehicle_id, updated_at, id)',
		], $this->indexes('fleet_outages'));

		$this->assertSame([
			'fleet_rem_uuid_uniq' => 'unique(uuid)',
			'fleet_rem_veh_idx' => 'index(vehicle_id)',
			'fleet_rem_veh_upd_idx' => 'index(vehicle_id, updated_at, id)',
		], $this->indexes('fleet_reminders'));

		// Unique, so a point sends once per occurrence, channel and recipient even when two runs
		// of the job overlap.
		$this->assertSame([
			'fleet_rrc_once_uniq' => 'unique(reminder_id, occurrence, point, channel, user_id)',
			'fleet_rrc_user_sent_idx' => 'index(user_id, channel, sent_at)',
			'fleet_rrc_uuid_uniq' => 'unique(uuid)',
		], $this->indexes('fleet_reminder_receipts'));

		$this->assertSame([
			'fleet_rcp_uuid_uniq' => 'unique(uuid)',
			'fleet_rcp_veh_user_uniq' => 'unique(vehicle_id, user_id)',
		], $this->indexes('fleet_reminder_recipients'));

		// A vehicle's notice list; no doubles index: a null is distinct on some databases and not
		// on others, so the service keeps doubles out under the vehicle's hold.
		$this->assertSame([
			'fleet_brc_uuid_uniq' => 'unique(uuid)',
			'fleet_brc_veh_idx' => 'index(vehicle_id)',
		], $this->indexes('fleet_booking_recipients'));

		// A vehicle's papers, and the paperclip on an entry's timeline row.
		$this->assertSame([
			'fleet_doc_creator_idx' => 'index(created_by)',
			'fleet_doc_linked_idx' => 'index(linked_type, linked_id)',
			'fleet_doc_uuid_uniq' => 'unique(uuid)',
			'fleet_doc_veh_idx' => 'index(vehicle_id)',
			'fleet_doc_veh_upd_idx' => 'index(vehicle_id, updated_at, id)',
		], $this->indexes('fleet_documents'));

		// A name looked up in its owner's list, the lists a sync hands over, and an erasure's probe.
		$this->assertSame([
			'fleet_ptn_creator_idx' => 'index(created_by)',
			'fleet_ptn_user_name_idx' => 'index(user_id, name)',
			'fleet_ptn_user_upd_idx' => 'index(user_id, updated_at)',
			'fleet_ptn_uuid_uniq' => 'unique(uuid)',
		], $this->indexes('fleet_partners'));

		// The lists a sync hands over, and an erasure's probe.
		$this->assertSame([
			'fleet_cc_creator_idx' => 'index(created_by)',
			'fleet_cc_user_upd_idx' => 'index(user_id, updated_at)',
			'fleet_cc_uuid_uniq' => 'unique(uuid)',
		], $this->indexes('fleet_cost_centres'));

		// A vehicle's bookings by time, the overlap check before each one, and the hourly search
		// across vehicles for the requests whose end came unanswered.
		$this->assertSame([
			'fleet_bkg_creator_idx' => 'index(created_by)',
			'fleet_bkg_uuid_uniq' => 'unique(uuid)',
			'fleet_bkg_veh_start_idx' => 'index(vehicle_id, starts_at)',
			'fleet_bkg_veh_state_idx' => 'index(vehicle_id, state)',
			'fleet_bkg_veh_upd_idx' => 'index(vehicle_id, updated_at, id)',
			'fleet_bkg_wait_end_idx' => 'index(approval, ends_at)',
		], $this->indexes('fleet_bookings'));
	}

	/**
	 * PostgreSQL and Oracle name an index in the schema, not in its table, so two tables with an
	 * index of the same name cannot both exist there. MariaDB and SQLite would not notice.
	 */
	public function testNoTwoTablesShareAnIndexName(): void {
		$seen = [];
		foreach ($this->fleetTableNames() as $name) {
			foreach ($this->table($name)->getIndexes() as $index) {
				if ($index->isPrimary()) {
					continue;
				}

				$this->assertArrayNotHasKey($index->getName(), $seen, $index->getName() . ' is on ' . ($seen[$index->getName()] ?? '') . ' too');
				$seen[$index->getName()] = $name;
			}
		}
	}

	/**
	 * A boolean is an integer of length 1 on the databases Nextcloud supports, and cannot be
	 * NOT NULL there: `ensureOracleConstraints` refuses the app over it - NC 31 does, while
	 * NC 34 lets it through, so the floor is the one that decides. The default carries the
	 * meaning instead.
	 */
	public function testNoBooleanColumnIsNotNull(): void {
		foreach ($this->fleetTableNames() as $name) {
			foreach ($this->table($name)->getColumns() as $column) {
				if (Type::lookupName($column->getType()) !== Types::BOOLEAN) {
					continue;
				}

				$this->assertFalse(
					$column->getNotnull(),
					$name . '.' . $column->getName() . ' is a NOT NULL boolean, which NC 31 rejects',
				);
				// A nullable boolean has to say what its absence means, or an entity that never
				// touched it writes null and reading the row back is a TypeError. Unless null is
				// an answer of its own, which its entity property reads: a vehicle's approval
				// that follows its owner (Vehicle::needsApproval()), and a record's delete mark
				// (Maintenance::$tookBack).
				if (in_array($name . '.' . $column->getName(), ['fleet_vehicles.booking_approval', 'fleet_maintenance.took_back'], true)) {
					continue;
				}
				$this->assertNotNull(
					$column->getDefault(),
					$name . '.' . $column->getName() . ' is a nullable boolean without a default',
				);
			}
		}
	}

	/**
	 * Nextcloud measures every identifier against Oracle's 30 characters when the app is
	 * enabled, the server's prefix included, and refuses the whole app over one that is too
	 * long.
	 */
	public function testEveryNameFitsTheThirtyCharactersNextcloudAllows(): void {
		foreach ($this->fleetTableNames() as $name) {
			$table = $this->table($name);

			$names = [$table->getName()];
			foreach ($table->getColumns() as $column) {
				$names[] = $column->getName();
			}
			foreach ($table->getIndexes() as $index) {
				if ($index->isPrimary() && $this->namesThePrimaryKeyItself()) {
					continue;
				}
				$names[] = $index->getName();
				// Not a database limit: one rule, a table name's 27, for every name the app picks.
				if (!$index->isPrimary()) {
					$this->assertLessThanOrEqual(27, strlen($index->getName()), $index->getName() . ' is longer than 27');
				}
			}

			foreach ($names as $identifier) {
				$this->assertLessThanOrEqual(30, strlen($identifier), $identifier . ' is too long for Oracle');
			}
			// The table's own name leaves three characters for the prefix, `oc_`.
			$this->assertLessThanOrEqual(27, strlen($name), $name . ' is too long for Nextcloud');
		}
	}
}
