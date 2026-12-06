# Enom Tools

FOSSBilling module for the Enom registrar already configured in FOSSBilling. It has two parts: the admin balance card and a retail price sync. The module id stays `enombalance`.

## Balance card

The card is rendered in the `admin.theme.content.before` slot, which is the top of every admin page, including the dashboard shown after login. FOSSBilling 0.8.9 does not have a separate admin-dashboard widget slot.

The module does not ask for an API token. It loads the existing Enom `TldRegistrar` through Servicedomain and calls `testApi()`, which sends `GetBalance` only. The reading is cached for 15 minutes as numbers, with no language. Each staff member gets the card in their own FOSSBilling language, Arabic right to left. Every card has the same fields, so the widget renders with Twig `strict_variables` on. Refresh is limited to one call per staff member per minute. Enom sends amounts as text, often with thousands separators (`1,500.00`). The amount and the threshold are compared as numbers before anything is formatted. The threshold must be a finite number above zero; empty or `0` means no threshold. A low-balance threshold sends one email per calendar day to the company address, not the cron account. The email is in English and Arabic, whoever triggered the read. The admin cron checks that balance at most once an hour through the same cache. A dashboard load that reads Enom can also send that day's email; there is still one per day. A mail failure does not break the page.

The reading, the per-staff refresh limit and the hourly cron gate are kept in the FOSSBilling cache (`$di['cache']`, a Symfony PSR-6 pool in 0.8.9). These three are rate limits only. The PSR-6 pool has no atomic add, so two PHP workers can both pass a cache check. Exclusion is therefore in the database:

- Only one worker reads Enom at a time, under the MySQL lock `GET_LOCK('enombalance.read', 0)`. The cron, the card and Refresh share it. A worker that finds the lock held does not wait and does not read Enom. It shows the cached card, marked "Refresh in progress". After taking the lock, a worker reads the cache again and uses a reading another worker has just finished. MySQL releases the lock when a worker's connection ends, so a crashed worker does not block the next one. If the lock cannot be taken, Enom is not read.
- The daily alert has one row per day in `mod_enombalance_alert`, keyed on the day. The row is inserted before the email is sent, and only the worker whose insert succeeded sends. The row then records `sent` or `failed`. A failed send is tried again with a later reading, up to 3 attempts that day. A `pending` row, whose send may have gone out, is never retried. If the row cannot be written, no email is sent.

Clearing the FOSSBilling cache makes the next page load or cron run read Enom again. It does not resend that day's alert. The alert table is created on install. FOSSBilling 0.8.9 never runs a module's `update()`, so when the 1.1.1 files replace 1.1.0, the first alert creates the table and then claims the day. If the table cannot be created, no alert is sent and the log says so. Uninstall leaves it in place, like the price tables.

The module declares two permissions for the FOSSBilling staff group editor:

- `manage`, "View Enom balance and prices", covers the card, Refresh, and the price Preview, Apply and audit. The card endpoint and the service both check it. The service asks the Staff service with `checkPermissionsAndThrowException('enombalance', 'manage')`, and shows no card when that check is not available.
- `manage_settings`, whose name and description FOSSBilling fills in, is needed as well as `manage` to save the low-balance threshold or the price sync settings.

Both need module access. Neither is granted by default: a group gets them only when an administrator ticks them. `src/locale/ar_SA.po` has the Arabic names, for the site's `ar_SA` catalogue.

Copy is English and Arabic. A failure says "Could not read Enom balance" and redacts credential-like text.

## Price sync

Enom Tools, Enom price sync (`/admin/enombalance/pricing`) copies the Enom retail prices into the FOSSBilling TLD list. The retail prices are the ones set in the Enom reseller panel under Account Settings, Domain Pricing. It needs the Enom registrar adapter 1.0.5 or later, which adds the read-only `getRetailPricing()` and `getProductCost()` methods. It sends `PE_GetRetailPricing`, and `PE_GetProductPrice` only when a cost is missing. It never sends a write command to Enom.

