# Context

What NextFleet does for whom, and where it runs.
Read it first: the actors and their use cases, then the machines around the app.
[The index](README.md) explains the notation.

## Use cases

An actor is a role from [CONTEXT.md](../../CONTEXT.md), an account, a program or a timed job.

### By role

Each role can do all that the role it points to can, and more.
Each use case names the operation it needs.
Why each operation reaches that far is in [access](../architecture.md#access).
What each screen offers is in [screens follow the role](../ui.md#screens-follow-the-role).

```mermaid
flowchart LR
    Owner["«actor»<br/>Owner"]
    Manager["«actor»<br/>Manager"]
    Driver["«actor»<br/>Driver"]
    Viewer["«actor»<br/>Viewer"]
    Owner -->|is a| Manager -->|is a| Driver -->|is a| Viewer
    subgraph NextFleet
        read(["Read a vehicle, its timeline and figures<br/>view"])
        print(["Print the logbook, export CSV<br/>view"])
        stream(["Read what others did in the Activity stream<br/>view"])
        costs(["See the costs, print the Mileage Claim<br/>costs"])
        log(["Log an Entry, change one they entered<br/>log"])
        book(["Book an active vehicle<br/>log"])
        takeNow(["Take it now without Approval, back by midnight<br/>take_now"])
        edit(["Change the vehicle, its Reminders<br/>and Recipients<br/>edit"])
        status(["Set the Status, correct past Outages<br/>edit"])
        any(["Change and delete anybody's Entry<br/>edit, delete"])
        import(["Import Entries from a CSV file<br/>edit"])
        answer(["Answer a Booking that waits for Approval<br/>edit"])
        bookFor(["Book for a driver<br/>edit"])
        seen(["Confirm a Booking made for them<br/>view, as its booker"])
        grant(["Grant, re-role and revoke access<br/>own"])
        exist(["Delete and restore the vehicle<br/>own"])
        share(["Share the costs with drivers and viewers<br/>own"])
        notices(["Choose who hears of bookings, and of what<br/>own"])
        gate(["Make bookings wait for Approval<br/>own"])
        block(["Block one driver's Take it now<br/>own"])
        units(["Change a vehicle's units, and undo it<br/>own"])
    end
    Viewer --- read & print & stream
    Viewer -.-|while the owner shares them| costs
    Driver --- log & book & seen
    Driver -.-|unless the owner blocked it| takeNow
    Manager --- edit & status & any & import & costs & takeNow & answer & bookFor
    Owner --- grant & exist & share & notices & gate & block & units
```

### Access

A grantee is a user, or each member of a group, with a grant on a vehicle.
Nextcloud is an actor too: deleting a group or a membership ends what it reached.

```mermaid
flowchart LR
    Owner["«actor»<br/>Owner"]
    Grantee["«actor»<br/>grantee"]
    Nextcloud["«actor»<br/>Nextcloud"]
    subgraph NextFleet
        grant(["Grant access to a user or a group"])
        notify(["Notify the grantee"])
        rerole(["Re-role a grant"])
        revoke(["Revoke a grant"])
        dropRecipients(["Take off Recipients<br/>who lose view"])
        holders(["See who holds the vehicle"])
        leave(["Leave"])
        groupGone(["Revoke a deleted group's grants"])
        memberGone(["Forget a member who left a group"])
    end
    Owner --- grant & rerole & revoke
    grant -.->|«include»| notify
    notify --- Grantee
    Grantee --- holders & leave
    revoke & leave & groupGone & memberGone -.->|«include»| dropRecipients
    Nextcloud --- groupGone & memberGone
```

### Entries and papers

Every Entry but an Expense writes a Reading.
A paper stays in its owner's Files.
The rules are in [odometer rules](../architecture.md#odometer-rules), [documents](../architecture.md#documents) and [the inbox](../architecture.md#the-inbox).

```mermaid
flowchart LR
    Driver["«actor»<br/>Driver"]
    Files["«actor»<br/>Nextcloud Files"]
    subgraph NextFleet
        trip(["Log a Trip"])
        energy(["Log an Energy Entry"])
        maintenance(["Log a Maintenance Record"])
        expense(["Log an Expense"])
        odometer(["Log an Odometer Entry"])
        reading(["Write a Reading"])
        reconcile(["Close a Gap<br/>with a Reconciliation Trip"])
        close(["Close a Reminder"])
        attach(["Attach a Document"])
        inbox(["File a receipt from the Inbox"])
    end
    Driver --- trip & energy & maintenance & expense & odometer & attach & inbox
    trip & energy & maintenance & odometer -.->|«include»| reading
    reconcile -.->|«extend»| trip
    close -.->|«extend»| maintenance
    inbox -.->|«include»| attach
    attach --- Files
```

### Partners, cost centres and budgets

The owner keeps one partner list and one cost-centre list for all their vehicles ([data model](../architecture.md#data-model)).
Whoever logs on a vehicle reads the names; only the owner writes the lists and the budgets.

```mermaid
flowchart LR
    Driver["«actor»<br/>Driver"]
    Manager["«actor»<br/>Manager"]
    Owner["«actor»<br/>Owner"]
    Job["«actor»<br/>ReminderJob"]
    subgraph NextFleet
        typePartner(["Type a Partner on a Trip"])
        link(["Link the Partner,<br/>a new name adds it"])
        pick(["Pick a Cost Centre on an Entry"])
        partners(["Rename, merge and delete a Partner"])
        partnerTrips(["See one Partner's Trips, export CSV"])
        centres(["Add, rename, archive and delete<br/>a Cost Centre"])
        default(["Set the vehicle's default Cost Centre"])
        budget(["Set a Budget"])
        byCentre(["See costs and distance by Cost Centre"])
        warn(["Warn at 80 % and 100 % of a Budget"])
    end
    Driver --- typePartner & pick & byCentre
    typePartner -.->|«include»| link
    Manager --- default
    Owner --- partners & partnerTrips & centres & budget
    Job --- warn
    warn --- Manager & Owner
```

### Pool

A booking is the booker's.
A manager may change, cancel, check out and check in anybody's ([bookings](../architecture.md#bookings), [the Bookings section](../ui.md#the-bookings-section)).
A manager may also book for a driver, who confirms it with *Seen* ([booking for a driver](../architecture.md#booking-for-a-driver)).
A vehicle out of use warns whoever takes it, or books it for a time when it may not be back, and never stops them.

```mermaid
flowchart LR
    Driver["«actor»<br/>Driver"]
    Manager["«actor»<br/>Manager"]
    subgraph NextFleet
        book(["Book the vehicle"])
        change(["Change a Booking"])
        checkOut(["Check out"])
        checkIn(["Check in"])
        logTrip(["Log the Trip from the Booking"])
        photo(["Attach a handover photo"])
        cancel(["Cancel a Booking"])
        bookFor(["Book for a driver"])
        seen(["Confirm a Booking made for them"])
        notify(["Notify the booker"])
        notifyMaker(["Notify the maker"])
        status(["Set the vehicle's Status"])
        warn(["Warn of the Status"])
    end
    Driver --- book & change & checkOut & checkIn & cancel & seen
    Manager --- change & checkOut & checkIn & cancel & bookFor & status
    warn -.->|«extend» the Status affects it| book & change & bookFor
    warn -.->|«extend» out of use| checkOut
    notify -.->|«extend» the booking is affected| status
    logTrip -.->|«extend»| checkIn
    photo -.->|«extend»| checkOut & checkIn
    notify -.->|«extend» cancelled by another| cancel
    notify -.->|«extend» made for the driver| bookFor
    notifyMaker -.->|«extend» cancelled by the driver it was made for| cancel
```

### Reminders

`ReminderJob` runs hourly from Nextcloud's cron ([the reminder engine](../architecture.md#reminder-engine)).

```mermaid
flowchart LR
    Manager["«actor»<br/>Manager"]
    Viewer["«actor»<br/>Viewer"]
    Job["«actor»<br/>ReminderJob"]
    Recipient["«actor»<br/>Recipient"]
    Mail["«actor»<br/>mail server"]
    subgraph NextFleet
        set(["Set a Reminder,<br/>from a Reminder Template or not"])
        recipients(["Choose the Recipients<br/>and the mail cadence"])
        snooze(["Snooze or dismiss a Reminder"])
        due(["See what is due:<br/>overview, vehicle, Dashboard"])
        evaluate(["Evaluate the due Reminders"])
        notify(["Notify a Recipient in Nextcloud"])
        digest(["Mail the Digest"])
    end
    Manager --- set & recipients & snooze
    Viewer --- due
    Job --- evaluate
    evaluate -.->|«include»| notify
    evaluate -.->|«include»| digest
    notify --- Recipient
    digest --- Recipient
    digest --- Mail
```

### Accounts and clients

Any account may create a vehicle and so becomes its owner.
A client is a program that acts for one account through the [OCS API](../api.md), with an app password.

```mermaid
flowchart LR
    User["«actor»<br/>account"]
    Client["«actor»<br/>client"]
    Migration["«actor»<br/>user_migration"]
    subgraph NextFleet
        create(["Create a vehicle"])
        settings(["Set the personal settings<br/>and the Inbox folder"])
        search(["Find a vehicle in the search"])
        export(["Export personal data"])
        signIn(["Sign in with an app password"])
        api(["Read and write through /api/v1"])
        sync(["Sync what changed"])
    end
    User --- create & settings & search & export
    Client --- signIn & api & sync
    export --- Migration
    api -.->|«include»| signIn
    sync -.->|«include»| signIn
```

### Administration

The admin works through `occ` and Nextcloud's settings ([occ commands](../admin/occ.md)).
Deleting an account is Nextcloud's use case.
The app answers it by pseudonymising the rows ([ADR 0008](../adr/0008-erasing-a-driver-pseudonymises.md)).
`PendingJob` finishes work that a failure cut short.

```mermaid
flowchart LR
    Admin["«actor»<br/>admin"]
    Pending["«actor»<br/>PendingJob"]
    subgraph NextFleet
        find(["Find vehicles, access and audit rows<br/>vehicles, access, audit"])
        check(["Check and repair<br/>check, recompute, mail-test"])
        rounds(["Run a job's round now<br/>reminders --send, pending --finish"])
        move(["Restore, transfer, import, change units<br/>restore, transfer, import, units"])
        seed(["Seed a demo fleet<br/>seed"])
        erase(["Erase a deleted account"])
        finish(["Finish pending work"])
    end
    Admin --- find & check & rounds & move & seed & erase
    Pending --- finish
```

## Deployment

One Nextcloud server, and no service of the app's own ([stack and layers](../architecture.md#stack-and-layers), [requirements](../admin/README.md#requirements)).

```mermaid
flowchart LR
    subgraph browser["«device» browser"]
        bundle["«artifact»<br/>js/nextfleet-main.mjs<br/>js/nextfleet-settings.mjs"]
    end
    subgraph phone["«device» phone"]
        clientApp["«artifact»<br/>client"]
        ncApp["«artifact»<br/>Nextcloud app"]
    end
    subgraph host["«execution environment» Nextcloud 31–35 on PHP"]
        web["«component»<br/>web server"]
        cron["«component»<br/>cron.php"]
        occ["«component»<br/>occ"]
        app["«component»<br/>nextfleet<br/>custom_apps/nextfleet"]
        notifications["«component»<br/>notifications app"]
        activity["«component»<br/>activity app, optional"]
        files[("«artifact»<br/>Files storage")]
    end
    db[("«device» database<br/>MariaDB, MySQL, PostgreSQL,<br/>SQLite or Oracle<br/>oc_fleet_*, oc_activity*")]
    smtp["«device»<br/>mail server"]
    bundle -->|"HTTPS /apps/nextfleet"| web
    clientApp -->|"HTTPS /ocs/v2.php/apps/nextfleet/api/v1"| web
    web --> app
    cron -->|"ReminderJob, PendingJob,<br/>queued jobs"| app
    occ -->|"nextfleet:*"| app
    app -->|IDBConnection| db
    app -->|IRootFolder| files
    app -->|INotifier| notifications
    notifications -->|push| ncApp
    app -->|"IManager publishes, IProvider words"| activity
    activity -->|"oc_activity, oc_activity_mq"| db
    activity -->|"the mails a user chose"| smtp
    app -->|"IMailer, SMTP"| smtp
```

Next: [Components](components.md)
