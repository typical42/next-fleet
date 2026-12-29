# Entries and the timeline

An entry records one event on a vehicle.
There are five types:

| Type | Use it for |
|---|---|
| **Trip** | One trip from a start to an end, with its purpose. |
| **Energy** | A fill-up of fuel or a charge of the battery. |
| **Maintenance** | A service, repair, inspection, tyre change or upgrade. |
| **Odometer** | A counter reading and nothing else. |
| **Expense** | Insurance, vehicle tax, toll, parking, a fine, a lease or another cost. |

## Add an entry

1. On the vehicle page, click **New entry**, or push `N`.
2. In **Entry type**, click the type.
3. Fill in the fields.
   Each type needs only one or two.
4. Click **Save**.

If the connection fails, your values stay in the form.
Click **Try again** when you are online.
You can correct a value before you try again: it is saved, even if the first try arrived.
The same holds for a new reminder, a booking, taking a car now, a vehicle's status, a budget and a cost centre.
Only the entry type, a reminder's template, the status that you selected and whom a booking is for stay as they were until a save goes through.

If someone deleted the entry while you had it open, the form says so instead of saving.
If your session ended, reload the page and sign in again.

### After a repair

When you save a new maintenance record, and the vehicle is **In the workshop** or **Defective**, the message at the bottom of the page says that the vehicle is still out of use.
Only the owner and the managers see this.

