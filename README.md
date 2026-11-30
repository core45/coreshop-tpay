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

The package's routes are registered unconditionally, so they survive `route:cache`; whether
`route:cache` is safe is a host matter. Host duty: the host application must provide
`core45/coreshop-payments-core` (`MarkOrderAsPaid`, `PaymentMethodId::Tpay`) and its `Order` model.

## Merchant panel setup

**Getting credentials.**

Create the credentials in the merchant panel (production: <https://panel.tpay.com>,
sandbox: <https://panel.sandbox.tpay.com>). Sandbox accounts are registered at
<https://register.sandbox.tpay.com/>. Sandbox and production credentials are separate.

| Where in the panel | `.env` variable |
|---|---|
| Integracja → API → "Open API Keys" → "Dodaj nowy klucz": client id | `TPAY_CLIENT_ID` |
| Same dialog: client secret (**shown once**, copy it immediately) | `TPAY_CLIENT_SECRET` |
| Ustawienia → Powiadomienia → Zabezpieczenia: security code (up to 32 characters) | `TPAY_SECURITY_CODE` |
| Merchant id (the `id` field Tpay sends in every notification) | `TPAY_MERCHANT_ID` (optional) |

The security code is **not** the panel password. It is a separate value that you set in
the panel and then copy into `.env`. When `TPAY_MERCHANT_ID` is set, a notification whose
`id` differs from it is refused.

## Optional variables

- `TPAY_GROUP_ID` / `TPAY_CHANNEL_ID` pin one payment group or channel instead of letting
  the customer choose on the Tpay panel. A channel wins over a group. For example,
  `TPAY_GROUP_ID=150` pins BLIK.
- `TPAY_NOTIFICATION_URL` overrides the notification URL sent with each transaction. Use
  it for a public tunnel URL during local development.
- `TPAY_ACCEPT_TEST_NOTIFICATIONS` lets a production-mode shop accept notifications for
  Tpay test transactions. Leave it `false` on a live shop.
- `TPAY_API_URL` replaces the REST base URL that `TPAY_SANDBOX` would select. It must not name
  the other environment: the production URL with `TPAY_SANDBOX=true`, or the sandbox URL with
  `TPAY_SANDBOX=false`, is refused before any request, because the sandbox flag also decides the
  trusted certificate host and whether test payments are accepted.
- `TPAY_TIMEOUT` is the HTTP timeout in seconds (default 10).
- `TPAY_JWS_CA_PATH` points at a different CA bundle than the one shipped in `resources/certs/`.
- Config-only keys in `config/tpay.php`: `jws.certificate_cache_ttl` (7200 seconds) and
  `reconcile_hours` (72).

## Notification endpoint

Tpay confirms payments by calling the shop. Configure this URL:

```
https://<APP_URL host>/payment/tpay/webhook
```

That is `POST payment/tpay/webhook` (route name `tpay.webhook`). It is registered
unconditionally and without the `web` middleware group, so it has no CSRF or session
handling. Requirements:

- `APP_URL` must be the canonical https host. **Tpay does not follow redirects** on the
  notification URL, so an http-to-https or www redirect silently breaks confirmation.
  Allowed ports are 80, 8080 and 443, with TLS 1.2. Tpay publishes no list of source IPs.
- The panel switch **"Zezwól na nadpisanie adresu URL powiadomienia"** must be on, so the
  URL sent with each transaction is honoured. If it is off, enter the same URL in the
  panel instead. Otherwise notifications go to whatever the panel has stored.
- The security code must be set in the panel and copied to `TPAY_SECURITY_CODE`.

The endpoint is authenticated twice: an RS256 JWS signature in the `X-JWS-Signature`
header (verified against the Tpay CA bundled in the package), and the `md5sum` field
computed with the security code.

How the signature is checked:

- The header must be `alg: RS256` with a detached payload and an `x5u` certificate URL,
  and must not carry `crit` or `b64`.
- The `x5u` URL must be exactly `https://secure.tpay.com/x509/notifications-jws.pem`
  (production) or `https://secure.sandbox.tpay.com/x509/notifications-jws.pem` (sandbox).
  Any other URL is refused without a download. Redirects are never followed.
- The signing certificate must be issued by the first certificate in the bundled CA
  file, be inside its validity dates, have `basicConstraints` without `CA:TRUE` and the
  key usage `Digital Signature`, and carry an RSA key.
- A downloaded certificate is cached for `tpay.jws.certificate_cache_ttl` seconds (7200).
  A failed download, or a download that does not validate, is remembered for 60
  seconds: no new download is attempted in that window.
- The `md5sum` is computed over `id`, `tr_id`, `tr_amount`, `tr_crc` and the security
  code. A `tr_amount` that is a plain decimal is also tried with two decimals
  (`250.5` as `250.50`). Any other form, such as `2.5e2`, is hashed as posted only.
  An empty `id`, `tr_id`, `tr_amount`, `tr_crc` or `md5sum` is refused.

The browser return URL never marks an order paid; only this endpoint does (or `tpay:reconcile`, run by a person).

The expected reply to Tpay is HTTP 200 with the body `TRUE`. Anything else is retried 37
times over about two days (10 x 1 min, 10 x 3 min, 10 x 10 min, 5 x 1 h, then 12 h, then
24 h), and Tpay e-mails the merchant after the third failure. A 404 stops the retries.
The same notification can arrive more than once.

The endpoint evaluates these rules top to bottom. The first matching row ends the request.

| # | Condition | Response | Order | Log |
|---|-----------|----------|-------|-----|
| 1 | JWS invalid or header missing | 400, body `FALSE` | untouched | warning, with IP only |
| 2 | Body is not a payment notification (no `tr_id`) | 200, JSON `{"result":true}` | untouched | info, with content type and body length only |
| 3 | md5sum or merchant id invalid | 400, body `FALSE` | untouched | warning |
| 4 | No order with `uuid = tr_crc` (lookup includes soft-deleted orders) | 200, body `TRUE` | n/a | warning |
| 5 | The order is soft-deleted | 200, `TRUE` | untouched | error |
| 6 | `isTest()` and `tpay.sandbox` false and `tpay.accept_test_notifications` false | 200, `TRUE` | untouched | warning |
| 7 | Status is not `TRUE`/`PAID` (covers `CHARGEBACK` and anything unknown) | 200, `TRUE` | untouched | info with the status; warning for `CHARGEBACK` on an order that is already paid |
| 8 | The title is not a key of `attemptsFor($order)` | 400, body `FALSE` | untouched | error with the title |
| 9 | `currency()` present and different from `orderCurrency($order)`; or absent while the order currency is not `PLN` | 200, `TRUE` | untouched | error |
| 10 | `amount()` is null or differs from `chargeableAmount($order)`; or `paidAmount()` is null or lower than it | 200, `TRUE` | untouched | error with expected and received amounts |
| 11 | Otherwise | 200, `TRUE` | `MarkOrderAsPaid::handle($order, 'tpay', $gatewayData)` | see below |

Notes on the table:

- Rows 1, 3 and 8 answer 400 so Tpay keeps retrying for two days and e-mails the
  merchant. A wrong security code in `.env` is recoverable by fixing the value, and row 8
  gives a human time to look. Rows 4 to 7, 9 and 10 answer `TRUE` because a retry cannot
  change their outcome. All `TRUE`/`FALSE` bodies are `text/plain`.
- Row 11, when `handle()` confirms the order now: the endpoint writes the info line
  `Tpay webhook: payment accepted`, with context `order`, `title`, `status`, `tr_amount`,
  `tr_paid`, `test_mode`, `has_currency` and `channel` (none of these is personal data).
  If the order was late, it then writes the error line `Tpay webhook: late payment
  recorded as paid` naming the condition. Both lines are written only when the order was
  actually confirmed by this request. See "Late and duplicate payments".
- Row 11, when `handle()` returns false the order was already paid, and neither line
  above is written. The order is refreshed and `data['tpay_payment']['title']` is compared
  with the notification title. Equal means a replayed delivery (info log). Different or
  missing means a second payment for an order that is already paid (`Log::critical` with
  both titles).
- A paid notification is accepted only for a Tpay transaction this shop recorded when it
  created it (row 8). The raw body, `md5sum`, `tr_email` and the JWS header are never
  logged.

## Supported currencies

The package defaults to `PLN` only, fixed, and does not follow the shop's base currency.
Tpay settles PLN. Other currencies need a card-only contract arranged with Tpay. Widen
`supported_currencies` in `config/tpay.php` only after Tpay has enabled them for the
account.

Amounts shown to people use the shop's European format, for example `20 000 PLN`.
Amounts sent to Tpay are machine values with a dot decimal separator.

## How a payment flows

1. The customer picks Tpay at checkout.
2. `processPayment()` obtains an OAuth token, creates the Tpay transaction (amount,
   currency, a description translated into the order's locale, the order uuid as
   `hiddenDescription`, payer data, return URLs and the notification URL) and records the
   attempt on the order. An order in a foreign currency that has no `total_in_currency`
   is refused before Tpay is contacted.
3. The customer is redirected to the Tpay transaction panel and chooses BLIK, card, bank
   transfer or Raty Pekao.
4. Tpay calls the notification endpoint. A verified paid notification marks the order paid
   through the shared `MarkOrderAsPaid` action.
5. The customer returns to the success or error page of the shop.

If Tpay is unreachable or the credentials are wrong when the customer presses "Pay", the
customer gets the standard payment-error alert and a redirect, and the order carries no
Tpay attempt.

How the API client behaves: empty `TPAY_CLIENT_ID` or `TPAY_CLIENT_SECRET` fail at once
without a request. A connection failure becomes a `TpayApiException` and is not retried.
Only an HTTP 401 is retried, once, with a fresh token. 5xx responses and timeouts are
never retried, because creating a transaction and refunding are not idempotent.

**The notification is the source of truth for `paid`, not the return URL.** A customer
can close the tab, and the return URL can be opened by anyone who knows it.

The attempt is recorded in the order's `data` column: `data['tpay']['transactions']` maps
each Tpay transaction title to its transaction id. A confirmation is accepted only for a
title in that map. The confirmed payment is written to `data['tpay_payment']` (title,
transaction id, paid amount in minor units, test-mode flag). The column
`orders.payment_gateway_order_id` is **not** proof of a Tpay transaction: a host may fill
it with a placeholder before any gateway is called (the reference shop's checkout does), so
Tpay trusts only its own recorded attempts.

## Late and duplicate payments

**Late payments.** Stock reservations lapse after the host's reservation timeout, but Tpay retries
notifications for about two days, and a customer can pay a cancelled order. A payment that
arrives late is still recorded as paid and an error is logged, naming one condition:
`order_cancelled`, `order_refunded` or `stock_reservation_released`. The last one is
reported only when stock reservations are enabled
(the host's reservation timeout setting above 0). The error is written only when the
order was actually confirmed now, by the notification endpoint or by `tpay:reconcile`.
The money has been taken, and refusing would leave a charged customer with nothing.

Known limitation: a payment confirmed after its stock reservation was released still
decrements `reserved_stock` in the shared payments core, which can consume other orders'
reservations. Tpay only logs it. The fix belongs in the core.

What the merchant does about the error line: open the order and check that the stock is
still available for it. Release the order to fulfilment, or refund it in the Tpay panel
if it cannot be fulfilled.

**Duplicate payments.** If a second, different Tpay transaction is paid for an order that
is already paid, the order is left as it is and a **critical** log line names both
transaction titles. The merchant refunds the second payment in the Tpay panel. A replayed
delivery of the same notification is a no-op and only logs at info level.

**Chargebacks.** A `CHARGEBACK` notification never changes the order. On an order that is
already paid it logs a warning: check the refund or chargeback in the Tpay panel and
settle the order by hand.

## Refunds

The method implements `RefundablePaymentMethodInterface`, which makes a Tpay order refundable
through the shared action. **Host duty:** the host must attach
`Core45\Payments\Filament\Actions\RefundOrderAction::make()` (or the host's equivalent) to its
order edit page; implementing the interface alone does not show the button. The refund is made against the
transaction recorded in `data['tpay_payment']['transaction_id']`.

- A **full** refund (amount equal to or above `orders.total`) sends an empty JSON body
  `{}` and moves the Tpay transaction to `refund`.
- A **partial** refund is available only when the order currency equals the shop base
  currency and the charged amount equals `orders.total`, because the shared action caps
  the amount at the base-currency total. Otherwise it is refused without any request to
  Tpay. Partial refunds leave the Tpay transaction status unchanged.
- Payments made through the PayPal channel cannot be refunded. Tpay error codes include
  `already_refunded`, `refund_period_expired` and
  `no_sufficient_funds_or_refund_limit_reached`; the admin sees Tpay's own message.
- **A partial refund is not idempotent.** After a timeout or an unclear error, check the
  Tpay panel before trying again, or the customer may be refunded twice.
- The order status after a refund stays a manual admin step. A `CHARGEBACK` notification
  is acknowledged and logged only.

## Missed notifications (tpay:reconcile)

A missed notification leaves a paid customer with an unpaid order. The most likely cause
is the panel switch "Zezwól na nadpisanie adresu URL powiadomienia" being off. The command
asks Tpay directly. It is also the way to confirm sandbox payments on a development
machine that Tpay cannot reach. It is run by a person and is not scheduled.

```bash
php artisan tpay:reconcile                  # unpaid Tpay orders from the last 72 hours
php artisan tpay:reconcile --hours=24       # a different look-back window
php artisan tpay:reconcile <order-uuid>     # one order, regardless of age
```

The default window is `tpay.reconcile_hours` (72). Only unpaid orders with a recorded
Tpay attempt are examined; an order without attempts is skipped without a request. Every
recorded attempt is checked and the first one that qualifies confirms the order. A
transaction confirms an order only when all of these hold:

- Tpay reports the status `correct` (`paid` alone is not enough),
- the transaction id and title Tpay returns are the ones recorded for that attempt,
- the amount equals the amount charged for the order,
- the transaction's `hiddenDescription` equals the order uuid,
- the currency is absent or equals the order currency,
- it is not a test transaction while the shop runs against production (unless
  `TPAY_ACCEPT_TEST_NOTIFICATIONS` is on).

A transaction that Tpay reports as paid but that fails one of these checks is not
confirmed and is logged at error level with the reason. A second `correct` attempt for an
order that is confirmed, or a confirmation that loses a race to a payment with a
different title, is logged at critical level: refund it in the Tpay panel. A late-payment
error (see "Late and duplicate payments") is written only when the order is actually
confirmed by the run.

A failure for one order, an API error or any other exception, is reported as a warning and
does not stop the run. The command ends with one summary line, `Checked X, confirmed Y,
failed Z.`, and exits 0.

## Sandbox testing

| | Production | Sandbox |
|---|---|---|
| REST base URL | `https://api.tpay.com` | `https://openapi.sandbox.tpay.com` |
| Merchant panel | `https://panel.tpay.com` | `https://panel.sandbox.tpay.com` |
| Payer panel and certificate host | `https://secure.tpay.com` | `https://secure.sandbox.tpay.com` |

- Registration: <https://register.sandbox.tpay.com/>.
- Sandbox BLIK codes start with `777` (for example `777123`).
- Sandbox test card: `4056 2178 4359 7258`. An order total whose amount ends in `1` is
  frictionless; an amount ending in `6` is declined.
- A local `.test` domain is not reachable from Tpay. Either put a public tunnel URL in
  `TPAY_NOTIFICATION_URL`, use the panel tool Integracja → "Testowanie powiadomień", or
  confirm payments with `php artisan tpay:reconcile`.
- Test transactions arrive with `test_mode=1` and a title matching
  `TR-<letters/digits>-TST<digits>X`. A shop running against production ignores them.

## Go-live checklist

1. Pass Tpay's account verification. Tpay checks the shop site for: products with
   descriptions and prices, a working add-to-cart, seller data (registered name, address,
   NIP, REGON, contact), terms of service and a privacy policy.
2. Production test mode can be switched off only after verification. Switch it off. While
   it is on, the payer can choose "paid" without paying.
3. Create production API keys and set the production security code in the panel. Confirm
   the "Zezwól na nadpisanie adresu URL powiadomienia" switch is on.
4. Deploy with `TPAY_ENABLED=false` and confirm nothing changed.
5. Set the production credentials, `TPAY_SANDBOX=false` and `TPAY_ENABLED=true`, then
   rebuild the caches (see Installation).
6. `php artisan route:list --path=payment/tpay` should show `tpay.webhook` (POST),
   `tpay.return.success` (GET) and `tpay.return.error` (GET), and the method should
   appear at checkout.
7. One real low-value payment, then one refund of it.
8. Watch the logs for the first week: `Tpay webhook` and `PAYMENT ERROR`.

## Promotion assets (logos, Raty Pekao)

None of this is rendered by the package. Banner and calculator placement on the
storefront is a separate merchandising decision. The facts for whoever builds it:

- Logos and banners: <https://tpay.com/dla-developera/banery> (SVG files under
  `https://tpay.com/img/banners/`).
- Raty Pekao: group 169; channels 77 (1%), 78 (3x0%), 80 (10x0%), 81 (0.7%).
- Maximum order value for Raty Pekao: 20 000 PLN.
- Calculator iframe: `https://secure.tpay.com/installments/calculator?channelId=77`
  (680x680).
- Banner pack:
  `https://tpay.com/user/assets/files_for_download/raty-pekao-banery-dla-merchantow.zip`.

## Troubleshooting

**The order stays unpaid after the customer paid.** Work through these in order:

1. The panel switch "Zezwól na nadpisanie adresu URL powiadomienia" is off and the panel
   holds a different URL.
2. `TPAY_SECURITY_CODE` does not match the code set in the panel. Look for a
   `Tpay webhook` warning about the checksum.
3. `APP_URL` is not the canonical https host and the notification URL redirects. Tpay does
   not follow redirects.
4. A firewall or bot-blocking layer on the host rejects the request (for example an IP-banning log channel).

Then confirm the payment directly with `php artisan tpay:reconcile <order-uuid>`.

**"Przesłane parametry są niepoprawne" on the Tpay side.** The security code was confused
with the panel password. Set a security code in Ustawienia → Powiadomienia →
Zabezpieczenia and copy that value.

**Refund refused.** Payments made through the PayPal channel cannot be refunded. For
other refusals, read the Tpay message shown in the admin (`already_refunded`,
`refund_period_expired`, `no_sufficient_funds_or_refund_limit_reached`).

**Customer sees a payment-error alert at checkout.** Tpay was unreachable or rejected the
request (wrong client id or secret, or an amount or field the API refused). Look for
`PAYMENT ERROR` in the logs (written by `AbstractPaymentMethod::handleError()` in `core45/coreshop-payments-core`). No attempt is recorded on the order.

**Nothing in the logs at all.** Check that `php artisan route:list --path=payment/tpay`
shows the webhook, and that no host firewall or IP ban blocks Tpay's requests.

## Installing in another shop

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
4. **Host duty: keep the return pages out of crawling.** If the host app manages `robots.txt`
   and the Tpay return paths must not be crawled, add them to its Disallow list.
5. **Translations.** The package ships `en` and `pl`. For every other active locale in that
   shop's `config/laravellocalization.php`, copy `resources/lang/en/messages.php` to
   `resources/lang/<locale>/messages.php` and translate the three values.
6. **Add the `.env` block** above to `.env` (and the names to `.env.example`). Get the
   values from the Tpay panel as described under "Merchant panel setup". In the panel, also
   switch on "Zezwól na nadpisanie adresu URL powiadomienia".
7. **Rebuild caches** (if the host's localized routes cannot be cached, skip `route:cache`):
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
   - add the row `13  Tpay  core45/coreshop-tpay` to the comment table in
     `config/payment-methods.php`;
   - the package ships no tests of its own; test setup is left to the host.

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
  attempts map. `orders.payment_gateway_order_id` is never trusted as a Tpay id: a host may
  fill it with a placeholder before any gateway is called, so only the recorded attempts count.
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

**These fingerprints have not yet been confirmed out of band with Tpay** (see "Live sandbox verification"). Until then the bundled certificates are trusted on first download over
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
   README, and run the host's Tpay tests.

To point at a different bundle without editing the package, set `tpay.jws.ca_path`
(`TPAY_JWS_CA_PATH`).

## Live sandbox verification

The test suite uses synthetic fixtures. A sandbox run on 2026-11-19 confirmed: the OAuth form-encoded
token request, a transaction without a `pay` object (the Tpay panel lists every enabled method),
notification delivery and the `id`/`TPAY_MERCHANT_ID` match, `tpay:reconcile`, a declined test
card, and full and partial refunds through `TpayPaymentMethod::refund()`.

Observed in the sandbox: `tr_status` is `TRUE` (upper case), `tr_amount` and `tr_paid` have two
decimals with a dot, `test_mode` is `0`, `tr_currency` is present and `tr_channel` is absent.
Sandbox titles do not use the `TST` pattern, so `test_mode` is recorded as `false` there. A full
refund moves the transaction to `refund` and Tpay then sends a `CHARGEBACK` notification
(acknowledged and logged only); a partial refund sends none.

Still to verify against a live sandbox, on every new installation where possible:

- a wrong security code leaves the order unpaid and a corrected code lets a retry confirm it;
- the success return URL opened without a session shows the order page;
- whether Tpay ever sends an empty `tr_crc` (refused with 400 at the checksum step, so it would
  retry and never confirm);
- the CA fingerprints below, confirmed out of band with Tpay support. Until then the bundled
  certificates are trusted on first download over TLS.

Return URLs: Tpay honours `callbacks.payerUrls` only when the host name is valid. A host with an
underscore (a local `*.test` name, for example) sends the payer to `https://tpay.com/` instead.
Behind a tunnel, the host's own redirect may use `http://` if the tunnel's proxy headers are not
trusted.

## Reference

- Tpay Open API: <https://api.tpay.com> (Swagger), documentation at <https://docs-api.tpay.com/en/>
- Merchant panels: <https://panel.tpay.com>, <https://panel.sandbox.tpay.com>
- Official SDK, read for API knowledge only (not used as a dependency): `tpay-com/tpay-openapi-php`

## License

BSD-2-Clause. See `LICENSE`.
