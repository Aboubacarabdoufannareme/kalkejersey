# Paystack Integration — KalkeJersey

Server-side Paystack integration for card and Ghana Mobile Money
payments in GHS, alongside the existing Cash on Delivery, manual
Mobile Money and manual Bank Transfer methods.

## Architecture

```mermaid
flowchart LR
    A[Customer checkout] -->|POST + CSRF + single-use token| B[Order::placeOrder<br/>transaction: order + items +<br/>pending payment + stock]
    B --> C{payment_method}
    C -->|COD / momo / bank_transfer| D[order.php confirmation<br/>manual admin verification]
    C -->|paystack| E[PaystackSettlement::startAttempt<br/>unique reference + attempt row]
    E --> F[Paystack::initializeTransaction<br/>pesewas amount, GHS, channels]
    F --> G[Paystack hosted checkout<br/>card / mobile_money]
    G -->|redirect| H[callback.php<br/>reference only — NOT proof]
    G -->|webhook POST| I[webhook.php<br/>HMAC-SHA512 on raw body]
    H --> J[PaystackSettlement::settleByReference]
    I --> K[PaystackWebhook::handleEvent<br/>dedupe via kj_paystack_events]
    K --> J
    J --> L[Paystack::verifyTransaction<br/>server-to-server]
    L --> M{verified success?<br/>reference+amount+currency match DB}
    M -->|yes, one transaction| N[attempt=successful<br/>payment=successful<br/>order=paid + history]
    M -->|no / mismatch / closed| O[attempt closed or left open<br/>payment/order untouched]
```

## Components

| Layer | File | Role |
|---|---|---|
| API client | `app/services/Paystack.php` | initialize, verify, webhook signature, cURL timeouts |
| Settlement | `app/models/PaystackSettlement.php` | attempts, `startAttempt`, `settleByReference`, `getPayableContext` |
| Webhook | `app/models/PaystackWebhook.php` | event persistence, dedupe, dispatch |
| Checkout | `public/checkout.php` | adds `paystack` method, redirects to hosted checkout |
| Payment page | `public/pay.php` | order payment status + safe retry (owner/session only) |
| Callback | `public/paystack/callback.php` | customer return URL → settlement → redirect |
| Webhook endpoint | `public/paystack/webhook.php` | signature check → event handling |
| Admin | `public/admin/order.php`, `app/views/admin/order.php` | attempts display, manual verify disabled for Paystack |

## Database

- `kj_payments.payment_method` ENUM includes `paystack`.
- `kj_paystack_attempts` — one row per hosted-checkout attempt:
  unique `reference`, `amount_pesewas` (derived from the payment
  record, never client input), status
  `initialized → successful | failed | abandoned`, provider
  reference, session URLs, timestamps.
- `kj_paystack_events` — webhook audit/dedupe; `dedupe_key` is
  `wh_` + SHA-256 of the exact raw body (Paystack sends no stable
  event id).
- Existing `uq_kj_payments_provider_ref (payment_provider,
  transaction_reference)` UNIQUE index backstops duplicate
  settlement.

## Flows

### Checkout (Paystack)

1. Customer selects **Paystack (Card & Mobile Money)** — shown only
   when credentials are configured and valid.
2. Existing CSRF + single-use `checkout_token` + field validation run.
3. `Order::placeOrder()` creates order/items/payment (`paystack`,
   `pending`) in one transaction — unchanged.
4. `PaystackSettlement::startAttempt()` resolves the open payment,
   creates an attempt (`KJPS-{payment}-{random}`), initializes the
   transaction server-side (amount = `toPesewas(payment.amount)`,
   email = `order.customer_email`, GHS, channels
   `card` + `mobile_money`, trusted callback URL), stores
   access_code/authorization_url on the attempt.
5. Browser is redirected to the **returned** `authorization_url`.

Init failure: order/payment stay pending; the attempt is marked
`failed`; customer lands on `pay.php` and can retry — each retry
creates a **new** attempt/reference; old attempts are preserved.

### Retry / resume (`public/pay.php`)

- Access: session that placed the order (`confirmed_order_id`) or the
  authenticated owner (`kj_orders.user_id`). A guessed id reveals
  nothing.
