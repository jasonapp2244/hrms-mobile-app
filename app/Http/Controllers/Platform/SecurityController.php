<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\CrashReport;

/**
 * The rows no single company owns: sign-in attempts against addresses that
 * match no account, lockouts on them, and app crashes from before sign-in.
 * Company admins stopped seeing these when the platform became multi-company
 * (they could come from any customer's staff, or from nobody's).
 */
class SecurityController extends Controller
{
    public function index()
    {
        return view('platform.security.index', [
            'events'  => ActivityLog::whereNull('company_id')
                ->whereIn('event', [ActivityLog::LOGIN_FAILED, ActivityLog::LOCKOUT])
                ->latest('created_at')->paginate(50),
            'crashes' => CrashReport::whereNull('company_id')
                ->latest('occurred_at')->limit(20)->get(),
        ]);
    }
}
