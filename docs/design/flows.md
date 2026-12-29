# Flows

The key requests and jobs, step by step, from the browser, client or timer to the database and back.
The access check and the OCS request come first, because every other flow passes them.
Mappers are drawn as the database.
[The index](README.md) explains the notation.

## The access check

`VehicleGate::reach()` is the gate on a vehicle.
`VehicleGate::change()` is the second gate, on the Entry the route names.
Here, editing a fill-up ([access](../architecture.md#access), [authorization](../security.md#authorization)).

```mermaid
sequenceDiagram
    participant Controller as EnergyController
    participant Energy as EnergyService
    participant Gate as VehicleGate
    participant Access as VehicleAccess
    participant Groups as IGroupManager
    participant db as database
    Controller->>Energy: update(userId, uuid, fillUp, updated_at, fields)
    Energy->>Gate: reach(userId, LOG, uuid)
    Gate->>db: VehicleMapper::findByUuid(uuid)
    break no live vehicle has this uuid
        Gate-->>Controller: DoesNotExistException → 404
    end
    Gate->>Access: operations(userId, vehicle)
    alt the caller is an erased account's pseudonym
        Access-->>Gate: nothing
    else the caller is the vehicle's user_id
        Access-->>Gate: view, log, edit, delete, own, costs, take_now
    else anybody else
        Access->>Groups: getUserGroupIds(user)
        Access->>db: AccessMapper::findGrants(vehicle_id, userId, groupIds)
        Access-->>Gate: what the grants' roles cover together, take_now where a driver's grant allows it, costs too while costs_shared
    end
    break log is not among them
        Gate-->>Controller: AccessDeniedException → 403
    end
    Gate-->>Energy: the Vehicle, carrying may
    Energy->>db: VehicleMapper::hold, EnergyMapper::findOnVehicle(vehicle_id, fillUp)
    Energy->>Gate: change(userId, EDIT, vehicle, created_by)
    Gate->>Access: mayChange(userId, EDIT, vehicle, created_by)
    Note over Access: reads may off the vehicle, no query
    break neither edit, nor log on a fill-up the caller entered
        Gate-->>Controller: AccessDeniedException → 403
    end
    Energy->>db: EnergyMapper::updateChecked(fill-up, updated_at)
    Note over Energy: OdometerService::followEntry moves its Readings, in the same atomicRetry
    Energy-->>Controller: the row
```

A fill-up of another vehicle is not found, so it is a 404 too.
A booking passes `VehicleAccess::mayBooking()` in the second gate's place.

## A request with an app password

The same edit through the OCS door ([signing in](../api.md#signing-in)).
Nextcloud checks the password and the [rate limits](../api.md#rate-limits) before the app runs.
The statuses are in [answers](../api.md#answers), the token in [writes and tokens](../api.md#writes-and-tokens).

```mermaid
sequenceDiagram
    participant Client as client
    box Nextcloud server
        participant OCS as ocs/v2.php
        participant Dispatcher
        participant Security as SecurityMiddleware
        participant Limit as RateLimitingMiddleware
        participant Envelope as OCSMiddleware
    end
    participant Placeholder as PlaceholderMiddleware
    participant Controller as Ocs\EnergyController
    participant Energy as EnergyService
    Client->>OCS: PUT /ocs/v2.php/apps/nextfleet/api/v1/vehicles/{uuid}/energy/{fillUp}<br/>Basic auth, OCS-APIRequest: true, updated_at in the body
    OCS->>OCS: sign in with the app password
    OCS->>Dispatcher: the matched route
    Dispatcher->>Security: beforeController
    break no login, or a wrong or revoked app password
        Security-->>Client: 401
    end
    Note over Security: OCS-APIRequest: true passes the CSRF check
    Dispatcher->>Limit: beforeController
    break past UserRateLimit, 60 a minute for this method
        Limit-->>Client: 429
    end
    Dispatcher->>Placeholder: beforeController
    break a body field named like a path parameter, with another value
        Placeholder-->>Client: 400
    end
    Dispatcher->>Controller: update(uuid, fillUp, updated_at, …)
    Controller->>Controller: token(): updated_at, else 400
    Controller->>Energy: update(userId, uuid, fillUp, token, params)
    Note over Energy: the access check above
    alt written
        Energy-->>Controller: the row
        Controller-->>Dispatcher: DataResponse 200
    else updated_at is not the row's any more
        Energy-->>Controller: StaleUpdateException
        Controller-->>Dispatcher: DataResponse 412, conflict: true
    else not found, not allowed
        Controller-->>Dispatcher: OCSNotFoundException, OCSForbiddenException
    end
    Dispatcher->>Envelope: afterController, afterException
    Envelope-->>Client: the OCS envelope, its statuscode as the HTTP status
```

The web door is the same from the dispatcher on, with `EnergyController`, `EntryAnswers` and the session's `requesttoken`.

## A fill-up and its figures

### Saving it

The service writes the fill-up and its Readings under the vehicle's hold, in one transaction.
A retried create is answered, not written again ([retried creates](../api.md#retried-creates), [odometer rules](../architecture.md#odometer-rules)).
Once the transaction is done, it publishes an Activity Row ([activity rows](../architecture.md#activity-rows)).

```mermaid
sequenceDiagram
    actor User as Driver
    participant Sheet as EntrySheet
    participant Store as useVehiclesStore
    participant api as api.js
    participant Controller as EnergyController
    participant Energy as EnergyService
    participant Once
    participant Odometer as OdometerService
    participant Publisher
    participant db as database
    User->>Sheet: save
    Sheet->>Store: createEnergy(uuid, entry with client_uuid)
    Store->>api: recordEnergy(uuid, fill)
    api->>Controller: POST /apps/nextfleet/api/vehicles/{uuid}/energy
    Controller->>Energy: record(userId, uuid, params)
    Note over Energy: reach(userId, LOG, uuid), the access check
    Energy->>Once: of(fields, EnergyMapper), run()
    opt the request names a client_uuid
        Once->>db: EnergyMapper::findAnyByUuid(client_uuid)
    end
    break this vehicle has the client_uuid's row
        Once-->>Controller: AlreadyCreatedException → 200, the row as a fresh create answers it
    end
    break another row has the client_uuid
        Once-->>Controller: InvalidArgumentException → 400
    end
    critical atomicRetry
        Energy->>db: VehicleMapper::hold(vehicle_id)
        Energy->>Once: check()
        Energy->>Energy: add(): apply() reads each field
        Energy->>db: EnergyMapper::insert → fleet_energy
        Energy->>Odometer: followEntry(vehicle, userId as author and writer, ENERGY, id, filled_at, …, odo, second_odo, fresh)
        loop each counter the fill-up names
            Odometer->>db: OdoReadingMapper::insert → fleet_odo_readings
            Odometer->>db: OdoReadingMapper::findChain, flag() where a flag changes
            Odometer->>db: VehicleMapper::cacheOdoValue or cacheSecondValue, the counter's own
        end
    end
    Energy->>Publisher: publish(vehicle, ENTRY, kind energy and the uuid, userId)
    Note over Publisher: after the commit
    Publisher->>db: VehicleAccess::viewers() but the driver
    Publisher->>db: IManager::bulkPublish (Nextcloud 32) or publish per reader (31), the Activity app writes a copy each in oc_activity
    Energy-->>Controller: the row and its flags
    Controller-->>api: 201
    api-->>Store: the row
    Store->>api: getVehicle(uuid), for odo_value
    Sheet-->>User: closes, emits saved
```

A refused field is a 400, and the sheet stays open with what was typed.

### The figures it moves

After a save, the vehicle screen reloads its timeline and its header.
Both read the same segments from `ConsumptionService`, computed on read and never stored ([numbers](../architecture.md#numbers-consumption-cost-emissions)).

```mermaid
sequenceDiagram
    participant View as VehicleView
    participant Header as KpiHeader
    participant Timeline
    participant KpiController
    participant Kpi as KpiService
    participant Cost as CostService
    participant TimelineController
    participant Rows as TimelineService
    participant Consumption as ConsumptionService
    participant db as database
    View->>Header: reload()
    View->>Timeline: reload()
    par this period and the one before
        Header->>KpiController: GET …/vehicles/{uuid}/kpis?from&to&net
        KpiController->>Kpi: of(userId, uuid, params)
        Note over Kpi: reach(userId, VIEW, uuid)
        Kpi->>Cost: of(vehicle, from, to, net)
        Cost->>db: EnergyMapper, MaintenanceMapper, ExpenseMapper::findBetween
        Cost->>Consumption: distances(vehicle, periods), per counter
        Kpi->>Consumption: measuredOnEachCounter(), wallSide()
        Consumption->>db: EnergyMapper::findAllForVehicle, OdoReadingMapper::findOfSourceType, findResets
        Consumption->>Consumption: segmentsOnEachCounter()
        Kpi-->>Header: consumption, cost, measured, hours
    and the newest page
        Timeline->>TimelineController: GET …/vehicles/{uuid}/timeline
        TimelineController->>Rows: page(userId, uuid, type, cursor)
        Note over Rows: reach(userId, VIEW, uuid)
        Rows->>db: each kind's findBefore, OdoReadingMapper::findEntriesBefore
        Rows->>Consumption: ofEachCounter(vehicle), when the page has a fill-up
        Consumption->>db: the same chain reads
        Rows-->>Timeline: rows, each fill-up with consumption, next
    end
```

## A booking to its handover

A driver books, waits for the answer where the vehicle asks for one, takes the car, brings it back, and logs the trip from the booking.
Booking, answer and handover write `fleet_bookings` only.
A booking that somebody else makes or moves for its driver also notes in the open Outage that they were told, when its Status affects the booking ([a Status and its bookers](#a-status-and-its-bookers)).
The trip writes the Reading ([bookings](../architecture.md#bookings), [booking approval](../architecture.md#booking-approval)).
Each notice goes after the commit.
So does each step's Activity Row, beside the notice, and the trip's own row; the picture leaves them out ([activity rows](../architecture.md#activity-rows)).

```mermaid
sequenceDiagram
    actor Driver
    actor Approver as Owner or manager
    participant Controller as BookingController
    participant Booking as BookingService
    participant Notices as BookingNotices
    participant TripController
    participant Trip as TripService
    participant Odometer as OdometerService
    participant db as database
    Driver->>Controller: POST …/bookings, starts_at, ends_at, purpose
    Controller->>Booking: book(userId, uuid, fields)
    Note over Booking: reach(userId, LOG, uuid), an active vehicle
    Booking->>db: VehicleMapper::hold, BookingMapper::findLiveOverlapping(vehicle_id, starts_at, ends_at)
    break a booked or out booking holds part of the span
        Booking-->>Controller: BookingConflictException → 409, that booking
    end
    Booking->>db: BookingMapper::insert, state booked, approval as approvalFor() says
    alt approval requested: the vehicle's rule or the owner's default asks, the driver no approver, not a take-now back by midnight that their grant allows
        Booking->>Notices: tellRequested(vehicle, booking)
        Notices->>Notices: notify the owner and the managers, whatever the list says
    else no answer needed
        opt made for the driver: an approver posted it with the driver's user_id
            Booking->>Notices: tellBookedFor(vehicle, booking)
            Notices->>Notices: notify the driver with a Seen action, and answer who was told
        end
        Booking->>Notices: tell(vehicle, booking, booked or taken, maker, told)
        Notices->>db: BookingRecipientMapper::findByVehicle
        Notices->>Notices: notify each row's people that hear the event, or the owner of an empty list if booking_notices does, each who sees the vehicle once, not the maker nor who was told
    end
    Booking-->>Controller: 201, the booking with may
    opt made for the driver
        Driver->>Controller: POST …/bookings/{booking}/seen
        Controller->>Booking: seen(userId, uuid, booking)
        Booking->>db: VehicleMapper::hold, BookingMapper::updateChecked, seen_at once
    end
    opt approval requested
        Approver->>Controller: POST …/bookings/{booking}/approve, ask or decline, updated_at, comment
        Controller->>Booking: answer(userId, uuid, booking, token, answer, fields)
        Note over Booking: reach(userId, EDIT, uuid), state booked, waits(), before ends_at
        Booking->>db: VehicleMapper::hold, BookingMapper::updateChecked, approval, approval_by, approval_comment
        Note over Booking: declined is state cancelled
        Booking->>Notices: tellAnswered(vehicle, booking, approver)
        Notices->>Notices: the driver's notice of the answer, in place of the one before
        Booking->>Notices: tellSettled(vehicle, booking, heard, approver)
        Note over Notices: approved: the list hears booked
        opt asked back
            Driver->>Controller: PUT …/bookings/{booking}, updated_at, a new span or purpose
            Controller->>Booking: change(userId, uuid, booking, token, fields)
            Booking->>db: BookingMapper::updateChecked, approval requested
            Booking->>Notices: tellRequested(vehicle, booking)
        end
        Note over Booking: PendingJob declines a request still waiting at ends_at
    end
    Driver->>Controller: POST …/bookings/{booking}/check-out, odo, level, notes, updated_at
    Controller->>Booking: checkOut(userId, uuid, booking, fields, token or null)
    Booking->>db: VehicleMapper::hold, BookingMapper::findOnVehicle
    Note over Booking: VehicleAccess::mayBooking(), the token if sent, state booked, not waiting, before ends_at
    Booking->>db: BookingMapper::findOut, findLiveOverlapping for an early start
    break another booking is out, or an early start meets a live one
        Booking-->>Controller: 409, that booking
    end
    Booking->>db: BookingMapper::updateChecked, state out, out_at, out_odo, out_level, out_notes, out_by
    Booking-->>Controller: 200
    Driver->>Controller: POST …/bookings/{booking}/check-in, odo, level, notes, updated_at
    Controller->>Booking: checkIn(userId, uuid, booking, fields, token or null)
    Booking->>db: VehicleMapper::hold, BookingMapper::findOnVehicle
    Note over Booking: VehicleAccess::mayBooking(), the token if sent, state out
    Booking->>db: BookingMapper::updateChecked, state returned, in_at, in_odo, in_level, in_notes, in_by
    Booking->>Notices: tell(vehicle, booking, returned, driver)
    Booking-->>Controller: 200, the booking with trip_draft
    Driver->>TripController: POST …/trips, the draft's fields, booking_uuid
    TripController->>Trip: record(userId, uuid, fields)
    critical atomicRetry
        Trip->>db: VehicleMapper::hold, TripMapper::insert
        opt a kept logbook
            Trip->>db: AuditMapper::insert
        end
        Trip->>Odometer: fromTrip(vehicle, trip)
        Odometer->>db: the trip's Readings, settled
        Trip->>Booking: tie(userId, vehicle, booking_uuid, trip)
        Booking->>db: BookingMapper::findOnVehicle
        Note over Booking: VehicleAccess::mayBooking()
        break no such booking 404, not the caller's 403, not returned or has its trip 409
            Booking-->>TripController: the exception, the trip rolled back
        end
        Booking->>db: BookingMapper::updateChecked, trip_id
    end
    TripController-->>Driver: 201, the trip
```

The handover's token is optional: without it, the state alone decides ([writes and tokens](../api.md#writes-and-tokens)).
Check-in works on any lifecycle.
A cancel by anybody but the booker notifies the booker.
A cancel by the driver of a booking made for them notifies its maker.

## A Status and its bookers

A manager sets a Status, and each booker it affects is told once ([status notices](../architecture.md#status-notices)).
Whom to tell is chosen inside the write, and the notice goes after the commit.
A moved `expected_back` runs the same two steps in `update()`, and a booking that somebody else makes or moves for its driver in `BookingService::book()` and `change()`, through `chooseBookedFor()`.

```mermaid
sequenceDiagram
    actor Manager as Owner or manager
    participant Controller as OutageController
    participant Outage as OutageService
    participant Notices as OutageNotices
    participant Publisher
    participant Manage as IManager
    participant db as database
    Manager->>Controller: POST …/outages, status, started_at_off, replaces and updated_at for a switch
    Controller->>Outage: set(userId, uuid, fields)
    Note over Outage: reach(userId, EDIT, uuid)
    critical atomicRetry
        Outage->>db: VehicleMapper::hold, OutageMapper::findOpenAmong
        break one is open and replaces does not name it
            Outage-->>Controller: OutageConflictException → 409, that outage
        end
        break the one to replace is another by now, or has changed
            Outage-->>Controller: StaleUpdateException → 412
        end
        Outage->>db: OutageMapper::findOverlapping, 409 when the start meets a past one
        opt a switch
            Outage->>db: OutageMapper::updateChecked, the open one ends where the new one starts, told goes along
        end
        Outage->>Notices: choose(vehicle, outage, userId)
        Notices->>db: BookingMapper::findAnyByIds(told), findSpanning from now
        Note over Notices: booked, Outage::affects(), one per booker who sees the vehicle, not the setter nor who was told
        Notices-->>Outage: the bookings, their ids added to told
        Outage->>db: OutageMapper::insert
    end
    Outage->>Notices: tell(vehicle, bookings)
    loop each booking
        Notices->>Manage: markProcessed the booker's older one, notify
    end
    Outage->>Publisher: publish(vehicle, workshop or defective, the outage's uuid, userId)
    Outage-->>Controller: 201, the outage
```

`Notifier::outOfUse()` words the notice when it is read, and drops one that no longer stands ([status notices](../architecture.md#status-notices) says when).

## A partner merge

The owner merges one partner record into another.
Each trip keeps its text and moves only its link, on the trail where a logbook is kept, and the Fahrtenbuch shows no new line ([concurrency](../architecture.md#concurrency), [the Fahrtenbuch export](../architecture.md#the-fahrtenbuch-export)).
A delete runs the same way, with the record's own tombstone as the target.

```mermaid
sequenceDiagram
    actor Owner
    participant Ctl as PartnerController
    participant Svc as PartnerService
    participant Trips as TripService
    participant db as database
    Owner->>Ctl: POST /api/partners/{record}/merge, into, updated_at
    Ctl->>Svc: merge(user, uuid, updated_at, into)
    critical atomicRetry
        Svc->>db: PartnerMapper::findByUuid, the caller's list only
        break updated_at is not the record's
            Svc-->>Ctl: StaleUpdateException
        end
        Svc->>db: VehicleMapper::hold each owned vehicle and each that links the record, in id order
        Svc->>db: PartnerMapper::findByUuid(into), the caller's list only
        Svc->>db: TripMapper::findAnyLinking(record), voided trips too
        loop each trip
            Svc->>Trips: relink(user, vehicle, trip, into)
            Trips->>db: TripMapper::relink, partner_id, a new updated_at if the trip is live
            opt the trip is in a logbook somebody keeps
                Trips->>db: AuditMapper::insert edited, partner_uuid old and new, late false
            end
        end
        Svc->>db: PartnerMapper::softDelete, name ERASED, no address, no note
    end
    Svc-->>Ctl: the record merged into
    Ctl-->>Owner: 200
```

## The reminder round

`ReminderJob` runs hourly: first `NotificationService`, then `BudgetWarnings`, then `MailService` ([the reminder engine](../architecture.md#reminder-engine)).

### The notifications

Each vehicle is evaluated under its hold, one transaction each.
A receipt is claimed before the send, and the send waits for the commit.

```mermaid
sequenceDiagram
    participant Cron as Nextcloud cron
    participant Job as ReminderJob
    participant Notices as NotificationService
    participant Engine as ReminderEngine
    participant Users as IUserManager
    participant Manager as IManager
    participant db as database
    Cron->>Job: run(), every 3600 s
    Job->>Notices: sweep()
    Notices->>db: VehicleMapper::findReminded()
    loop each vehicle not disposed, with a live reminder
        critical atomic
            Notices->>db: VehicleMapper::hold, findByUuid, OdoReadingMapper::findNewestAtOrBefore(MAIN)
            Notices->>db: ReminderRecipientMapper::findByVehicle, none while laid_up
            Notices->>db: ReminderMapper::findByVehicle
            loop each reminder
                Notices->>Engine: evaluate(reminder, today, odo)
                Engine-->>Notices: state, point
                opt the state changed
                    Notices->>db: ReminderMapper::updateChecked, state
                end
                alt no point, and the state moved
                    Note over Notices: queues withdraw(reminder)
                else a point
                    loop each recipient
                        Notices->>Users: userExists(user_id)
                        Notices->>db: ReminderReceiptMapper::claim(reminder, point, APP, user_id)
                        Note over Notices: a new receipt queues a send
                    end
                end
            end
        end
        loop each queued send, after the commit
            Note over Notices: a queued withdraw: markProcessed for everybody
            Notices->>Manager: markProcessed, the recipient's older point
            Notices->>Manager: notify, the point and its parameters
            opt the send fails
                Notices->>db: ReminderReceiptMapper::forget(receipt)
            end
        end
    end
```

A failed vehicle or send is logged, and the round goes on.

### The budget warning

Only a budget of the year it is now in the owner's zone is held, one transaction each.
`warned` is the share told last; a raise lowers it, so a share is told again.

```mermaid
sequenceDiagram
    participant Job as ReminderJob
    participant Warnings as BudgetWarnings
    participant Cost as CostService
    participant Access as VehicleAccess
    participant Manager as IManager
    participant Mail as MailService
    participant db as database
    Job->>Warnings: sweep()
    Warnings->>db: BudgetMapper::findArmed(this year ±1, below 100)
    loop each budget
        Warnings->>db: VehicleMapper::findAnyById, no lock
        break deleted, disposed, or not the owner's current year
            Note over Warnings: next budget
        end
        critical atomic
            Warnings->>db: VehicleMapper::hold, findAnyById, BudgetMapper::findOnVehicle
            Warnings->>Cost: total(vehicle, 1 Jan to 1 Jan in the owner's zone, net)
            Cost-->>Warnings: spent
            opt share(amount, spent) above warned
                Warnings->>db: BudgetMapper::warn(share), updated_at stays
                Warnings->>Access: holders(vehicle, EDIT)
                Note over Warnings: queues a notice per holder, and a mail unless reminder_mail is off
            end
        end
        loop each queued send, after the commit
            Warnings->>Manager: markProcessed the budget's notice, notify the share
            Warnings->>Mail: budget(user, vehicle, year, share)
        end
    end
```

A failed budget or send is logged, and the round goes on; a failed send is not tried again.

### The digest

At most one mail a day per recipient, from 07:00 in their zone, with the points they have no mail receipt for, also when two runs meet.

```mermaid
sequenceDiagram
    participant Job as ReminderJob
    participant Mail as MailService
    participant Zone as UserZone
    participant Config as IConfig
    participant Engine as ReminderEngine
    participant Mailer as IMailer
    participant db as database
    Job->>Mail: digest()
    Mail->>db: VehicleMapper::findReminded(), with each recipient list
    Mail->>Config: getUserValueForUsers(digest_checked)
    loop each recipient, enabled, with an address
        Mail->>Zone: of(user_id)
        break before 07:00 their time, or this day checked with the same vehicles
            Note over Mail: next recipient
        end
        Mail->>db: HeldPreferences::change(digest_claimed): this run's claim, unless another's stands
        break another run's claim, under 15 minutes old
            Note over Mail: next recipient
        end
        Mail->>db: ReminderReceiptMapper::lastSent(user_id, MAIL)
        alt not mailed today, and a vehicle's reminder_mail falls today
            loop each such vehicle, one transaction each
                Mail->>db: VehicleMapper::hold, findByUuid, ReminderMapper::findByVehicle
                Mail->>db: OdoReadingMapper::findNewestAtOrBefore(MAIN)
                loop each reminder
                    Mail->>Engine: evaluate(reminder, today, odo)
                    Mail->>db: ReminderReceiptMapper::claim(reminder, point, MAIL, user_id)
                end
            end
            opt news
                Mail->>db: HeldPreferences::read(digest_claimed): still this run's claim, or the mail fails
                Mail->>Mailer: createEMailTemplate, send: ReminderWords lines under each VehicleWords::name
                Note over Mail: a vehicle linked only where the reader may view it
            end
            break the mail fails
                Mail->>db: ReminderReceiptMapper::forget(claimed), HeldPreferences::change(digest_claimed): given back
                Note over Mail: logged, next recipient, day not marked
            end
        end
        Mail->>db: HeldPreferences::change(digest_claimed): given back
        Mail->>Config: setUserValue(digest_checked, day and vehicles)
    end
```

### Reading a notice

A notice stores parameters.
`Notifier::prepare()` words them when read, and drops a notice that no longer stands.

```mermaid
sequenceDiagram
    actor Reader as Recipient
    participant Manager as IManager
    participant Notifier
    participant Access as VehicleAccess
    participant db as database
    Reader->>Manager: open the notifications
    Manager->>Notifier: prepare(notification, languageCode)
    Notifier->>db: VehicleMapper::findByUuid(vehicle)
    break the vehicle is gone
        Notifier-->>Manager: AlreadyProcessedException
    end
    Notifier->>Notifier: ReminderWords::line, the plate or VehicleWords::name
    Notifier->>db: ReminderMapper::findByVehicle, ReminderRecipientMapper::findByVehicle
    break the reminder is gone, done, dismissed, snoozed or moved on, or the reader is off the list
        Notifier-->>Manager: AlreadyProcessedException
    end
    Notifier->>Access: may(user, VIEW, vehicle)
    opt view
        Notifier->>Notifier: setLink, …/apps/nextfleet/?vehicle=uuid
    end
    Notifier-->>Manager: the worded notification
    Manager-->>Reader: plate: line
```

## Reading an Activity Row

A row stores ids.
The Activity app hands each row of the reader to `Provider::parse()` on every read: the stream, its API and a mail alike.
A row the provider refuses is dropped ([activity rows](../architecture.md#activity-rows)).

```mermaid
sequenceDiagram
    actor Reader
    participant Activity as activity app
    participant Provider
    participant Access as VehicleAccess
    participant db as database
    Reader->>Activity: open the stream, filter NextFleet
    Activity->>db: oc_activity, the reader's copies of the five types
    loop each row
        Activity->>Provider: parse(language, event)
        Note over Provider: each lookup below serves the same reader for a minute
        Provider->>db: VehicleMapper::findAnyById(object_id)
        Provider->>Access: groupIdsNow(reader), the groups from their backends
        Provider->>Access: operationsNow(reader, vehicle, groups)
        break the vehicle is in the trash, or the reader has no view
            Provider-->>Activity: UnknownActivityException, the row is dropped
        end
        opt a booking, an entry, an import, a reminder or a Status
            Provider->>db: the record by its uuid on the vehicle, live and not voided
        end
        break the record is gone or voided, the import undone, another's Expense without costs
            Provider-->>Activity: UnknownActivityException, the row is dropped
        end
        Provider->>Provider: VehicleWords::name, the actor from the actor parameter, display names, the span
        Provider-->>Activity: the rich subject, the link …/apps/nextfleet/?vehicle=uuid
    end
    Activity-->>Reader: the rows
```

## An import

Two requests, nothing kept between them: the import sends the preview's body again with the file's `etag` ([import](../architecture.md#import), [domain](domain.md#import)).

### The preview

```mermaid
sequenceDiagram
    actor User as Manager
    participant Sheet as ImportSheet
    participant Controller as ImportController
    participant Import as ImportService
    participant Files as OwnFiles
    participant Reader as CsvReader
    participant Importer as IImporter
    participant Duplicates
    participant db as database
    User->>Sheet: pick a CSV in Files
    Sheet->>Controller: POST …/import/preview, file_id, importer, record_type, units, tz, answers
    Controller->>Import: preview(userId, uuid, fields)
    Note over Import: reach(userId, EDIT, uuid), not disposed, Importers::get(importer)
    Import->>Files: find(userId, file_id)
    break not the caller's own file
        Files-->>Controller: DoesNotExistException → 404
    end
    Import->>Files: open(file)
    Import->>Reader: open(stream), rows()
    break past a cap, or not text: the whole file
        Reader-->>Controller: ImportRefusedException → 422, reason and row
    end
    Import->>Importer: columns(), propose(record_type, header, rows, answers)
    Importer-->>Import: Proposals: each row new or unreadable, the open questions
    Import->>db: each kind's findBetween, the file's days and two either side
    Import->>Duplicates: of(live), mark(proposals)
    Import-->>Controller: columns, questions, counts, reasons, 50 proposals, etag
    Controller-->>Sheet: 200
    Sheet-->>User: the counts and the questions
```

A file being written is a 423.
Each answer previews again.

### The import

```mermaid
sequenceDiagram
    actor User as Manager
    participant Sheet as ImportSheet
    participant Store as useVehiclesStore
    participant Controller as ImportController
    participant Import as ImportService
    participant Odometer as OdometerService
    participant Entries as EnergyService, MaintenanceService, ExpenseService
    participant db as database
    User->>Sheet: import
    Sheet->>Store: runImport(uuid, the preview's body and etag)
    Store->>Controller: POST …/import, through api.js
    Controller->>Import: import(userId, uuid, fields)
    break the etag moved
        Import-->>Controller: FileChangedException → 409, the sheet previews again
    end
    Import->>Import: propose() again, the file read again
    Import->>Import: OwnFiles::find again
    break the etag moved while it was read
        Import-->>Controller: FileChangedException → 409
    end
    break a question is open
        Import-->>Controller: 400
    end
    critical AfterCommit::run
        Import->>db: VehicleMapper::hold(vehicle_id)
        loop own(), each try of this request
            Import->>db: findAnyByUuids, the try's derived uuids
        end
        Import->>db: each kind's findBetween, duplicates marked again
        break a try within the hour is whole: a retry, or a twin that waited
            Import-->>Controller: its rows as created, writing nothing
        end
        Import->>db: the vehicle again, refuseMovedUnits
        break its units moved since the file was read
            Import-->>Controller: UnitsChangedException → 412 units_changed, the store reads the vehicle, the sheet previews again
        end
        Import->>Odometer: batch(vehicle, write)
        loop each row counted as creates
            Import->>Entries: add(vehicle, userId, fields, the free try's uuid)
            Entries->>db: insert, its Readings
        end
        Odometer->>db: settle(), each chain once
        Import->>db: BaseMapper::restamp, each written row
    end
    Import-->>Controller: counts, created as type and uuid
    Controller-->>Store: 200
    Note over Store: getVehicle(uuid), the vehicle read again
    Sheet-->>User: closes, UndoToast shows the counts and an undo
```

An odometer row goes through `OdometerService::add()`.
A refused row stops the whole import.
`occ nextfleet:import` makes the same two calls.

## A unit change

The owner says, unit by unit, whether the numbers are relabelled or converted ([the unit change](../architecture.md#the-unit-change)).
The preview runs the same steps and writes nothing.

```mermaid
sequenceDiagram
    actor Owner
    participant Sheet as UnitSheet
    participant Store as useVehiclesStore
    participant Controller as UnitController
    participant Change as UnitChange
    participant Rows as MeasuredRows
    participant Odometer as OdometerService
    participant db as database
    Owner->>Sheet: the new units, relabel or convert each, Preview
    Sheet->>Controller: GET …/units/preview
    Controller-->>Sheet: the last Reading, fill-up and tank before and after, values, unfit trips
    Owner->>Sheet: Change units
    Sheet->>Store: changeUnits(uuid, asked)
    Store->>Controller: POST …/units, updated_at
    Controller->>Change: change(userId, uuid, updated_at, fields)
    Note over Change: reach(userId, OWN, uuid)
    critical one transaction
        Change->>db: VehicleMapper::hold(vehicle_id), the vehicle read again
        break the vehicle went to another owner since reach()
            Change-->>Controller: AccessDeniedException → 403
        end
        break the vehicle went to the trash since reach()
            Change-->>Controller: DoesNotExistException → 404
        end
        break the vehicle moved since the sheet read it
            Change-->>Controller: StaleUpdateException → 412, the store reads the vehicle again
        end
        Note over Change: ask(): h and m3 relabel only
        break a conversion under Logbook mode, or of a counter with trips from a mode period
            Change-->>Controller: 400 logbook_kept
        end
        Change->>Rows: each converted row, deleted ones too
        Change->>db: VehicleMapper::updateChecked, the units and the tank
        Change->>Rows: rewrite each row, checked against its token
        Change->>Odometer: settleMain(vehicle)
        Change->>db: an audit row for the vehicle, one for each converted row
    end
    Controller-->>Store: 200, the vehicle and the change's id
    opt the answer was lost, or a retry after it got 412
        Store->>Controller: GET …/vehicles/{uuid}
        Controller-->>Store: the vehicle, unit_change the newest change's id
        Note over Store: a new unit_change, the units as held with those sent put in, is this change
    end
    Store-->>Owner: UndoToast offers Undo until a value in a unit changes
```

The undo, `POST …/units/undo` with that id, refuses once another change came after it, reads the audit rows of the change and writes each value back in the same way, until a value in one of the vehicle's units changes ([the unit change](../architecture.md#the-unit-change) lists what ends it).
`occ nextfleet:units` calls `changeOf()` and `undoOf()` with no access check.

## A personal data export

*user_migration* exports an account through `FleetMigrator` ([personal data export](../architecture.md#personal-data-export)).

```mermaid
sequenceDiagram
    participant Migration as user_migration
    participant Migrator as FleetMigrator
    participant Tables as AccountTables
    participant Access as VehicleAccess
    participant Destination as IExportDestination
    participant db as database
    Migration->>Migrator: export(user, destination, output)
    Migrator->>Tables: all()
    loop each table that names an account
        Migrator->>db: the table's mapper, findNaming(uid), deleted rows too
        loop each row
            alt AUTHORED, or not written by the account
                Migrator->>Migrator: every column as stored
            else written by the account on a vehicle
                Migrator->>Access: may(uid, readWith(uid, row), vehicle)
                Note over Migrator: refused: uuid, created_by, created_at and withheld, in the account's language
            end
            Note over Migrator: a kept row drops the money and reminder state the app hides from the account
        end
        Migrator->>Destination: addFileContents(nextfleet/table.json)
    end
    Migration->>Migrator: import(user, source, output)
    Migrator-->>Migration: a line saying NextFleet does not restore
```

The import reads nothing and writes nothing, so another app's import runs on.

Next: [Lifecycles](lifecycles.md)
