# Activity

In the Nextcloud **Activity** app, NextFleet shows what other people do with the vehicles that you can see.
For example, you see that a driver booked a vehicle or recorded a fill-up.
Your administrator can switch the Activity app off.
NextFleet then works without these rows.

## Read the stream

1. In the top bar, click **Activity**.
   If it does not show, open the apps menu first.
2. In the navigation, click **NextFleet**.
   The list shows only the rows of NextFleet.
3. To open a vehicle, click the name of the vehicle in a row.
   When the vehicle has a plate, the name is the plate.

## What shows

Each row tells who did what, and on which vehicle.
A row shows no amounts, no distances and no volumes.

**Bookings.**
A row shows when somebody:

- books a vehicle,
- asks to book a vehicle,
- moves a booking,
- cancels a booking,
- approves a booking,
- asks back about a booking,
- declines a booking,
- takes a vehicle,
- hands a vehicle over to the driver of a booking,
- returns a vehicle,
- takes a vehicle back from the driver.

**Entries.**
A row shows when somebody:

- adds a trip, a fill-up, a charge, a maintenance record, an expense or an odometer reading,
- imports entries.
  One row shows the number of entries.

**Reminders.**
A row shows when somebody:

- snoozes a reminder,
- skips a reminder this time.

**Access.**
A row shows when somebody:

- gives access to a vehicle,
- changes a role,
- removes access,
- leaves a vehicle.

**Vehicle status.**
A row shows when somebody:

- sets a vehicle to **In the workshop**,
- sets a vehicle to **Defective**,
- sets a vehicle back to **Ready**.

The row shows the status, but not the note.
When a user deletes the present status, the vehicle is **Ready** again, and a row shows that.
When the user undoes the delete, that row goes, and the rows of the status come back.

**More about the rows.**

- **Take it now** books and takes a vehicle in one step.
  It shows as one row.
  Until the driver takes the vehicle, the row shows a booking.
  When somebody else hands the vehicle over, a second row shows that.
  When the driver takes the vehicle later, a second row also shows that.
  When the driver moves the start to a later time and then takes the vehicle, a second row shows the take.
- NextFleet declines a request that nobody answered before its end.
  NextFleet cancels a booking when its driver can no longer book the vehicle.
  These rows name no person as the one who did it.
  These rows can show some minutes after the change.
- These actions add no row:
  - changing, deleting or voiding an entry,
  - closing a reminder with a maintenance record: the row of the maintenance record shows,
  - changing the times, the day, the workshop or the note of a status,
  - deleting a past status from the status history,
  - disposing of a vehicle, which also ends its status.
- Switching approval off approves the bookings that wait.
  These approvals add no row.
- Deleting a group, removing a user from a group, and giving a vehicle to a new owner add no access row.
- When switching approval off or one of these actions cancels a booking, a row shows the cancelled booking.
- Rows start with the update to NextFleet 1.2.0.
  Rows about the vehicle status start with the update to NextFleet 1.3.0.
  Older events do not show.

## Who sees a row

- Each user who can see the vehicle gets the row.
- You get no row of what you did yourself.
- A row about access also goes to each user who can see the vehicle.
  These users already see who has access to the vehicle now, and with which role.
  A user who can no longer see the vehicle after a removal does not see that row.
- A user who gets access later sees no older rows.
  A row that NextFleet writes itself is different: it goes to each user who can see the vehicle when NextFleet writes the row.
  That can be some time after the change.
- A user who cannot see the costs gets no row of an expense of another user.
  When that user can see the costs later, these older rows do not show.

The stream checks each row again when you open it:

- When you lose access to a vehicle, its rows go from your stream.
  They come back when you get access again.
- When the owner [keeps the costs from drivers and viewers](access.md#keep-the-costs-from-drivers-and-viewers), drivers and viewers see no expense of another user.
  They also see no import by another user if the import made expenses.
- When somebody deletes or voids an entry, its row goes.
- When somebody undoes an import, its row goes.
  The row also goes when somebody deletes the first and the last entry of each kind that the import made.
- When somebody deletes a reminder, its rows go.
- When somebody deletes a status from the status history, its rows go.
  They come back with **Undo**.
- When the vehicle goes to the trash, its rows go.
  They come back when the owner or an administrator restores the vehicle.
- When an administrator deletes a user, the rows about what that user did stay.
  They show a random name that starts with `erased:`.

## Get a mail

Mail is off until you switch it on.
On Nextcloud 31, your administrator can switch it on for all users.

1. Open **Personal settings** > **Notifications**.
2. Under **NextFleet**, tick **Mail** for **Bookings**, **Entries**, **Reminders**, **Access** or **Vehicle status**.
3. In **Send activity emails**, select **As soon as possible**, **Hourly**, **Daily** or **Weekly**.

A mail names who did it, as the stream does.
You must have an email address in **Personal settings** > **Personal info**.

## Why there is no push

NextFleet sends no push notification for these rows.
NextFleet sends its own push notifications:

- for bookings ([Hear of bookings](access.md#hear-of-bookings)),
- when you get access to a vehicle ([Give access](access.md#give-access)),
- for budgets ([The budget warning](partners.md#the-budget-warning)),
- for reminders ([Reminders](reminders.md)),
- when a vehicle that you booked goes out of use ([When the vehicle is out of use](access.md#when-the-vehicle-is-out-of-use)).

The owner decides who gets the booking notifications.
The Activity rows are for you to read when you like, in the stream or in a mail.

Next: [Documents and the receipt inbox](documents.md)
