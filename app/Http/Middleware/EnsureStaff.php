<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The door to the admin dashboard: admin, HR, or a role the company built
 * for itself (SaaS).
 *
 * It used to be `role:admin|hr`, which turned a company's own "Payroll clerk"
 * away at the door whatever permissions it carried. What a staff role may do
 * inside is still decided route by route by `permission:` middleware; this
 * only decides who may come in.
 */
class EnsureStaff
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user instanceof \App\Models\User && $user->isStaff(), 403, 'User does not have the right roles.');

        return $next($request);
    }
}
