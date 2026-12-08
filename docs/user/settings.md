# Settings

Your NextFleet settings are in **Personal settings** > **Additional settings**, section **NextFleet**.
**Settings** in the NextFleet navigation opens them.
Each setting saves at once; the grid factor when you leave the field.

The country, the units and the currency start from the region of your Nextcloud language settings (**Personal settings** > **Personal info** > **Locale**).
For example, the locale **English (United States)** gives miles, US gallons, miles per US gallon and US dollars.
A locale without a region gives kilometres and litres, and no country.
Only **Deutsch** without a region counts as Germany.
When you select a country or a unit here, NextFleet uses your selection.

![The section NextFleet in Personal settings: Country, Counter unit, Volume unit, Gas unit and Consumption unit.](../../design/screenshots/settings-units.png)

| Setting | What it does |
|---|---|
| **Country** | The country of the vehicles you add from now on. It sets their rules, and the currency if the country has one. Your vehicles keep theirs. |
| **Counter unit**, **Volume unit**, **Gas unit**, **Consumption unit** | The units of the vehicles you add from now on. You can change them for each new vehicle. Your vehicles keep theirs. **Statistics** and **Partners** show their figures in these units when you select **My units**. |
| **I reclaim VAT** | Shows the costs net of VAT, for example for a business. |
| **Grid factor for charging, g CO₂/kWh** | The CO₂ of your electricity. Keep it empty for the average of the country. |
| **Inbox folder** | The folder of the [receipt inbox](documents.md#use-the-receipt-inbox). |
| **Bookings need approval** (under **Bookings**) | A driver's booking waits until you or a manager approve it. It applies to each of your vehicles that is set to **As for all my vehicles**. You see it only after you gave access to another user or a group. See [Approve bookings](access.md#approve-bookings). |
| **Use cost centres and budgets** (under **Cost centres and budgets**) | Shows the cost centres and the budgets on your vehicles, also when only you use them. When you gave access to another user or a group, they are on and the switch does not show. |
| The cost-centre list (under **Cost centres and budgets**) | Add, rename, archive and delete your cost centres. It shows when cost centres are on. See [Cost centres](partners.md#cost-centres). |

## Connect a phone app or a script

Other apps use the NextFleet API.
They sign in with a Nextcloud app password, never with your password, and they see what you see.

- The app opens the Nextcloud login in your browser.
  You log in and grant access.
- Or you make an app password: in **Personal settings** > **Security** > **Devices & sessions**, type a name and click **Create new app password**.
  Type the login and password into the app.

To stop an app, delete its app password in **Devices & sessions**.
Developers find the API in [api.md](../api.md).

This is the end of the user manual.
Back to the [start](README.md).