- **Preview** reads Enom and the TLD table and writes nothing. Every row shows add, update, disable, report or skip, the old and new value for register, renew and transfer, and a reason when the row is blocked. An add also shows its terms: the minimum years and whether transfer is allowed.
- **Apply** needs the `enombalance` `manage` permission and the CSRF token. It reads Enom again and refuses when the result differs from the preview the admin saw. The fingerprint it compares covers the whole write plan: each row's FOSSBilling id, the Enom registrar id, the values the row was built from, the new prices, and the minimum years and transfer setting of an add. Each TLD is then written in its own database transaction. The row is locked with `SELECT ... FOR UPDATE` and compared with the preview values. If another admin changed it meanwhile, or an add's TLD now exists, that row is not written and Apply reports it as changed since the preview, so run Preview again. The price and its audit rows commit together; if one audit row fails, the price change is rolled back. The catalog cache is cleared after every Apply that tried a write. It writes only rows that are not blocked, and rows that need a confirm only when their box is ticked. Each changed price is written to the audit log. The page shows the last 100 entries.
- **Daily cron** runs once a day from the admin cron, with its own lock and separate from the balance check. With `auto_apply` off, the default, it only builds the preview and stores the summary. With `auto_apply` on, it writes ready rows and still holds every row that needs a confirm.

Rules:

- Only TLDs whose FOSSBilling registrar is Enom are changed. The `.ae` family is never changed.
- An empty or zero Enom retail price skips the TLD. The sync never falls back to the cost or to 0.
- A retail price below the Enom cost, or an unknown cost, blocks the row.
- A change of more than 30%, or an old price of 0, needs a confirm. A first-time add is exempt.
- A TLD that Enom no longer offers for registration is proposed for disable, with a confirm.
- A blocklisted TLD is never added. An active TLD that is on the blocklist is reported, not disabled. The hard-coded blocklist covers adult, gambling, regulated, political or religious, residency and verification TLDs, the professional `*.pro` names, IDN (`xn--`) and any TLD with an Enom cost above 200 USD. The settings list can only add TLDs to it.
- Enom prices are USD. When the FOSSBilling default currency is not USD, prices are converted with the FOSSBilling USD rate, and the preview shows that rate. Without a USD rate the sync refuses. The cost check is done in USD before conversion.
- A converted price that rounds to 0.00 or below, or is not a finite number, blocks the row.

The audit and run tables (`mod_enombalance_price_audit`, `mod_enombalance_price_run`) are created on install, and on the first apply or cron run after an upgrade from 1.0.0.

## Free domain TLDs

FOSSBilling is the source of truth for which TLDs are free with hosting. The list is calculated, not ticked by hand. On the price sync page, **Free domain TLDs** is off until an administrator turns it on.

The cap compares Enom's one-year reseller cost in USD (`resellerpricereg`, `resellerpricerenew`, `resellerpricetran` from `PE_GetRetailPricing`, or `PE_GetProductPrice` when a cost is missing). Those are Enom's cost. The prices stored on the FOSSBilling TLD row are the selling prices, and they are not used. Register, renew and transfer must each be present, above zero, and at or under the cap. The default cap is 20.00 USD. A missing or zero cost is not eligible.

Left out automatically, without using the admin box:

- Residency, local presence, nexus or an identity number. The parents are `.us`, `.ca`, `.eu`, `.au`, `.cn`, `.jp`, `.it`, `.fr`, `.sg`, `.nz`, `.be` and `.at`. A second level follows its parent, so `.com.au` follows `.au` and `.co.uk` does not. `.de`, `.nl` and `.es` are not in this list. DENIC does not require German presence. `.nl` and `.es` stay eligible until Enom says the TLD needs extended attributes.
- Reputation, fixed on 6 Dec 2026: `.zip` and `.mov` (Google Registry, 3 May 2023), plus `.top`, `.xyz`, `.click`, `.icu`, `.cfd` and `.sbs` from the Spamhaus Botnet Threat Update most-abused tables for both Jul-Dec 2024 and Jul-Dec 2025. `.com`, `.net` and `.org` are in those tables by volume and are not excluded.
- The sensitive blocklist, IDN (`xn--`), professional `*.pro`, the `.ae` family, a minimum registration above one year, registration that Enom does not offer, a premium price row, and the admin exclusion list.

During a run, if the registrar adapter has `tldRequiresExtraAttributes`, that read-only check stands in for Enom `GetExtAttributes` and is called once per TLD that the lists would still allow. The result is kept on the run summary. The public endpoint does not call Enom. The adapter shipped today has no such method, so this check adds nothing until the adapter grows it. Premium domain names are still refused at checkout.

