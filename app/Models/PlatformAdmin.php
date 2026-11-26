<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * The platform owner's staff — the people who run KEMP itself, above every
 * customer company.
 *
 * A separate table and a separate guard (`platform`) rather than a role on
 * `users`, on purpose: a `users` row always belongs to one company, every
 * screen behind the `web` guard is scoped to that company, and a super-admin
 * role there would be one forgotten `where('company_id')` away from either
 * seeing nothing or seeing everything by accident. Here the two worlds cannot
 * be confused: a platform session cannot open a company screen and a company
 * session cannot open a platform one.
 *
 * A second factor is mandatory — this account can suspend any customer.
 */
class PlatformAdmin extends Authenticatable
{
    use Notifiable;

    protected $fillable = ['name', 'email', 'password'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret'];

    protected $casts = [
        'password'                => 'hashed',
        'two_factor_secret'       => 'encrypted',
        'two_factor_confirmed_at' => 'datetime',
        'last_login_at'           => 'datetime',
    ];

    public function hasTwoFactor(): bool
    {
        return $this->two_factor_secret !== null && $this->two_factor_confirmed_at !== null;
    }
}
