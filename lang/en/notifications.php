<?php

/*
|--------------------------------------------------------------------------
| Everything the server sends somebody (C1.18)
|--------------------------------------------------------------------------
|
| Push, the notification centre and the email behind them, all from one set of
| strings — the three have always said the same thing in slightly different
| lengths, and keeping one file makes that a rule rather than a habit.
|
| **These render in the recipient's language, not the sender's.** A notification
| is formatted when a worker picks it up, in a process with no request and no
| header, and it is usually triggered by somebody else: HR approving leave in
| English decides what an employee reads in Spanish. `User::preferredLocale()`
| is what the framework consults, and `users.locale` is what fills it in.
|
| A consequence worth knowing: the notification *history* stores the rendered
| words, so a row written before somebody switched language keeps the old one.
| Translating on read instead would mean storing keys and parameters, which is a
| schema change and would leave every existing row unreadable.
|
*/

return [

    // --- Leave asked for, for whoever it is waiting on --------------------
    'leave_submitted' => [
        'title' => ':name requested leave',
        // The push version: who and when, and stop. The reason, the clashes and
        // the buttons are one tap away.
        'push'    => ':type, :from to :to.',
        'body'    => ':days day(s) of :type, :from to :to.',
        'subject' => 'Leave request from :name',
        'line'    => ':name has requested :days day(s) of :type.',
        'dates'   => 'Dates: :from to :to.',
        'reason'  => 'Reason: :reason',
        'action'  => 'Review the request',
        'why'     => 'You are receiving this because the request is waiting on you.',
    ],

    // --- What happened to the leave you asked for ------------------------
    'leave_decided' => [
        'title' => [
            'approved'         => 'Your leave was approved',
            'rejected'         => 'Your leave request was declined',
            'cancelled'        => 'Your leave request was withdrawn',
            'manager_approved' => 'Your leave request has moved to HR',
            'default'          => 'Your leave request was updated',
        ],
        'body' => [
            'approved'         => 'Your :type for :dates has been approved.',
            'rejected'         => 'Your :type for :dates was not approved.',
            'cancelled'        => 'Your :type for :dates has been withdrawn.',
            'manager_approved' => 'Your manager approved :type for :dates. It is now with HR for the final decision.',
            'default'          => 'Your :type for :dates was updated.',
        ],
        'note'   => 'Note: :note',
        'action' => 'View your leave',
        'range'  => ':from to :to',
    ],

    // --- Still clocked in after the shift ended ---------------------------
    // --- Your shift is about to start (B5.1) -----------------------------
    // No mail leg: this one is useful for ten minutes. See the class.
    'shift_starting' => [
        'title' => 'Your shift starts soon',
        'push'  => 'You start at :time. Tap to clock in.',
        'body'  => 'Your shift starts at :time. Tap to clock in.',
    ],

    'missing_checkout' => [
        'title'   => 'You are still clocked in',
        'push'    => 'You clocked in at :time. Tap to check out.',
        'body'    => 'You clocked in at :time and no clock-out has been recorded. Tap to check out.',
        'line'    => 'You clocked in at :time on :date, and no clock-out has been recorded.',
        'finish'  => 'If you have finished for the day, please clock out.',
        // Said plainly, so nobody is surprised by the row appearing later.
        'auto'    => 'If nothing is recorded, the day will be closed automatically at your scheduled shift end.',
        'action'  => 'Clock out',
    ],

    // --- The published roster moved --------------------------------------
    'schedule_updated' => [
        'changed' => 'Your schedule has changed',
        'ready'   => 'Your schedule is ready',
        'summary' => ':days day(s) between :from and :to.',
        'action'  => 'View your schedule',
        'check'   => 'Check the times before your next shift — they may have moved.',
    ],

    // --- Addressed to HR, who work at a desk ------------------------------
    'document_expiring' => [
        'title_expired'    => 'Document expired',
        'title_expiring'   => 'Document expiring',
        'body'             => ':employee — :title (:type) :timing.',
        'subject_expired'  => 'Expired: :title — :employee',
        'subject_expiring' => 'Expiring soon: :title — :employee',
        'greeting_expired'  => 'A document has expired',
        'greeting_expiring' => 'A document is about to expire',
        'line'             => ':title (:type) for :employee :timing.',
        'action'           => 'Open their documents',
        'why'              => 'You are receiving this because you manage employee records.',
        'an_employee'      => 'An employee',
        'an_employee_lower' => 'an employee',
        'employee_word'    => 'employee',
        'timing' => [
            'none'          => 'has no expiry date',
            'expired_today' => 'expired today',
            'expired_days'  => 'expired :days day(s) ago',
            'expires_today' => 'expires today',
            'expires_days'  => 'expires in :days day(s)',
        ],
    ],

    'late_arrivals' => [
        'title'    => ':count late arrival(s)',
        'body_one' => ':name clocked in :minutes minute(s) late.',
        'body_many' => ':count people clocked in late on :date.',
        'subject'  => ':count late arrival(s) — :date',
        'greeting' => 'Late arrivals for :date',
        'intro'    => 'These clock-ins were past the shift start and outside the grace period.',
        'row'      => '· :name (:department) — in at :at, :minutes minute(s) late',
        'action'   => 'Open the late arrivals report',
        'why'      => 'You are receiving this because you hold the reporting permission.',
    ],

    // --- Password reset ----------------------------------------------------
    'password_reset' => [
        'subject'  => 'Reset your :app password',
        'greeting' => 'Hello :name,',
        'there'    => 'there',
        'line'     => 'Someone asked to reset the password for this account.',
        'action'   => 'Choose a new password',
        'expiry'   => 'This link stops working in :minutes minutes, and can only be used once.',
        'ignore'   => 'If this was not you, nothing has changed — you can ignore this email and your password stays as it is.',
    ],

    // A4.21. The welcome email with the one-time sign-in code.
    'employee_invite' => [
        'subject'         => 'Welcome to :app — sign in on your phone',
        'greeting'        => 'Welcome, :name!',
        'intro'           => ':company uses :app for attendance and leave. Three steps get you started.',
        'step_install'    => 'Install the app',
        'install_line'    => 'Install :app on your own phone.',
        'step_scan'       => 'Sign in with this code',
        'scan_line'       => 'Open the app, tap "Sign in with QR" and point your phone at this code. You are signed in straight away.',
        'text_scan_line'  => 'Open this email on another screen to see the sign-in code, then open the app, tap "Sign in with QR" and scan it.',
        'qr_alt'          => 'Your one-time sign-in code',
        'qr_rules'        => 'This code works once, on one phone, for :days days. It only signs you in — you cannot check in with it. Do not share it.',
        'no_qr'           => 'Sign in to the app with :email and the password HR gave you.',
        'step_clock'      => 'Check in at work',
        'clock_line'      => 'At the office, tap "Scan to check in" in the app and scan the code on the office screen. Scan it again when you leave — the app knows which is which.',
        'account_line'    => 'Your sign-in email is :email. To choose your own password, use',
        'password_link'   => 'Forgot password',
        'ignore'          => 'If you were not expecting this email, you can ignore it.',
    ],

    // Shared by every mail that opens with a name.
    'greeting' => 'Hello :name,',

    // --- A scheduled report, delivered (A7.12) -----------------------------
    'scheduled_report' => [
        'subject'      => ':title — :from to :to',
        'your_company' => 'Your company',
        'period'       => '**:from** to **:to**',
        'office'       => 'Office: :office',
        'figure'       => 'Figure',
        'value'        => 'Value',
        'attached'     => 'The full report is attached as **:file**.',
        'action'       => 'Open in the dashboard',
        'why'          => 'You are receiving this because this address is on a scheduled report list (:frequency). An administrator can change or stop it under Reports → Scheduled Reports.',
        'frequency'    => [
            'daily'   => 'every day',
            'weekly'  => 'every Monday',
            'monthly' => 'on the 1st of the month',
        ],
    ],


    // Self-service sign-up and subscription mail (SaaS).
    'signup_code' => [
        'subject'  => 'Your :app sign-up code',
        'greeting' => 'Hello :name,',
        'line'     => 'Use this code to finish creating :company on :app:',
        'expiry'   => 'The code expires in :minutes minutes.',
        'ignore'   => 'If you did not start a sign-up, you can ignore this email.',
    ],
    'company_ready' => [
        'subject'  => ':company is ready on :app',
        'greeting' => 'Hello :name,',
        'line'     => 'Your payment was received and :company is active until :date.',
        'panel'    => 'Open the web panel',
        'app'      => 'Your staff install the :app app and sign in with the email you add for them.',
    ],
    'billing_reminder' => [
        'subject_renewal' => ':app renews on :date',
        'line_renewal'    => 'Your yearly :app subscription for :company renews automatically on :date.',
        'subject_unpaid'  => 'Finish setting up :company on :app',
        'line_unpaid'     => 'Your :app account for :company is waiting for payment. Unpaid sign-ups are removed after :days days.',
        'action'          => 'Open billing',
    ],

    'data_deletion' => [
        'subject' => ':company’s data will be deleted on :date',
        'line'    => 'The :app subscription for :company has ended. On :date all of its records — employees, attendance, leave and documents — will be permanently deleted.',
        'keep'    => 'To keep them, download your data from the Billing page, or subscribe again before then and everything stays as it is.',
        'action'  => 'Open billing',
    ],

    'billing_notice' => [
        'greeting' => 'Hello :name,',
        'amount'   => 'Amount paid: :amount.',
        'invoice'  => 'View your receipt',
        'app'      => 'You can also manage billing from the :app app: Profile → Billing.',
        'payment_received' => [
            'subject' => 'Payment received — :company is active until :date',
            'line'    => 'Thank you. We received your yearly :app payment, and :company is active until :date.',
            'action'  => 'View billing',
        ],
        'payment_failed' => [
            'subject' => 'Action needed: your :app payment failed',
            'line'    => 'We could not charge the card on file for :company. Everything keeps working for :days days — please update your card or pay now so your team is not paused.',
            'action'  => 'Update card or pay now',
        ],
        'suspended' => [
            'subject' => ':company is paused on :app',
            'line'    => 'The :app subscription for :company is not active, so the app and the web panel are paused for your team. Nothing has been deleted — pay to switch everything back on straight away.',
            'action'  => 'Pay now',
        ],
        'reactivated' => [
            'subject' => 'Welcome back — :company is active again',
            'line'    => ':company is active again on :app. Your team can sign in to the app and the web panel as before.',
            'action'  => 'Open billing',
        ],
        'cancel_scheduled' => [
            'subject' => 'Your :app cancellation is confirmed',
            'line'    => 'Your :app subscription for :company will not renew. Everything keeps working until :date. Changed your mind? You can undo it from Billing before then.',
            'action'  => 'Open billing',
        ],
        'ended' => [
            'subject' => 'Your :app subscription for :company has ended',
            'line'    => 'The :app subscription for :company has ended and access is paused. Your data is kept for :keep days — download it from Billing, or subscribe again to carry on where you left off.',
            'action'  => 'Subscribe again',
        ],
    ],

    'platform_alert' => [
        'owner'  => 'Company owner: :owner',
        'action' => 'Open in the platform panel',
        'signup' => [
            'subject' => 'New sign-up: :company (waiting for payment)',
            'line'    => ':company just created an account and has not paid yet.',
        ],
        'first_payment' => [
            'subject' => 'New customer paid: :company',
            'line'    => ':company paid :amount and is active until :date.',
        ],
        'renewal_paid' => [
            'subject' => 'Renewal paid: :company',
            'line'    => ':company paid :amount and is active until :date.',
        ],
        'paid_reactivated' => [
            'subject' => 'Paid and back on: :company',
            'line'    => ':company paid :amount and is active again until :date.',
        ],
        'payment_failed' => [
            'subject' => 'Payment failed: :company',
            'line'    => 'The renewal for :company failed. It stays open during the grace period, then pauses automatically if still unpaid.',
        ],
        'suspended' => [
            'subject' => 'Company paused: :company',
            'line'    => ':company was paused automatically. Reason: :reason.',
        ],
        'cancel_scheduled' => [
            'subject' => 'Customer cancelled: :company',
            'line'    => ':company cancelled. It keeps working until :date, then ends.',
        ],
        'ended' => [
            'subject' => 'Subscription ended: :company',
            'line'    => 'The subscription for :company has ended. Its data is deleted automatically after the keeping period unless they subscribe again.',
        ],
        'seats_paid' => [
            'subject' => 'Employees added: :company',
            'line'    => ':company paid :amount to go from :before to :after employees (:plan).',
        ],
        'plan_changed' => [
            'subject' => 'Plan changed: :company',
            'line'    => ':company paid :amount and is now on :plan with :after employees.',
        ],
        'seats_failed' => [
            'subject' => 'Add-employees payment failed: :company',
            'line'    => ':company tried to pay :amount for more employees and the payment failed. Nothing changed: they keep their current plan and employees.',
        ],
        'refunded' => [
            'subject' => 'Refund: :company',
            'line'    => ':amount was refunded to :company.',
        ],
        'manual_payment' => [
            'subject' => 'Manual payment recorded: :company',
            'line'    => ':recorder recorded a payment of :amount from :company (:method).',
        ],
        'purged' => [
            'subject' => 'Company data deleted: :company',
            'line'    => 'All data for :company was deleted after its subscription had ended.',
        ],
    ],
];
