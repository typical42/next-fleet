# occ commands

NextFleet adds commands to `occ`.
They find, check, repair and restore data without SQL.

Run them as the HTTP user from the Nextcloud folder, for example `sudo -E -u www-data php occ nextfleet:check`.
A vehicle is named by its UUID; [`nextfleet:vehicles`](#nextfleetvehicles) finds it.
`occ help <command>` lists all options.

**Output.**
`vehicles`, `check`, `recompute`, `access`, `audit`, `pending`, `reminders` and `units` print a table.
`--output=json` or `--output=json_pretty` prints JSON.
Errors go to stderr, so the JSON stays valid.

**Exit codes.**

| Code | Meaning |
|---|---|
| 0 | Done, or nothing found. |
| 1 | `check` or `recompute --dry-run` found a problem, or the command failed or refused. |
| 2 | A value you gave was refused. `import`, `transfer` and `seed` return 1 for this. |

## Find data

### nextfleet:vehicles

Lists the live vehicles: UUID, plate, display name, make and model, owner, lifecycle, EU category and body type.

Usage: `occ nextfleet:vehicles [--user <uid>] [--deleted] [--output <format>]`

| Option | Description |
|---|---|
| `--user` | Only the vehicles this account owns. |
| `--deleted` | The deleted vehicles instead. |

### nextfleet:access

Lists the owner of a vehicle and each account or group with access.

Usage: `occ nextfleet:access <vehicle> [--all] [--output <format>]`

| Option | Description |
|---|---|
| `--all` | Also the revoked grants, with the date. |

### nextfleet:audit

Lists the audit trail of a vehicle, its trips and the other rows a unit change converted, oldest first, with each field before and after.

Usage: `occ nextfleet:audit <vehicle> [--entry <uuid>] [--since <date>] [--output <format>]`

| Option | Description |
|---|---|
| `--entry` | Only the rows of this trip. The vehicle UUID gives the rows of the vehicle. |
| `--since` | Only rows from this day on, `YYYY-MM-DD` in UTC. |

### nextfleet:reminders

Lists the open reminders of an account, most urgent first.
The `odo_unit` column says what `due_odo` counts: `km`, `mi` or `h`.

Usage: `occ nextfleet:reminders [<uid>] [--send] [--output <format>]`

| Option | Description |
|---|---|
| `--send` | Run the hourly reminder job now, for all accounts: the reminders, the budget warnings, then the mail digests. |

An account gets one mail a day, also when the hourly job runs at the same time as `--send`.
A failed mail goes to the Nextcloud log.
With `--send --output=json` and no account, it prints `{"sent":true}` or `{"sent":false}`.

### nextfleet:pending

Lists the account and group deletions that an error stopped.

Usage: `occ nextfleet:pending [--finish] [--output <format>]`

| Option | Description |
|---|---|
| `--finish` | Complete them now, as the hourly job does. |

If an account with the same name exists again, the command warns and drops that deletion.
The new account then keeps the rows.

The kind `activity` is the part of an account deletion that renames the Activity rows.
A background job does it after the deletion.
The hourly job stops trying after 24 failures; `--finish` still runs it.

## Check and repair

### nextfleet:check

Finds rows that break a rule of the data model.
It changes nothing.
It finds:

- Rows that point to a vehicle that does not exist.
- A cached counter or a reading flag that disagrees with the readings (`cache`, `flag`).
- Readings that disagree with their entry.
- A trip with a partner name that links no partner record (`partner`).
  A trip whose partner record the owner deleted keeps a link to the deleted record, so it is no finding.
- Two live grants for the same account or group on one vehicle.
- A grant to an account or group that does not exist (`grantee`).
- An owner that no account has, with no deletion pending (`owner`).
- A deleted account's name in the format from before 0.3.0.
  A live account with such a name gives a warning, which does not change the exit code.

Usage: `occ nextfleet:check [--vehicle <uuid>] [--output <format>]`

| Option | Description |
|---|---|
| `--vehicle` | Check only this vehicle. The server-wide checks do not run. |

### nextfleet:recompute

Calculates the counters again, as a write does, and prints each value it changed.

Usage: `occ nextfleet:recompute (--vehicle <uuid> | --all) [--dry-run] [--output <format>]`

| Option | Description |
|---|---|
| `--vehicle` | Only this vehicle. |
| `--all` | All vehicles, deleted ones too. |
| `--dry-run` | Show what would change. Exit code 1 if anything would. |

### nextfleet:mail-test

Sends one test mail to the reminder address of an account and prints the mail server's error if it fails.

Usage: `occ nextfleet:mail-test <uid>`

## Restore and move data

### nextfleet:restore

Takes a deleted vehicle out of the trash, as the owner's undo does.
It refuses a vehicle whose owner account is deleted or pending deletion.

Usage: `occ nextfleet:restore <vehicle>`

### nextfleet:transfer

Gives a live vehicle to another owner.
The grants stay.
The old owner keeps **Viewer**, if the account still exists.
The old owner's bookings that are not taken yet are cancelled, unless another grant lets them book.
Bookings need approval stays as it was: the vehicle is set to **Always** or **Never**.
The partners on the vehicle's trips go into the new owner's partner list.
A partner of the same name there is used; any other is copied with its address and note.
A partner the old owner deleted is not copied.
The old owner's partner list stays as it is.
The trips keep their partner text.
The cost centres on the vehicle's entries and its default cost centre go into the new owner's list too.
A cost centre with the same code there is used, else one with the same name; any other is copied.
The old owner's list stays as it is.

Usage: `occ nextfleet:transfer <vehicle> <owner>`

### nextfleet:units

Changes the counter, volume or gas unit of a vehicle, as the owner can on the vehicle page ([Change the units of a vehicle](../user/vehicles.md#change-the-units-of-a-vehicle)).
It works on any vehicle, whoever owns it.
A deleted vehicle must first come out of the trash with [`nextfleet:restore`](#nextfleetrestore).
A unit that you only name is relabelled: the numbers stay, and they mean the new unit from now on.
A unit that you also give to `--convert` is converted: each value changes once, rounded to the whole unit or thousandth it is stored in.
Hours and cubic metres of CNG are only relabelled.
A vehicle in Logbook mode takes no conversion, only relabels.
A vehicle with trips from a time when Logbook mode was on takes no conversion of its counter.
The audit rows name `occ:units` as the author.
The command prints the newest reading and fill-up before and after, how many values change, and each trip whose distance no longer fits its reading.

Usage: `occ nextfleet:units <vehicle> [--odo-unit <unit>] [--volume-unit <unit>] [--gas-unit <unit>] [--convert <units>] [--dry-run] [--undo] [--output <format>]`

| Option | Description |
|---|---|
| `--odo-unit` | The counter unit: `km`, `mi` or `h`. |
| `--volume-unit` | The volume unit: `l`, `us_gal` or `uk_gal`. |
| `--gas-unit` | The CNG unit: `kg`, `m3` or `gge`. |
| `--convert` | The units to convert, for example `odo_unit,volume_unit`. |
| `--dry-run` | Show what changes and write nothing. |
| `--undo` | Take back the newest unit change of the vehicle. This works until a value in one of its units changes, for example a new reading. It takes no unit, no `--convert` and no `--dry-run`. |

### nextfleet:import

Imports a CSV file from an account's Files into one of its vehicles, as that account.
The formats are in the [user manual](../user/import.md).

Usage: `occ nextfleet:import <user> <vehicle> <path> [options]`

| Option | Description |
|---|---|
| `--importer` | `lubelogger` or `spritmonitor`. |
| `--record-type` | The record type, for example `fuel`. |
| `--units` | Distance, volume and CNG of the file, for example `km,l`, `mi,us_gal,gge` or `h,l`. A LubeLogger file without a CNG unit is read in kilograms. Each value is changed to the unit of the vehicle. A file in hours goes only into a vehicle that counts hours. |
| `--date-order` | `dmy` or `mdy`, when the dates can be read both ways. |
| `--energy` | The energy, when the vehicle takes more than one. |
| `--map` | A cost category and what it becomes, for example `"Steuer:expense.tax"` or `"Wäsche:skip"`. Repeat it as needed. |
| `--include-duplicates` | Also import the rows already there. |
| `--dry-run` | Show the preview and write nothing. |

### nextfleet:seed

Adds a demonstration fleet to an account, to try the app.

Usage: `occ nextfleet:seed <user> [--grant-to <uid>] [--grant-to <uid>]`

| Option | Description |
|---|---|
| `--grant-to` | Give this account driver access to two vehicles: one with a trip and a booking of its own, and a pool car whose costs drivers do not see, with a booking of its own waiting for approval. Give it a second time to add a second driver to the pool car. The first account also drives the five vehicles that measure in their own units, each with a handover that `<user>` took. The pool car shows each booking rule: approval for all vehicles, a driver who needs approval also for **Take it now**, notices per person, and a booking for a driver. This option turns on **Bookings need approval** in the settings of `<user>`, so all vehicles of `<user>` that follow that setting need approval, not only the demo ones. |

Next: [Troubleshooting](troubleshooting.md)
