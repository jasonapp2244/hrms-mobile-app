<?php

/*
|--------------------------------------------------------------------------
| KEMP subscription billing (Stripe, through Laravel Cashier)
|--------------------------------------------------------------------------
|
| Yearly plans priced per employee, each with an employee limit (the `plans`
| table, edited by the platform owner at /platform/plans). A company buys a
| plan and a number of employees; Stripe bills quantity × the plan's yearly
| per-employee price. The Stripe prices are created by KEMP itself the first
| time a plan is bought (App\Services\PlanPricing), so there is no price id to
| configure here.
|
| Stripe keys are Cashier's own: STRIPE_KEY, STRIPE_SECRET,
| STRIPE_WEBHOOK_SECRET (config/cashier.php).
|
*/

return [

    // The subscription's name inside Cashier. One subscription per company.
    'subscription' => 'default',

    // Days of grace after a failed renewal before the company is held.
    // Keep in step with Stripe → Billing → Revenue recovery → Retries.
    'grace_days' => 7,

    // Days an unpaid sign-up is kept before it is removed.
    'unpaid_signup_days' => 7,

    // A cancelled company's data is kept this many days after the subscription
    // ends, then permanently deleted (App\Services\CompanyPurger). The owner
    // and admins are warned on each of the `purge_warnings` days, with a link
    // to download everything first. Re-subscribing before then keeps it all.
    'purge_after_days' => 90,
    'purge_warnings'   => [60, 83],

    // Renewal reminder emails, in days before the renewal date.
    'renewal_reminders' => [30, 7],

    // Where the KEMP owner's alerts go (new sign-ups, payments, failed cards,
    // pauses, cancellations). Comma-separated; empty = every platform admin.
    'platform_notify' => env('PLATFORM_NOTIFY_EMAIL'),

    // Universal / app links: where Stripe sends the payer back to. The phone
    // opens the app when it is installed, the browser page otherwise.
    'app_links' => [
        'android_package'     => env('ANDROID_PACKAGE', 'com.hrms.attendance'),
        // SHA-256 fingerprints of the app signing certificate(s), comma separated.
        'android_sha256'      => env('ANDROID_CERT_SHA256'),
        'ios_app_id'          => env('IOS_APP_ID'),   // TEAMID.bundle.id
    ],

];
