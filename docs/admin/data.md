# Data and backups

Where NextFleet keeps its data, what protects it, and what an upgrade does to it.

## Where the data is

- **Database tables** that start with `oc_fleet_`: vehicles, entries, readings, reminders, access, bookings and the audit trail.
- **`oc_preferences`**: the personal settings of each account.
- **`oc_appconfig`**: account and group deletions that are not complete yet.
  An account deletion that is not complete keeps the account's name next to its random name until it completes.
- **`oc_activity` and `oc_activity_mq`**, the tables of the Activity app, if it is installed: one copy of each Activity row for each reader, and the mails not sent yet.
  A row holds ids, not names or amounts ([ADR 0015](../adr/0015-an-activity-row-holds-ids.md)).
- **The Files of each account**: attached documents.
  NextFleet keeps only the file ID.
  If the file goes, the row stays without a file.

NextFleet sends nothing off the server except the reminder mails.
The Activity app mails NextFleet's rows to the users who switch that on.
Nextcloud's push service can carry the notifications to phones.

## Make a backup

> [!IMPORTANT]
> NextFleet keeps no copy of its own.
> Only your backup protects its data.

Back up the database and the data folder together, and restore them together.
The [Nextcloud admin manual](https://docs.nextcloud.com/server/latest/admin_manual/maintenance/restore.html) shows how.
A backup from before an account deletion brings the account name back into the rows.
Delete that account again after the restore.

A user's export with the **User migration** app is no backup.
Importing it restores nothing.

## What protects the data

- **Deletion is soft.**
  A deleted row stays with a deletion date.
  Nothing purges it.
  [`nextfleet:restore`](occ.md#nextfleetrestore) brings a deleted vehicle back.
- **Account deletion keeps the rows.**
  NextFleet takes the account off the reminder lists and replaces its name everywhere else with a random name ([ADR 0008](../adr/0008-erasing-a-driver-pseudonymises.md)).
  A background job does the same in NextFleet's rows of the Activity app at the next cron run, and deletes the copies the account held.
  It renames only the rows that were there at the deletion, so a new account with the same name keeps its own rows.
  The account's own vehicles lose all access and go to the trash.
  Fifteen minutes later a background job does it once more, for anything saved in the account's name while it was being deleted.
  This works only while the app is enabled.
- **Interrupted work completes.**
  If an error stops an account or group deletion, an hourly job finishes it.
  [`nextfleet:pending --finish`](occ.md#nextfleetpending) finishes it now.
  The Nextcloud log names that command when an account's erasure fails.
  If the erasure fails before it is marked pending, the log tells so at level critical: nothing retries it.
  If the Activity part of an erasure fails 24 times, a day long, the hourly job stops trying, and the Nextcloud log tells once at level critical to run that command.
  Nextcloud logs a failure with the arguments of each call; from PHP 8.2 NextFleet leaves the account name and its random name out of its own calls, on PHP 8.1 they stay in the log.
  A database error can still show them in the statement Nextcloud logs.
  The line of a failed erasure names the account on purpose, so you know whose erasure to finish.
- **A write is whole or not done.**
  One write is one transaction.
  Two writes to one vehicle wait for each other.
  If two users change the same record, the second one is told and can save again.

> [!WARNING]
> Before you delete the account of a vehicle owner, move the vehicles to another account with [`nextfleet:transfer`](occ.md#nextfleettransfer).
> After the deletion, nobody can use them.

## How an upgrade changes the data

1. **Migrations** in `lib/Migration/` add tables, columns and indexes.
   Nextcloud runs each one once.
   They keep all rows.
   The step of 1.0.0 makes a partner record for each partner name on the trips of an owner, and links each trip to it.
   It changes no trip name and no `updated_at`, so apps start their sync again.
   The step of 1.1.0 gives each vehicle a volume unit, a gas unit and a consumption unit: litres, kilograms and litres per 100 km.
   It changes no stored number.
   A CNG fill-up that the app showed in litres now shows the same number in kilograms.
2. **Repair steps** in `lib/Repair/` run after them:
   - `ErasedPseudonyms` renames deleted accounts from versions before 0.3.0 to the new format.
     A live account with an old-format name is reported in the upgrade output, the log and a notification to the administrators.
   - `StrangerRecipients` removes reminder recipients who cannot see the vehicle and whom nobody may share with.
     It runs only on an upgrade from before 0.3.1.
   - `UnlinkedPartners` links each trip whose partner name has no record yet, as a trip saved in the app is linked.
     It runs on each upgrade after 1.0.0; on the upgrade to 1.0.0 the migration did this already.
     With nothing to link, it changes nothing.
   - `LapsedBookings` cancels the bookings, not taken yet, of drivers who may no longer book the vehicle, and notifies them.
     Since 1.1.0 the change that takes the right cancels them, so it runs only on an upgrade from before 1.1.0.
   - `ReadingAuthors` gives each counter reading of an energy or maintenance entry to the entry's author, unless that account was deleted.
     Before 1.1.0, an edit that added or changed the counter saved it under whoever edited.
     It runs only on an upgrade from before 1.1.0.
   - `InspectionMonthEnds` moves each HU/AU due date that a maintenance entry counted to the end of its month, as a maintenance entry counts it since 1.1.0.
     It finds such a date where an entry stored it, and moves it there too, so deleting or undoing an entry still works.
     A date that was typed stays, and so does one that a skip counted: no entry stored it.
     It runs only on an upgrade from before 1.1.0.

Each release is installed over the one before it in a test.
The test fails if a row is lost, or if the schema differs from a fresh install ([release](../development.md#release)).

## Find and repair damaged data

The database has no foreign keys, so it does not stop every wrong link between rows.

1. Run `occ nextfleet:check`.
2. For a `cache` or `flag` finding, run `occ nextfleet:recompute --vehicle <uuid>`.
   For a `partner` finding, run `occ maintenance:repair`.
   Its step `UnlinkedPartners` links each such trip, and each voided one, to the partner of its name, else to the partner another live trip with this text links, and adds a new partner if there is none.
   The trip keeps its partner name.
   A trip in a kept logbook gets an audit row for the link, and the apps fetch the trip again at their next sync.
3. For other findings, look at the rows it names ([Troubleshooting](troubleshooting.md)).

Next: [occ commands](occ.md)
