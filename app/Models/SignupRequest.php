<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A sign-up waiting for its email code. See App\Services\Signup. */
class SignupRequest extends Model
{
    protected $fillable = ['token', 'email', 'payload', 'code_hash', 'attempts', 'expires_at'];

    protected $hidden = ['payload', 'code_hash'];

    protected $casts = [
        'payload'    => 'encrypted:array',
        'expires_at' => 'datetime',
    ];
}
