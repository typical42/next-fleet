# A measured value keeps its unit; the locale gives the default

Until 1.1.0, the database held kilometres and millilitres for every vehicle, and a display unit was to come from the country profile.
A country profile ships only with a maintainer, so most of the world would never get its units.
Now units are data on the vehicle, and no country profile states one.

**A measured value is stored in the unit it was measured in.**
The vehicle names the unit, as it names its currency.
A value that is converted on the way in and again on the way out is rounded twice.
A trip of 3 miles became 5 kilometres, and each such trip moved the derived Reading by 0.17 km, which Logbook Mode showed as a gap.
A price of $3.459 per gallon came back as $3.460.
A finer unit, such as metres, makes this error smaller but never zero.
So no stored value is converted, and none is rounded.

**A vehicle has four units.**
The counter counts `km`, `mi` or `h`.
A liquid is filled in `l`, `us_gal` or `uk_gal`, and a gas in `kg`, `m3` or `gge`.
Consumption is shown as `l_100km`, `km_l`, `mpg_us` or `mpg_uk`.
One switch for a whole system is not enough: the United Kingdom buys litres and reads miles per gallon.

**A unit freezes with its first value**, like the currency.
A new unit would relabel every value and convert none.
The consumption unit holds no value, so it changes at any time.

**Only a worked-out figure converts.**
Consumption, cost per distance, CO₂ and a total over several vehicles are worked out and never stored.
One table holds the exact factor of each unit.

**The locale gives the default, and the owner decides.**
The region of the owner's Nextcloud locale selects the units, the currency and the Jurisdiction of a new vehicle.
The unit preferences in CLDR are the source, so a region needs no code of ours.
A locale without a region gives metric units.
The reader's locale never changes a unit: a car's counter and its receipts are in one unit, whoever reads them.

**The Jurisdiction keeps the law only.**
It states rates, logbook rules and the inspection, and each rate names its own unit.
Units and Jurisdiction are independent: a German vehicle can count miles.
A German logbook and mileage claim then keep the miles as read and show rounded kilometres beside them.

**The owner can change a unit once the values exist.**
A relabel changes the unit and no value, for numbers that were typed in that unit from the start.
A conversion changes each value once, and the audit keeps the value before and after.
A vehicle under Logbook Mode takes only the relabel, because a written logbook is not converted.

**API v1 states amounts in the vehicle's units** ([ADR 0009](0009-the-ocs-api-v1-is-the-public-contract.md)).
It said kilometres and millilitres before.
No field changed its type, and no client was released against the old sentence.

This replaces the decision that the UK is a test jurisdiction.
That profile was to break the unit assumptions in the core, and units are no longer a country's.
The country test kit keeps a profile that `lib/` does not ship, under no real country's name ([contributing](../contributing.md#the-second-country-is-a-test)).