- Eligible: order not cancelled, payment_status not paid/refunded,
  open `paystack` payment exists (`getPayableContext`).
- POST is CSRF-protected; each submission creates a new attempt.
- If two attempts both succeed at Paystack, the second is rejected at
  settlement and the attempts table flags it for admin refund review.

### Callback (`public/paystack/callback.php`)

- Receives `?reference=` from Paystack — used ONLY to locate the
  attempt, never as proof.
- Calls `settleByReference()` (fresh server-to-server verify).
- Redirects to `pay.php?id={order}` with a generic flash message;
  safe to refresh (settlement is idempotent).

### Webhook (`public/paystack/webhook.php`)

- Reads `php://input` raw body + `x-paystack-signature` header.
- `Paystack::validWebhookSignature()` — HMAC-SHA512, `hash_equals()`,
  rejects missing/malformed. JSON parsed only after validation.
- `PaystackWebhook::handleEvent()` inserts the event as `received`
  (dedupe on `dedupe_key`), then dispatches:
  - `charge.success` / `charge.failed` → `settleByReference()`
    (full server-to-server re-verification);
  - `charge.dispute.create` / `charge.dispute.resolve` /
    `refund.processed` → reconciliation handler (below).
  The event is then marked `processed`/`ignored`.
- Transient failures (Paystack API unreachable) → HTTP 500, event
  stays `received`, Paystack redelivers and processing resumes.
- Definitive outcomes → `processed`, HTTP 200 (no infinite retries).

### Settlement (`PaystackSettlement::settleByReference`)

1. Unlocked attempt lookup; `successful` → idempotent return;
   `failed`/`abandoned` → rejected.
2. Server-to-server `verifyTransaction()` **before** opening the
   write transaction (no locks held during HTTP).
3. Status mapping: `failed`/`reversed` → attempt `failed`;
   `abandoned` → `abandoned`; `pending`/`ongoing` → stays open.
4. One transaction, fixed lock order (attempt → order → payment
   `FOR UPDATE`): association consistency, order payable, payment
   open, no other successful payment, reference/amount(pesewas)/
   currency(GHS) all match DB records.
5. Conditional updates + `rowCount()` checks; same-status audit row
   in `kj_order_status_history`; full rollback on any failure.
6. **Verified-successful but unsettleable charges** (order already
   paid, payment already settled, closed/cancelled order, amount or
   currency mismatch, reference mismatch) are NOT closed as ordinary
   failures — the attempt is marked `review_required`, the Paystack
   transaction id is preserved in `provider_reference`, and the admin
   order page shows a prominent warning with reference, provider
   reference, amount and reason. The order and original payment are
   never changed; refunds are handled manually via the Paystack
   dashboard.

## Admin

- Payments table shows Paystack rows with provider/reference; the
  manual **Verify/Fail** forms are hidden for `paystack` payments —
  they can only settle via verified integration. Manual methods are
  unchanged.
- New **Paystack Payment Attempts** section lists every attempt;
  `review_required` attempts (verified charges that could not settle —
  e.g. a duplicate) and >1 successful attempt raise prominent warnings
  telling the admin to check the Paystack dashboard and refund
  manually if money was collected twice.
- **Reconciliation alerts**: `charge.dispute.create`,
  `charge.dispute.resolve` and `refund.processed` webhook events that
  correlate to a settled (or `review_required`) attempt append a
  "Paystack reconciliation alert" row to the order's status history
  and a banner on the admin order page. Order/payment state is never
  changed by these events; uncorrelatable events are ignored.
- Manual **Verify/Fail is enforced server-side**: `AdminOrder::
  verifyPayment()`/`failPayment()` reject any payment whose
  `payment_method` or `payment_provider` is `paystack`, regardless of
  what the UI shows. COD, MoMo and bank-transfer manual workflows are
  unchanged.
- Refunds remain manual. The admin UI states clearly that refund
  records are internal tracking only — Paystack refunds are NOT
  automated (no Paystack Refund API call is made).

## Configuration

- `config/paystack_cred.php` — `PAYSTACK_SECRET_KEY` /
  `PAYSTACK_PUBLIC_KEY` (gitignored, never committed, never logged).
  **Test keys only are accepted** by the service in this phase.
