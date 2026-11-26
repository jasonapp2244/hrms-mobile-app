<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled work
|--------------------------------------------------------------------------
|
| Nothing below runs unless a scheduler is running. In production that is one
| cron entry:
|
|     * * * * * cd /path/to/emp && php artisan schedule:run >> /dev/null 2>&1
|
| Locally, `php artisan schedule:work` does the same in the foreground. Queued
| email additionally needs `php artisan queue:work` — the notification bell
| deliberately does not.
|
| Each company applies its own timezone when deciding whether a shift has
| ended, so one run of each command serves all of them.
|
*/

// Every five minutes, and that number is load-bearing (B5.1). The reminder
// fires inside a window that closes at the shift start, so the interval has to
// be shorter than the shortest lead a company can configure — otherwise the
// window falls between two runs and nobody is ever reminded, silently.
// `PolicyController` refuses a lead below five minutes to hold that end up.
Schedule::command('attendance:remind-checkin')
    ->everyFiveMinutes()
    // Two overlapping runs would send the same reminder twice.
    ->withoutOverlapping()
    ->runInBackground();

// Quarter-hourly rather than at a fixed time: a company on rotating shifts has
// no single end of day — the night shift finishes when the morning one starts.
Schedule::command('attendance:remind-checkout')
    ->everyFifteenMinutes()
    // Two overlapping runs would send the same reminder twice.
    ->withoutOverlapping()
    ->runInBackground();

// Hourly for the same reason. The grace period inside the command decides what
// is actually due, so running often costs little and means a night shift is
// closed in the small hours rather than waiting for the next midnight.
Schedule::command('attendance:close-day')
    ->hourly()
    ->withoutOverlapping();

// Hourly, because "07:00" means a different instant in every timezone a company
// might be in, and the command works that out per company. The subscription's
// last_sent_at is what stops the other 23 runs sending anything.
Schedule::command('reports:send')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Late enough that the morning shift has arrived and the grace period has
// passed, early enough to still be the morning. One digest per company per day
// rather than an alert per person, which is a stream nobody reads.
// Hourly at :30, and the command sends each company its digest only in the
// hour it is 10:30 there. dailyAt('10:30') was 10:30 on the server's UTC clock
// — 06:30 in New York, 03:30 in Los Angeles, before anybody had arrived.
Schedule::command('attendance:report-late')
    ->hourlyAt(30)
    ->withoutOverlapping()
    ->onOneServer();

// Once a day is plenty — an expiry date moves once. Early enough that the mail
// is waiting when HR arrives, and the command only writes to somebody who has
// not already been told about that document.
Schedule::command('documents:check-expiry')
    ->dailyAt('06:45')
    ->withoutOverlapping()
    ->onOneServer();

// Daily, not monthly. Both halves are idempotent, so a daily run means a server
// that was down on the 1st of the month — or over New Year, which is when the
// year-end roll happens and when nobody is watching — catches up the next day
// rather than leaving everybody without a balance.
Schedule::command('leave:process')
    ->dailyAt('01:30')
    ->withoutOverlapping()
    ->onOneServer();

// Nightly, and verified rather than assumed. Runs at 02:10 — after the last
// hourly close has settled and well before anyone clocks in, so the dump is of
// a quiet database and the verification restore is not competing with traffic.
//
// onOneServer matters if this is ever load-balanced: two servers dumping the
// same database on the same schedule would rotate each other's backups away.
Schedule::command('db:backup --verify')
    ->dailyAt('02:10')
    ->withoutOverlapping()
    ->onOneServer()
    ->runInBackground();

// Crash reports past their keeping (B6.5). 03:20 — after the backup at 02:10,
// so the dump still contains the night's reports and the delete is not
// competing with it for the same tables.
//
// This is housekeeping, not a defence: the endpoint that feeds the table is
// rate-limited and every field is capped. It exists because `crash_reports` is
// the one table an unauthenticated caller can add to, and a server nobody
// watches should not accumulate a year of stack traces for a bug fixed in March.
Schedule::command('crashes:prune')
    ->dailyAt('03:20')
    ->withoutOverlapping()
    ->onOneServer();

// SaaS subscriptions: suspend lapsed companies, end complimentary periods,
// catch a lost Stripe renewal webhook, send renewal and unpaid reminders, and
// clear sign-ups that never paid. Hourly rather than daily: a company that
// pays is let in by the webhook within seconds, but one whose grace week ran
// out should not wait until the next morning to be held. Every rule matches
// only companies not yet where it would put them, so extra runs change nothing.
Schedule::command('emp:billing-sweep')
    ->hourlyAt(40)
    ->withoutOverlapping()
    ->onOneServer();

// The payments log against Stripe, once a day: any invoice of the last week
// a lost webhook never delivered is added (keyed on the invoice id, so a
// payment is never counted twice). A no-op without Stripe keys.
Schedule::command('emp:payments-reconcile')
    ->dailyAt('04:20')
    ->withoutOverlapping()
    ->onOneServer();
