<?php

namespace App\Http\Middleware;

use App\Models\Company;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Let a company's people in only while the company is paid up.
 *
 * One check for the web panel and the API, reading `companies.status` and
 * nothing else — see App\Services\CompanyAccess for who writes it. Allowed are
 * `active` and `past_due` (the grace week after a failed renewal); everything
 * else is held.
 *
 * Held does not mean locked out of everything. Somebody who can pay must be
 * able to reach the page that takes the payment, and everybody must be able
 * to sign out — otherwise the block is a wall with the door on the wrong side.
 */
class EnsureCompanyActive
{
    /** Web routes reachable while the company is held. */
    protected array $allowedWeb = [
        'logout',
        'billing.*',
        'company.inactive',
        'profile.index',
        'profile.password',
    ];

    /** API routes reachable while held: who am I, the way out, and paying. */
    protected array $allowedApi = [
        'api.auth.me',
        'api.auth.logout',
        'api.auth.logout-all',
        'api.billing.*',
        'api.auth.panel-link',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        // On the API the token guard, not the session one: this runs in the api
        // group, before the route's own auth:sanctum, so the default guard
        // would see nobody and wave every held company through.
        $isApi = $request->is('api/*');
        $user = $isApi ? $request->user('sanctum') : $request->user();

        // No user (guest pages), or a user with no company: not this
        // middleware's question. Controller::companyId() refuses the latter.
        $company = $user instanceof \App\Models\User ? $user->company : null;

        if (! $company instanceof Company || $company->allowsAccess()) {
            return $next($request);
        }

        if ($request->routeIs(...($isApi ? $this->allowedApi : $this->allowedWeb))) {
            return $next($request);
        }

        $canPay = $user->can('manage-billing');

        if ($isApi || $request->expectsJson()) {
            return response()->json([
                'ok'      => false,
                'error'   => 'company_inactive',
                // Readable on its own, so an app built before this code existed
                // still shows the person something true.
                'message' => __($canPay ? 'api.company_inactive_payer' : 'api.company_inactive'),
                'status'  => $company->status,
                'can_pay' => $canPay,
            ], 403);
        }

        return $canPay
            ? redirect()->route('billing.show')
            : redirect()->route('company.inactive');
    }
}
