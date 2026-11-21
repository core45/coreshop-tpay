# core45/coreshop-tpay

Tpay (tpay.com, Krajowy Integrator Płatności S.A.) for Coreshop: payment method **ID 13**.

The customer is redirected to Tpay's hosted transaction panel and chooses BLIK, card, bank
transfer or Raty Pekao there. The package creates the transaction itself, confirms
payments through a signature-verified notification endpoint, and supports full and
partial refunds from the admin panel.

Built natively against `core45/coreshop-payments-core`, mirroring `core45/coreshop-ingpay`.
It is auto-discovered and off by default (`TPAY_ENABLED=false`). No Tpay SDK is used:
OAuth, three REST calls and RS256 JWS verification with `openssl_*` (`ext-openssl` is
required) cover the whole integration.

## Installation

```bash
composer require core45/coreshop-tpay
php artisan vendor:publish --tag=tpay-config   # only to override defaults
```

```dotenv
TPAY_ENABLED=false
TPAY_SANDBOX=true
TPAY_CLIENT_ID=
TPAY_CLIENT_SECRET=
TPAY_MERCHANT_ID=
TPAY_SECURITY_CODE=
# TPAY_GROUP_ID=
# TPAY_CHANNEL_ID=
# TPAY_NOTIFICATION_URL=
# TPAY_ACCEPT_TEST_NOTIFICATIONS=false
# TPAY_API_URL=
# TPAY_TIMEOUT=10
```

The checkout name and remarks come from the package's `tpay::messages` translations, one file
per active locale under `packages/coreshop-tpay/resources/lang/`. After flipping `TPAY_ENABLED`,
rebuild the config and panel caches.

**Never use `php artisan route:cache` in this application.** It caches successfully and
then 404s every localized URL.

The fuller operator guide (credentials, notification rules, go-live checklist,
troubleshooting) is at `docs/TPAY.md` in the host application.

## Installing in another copy of the shop

The package is a local path package, not on Packagist. In a sibling shop:

1. **Check payment method ID 13.** The package reads `PaymentMethodId::Tpay` from
   `core45/coreshop-payments-core` and does not boot without it:
   ```bash
   grep -n "Tpay = 13" packages/coreshop-payments-core/src/Enums/PaymentMethodId.php
   ```
   If nothing is printed, add `case Tpay = 13;` after `case IngPay = 12;` in that enum,
   and make sure ID 13 is not used by another method in that shop.
2. **Copy the package folder**, including `resources/certs/` (the bundled Tpay CA files):
   ```bash
   cp -R /path/to/source-shop/packages/coreshop-tpay packages/coreshop-tpay
   ```
3. **Require it.** The root `composer.json` needs the path repository
   `{"type": "path", "url": "./packages/*", "options": {"symlink": true}}` (Coreshop shops
   already have it). Then:
   ```bash
   composer require core45/coreshop-tpay:@dev --no-interaction
   ls -la vendor/core45/coreshop-tpay        # must be a symlink to ../../packages/coreshop-tpay/
   ```
4. **Keep the return pages out of crawling via robots.txt.** The app never sends noindex
   (`docs/SEO/decisions/never-noindex.md`). If the Tpay return paths must not be crawled, add
   them to the Disallow list in `App\Services\RobotsTxtService`.
5. **Translations.** The package ships `en` and `pl`. For every other active locale in that
   shop's `config/laravellocalization.php`, copy `resources/lang/en/messages.php` to
   `resources/lang/<locale>/messages.php` and translate the three values.
6. **Add the `.env` block** above to `.env` (and the names to `.env.example`). Get the
   values from the Tpay panel as described under "Merchant panel setup". In the panel, also
   switch on "Zezwól na nadpisanie adresu URL powiadomienia".
7. **Rebuild caches** (never `route:cache`):
   ```bash
   php artisan config:clear && php artisan config:cache
   php artisan filament:optimize-clear && php artisan filament:optimize
   ```
8. **Verify:**
   ```bash
   php artisan route:list --path=payment/tpay      # 3 routes: tpay.webhook, tpay.return.success, tpay.return.error
   php artisan tpay:reconcile --help               # command registered
   ```
   With `TPAY_ENABLED=true`, "Tpay" appears as a payment method at checkout. Place one
   sandbox order and pay with a BLIK code starting with `777`.
9. **Optional:**
   - copy `docs/TPAY.md` (the operator guide) into the shop's `docs/`;
   - add the row `13  Tpay  core45/coreshop-tpay` to the comment table in
     `config/payment-methods.php`;
   - copy `tests/Feature/Payments/Tpay*.php`. They extend the shop's own
     `tests/Feature/Payments/PaymentCallbackTestCase.php`, and `tests/Feature/PaymentMethodRegistryTest.php`
     counts registered methods, so raise its expected count by one.