- `config/paystack.php` — non-secret `PAYSTACK_CALLBACK_URL` /
  `PAYSTACK_WEBHOOK_URL` (safe to commit; update for production).
- Env overrides: `PAYSTACK_CALLBACK_URL`, `APP_BASE_URL`.

### Paystack dashboard setup

1. Log in to the Paystack dashboard (test mode first).
2. **Settings → API Keys & Webhooks**: copy test secret/public keys
   into `config/paystack_cred.php` on the server (never commit).
3. Register the webhook URL
   `https://<domain>/paystack/webhook.php` and subscribe to
   `charge.success`, `charge.failed`, `charge.dispute.create`,
   `charge.dispute.resolve` and `refund.processed` (all are official
   Paystack event names; subscribe to whatever the dashboard offers).
4. The callback URL is sent per-transaction by the app
   (`PAYSTACK_CALLBACK_URL`); no dashboard callback field is required
   for Paystack, but the webhook URL must match exactly.
5. Test cards (test mode): `4084084084084081` (success, any future
   expiry/CVV), `4000000000000002` (declined). Mobile money test
   prompts appear on the hosted checkout for Ghana numbers.
6. Verify webhook delivery under **Settings → Webhooks → Logs**;
   retries are automatic on non-2xx.
7. Going live: swap `sk_test_`/`pk_test_` for live keys, update
   `config/paystack.php` to HTTPS URLs, re-register the webhook,
   then run one approved low-value live transaction.

## Security notes

- Secret key only in `Authorization: Bearer` header; TLS verification
  on; 5s connect / 15s total timeouts.
- Amounts/currency always re-checked against DB rows; browser and
  webhook payloads are never trusted.
- References unique at DB level; settlement idempotent under
  callback+webhook races.
- `provider_response`/attempt `metadata` store no credentials.

## Test results (Phase 6)

- `test_paystack_service.php` — 72/72
- `test_paystack_settlement.php` — 74/74
- `test_paystack_integration.php` — 60/60
- `test_paystack_audit_fixes.php` — 57/57 (manual-verify guard,
  duplicate-success review flagging, reconciliation events, refund
  regression, signature checks)
- All pre-existing suites pass (admin audit/catalog/finance/login/
  ops, audit fixes, cart lifecycle, custom requests, dispatch,
  customer addresses/auth, guest quote tokens, payment amount/
  cancel/ref-unique, stock movements, quote conversion, shared
  login) — see final report for exact counts.

## Known limitations / future work

- Paystack **refunds are not automated** — admin refund records are
  internal only; return funds via Paystack dashboard manually.
- Guest order access for retry relies on the PHP session that placed
  the order (or a customer account). A guest who loses the session
  must contact support — there is no guest order-token mechanism.
- `charge.failed` handling depends on Paystack emitting the event;
  settlement also catches failed/abandoned states via verify on
  callback/retry regardless.
- **There is no charge-reversal webhook event** for customer payments
  (Paystack's `transfer.reversed` applies to payouts/transfers only).
  A reversal after settlement is therefore detected only when a
  verify call returns status `reversed`, or via dispute/refund events
  above — monitor the Paystack dashboard for reversals until a
  dedicated reconciliation job exists.
- Dispute/refund webhook payloads are signature-verified authentic
  reports, but their contents are NOT independently re-verified
  against the Paystack API (the transaction verify endpoint does not
  expose dispute/refund state). They produce warnings for manual
  reconciliation only — never automatic state changes.

## Production checklist

- [ ] Verified Paystack business account; live card + MoMo channels
- [ ] HTTPS hosting; `PAYSTACK_CALLBACK_URL`/`PAYSTACK_WEBHOOK_URL`
      set to public HTTPS URLs
- [ ] Live keys in `config/paystack_cred.php` on server only
      (gitignored, never committed)
- [ ] Webhook registered + delivery confirmed in dashboard logs
- [ ] `config/paystack.php` updated (or env vars set)
- [ ] One approved low-value live payment end-to-end
- [ ] Refund/reconciliation procedure documented and tested
