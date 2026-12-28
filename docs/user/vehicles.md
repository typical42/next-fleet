# Vehicles

A vehicle is a car, motorcycle, van, truck, trailer, tractor or generator.
Each entry, reminder, document and booking belongs to one vehicle.

## Add a vehicle

1. Click **New vehicle** in the navigation.
   On the **Overview** page, you can also push `N`.
2. Type what you know.
   All fields are optional.
   - **Registration plate**, **Manufacturer** and **Model**.
   - **Display name**: a second name, for example `Blue van`.
   - **Engine**, **Vehicle type** and **Counter unit**.
     The counter unit is kilometres, miles or engine hours.
     Select the unit that the dashboard of the vehicle shows.
     A tractor and a generator count engine hours by default.
   - **Counter reading**: the reading on the dashboard now.
   - **Volume unit**, **Gas unit** and **Consumption unit** ([Edit a vehicle](#edit-a-vehicle)).
     They show the units from your [settings](settings.md).
     Change a unit only when this vehicle uses a different unit.
     **Gas unit** shows only for a CNG engine.
3. Click **Add vehicle**.

The vehicle gets the country and the currency from your [settings](settings.md).
The country sets the VAT rates, the inspection and the logbook rules.

### Display name

The display name shows under the plate, for all users who see the vehicle.
It has 64 characters at most.
Mails, notifications, the Activity stream, exports and the logbook still use the plate.

A vehicle without a plate shows its display name.
A vehicle without a display name shows its manufacturer, model and body type under the plate.

## The vehicle page

From top to bottom:

1. The name, the [status](#set-the-status-of-a-vehicle), and the buttons **New entry**, **Change status**, **Costs**, **Edit vehicle** and **QR sticker**.
   **Costs** shows only if you see the costs ([Access](access.md#keep-the-costs-from-drivers-and-viewers)).
2. The figures of the selected period ([Figures and statistics](statistics.md)).
3. The reminders ([Reminders](reminders.md)).
4. **Bookings**, only when another user has or had access ([Access and bookings](access.md)).
5. **Documents** ([Documents](documents.md)).
6. **Status history**, only when the vehicle was out of use before or is out of use now ([Correct the status history](#correct-the-status-history)).
7. The **Timeline** ([Entries](entries.md)).

You see only the buttons that your [role](access.md#roles) allows.
The **Overview** page lists all your vehicles, the most urgent reminders first.
It also shows the status of each vehicle.

## Edit a vehicle

Click **Edit vehicle**, change the fields, and click **Save**.

The sheet has four sections, each with a heading:

1. **Vehicle**: the data of the vehicle, its counter, the technical inspection (HU/AU), who gets the reminders, **Logbook mode**, the lifecycle and your notes.
2. **Costs**: the purchase price, the residual value, the currency, the **Default cost centre**, the budgets, and the switch **Drivers and viewers see costs**.
3. **Access**: who else can use the vehicle ([Give access](access.md#give-access)).
   Only the owner sees this section.
4. **Bookings**: whether bookings need approval, and who hears of bookings ([Set up a pool car](access.md#set-up-a-pool-car)).
   Only the owner sees this section.

**Bookings** and the switch **Drivers and viewers see costs** show only after you gave access to another user or a group.
A vehicle that only you use does not need them.
Each switch, and **Bookings need approval**, has a short text below it that tells what it does.

![Edit vehicle on a pool car that two drivers use, scrolled to the sections Access and Bookings.](../../design/screenshots/vehicle-sheet.png)

Some fields need a word:

- A unit that you cannot change here is greyed out.
  A line under the unit fields points to **Change units…**.
- **Energy types**: the energies that the vehicle takes.
  They decide which energy entries you can record.
- **Counter unit**: after the first counter value, you cannot change it here.
  A counter value is a reading, a trip, a reminder by counter, the next due of a maintenance record or a handover.
  A deleted value counts too.
  The recorded values stay in the unit that you read them in.
  If you change the vehicle type, the counter unit stays.
  To change it later, see [Change the units of a vehicle](#change-the-units-of-a-vehicle).
- **Also counts engine hours**: a vehicle in kilometres or miles can also count engine hours, for example a truck with a crane.
- **Volume unit**: litres, US gallons or UK gallons.
  Select the unit that the pump shows.
  The amount, the price per unit and the tank size use it.
  After the first fill-up of petrol, diesel or LPG, or after you type a tank size, you cannot change it.
- **Gas unit**: kilograms, cubic metres or gasoline gallon equivalents (GGE).
  It shows only when the vehicle takes CNG.
  The amount and the price per unit of a CNG fill-up use it.
  NextFleet cannot estimate the CO₂ of CNG in cubic metres, or convert cubic metres to another unit.
  After the first CNG fill-up, you cannot change it.
- **Consumption unit**: how NextFleet shows the consumption of petrol, diesel and LPG.
  Select litres per 100 km, kilometres per litre, miles per US gallon or miles per UK gallon.
  You can change it at any time, because it changes no recorded value.
  A vehicle in engine hours does not show this field.
- **Currency**: three letters, for example `EUR`.
  After the first cost or budget in a currency, you cannot change it.
  If only a budget holds it, the owner deletes the budget first ([Budgets](partners.md#budgets)).
  Prices take the decimals of the currency ([The fields](entries.md#the-fields)).
- **Default cost centre**: the cost centre that new entries get ([Cost centres](partners.md#set-the-default-cost-centre-of-a-vehicle)).
  It shows only when the owner uses cost centres.
- **Budgets**: the amount for each year ([Budgets](partners.md#budgets)).
  They show only when the owner uses cost centres and budgets, and only to users who see the costs.
  A budget is saved at once, not with **Save**.
- **Country**: **Germany** or **Generic**.
  **Generic** has no national rules.
- **Registration**: the EU codes ([Registration type](#registration-type)).

The overview can show **Some details are still missing** to the owner and the managers.
It names the empty fields: VIN, first registration, tank size, battery capacity or currency.
It asks for the tank size only if the vehicle uses petrol, diesel or LPG.
Click the vehicle name to add them, or click **Dismiss**.

### Registration type

Two optional EU codes from part I of the registration certificate:

- **EU vehicle category** is field J, for example `M1` for a passenger car.
  If field J ends in `G`, also switch on **Off-road vehicle (G)**.
- **EU body type** is two letters, for example `AC` for a station wagon.
  Germany prints it in field 4, France in field J.2.
  Some lorry and trailer bodies take a **Body add-on** of two digits, for example `03` in `BA03`.

Type a part of a name or a code to search the list.
The search ignores spaces, hyphens and dots.
The body type list opens only for a category that has body types.

A category can set the vehicle type, for example `M1` sets **Car**.
You can change the vehicle type after that.
The vehicle type, not the category, decides the mileage rate, the inspection and the counter unit.

#### Vehicle categories

The tractor, trailer and towed-equipment codes end in a speed letter: `a` for a maximum of 40 km/h, `b` for more than 40 km/h.

**Cars and buses**

| Code | Category |
|---|---|
| `M1` | Passenger car, up to 8 seats besides the driver |
| `M2` | Bus, more than 8 seats besides the driver, up to 5 t |
| `M3` | Bus, more than 8 seats besides the driver, over 5 t |

**Goods vehicles**

| Code | Category |
|---|---|
| `N1` | Light goods vehicle, up to 3.5 t |
| `N2` | Goods vehicle, over 3.5 t up to 12 t |
| `N3` | Goods vehicle, over 12 t |

**Trailers**

| Code | Category |
|---|---|
| `O1` | Trailer, up to 0.75 t |
| `O2` | Trailer, over 0.75 t up to 3.5 t |
| `O3` | Trailer, over 3.5 t up to 10 t |
| `O4` | Trailer, over 10 t |

**Two- and three-wheelers and quads**

A vehicle approved under the older EU rules carries only the main code, for example `L3e`.
Choose the code that your certificate shows.

| Code | Category |
|---|---|
| `L1e` | Light two-wheel powered vehicle |
| `L1e-A` | Powered cycle |
| `L1e-B` | Two-wheel moped |
| `L2e` | Three-wheel moped |
| `L2e-P` | Three-wheel moped for passenger transport |
| `L2e-U` | Three-wheel moped for utility purposes |
| `L3e` | Two-wheel motorcycle |
| `L3e-A1` | Low-performance motorcycle |
| `L3e-A1E` | Low-performance enduro motorcycle |
| `L3e-A1T` | Low-performance trial motorcycle |
| `L3e-A2` | Medium-performance motorcycle |
| `L3e-A2E` | Medium-performance enduro motorcycle |
| `L3e-A2T` | Medium-performance trial motorcycle |
| `L3e-A3` | High-performance motorcycle |
| `L3e-A3E` | High-performance enduro motorcycle |
| `L3e-A3T` | High-performance trial motorcycle |
| `L4e` | Two-wheel motorcycle with side-car |
| `L5e` | Powered tricycle |
| `L5e-A` | Tricycle |
| `L5e-B` | Commercial tricycle |
| `L6e` | Light quadricycle |
| `L6e-A` | Light on-road quad |
| `L6e-B` | Light quadri-mobile |
| `L6e-BU` | Light quadri-mobile for utility purposes |
| `L6e-BP` | Light quadri-mobile for passenger transport |
| `L7e` | Heavy quadricycle |
| `L7e-A` | Heavy on-road quad |
| `L7e-A1` | A1 on-road quad |
| `L7e-A2` | A2 on-road quad |
| `L7e-B` | Heavy all-terrain quad |
| `L7e-B1` | All-terrain quad |
| `L7e-B2` | Side-by-side buggy |
| `L7e-C` | Heavy quadri-mobile |
| `L7e-CU` | Heavy quadri-mobile for utility purposes |
| `L7e-CP` | Heavy quadri-mobile for passenger transport |

**Agricultural and forestry**

| Code | Category |
|---|---|
| `T1a`, `T1b` | Wheeled tractor, track width at least 1150 mm |
| `T2a`, `T2b` | Wheeled tractor, track width under 1150 mm |
| `T3a`, `T3b` | Wheeled tractor, up to 600 kg unladen |
| `T4.1a`, `T4.1b` | High-clearance tractor |
| `T4.2a`, `T4.2b` | Extra-wide tractor |
| `T4.3a`, `T4.3b` | Low-clearance tractor |
| `C1a`, `C1b` | Track-laying tractor, track width at least 1150 mm |
| `C2a`, `C2b` | Track-laying tractor, track width under 1150 mm |
| `C3a`, `C3b` | Track-laying tractor, up to 600 kg unladen |
| `C4.1a`, `C4.1b` | High-clearance track-laying tractor |
| `C4.2a`, `C4.2b` | Extra-wide track-laying tractor |
| `C4.3a`, `C4.3b` | Low-clearance track-laying tractor |
| `R1a`, `R1b` | Agricultural trailer, axle masses up to 1500 kg |
| `R2a`, `R2b` | Agricultural trailer, over 1500 kg up to 3500 kg |
| `R3a`, `R3b` | Agricultural trailer, over 3500 kg up to 21000 kg |
| `R4a`, `R4b` | Agricultural trailer, over 21000 kg |
| `S1a`, `S1b` | Interchangeable towed equipment, up to 3500 kg |
| `S2a`, `S2b` | Interchangeable towed equipment, over 3500 kg |

#### Body types

The last column names the categories that a body type fits.
The off-road variant of a category fits too: `AC` fits `M1` and `M1G`.

| Code | Body type | Categories |
|---|---|---|
| `AA` | Saloon | M1 |
| `AB` | Hatchback | M1 |
| `AC` | Station wagon | M1 |
| `AD` | Coupé | M1 |
| `AE` | Convertible | M1 |
| `AF` | Multi-purpose vehicle | M1 |
| `AG` | Truck station wagon | M1 |
| `CA` | Single-deck vehicle | M2, M3 |
| `CB` | Double-deck vehicle | M2, M3 |
| `CC` | Single-deck articulated vehicle | M2, M3 |
| `CD` | Double-deck articulated vehicle | M2, M3 |
| `CE` | Low-floor single-deck vehicle | M2, M3 |
| `CF` | Low-floor double-deck vehicle | M2, M3 |
| `CG` | Articulated low-floor single-deck vehicle | M2, M3 |
| `CH` | Articulated low-floor double-deck vehicle | M2, M3 |
| `CI` | Open-top single-deck vehicle | M2, M3 |
| `CJ` | Open-top double-deck vehicle | M2, M3 |
| `CX` | Bus chassis | M2, M3 |
| `BA` | Lorry | N1, N2, N3 |
| `BB` | Panel van | N1, N2, N3 |
| `BC` | Tractor unit for semi-trailer | N1, N2, N3 |
| `BD` | Road tractor | N1, N2, N3 |
| `BE` | Pick-up truck | N1 |
| `BX` | Chassis-cab or chassis-cowl | N1, N2, N3 |
| `DA` | Semi-trailer | O1, O2, O3, O4 |
| `DB` | Drawbar trailer | O1, O2, O3, O4 |
| `DC` | Centre-axle trailer | O1, O2, O3, O4 |
| `DE` | Rigid drawbar trailer | O1, O2, O3, O4 |
| `DF` | Link semi-trailer | O1, O2, O3, O4 |
| `DG` | Link drawbar trailer | O1, O2, O3, O4 |
| `SA` | Motor caravan | M1, M2, M3 |
| `SB` | Armoured vehicle | M1, M2, M3, N1, N2, N3, O1, O2, O3, O4 |
| `SC` | Ambulance | M1, M2, M3 |
| `SD` | Hearse | M1, M2, M3 |
| `SE` | Trailer caravan | O1, O2, O3, O4 |
| `SF` | Mobile crane | N3 |
| `SG` | Special group | M1, M2, M3, N1, N2, N3, O1, O2, O3, O4 |
| `SH` | Wheelchair-accessible vehicle | M1 |
| `SJ` | Converter dolly | O1, O2, O3, O4 |
| `SK` | Exceptional load transport trailer | O4 |
| `SL` | Exceptional load transport motor vehicle | N3 |
| `SM` | Multi-equipment carrier | N1G, N2G, N3G |

The regulation calls `BB` "Van".
NextFleet says **Panel van**, because **Van** is already a vehicle type.
Use `SG` for a body that no other code names.

#### Body add-ons

Use `99` for a body that no other add-on names.

| Add-on | Body |
|---|---|
| `01` | Flat bed |
| `02` | Drop-side |
| `03` | Box body |
| `04` | Conditioned body with insulated walls and equipment to maintain the interior temperature |
| `05` | Conditioned body with insulated walls but without equipment to maintain the interior temperature |
| `06` | Curtain-sided |
| `07` | Swap body (interchangeable superstructure) |
| `08` | Container carrier |
| `09` | Vehicle fitted with hook lift |
| `10` | Tipper |
| `11` | Tank |
| `12` | Tank intended for transport of dangerous goods |
| `13` | Livestock carrier |
| `14` | Vehicle transporter |
| `15` | Concrete mixer |
| `16` | Concrete pump vehicle |
| `17` | Timber |
| `18` | Refuse collection vehicle |
| `19` | Street sweeper, cleansing and drain clearing |
| `20` | Compressor |
| `21` | Boat carrier |
| `22` | Glider carrier |
| `23` | Vehicle for retail or display purposes |
| `24` | Recovery vehicle |
| `25` | Ladder vehicle |
| `26` | Crane lorry (other than a mobile crane) |
| `27` | Aerial work platform vehicle |
| `28` | Digger derrick vehicle |
| `29` | Low-floor trailer |
| `30` | Glazing transporter |
| `31` | Fire engine |
| `32` | Drop-side tarpaulin |
| `99` | Bodywork not included in this list |

## Change the units of a vehicle

Only the owner can change the units of a vehicle after values are recorded in them.
You can change the counter unit, the volume unit and the gas unit.
A counter in engine hours has no other unit.

A vehicle that you added before NextFleet 1.1.0 uses kilometres and litres.
If your [settings](settings.md) use other units, the vehicle page shows a hint.
Click **Change units** to start, or **Keep** to close the hint for this vehicle.

To change the units at a different time:

1. Click **Edit vehicle**, then **Change units…**.
   Save or cancel your changes first.
2. Select the new unit.
3. Tell NextFleet what the recorded numbers are:
   - **The numbers are already …**: you typed the numbers in the new unit.
     No number changes. Only the name of the unit changes.
   - **The numbers are …: convert them**: you typed the numbers in the old unit.
     NextFleet converts each value one time, for example 100 km to 62 mi.
     It rounds each value to the whole unit or to the decimals that its field keeps.
     Thus a converted reading can move by up to 0.8 km.
     Gas in cubic metres has no fixed mass, so NextFleet cannot convert it, and the sheet says so.
4. Click **Preview**.
   The preview shows the last reading, the last fill-up and the tank size, before and after.
   It shows how many values change.
   It also shows each trip that has a distance but no start and end reading, if its converted distance does not agree with the readings.
   Examine these trips after the change.
5. Click **Change units**.
   If somebody changed the vehicle after you opened the sheet, nothing changes, and the sheet says so.
   Close it and open it again.

A conversion changes each counter value: the readings, the trip distances, the reminder points and intervals, the next dues of maintenance records and the handover counters.
It also changes the fill-up amounts, the prices per unit and the tank size.
Deleted entries change too, so that an undo of the delete brings them back in the new unit.
A total in money does not change.

An entry that another user has open does not save in the new unit by mistake ([Entries](entries.md)).

To cancel, click **Undo** in the message at the bottom of the page.
You cannot undo the change after a value in the new units is written: a new reading, trip or fill-up, a changed counter or amount, a changed unit or tank size, or another unit change.
An expense, a changed trip purpose or a deleted entry does not stop the undo.
If you cannot undo, the message tells you why.
If somebody changed the vehicle at the same moment, click **Undo** again.

After a conversion, a reminder that was due sends its notification again with the new number.
It does not send the mail again.

> [!NOTE]
> A vehicle in [Logbook mode](logbook.md) does not convert, because the numbers of a logbook must stay as they were read.
> A vehicle that was in Logbook mode before does not convert its counter if a trip started while the mode was on.
> You can only change the name of the unit.
> The logbook and its print show a line with the date: "Units changed from km to mi".

## Set the status of a vehicle

The status tells everyone if they can use the vehicle now:

| Status | Use it when |
|---|---|
| **Ready** | The vehicle can be used. A new vehicle is **Ready**. |
| **In the workshop** | The vehicle is at a workshop. It shows in amber. |
| **Defective** | The vehicle is broken, but not at a workshop. It shows in red. |

The owner and the managers set the status.
Everyone who can see the vehicle sees the status, the workshop and the note.

1. On the vehicle page, click **Change status**.
2. Select the status.
3. If the status started earlier, change the time in **Since**.
   NextFleet does not save a time in the future.
   For a visit that you plan, [add a reminder](reminders.md#add-a-reminder).
   If other users also use the vehicle, [book it](access.md#book-a-vehicle) for that time.
4. For **In the workshop**, type the **Workshop** and select the day in **Expected back on**.
   The two fields are optional.
   **Workshop** suggests the workshops and the vendors of maintenance records that this vehicle already has.
5. Type a **Note**, for example what is broken.
   The note is optional.
6. Click **Save**.

![Change status on a truck: In the workshop, with the time, the workshop, the day it is expected back and a note.](../../design/screenshots/vehicle-status.png)

When the vehicle can be used again, click **Change status**, select **Ready**, and click **Save**.
If the vehicle was ready earlier, change the time in **Ready since** before you save.
You can also click **Back to Ready** after you save a maintenance record ([Entries](entries.md#after-a-repair)).

- The status does not change on a date.
  After the day in **Expected back on**, the vehicle shows as overdue, in red.
  To give a later day, click **Change status** and change the day.
- The status does not stop a booking.
  A driver who takes the vehicle, or books it for a time when it may not be back, [gets a warning](access.md#when-the-vehicle-is-out-of-use).
- Reminders continue.

### Correct the status history

**Status history** on the vehicle page lists each time that the vehicle was out of use, the newest first.
If the list is closed, click **Status history** to open it.
The owner and the managers can correct it:

- To change the times, the workshop or the note, click **Change**.
- To delete a line, click **Delete**.
  To cancel, click **Undo** in the message at the bottom of the page.
  If you delete the present status, the vehicle is **Ready**.

A vehicle has one status at a time.
If a new time overlaps another line of the list, NextFleet does not save it and names that line.

## Lay up or dispose of a vehicle

The lifecycle tells if you keep the vehicle in service, for months or for good.
The [status](#set-the-status-of-a-vehicle) tells if somebody can use it today.
A vehicle that is laid up can also be **Defective**.

Set **Lifecycle** in **Edit vehicle**:

| Value | What happens |
|---|---|
| **Active** | The vehicle is in use. |
| **Laid up** | Reminders pause. Nobody can book it. It moves to the end of the overview. Use it for a seasonal vehicle. |
| **Disposed of** | The vehicle is sold or scrapped. Type the date in **Disposed on**. Reminders stop. The vehicle moves to the **Disposed of** list at the bottom of the overview. Its status ends, and you cannot set a new one. Its records and its status history stay, and you can still print its logbook. |

To bring a vehicle back, open it from the **Disposed of** list, click **Edit vehicle**, and set **Lifecycle** to **Active** or **Laid up**.
Only the owner and the managers can do this.
The vehicle is then **Ready**, also when it was **Defective** before you disposed of it.

## Delete a vehicle

Only the owner can delete a vehicle.
Click **Edit vehicle**, then **Delete vehicle**.
To cancel, click **Undo** in the message at the bottom of the page.
After **Undo**, the notifications about bookings that wait for approval are sent again.

> [!WARNING]
> After the message closes, only your administrator can restore the vehicle.

The message closes when you click **Dismiss**, or when you delete, remove, import or change something else.

## Find a vehicle

Use the Nextcloud search.
Type a part of the plate, the display name, the manufacturer or the model.
The search ignores spaces and hyphens in the plate.
It does not find a vehicle that is disposed of.

## Print a QR sticker

A sticker in the glove box opens the entry form for this vehicle on a phone.

1. On the vehicle page, click **QR sticker**.
2. Click **Print**.
   The sticker is about 5 cm (2 inches) wide.

The code holds only the address of the vehicle.
The person who scans it must log in and must have access.

Next: [Entries and the timeline](entries.md)