The return URLs are built from `APP_URL`. Tpay ignores a return URL whose host name is not
valid (for example a local `*.test` host with an underscore) and sends the payer to
`tpay.com` instead; payment confirmation is not affected, because it comes from the
notification.

## Routes

Registered unconditionally in `routes/web.php`, regardless of `tpay.active`.

| Method and path | Name | Notes |
|---|---|---|
| `POST payment/tpay/webhook` | `tpay.webhook` | Notification endpoint. Loaded bare, no `web` middleware group, so no CSRF or session. |
| `GET payment/tpay/success` | `tpay.return.success` | Browser return. Decides nothing. |
| `GET payment/tpay/error` | `tpay.return.error` | Browser return. Decides nothing. |

```bash
php artisan route:list --path=payment/tpay
```

Configure `https://<your-domain>/payment/tpay/webhook` as the notification URL, or turn on
the panel switch "Zezwól na nadpisanie adresu URL powiadomienia" so the URL sent with each
transaction is used.

## Order data layout

Everything is stored in the existing `orders.data` array column. No migration is needed.

| Key | Written when | Content |
|---|---|---|
| `data['tpay']['transactions']` | A transaction is created | Map of Tpay transaction title to transaction id, for example `['TR-AAA-1' => '01K5...']`. One entry per payment attempt. |
| `data['tpay_payment']` | A payment is confirmed | `title`, `transaction_id`, `paid_amount` (minor units), `test_mode` (bool). |

- A paid notification is accepted only for a title that is a key of
  `data['tpay']['transactions']`.
- Refunds and `tpay:reconcile` read `data['tpay_payment']['transaction_id']` and the
  attempts map. `orders.payment_gateway_order_id` is never trusted as a Tpay id: checkout
  fills it with a placeholder before any gateway is called.
- `data['tpay_payment']` is a top-level key on purpose. The shared `MarkOrderAsPaid`
  action merges `data` one level deep, so writing under `data['tpay']` could replace the
  attempts map.

## Stricter than the official SDK

The official SDK (`tpay-com/tpay-openapi-php`) is not used. Where this implementation
differs, it is stricter:

- The certificate URL (`x5u`) must equal exactly
  `https://secure.tpay.com/x509/notifications-jws.pem` (production) or
  `https://secure.sandbox.tpay.com/x509/notifications-jws.pem` (sandbox). Any other URL
  is refused without a download. The SDK checks a string prefix, so
  `https://secure.tpay.com.evil.example` passes there.
- The JWS header must be `alg: RS256`, a detached payload, with no `crit` or `b64`
  parameters. The SDK never checks `alg`. RS256 is the only algorithm accepted.
- The signing certificate must be issued by the first certificate in the bundled CA file,
  be inside its validity dates, have `basicConstraints` without `CA:TRUE` and the key
  usage `Digital Signature`, and carry an RSA key. The SDK checks no validity dates.
- The certificate download never follows redirects. The SDK follows them.
- A bad signature never evicts the cached certificate, so junk requests cannot force a
  download per request. A failed certificate download is remembered for 60 seconds, so
  no new download happens in that window. The SDK drops its cache on any bad signature.
- Notification fields are parsed from the same raw bytes that were signed. Amounts are
  parsed with a strict decimal parser (digits, optional dot, one or two decimals), with no
  float arithmetic. The `md5sum` check retries the amount with two decimals only for a
  plain decimal `tr_amount`.
- A paid notification must match a recorded attempt, the order total, the paid amount
  (not lower than the total) and the currency, or the order stays unpaid.
- Test transactions are recognised by `test_mode` and by title, and are ignored in
  production.
- A second payment for an already paid order raises a critical log.
- A late payment (`order_cancelled`, `order_refunded`, or `stock_reservation_released`
  when stock reservations are enabled) is recorded as paid and logged at error level, only
  when the order was actually confirmed now. A `CHARGEBACK` on a paid order logs a
  warning and changes nothing.
- `tpay:reconcile` confirms only a transaction with status `correct` that matches the
  recorded attempt (title and id), the order amount, the order reference and the currency.
  A failure for one order does not stop the run. The summary line is
  `Checked X, confirmed Y, failed Z.`
- Refunds go to `data['tpay_payment']['transaction_id']`. A partial refund needs the order
  currency to equal the shop base currency and the charged amount to equal `orders.total`.
  A full refund sends `{}`.
- Initiation refuses a foreign-currency order without `total_in_currency` before Tpay is
  contacted. The API client turns connection failures into a non-retryable
  `TpayApiException`, retries only a 401 once, and fails fast on empty credentials.

