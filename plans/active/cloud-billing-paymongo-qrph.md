# LaraKube Cloud Billing — PayMongo QRPh & Multi-Gateway Foundation

## Goal Description

Implement LaraKube Cloud's team-scoped billing foundation using a **gateway-neutral architecture** backed by **PayMongo Hosted Checkout Sessions** (`qrph` active today, additional Philippine methods enabled purely via configuration once approved) while structuring plans, multi-currency prices, subscriptions, and payment ledgers so an **international gateway** (e.g., Paddle, Lemon Squeezy, Stripe, Polar) can be plugged in as a second driver without schema changes.

**Scope boundary for this milestone:**
- Establishes end-to-end payment checkout, webhook & return-URL reconciliation, team subscription periods, billing history, Filament v5 billing administration, and a clean `TeamEntitlements` / `Team::activeSubscription()` read API.
- **No hard paywalls are enforced yet** — paywall rules (server limits, team seats, paid app releases, suites) will plug directly into `billing_plans` and `team_subscriptions` in the next phase.
- **No third-party Laravel PayMongo package** — extends Cloud's existing Saloon connector (`App\Http\Integrations\PayMongo\PayMongoConnector`), `PayMongoSignature`, and `PaymentEvent` intake.

---

## Architecture Overview

1. **Gateway-Neutral Core:** Every billing table uses `gateway` (`paymongo`, later `paddle` / `lemonsqueezy` / `stripe`), ISO `currency` (`PHP`, `USD`), integer minor units (`amount_minor`, `fee_minor`, `net_minor`), and generic external IDs (`gateway_checkout_id`, `gateway_payment_id`, `gateway_subscription_id`).
2. **Prepaid Today, Auto-Renew Ready Tomorrow:**
   - QRPh creates a `TeamSubscription` with `billing_mode = prepaid` and `auto_renew = false`.
   - **Same-plan renewal** extends from `max(now(), current_period_ends_at)` so early renewals never lose paid days.
   - **Tier switch** (e.g., Pro -> Scale) activates the new plan immediately for a fresh monthly/yearly period.
   - Future PayMongo Cards or international gateways use the same `team_subscriptions` rows with `billing_mode = recurring`, `auto_renew = true`, and `gateway_subscription_id`.
3. **Config-Driven Payment Methods:** `PAYMONGO_PAYMENT_METHODS=qrph` today; once GCash, Maya, GrabPay, ShopeePay, or Visa/Mastercard are approved on PayMongo, updating the env var to `qrph,gcash,paymaya,grab_pay,card` enables them immediately with zero code changes.
4. **Concurrency-Safe Idempotency:** Both `ProcessPaymentEvent` (webhook queue job) and the return-URL / manual-refresh sync route invoke `ReconcileBillingPayment`, which runs inside `DB::transaction()` with `BillingPayment::lockForUpdate()`. Double-delivery of `checkout_session.payment.paid` + `payment.paid` + return-URL sync will never double-extend a subscription period.

---

## Database Schema

- `billing_plans`: `id` (ULID), `slug`, `name`, `tagline`, `description`, `features` (JSON), `limits` (JSON), `sort_order`, `is_free`, `is_active`, `is_featured`
- `billing_prices`: `id` (ULID), `billing_plan_id`, `interval` (`monthly` | `yearly`), `currency` (`PHP` | `USD`), `amount_minor`, `gateway_price_ids` (JSON), `is_active`
- `team_subscriptions`: `id` (ULID), `team_id` (unique), `billing_plan_id`, `billing_price_id`, `gateway`, `billing_mode` (`prepaid` | `recurring`), `status` (`active` | `past_due` | `expired` | `canceled`), `auto_renew`, `gateway_customer_id`, `gateway_subscription_id`, `current_period_starts_at`, `current_period_ends_at`, `canceled_at`, `metadata` (JSON)
- `billing_payments`: `id` (ULID), `team_id`, `user_id`, `billing_plan_id`, `billing_price_id`, `team_subscription_id`, `gateway`, `reference_number` (unique), `status` (`pending` | `paid` | `failed` | `expired` | `canceled` | `refunded`), `livemode`, `currency`, `amount_minor`, `fee_minor`, `net_minor`, `payment_method_type`, `gateway_checkout_id`, `gateway_payment_intent_id`, `gateway_payment_id`, `checkout_url`, `period_starts_at`, `period_ends_at`, `paid_at`, `expires_at`, `failure_reason`, `metadata` (JSON)

---

## Starter Seed Prices (`BillingPlanSeeder`)

- **Free**: PHP 0 / USD 0
- **Pro** *(featured)*: PHP 850/mo (`85000`) or PHP 8,160/yr (`816000`) · USD 15/mo (`1500`) or USD 144/yr (`14400`)
- **Scale**: PHP 2,250/mo (`225000`) or PHP 21,600/yr (`2160000`) · USD 40/mo (`4000`) or USD 384/yr (`38400`)

---

## Verification Plan

1. Pest Feature tests under `cloud/tests/Feature/Billing/` covering page & permissions, PayMongo Checkout Session creation (Saloon `MockClient`), webhook + return-URL reconciliation + idempotency + tier switch + stacking + expiry commands, and Filament v5 Billing admin resources.
2. Full Cloud checks: `./vendor/bin/pint --test`, `composer types:check`, `php artisan test`, and node pod `npm run check` + `npm run types:check`.
