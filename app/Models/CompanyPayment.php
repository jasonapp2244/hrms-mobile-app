<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One payment (or failed attempt) by a company: a Stripe invoice, or a
 * payment a platform admin recorded by hand. See the migration for why each
 * column is there.
 */
class CompanyPayment extends Model
{
    public const TYPE_FIRST    = 'first_payment';
    public const TYPE_SEATS    = 'add_employees';
    public const TYPE_PLAN     = 'change_plan';
    public const TYPE_RENEWAL  = 'renewal';
    public const TYPE_PAY_NOW  = 'pay_now';
    public const TYPE_MANUAL   = 'manual';

    public const TYPES = [
        self::TYPE_FIRST   => 'First payment',
        self::TYPE_SEATS   => 'Add employees',
        self::TYPE_PLAN    => 'Change plan',
        self::TYPE_RENEWAL => 'Renewal',
        self::TYPE_PAY_NOW => 'Pay now',
        self::TYPE_MANUAL  => 'Manual',
    ];

    public const STATUS_PAID     = 'paid';
    public const STATUS_FAILED   = 'failed';
    public const STATUS_REFUNDED = 'refunded';

    /** The bank wants the customer to confirm (3-D Secure); not a decline yet. */
    public const STATUS_ACTION = 'action_required';

    /** Stripe voided the invoice (a replaced or expired change): nothing was charged. */
    public const STATUS_VOID = 'void';

    public const STATUSES = [self::STATUS_PAID, self::STATUS_FAILED, self::STATUS_REFUNDED, self::STATUS_ACTION, self::STATUS_VOID];

    public const STATUS_LABELS = [
        self::STATUS_PAID     => 'Paid',
        self::STATUS_FAILED   => 'Failed',
        self::STATUS_REFUNDED => 'Refunded',
        self::STATUS_ACTION   => 'Needs confirmation',
        self::STATUS_VOID     => 'Cancelled',
    ];

    /** Statuses a later Stripe event may still change. Paid and refunded are final. */
    public function isSettled(): bool
    {
        return in_array($this->status, [self::STATUS_PAID, self::STATUS_REFUNDED], true);
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? ucfirst($this->status);
    }

    protected $guarded = ['id'];

    protected $casts = [
        'amount_cents'   => 'integer',
        'refunded_cents' => 'integer',
        'seats_before'   => 'integer',
        'seats_after'    => 'integer',
        'period_start'   => 'datetime',
        'period_end'     => 'datetime',
        'occurred_at'    => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(PlatformAdmin::class, 'recorded_by');
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? ucfirst(str_replace('_', ' ', $this->type));
    }

    public function amountLabel(): string
    {
        return Plan::money($this->amount_cents, $this->currency);
    }

    /** What actually stayed with KEMP: paid minus refunded. Nothing for any unpaid status. */
    public function netCents(): int
    {
        return $this->isSettled() ? $this->amount_cents - $this->refunded_cents : 0;
    }

    /**
     * For the company admin's own Billing page and the app.
     *
     * `status` keeps to paid / failed / refunded: app builds already on phones
     * show anything else as "Paid", so a cancelled or unconfirmed charge must
     * reach them as "failed". `state` carries the exact status for new builds.
     */
    public function toCustomerArray(): array
    {
        return [
            'date'         => $this->occurred_at?->toIso8601String(),
            'type'         => $this->type,
            'type_label'   => $this->typeLabel(),
            'amount'       => $this->amountLabel(),
            'status'       => $this->isSettled() ? $this->status : self::STATUS_FAILED,
            'state'        => $this->status,
            'status_label' => $this->statusLabel(),
            'invoice_url'  => $this->invoice_url,
        ];
    }
}
