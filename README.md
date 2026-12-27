# Enom Tools for FOSSBilling

FOSSBilling module for resellers who already use the Enom registrar in FOSSBilling. It adds:

- an **Enom balance card** at the top of the admin area, with a daily low-balance email;
- an **Enom price sync** that copies your Enom retail prices into the FOSSBilling TLD list, with a preview, safety checks and an audit log;
- an optional **free domain TLDs** calculation for hosting products, and two read-only public endpoints for your website.

The module never sends a write command to Enom. It uses the Enom registrar already configured in FOSSBilling and does not ask for its own API credentials. The module id is `enombalance`.

Built and maintained by [TAJHOST](https://tajhost.com).

## Requirements

- FOSSBilling 0.8.9 or newer (tested on 0.8.9).
- PHP 8.3 or newer, which FOSSBilling 0.8.9 itself requires.
- The Enom registrar adapter configured in FOSSBilling. The price sync and the free TLD calculation need adapter [1.0.5 or later](https://github.com/TAJ-IT-Solutions-Limited/fossbilling-enom), which adds the read-only `getRetailPricing()` and `getProductCost()` methods.

## Installation

1. Copy the module so that `manifest.json` lands at `modules/Enombalance/manifest.json` in your FOSSBilling installation.
2. In the admin panel, go to **Extensions**, find **Enom Tools** and click **Activate**.
3. Give staff groups the permissions they need (see below). An administrator always has access.

## Permissions

The module adds two permissions to the FOSSBilling staff group editor. Neither is granted by default.

- `manage` ("View Enom balance and prices"): the balance card, Refresh, and the price sync Preview, Apply and audit log.
- `manage_settings`: needed together with `manage` to save the low-balance threshold or the price sync settings.

## Balance card

The card appears at the top of every admin page, including the dashboard after login. It reads the balance with Enom's `GetBalance` through the configured registrar and caches it for 15 minutes. Each staff member sees it in their own FOSSBilling language; English and Arabic are included.

- **Refresh** is limited to one call per staff member per minute.
- **Low-balance alert:** set a threshold in the settings. When the balance falls below it, one email (English and Arabic) is sent per calendar day to the company email address. The admin cron checks at most once an hour. Empty or `0` turns the alert off.
- Only one process reads Enom at a time, and the daily alert is recorded in the database, so two workers never send the same day's email twice. A mail failure does not break the page.
- Errors show "Could not read Enom balance" and credential-like text is masked.

## Price sync

Open **Enom Tools → Enom price sync** (`/admin/enombalance/pricing`). It copies the retail prices you set in the Enom reseller panel (Account Settings → Domain Pricing) into the FOSSBilling TLD list. It reads `PE_GetRetailPricing`, and `PE_GetProductPrice` only when a cost is missing.

- **Preview** writes nothing. Each TLD shows add, update, disable, report or skip, the old and new register, renew and transfer prices, and the reason when a row is blocked.
- **Apply** reads Enom again and refuses if anything changed since the preview you saw. Each TLD is written in its own transaction; if another admin changed the row meanwhile, it is skipped and reported. Every changed price goes to the audit log, and the page shows the last 100 entries.
- **Daily cron:** with `auto_apply` off (the default) it only builds the preview. With `auto_apply` on it writes ready rows and still holds every row that needs a confirm.

Safety rules:

- Only TLDs whose FOSSBilling registrar is Enom are changed. The `.ae` family is never changed.
- An empty or zero Enom retail price skips the TLD. The sync never falls back to the cost or to 0.
- A retail price below card-fee break-even, or an unknown cost, blocks the row (see **Break-even**).
- A change of more than 30%, or an old price of 0, needs a confirm. A first-time add is exempt.
- A TLD that Enom no longer offers is proposed for disable, with a confirm.
- A built-in blocklist (adult, gambling, regulated, political or religious, residency and verification TLDs, `*.pro`, IDN `xn--`, and any TLD costing more than 200 USD at Enom) is never added. You can add more TLDs to it in the settings.
- Enom prices are USD. If your default currency is not USD, prices are converted with the FOSSBilling USD rate shown in the preview. Without a USD rate the sync refuses.

## Break-even

Card payments cost a fixed fee plus a percentage, so a price just above the Enom cost can still lose money. The price sync and the margin check use:

`break_even_usd = (cost + fixed fee) / (1 − percent / 100)`, rounded up to the next cent.

The defaults are a **0.36 USD** fixed fee and **3.95%**. Change both on the price sync settings page (fixed fee 0–5 USD, percent 0–15) to match your payment provider.

- **Preview and Apply** check register, renew and transfer separately. A field below break-even, or with an unknown cost, blocks the row.
- **Margin check** (on the price sync page, or together with the preview) compares the selling price of every **active** Enom TLD in FOSSBilling with its Enom cost and break-even, including TLDs whose price would not change. Each TLD is `below`, `no_cost` or `ok`. A TLD with any field below break-even is `below`, even if another field has no cost. Rows below break-even are listed first, and the table can be downloaded as CSV. The `.ae` family is excluded. The check only reads; it never changes a price.
- **Daily cron** records how many active TLDs are below break-even. When there is at least one, it sends one staff email for that run.
- **Free domain TLDs** still compare the cap with the Enom **cost**, not with break-even.

## Free domain TLDs (optional)

Off by default. On the price sync page, enter 1 to 20 hosting product IDs separated by commas or spaces before enabling free TLDs. No products are preselected. Upgrades keep the IDs you already saved.

- A TLD is eligible when Enom's one-year cost for register, renew and transfer are all present and at or under a cap you set in USD.
- Left out automatically: TLDs that need residency, local presence or an ID number; TLDs with a poor abuse reputation; the blocklist above; the `.ae` family; TLDs with a minimum term above one year; premium price rows; and anything on your own exclusion list.
- The result replaces `config.free_tlds` on the hosting products you select (one free year, transfer included). Check the product ids before turning it on: the run stops and writes nothing if a selected product is missing or is not hosting.
- It runs after a manual Apply, after the daily cron when the switch is on, and from **Recalculate free TLDs**. Every run is logged.

## Public endpoints

Both are read-only guest API calls with no login, cached for 10 minutes and covered by FOSSBilling's `api_guest` rate limit. They never return costs, caps or Enom data. The guest API sends no CORS header, so call them from your own website's server.

`GET /api/guest/enombalance/free_tlds` returns the free TLDs per selected hosting product:

```json
{"result": {
  "updated_at": "2026-12-06T12:00:00Z",
  "tlds": [".com", ".net"],
  "products": [
    {"id": 1, "title": "Example hosting plan", "free_tlds": [".com", ".net"], "free_transfer": true, "period": "1Y"}
  ]
}, "error": null}
```

With the switch off, or before the first successful run, `tlds` and `products` are empty and `updated_at` is null.

`GET /api/guest/enombalance/catalog` returns the active TLDs you sell, from every registrar, at your FOSSBilling prices:

```json
{"result": [
  {"tld": ".example", "register": "10.00", "renew": "10.00", "transfer": "10.00", "currency": "USD", "updated_at": "2026-12-03T10:00:00+00:00"}
], "error": null}
```

`transfer` is `null` when the TLD does not allow transfers.

## Limitations

- The price sync and settings pages are in English. The balance card is in English and Arabic.
- FOSSBilling 0.8.9 does not run a module's `update()`. Tables added in later versions are created the first time they are needed.

## For developers

- `php bin/package.php` builds the release archive from `src/`, without `preview/` and `tests/`.
- `composer install` installs the test libraries from `composer.lock`. CI runs the PHPUnit tests and `tests/mysql-guard.php` against MySQL 8.4. Locally, the MySQL test needs `ENOMBALANCE_TEST_MYSQL_DSN` and `ENOMBALANCE_TEST_MYSQL_USER`; without them it prints `skipped`.

## License

Apache License 2.0.
