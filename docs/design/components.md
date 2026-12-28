# Components

Which part calls which, for someone who looks for where a change goes.
The backend by layer and area, then the frontend, then one request through both.
[The index](README.md) explains the notation.

## Backend

### Layers

Controller → Service → QBMapper → Entity ([stack and layers](../architecture.md#stack-and-layers)).
Every rule lives in a service.
Both controller doors only turn a request into a call and a refusal into a status.

```mermaid
flowchart TB
    subgraph doors["«layer» controllers"]
        Placeholder["«component»<br/>PlaceholderMiddleware"]
        Controller["«component»<br/>Controller<br/>EntryAnswers, ImportAnswers"]
        Ocs["«component»<br/>Controller\Ocs<br/>OcsAnswers"]
    end
    subgraph rules["«layer» services"]
        Service["«component»<br/>Service"]
        Jurisdiction["«component»<br/>Jurisdiction<br/>Jurisdictions, De, Generic"]
        Import["«component»<br/>Import<br/>Importers, CsvReader, Proposals"]
        Exception["«component»<br/>Exception"]
    end
    subgraph storage["«layer» persistence"]
        Mappers["«component»<br/>Db mappers<br/>BaseMapper extends QBMapper"]
        Entities["«component»<br/>Db entities<br/>BaseEntity extends Entity"]
        Migration["«component»<br/>Migration"]
    end
    db[("«device»<br/>database<br/>oc_fleet_*")]
    Placeholder -.->|before every controller| Controller & Ocs
    Controller & Ocs --> Service
    Controller & Ocs -->|answer| Exception
    Service -->|throws| Exception
    Service --> Jurisdiction & Import
    Service --> Mappers
    Mappers --> Entities
    Mappers -->|IDBConnection| db
    Migration -->|ISchemaWrapper| db
```

`PlaceholderMiddleware` refuses a body field named like a path placeholder before either controller runs.

### Other doors into the services

Nextcloud also calls the app through the interfaces `Application` registers, the jobs, commands and repair steps in `appinfo/info.xml`, and the jobs the app queues itself.
Some of them read the mappers directly, as an admin or as Nextcloud, where no user's access applies.

```mermaid
flowchart LR
    NC["«component»<br/>Nextcloud server"]
    subgraph nextfleet
        Controllers["«component»<br/>Controller, Controller\Ocs"]
        Jobs["«component»<br/>BackgroundJob<br/>ReminderJob, PendingJob,<br/>GrantNoticeJob, ForgetMemberJob,<br/>ErasureAgainJob, SystemRowJob,<br/>ActivityErasureJob"]
        Commands["«component»<br/>Command<br/>nextfleet:*"]
        Listeners["«component»<br/>Listener<br/>UserDeletedListener,<br/>GroupDeletedListener,<br/>GroupMemberAddedListener,<br/>GroupMemberRemovedListener"]
        Notifier["«component»<br/>Notification\Notifier"]
        Search["«component»<br/>VehicleSearchProvider"]
        Widget["«component»<br/>DueWidget"]
        Migrator["«component»<br/>FleetMigrator"]
        Activity["«component»<br/>Activity<br/>Publisher, Provider, Erasure,<br/>Setting, Filter"]
        Repair["«component»<br/>Repair<br/>ErasedPseudonyms,<br/>StrangerRecipients,<br/>UnlinkedPartners,<br/>LapsedBookings,<br/>ReadingAuthors,<br/>InspectionMonthEnds"]
        Service["«component»<br/>Service"]
        Mappers["«component»<br/>Db mappers"]
    end
    NC -->|HTTP| Controllers
    NC -->|cron| Jobs
    NC -->|occ| Commands
    NC -->|events| Listeners
    NC -->|INotifier| Notifier
    NC -->|IProvider| Search
    NC -->|IAPIWidgetV2| Widget
    NC -->|IMigrator| Migrator
    NC -->|"Activity IProvider"| Activity
    NC -->|IRepairStep| Repair
    Controllers & Jobs & Commands & Listeners & Notifier & Search & Widget & Migrator & Repair & Activity --> Service
    Service -->|"publish()"| Activity
    Jobs & Commands & Listeners & Notifier & Migrator & Activity --> Mappers
```

### Services by area

Each area is a sub-namespace of `lib/Service`, named under its heading.
Its diagram also draws the classes of other areas that call into it or that it calls.
A class that could fit two areas lives in the one its main caller is in, unless its words are the other area's: `ReminderCloses` has one caller, `MaintenanceService`, but speaks of nothing but reminders, so it lives in `Service\Reminders`.
`Service\Support` holds the helpers every area uses: the pure `Field`, `Csv` and `LocalYear`, and `Catalogues`, the app's words in a language no request gives.

An arrow is a service another one gets in its constructor.
An unlabelled arrow into `VehicleGate` is a call of `reach()`.
Mappers, `OCP` interfaces and the small helpers of `lib/Service` are left out.

#### Writes pass the gate

In `Service\Entries`.
Every service that writes for a user reaches the vehicle through `VehicleGate::reach()`, the one access check ([access](../architecture.md#access)).
An Entry with a counter settles it through `OdometerService` ([odometer rules](../architecture.md#odometer-rules)).

```mermaid
flowchart LR
    Trip["TripService"]
    Energy["EnergyService"]
    Maintenance["MaintenanceService"]
    Expense["ExpenseService"]
    ImportSvc["ImportService"]
    Booking["BookingService"]
    Document["DocumentService"]
    Reminder["ReminderService"]
    Recipient["RecipientService"]
    Grant["GrantService"]
    Preferences["PreferencesService"]
    Odometer["OdometerService"]
    Vehicle["VehicleService"]
    Gate["VehicleGate"]
    Access["VehicleAccess"]
    Gaps["Gaps"]
    Periods["LogbookPeriods"]
    ImportSvc --> Energy & Maintenance & Expense
    Trip & Energy & Maintenance & ImportSvc --> Odometer
    Trip --> Booking & Gaps & Periods
    Maintenance --> Closes["ReminderCloses"]
    Closes -->|"findOpen(), reevaluate()"| Reminder
    Trip & Energy & Maintenance & Expense & ImportSvc & Booking & Document & Reminder & Recipient & Grant & Odometer & Vehicle --> Gate
    Preferences -->|the owner's default for bookings| Vehicle
    Vehicle -->|"approveWaiting()"| Booking
    Reminder -->|"list()"| Vehicle
    Gate & Vehicle --> Access
    Booking & Document & Recipient & Grant --> Access
    Outage["OutageService"] --> Gate
    Vehicle -->|"endDisposed()"| Outage
```

#### The owner's lists and budgets

In `Service\Pool`.
`PartnerLinks` and `CostCentreLinks` find the partner and the cost centre an entry names, in the vehicle owner's lists ([ADR 0013](../adr/0013-a-partner-is-a-record-the-trip-keeps-its-text.md)).
`PartnerService` and `CostCentreService` keep the lists, and only the owner writes them.
A merge or a delete of a partner moves the trips' links through `TripService`, so each move is on the trail ([concurrency](../architecture.md#concurrency)).

```mermaid
flowchart LR
    Trip["TripService"]
    Energy["EnergyService"]
    Maintenance["MaintenanceService"]
    Expense["ExpenseService"]
    Booking["BookingService"]
    Vehicle["VehicleService"]
    Gate["VehicleGate"]
    PartnerLinks["PartnerLinks"]
    CentreLinks["CostCentreLinks"]
    Partner["PartnerService"]
    Centre["CostCentreService"]
    Budget["BudgetService"]
    Warnings["BudgetWarnings"]
    Periods["LogbookPeriods"]
    Trip --> PartnerLinks
    Trip & Energy & Maintenance & Expense & Booking & Vehicle --> CentreLinks
    Partner -->|"relink()"| Trip
    Partner -->|"list()"| Vehicle
    Partner -->|"the CSV's plates"| Periods
    Centre -->|"list(): the owners a reader reaches"| Vehicle
    Budget --> Gate
    Budget -->|re-arm after a raise| Warnings
```

#### Reading the figures

In `Service\Figures`.
What the timeline, the header, the statistics and the exports compute.
Country rules come from `Jurisdictions` ([numbers](../architecture.md#numbers-consumption-cost-emissions), [reports and exports](../architecture.md#reports-and-exports)).
`LockDelay` is a static helper: `TripService` stores each change's late flag by it, and `LogbookExport` decides late again by it ([Logbook mode](../architecture.md#logbook-mode)).

```mermaid
flowchart TB
    Kpi["KpiService"]
    Statistics["StatisticsService"]
    Timeline["TimelineService"]
    Export["ExportService"]
    Logbook["LogbookExport"]
    Claim["MileageClaimExport"]
    Cost["CostService"]
    Emission["EmissionService"]
    Preferences["PreferencesService"]
    Consumption["ConsumptionService"]
    Gaps["Gaps"]
    EnteredBy["EnteredBy"]
    Periods["LogbookPeriods"]
    Completeness["Completeness"]
    Jurisdictions["Jurisdictions"]
    Centres["CostCentreSums"]
    Budget["BudgetWarnings"]
    Kpi --> Cost & Emission & Preferences & Consumption
    Statistics --> Cost & Emission & Preferences & Consumption & EnteredBy & Centres & Budget
    Centres & Budget --> Cost
    Cost --> Consumption
    Timeline --> Consumption & Gaps & EnteredBy & Completeness
    Export --> EnteredBy & Periods
    Logbook --> EnteredBy & Periods & Completeness & Jurisdictions
    Claim --> Completeness & Periods & Jurisdictions
    Completeness --> Periods
    Emission & Preferences & Completeness --> Jurisdictions
```

#### Units

In `Service\Units`.
`UnitDefaults` gives a new vehicle and a reader their units, `UnitChange` changes a vehicle's ([values](../architecture.md#values), [the unit change](../architecture.md#the-unit-change)).
`Units`, the one table of factors, is a static helper that every figure and conversion calls; `RegionUnits` is generated from CLDR.

```mermaid
flowchart LR
    Change["UnitChange"]
    Defaults["UnitDefaults"]
    Region["RegionUnits"]
    Vehicle["VehicleService"]
    Gate["VehicleGate"]
    Preferences["PreferencesService"]
    Statistics["StatisticsService"]
    Partner["PartnerService"]
    Odometer["OdometerService"]
    Periods["LogbookPeriods"]
    Jurisdictions["Jurisdictions"]
    Change --> Gate
    Change -->|"find()"| Vehicle
    Change -->|"settleMain()"| Odometer
    Change -->|a kept logbook| Periods
    Vehicle -->|a new vehicle's units and country| Defaults
    Preferences -->|the defaults on the settings page| Defaults
    Statistics & Partner -->|the reader's units| Defaults
    Defaults --> Jurisdictions
    Defaults -.->|"of(region)"| Region
```

#### Reminders and notices

In `Service\Reminders`.
`ReminderEngine` is pure: it computes a state and stores nothing.
`ReminderCloses` moves a reminder when a maintenance record closes it, and takes the close back when the record changes ([the reminder engine](../architecture.md#reminder-engine)).
The `…Notices` classes write and withdraw notifications.
`BudgetWarnings` holds each budget against the year's costs in the same hourly round, and notifies and mails itself.
`Notifier` words them when they are read ([the reminder engine](../architecture.md#reminder-engine)).

```mermaid
flowchart LR
    Job["ReminderJob"]
    Notifier["Notifier"]
    Reminder["ReminderService"]
    Closes["ReminderCloses"]
    Recipient["RecipientService"]
    Grant["GrantService"]
    Booking["BookingService"]
    Vehicle["VehicleService"]
    Notification["NotificationService"]
    Mail["MailService"]
    Engine["ReminderEngine"]
    GrantNotices["GrantNotices"]
    BookingNotices["BookingNotices"]
    Outage["OutageService"]
    OutageNotices["OutageNotices"]
    Lookalike["LookalikeNotices"]
    Sharable["Sharable"]
    Names["Names"]
    Zone["UserZone"]
    Access["VehicleAccess"]
    Warnings["BudgetWarnings"]
    Cost["CostService"]
    Jurisdictions["Jurisdictions"]
    Job --> Notification & Mail & Warnings
    Warnings --> Mail & Zone & Access & Cost
    Closes --> Reminder
    Reminder & Closes & Recipient & Grant & Vehicle --> Notification
    Notification & Mail & Reminder & Closes --> Engine
    Engine -- "endsMonth()" --> Jurisdictions
    Mail --> Zone
    Grant & Vehicle --> GrantNotices
    Grant --> BookingNotices
    Booking & Vehicle --> BookingNotices
    Booking & Outage --> OutageNotices
    Outage --> Zone
    Vehicle -->|"withdraw()"| Outage
    OutageNotices & Notifier --> Zone
    Recipient & Grant --> Sharable
    Recipient & Grant & GrantNotices & BookingNotices & OutageNotices & Lookalike --> Names
    Mail & Notifier & BookingNotices & OutageNotices --> Access
    Notifier -.->|OBJECT| GrantNotices & BookingNotices & OutageNotices & Lookalike
```

#### Accounts, checks and sync

In `Service\Account`.
What runs for an account, not a vehicle: erasing, transferring, the admin's check and the client's sync.
A write that takes `log` from somebody cancels their bookings through `BookingService::lapse()` ([bookings](../architecture.md#bookings)).
`Pending` records work a failure cut short ([deleting and erasing](../architecture.md#deleting-and-erasing), [sync](../api.md#sync)).

```mermaid
flowchart LR
    Erasure["ErasureService"]
    Transfer["TransferService"]
    Check["CheckService"]
    Sync["SyncService"]
    PendingJob["PendingJob"]
    AgainJob["ErasureAgainJob"]
    Grant["GrantService"]
    GrantNotices["GrantNotices"]
    BookingNotices["BookingNotices"]
    Names["Names"]
    Pending["Pending"]
    Epoch["SyncEpoch"]
    Vehicle["VehicleService"]
    Odometer["OdometerService"]
    Booking["BookingService"]
    Document["DocumentService"]
    Reminder["ReminderService"]
    Trip["TripService"]
    Erasure --> Grant & GrantNotices & Pending & Epoch
    Erasure -->|"withdraw()"| Vehicle
    Erasure & Transfer & Grant -->|"lapse()"| Booking
    Transfer --> GrantNotices & BookingNotices & Names & Epoch
    Transfer -->|"relink() into the new owner's lists"| Trip
    Check --> Erasure & Odometer & Pending
    Grant --> Pending
    PendingJob --> Erasure & Grant & Booking
    Erasure -->|"queues"| AgainJob
    AgainJob -->|"again()"| Erasure
    Sync -->|"list()"| Vehicle
    Sync --> Grant & Booking & Document & Reminder
```

`SyncService` reads the epoch that `SyncEpoch` writes from the app config, not through the class.

### Activity rows

In `lib/Activity`, outside the services: Nextcloud calls `Provider`, and the services call `Publisher` ([activity rows](../architecture.md#activity-rows)).
`Publisher` sends a row once the write commits; `Provider` words it on each read and drops what the reader may no longer see.
A change the system made goes through `SystemRowJob`, one per write and vehicle, so the request's user does not become its author.
An erasure leaves its part in these tables to `ActivityErasure` (in `Service\Account`, beside `ErasureService`), which `ActivityErasureJob` and `PendingJob` run in batches.

```mermaid
flowchart LR
    Entries["TripService, EnergyService,<br/>MaintenanceService, ExpenseService,<br/>OdometerService, ImportService"]
    Booking["BookingService"]
    Reminder["ReminderService"]
    Grant["GrantService"]
    Outage["OutageService"]
    ErasureService["ErasureService"]
    ActivityErasure["ActivityErasure"]
    ErasureJob["ActivityErasureJob"]
    PendingJob["PendingJob"]
    Publisher["Publisher"]
    Provider["Provider"]
    Erasure["Erasure"]
    After["AfterCommit"]
    Job["SystemRowJob"]
    Access["VehicleAccess"]
    Words["VehicleWords, ReminderWords"]
    NC["«component»<br/>activity app"]
    db[("«device» database<br/>oc_activity, oc_activity_mq")]
    Entries & Booking & Reminder & Grant & Outage -->|"publish()"| Publisher
    Booking -->|"publishBySystem()"| Publisher
    Publisher -->|"defer()"| After
    Publisher -->|"IJobList"| Job
    Job -->|"publishQueued()"| Publisher
    Publisher & Provider --> Access
    Provider --> Words
    Publisher -->|"IManager"| NC
    NC -->|"parse()"| Provider
    ErasureService -->|"leave()"| ActivityErasure
    ActivityErasure -->|"IJobList"| ErasureJob
    ErasureJob -->|"run()"| ActivityErasure
    PendingJob -->|"finish()"| ActivityErasure
    ActivityErasure -->|"bounds(), batch()"| Erasure
    NC & Erasure --> db
```

## Frontend

Vue 3 with Pinia, two bundles.
The screens are in [screens](../ui.md#screens).

### Pages and screens

`main.js` mounts the fleet on `templates/main.php`.
`settings.js` mounts the settings block on `templates/personal.php`.
`App.vue` picks the view from the URL.

```mermaid
flowchart TB
    subgraph mainBundle["«artifact» nextfleet-main"]
        main["main.js"]
        boot["boot.js"]
        App["App.vue"]
        List["VehicleList"]
        Sheet["VehicleSheet"]
        Undo["UndoToast"]
        Overview["OverviewView"]
        VehicleView["VehicleView"]
        Statistics["StatisticsView"]
        Inbox["InboxView"]
        Partners["PartnersView"]
        Reports["ReportsView"]
    end
    subgraph settingsBundle["«artifact» nextfleet-settings"]
        settings["settings.js"]
        SettingsView["SettingsView"]
        CostCentres["CostCentreList"]
    end
    main -->|"import()"| boot --> App
    App --> List & Sheet & Undo
    App --> Overview & VehicleView & Statistics & Inbox & Partners & Reports
    VehicleView --> Sheet
    settings --> SettingsView --> CostCentres
```

### The vehicle screen

```mermaid
flowchart LR
    VehicleView["VehicleView"]
    Sticker["VehicleSticker"]
    Kpi["KpiHeader"]
    Tile["KpiTile"]
    Due["DueBanner"]
    ReminderSheet["ReminderSheet"]
    Bookings["VehicleBookings"]
    BookingSheet["BookingSheet"]
    Handover["HandoverSheet"]
    Warning["StatusWarning"]
    Documents["VehicleDocuments"]
    Timeline["Timeline"]
    Row["TimelineRow"]
    Entry["EntrySheet"]
    ImportSheet["ImportSheet"]
    Leave["LeaveVehicle"]
    Inspection["InspectionSticker"]
    UnitHint["UnitHint"]
    UnitSheet["UnitSheet"]
    StatusSheet["StatusSheet"]
    Outages["VehicleOutages"]
    OutageSheet["OutageSheet"]
    Workshop["WorkshopField"]
    VehicleView --> Sticker & Kpi & Due & Bookings & Documents & Outages & Timeline & Entry & ImportSheet & Leave & UnitHint & UnitSheet & StatusSheet
    Outages --> OutageSheet
    StatusSheet & OutageSheet --> Workshop
    Kpi --> Tile
    Due --> ReminderSheet & Inspection
    Bookings --> BookingSheet & Handover
    BookingSheet & Handover --> Warning
    Timeline --> Row
```

`EntrySheet` keeps the save, the refusals, the units and the way back.
Each kind's fields live in `components/entry/`: a composable `use<Kind>Fields` and a template `<Kind>Fields.vue`.
The costs share `useCostFields`, so a switch between them keeps the date, the VAT rate, the counters and the notes.

### The other screens

```mermaid
flowchart LR
    Overview["OverviewView"]
    Hint["CompleteHint"]
    Inbox["InboxView"]
    InboxSheet["InboxSheet"]
    Entry["EntrySheet"]
    Sheet["VehicleSheet"]
    Recipients["ReminderRecipients"]
    Notices["BookingRecipients"]
    Grants["VehicleGrants"]
    Budgets["VehicleBudgets"]
    Inspection["InspectionSticker"]
    Statistics["StatisticsView"]
    Bars["StatisticsBars"]
    Buckets["StatisticsBuckets"]
    Line["StatisticsLine"]
    Table["StatisticsTable"]
    Partners["PartnersView"]
    PartnerDetail["PartnerDetail"]
    Overview --> Hint
    Inbox --> InboxSheet & Entry
    Sheet --> Recipients & Notices & Grants & Budgets & Inspection
    Statistics --> Bars & Buckets & Line & Table
    Partners --> PartnerDetail
```

### State and the server

Three stores hold what more than one screen reads.
Everything else calls `services/api.js` itself.
Nothing else in `src/` talks to the server.
The shapes it sends and reads are JSDoc types in `services/api.types.js`.

```mermaid
flowchart LR
    Screens["«component»<br/>App.vue, src/views, src/components"]
    Vehicles["useVehiclesStore<br/>store/index.js"]
    InboxStore["useInboxStore<br/>store/inbox.js"]
    Prefs["usePreferencesStore<br/>store/preferences.js"]
    api["«component»<br/>services/api.js"]
    internal["/apps/nextfleet/api/…<br/>internal routes"]
    pages["/apps/nextfleet/vehicles/…, /apps/nextfleet/partners/…<br/>printed pages, CSV, documents"]
    core["/ocs/v2.php/core/autocomplete/get"]
    preview["/core/preview<br/>inbox thumbnails"]
    Screens --> Vehicles & InboxStore & Prefs
    Screens --> api
    Vehicles --> InboxStore
    Vehicles & InboxStore & Prefs --> api
    api -->|fetch, requesttoken| internal
    api -->|URL to open or fetch| pages
    api -->|fetch| core
    api -->|URL to show| preview
```

## A request

[One rule, two doors](../api.md#one-rule-two-doors): the browser and a client reach the same service call through twin controllers.
Here, logging a trip.
`EntryAnswers` or `OcsAnswers` turns a refusal into its status.

```mermaid
flowchart TB
    Browser["«actor»<br/>browser"]
    Client["«actor»<br/>client"]
    Routes["appinfo/routes.php"]
    Placeholder["PlaceholderMiddleware"]
    Web["TripController<br/>EntryAnswers"]
    OcsTrip["Ocs\TripController<br/>OcsAnswers"]
    Trip["TripService::record()"]
    Gate["VehicleGate::reach()"]
    Access["VehicleAccess::operations()"]
    Odometer["OdometerService::fromTrip()"]
    TripMapper["TripMapper"]
    AccessMapper["AccessMapper"]
    db[("database")]
    Browser -->|"POST /apps/nextfleet/api/vehicles/{uuid}/trips"| Routes
    Client -->|"POST /ocs/v2.php/apps/nextfleet/api/v1/vehicles/{uuid}/trips"| Routes
    Routes --> Placeholder
    Placeholder -->|routes| Web
    Placeholder -->|ocs| OcsTrip
    Web & OcsTrip --> Trip
    Trip -->|log| Gate --> Access --> AccessMapper --> db
    Trip --> TripMapper --> db
    Trip --> Odometer
```

Next: [Domain](domain.md)
