<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * The platform owner's "view as company" is read-only (SaaS).
 *
 * While the session carries `platform.view_as`, the company panel is open as
 * that company's admin, but nothing can be changed: every request that is not
 * a plain read is refused, and so are the few reads that change something
 * (opening a notification marks it read) or carry the company's data away
 * (the full export). The platform session must still be alive — sign out of
 * /platform and the view ends with it.
 */
class EnforceViewAsReadOnly
{
    public const KEY = 'platform.view_as';

    /** Reads that are not harmless. */
    protected array $blockedReads = [
        'notifications.show',
        'billing.export',
        'billing.subscribe',
        'billing.pay',
        'billing.portal',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $viewAs = $request->session()->get(self::KEY);

        if (! $viewAs) {
            return $next($request);
        }

        // The platform owner signed out (or the session expired) mid-view.
        if (! Auth::guard('platform')->check()) {
            $request->session()->forget(self::KEY);
            Auth::guard('web')->logout();

            return redirect()->route('platform.login');
        }

        if ($request->routeIs('platform.*')) {
            return $next($request);
        }

        $isRead = in_array($request->method(), ['GET', 'HEAD'], true);

        if (! $isRead || $request->routeIs(...$this->blockedReads)) {
            abort(403, 'Read-only view: the platform owner cannot change a company\'s data from here.');
        }

        View::share('viewingAs', $viewAs);

        return $next($request);
    }
}