## CA fingerprints

Notification signatures are verified against the Tpay CA certificates bundled in
`resources/certs/`, not downloaded at runtime, so the trust anchor does not come from the
network path it authenticates. Each file holds two certificates: the issuing CA first,
then `KIP SA Root CA`. The signing certificate is issued directly by the first one.

Values checked on 2026-11-19. The fingerprints below are SHA-256.

`resources/certs/tpay-jws-ca-production.pem`

| Certificate | Valid to | SHA-256 |
|---|---|---|
| First (issuing CA): CN=KIP SA HA CA | 2053-06-27 | `7F:EE:4B:85:62:5F:AF:16:D7:E1:A0:0A:35:6B:0F:FB:8F:2E:56:49:36:6F:EE:BA:DC:78:F0:4E:DB:1B:BA:E8` |
| Second: CN=KIP SA Root CA | | `E5:12:85:0C:FF:80:F7:BE:D1:1F:38:90:0D:D5:B7:AD:E0:00:37:A5:30:09:FC:B9:4E:8F:65:F1:13:E9:68:84` |

`resources/certs/tpay-jws-ca-sandbox.pem`

| Certificate | Valid to | SHA-256 |
|---|---|---|
| First (issuing CA): CN=KIP SA Sandbox CA | 2053-06-27 | `71:9D:25:CE:72:72:67:6E:F3:42:B2:CF:18:5C:63:1E:A0:09:7B:77:14:F3:A3:4A:25:9D:EF:C8:70:1C:6E:62` |
| Second: CN=KIP SA Root CA (same as production) | | `E5:12:85:0C:FF:80:F7:BE:D1:1F:38:90:0D:D5:B7:AD:E0:00:37:A5:30:09:FC:B9:4E:8F:65:F1:13:E9:68:84` |

Both live signing certificates verified `OK` with `openssl verify -partial_chain` against
these bundles.

**These fingerprints have not yet been confirmed out of band with Tpay** (check S11 in
`docs/TPAY.md`). Until then the bundled certificates are trusted on first download over
TLS.

### Recheck the bundles

`openssl x509` prints only the first certificate of a bundle, so the output is the
issuing CA.

```bash
cd packages/coreshop-tpay/resources/certs
for f in *.pem; do openssl x509 -in "$f" -noout -subject -enddate -fingerprint -sha256; done
curl -fsS https://secure.tpay.com/x509/notifications-jws.pem | openssl verify -partial_chain -CAfile tpay-jws-ca-production.pem
curl -fsS https://secure.sandbox.tpay.com/x509/notifications-jws.pem | openssl verify -partial_chain -CAfile tpay-jws-ca-sandbox.pem
```

Expected: subject CN `KIP SA HA CA` (production) and `KIP SA Sandbox CA` (sandbox), both
unexpired, the fingerprints above, and both `openssl verify` lines ending in `OK`. If a
subject or fingerprint differs or a verify fails, stop: the trust anchor is not what the
documentation describes.

### Replace a bundle

1. Download the new bundle from the environment's certificate host, to a scratch file
   first:

   ```bash
   curl -fsS https://secure.tpay.com/x509/tpay-jws-root.pem -o /tmp/tpay-jws-ca-production.pem
   curl -fsS https://secure.sandbox.tpay.com/x509/tpay-jws-root.pem -o /tmp/tpay-jws-ca-sandbox.pem
   ```

2. Run the recheck commands against the new file and confirm the new fingerprints with
   Tpay out of band.
3. Copy it over the file in `resources/certs/`, update the fingerprints and dates in this
   README, and run `php artisan test --compact tests/Feature/Payments`.

To point at a different bundle without editing the package, set `tpay.jws.ca_path`
(`TPAY_JWS_CA_PATH`).

## Merchant panel setup

Production API keys: Integracja → API → "Open API Keys". Security code: Ustawienia →
Powiadomienia → Zabezpieczenia (not the panel password). See `docs/TPAY.md`.

## Still unverified

These need a live sandbox (checks S1 to S12 in `docs/TPAY.md`) and are **not** covered by
the test suite, which uses synthetic fixtures. None has been run yet, including the OAuth
content type, the behaviour of a transaction without a `pay` object, the exact format of
live notifications (including whether Tpay ever sends an empty `tr_crc`, which is
refused with 400), refunds and the CA fingerprints.

Known limitation: a payment confirmed after its stock reservation was released still
decrements `reserved_stock` in the shared payments core. See "Follow-ups" in
`docs/plans/payment-packages/tpay-gateway-package.md`.

## License

BSD-2-Clause. See `LICENSE`.
