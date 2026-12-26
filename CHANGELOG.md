# Changelog

## Unreleased

## 1.4.1

### Added
- Update notifications: the administration panel shows "New PWA version … is available" when a newer version is released, as for official extensions. The manifest has `checkVersionUrl`; once a day EspoCRM requests `https://bshumylo.github.io/MC-PWA/release/latest/?name=PWA`. The request sends only the extension name. The EspoCRM setting *Show notification when new versions of extensions are available* (Administration → Notifications) turns the check off. It works after this version is installed; the first notification comes with the next release.

### Development
- `build.js` adds `checkVersionUrl` from `extension.json` to the manifest in the ZIP; the template does not copy this key. CI and the release workflow check that the ZIP manifest has it.
- The release workflow publishes `release/latest/index.html` with the released version to GitHub Pages after each release on `main` and checks it as EspoCRM requests it. Permissions are set per job: the release job can write the repository, the Pages job can only deploy Pages.
- `adm-zip` is a direct build dependency (it was already installed through `espo-extension-tools`).

## 1.4.0

### Changed
- The extension is named **PWA**, not "MC PWA", in Administration → Extensions. The repository name stays MC-PWA.
  - EspoCRM finds the installed version by its name, so it installs 1.4.0 as a new extension. The installer now removes the old record "MC PWA", its stored package and the old files that 1.4.0 does not have. Without this step, uninstalling "MC PWA" later would delete the files and the data of the new version.
  - Install 1.4.0 over the old version. Do not uninstall "MC PWA" first: that deletes the push subscriptions, the settings and the push keys.
- The scheduled jobs are named "PWA: Reminder Push" and "PWA: Cleanup". Jobs with the old default names are renamed on upgrade; a name that an admin changed stays.
- Browser console messages and server log messages start with "PWA:".

### Fixed
- An upgrade no longer deletes the push subscriptions, the installation statistics and the queued push jobs. EspoCRM runs the uninstall script of the installed version on an upgrade; the script now checks that it is an upgrade and keeps the data. Up to 1.3.4 every upgrade deleted them, and users got push messages again only after they opened the app. The fix works from the next upgrade after 1.4.0. The upgrade from "MC PWA" to 1.4.0 does not run the old script, so the data stays there too.

### Development
- Build tools: `espo-extension-tools` 0.5.0 and updated npm build dependencies. The extension package is the same. Building now needs Node.js 22.18 or later.

## 1.3.4

### Changed
- Less work on the server and in the browser; the behavior for users is the same:
  - The subscription is found by its indexed hash, not by the endpoint text. On upgrade, old subscriptions (before 1.1) get the hash; a second row of the same browser is removed.
  - The reminder job reads at most 500 reminders per run and loads each user and time zone once.
  - The login page sends no requests every 15-20 seconds: the subscription and the bottom bar wait for the login.
  - The server writes an unchanged push subscription at most once in 12 hours, not on every page load.
  - The placeholder icon is drawn once and then read from the cache.

### Removed
- Unused code; the behavior for users is the same:
  - `helpers.js`, an unused build helper from the extension template.
  - The second conversion of bottom bar buttons of the v1.0.x format, in the API and in the admin field. The installer converts them on upgrade, as before.
  - Empty placeholder files in the client folders.

### Development
- CI tests against the fixed EspoCRM release 10.1.6, not the moving `stable` branch.
- `actions/setup-node` 7.2.0; in the release workflow the GitHub token is given only to the steps that need it.

### Fixed
- Subscribing again with a browser whose old subscription was removed (logout, a deactivated user, an admin delete) could fail with a server error (500): removed subscriptions are now deleted from the database, and old rows that were only marked as deleted are cleaned up on the next subscribe and by the daily cleanup job.
- *Send test push* in the admin UI now shows the server's error message when the test push fails.
- iPhone Safari outside the installed app: the PWA client no longer stops at start when the browser has no notification support.

### Security
- Administrator checks honour OAuth token scopes (EspoCRM 10.1+): a third-party OAuth client without the admin scope can no longer rotate the VAPID keys, read the push diagnostics or read and delete push subscriptions.
- A scope-restricted OAuth token cannot register a push subscription, so it cannot receive the text of all notifications of the user.
- A scope-restricted OAuth token cannot send a test push or read the device list of the user's push subscriptions.

## 1.3.3

### Changed
- The *PWA Installations* and *Push Subscriptions* pages opened from the admin panel show the *Administration* breadcrumb.

### Development
- The release workflow names the ZIP after the repository; `extension.json` has `packageName`.
- Dependabot uses one shared configuration and skips major updates that are known to break the build.
- Package metadata (`package.json` name, description, author, license) is the same as in the other MC extensions.

## 1.3.2

### Security
- Push endpoint URLs are validated more strictly: only a plain `https://host[:443]/path` form is accepted, and the connection is pinned to the validated address with a second, independent curl option.
- Shared devices: when a browser subscription is still bound to another account, the client replaces it with a new one for the current user.
- The test push limit also applies to a subscription that has just been created.
- Lower cap on stored anonymous installation records (5000).
- The internal settings `pwaPushExtraHosts` and `pwaReminderPushCheckedAt` are declared as administrator-level.

## 1.3.1

### Fixed
- *Rotate VAPID Keys* in the admin UI failed with "Missing required header" (403): the request now sends `X-Requested-With`.

## 1.3.0

### Compatibility
- Verified against EspoCRM 10.0.11 (PHPStan level 8 with no errors); PHP 8.3 – 8.5.
- PHP 8.5: removed `imagedestroy()` and `curl_close()` (deprecated, no-ops since PHP 8.0).
- Hooks implement the typed core interfaces (`AfterSave`, `AfterRemove`).
- The service worker entry point returns 404 instead of failing when the file is missing (`FileManager::getContents()` throws in v10).
- Minimum PHP is now 8.3 (EspoCRM 10 requirement).

### Added
- Diagnostics modal and `GET /McPwa/status` (administrators).
- VAPID key rotation (`POST /McPwa/rotateVapid`); the client replaces subscriptions made with an old key.
- Delivery log on subscriptions: last success, last error, failures in a row.
- Daily cleanup job (`McPwaCleanup`): failing subscriptions and old installation records; settings *Max Delivery Failures* and *Installation Retention*.
- Per-user push notification types and quiet hours (user menu → *Push Notification Settings*).
- CI on PHP 8.3 / 8.4 / 8.5 (lint, PHPStan, unit tests), Dependabot, pinned GitHub Actions, security policy.
- The release workflow also runs for version tags.

### Security
- The curl DNS pin for IPv6 endpoints is written in the bracketed form so the pin cannot be silently dropped.

## 1.2.0 and earlier

See the [GitHub releases](https://github.com/bshumylo/MC-PWA/releases).
