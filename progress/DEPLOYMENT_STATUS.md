# Deployment status (2026-11-27)

Nothing deployed this session. Local only.

Before going live (Stripe): live keys + live webhook (12 events) + `php artisan config:clear`
+ `php artisan emp:stripe-reset-test-ids --dry-run`, then without `--dry-run`. Full guide:
KEMP Stripe Subscription Guide (Claude Docs).

App: release AAB blocked on the signing key (see TODO).
