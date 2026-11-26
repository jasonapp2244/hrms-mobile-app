<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Close a module's routes when the platform owner has switched it off for
 * the signed-in user's company. Used as `module:leave`.
 *
 * Permission-gated routes already close through User::hasPermissionTo; this
 * covers the self-service ones that need no permission — an employee asking
 * for leave, viewing their own roster.
 */
class EnsureModuleEnabled
{
    public function handle(Request $request, Closure $next, string $module): Response
    {
        $company = $request->user()?->company;

        if (! $company || $company->moduleEnabled($module)) {
            return $next($request);
        }

        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json([
                'ok'      => false,
                'error'   => 'module_disabled',
                'message' => __('api.module_disabled'),
                'module'  => $module,
            ], 403);
        }

        abort(403, 'This feature is not enabled for your company.');
    }
}
