# KEMP — project state (2026-11-27)

Branch `saas-multi-company` in both repos (`hr-backend`, `hr-mobile`). Nothing committed.

## Where it stands

- SaaS multi-company with Stripe yearly per-employee plans (Tier 1 $8 / 25, Tier 2 $18 / 50,
  Tier 3 $25 / 100), super-admin plans, custom deals, add employees, move tier, payments log.
- Full test run on 2026-11-27 — every role on the web (Firefox) and the app (Samsung
  SM-A075F), Stripe sandbox with USA data only. Results and every issue:
  `progress/TEST_RUN_2026-11-27.md`.
- Fixed this session: USD-only Checkout, refunds matched to payments (Stripe API 2026-08-26
  shape), failed add-employee invoices no longer auto-retried / voided on expiry, no sales to
  a suspended company, app copy and layout fixes (see the run log).

## Open — needs the owner

1. **Release signing key** (`hr-mobile/android/key.properties`) — the AAB builds but is
   debug-signed and cannot be uploaded.
2. **Account deletion vs. in-app sign-up** — Play's deletion rule now applies (the app creates
   company accounts); the delete page sends everyone to "your HR". Pages left unchanged by
   instruction; decide the wording / a request form.
3. **Stripe dashboard** — business name shows "Test 1"; Cash App, Bank and Amazon Pay are
   enabled (bank payments settle days later). Set name KEMP, card only recommended.
4. `PLATFORM_NOTIFY_EMAIL` on the server.

## How to run the test setup

See the run log "Setup" section; scratch SQLite, `php -S 127.0.0.1:8077`, `adb reverse tcp:8077 tcp:8077`.