- If the vehicle can be used again, click **Back to Ready**.
- If not, click **Dismiss**.
  The [status](vehicles.md#set-the-status-of-a-vehicle) stays.

### The fields

- **Trip**: **Departure**, **Arrival** and **Category** (**Business**, **Private** or **Commute**).
  Then the counter at departure and arrival, or only the **Distance**.
  **Purpose**, **Starting point** and **Destination** suggest what you typed before.
  **Business partner** suggests the [partner list](partners.md) of the vehicle owner.
  If NextFleet knows where the last trip ended, click **Use it** to copy that reading.
- **Energy**: **Date** and **Amount**.
  The amount is in the volume unit of the vehicle, in its gas unit for CNG, or in kWh.
  Add the **Total price** and the **Counter reading**: NextFleet needs the reading for the consumption.
  Without a price per unit, NextFleet works it out from the total.
  When you change the amount or the total and leave the price, NextFleet works the price out again only if it came from the total; a price that you typed stays.
  Keep **Full tank** on when you fill up completely.
  Turn on **Missed the previous one** if you forgot to record the fill-up before.
- **Maintenance**: **Title** and **Date**.
  **Closes reminder** selects the most urgent open reminder of the same type.
  Click a reminder to select or clear it ([Reminders](reminders.md#mark-a-reminder-as-done)).
- **Expense**: **Amount** and **Date**.
  A category without VAT, such as insurance in Germany, sets the VAT rate to 0.
- **Odometer**: the reading on the dashboard.

Type a price with the decimals of the currency of the vehicle.
A currency without cents, such as the yen, takes no decimals.
If an old price has decimals, NextFleet keeps it until you change the price.
A currency with three decimals, such as the Kuwaiti dinar, takes three.
NextFleet keeps two decimals, so it rounds the third decimal.
The field shows the amount that NextFleet saves.

When the owner uses cost centres, each entry except the odometer has a **Cost centre** ([Cost centres](partners.md#select-the-cost-centre-of-an-entry)).
A vehicle with **Also counts engine hours** shows a second counter on energy, maintenance and odometer entries.
Trips always use the main counter.
If the owner switches the engine hours off, the entries keep their hours, and an edit does not change them.
When the hours are switched on again, they show as before, also in an entry that you had open meanwhile.

An entry shows the time of day where it was made.
A trip you drove at 23:50 in Lisbon shows 23:50 when you edit it in Berlin, and stays on its day.

## When a reading looks wrong

NextFleet never refuses a counter reading.
A reading from the dashboard wins over a reading that NextFleet calculated from a distance.

If a reading is lower than the one before, the timeline marks the entry **In question** and asks: **Was the counter replaced, or is this a typo?**

- Click **Counter replaced** if the counter was replaced or reset.
  NextFleet starts a new counter from here and adds the distances before and after.
- Click **Typo** to open the entry and correct the number.

The person who recorded the entry, the owner and the managers see the question.
If the account of the person who recorded a trip, fill-up or maintenance entry was deleted, the question goes to whoever next adds, changes or restores its reading.

## Close a gap

Only with Logbook mode on ([Logbook for the tax office](logbook.md)).

A gap is a distance that no trip records.
NextFleet finds one when a trip starts at a higher reading than the trip before it ended.
The timeline shows it in the counter unit of the vehicle, for example **12 mi unaccounted for before this trip**.

1. Click **Close gap**.
2. Click **Record private trip**.

   NextFleet records the distance as one private trip, marked **Reconciled**.

## Read the timeline

The timeline shows all entries, newest first, by month.
To show one type, click it in **Show**.

A full tank shows the consumption since the full tank before it, for example **6.0 l/100 km** or **30.0 mpg**.
The consumption unit of the vehicle sets how it shows ([Edit a vehicle](vehicles.md)).
Electricity shows kWh per 100 km or per 100 mi, for example **18.0 kWh/100 mi**.
A vehicle with engine hours also shows the amount per hour, for example **l/h**, when both full tanks have engine hours.

A row can show these words:

| Word | Meaning |
|---|---|
| **In question** | The reading is lower than the one before. |
| **Incomplete** | Logbook mode is on, and a field that the logbook needs is empty. **Still missing** names it. |
| **Partial** | **Full tank** is off. The consumption shows at the next full tank. |
| **Previous fill-up not recorded** | **Missed the previous one** is on. |
| **No price** | The energy entry has no price, so the costs are incomplete. |
| **Not an energy this vehicle takes** | The energy is not in the **Energy types** of the vehicle. |
| **More than the vehicle holds** | The amount is more than the tank or the battery holds. |
| **Overlaps another trip** | Two trips share a time. Open one and correct **Departure** or **Arrival**. |
| **Reconciled** | NextFleet recorded this private trip to close a gap. |
| **Reconciliation overtaken** | A trip recorded later covers the same distance. Click **Void trip** to remove the private trip. |
| **Entered by** | Who recorded the entry. Only on a vehicle that another user has or had access to. |

## Change or delete an entry

Click the entry in the timeline, change it, and click **Save**.
The date and time show as where the entry was made, also when you are in another time zone.
If you move them, they take the summer or winter time of that place at the new date.
To delete it, click **Delete**.
Both show a message with **Undo**.
If the connection fails while you delete, click **Delete** again: the entry is deleted once, and you still get **Undo**.
If it fails while you click **Undo**, the message closes once the entry is back; otherwise click **Undo** again.
With Logbook mode on, a trip has **Void trip** instead of **Delete**.

> [!NOTE]
> After you change or delete a maintenance record that closes a reminder, a new record that closes the same reminder removes the **Undo**.
> This also occurs when you save a record that closes or closed the same reminder, and the save fails because there is no connection or no correct reply from the server.

A driver changes only their own entries.
The owner and the managers change all entries.

> [!NOTE]
> If another user changed the entry while you had it open, NextFleet tells you.
> Your values stay.
> **Save anyway** writes your values over the other change.
> A value the form does not show you keeps the other change.
> If your own earlier save went through but its reply was lost, NextFleet sees that the entry already holds your values and saves without asking.

> [!NOTE]
> If the owner changes the units of the vehicle while you have an entry open, NextFleet does not save it.
> The values you typed stay, and the fields show the new units.
> A number you did not change, such as the counter of an entry you edit, shows in the new unit.
> Examine the numbers, then click **Save** again.
> This also applies to a reminder, and to the reading when you take or return a car.

Next: [Logbook for the tax office](logbook.md)
