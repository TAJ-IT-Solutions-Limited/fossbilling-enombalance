# Changelog

## 1.2.0

- Free TLDs no longer assume any hosting product IDs. Enter at least one before enabling the feature. Existing installs keep their saved `free_tlds_products` value. Without valid saved IDs, free TLDs stay off until configured.
- The directory package and Composer now require PHP 8.3 or newer, matching FOSSBilling 0.8.9.
- Domain price sync: a register, renew or transfer price below card-fee break-even, `(cost + fixed fee) / (1 − percent / 100)` rounded up to the cent, blocks the row. Before, only a price below the Enom cost blocked it.
- New settings for the card fee: fixed amount (default 0.36 USD, 0–5) and percent (default 3.95, 0–15).
- Margin check: compares every active Enom TLD's selling price with its cost and break-even. It is on the price sync page, with a CSV download, and is available as the admin API `pricing_margin_check`. It runs from the same Enom read as the preview.
- Daily cron: records the number of active TLDs below break-even and sends one staff email when there is at least one.
- `author_url` points to the TAJHOST FOSSBilling extensions page.

## 1.1.2

- Free domain TLDs with hosting: a cost-capped, calculated list, written to the selected hosting products, with a public endpoint.
- Public TLD catalog endpoint.

## 1.1.0 – 1.1.1

- Enom price sync with preview, Apply, safety rules, audit log and an optional daily cron.
- Database locks for the balance read and the daily low-balance alert.

## 1.0.0

- Enom balance card on the admin pages, with a daily low-balance email.
