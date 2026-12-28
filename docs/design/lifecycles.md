# Lifecycles

The states a row goes through, and the calls that move it.
A state is spelled as stored.
The line below it names the constant that holds it.
[The index](README.md) explains the notation.

## A reminder

`state` in `fleet_reminders`.
Each sweep stores what `ReminderEngine::evaluate()` returns, so a sweep may skip a state, and an edit or a corrected Reading may move it back.
Done and dismissed end the occurrence.
A recurring reminder starts the next one instead ([the reminder engine](../architecture.md#reminder-engine)).

```mermaid
stateDiagram-v2
    state "open" as open {
        state "byDate, byOdo" as axes {
            state "planned<br/>Reminder::PLANNED" as planned
            state "warned<br/>Reminder::WARNED" as warned
            state "due<br/>Reminder::DUE" as due
            state "overdue<br/>Reminder::OVERDUE" as overdue
            [*] --> planned
            planned --> warned : sweep, a warning point reached
            planned --> due : sweep, due with no warning before
            warned --> due : sweep, due_date or due_odo reached
            due --> overdue : sweep, the day after due_date
        }
        state "snoozed<br/>Reminder::SNOOZED<br/>until snoozed_until" as snoozed
        axes --> snoozed : snooze
        snoozed --> snoozed : snooze
        snoozed --> axes : sweep once snoozed_until starts at snoozed_off
    }
    state "done<br/>Reminder::DONE" as done
    state "dismissed<br/>Reminder::DISMISSED" as dismissed
    [*] --> open : create
    open --> open : dismiss, closeBy or restoreBy, it recurs, next occurrence
    open --> open : takeBack on top, it recurs, occurrence of the kept due
    open --> open : moveBy, it recurs, occurrence stays
    open --> dismissed : dismiss, it does not recur
    open --> done : closeBy or restoreBy, it does not recur
    done --> open : takeBack of the close that did it, it does not recur
```

The close steps are `ReminderCloses`'s.
`closeBy` is a maintenance record that names the reminder.
`restoreBy` is the undo of its delete: it starts the occurrence after the one the record closed, at the due that close set (`ReminderEngine::reclose`).
It counts the due from the record's own day and counter for a record from before, and on an axis the reminder now recurs by where a one-off close set none (`ReminderEngine::recurred`).
A close that sets no due the reminder now recurs by starts nothing: the record keeps its link, and the reminder stays where it is.
`takeBack` runs when the record is deleted or no longer names the reminder.
Only the record on top steps a recurring reminder back, to the occurrence of the due it kept (`ReminderEngine::retreat`); a lower record hands what it kept to the record above and leaves the reminder as it is.
A one-off opens again only for the record whose close made it done; a close made before it stopped recurring leaves it done.
A one-off's close is never the record above: taking it back reopens its own occurrence.
`moveBy` runs when the record's day or counter changes.
Delete and restore leave `state` as it is.

## A booking

`state` in `fleet_bookings`.
Only `booked` and `out` hold the vehicle (`Booking::LIVE`).
Nothing leaves `cancelled` or `returned` ([bookings](../architecture.md#bookings)).

```mermaid
stateDiagram-v2
    direction LR
    state "booked<br/>Booking::BOOKED" as booked
    state "out<br/>Booking::OUT<br/>out_at, out_odo, out_level" as out
    state "returned<br/>Booking::RETURNED<br/>in_at, in_odo, in_level" as returned
    state "cancelled<br/>Booking::CANCELLED" as cancelled
    [*] --> booked : book
    booked --> booked : change, while the booker holds log
    booked --> cancelled : cancel, decline, lapse, or PendingJob at ends_at while it waits
    booked --> out : checkOut, while the booker holds log, not while it waits for approval
    out --> returned : checkIn
    returned --> returned : tie, trip_id set by TripService
```

## A booking's approval

`approval` in `fleet_bookings`, beside `state`.
`requested`, `asked` and `approved` mean something only while the state is `booked`; `declined` stays on the booking it cancelled, and the list shows it as **Declined**.
A cancel keeps the last one as history ([booking approval](../architecture.md#booking-approval)).
`requested` and `asked` wait (`Booking::OPEN`): the booking holds its span, but `checkOut` refuses it.
An approver is the owner or a manager (`VehicleAccess::mayApprove`).

```mermaid
stateDiagram-v2
    state "null<br/>nobody asked" as none
    state "requested<br/>Booking::REQUESTED" as requested
    state "asked<br/>Booking::ASKED<br/>with approval_comment" as asked
    state "approved<br/>Booking::APPROVED" as approved
    state "declined<br/>Booking::DECLINED<br/>state cancelled" as declined
    [*] --> none : book, no approval asked, or take it now back by midnight, not blocked
    [*] --> requested : book, approval on, by anyone but an approver
    [*] --> approved : book, approval on, by an approver
    none --> requested : change of span, approval turned on since, unless taken now
    none --> approved : the same, by an approver, unless taken now
    requested --> approved : approve, or a change of span by an approver
    requested --> asked : ask back
    requested --> requested : change of span by the booker
    asked --> asked : ask back again
    asked --> approved : approve, or a change of span by an approver
    asked --> requested : change by the booker, a new purpose too
    requested --> declined : decline, or PendingJob at ends_at
    asked --> declined : decline, or PendingJob at ends_at
    approved --> requested : change of span, by anyone but an approver, unless taken now
    approved --> approved : change of span by an approver
    requested --> approved : approval turned off
    asked --> approved : approval turned off
```

Approval turns on or off by the vehicle's rule, or by the owner's default while the vehicle follows it.
Every arrow into `approved` or `asked` other than a new booking needs a booker who still holds `log`: without it, an approve, an ask back and a change are refused, and approval turned off cancels the booking as a lapse does, `approval` kept as history ([bookings](../architecture.md#bookings)).

A new purpose alone leaves `approved` as it is.
A change of span by the booker to one *Take it now* would make, back by midnight, leaves `none` and `approved` as they are ("unless taken now"); a request stays one.
`PendingJob` declines by nobody and with no comment.
`declined` is the end: the booking is `cancelled`, so nothing changes it again.

## A vehicle

`lifecycle` in `fleet_vehicles`.
Any state may follow any other.
Deleting sets `deleted_at` and leaves `lifecycle` as it is.

```mermaid
stateDiagram-v2
    direction LR
    state "active<br/>Vehicle::ACTIVE" as active
    state "laid_up<br/>Vehicle::LAID_UP" as laid_up
    state "disposed<br/>Vehicle::DISPOSED<br/>with disposed_at" as disposed
    [*] --> active : create, unless the request names another
    active --> laid_up : update
    laid_up --> active : update
    active --> disposed : update
    disposed --> active : update
    laid_up --> disposed : update
    disposed --> laid_up : update
```

## A vehicle's Status

`status` in `fleet_outages`, on the row without an `ended_at`.
It stands beside `lifecycle` and moves with it only at `disposed`.
A switch ends one row and starts the next at the same moment, so each stay is a row of its own ([data model](../architecture.md#data-model)).

```mermaid
stateDiagram-v2
    direction LR
    state "null<br/>Ready, no open Outage" as none
    state "workshop<br/>Outage::WORKSHOP<br/>with workshop, expected_back" as workshop
    state "defective<br/>Outage::DEFECTIVE" as defective
    [*] --> none : create the vehicle
    none --> workshop : set, or restore of an open one
    none --> defective : set, or restore of an open one
    workshop --> defective : set, replaces the open one
    defective --> workshop : set, replaces the open one
    workshop --> workshop : update
    defective --> defective : update
    workshop --> none : end, delete, or endDisposed
    defective --> none : end, delete, or endDisposed
```

`set` and the `restore` of an open Outage are refused on a disposed vehicle.
No job moves a Status: a passed `expected_back` leaves it as it is.

## A receipt in the inbox

No column holds this state: `InboxService` works it out on each read.
The app never moves a file ([the inbox](../architecture.md#the-inbox)).

```mermaid
stateDiagram-v2
    direction LR
    state "waiting<br/>listed by InboxService" as waiting
    state "attached<br/>a fleet_documents row, deleted_at null" as attached
    [*] --> waiting : the file lands in inbox_folder
    waiting --> attached : attach
    attached --> waiting : detach, or its vehicle deleted or no longer reached
    waiting --> attached : restore, or its vehicle restored or reached again
    waiting --> [*] : moved out of the folder or deleted in Files
```

## A grant

A row in `fleet_access`.
A revoke sets `deleted_at`, and nothing restores it: granting again writes a new row.
A grant whose grantee was gone by the commit is deleted outright ([access](../architecture.md#access)).

```mermaid
stateDiagram-v2
    direction LR
    state "live<br/>deleted_at null<br/>role manager, driver or viewer" as live
    state "revoked<br/>deleted_at set" as revoked
    [*] --> live : grant, or transfer for a former owner who still exists
    live --> live : change, or grant to the same grantee
    live --> revoked : revoke, leave, revokeAll, forgetGroup
    live --> revoked : transfer, the new owner's own grant
    live --> [*] : grant, the grantee gone by its commit
```

Next: [Architecture](../architecture.md), or back to the [index](README.md).