The result replaces `config.free_tlds` on the selected hosting products. The default ids are 2, 3 and 4, which are Silver, Gold and Platinum only where those products have those ids. Confirm the id and the title before turning this on. `free_domain`, `free_transfer` and `free_domain_periods` are set to `1`, `1` and `["1Y"]`. No other config key is changed. A product that is missing, is not hosting, or whose config is not a JSON object stops the whole run, and nothing is written. The run log records the eligible TLDs, the ones added, the ones removed, and which products were updated. The price sync page shows the last run.

The recalculation runs after a manual Apply and after the daily price cron when the switch is on, and from **Recalculate free TLDs**. It reads Enom again. It does not send a write command to Enom.

### Public endpoint

`GET` or `POST /api/guest/enombalance/free_tlds` needs no login. On this install that is `https://my.tajhost.com/api/guest/enombalance/free_tlds`.

```json
{"result": {
  "updated_at": "2026-12-06T12:00:00Z",
  "tlds": [".com", ".net", ".org"],
  "products": [
    {"id": 2, "title": "Silver", "free_tlds": [".com", ".net"], "free_transfer": true, "period": "1Y"}
  ]
}, "error": null}
```

`tlds` is the union of the selected products' stored `config.free_tlds`, sorted, lowercase, with the leading dot. `updated_at` is the last successful run in UTC, or null. Only enabled, active hosting products from the module's selection are listed. A disabled, hidden, addon, or non-hosting product is left out. The switch off, or no successful run, returns empty `tlds` and `products` and `updated_at` null. That is not an error. The response has no cost, cap, selling price, exclusion list, or Enom data.

The reply is cached for 10 minutes in the FOSSBilling cache and dropped after a recalculation and when these settings are saved. FOSSBilling's guest API uses the `api_guest` rate limit: a token bucket of 100 requests per 60 seconds per IP, unless `rate_limiter.policies.api_guest` overrides it. The guest API sets no `Access-Control-Allow-Origin` header. A page on tajhost.com should request this from its own server.

## Catalog API

`GET /api/guest/enombalance/catalog` returns the active TLDs that can be registered, from every registrar, at the FOSSBilling prices. It leaves out cost, registrar and blocklisted TLDs. The catalog covers every registrar by design: it lists what FOSSBilling sells, not only the Enom TLDs that the price sync manages. The result is cached for 10 minutes and the core `api_guest` rate limit applies.

```json
{
  "result": [
    {
      "tld": ".com",
      "register": "12.00",
      "renew": "18.00",
      "transfer": "22.00",
      "currency": "USD",
      "updated_at": "2026-12-03T10:00:00+00:00"
    }
  ],
  "error": null
}
```

`transfer` is `null` when the TLD does not allow transfers.

## Package

This repository stays private until Simon says to publish.

`php bin/package.php` writes `dist/enombalance-<version>.tar` for cPanel. The archive has no wrapping folder. Extract it so `manifest.json` lands at `modules/Enombalance/manifest.json`. It omits `preview/` and `tests/`, and the file contents are LF. Activate it with the admin API `extension/activate` using `type` `mod` and `id` `enombalance`. Building the archive does not install it.

## Tests

`composer install` installs the test libraries from `composer.lock`, resolved for PHP 8.2 so one lock serves PHP 8.2, 8.3 and 8.4. Twig is pinned to 3.30.0, the version FOSSBilling 0.8.9 ships. CI never runs `composer update`. The manual `dependency-update-preview` job shows what an update would change, and a lockfile change goes in its own pull request.

`tests/mysql-guard.php` runs the read lock, the daily alert record, two processes claiming the same day at once, and the update from 1.1.0 on a real MySQL server. CI runs it on MySQL 8.4. Locally it needs `ENOMBALANCE_TEST_MYSQL_DSN` for an empty test database and `ENOMBALANCE_TEST_MYSQL_USER`; without them it prints `skipped`. The PHPUnit tests use an in-memory stand-in for the same server.

## Limitations

- The price sync page, including free domain TLDs, is English, like the settings page. The balance card is English and Arabic.