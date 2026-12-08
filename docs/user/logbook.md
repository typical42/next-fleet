# Logbook for the tax office

In Germany, the tax office takes the private use of a company car from the 1 % rule or from a logbook (Fahrtenbuch).
It accepts an electronic logbook only if no entry changes without a record.
**Logbook mode** gives you that record.

> [!IMPORTANT]
> Nobody did a legal review of NextFleet.
> Ask your tax adviser before you use the logbook for your tax return.

## What Logbook mode does

- Each change to a trip goes into an audit trail, with the old and the new values.
- **Delete** becomes **Void trip**.
  A voided trip stays in the printed logbook.
- A trip without a necessary field shows **Incomplete**.
  A trip has the plate the vehicle had when the trip started.
  A plate you change or clear later does not change an earlier trip.
  If the vehicle had no plate in NextFleet before, the first plate you type counts for all earlier trips.
- The timeline shows the gaps between trips ([Close a gap](entries.md#close-a-gap)).
- The printed logbook lists each void and each late change.
  The logbook prints the partner as the trip text, and no cost centre.
  So a change to the [partner list](partners.md#partners) or to the cost centre of a trip is not a late change.
- The numbers of the trips do not convert to a different unit.
  You can only change the name of the unit ([Change the units of a vehicle](vehicles.md#change-the-units-of-a-vehicle)).
  The printed logbook shows that change as a dated line, not as a late change.

The necessary fields depend on the category of the trip:

| Category | Necessary fields |
|---|---|
| **Business** | Plate, departure, counter at departure and arrival, destination, purpose, business partner |
| **Commute** | Plate, departure, counter at departure and arrival |
| **Private** | None. Only the distance counts. |

Logbook mode is off by default.
Only the country **Germany** has these rules.

The audit trail records only the changes made in NextFleet.
The administrator of your Nextcloud can change the database directly.
That change leaves no record, so a tax auditor can reject the logbook ([A German tax audit can reject the logbook](../legal.md#a-german-tax-audit-can-reject-the-logbook)).

## Turn it on or off

For a German vehicle, the **Overview** page asks the owner and the managers once: **Keep a logbook for the tax office with this vehicle?**
Click **Switch Logbook mode on**.

You can also use the **Logbook mode** switch in **Edit vehicle**, under **Vehicle**, then click **Save**.
To switch it off, NextFleet asks you to confirm.
The records of the audited period stay as they are.
A trip that started while the mode was on keeps its audit trail.

## Print the logbook

1. Click **Reports** in the navigation.
2. Select the **Vehicle** and the **Year**.
   Until the end of February, the year is last year.
3. Click **Open logbook**.
4. Print the page from your browser.

A German vehicle gets a German **Fahrtenbuch**.
Other vehicles get a plain logbook in your language.
The logbook shows the odometer and the distances in the unit of the vehicle.

A logbook or mileage claim of a past year shows the vehicle as it was in that year.
The header names each plate the vehicle had in that year.
The country and the vehicle type are the ones at the end of that year.
A change you make later does not change the page.

If a German vehicle counts miles, the Fahrtenbuch shows the miles as you recorded them.
Each trip also shows its kilometres, rounded to a whole kilometre.
A note under the table gives the factor: 1 mile is 1.609344 kilometres.

If a German vehicle counts engine hours, the Fahrtenbuch shows the hours as you recorded them, under the heading *Betriebsstunden*.
A note under the table says that the counter counts no kilometres.

If the owner converted the odometer of a German vehicle to a different unit, the trips recorded before the conversion show converted numbers.
The Fahrtenbuch of each year with such trips shows the date and time of the conversion.
The note under the table says that these numbers were converted and not read.
The mileage claim shows the same line and note.

## Print the mileage claim

The mileage claim lists the business trips that you recorded on one vehicle in one year, with the flat rate per kilometre.
It exists for German vehicles that count kilometres or miles.
If the vehicle counts miles, the claim shows the miles of each trip and its kilometres.
The amount uses the kilometres.
If the owner keeps the costs from you, you get no mileage claim ([Access](access.md#keep-the-costs-from-drivers-and-viewers)).

1. In **Reports**, select the **Vehicle** and the **Year**.
2. Click **Open mileage claim**.
3. Print the page.

Commutes are not on it.
The flat rate is only for vehicles that are not business assets.

Next: [Figures and statistics](statistics.md)
