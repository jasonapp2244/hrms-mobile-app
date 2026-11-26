<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A yearly plan, priced per employee, with an employee limit.
 *
 * Edited by the platform owner (Platform\PlanController). The Stripe price is
 * created on first use and replaced when the price changes — Stripe prices
 * cannot be edited — see App\Services\PlanPricing.
 */
class Plan extends Model
{
    protected $fillable = ['name', 'price_cents', 'currency', 'max_employees', 'is_active', 'sort'];

    protected $casts = [
        'price_cents'   => 'integer',
        'max_employees' => 'integer',
        'is_active'     => 'boolean',
        'sort'          => 'integer',
    ];

    public function companies(): HasMany
    {
        return $this->hasMany(Company::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true)->orderBy('sort')->orderBy('max_employees');
    }

    /** "$8.00" */
    public function priceLabel(): string
    {
        return self::money($this->price_cents, $this->currency);
    }

    /** The next bigger active plan, for "Move to …" when this one is full. */
    public function next(): ?self
    {
        return static::active()
            ->where('max_employees', '>', $this->max_employees)
            ->where('id', '!=', $this->id)
            ->first();
    }

    /** @return array<string, mixed> */
    public function toBillingArray(): array
    {
        return [
            'id'            => $this->id,
            'name'          => $this->name,
            'price_cents'   => $this->price_cents,
            'currency'      => $this->currency,
            'max_employees' => $this->max_employees,
            'display'       => $this->priceLabel(),
        ];
    }

    /** One money format for the panel, the API and the emails. */
    public static function money(int $cents, string $currency = 'USD'): string
    {
        $currency = strtoupper($currency);
        $sign = $cents < 0 ? '-' : '';

        return $sign . ($currency === 'USD' ? '$' : $currency . ' ') . number_format(abs($cents) / 100, 2);
    }
}
