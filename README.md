# Enom balance

Admin dashboard card for the Enom registrar already configured in FOSSBilling.

The card is rendered in the `admin.theme.content.before` slot, which is the top of every admin page, including the dashboard shown after login. FOSSBilling 0.8.9 does not have a separate admin-dashboard widget slot.

The module does not ask for an API token. It loads the existing Enom `TldRegistrar` through Servicedomain and calls `testApi()`, which sends `GetBalance` only. The parsed card is cached for 15 minutes. Refresh is limited to one call per staff member per minute. A low-balance threshold sends one email per calendar day to the company address, not the cron account. The admin cron checks that balance at most once an hour through the same cache. Opening the dashboard can send the same daily email. A mail failure does not break the page.

The card, the refresh limit, the hourly cron gate and the daily alert marker are kept in the FOSSBilling cache (`$di['cache']`, a Symfony PSR-6 pool in 0.8.9). The day marker is stored before the email is sent. If the cache cannot store it, no email is sent. Clearing the FOSSBilling cache resets all four, so the next page load or cron run reads Enom again and can send that day's alert once more. 1.0.0 called `get($key)` and `set()`, which the 0.8.9 pool does not have, so nothing was cached; 1.0.1 fixes that.

Showing the card needs the `manage` permission of this module, like refresh and settings. The `card` endpoint checks it, and the service asks the FOSSBilling Staff service with `checkPermissionsAndThrowException('enombalance', 'manage')`. If that check is not available, no card is shown. 1.0.0 called a Staff method that does not exist in 0.8.9, so the card skipped the check; 1.0.1 fixes that.

Copy is English and Arabic. A failure says "Could not read Enom balance" and redacts credential-like text.

This repository stays private until Simon says to publish.

`php bin/package.php` writes `dist/enombalance-<version>.tar` for cPanel. The archive has no wrapping folder. Extract it so `manifest.json` lands at `modules/Enombalance/manifest.json`. It omits `preview/` and `tests/`, and the file contents are LF. Activate it with the admin API `extension/activate` using `type` `mod` and `id` `enombalance`. Building the archive does not install it.
