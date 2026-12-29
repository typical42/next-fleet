# Data model

Every `fleet_*` table with its columns, and how the rows point at each other, for someone who writes a migration or a query.
The rules and the meaning of each value are in [the data model](../architecture.md#data-model).
[The index](README.md) explains the notation.

Every table also has `id`, `uuid`, `created_at`, `updated_at`, `deleted_at` and `created_by`.
The diagrams leave those out.
Types are Doctrine's, a string with its length in characters.

The database has no foreign keys.
`FK` marks a column that holds another row's `id`, drawn as a solid line.
A dashed line points by a type column and an id, such as `source_type` and `source_id`.

## Vehicle and its entries

Each Entry with a counter writes one Reading per counter.
The vehicle caches the newest values in `odo_value` and `second_value`.
Each instant a user entered has its offset in a `_off` column ([time](../architecture.md#time)).
One a sheet can move, and a handover, also names the zone it was stated in, in a `_tz` column, where the client named one that gives that offset.
A partner is in its owner's list, so `user_id` is the vehicle owner.
The trip keeps its `partner` text and links the record in `partner_id` ([ADR 0013](../adr/0013-a-partner-is-a-record-the-trip-keeps-its-text.md)).

```mermaid
erDiagram
    fleet_vehicles ||--o{ fleet_odo_readings : "has"
    fleet_vehicles ||--o{ fleet_trips : "has"
    fleet_vehicles ||--o{ fleet_energy : "has"
    fleet_vehicles ||--o{ fleet_maintenance : "has"
    fleet_vehicles ||--o{ fleet_expenses : "has"
    fleet_trips |o..|| fleet_odo_readings : "writes"
    fleet_energy |o..o{ fleet_odo_readings : "writes, one per counter"
    fleet_maintenance |o..o{ fleet_odo_readings : "writes, one per counter"
    fleet_partners |o--o{ fleet_trips : "named on"

    fleet_vehicles {
        string(64) user_id
        string(32) plate
        string(64) display_name
        string(64) manufacturer
        string(64) model
        string(32) vehicle_type
        string(8) eu_category
        string(4) body_type
        string(16) engine
        json energy_types
        integer tank_ml "thousandths of volume_unit"
        integer battery_wh
        date first_reg
        date disposed_at
        string(32) vin
        bigint odo_value
        string(8) odo_unit
        string(8) volume_unit
        string(8) gas_unit
        string(8) consumption_unit "shown only, holds no value"
        string(8) second_unit
        bigint second_value
        bigint purchase_price
        bigint residual_est
        boolean costs_shared
        json booking_notices
        boolean booking_approval "null follows the owner's default"
        string(3) currency
        string(8) jurisdiction
        boolean logbook_mode
        string(16) lifecycle
        bigint folder_file_id
        integer retention_months
        string(32) color
        text notes
        string(8) reminder_mail
        bigint cost_centre_id FK
    }
    fleet_odo_readings {
        bigint vehicle_id FK
        bigint read_at
        integer read_at_off
        bigint value
        string(8) counter
        string(16) kind
        string(16) origin
        boolean flagged
        string(16) source_type
        bigint source_id
    }
    fleet_trips {
        bigint vehicle_id FK
        bigint started_at
        integer started_at_off
        string(64) started_at_tz
        bigint ended_at
        integer ended_at_off
        string(64) ended_at_tz
        bigint start_odo
        bigint end_odo
        bigint distance
        string(255) from_label
        string(255) to_label
        string(255) purpose
        string(255) partner
        bigint partner_id FK
        string(16) category
        boolean reconciled
        bigint cost_centre_id FK
    }
    fleet_partners {
        string(64) user_id
        string(255) name
        text address
        text note
    }
    fleet_energy {
        bigint vehicle_id FK
        bigint filled_at
        integer filled_at_off
        string(64) filled_at_tz
        bigint odo
        bigint second_odo
        string(16) energy
        bigint amount
        bigint unit_price
        bigint total
        integer vat_rate
        boolean full_tank
        boolean missed_previous
        string(255) station
        boolean is_dc
        string(16) location_kind
        bigint cost_centre_id FK
    }
    fleet_maintenance {
        bigint vehicle_id FK
        string(16) type
        bigint done_at
        integer done_at_off
        string(64) done_at_tz
        bigint odo
        bigint second_odo
        string(255) title
        string(255) vendor
        bigint cost
        integer vat_rate
        text notes
        bigint reminder_id FK
        date closed_due_date
        bigint closed_due_odo
        date closed_snoozed_until
        integer closed_snoozed_off
        integer closed_occurrence
        date next_snoozed_until
        integer next_snoozed_off
        bigint handed_to FK
        integer kept_occurrence
        date next_due_date
        bigint next_due_odo
        boolean took_back
        bigint cost_centre_id FK
    }
    fleet_expenses {
        bigint vehicle_id FK
        bigint spent_at
        integer spent_at_off
        string(64) spent_at_tz
        string(16) category
        bigint amount
        integer vat_rate
        text notes
        bigint cost_centre_id FK
    }
```

## Cost centres

A cost centre is in its owner's list, so `user_id` is the vehicle owner.
Each entry names one in `cost_centre_id`; the vehicle's is the one a new entry takes.
An archived one stays on the entries that name it.

```mermaid
erDiagram
    fleet_cost_centres |o--o{ fleet_vehicles : "taken by new entries of"
    fleet_cost_centres |o--o{ fleet_trips : "counts the distance of"
    fleet_cost_centres |o--o{ fleet_energy : "counts"
    fleet_cost_centres |o--o{ fleet_maintenance : "counts"
    fleet_cost_centres |o--o{ fleet_expenses : "counts"

    fleet_cost_centres {
        string(64) user_id
        string(32) code
        string(255) name
        boolean archived
    }
```

## Budgets

A budget is one amount per vehicle and calendar year, in cents of the vehicle's currency.
`net` says whether it and the costs held against it are net of VAT.
`warned` is the highest share the warning has told; it is no field of the answer.

```mermaid
erDiagram
    fleet_vehicles ||--o{ fleet_budgets : "plans"

    fleet_budgets {
        bigint vehicle_id FK
        integer year
        bigint amount
        boolean net
        smallint warned
    }
```

## Outages

An outage is one stay of a vehicle out of use.
The one without an `ended_at` is the vehicle's status; a vehicle without one is ready.
Only one is open at a time ([data model](../architecture.md#data-model)).
`created_by` set it and `ended_by` ended it.
`told` holds the ids of the bookings whose bookers were told of it; it is no field of the answer.

```mermaid
erDiagram
    fleet_vehicles ||--o{ fleet_outages : "out of use for"

    fleet_outages {
        bigint vehicle_id FK
        string(16) status
        bigint started_at
        integer started_at_off
        string(64) started_at_tz
        bigint ended_at
        integer ended_at_off
        string(64) ended_at_tz
        string(64) ended_by
        date expected_back
        string(255) workshop
        text note
        json told
    }
```

## The audit trail

A row about a trip or a vehicle, written with the change ([the audit trail](../architecture.md#the-audit-trail)), and one about each row a [unit change](../architecture.md#the-unit-change) converts.
It points by `entity` and `entity_id`, so it outlives the row it describes.

```mermaid
erDiagram
    fleet_trips |o..o{ fleet_audit : "revisions and conversions"
    fleet_vehicles |o..o{ fleet_audit : "flips and changes"
    fleet_odo_readings |o..o{ fleet_audit : "conversions"
    fleet_energy |o..o{ fleet_audit : "conversions"
    fleet_maintenance |o..o{ fleet_audit : "conversions"
    fleet_reminders |o..o{ fleet_audit : "conversions"
    fleet_bookings |o..o{ fleet_audit : "conversions"

    fleet_audit {
        string(32) entity
        bigint entity_id
        json diff_json
    }
```

## Reminders

A maintenance record may close a reminder.
A deleted record that handed what it kept to the record above names that record.
A snooze is a plain day with the snoozer's offset in `snoozed_off`, where it ends at midnight; a record keeps both with each snooze it keeps. A snooze from before 1.1.0 has none and ends at midnight UTC.
A receipt is one send: unique per occurrence, point, channel and recipient, so a point sends once.
It keeps the due it was sent for, so the same occurrence reached again at another due sends again.
Recipients belong to the vehicle.

```mermaid
erDiagram
    fleet_vehicles ||--o{ fleet_reminders : "has"
    fleet_vehicles ||--o{ fleet_reminder_recipients : "reminders go to"
    fleet_maintenance }o--o| fleet_reminders : "closes"
    fleet_maintenance }o--o| fleet_maintenance : "handed to"
    fleet_reminders ||--o{ fleet_reminder_receipts : "sent as"

    fleet_reminders {
        bigint vehicle_id FK
        string(32) template_key
        string(255) title
        string(8) mode
        date due_date
        bigint due_odo
        bigint lead_odo
        boolean warn_month_before
        boolean warn_month_start
        boolean warn_due_date
        integer recur_months
        bigint recur_odo
        string(16) state
        date snoozed_until
        integer snoozed_off
        integer occurrence
    }
    fleet_reminder_receipts {
        bigint reminder_id FK
        integer occurrence
        string(16) point
        string(8) channel
        string(64) user_id
        bigint sent_at
        date due_date
        bigint due_odo
    }
    fleet_reminder_recipients {
        bigint vehicle_id FK
        string(64) user_id
    }
```

## Access and bookings

A grant names a user or a group in `grantee`.
There is one live row per grantee, and a revoke soft-deletes it.
A booking's handover is its own columns, and `trip_id` points at the trip logged from it ([bookings](../architecture.md#bookings)).
`out_by` and `in_by` name who handed the car over and who took it back; a handover from before 1.1.0 names nobody.
Its answer is its own columns too: `approval`, the comment, and who gave it in `approval_by` ([booking approval](../architecture.md#booking-approval)).
`fleet_bkg_wait_end_idx` on `(approval, ends_at)` serves the hourly search across vehicles for requests whose end came unanswered.
`announced` marks that the booking notice list has heard of it, so a booking moved back to a request is "changed" once approved again, not "booked".
A booking whose `created_by` is not its `user_id` was made for the booker by an approver; `seen_at` is when the booker confirmed it ([booking for a driver](../architecture.md#booking-for-a-driver)).
A booking notice recipient names a user in `user_id` or a group in `group_id`, never both ([booking notices](../architecture.md#booking-notices)).
Its `events` are the booking events it hears; the vehicle's `booking_notices` are those of an empty list, and what a new recipient starts with.

```mermaid
erDiagram
    fleet_vehicles ||--o{ fleet_access : "access through"
    fleet_vehicles ||--o{ fleet_bookings : "booked through"
    fleet_vehicles ||--o{ fleet_booking_recipients : "booking notices go to"
    fleet_bookings |o--o| fleet_trips : "becomes"

    fleet_booking_recipients {
        bigint vehicle_id FK
        string(64) user_id
        string(64) group_id
        json events
    }

    fleet_access {
        bigint vehicle_id FK
        string(64) grantee
        string(8) grantee_type
        string(16) role
        boolean take_now
    }
    fleet_bookings {
        bigint vehicle_id FK
        string(64) user_id
        bigint starts_at
        integer starts_at_off
        string(64) starts_at_tz
        bigint ends_at
        integer ends_at_off
        string(64) ends_at_tz
        text purpose
        string(16) state
        bigint out_at
        integer out_at_off
        string(64) out_at_tz
        bigint out_odo
        integer out_level
        text out_notes
        string(64) out_by
        bigint in_at
        integer in_at_off
        string(64) in_at_tz
        bigint in_odo
        integer in_level
        text in_notes
        string(64) in_by
        bigint trip_id FK
        string(16) approval
        text approval_comment
        string(64) approval_by
        boolean announced
        bigint seen_at
    }
```

## Documents

A document points at its file by `file_id`, never by path ([documents](../architecture.md#documents)).

```mermaid
erDiagram
    fleet_vehicles ||--o{ fleet_documents : "papers"
    fleet_energy |o..o{ fleet_documents : "papers"
    fleet_maintenance |o..o{ fleet_documents : "papers"
    fleet_expenses |o..o{ fleet_documents : "papers"
    fleet_bookings |o..o{ fleet_documents : "papers"

    fleet_documents {
        bigint vehicle_id FK
        bigint file_id
        string(16) kind
        string(16) linked_type
        bigint linked_id
    }
```

Next: [Flows](flows.md)
