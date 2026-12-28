# Domain

The classes the rules are written against, and how they relate.
One diagram per area.
A class shows the attributes that identify it or that a rule reads.
[The data model](data-model.md) draws every column.
[The index](README.md) explains the notation.

Every entity extends `BaseEntity`, so it also has `uuid`, `created_at`, `updated_at`, `deleted_at` and `created_by`.
The diagrams leave those out.

## Vehicle and its entries

A vehicle's counters are chains of `OdoReading`s.
Each Entry with a counter writes its Reading, and the vehicle caches the newest value ([odometer rules](../architecture.md#odometer-rules)).
An Odometer Entry is a Reading with `source_type` `manual`.
The audit trail points by `entity` and `entity_id`, not by a key: at a vehicle, a trip, or a row a unit change converts.
The diagram shows those among its classes; the [data model](data-model.md#the-audit-trail) lists all.
Only a vehicle's own rows hold the vehicle's id.

```mermaid
classDiagram
    class Vehicle {
        user_id
        plate
        display_name
        vehicle_type
        eu_category
        body_type
        energy_types
        odo_unit
        odo_value
        second_unit
        second_value
        volume_unit
        gas_unit
        consumption_unit
        currency
        jurisdiction
        logbook_mode
        lifecycle
        costs_shared
        booking_approval
        booking_notices
    }
    class OdoReading {
        read_at
        value
        counter
        kind
        origin
        flagged
        source_type
        source_id
    }
    class Trip {
        started_at
        ended_at
        start_odo
        end_odo
        distance
        category
        reconciled
    }
    class Energy {
        filled_at
        energy
        amount
        total
        vat_rate
        full_tank
        missed_previous
    }
    class Maintenance {
        done_at
        type
        cost
        vat_rate
        reminder_id
    }
    class Expense {
        spent_at
        category
        amount
        vat_rate
    }
    class Audit {
        entity
        entity_id
        diff_json
    }
    Vehicle "1" --> "*" OdoReading : counters
    Vehicle "1" --> "*" Trip
    Vehicle "1" --> "*" Energy
    Vehicle "1" --> "*" Maintenance
    Vehicle "1" --> "*" Expense
    Trip "1" --> "1" OdoReading : writes
    Energy "1" --> "0..2" OdoReading : writes one per counter
    Maintenance "1" --> "0..2" OdoReading : writes one per counter
    Vehicle "1" --> "*" Audit : mode, plate, jurisdiction, currency, type, owner, units
    Trip "1" --> "*" Audit : revisions under Logbook Mode, conversions
    OdoReading "1" --> "*" Audit : conversions
    Energy "1" --> "*" Audit : conversions
    Maintenance "1" --> "*" Audit : conversions
```

## Reminders

A reminder comes from a `ReminderTemplate` or has its own title.
`ReminderEngine` is static: it reads a reminder and the counter and answers the state and the newest warning point, and moves an occurrence on or back ([the reminder engine](../architecture.md#reminder-engine), [lifecycles](lifecycles.md#a-reminder)).
A `ClosedDue` is what a maintenance record kept of the reminder it closed, and the due its close set; the engine reads it to take that close back, to move it, or to tell whether the record above follows it.
A `Snooze` is a day and the snoozer's offset; it ends at that day's midnight there ([time](../architecture.md#time)).
A `ReminderReceipt` records each point sent, and the due it was sent for.
The recipients belong to the vehicle, not to a reminder.

```mermaid
classDiagram
    class Reminder {
        template_key
        title
        mode
        due_date
        due_odo
        lead_odo
        recur_months
        recur_odo
        state
        snoozed_until
        occurrence
    }
    class ReminderReceipt {
        occurrence
        point
        channel
        user_id
        sent_at
        due_date
        due_odo
    }
    class ReminderRecipient {
        user_id
    }
    class ReminderTemplate {
        key
        mode
        recurMonths
        recurOdo
        leadOdo
    }
    class IServiceTemplates {
        <<interface>>
        all()
    }
    class IInspectionScheme {
        <<interface>>
        template(vehicleType)
        firstDueMonths(vehicleType)
    }
    class ReminderEngine {
        evaluate(reminder, now, odo)$
        advance(reminder, fromDay, fromOdo)$
        moved(was, is)$
        byKm(point)$
        nextDue(reminder, fromDay, fromOdo)$
        onTop(reminder, fromDay, fromOdo, closed)$
        retreat(reminder, fromDay, fromOdo, closed)$
        standsAt(reminder, fromDay, fromOdo, closed)$
        reclose(reminder, closed)$
        move(reminder, fromDay, fromOdo, closed, toDay, toOdo)$
        rebase(reminder, closed, toDay, toOdo)$
        tells(reminder, closed)$
        recurred(reminder, fromDay, fromOdo, closed)$
        follows(closed, above)$
        keptAbove(closed, above)$
        recurs(reminder)$
        over(reminder)$
        estimate(reminder, chain, now)$
    }
    class ClosedDue {
        day
        odo
        snoozedUntil
        occurrence
        keptOccurrence
        nextDay
        nextOdo
        snoozedOff
        snooze()
        returnsTo()
        handedFrom(below)
        took(below)
    }
    class Snooze {
        until
        off
        endsAt()
        later(one, other)$
    }
    Vehicle "1" --> "*" Reminder
    Vehicle "1" --> "*" ReminderRecipient : tells
    Reminder "1" --> "*" ReminderReceipt : points sent
    Maintenance "*" --> "0..1" Reminder : closes
    Reminder ..> ReminderTemplate : template_key
    IServiceTemplates --> "*" ReminderTemplate
    IInspectionScheme --> ReminderTemplate
    ReminderEngine ..> Reminder : reads, advances, retreats, closes again, moves
    ReminderEngine ..> ClosedDue : what a record kept
    ReminderEngine ..> Snooze : ends at
    ClosedDue ..> Snooze : kept
```

## Access and sharing

The vehicle's `user_id` is its owner.
Everyone else reaches it through an `Access` grant with a role.
`VehicleAccess` alone turns the two into the seven operations ([access](../architecture.md#access), [authorization](../security.md#authorization)).
`costs` also follows the vehicle's `costs_shared`.
`GrantService` grants only whom `Sharable` allows.
`TransferService` hands a vehicle to a new owner.

```mermaid
classDiagram
    class Access {
        grantee
        grantee_type
        role
        take_now
    }
    class VehicleAccess {
        may(userId, operation, vehicle)
        mayChange(userId, operation, vehicle, createdBy)
        mayBooking(userId, vehicle, bookerId)
        mayCost(userId, vehicle, createdBy)
        mayApprove(userId, vehicle)
        holders(vehicle, operation)
        mayCompareDrivers(userId, vehicle)
        reachable(userId)
    }
    class Sharable {
        reaches(userId, name, type)
    }
    class GrantService
    class GrantNotices
    class TransferService
    class ReminderRecipient {
        user_id
    }
    Vehicle "1" --> "*" Access : one live grant per grantee
    Vehicle "1" --> "*" ReminderRecipient
    VehicleAccess ..> Vehicle : owner, costs_shared
    VehicleAccess ..> Access : role, take_now
    GrantService --> Access : grants, re-roles, revokes
    GrantService ..> Sharable : may the owner reach the grantee
    GrantService ..> GrantNotices : tells the grantee
    GrantService ..> ReminderRecipient : prunes who lose view
    TransferService --> Vehicle : new user_id
    TransferService --> Access : former owner as viewer, new owner's own grant revoked
    TransferService --> ReminderRecipient : new owner
```

## Bookings, handover and trips

A `Booking` is a plan, not an Entry, and writes no Reading.
The handover is its `out_*` and `in_*` columns.
The driver logs the trip from a returned booking, and `trip_id` ties the two ([bookings](../architecture.md#bookings), [lifecycles](lifecycles.md#a-booking)).
Where the vehicle asks for approval, the owner and the managers answer it ([booking approval](../architecture.md#booking-approval), [lifecycles](lifecycles.md#a-bookings-approval)).
`BookingNotices` tells the approvers, the booker, the maker of a booking made for somebody else, and the vehicle's `BookingRecipient`s, each account or group, or the owner while there are none ([booking notices](../architecture.md#booking-notices)).

```mermaid
classDiagram
    class Booking {
        user_id
        starts_at
        ends_at
        purpose
        state
        approval
        approval_by
        approval_comment
        announced
        seen_at
        out_at
        out_odo
        out_level
        in_at
        in_odo
        in_level
        trip_id
    }
    class Trip {
        started_at
        ended_at
        start_odo
        end_odo
        category
    }
    class BookingRecipient {
        user_id
        group_id
        events
    }
    class BookingService
    class BookingNotices
    Vehicle "1" --> "*" Booking
    Vehicle "1" --> "*" BookingRecipient : booking notices go to
    Booking "0..1" --> "0..1" Trip : becomes
    Trip "1" --> "1" OdoReading : writes
    Booking "1" --> "*" Document : handover photos
    BookingService --> Booking : books, answers, hands over
    BookingService ..> VehicleAccess : may, mayBooking, mayApprove, holders
    BookingService ..> BookingNotices : after the commit
    BookingNotices ..> BookingRecipient : the rows that hear the event
    BookingNotices ..> VehicleAccess : view, edit
```

## Status and outages

A vehicle's Status is its one open `Outage`; without one it is ready ([data model](../architecture.md#data-model), [lifecycles](lifecycles.md#a-vehicles-status)).
An Outage is no Entry and writes no Reading.
`affects()` is the rule that says which bookings it touches, and `OutageNotices` tells their bookers ([status notices](../architecture.md#status-notices)).

```mermaid
classDiagram
    class Outage {
        status
        started_at
        ended_at
        ended_by
        expected_back
        workshop
        note
        told
        affects(startsAt, startsAtOff, today)
    }
    class OutageService
    class BookingService
    class OutageNotices
    Vehicle "1" --> "*" Outage : one open at most, none overlap
    OutageService --> Outage : sets, changes, ends, deletes, restores
    OutageService ..> OutageNotices : whom to tell, then after the commit
    BookingService ..> OutageNotices : a booking made or moved for a driver
    OutageNotices ..> Outage : affects, told
    OutageNotices ..> Booking : booked and not over
    OutageNotices ..> VehicleAccess : view
```

## Partners, cost centres and budgets

A `Partner` and a `CostCentre` are in the list of the vehicle owner, `user_id`, shared by all their vehicles ([data model](../architecture.md#data-model)).
A trip keeps its `partner` text and links the record; `PartnerLinks` finds it by name, else by another trip with the same text, else makes it ([ADR 0013](../adr/0013-a-partner-is-a-record-the-trip-keeps-its-text.md)).
Each `CostCentred` entry names one cost centre, and a new one takes the vehicle's default (`CostCentreLinks`).
A `Budget` is one amount per vehicle and year; `BudgetWarnings` tells its shares ([the budget warning](../architecture.md#reminder-engine)).

```mermaid
classDiagram
    class Partner {
        user_id
        name
        address
        note
    }
    class CostCentre {
        user_id
        code
        name
        archived
    }
    class Budget {
        year
        amount
        net
        warned
    }
    class CostCentred {
        <<interface>>
        cost_centre_id
    }
    class Trip {
        partner
        partner_id
    }
    class PartnerLinks
    class CostCentreLinks
    class BudgetWarnings
    Trip ..|> CostCentred
    Energy ..|> CostCentred
    Maintenance ..|> CostCentred
    Expense ..|> CostCentred
    Vehicle ..|> CostCentred : default
    Partner "0..1" <-- "*" Trip : links
    CostCentre "0..1" <-- "*" CostCentred : names
    Vehicle "1" --> "*" Budget
    PartnerLinks ..> Partner : name, linked text, new
    CostCentreLinks ..> CostCentre : the pick, else the default
    BudgetWarnings ..> Budget : 80 and 100 per cent
```

## Documents and the inbox

A `Document` points at a Nextcloud file by `file_id`.
It hangs on the vehicle, or on one fill-up, maintenance record, expense or booking ([documents](../architecture.md#documents)).
`InboxService` lists the inbox files that no live Document references yet ([the inbox](../architecture.md#the-inbox)).

```mermaid
classDiagram
    class Document {
        file_id
        kind
        linked_type
        linked_id
    }
    class DocumentService
    class InboxService
    class OwnFiles
    class PreferencesService
    class VehicleAccess
    Vehicle "1" --> "*" Document : papers
    Document "*" --> "0..1" Energy : linked
    Document "*" --> "0..1" Maintenance : linked
    Document "*" --> "0..1" Expense : linked
    Document "*" --> "0..1" Booking : linked
    DocumentService --> Document : attaches, detaches, restores
    DocumentService ..> OwnFiles : find
    InboxService ..> PreferencesService : inbox_folder
    InboxService ..> VehicleAccess : reachable
    InboxService ..> Document : leaves out attached files
    InboxService ..> OwnFiles : owns
```

## Import

An importer reads one tool's CSV export and proposes entries.
It writes nothing.
`ImportService` reads the file through `CsvReader`, marks `Duplicates`, and writes what the user agreed to through each entry service's `add()` ([import](../architecture.md#import)).

```mermaid
classDiagram
    class ImportService
    class Importers {
        get(key)
    }
    class IImporter {
        <<interface>>
        key()
        recordTypes()
        questions(recordType)
        propose(recordType, header, rows, answers)
    }
    class LubeLoggerImporter
    class SpritmonitorImporter
    class CsvReader {
        header
        separator
        rows()
    }
    class Cells
    class Values
    class Proposals
    class Proposal {
        kind
        fields
        row
        outcome
        reason
        column
    }
    class Duplicates
    ImportService --> Importers
    Importers "1" --> "*" IImporter
    IImporter <|.. LubeLoggerImporter
    IImporter <|.. SpritmonitorImporter
    ImportService ..> CsvReader : rows
    IImporter ..> Proposals : proposes
    Proposals "1" *-- "*" Proposal
    LubeLoggerImporter ..> Cells
    SpritmonitorImporter ..> Cells
    Cells ..> Values
    ImportService ..> Duplicates : marks
```

## Jurisdiction

A vehicle names its jurisdiction by key.
`Jurisdictions` resolves it, and falls back to `generic` for a key it does not know.
A part a jurisdiction lacks is null, and a report that needs it is unavailable ([contributing](../contributing.md#still-one-directory-per-country)).

```mermaid
classDiagram
    class Jurisdictions {
        get(key)
        endsMonth(templateKey)$
    }
    class IJurisdiction {
        <<interface>>
        key()
        currency()
    }
    class ILogbookRules {
        <<interface>>
        mandatoryFields(category)
        lockDelayDays()
    }
    class IRateProvider {
        <<interface>>
        vatRateAt(when)
        emissionFactorAt(energy, when)
        mileageRateAt(vehicleType, when)
        mileageUnit()
    }
    class IReportRenderer {
        <<interface>>
        render(report)
    }
    class IClaimRenderer {
        <<interface>>
        render(claim)
    }
    class IInspectionScheme {
        <<interface>>
    }
    class FahrtenbuchRenderer
    class LogbookRenderer
    class MileageClaimRenderer
    Vehicle ..> Jurisdictions : jurisdiction
    Jurisdictions "1" --> "*" IJurisdiction
    IJurisdiction --> "0..1" ILogbookRules
    IJurisdiction --> "0..1" IRateProvider
    IJurisdiction --> "0..1" IReportRenderer : logbook
    IJurisdiction --> "0..1" IClaimRenderer : mileage claim
    IJurisdiction --> "0..1" IInspectionScheme
    IReportRenderer <|.. FahrtenbuchRenderer
    IReportRenderer <|.. LogbookRenderer
    IClaimRenderer <|.. MileageClaimRenderer
```

Next: [Data model](data-model.md)
