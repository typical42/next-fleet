# Administration

For the administrator of a Nextcloud server that runs NextFleet.
This page installs, configures, upgrades and removes the app.
Users have their own [manual](../user/README.md).

## Requirements

- Nextcloud 31 to 35, on the PHP version it needs.
- A database that Nextcloud supports: MariaDB, MySQL, PostgreSQL, SQLite or Oracle.
- Background jobs in **Cron** mode.
  Reminders and the completion of interrupted work need them.
- An email server in the Nextcloud settings, for reminder mails.

## Install the app

On the **Apps** page, search for **NextFleet** and click **Download and enable**.

From a release archive, extract it into `apps` or `custom_apps` and enable it:

```bash
sudo -E -u www-data php occ app:enable nextfleet
```

The examples use `www-data` as the HTTP user.
Yours can be `apache`, `http` or `wwwrun`.

## Configure the server

NextFleet has no admin settings page.
It uses these Nextcloud settings:

- **Activity app**: optional.
  With it, users see what others do with the vehicles they can see in the Activity stream, and can get it by mail ([Activity](../user/activity.md)).
  Without it, NextFleet works the same and stores nothing for it.
  The Activity app keeps its rows for 365 days; `activity_expire_days` in `config.php` changes that.
  Each logged event writes one row for each user who can see the vehicle, except the one who did it.
  So a vehicle shared with a large group gives a row for each member, and each write looks up the group's members once.
  From Nextcloud 32, the Activity app ignores the mail defaults an administrator sets for NextFleet: a user gets mail only after ticking it in their own settings.
  On Nextcloud 31, an administrator's default applies.
- **Background jobs** (**Basic settings**): select **Cron**.
  Hourly jobs send the reminders and complete account and group deletions that an error stopped.
  A queued job publishes the Activity rows that the system writes, such as a booking it cancels.
  The rows of one change share a job, about 20 rows each.
  With **AJAX** or **Webcron**, each page load or call runs one job, after the jobs that waited longer.
  So a change that cancels many bookings holds back the reminders and the Activity mails for some loads; Cron runs all of them at once.
- **Email server** (**Basic settings**): the reminder mails use it.
  Test it with [`nextfleet:mail-test`](occ.md#nextfleetmail-test).
- **Sharing**: an owner can give access only to whom these settings let them share with.
  With the sharing API off, nobody gets access.
  With group sharing off, no group gets access.
  "Share only with group members" limits vehicles the same way.
- **`default_locale` and `force_locale`** (`config.php`): a user who did not select units and a country gets them from the region of the locale.
  For example, `en_US` gives miles, US gallons and US dollars.
  Without a locale, NextFleet takes the language: `de` counts as Germany, and every other language gives kilometres, litres and no country.
  Existing vehicles keep their units.

## Upgrade the app

Back up the database first ([Data and backups](data.md#make-a-backup)).

1. Upgrade on the **Apps** page, or run `occ app:update nextfleet`.
2. If Nextcloud asks for it, run `occ upgrade`.
3. After an upgrade with `occ`, reload the web server or PHP-FPM.
   Until then, opcache can serve the old code, and the app can show errors.
   The **Apps** page resets opcache itself.

The upgrade changes the database by itself ([How an upgrade changes the data](data.md#how-an-upgrade-changes-the-data)).

### Before a Nextcloud upgrade

Update NextFleet first, to a version that allows the new Nextcloud.
NextFleet 0.4.0 and older stop at Nextcloud 34, so update to 0.4.1 or newer before Nextcloud 35.
If you upgrade Nextcloud first while the app store is off or unreachable, the upgrade disables the app.
It logs an error that the app needs an older Nextcloud, and a warning that it could not replay the app's migrations.
The data stays: install and enable the new version afterwards, and it picks up where the old one stopped.
With the app store reachable, Nextcloud may fetch the new version itself during the upgrade.

## Disable or remove the app

```bash
sudo -E -u www-data php occ app:disable nextfleet
```

The data stays in the database.

> [!IMPORTANT]
> While the app is disabled, it does not see deleted accounts and groups.
> Their names and access stay.
> After you enable it again, run `nextfleet:check`.
> An `owner` or `grantee` finding shows what to clean up ([Troubleshooting](troubleshooting.md#a-vehicle-has-an-owner-that-does-not-exist)).

To remove the app and keep the data, back up first and use `--keep-data`:

```bash
sudo -E -u www-data php occ app:remove nextfleet --keep-data
```

Next: [Data and backups](data.md)
