# LaraKube Cloud — Referral System & 1-Month Free Pro Trial Plan

## Scope
1. **Two-sided Referral Program ("Give 1 Month, Get 1 Month")**:
   - Every user gets a unique lowercase `referral_code` (auto-generated on creation + backfilled in migration), plus customizable vanity slugs on `/referrals`.
   - Public entry points `/r/{code}` and `?ref={code}` store an encrypted 30-day `larakube_ref` cookie + session key (preserving `?promo=`).
   - Attributed on registration via Fortify email/password (`CreateNewUser`) and Google/GitHub OAuth (`SocialLoginController`).
   - Qualifies on referred user's team's first paid checkout (`amount_minor > 0`; stacks with partial promo codes; excludes 100%-free checkouts; blocks self-referrals and same-team members).
   - Friend receives **+1 bonus free month** appended immediately to their first paid pass; Referrer earns a **+1 Free Month** `ReferralCredit` (capped at 12 credits per rolling year, never expires) + queued `ReferralRewardEarnedNotification`.
   - Referrer applies credits on `/referrals` to any team where they have `ManageBilling` (extends active Pro/Scale by +1 month, or activates Pro for 1 month on Free/expired teams).
   - Filament Admin `ReferralResource` under `Billing` scoped by `ViewReferrals` / `ManageReferrals` with `Void` action.
2. **1-Month Free Pro Trial on Registration (Env-Configurable)**:
   - `BILLING_TRIAL_ENABLED=true`, `BILLING_TRIAL_PLAN_SLUG=pro`, `BILLING_TRIAL_MONTHS=1`.
   - `StartPersonalTeamTrial` grants a 1-month `SubscriptionStatus::Trialing` subscription on the new user's personal team during Fortify/OAuth signup.
   - Early upgrade to Pro (or redeeming a referral credit) stacks remaining trial days and transitions `Trialing` -> `Active`. Reverts cleanly to Free when expired.
