# Changelog

## 1.3.0 — not released

### Vehicle status

- A vehicle has a status: *Ready*, *In the workshop* or *Defective*.
  The owner and the managers set it with *Change status* on the vehicle page.
  Everyone who sees the vehicle sees its status and the note.
- *In the workshop* can name the workshop and the day the vehicle is expected back.
  After that day, the vehicle shows as overdue.
- The overview shows the status of each vehicle, in words and in a colour.
- Taking a vehicle that is out of use shows a warning with the status and the note.
  So does booking it for a time when it may not be back.
  You can go on all the same.
- When a vehicle goes out of use, each person whose booking is affected gets one notification.
  A later day tells only those it newly affects.
  A driver whose booking somebody else makes or moves is told too, if the status affects that booking.
- The vehicle page lists when the vehicle was out of use.
  The owner and the managers can correct or delete each time, and undo a delete.
- After you save a new maintenance record for a vehicle that is out of use, the message at the bottom offers *Back to Ready*.
  Without a click, the status stays.
- The Activity app shows when a vehicle goes to the workshop, is defective or is ready again.
  This is a fifth type, *Vehicle status*, with mail off until you turn it on.
- A vehicle that is disposed of loses its status. Its history stays.
- The [user manual](https://github.com/typical42/next-fleet/blob/main/docs/user/vehicles.md#set-the-status-of-a-vehicle) explains the status.
- The API reads and writes the status, and sync carries the history ([API](https://github.com/typical42/next-fleet/blob/main/docs/api.md#status-and-outages)).

## 1.2.0 — 2026-12-12

### Activity

- NextFleet shows in Nextcloud's Activity app, under its own filter "NextFleet".
  Its four types are Bookings, Entries, Reminders and Access.
  Each shows in the stream.
  You can have them sent by mail in the Activity settings; mail is off until you turn it on, or on Nextcloud 31 until an administrator's default does.
  They are never a push notification: NextFleet's own notifications already are.
- A booking shows when it is made or requested, moved, cancelled, approved, asked back, declined, taken and returned.
  *Take it now* is one row, which tells a booking until the driver takes the car in that step; a handover by another, a take later on, or a take after a move or an approval ended *Take it now*, is a row of its own.
  A request nobody answered before its end, and a booking whose booker could no longer book, show with no name of who did it.
  They show once the background jobs run, dated then, for whoever sees the vehicle then; the rows of one change share one job.
  Nobody sees a row of their own action.
- A new trip, fill-up or charge, maintenance record, expense and odometer reading shows, without its numbers.
  An import shows once, with the number of entries it made.
  A deleted entry, or an undone import, no longer shows.
- A reminder shows when it is snoozed or skipped.
  Closing it with a maintenance record shows as that record.
- Access shows when the owner gives it, changes its role or takes it away, and when someone gives it up.
  Everyone who may see the vehicle sees it, as they already see who has access now and in which role.
  A deleted group, a member taken out of a group and a new owner show no access row; a booking they cancel shows as cancelled.
- A row shows only to the people who may see the vehicle when it is read.
  A row about another person's expense shows only to those who may see the costs.
- Deleting an account erases it from these rows too: in the stream and in mails not yet sent, it shows under its random `erased:` name, as in the logbook.
  Its own copies go, also when the Activity app was off at the deletion.
  A background job renames these rows at the next cron run, in batches, so deleting a busy driver does not time out; a new account with the same name keeps its own rows.
  If the erasure fails, the account is still deleted, and the hourly job finishes the erasure under the same `erased:` name.
  After a day of failures it stops and logs once that `occ nextfleet:pending --finish` runs it.

## 1.1.0 — 2026-12-08

### Units

- A vehicle can count miles.
  Readings and trips stay in miles, and every screen shows miles for this vehicle.
  A vehicle in miles can also count engine hours.
- A vehicle can fill up in US gallons or UK gallons.
  The amount, the price per gallon and the tank size stay in gallons.
  Existing vehicles keep litres.
- CNG has its own unit: kilograms, cubic metres or gasoline gallon equivalents (GGE).
  A GGE is 5.660 lb of natural gas, which is 2.5673328142 kg, as NIST Handbook 130 defines it.
  The amount and the price per unit of a CNG fill-up use it, and the consumption shows it per 100 km or per 100 mi.
  CNG fill-ups that you recorded before show kilograms.
  Their numbers do not change.
  CNG is sold by the kilogram, so the numbers are most likely kilograms.
  A CNG fill-up is no longer compared with the tank size, which counts the liquid fuel.
  A vehicle with only CNG is no longer asked for a tank size.
- A new vehicle gets its units, its currency and its country from the region of your Nextcloud locale.
  For example, **English (United States)** gives miles, US gallons, miles per US gallon and US dollars.
  Before, every new vehicle was German, in kilometres, litres and euros.
  Only Germany gives the German rules; every other region gives **Generic**.
  A locale without a region gives kilometres and litres, and no country, except German, which counts as Germany.
  A country that you selected in the settings stays.
- The settings show the units of new vehicles beside the country, and you can change them there.
  The sheet that adds a vehicle shows the volume unit, the gas unit and the consumption unit too.
- The counter unit of a vehicle cannot change after its first reading, trip, reminder by counter, next due of a maintenance record or handover, deleted ones included.
  The volume unit cannot change after its first fill-up of petrol, diesel or LPG, or after a tank size.
  The gas unit cannot change after its first CNG fill-up.
  A new unit would change the meaning of every recorded value.
- A vehicle shows the consumption of petrol, diesel and LPG in its consumption unit: litres per 100 km, kilometres per litre, miles per US gallon or miles per UK gallon.
  You can change it at any time.
  Existing vehicles keep litres per 100 km.
- Electricity shows kWh per 100 km or per 100 mi, by the counter.
- The CO₂ estimate of a vehicle in gallons counts the litres that the gallons hold.
  CNG now has a CO₂ estimate in Germany: 2620 g per kilogram, worked out from the gas make-up that the Umweltbundesamt measured.
  CNG in GGE counts its kilograms, and CNG in cubic metres has no estimate.
- A German vehicle that counts miles gets the Fahrtenbuch and the mileage claim.
  Both show the odometer and the distances in miles, as you recorded them, and the kilometres of each trip beside them.
  Each trip's kilometres are its miles × 1.609344, rounded half up to a whole kilometre.
  The claim values these kilometres.
  A note on both pages gives the factor.
- After a conversion of the odometer, the Fahrtenbuch and the mileage claim of each year with converted trips show the date of the conversion.
  Their note says that the numbers recorded up to the conversion were converted, not read.
- The German words for the odometer say **Zählerstand**, not **Kilometerstand**, where the vehicle can count miles.
- The plain logbook shows miles for a vehicle that counts miles.
- Reminders, notifications, reminder mails and `occ nextfleet:reminders` show a counter reading in the unit of the vehicle, for example **due at 10000 mi**.
  The check-in notice does too.
- The **Oil change** template offers a vehicle in miles every 9300 mi with a warning 600 mi before: its 15000 km and 1000 km, rounded to a hundred.
- **Statistics** has the new choice **Units**: **My units** or **Each vehicle's units**.
  **My units** is the default: it shows all distances, costs per distance and consumptions in the units of your settings, and adds up vehicles in kilometres and in miles.
  Each trip's distance is changed alone and rounded to a whole unit.
  **Each vehicle's units** shows a section for each unit, as before.
  NextFleet keeps your choice, and the **Partners** page follows it.
  Vehicles in engine hours always keep their own section.
- The CSV of a partner's trips has the new columns `shown_distance` and `shown_unit` at the end of each row: the distance as the page shows it.
- The CSV export of fill-ups has the new columns `volume_unit` and `gas_unit` at the end of each row.
  The other columns keep their places.
- The Spritmonitor and LubeLogger imports change each value to the units of the vehicle.
  A file in miles and gallons keeps its numbers in a vehicle in miles and gallons.
  The import form starts with the units of the vehicle.
  The Spritmonitor import reads CNG amounts as kilograms; for a LubeLogger file, you select the unit of CNG.
  CNG in cubic metres cannot be changed to a different unit, or from one.
  A vehicle that counts engine hours takes a file in hours.
- The owner can change the counter unit, the volume unit and the gas unit of a vehicle that holds values: **Edit vehicle**, then **Change units…**.
  Each change keeps the numbers and changes only the unit, or converts each value one time.
  A preview shows the last reading and fill-up before and after, and the trips whose distance no longer agrees with their readings.
  **Undo** takes the change back until a value in one of the units changes: a new reading, trip or fill-up, a changed counter or amount, a changed unit or tank size, or another unit change.
  A trip's purpose, a deleted entry and the reminders' background checks do not end it.
  If **Undo** is refused, the message names what ended it.
  A change whose answer was lost on the way is recognised when the vehicle is read again, so **Undo** is offered and a retry is not refused as another user's change.
  After a conversion, the notification of a reminder is sent again with the new number; its mail is not sent again.
  A vehicle that you added before 1.1.0, in units that are not those of your settings, shows a hint with **Change units** and **Keep**.
  A vehicle in Logbook mode cannot convert. Its logbook and print show the change of the unit name as a dated line.
  `occ nextfleet:units` does the same for an administrator.
  An entry, a reminder or a handover that another user has open during the change is not saved in the new unit.
  The sheet keeps the values, shows the new units, and asks the user to examine the numbers.
- API: amounts are in the units of the vehicle.
  `odo_unit` takes `mi`, and the new field `volume_unit` takes `l`, `us_gal` or `uk_gal`.
  The new field `gas_unit` takes `kg`, `m3` or `gge`.
  The new field `consumption_unit` takes `l_100km`, `km_l`, `mpg_us` or `mpg_uk`.
  A consumption figure has the new field `unit`: the consumption unit its `value` is in, or null for electricity, CNG and a figure per hour.
  A change of a unit that holds values is refused with the reason `unit_in_use`.
  `/api/v1/preferences` has the new fields `odo_unit`, `volume_unit`, `gas_unit` and `consumption_unit`: the units of new vehicles.
  `…/statistics` and a partner's trips take the new parameter `units`: `mine` for the caller's units, `vehicle` (the default) for each vehicle's.
  A consumption line in `…/statistics` has the new field `amount_unit`, and each trip of a partner the new field `per`.
  `/api/v1/preferences` has the new field `figure_units`: the choice of the Statistics screen.
  The new routes `…/units/preview`, `…/units` and `…/units/undo` change the units of a vehicle; they refuse with the reasons `logbook_kept` and `not_undoable`.
  `…/units` answers the vehicle and the change's id; `…/units/undo` takes that id as `change`.
  A refused undo has the new field `ended`: `entry`, `edit` or `vehicle`.
  `/api/v1/preferences` has the new fields `dismissed_unit_hints` and `units_since`.
  A write of a reading, a trip, a fill-up, a maintenance record, a reminder, a check-out or a check-in takes the new optional field `units`: the units that the form showed.
  If the units of the vehicle changed since, the write is refused with 412 and the reason `units_changed`.
  A vehicle has the new read-only field `units_frozen`: for `odo_unit`, `volume_unit` and `gas_unit`, whether a change would be refused.
  For its owner, a vehicle has the new read-only field `unit_change`: the id of its newest unit change, or null when there is none or it was undone.
- The edit sheet shows a unit that holds values greyed out, with a line that points to **Change units…**.
  A new vehicle type does not change such a counter unit, and the sheet says so.
- **Statistics** names the unit in **Distance by trip category** and **Distance by driver**, for example **Distance by driver (mi)**.
- The demo seed adds five vehicles in their own units: from the US, the UK, Canada and Japan, and a US car in Germany that counts miles.
  With `--grant-to`, the first account drives them, and each has a handover by the owner.

### Money

- Amounts show as many decimals as their currency has: none for yen or won, three for the Kuwaiti dinar.
- A price field takes no decimals in a currency without cents.
- A price field in a currency with three decimals, such as KWD, reads `1.234` as 1.234 dinars.
  Before, it read 1 234 dinars.
  NextFleet keeps two decimals, so the third decimal rounds half up.
  The field shows the amount that NextFleet saves before you save.

### Fixed

These faults were in 1.0.0.
Faults in what 1.1.0 adds were fixed before this release and are not listed.

- When somebody saves the file that you import at the same moment, or another write to the vehicle comes at the same moment, the import says so in words, and you can try again.
  Before, it showed the server's English.
- When another write comes at the same moment as **Undo** of an import, you can tap **Undo** again.
  Before, the toast showed the server's English and no **Undo**.
- When **Undo** finds no connection, you can tap **Undo** again when you are back online.
  Before, only **Dismiss** was left.
- When you delete something while **Undo** of an earlier delete is still on its way, the toast keeps the **Undo** of the new delete.
  Before, it could disappear.
- When **Undo** fails after you deleted or changed something else, the toast still offers **Undo** of the new change.
  Before, it showed the failure of the earlier **Undo** instead.
- When the owner changes the currency of a vehicle while you import into it, nothing is imported.
  Before, the amounts could stay in the old currency.
- When you add somebody to the reminder list at the moment their access to the vehicle ends, the list follows the same rule as when you add them afterwards.
  Before, they could stay on the list and get reminders for a vehicle that they cannot open.
- When a vehicle goes to a new owner at the moment the old owner gives somebody access, the access is not given.
  Before, it was given. Access given to the new owner this way counted again after the vehicle went to somebody else.
- When the owner switches off **Also counts engine hours**, a change to an energy, maintenance or odometer entry keeps its engine hours.
  Before, the change deleted the hours of an energy or maintenance entry, and it put the hours of an odometer entry on the main counter.
  The hours also stay when the owner switches them on again while you have the entry open.
- The German Fahrtenbuch of a vehicle that counts engine hours shows *Betriebsstunden*, and a note says that the counter counts no kilometres.
  Before, it called the hours kilometres.
- When you change an entry or a booking in another time zone, its date and time show as where it was made, and stay so.
  Before, a change moved them to your time zone, so a trip could move to another day or another year of the Fahrtenbuch.
- When you move the date or time of an entry or a booking that was made in another time zone, it takes that zone's summer or winter time at its new date.
  Before, a move across the change to summer time kept the old offset, and the time was an hour off.
  An entry or booking from before this version keeps the old rule.
  An app sends `<name>_tz`, the time zone a moment was stated in, beside `<name>_off`.
- When the connection fails while you save a new entry or vehicle, and you correct a value before you try again, the correction is saved.
  Before, the entry or vehicle could keep the first value without a word, if the first try had arrived. The entry type, and the engine of a new vehicle, now stay until a save goes through.
- When the connection fails while you save a new reminder, booking, budget or cost centre, or take a car now, **Try again** saves it once, with what you corrected.
  This also holds for the HU/AU month and year that you type from the sticker.
  Before, a reminder could be saved twice and remind twice, and a booking, a budget or a cost centre was refused as taken by itself.
  When the correction is refused, also because somebody changed the row meanwhile, the form says that the row was saved without it, as for a new entry or vehicle.
- When the connection fails while you attach a document, attaching it again attaches it once.
  Before, the document could be attached twice.
- The app sends a new grant under a `client_uuid`, as every other create, so a retry after a lost answer writes nothing and a role changed in between follows as a role change.
  When the new grant was taken back before the retry, **Give access** says so, and the next click gives access anew.
  Before, a retry after a lost answer granted again, also when the grant had been taken back meanwhile.
- When a document cannot be attached or a file cannot be imported, the message also says that the file, the vehicle or the entry or booking it belongs to may have been deleted.
  Before, it said only that a file shared with you does not work.
- When the connection fails while you save a new entry or vehicle, and somebody deletes it before you try again, **Try again** says that it is gone, and the next try saves it anew.
  Before, it could be shown as saved.
- A new vehicle sent again after the connection failed shows the cost centre fields as a new one does.
- When you change an energy entry but not its amount or total price, it keeps its price per unit, even when the price and the total do not match, for example after a discount.
  Before, the price was worked out again from the total.
  A price per unit that you typed also stays when you change the amount or the total; only a price worked out from the total is worked out again.
- When you change an energy entry, it keeps the charging place and DC switch that the sheet does not show, as an app may have set them, unless you change the energy or the place.
  Before, the change deleted them.
- An app that leaves `unit_price`, `location_kind`, `is_dc` or `second_odo` out of a change keeps the stored value, by the rules in `docs/api.md`; `null` empties it, and works a price out from the total.
  Before, a field left out was emptied.
- **Snooze until** takes any day after your today, where you are.
  Before, the server counted its own day: in the evening west of UTC, the day after today was refused, and soon after midnight east of UTC, today was taken.
- A snooze lasts until midnight where you snoozed, at the start of the day you picked.
  Before, it ended at midnight UTC: in New York in winter, at 19:00 the evening before, and a snooze until tomorrow made there in the evening ended at once.
  An app sends `off` as the offset where that day starts.
- When an app sends a fill-up again whose price you may not see, the answer no longer marks it as without a price.
- When an import fails, or you undo an import, sending another import, or the same one, again still gets its first answer.
  Before, the other import could run a second time and import its rows twice.
- An import sent again after the connection failed is not imported twice, also on a server without a memory cache.
  Before, such a server imported it again, and **Undo** no longer took back the first import.
- When a driver loses the right to book a vehicle, their bookings of it that are not taken yet are cancelled.
  This is so when the owner removes their access or makes them a viewer, when they leave or are taken out of the group, when the group or their account is deleted, and for the old owner after a transfer.
  They get a notification that says why, also when they left themselves; a deleted account gets none.
  A vehicle that they have stays with them until it is returned. Before, the bookings stayed and kept the vehicle blocked, and the driver could no longer cancel them.
  The update cancels the bookings left from before too, and notifies the driver.
- When you move your own booking to start now and end by midnight, it needs no approval, as **Take it now** does not, unless it still waits for an answer or the owner made you ask for **Take it now**.
  Before, it waited for approval.
- A booking cannot be approved, moved or taken while its driver cannot book the vehicle; it can only be cancelled or declined, and the list offers nothing else for it.
  Switching approval off cancels it, and tells the driver why.
- When a driver's access ends, or their account is deleted, at the moment somebody books for them or a vehicle goes to them, the booking or the transfer is refused.
  Before, it could be saved.
  This holds too when another request deleted the account an instant before, also for a grant and a notice list.
- When the connection fails while you book a vehicle, and the owner lays it up or disposes of it before you try again, **Try again** shows the booking.
  Before, it was refused because the vehicle is not in service, though the booking stood. A booking sent at the moment the vehicle is laid up is refused.
- Fifteen minutes after an account is deleted, NextFleet erases it once more: a booking, a counter reading or a vehicle saved in its name while it was being deleted gets a random name too, and the booking is cancelled.
  Before, such a row kept the account's name, and a new account with that name could take it over.
  A background worker that looked the account up before it was deleted no longer skips this.
  When this second erasure fails while the first is still running, the hourly job still finishes it; the same holds for a deleted group's revokes.
  Before, the first to end could take the other off the job's list.
- When you save an entry that somebody deleted while you had it open, the sheet says that the entry was deleted.
  Before, it showed "No such vehicle", in English.
- When you save a vehicle, a partner or a cost centre at the instant somebody deletes it, the sheet says that it is no longer there.
  Before, it said that it was changed somewhere else. An app gets a 404 where it got a 412.
- When something is refused because your role changed, your session ended, there were too many requests or the server did not answer, every screen says so in words.
  Before, it showed the server's English. An app gets a 404 that names the missing row, such as "No such vehicle or fill-up".
- When the owner adds the counter to a driver's energy or maintenance entry, the counter reading is the driver's, so the driver can answer that the counter was replaced.
  Before, the driver was refused.
  The update gives such counter readings saved before back to the driver.
  If the driver's account was deleted, a counter reading that you add, change or bring back on their trip, energy or maintenance entry is yours, so the question reaches somebody.
- When a partner is merged or deleted, or a vehicle goes to a new owner, **Undo** of a trip that you voided still works.
  Before, it was refused.
- The personal data export treats a vehicle in its owner's trash as one that you can no longer see.
  Before, it showed your reminders and the bookings that you answered on it in full.
- The personal data export shows the access and the reminder and booking lists that you set up on a vehicle only while you may see them in NextFleet: the access while you own the vehicle, the lists while you may edit it. Your own place on a list shows while you can see the vehicle.
  Before, a former owner or a manager made a viewer got them in full, as somebody else had changed them since.
- The personal data export says in your language why it leaves out the rest of a row.
  Before, it said so in English.
- Someone who chose formal German (`de_DE`) gets reminder mails, budget warnings, the personal data export and notifications from background jobs in German, also on Nextcloud 31. There it is the informal German, because Nextcloud 31 cannot load the formal one by name.
  Before, they came in the server's default language.
- Someone whose language NextFleet has no words for gets notifications in the server's default language, else in English, as mails already did.
  Before, a notification could come in the language of whoever caused it.
- When you dismiss a hint in one browser tab, a hint that you dismissed in another tab stays dismissed, also when both tabs save at the same moment.
  Before, it could come back.
  In `/api/v1/preferences`, a write of `dismissed_hints`, `dismissed_logbook_hints` or `dismissed_unit_hints` adds to the stored list and no longer replaces it, so no write takes a dismissal back.
- When `occ nextfleet:reminders --send` runs at the same moment as the hourly job, each person still gets one reminder mail that day.
  Before, the day's news could come in two mails.
- When the vehicle was changed somewhere else before you click **Switch Logbook mode on** on the **Overview**, the next click switches it on.
  Before, every click was refused until you reloaded the page.
- On 29 February, **Last 12 months** starts on 1 March of the year before, and the period that it is compared with ends there.
  Before, both were a day off. On 28 February a year later, the two periods no longer both count 29 February.
- Under Logbook Mode, the audit trail marks a change to a trip as late exactly when the Fahrtenbuch shows it as *Nachträglich*.
  Before, the trail could call a change on time when the trip had been entered before it ended, or when its end had been moved later.
- A trip needs the plate that the vehicle had when the trip started, in the Fahrtenbuch, the mileage claim and the timeline.
  Before, clearing the plate made every earlier business trip incomplete, and the mileage claim paid nothing for them.
- The Fahrtenbuch, the mileage claim and the CSV files of a past year show the vehicle as it was in that year: the header and the file name name each plate it had in that year, and the country and vehicle type are the ones at the end of that year.
  Each line of a partner's CSV names the plate that the vehicle had when the trip started.
  Before, they used today's plate, country and vehicle type, so a change made later changed the papers of every past year.
- When you click **Save anyway** in the vehicle sheet of a vehicle that only you use, the cost and booking settings keep the change made somewhere else.
  Before, the save put back the settings that the sheet had read when it opened, though it did not show them.
- When a maintenance entry marks the HU/AU as done, the next HU/AU is due at the end of the month that the new sticker names.
  Before, it was due on the day of the month that the work was done, so it showed as overdue while the sticker was still valid.
  The update moves an HU/AU that a maintenance entry made due in the middle of a month to the end of that month.
  A date that you typed stays, and so does one that a skip moved on. To correct such an HU/AU, change its date to the end of the month on the sticker.
- When the connection fails while you take or return a car, and the first try arrived, **Try again** goes on as if it had answered: a returned car asks for its trip.
  It knows the first try by who handed the car over, so a handover by somebody else is not taken as yours, and a change of units in between changes nothing.
  Before, it said that the car was not out, or that the booking was taken meanwhile, and asked for no trip.
  An app may send the booking's `updated_at` with a check-out or a check-in, which then answers 412 when the booking changed since; a booking has the new fields `out_by` and `in_by`: who handed the car over and who took it back.
  A cancel or an answer to a request whose reply was lost no longer says that it was not saved when the list shows it saved.
- When the connection fails while you delete an entry, a reminder, a vehicle, a document or anything else, deleting it again goes through and offers **Undo**.
  Before, it said that the row was deleted somewhere else, or not removed, and **Undo** was gone. A deleted vehicle stayed in the list until you reloaded the page.
  The same holds when somebody else deleted it first.
  When you leave a vehicle and the connection fails, it leaves the list once your access is gone.
  An app gets a 200 with the deleted row where it got a 404.
- When the connection fails while you click **Undo**, and the undo arrived, the message closes and the row shows again.
  When it did not arrive, or the server was too busy, **Undo** stays.
  For the undo of an edit, when the entry holds its values from before the edit again, the undo counts as done; when it holds other values, the message says that it may have been undone and shows the entry as it is now.
  Before, **Undo** was gone, and the row stayed hidden until you reloaded the page.
  An app that undoes an import twice gets the first answer where it got a 409.
- When the connection fails while you save a change to an entry, a vehicle, a reminder, a booking, a partner, a cost centre or a budget, or snooze or skip a reminder, and the first try arrived, **Try again** sees that your change is saved and takes it as saved.
  A value that you corrected meanwhile is saved over it.
  Before, it said that the row was changed somewhere else, and a form offered **Save anyway**, which wrote your values again; a recurring reminder skipped again skipped its next occurrence too.

## 1.0.0 — 2026-11-26

### Partners

- A partner is now a record in the list of the vehicle owner.
  All vehicles of the owner share the list.
- The upgrade makes one record for each partner name on the trips of an owner.
  Two names that are written differently stay two records.
- A trip keeps its partner name as you entered it.
  The logbook shows this name.
- The partner field of a trip offers all partners of the owner.
  The partners of this vehicle come first, the most recent first.
- Drivers and managers see the names of the owner's partners.
  Viewers see only the partner of each trip, and only the owner sees the address and the note.
- The logbook export does not show a change of a link to a partner record as a late change.
- The user manual has the new page "Partners, cost centres and budgets".
  It also says why the lists belong to the owner.
- The new **Partners** page shows the list to each vehicle owner.
  It also shows while your list is not empty, after your last vehicle was deleted or went to a new owner.
  You can change a partner, merge two spellings of one partner, and delete a partner.
  A merge and a delete ask first, because you cannot undo them.
  The trips keep the partner name as you entered it.
- The Partners page shows the trips to one partner in a period, with the distance, and saves them as a CSV file.

### Cost centres

- Trips, energy entries, maintenance records and expenses can name a cost centre.
  The vehicle owner keeps one list for all of their vehicles.
- The new section **Cost centres and budgets** in the settings holds the list.
  You add, rename, archive and delete cost centres there.
  A cost centre that an entry or a vehicle uses cannot be deleted; archive it.
- An owner of a shared vehicle uses cost centres.
  Other owners turn them on with **Use cost centres and budgets**.
- **Edit vehicle** > **Costs** sets the default cost centre of the vehicle.
  New entries get it; the entries already there keep theirs.
- Each entry except the odometer has the field **Cost centre**, also for a driver who does not see the costs.
  A driver selects from the list of the owner and cannot add to it.
- The demo seed gives a shared fleet two cost centres and a default on one vehicle.
- **Statistics** has the new section **By cost centre**: the trips, the distance and the costs of each cost centre.
  A trip counts its distance to its cost centre; costs are not shared out by distance.
- The CSV files of trips, fill-ups, maintenance and expenses have two new last columns: `cost_centre_code` and `cost_centre_name`.

### Budgets

- The owner sets a budget for each vehicle and calendar year in **Edit vehicle** > **Costs**, net or gross.
  It shows when the owner uses cost centres and budgets.
- The budget counts energy, maintenance and expenses, net or gross as the budget says.
  The loss of value does not count.
- Whoever sees the costs of the vehicle sees its budget; only the owner changes it.
- When the costs of the year reach 80 % and 100 % of the budget, the owner and the managers get a notification and an email, one time each.
  Costs that pass both shares at once get only the 100 % message.
  The email comes only when the vehicle sends reminder emails.
  A raise of the budget above the costs lets the message come again.
- The demo seed gives the shared Passat a budget that its costs this year have used to 85 %.
- **Statistics** shows the budget under the costs chart, for one vehicle and a calendar year.
  The bar turns yellow at 80 % and red at 100 %, where the messages go out.

### For apps, scripts and admins

- A trip answer and the trip rows in sync have the new field `partner_uuid`.
  A request still sends the partner name in `partner`, and the server links the record.
- The new routes under `/api/v1/partners` list, read, rename, merge and delete the partners of the owner.
  They also give the trips of one partner in a period.
  `/index.php/apps/nextfleet/partners/{record}/csv` gives these trips as a CSV file.
  A merge into a partner that is not in the list is refused with `target_gone`.
  A partner, a cost centre or a budget that is gone answers 404 with its own message.
- A merge or a delete of a partner changes no partner name on a trip.
  It changes only the link, and the logbook export does not show it as a late change.
- Sync has the new key `partners`: the partner lists of the owners whose vehicles you can open.
- `occ nextfleet:check` finds a trip that has a partner name but no link to a partner record.
  `occ maintenance:repair` links such a trip.
- `occ nextfleet:transfer` copies the partners on the trips of the vehicle into the partner list of the new owner.
  A partner of the same name in that list is used.
  The trips keep their partner name.
- When the account of an owner is deleted, the partner list of the owner is deleted too.
  The trips keep their partner name.
- The personal data export shows your partner list in full.
- After the upgrade, each app starts its sync again from the start.
- The new routes under `/api/v1/cost-centres` list, add, change, archive and delete the cost centres of the owner.
  A cost centre that an entry or a vehicle uses cannot be deleted; archive it.
- Trips, fill-ups, maintenance records and expenses have the new field `cost_centre_uuid`, and so has a vehicle for its default.
  A new entry without the field gets the default of the vehicle; `null` means none.
  A change without the field keeps the cost centre of the entry.
- A vehicle answer has the new field `uses_cost_centres`, and the preferences have the new switch `cost_centres`.
- Sync has the new key `cost_centres`, as for partners.
- `occ nextfleet:transfer` copies the cost centres of the vehicle into the list of the new owner.
  A cost centre with the same code in that list is used, else one with the same name.
- When the account of an owner is deleted, the cost-centre list of the owner is deleted too.
- The new routes under `/api/v1/vehicles/{uuid}/budgets` list, set, change and delete the budgets of a vehicle.
  A second budget for a year is refused with `year_taken`, a vehicle without a currency with `no_currency`.
  The currency of a vehicle with a budget stays.
- Sync has the new table `budgets` in `changes`, left out for a reader who does not see the costs.
- `occ nextfleet:reminders --send` checks the budgets too, as the hourly job does.
- `/api/v1/statistics` has the new keys `by_cost_centre` and `budget`.

## 0.6.2 — 2026-11-24

### Fixed

- On a phone, the lists in **New entry** and in the other sheets open over the sheet, and you can choose an item.
  On some Nextcloud servers, a list opened behind the sheet.
- A tap on a short list, for example **Category**, opens the list and not the keyboard.
  You cannot type into a short list: choose an item from it.
- When the keyboard is open, a list stays in the part of the screen that you can see.

## 0.6.1 — 2026-11-08

### Fixed

- When you delete a maintenance record that closes a reminder, the reminder returns to its due date, counter reading and snooze from before the record.
  This is also true when you change the record so that it no longer closes the reminder.
  It is also true when you changed how often the reminder repeats after the record.
  When you change the **Date** or the **Counter reading** of the record, the reminder keeps its snooze.
  **Undo** of a delete restores all of it.
  When you delete a record from before this version, the reminder is due on the date and counter reading of the record, as before.
- When a reminder no longer repeats and a newer record closes it, a delete of an older record does not open the reminder again.
- When you delete a maintenance record and enter it again with another date, you get the notifications and mails for the new due date.
  This is also true when this version sent them for the old due date.
- When you change the due date or the counter reading of a reminder, a notification that disappeared comes back if it applies to the new due date.
- After you delete or change a maintenance record that closes a reminder, a new record that closes the same reminder removes the **Undo**.
  This also occurs when you save a record that closes or closed the same reminder, and the save fails because there is no connection or no correct reply from the server.

## 0.6.0 — 2026-11-05

### Vehicles

- **Edit vehicle** has four sections, each under a heading: **Vehicle**, **Costs**, **Access** and
  **Bookings**.
- A vehicle that only its owner uses shows no **Bookings** section and no **Drivers and viewers see
  costs**. They show once somebody else has or had access. A hidden setting keeps its value.
- Each switch says in a short line what it does.

### Bookings

- The owner decides in one place whether bookings need approval on all their vehicles: in
  **Settings**, under **Bookings**. The switch shows once somebody else has or had access to one
  of their vehicles.
- Each vehicle chooses **As for all my vehicles**, **Always** or **Never** in place of its switch.
  A vehicle that asked for approval is now **Always**; every other one follows the owner, whose
  setting starts off, so nothing changes until the owner changes it.
- When approval stops, by the vehicle or by the setting for all, the bookings that wait are
  approved. A vehicle given to a new owner keeps its approval.
- The owner can make one driver ask for approval for each **Take it now**, also when the car is
  back by midnight: switch off **… may take it now without approval** on the driver's row under
  **Access**. The switch shows while the vehicle asks for approval. Every driver keeps **Take it
  now** as before.
- Each person or group on the booking notice list hears its own events: the owner can hear of
  everything while the drivers hear only of a car taken now. Each one on the list keeps the
  events the list heard before. Somebody on the list twice gets each notice once.
- While the list is empty, it shows the owner's row, **You (owner)**. **Booking notices go to**
  offers the owner first, so the owner can stay on a list that holds others.
- The owner or a manager can book a vehicle for a driver, or for anybody else who may book it.
  The booking is the driver's and needs no approval. The driver gets a notification with a
  **Seen** button. If the driver cancels it, whoever made it hears of it.
- **Book** asks the owner or a manager **For** whom. The booking shows the driver who booked it
  for them, and the approvers whether the driver has seen it yet.

### For apps, scripts and admins

- The OCS API carries the new routes and fields, and v1 now promises them:
  - `POST …/bookings/{booking}/seen`, and `GET …/vehicles/{uuid}/bookers`, whom an approver may
    book for.
  - A vehicle's `booking_approval_rule`: `default`, `always` or `never`. Create and update take it.
  - `booking_approval` in `/api/v1/preferences`, the owner's setting for all vehicles, and
    `owns_shared`, whether the switch shows.
  - A grant's `take_now` and a booking recipient's `events`, on read and on write.
  - `user_id` on a new booking, and a booking's `seen_at` and `created_by_name`.
  - `take_now` in `may`, always for the owner and the managers, and for a driver while one of
    their grants allows it.
- A vehicle's `booking_approval` stays the approval that applies. Writing a value that differs
  from it sets **Always** or **Never**
  ([API](https://github.com/typical42/next-fleet/blob/main/docs/api.md#booking-approval)).
- Posting a booking recipient that is already on the list, with `events`, sets its events.
- A vehicle's `booking_notices` are now what the owner hears while the list is empty, and what a
  new recipient starts with. Changing them changes no recipient on the list.
- The first **Seen** on a booking moves its `updated_at`, so a client that read it before gets a
  412 on its next write.
- `occ upgrade` adds the new columns and keeps every setting's effect, as the Bookings section above says.
- `occ nextfleet:seed --grant-to` makes the demo Volvo a pool car with every booking rule set.
  Give `--grant-to` twice for a pool car of two drivers.

### Documentation

- The user manual shows how to set up a pool car, step by step, from the first driver to a
  booking for a driver
  ([access](https://github.com/typical42/next-fleet/blob/main/docs/user/access.md#set-up-a-pool-car)).
- The docs warn that a German tax audit can reject the logbook: the admin of the Nextcloud can
  change its database without a trace
  ([legal](https://github.com/typical42/next-fleet/blob/main/docs/legal.md#a-german-tax-audit-can-reject-the-logbook)).

## 0.5.0 — 2026-11-02

### Access

- The owner can keep a vehicle's costs from its drivers and viewers: switch off **Drivers and
  viewers see costs** in the vehicle sheet. They then see no sums, no prices and no expenses of
  others, no receipts on others' entries or bookings or on the vehicle itself, and no mileage
  claim. They still enter amounts and see the ones they entered. The owner and managers always see
  the costs.
- On someone else's booking, the button reads **Hand over to** and the driver's name.

### Bookings

- The owner chooses who gets a notification about a vehicle's bookings, people or groups, in
  **Booking notices go to**, and what they hear of: a booking ahead, the car taken now, returned,
  cancelled, or moved to another time. With nobody on the list, the owner hears of them.
- The owner can make a driver's bookings wait for approval: switch on **Bookings need approval** in
  the vehicle sheet. The owner and the managers get a notification and answer with **Approve**,
  **Ask back** or **Decline**, with a comment if they like; the driver gets a notification of the
  answer. A booking that waits holds its time, and others see it as **Requested**. It cannot be
  taken until it is approved, and if it is not approved by its end, it is declined. A new start or end
  set by the driver makes it wait again. The driver answers **Ask back** by changing the booking; it
  then waits again. A new manager or a new owner gets a notification for each request that waits.
  **Take it now** needs no approval while the car is back by midnight. The booking notices list
  hears of a booking once it is approved.

### Statistics

- **Statistics** in the navigation replaces the Costs page. It shows all your vehicles or one,
  over a calendar year, the last 12 calendar months, all time or two days you choose. **Costs** on a vehicle
  opens it on that vehicle.
- It shows the costs by category and each one's share, the cost per 100 km over time with the
  vehicles side by side, the consumption, the distance by business, private and commute trips, and
  each driver's trips, distance and business share. The owner and managers of a vehicle see every
  driver; everyone else sees only their own trips. All time shows the years side by side.
- CSV export moved there: choose one vehicle and a calendar year.

### For apps, scripts and admins

- The OCS API carries the new routes and fields, and v1 now promises them: `…/statistics`;
  `…/vehicles/{uuid}/booking-recipients`; `…/bookings/{booking}/approve`, `…/ask` and
  `…/decline`; a vehicle's `costs_shared`, `booking_notices` and `booking_approval`, which create
  and update take too; a booking's `approval`, `approval_comment` and `approval_by`, and its
  `approval` in a 409 and in the vehicle's `my_next_booking`; `costs`, `approve`, `ask` and `decline` in `may`.
- Where a reader may not see a vehicle's costs, the money fields they may not read are null, the
  mileage claim is a 403, and somebody else's expense, a document on their entry, a receipt on
  their booking or a receipt on the vehicle is a 404
  ([API](https://github.com/typical42/next-fleet/blob/main/docs/api.md#costs)).
- `…/costs/{year}` rates the year's cost per distance over its months, as Statistics does: a month
  driven without a cost counts at 0, and a cost in a month without a distance is not in the rate.
- Sync answers `reset` also after a change of `costs_shared`, after a change of access to a
  vehicle that keeps its costs, and after a role change that gives or takes `edit`.
- `occ upgrade` adds the new columns and the booking notices table, and changes no row. Every
  vehicle hears of a booking ahead and the car taken now from then on, so its owner gets these
  notifications without choosing them.

## 0.4.1 — 2026-10-26

Supports Nextcloud 35. NextFleet now runs on Nextcloud 31 to 35.

Update NextFleet to 0.4.1 before you upgrade Nextcloud to 35. If you upgrade Nextcloud first while
the app store is off or unreachable, the upgrade disables NextFleet 0.4.0 and logs an error and a
warning about it; installing and enabling 0.4.1 afterwards brings it back with all its data. With
the app store reachable, Nextcloud may fetch 0.4.1 itself during the upgrade.

## 0.4.0 — 2026-10-15

A vehicle says what it is: a display name, and the EU type codes from its registration
certificate. A vehicle that counts kilometres and engine hours gets its figures per engine hour too.

### Vehicles

- A vehicle can carry a display name, such as "Blue van" or "Anna's car", up to 64 characters. It
  is a second label: the plate stays what mails, exports and the logbook name the vehicle by.
  Without a plate, the display name is what the vehicle is called, in reminder notifications too.
  Search finds it and shows it under the plate.
- A vehicle without a plate is named by its display name, else make and model, on its printed
  logbook and mileage claim and in the names of its CSV files. These left the plate blank before,
  and the files carried a long code.
- The navigation shows each vehicle on two lines: the plate in bold, and under it the display name,
  or else make and model. The overview and the vehicle page say the same under the plate.
- The edit sheet asks for the EU vehicle category from field J of the registration certificate,
  such as M1 or L3e-A2, with an off-road switch for M and N. The list is grouped, searchable by
  name or code (spaces, hyphens and dots aside), and puts what suits the vehicle type first.
  Choosing a category can set the vehicle type.
- The edit sheet also asks for the EU body type, field 4 on a German certificate, such as AC for a
  station wagon, with its two-digit add-on where there is one, such as BA03 for a lorry with a box
  body. It offers only what fits the category. Without a display name, the second label reads
  make, model and body type, such as "Volkswagen Passat · Station wagon".
- A help link under each code field leads to the user docs, which say where the codes are on the
  certificate and list every one of them.

### Figures and costs

- A vehicle that counts kilometres and engine hours shows each energy's consumption per engine hour,
  such as 4.5 l/h, next to its figure per 100 km. It counts the full tanks that both have engine
  hours. Its cost and energy cost per engine hour follow their per-100 km tiles, and a full
  fill-up's timeline row states both figures. The Costs screen stays per 100 km.
- A consumption tile that cannot have a figure yet says what it needs: "Needs two full fill-ups",
  or, beside a figure per 100 km, "Enter engine hours on full fill-ups".

### For apps, scripts and admins

- The OCS API carries the new fields, and v1 now promises them: a vehicle's `display_name`,
  `eu_category` and `body_type`, which create and update take too; in `…/kpis` and
  `…/costs/{year}`, `consumption_per_hour`, `measured` and `measured_per_hour`, and the cost's
  `hours`, `value_per_hour` and `energy_value_per_hour`; a timeline row's `consumption_per_hour`.
  An unknown code, or a body type that does not fit the category, is a 400.
- `occ nextfleet:vehicles` lists the display name, the EU category and the EU body type.
- From 0.3.1, `occ upgrade` adds the three vehicle columns, empty, and changes no row. After an
  update with `occ`, reload the web server or PHP-FPM, as the
  [administration guide](https://github.com/typical42/next-fleet/blob/main/docs/admin/README.md#upgrade-the-app)
  now says: until PHP's opcache lets go of the old code, reading a vehicle fails.

### Fixed

- On Oracle, a plate, name, label, title or other short text with letters such as ü or é could fail
  to save at its full length. It now saves up to the length the form allows, as on MariaDB and
  PostgreSQL. `occ upgrade` widens those columns on Oracle only, and changes no row.
- Two full tanks at the same odometer reading, such as a top-up at the same stop, dropped the
  second one's fuel from the consumption. It now counts towards the next full tank.

## 0.3.1 — 2026-10-07

The first release: a logbook for your vehicles, with their fill-ups, maintenance, costs and
reminders, and access for the people who drive them, book them and hand them over. For Nextcloud
31 to 34, in English and German, formal and informal. 0.x because it is new.

### Vehicles and the odometer

- A vehicle is a car, motorcycle, van, truck, trailer, tractor or generator, with its plate, the
  energy it takes, its country and its lifecycle: in service, laid up (reminders pause) or disposed
  (reminders stop, the records stay, and the vehicle moves to a *Disposed of* list under the
  overview, where it still opens and can be set back). Its country sets the logbook rules, the VAT
  rates and the inspection. A new vehicle takes the country from your personal settings. Its
  currency is a three-letter code such as EUR, and it stays once a cost is recorded in it. A change
  of the plate, the country, the currency or the type is kept on the vehicle's audit trail.
- A new vehicle takes the energy from its engine, so the first fill-up needs no trip to *Edit
  vehicle*. The overview asks once whether a German vehicle keeps a logbook for the tax office;
  Logbook mode stays off until you say yes. An empty timeline offers *New entry* and *Import from a
  file…*, and *Settings* in the navigation opens your personal settings.
- The odometer is a history of readings, not a running total. A trip entered by its distance
  derives the reading. A counter read off the dashboard wins over a derived one, and a reading it
  contradicts is flagged, never rewritten. A reading lower than the one before is flagged, not
  refused, and its timeline row asks whether the counter was replaced or it is a typo. A replaced
  counter starts a new segment: distances, costs per 100 km and TCO add up the kilometres on
  either side, and no consumption or Gap is measured across the swap. A month's distance counts
  from where the counter stood when the month began.
- A vehicle can count engine hours instead of kilometres, as a tractor or a generator starts out
  doing, or both, each on its own.
- Two people saving the same thing at once cannot overwrite each other unseen: the later save is
  told so. The entry sheet then offers *Save anyway*, which writes what is on its screen.
- A save tried again after a dropped connection does not write the entry twice: the entry sheet
  and the new-vehicle sheet name what they create before sending it.
- Deleting a vehicle, an entry, a reminder or a document can be undone from the toast. A save says
  "Saved."; an edited entry can be put back as it was from the same toast.
- With no signal, the entry sheet says so and keeps everything you typed for the next try.

### Trips and the logbook

- The entry sheet takes a trip with the counter it ended on, or with the kilometres it covered,
  whichever you know, and a category: business, private or commute. The start, the destination,
  the purpose and the partner complete from the vehicle's earlier trips. The category is the one
  you last used on the vehicle, else none; the departure is the last trip's arrival when that was
  today; and the counter the last trip ended at is offered under the start counter, taken with one
  tap. An arrival before the departure, a trip with neither end counter nor distance, and an end
  counter below the start are caught before sending; an arrival more than a day ahead is refused
  with words that say so.
- The vehicle screen's timeline lists every entry, newest first and by month, with chips to narrow
  it to one kind; *Expenses* is the chip for insurance, tax, tolls and the like. However far you
  scroll, it keeps four pages of rows on screen and brings the newer ones back on the way up. A
  tap opens the entry to change or delete it. Two trips whose times overlap are flagged, and a
  private trip that closed a Gap says when a trip entered later overtook it, with *Void trip* on
  its row.
- Logbook mode, per vehicle. Trips become append-only: a delete voids the trip, which stays in the
  export, and every write leaves an audit row, also after the mode is switched off for a trip
  that set off while it was on. Switching it on locks nothing that came before. A trip that lacks
  what the country requires is saved, flagged and names what is missing.
- Gaps. Under Logbook mode the timeline shows the kilometres no trip accounts for, per month, and
  closes them one at a time with a private trip you confirm.
- The Fahrtenbuch for a German vehicle: one year as a page the browser prints, with voided trips,
  late edits and what they changed, trips changed without an audit row, and the periods the mode
  was on with the plate each was kept under. Whether a change was late is judged when the page is
  printed, from when the trip ended or was entered. When a trip was entered, changed or voided
  prints in your time zone with its offset. The categories read *Geschäftlich*, *Privat* and
  *Wohnung – erste Tätigkeitsstätte*, as on the mileage claim. A vehicle under the generic
  country gets a plain logbook in your language. *Reports* in the navigation opens both, on last
  year until the end of February.
- The mileage claim: a year's business trips at the statutory rate of each trip's day, in Germany
  0,30 € per km by car, van or truck and 0,20 € by motorcycle since 2014, citing §9 EStG. A trip
  that lacks what the country requires, or that closed a Gap, is listed and marked but left out
  of the sum, and the page says why. It says, too, that the flat rate is only for vehicles that
  are not business assets.

### Fill-ups, maintenance and expenses

- Fill-ups and charging sessions, typed as the pump shows them, with either decimal mark, or as a
  receipt prints them (`1.234,56`). The counter comes right after the total, and counters open
  the number pad. The station and the price it last charged are prefilled. A plug-in hybrid takes
  petrol and electricity; a charge says home or public.
- Maintenance records (service, repair, inspection, tyres, upgrade) and expenses (insurance,
  vehicle tax, toll, parking, fine, lease, other). *Done* on a reminder opens a record with its
  title and type filled in.
- VAT is prefilled with the country's rate on the day: in Germany 19 %, and 16 % in the second half
  of 2020. It is 0 for insurance, vehicle tax and fines, which carry none. *I reclaim VAT*
  in the personal settings makes the figures net.

### Figures and costs

- Consumption from full tank to full tank, per energy. A plug-in hybrid shows two figures, and an
  approximate wall-side kWh/100 km. A fill-up row states the figure of the stretch it closes.
- The vehicle header: odometer, consumption, cost per 100 km, energy-only cost and the total cost
  of ownership, for a period you pick, each compared with the period before. Figures that could
  not be read offer *Try again*.
- The Costs screen: one year as a bar per month, stacked in energy, maintenance and expenses, and
  the expenses by category beneath. It opens as fast on a vehicle with years of history as on a
  new one. A month with no rows says "No entries".
- A CO₂ estimate on the Costs screen from the year's fill-ups, linked to its sources with their
  years: Germany's fuel factors are from 2022. Charging uses the German grid average (344 g/kWh,
  2025) unless your personal settings give your own. None under the generic country.
- CSV export of the year from the Costs screen, as four files: trips, fill-ups, maintenance and
  expenses. Voided trips are marked, each trip says when it was entered, every row on a shared
  vehicle says by whom, and a cell that would run as a formula starts with `'`.

### Reminders

- Reminders for HU/AU, oil change, brake fluid, tyre swap or a title of your own, by date, by km or
  by whichever comes first, with warning points. A recurring one moves on from the work actually
  done. A reminder by km shows an estimated date once there is enough driving to go on.
- HU/AU from the sticker: the due banner asks for the month and year on it. Germany repeats it
  every 24 months, every 12 for a truck or a tractor.
- The due banner on the vehicle screen lists its reminders, most urgent first. *Done* opens a
  maintenance record that closes the reminder. A reminder can be snoozed to a day, or one
  occurrence skipped.
- A Nextcloud notification at each warning point, when due and when overdue, to each of the
  vehicle's recipients, in their language. A mail digest daily, weekly on Monday or monthly on the
  1st, from 07:00 in their time zone; news on a vehicle found after that day's mail was checked
  goes with the next one. A laid-up vehicle sends nothing. No calendar events: Nextcloud
  offers no way to change or remove one once the reminder is done.
- Editing a reminder's due date, due km or warnings takes back the notice it sent for what moved,
  and tells it again where it now falls, by notification and by mail. A notice whose reminder was
  done, dismissed, snoozed or deleted meanwhile is no longer shown.
- A notification or mail that fails to go out is tried again on the next hourly run, and takes
  nobody else's with it. A maintenance record refused on save takes back no notice.
- The overview sorts vehicles by urgency, each with a traffic light, its km and its most urgent
  reminder; on a phone the row wraps rather than cutting that reminder off. The dashboard widget
  *Vehicle reminders* lists the overdue, due and coming ones across every vehicle; a planned or
  snoozed one waits on the vehicle screen.

### Access to a vehicle

- The owner gives a user or a group access to a vehicle as viewer, driver or manager, in the
  *Access* section of the Edit vehicle sheet, and changes the role or takes it back there, after
  one question.
- A viewer reads. A driver also adds trips, fill-ups, readings, maintenance and expenses, and
  changes or deletes the ones they entered. A manager changes everything else too: anybody's
  entries, the vehicle, its reminders and its papers. Only the owner grants access and deletes the
  vehicle. Each screen offers only what the role allows.
- Granting follows the admin's sharing settings. With the Share API off, or the owner's groups
  excluded from sharing, the owner grants nobody. Under "Restrict users to only share with users in
  their groups" the owner grants only people who share a group with them, and only their own
  groups. With group sharing off, no group can be granted. The reminder recipients follow the same
  settings; anyone who already sees the vehicle, yourself included, can always be added.
- The person granted is told in-app: "Anna gave you access to NF-DE 100 as a driver"; a group's
  members are told on the next run of Nextcloud's background jobs. The notice goes when the access
  does, leaving the group included. Taking the access back, or taking them out of the group that
  gave it (on the next background run), also takes them off the vehicle's reminders and withdraws the
  reminder notices they were sent, as taking anyone off the list does; recipients who never
  had access, such as a bookkeeper, stay on the list. A role change, or joining the group after
  its members were told, tells nobody. Nothing is mailed.
- A vehicle someone gave you access to sorts into the overview by urgency like your own, and names
  its owner: "Owned by Anna Adler". Someone granted in person can leave it from its screen. Someone
  who reaches it through a group is told which group. Under *Who can see this vehicle* every
  grantee sees the owner and everybody else with access, by name and role.
- Once anybody else has access, each timeline row says who entered it, and the logbook gains an
  "Entered by" column (*Eingetragen von* in the Fahrtenbuch). The mileage claim lists only the
  business trips its reader entered, and says so.
- Deleting a group takes back its access, so a group made later under the same name reaches
  nothing. An account or a group deleted while it is being granted holds nothing either.

### Bookings and handover

- *Book* on the vehicle screen reserves the car for a time and a purpose. Bookings show on a
  vehicle anybody else has or had access to; alone with a car, there is nobody to book against. A
  booking over another one is refused, naming whose it is and when. A driver books, changes and cancels their own; a
  manager or the owner anybody's, and the booker is told when somebody else cancels: "Your booking
  of NF-DE 100 on 1 May 2036 at 09:00 was cancelled". The notice does not say who cancelled. A
  booking lasts at most 90 days, ends at most a year ahead and does not start in the past. The
  sheet says an end before the start, one gone by, or a span over these bounds before sending.
- *Take the car* and *Return the car* record the counter, the tank or battery level and a note as
  the car changes hands, and handover photos attach to the booking. A car still out with somebody
  else cannot be taken. Taken early, the car is gone from that moment; overdue, until it is back:
  nobody books those hours. A counter that runs backwards, or a car returned late, is flagged, never
  refused. *Take the car* starts from the counter the car last came back at when that is further
  than the vehicle's. A car nobody holds right now offers *Take it now*.
- Returning the car opens the trip, filled in from the handover; only the category is left to
  choose. A returned booking without its trip offers *Log the trip*. It stays listed, as does a car
  still out, however long ago its booking ended.
- The overview and the vehicle header say who has the car: "With Anna until Fri 02/10, 18:00",
  "With you", or overdue. The header also names your own next booking within seven days.
- A laid-up or sold car cannot be booked.

### Documents and receipts

- Papers from Files: attach the registration, the insurance or an invoice from your own Files to
  the vehicle, or to one of its entries or bookings. Everyone who may see the vehicle opens it. A
  linked paper shows as a paperclip on its row. The registration and the insurance papers are a
  manager's; a driver attaches receipts to the entries they entered, and photos to their own
  bookings.
- The receipt inbox. Choose a folder of your own Files as *Inbox folder* in the personal settings,
  and point the Nextcloud mobile app's auto-upload at it. *Inbox* then shows its images and PDFs
  that are not attached yet. Two taps attach one to an entry, or it starts a new fill-up,
  maintenance record or expense dated when the file was saved. Nothing is moved or renamed.
- *Belongs to* finds any fill-up, maintenance record, expense or booking of the vehicle by a word
  of its title or purpose, or by its date.
- Tapping a document saves its file, never opens it in the browser, whatever its type. When the
  file is gone or still being written, the screen says so.
- Papers, the inbox and the import take only files from your own home storage, never from a group
  folder or an external storage. A vehicle would otherwise serve such a file past that folder's
  own sharing rules. A paper whose file is later moved into a share, a group folder or an external
  storage stops opening, and says so, until the file is back in the Files of whoever attached it.
  The list may show a renamed or removed file's old name for five minutes; opening it is checked
  at once.
- A QR sticker per vehicle, for the glovebox, opens the entry sheet on that car.
- Nextcloud's unified search finds a vehicle by its plate, with or without spaces and hyphens, its
  manufacturer or its model.

### Importing your history

- *Import from a file…* in the vehicle sheet reads a CSV (LubeLogger format) or a CSV (Spritmonitor
  format) file from your own Files: fill-ups, maintenance, expenses and odometer readings, never
  trips. Pick the file, its format and its units. The preview shows each row as new, duplicate or
  unreadable with the reason, and asks what the file leaves open. The import then writes all of it
  or nothing, and the undo toast takes the whole import back. The same import sent again within
  the hour is answered, not imported twice, unless an entry it wrote was deleted since.
- LubeLogger files are read as an English or a German LubeLogger server writes them, with their
  dates, currency signs and thousands marks. A negative cost, or a currency sign that is not the
  vehicle's, makes the row unreadable.
- A fill-up of a fuel the vehicle does not take is imported and flagged, as one entered by hand. A
  date before 1970 makes the row unreadable. While the vehicle's currency is no three-letter code,
  only the rows with money are left out, and the preview says to correct the vehicle.
- Spritmonitor files are read with English or German headers, and the fuel and the cost type as
  codes. Each cost type has a default meaning, which the preview shows and you may change. A
  purchase price, a refund, AdBlue and hydrogen are never imported.
- A file over 5 000 000 bytes, 20 000 rows or 500 000 cells, with a line over 64 KiB or 256
  cells, or in an encoding other than UTF-8 and Windows-1252 is refused with the reason. A row with
  more cells than the header, or a value past the bounds a typed entry has, is unreadable.

### Your data

- Nextcloud's *user_migration* app exports your NextFleet data with your account: every row
  that names you (vehicles you own, entries you made, your grants, the reminder lists you are
  on and the reminders sent to you, bookings and audit rows) as a JSON file per table, deleted
  rows included. A vehicle, grant, reminder or audit row on a vehicle you can no longer see is
  listed only by its id, since its content is now somebody else's. Importing the archive restores
  nothing. Tried with `occ user:export` on NC 31
  and NC 34 (user_migration 10.5.0) and checked weekly.
- Deleting a Nextcloud account pseudonymises every row that names it, bookings included, and deletes
  only its places on reminder lists
  ([ADR 0008](https://github.com/typical42/next-fleet/blob/main/docs/adr/0008-erasing-a-driver-pseudonymises.md));
  the handover notes stay, as trips do. The pseudonym is `erased:` and 20 letters and digits, which
  no account name can be, so a new account under the same name inherits nothing. An account deleted
  while the app is disabled keeps its name on the rows; `occ nextfleet:check` reports the vehicles
  it owned and the access it held.
- Deleting an owner's account closes their vehicles: every grant on them is revoked and they move
  to the trash, their rows kept. An admin hands a vehicle on first with `occ nextfleet:transfer`.
- An erasure or a deleted group's revokes that a database error cuts short are finished by a
  background job within the hour. There, everyone on the group's vehicles' reminder lists who no
  longer sees the vehicle comes off, a bookkeeper included. A group made again under that name
  meanwhile keeps the access it was given since.
- Deleting a vehicle is a soft delete, and takes back the notifications its reminders sent. Nothing
  purges a vehicle's rows yet.
- An admin can read the database; nothing is encrypted on the client. Reminder mails go out
  through the server's mail account. What stays after an erasure, such as old trip text in the
  audit and the server's logs, is listed in [docs/legal.md](https://github.com/typical42/next-fleet/blob/main/docs/legal.md).
- The logbooks, the Reports screen and Logbook mode say that no lawyer reviewed them.

### For apps, scripts and admins

- An OCS API under `/ocs/v2.php/apps/nextfleet/api/v1` for apps such as a phone client. It signs in
  with a Nextcloud app password, which a client gets through Login Flow v2. It does what the web UI
  does, and a sync endpoint hands a client what changed since its last call. v1 only grows: a
  change that would break a client fails the tests. `openapi.json` ships with the app, where
  Nextcloud's OCS API viewer finds it. All of it is in [docs/api.md](https://github.com/typical42/next-fleet/blob/main/docs/api.md).
- Every create takes an optional `client_uuid`. Sent again under it, a create writes nothing and
  answers the row it wrote, with 200 ([retried creates](https://github.com/typical42/next-fleet/blob/main/docs/api.md#retried-creates)).
- Sync sends what changed and no more: a Reading whose flag another entry changed comes, the rest
  of its chain does not. Deleting an account that never used the app starts no client over.
- `occ nextfleet:import <uid> <vehicle-uuid> <path>` runs the import for scripts, as that user and
  through the same checks. `--dry-run` prints the preview. A `--map` text the file does not hold
  fails the command.
- `occ nextfleet:transfer <vehicle-uuid> <new-owner-uid>` hands a vehicle to another account. Its
  grants stay, the former owner keeps viewing it, and the vehicle's audit trail records the move.
- Admin commands that find, check, repair and undo without SQL: `occ nextfleet:vehicles` lists
  every vehicle's uuid, `access` and `audit` show who may do what and what changed, `check` finds
  rows that break the data model and `recompute` settles a drifted odometer again, `pending`
  finishes an erasure or a deleted group's revokes that a failure cut short, `reminders` and
  `mail-test` show what a user is reminded of and whether mail reaches them, and `restore` takes
  a vehicle out of the trash. The
  [administration guide](https://github.com/typical42/next-fleet/blob/main/docs/admin/README.md) says where the
  data lives, that only the database backup protects it, and how an upgrade migrates it.
- `occ nextfleet:seed <user>` writes a demo fleet to try it on. `--grant-to <uid>` gives that
  account access to the demo Passat as a driver, with a trip of theirs and a booking tomorrow.
  Where the sharing settings refuse that account, the fleet is still seeded and the command says
  why and fails.
- The CSV export, each sync page and each import write one `info` line to the Nextcloud log: who,
  which vehicle, what and how many rows. Set `loglevel` to 1 to see them
  ([what is logged](https://github.com/typical42/next-fleet/blob/main/docs/security.md#what-is-logged)).
- Running 0.2.0 or 0.3.0 from the repository's source? `occ upgrade` takes it to 0.3.1. It keeps
  every row but one kind: it takes off the reminder lists anyone whom neither the owner nor
  whoever listed them may share with and who does not see the vehicle, as adding them is refused
  now. An account named like an erased driver
  keeps its rows, and is named in the upgrade's output, the log and a notification to every admin.
  The upgrade adds indexes to most tables, so on a large fleet it takes a while.
  `tools/upgrade-check.sh` checks that it keeps the rows on NC 31 and NC 34, on MariaDB and
  PostgreSQL, before a release and weekly, and on NC 34 with Oracle before a release.
- Runs on Oracle as well as MariaDB/MySQL, PostgreSQL and SQLite. Oracle was tried on NC 34 with
  Oracle Free 23 and is checked weekly ([Oracle](https://github.com/typical42/next-fleet/blob/main/docs/development.md#oracle)).
- Every field a request sets has a bound: notes 10 000 characters, money 10^12 cents, counters
  10^9, and text must be UTF-8. A value past it is refused with a 400 that names the field
  ([security](https://github.com/typical42/next-fleet/blob/main/docs/security.md)).
- Report a vulnerability privately through GitHub's private vulnerability reporting, as
  `SECURITY.md` says. The first reply comes within 14 days.

### Documentation

- A [user manual](https://github.com/typical42/next-fleet/blob/main/docs/user/README.md), an
  [administration guide](https://github.com/typical42/next-fleet/blob/main/docs/admin/README.md) and a
  [developer guide](https://github.com/typical42/next-fleet/blob/main/docs/developer/README.md), written in Simplified
  Technical English. `appinfo/info.xml` links all three for the app store.
- The README says how the app was made: an AI tool, Claude Code, wrote most of it, and the
  maintainer reviewed and tested it and answers for every line. A change to the app follows
  Nextcloud's AI policy: each commit an AI tool helped with names it in an `Assisted-by` trailer,
  and the pull request says so
  ([contributing](https://github.com/typical42/next-fleet/blob/main/docs/contributing.md#ai-assistance)).
- `npm run release -- prepare <date>` and `npm run release -- build --key <path> --cert <path>` do
  the release steps up to the upload. Each stops where the maintainer commits or uploads
  ([release](https://github.com/typical42/next-fleet/blob/main/docs/development.md#release)).
