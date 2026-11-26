<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Cashier\Billable;

class Company extends Model
{
    /*
     * The company is the Stripe customer (Laravel Cashier). One yearly
     * subscription — a plan × a number of employees — pays for it; see
     * App\Services\Billing.
     */
    use Billable;

    /*
     * Subscription status. Written only by App\Services\CompanyAccess, read by
     * every access check. `active` and `past_due` (the grace week after a
     * failed renewal) are let in; the rest are held.
     */
    public const STATUS_PENDING   = 'pending_payment';
    public const STATUS_ACTIVE    = 'active';
    public const STATUS_PAST_DUE  = 'past_due';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PENDING, self::STATUS_ACTIVE, self::STATUS_PAST_DUE,
        self::STATUS_SUSPENDED, self::STATUS_CANCELLED,
    ];

    /** Paid through Stripe, or given free by the platform owner. */
    public const BILLING_STRIPE        = 'stripe';
    public const BILLING_COMPLIMENTARY = 'complimentary';

    /*
     * Status columns are deliberately not fillable: a mass assignment from a
     * company form must never be able to mark a company paid. CompanyAccess
     * uses forceFill.
     */
    protected $fillable = [
        'name', 'email', 'phone', 'website', 'logo', 'address',
        'city', 'country', 'timezone', 'currency', 'settings',
    ];

    protected $casts = [
        'settings'          => 'array',
        'paid_until'        => 'datetime',
        'past_due_since'    => 'datetime',
        'cancelled_at'      => 'datetime',
        'status_changed_at' => 'datetime',
        'seats'                => 'integer',
        'seat_price_cents'     => 'integer',
        'custom_price_cents'   => 'integer',
        'custom_max_employees' => 'integer',
    ];

    /** May this company's people use the panel and the app right now? */
    public function allowsAccess(): bool
    {
        return in_array($this->status ?? self::STATUS_ACTIVE, [self::STATUS_ACTIVE, self::STATUS_PAST_DUE], true);
    }

    /**
     * Modules the platform owner has switched off for this company.
     *
     * Stored as the *off* list, so a module added to config/modules.php later
     * arrives switched on for every existing company instead of silently
     * missing from all of them.
     *
     * @return array<int, string>
     */
    public function disabledModules(): array
    {
        return array_values(array_intersect(
            (array) ($this->settings['modules_off'] ?? []),
            array_keys(config('modules.modules', [])),
        ));
    }

    /** @return array<int, string> */
    public function enabledModules(): array
    {
        return array_values(array_diff(array_keys(config('modules.modules', [])), $this->disabledModules()));
    }

    public function moduleEnabled(string $module): bool
    {
        return ! in_array($module, $this->disabledModules(), true);
    }

    /**
     * Is this permission inside the ceiling the platform owner set?
     * Permissions that belong to no module are core and always allowed.
     */
    public function allowsPermission(string $permission): bool
    {
        foreach ($this->disabledModules() as $module) {
            if (in_array($permission, config("modules.modules.{$module}.permissions", []), true)) {
                return false;
            }
        }

        return true;
    }

    /** Permissions switched off by the module ceiling. @return array<int, string> */
    public function blockedPermissions(): array
    {
        return array_values(array_unique(array_merge(...array_map(
            fn (string $m) => config("modules.modules.{$m}.permissions", []),
            $this->disabledModules() ?: ['__none__'],
        ))));
    }

    /** Companies whose people may use the product now — what background work runs for. */
    public function scopeAllowed($query)
    {
        return $query->whereIn('status', [self::STATUS_ACTIVE, self::STATUS_PAST_DUE]);
    }

    public function isComplimentary(): bool
    {
        return $this->billing_mode === self::BILLING_COMPLIMENTARY;
    }

    public function plan(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(CompanyPayment::class);
    }

    /** Has the platform owner made this company its own price or limit? */
    public function hasCustomDeal(): bool
    {
        return $this->custom_price_cents !== null || $this->custom_max_employees !== null;
    }

    /** Per-employee yearly price for a *new* purchase: the deal's, else the plan's. */
    public function ratePriceCents(): ?int
    {
        return $this->custom_price_cents ?? $this->plan?->price_cents;
    }

    /** The most employees this company may buy: the deal's limit, else the plan's. */
    public function maxEmployees(): ?int
    {
        return $this->custom_max_employees ?? $this->plan?->max_employees;
    }

    /**
     * How many active employees this company may have right now, or null for
     * no limit.
     *
     * No limit for complimentary companies, and for a company that has bought
     * no seats yet — which is every company from before plans existed (they
     * paid the old flat price for "unlimited"). A sign-up that has not paid
     * cannot reach the employee screens at all, so it needs no limit here.
     */
    public function seatLimit(): ?int
    {
        if ($this->isComplimentary() || $this->seats === null) {
            return null;
        }

        return (int) $this->seats;
    }

    public function activeEmployeeCount(): int
    {
        return Employee::where('company_id', $this->id)->where('status', 'active')->count();
    }

    public function owner(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * A guaranteed-valid timezone identifier for date math. Falls back to the
     * app default if the stored value is empty or not a real timezone, so bad
     * data can never crash now()/Carbon::now() with an "Unknown timezone" error.
     */
    public function tz(): string
    {
        return ($this->timezone && in_array($this->timezone, timezone_identifiers_list(), true))
            ? $this->timezone
            : config('app.timezone');
    }

    /**
     * The time at this company, now.
     *
     * The server runs on UTC, so a bare now() is five hours ahead of New York:
     * from 8pm Eastern its "today" is already tomorrow, and on New Year's Eve
     * its year is already next year. Anything that asks "what day is it" or
     * "what year is it" for a company asks here.
     */
    public function localNow(): \Illuminate\Support\Carbon
    {
        return now($this->tz());
    }

    /** Today's date at this company, "Y-m-d". */
    public function localToday(): string
    {
        return $this->localNow()->toDateString();
    }

    /**
     * localNow() for a company known only by id — services take ids.
     *
     * Not memoised: a queue worker lives across many jobs and a company can
     * change its zone on the Company page at any time, so a cached zone would
     * be quietly wrong until the process restarted. It is a primary-key read.
     */
    /**
     * The company's today as midnight in the app zone — the frame a date
     * column is read back in — for comparing with one.
     *
     * $date->isPast() on a date column asks "has midnight UTC passed", which
     * for a US company is evening the day before. Compare with this instead.
     */
    public static function todayFor(?int $companyId): \Illuminate\Support\Carbon
    {
        return \Illuminate\Support\Carbon::parse(static::localNowFor($companyId)->toDateString());
    }

    public static function localNowFor(?int $companyId): \Illuminate\Support\Carbon
    {
        $zone = $companyId === null ? null : static::whereKey($companyId)->value('timezone');

        return now($zone && in_array($zone, timezone_identifiers_list(), true) ? $zone : config('app.timezone'));
    }

    /**
     * Attendance policy defaults, overridable per company via `settings`.
     *
     * Kept as settings rather than constants so a company can be corrected with
     * one row update instead of a deployment, and stated here rather than
     * scattered through the commands that read them.
     */
    public const POLICY_DEFAULTS = [
        // How long before a shift starts to remind somebody to clock in
        // (B5.1). Zero switches it off, which is the one thing a company might
        // reasonably want: this is the only notification here that arrives
        // *before* the working day, on a personal phone, at whatever hour the
        // early shift begins.
        //
        // **Must be at least as long as the gap between scheduler runs**, or
        // the whole window can fall between two of them and nobody is ever
        // reminded. `routes/console.php` runs it every five minutes and
        // `PolicyController` refuses anything between 1 and 4 for that reason.
        'checkin_reminder_before_minutes' => 10,

        // How long after a shift ends before somebody still clocked in is
        // nudged. Short enough to catch them before they get home.
        'checkout_reminder_after_minutes' => 30,

        // How long after a shift ends before the day is closed for them.
        // Generous — overtime is normal, and closing a day somebody is still
        // working would understate their hours.
        'auto_close_after_minutes' => 240,

        // Minutes of inactivity before somebody is signed out (A1.9). Zero is
        // off, and off is the default: an idle timeout is a policy a company
        // adopts, not one imposed on it, and imposing one silently would start
        // logging people out of a system that had never done that before.
        'session_idle_timeout_minutes' => 0,

        // Require admin and HR accounts to carry a second factor (A1.7). Off by
        // default: turning it on locks every such account out of the dashboard
        // until they have set an authenticator up, which is the right policy but
        // has to be somebody's decision and not a surprise after an update.
        'require_two_factor_for_staff' => false,

        // Refuse a punch made outside the office's geofence (A4.16). Off by
        // default and deliberately so — the client's whole premise is that
        // staff clock in from their own phone, including from home, and the
        // coordinates are a record rather than a gate. A company that wants
        // office-only attendance turns this on knowing what it costs.
        'enforce_geofence' => false,

        // Bind an account to the first handset it signs in from (B1.6). Off by
        // default, like everything else that can refuse somebody: this one can
        // refuse a *sign-in*, which is the sharpest thing on this list, and the
        // company that wants it should switch it on knowing that a lost or
        // wiped phone then becomes an HR call. Turning it on locks nobody out
        // on the day — each account claims its own handset at its next sign-in,
        // and the control bites from the second one.
        'enforce_device_binding' => false,

        // Office staff check in and out by scanning the code on the office
        // screen instead of tapping (A4.21). Off by default like every control
        // that can refuse a punch: switching it on before a screen is on the
        // wall would stop a whole office clocking in. WFH and hybrid staff keep
        // the button either way — see QrAttendanceService::requiresQr.
        'require_qr_checkin' => false,

        // Show colleagues' email and phone in the app's directory (B3.8). Off
        // by default, and this one matters more than it looks: `employees.phone`
        // is the only phone column on the record, and for a workforce with no
        // desk lines it holds personal mobiles. Defaulting this on would publish
        // every cleaner's mobile number to every other cleaner the moment the
        // app updated — a disclosure nobody consented to and one that cannot be
        // taken back. The directory still lists who works here and where; the
        // switch only governs how to reach them.
        'directory_show_contact_details' => false,

        // The day a punch is judged against when nobody rostered one (A2.9).
        //
        // A rostered shift supplies its own start, end and grace, and on any
        // day one is assigned these are not consulted. They are the fallback
        // for the day nobody planned: a department carrying no shift, or
        // somebody who comes in on a rostered day off.
        //
        // This was a literal 09:00–17:00 / 15 inside AttendanceService until
        // 2026-09-21 — the last business rule in the codebase that no setting
        // could move, and wrong for every company that does not keep office
        // hours. A cleaning firm starting at six had its early shift judged
        // against nine o'clock and could never be recorded as late at all.
        //
        // The defaults below are the literals they replaced, so a company that
        // sets nothing is judged exactly as it was before: this change must not
        // restate anybody's history.
        'default_day_start' => '09:00:00',
        'default_day_end' => '17:00:00',
        'default_day_grace_minutes' => 15,
    ];

    /** A policy value for this company, falling back to the default. */
    public function policy(string $key): mixed
    {
        $value = $this->settings[$key] ?? null;

        return $value === null || $value === ''
            ? (self::POLICY_DEFAULTS[$key] ?? null)
            : $value;
    }

    public function offices(): HasMany
    {
        return $this->hasMany(Office::class);
    }

    public function departments(): HasMany
    {
        return $this->hasMany(Department::class);
    }

    public function designations(): HasMany
    {
        return $this->hasMany(Designation::class);
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    public function leaveTypes(): HasMany
    {
        return $this->hasMany(LeaveType::class);
    }

    public function holidays(): HasMany
    {
        return $this->hasMany(Holiday::class);
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }
}
