<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Office;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * The security trail (A1.8).
 *
 * Read-only by construction — the model refuses updates and deletes — so there
 * is no store, update or destroy here and there never should be.
 *
 * Gated on manage-settings, which is admin-only. HR can see attendance and
 * leave; who tried to sign in as whom is a different question and belongs with
 * whoever owns the accounts.
 */
class ActivityLogController extends Controller
{
    public function index(Request $request)
    {
        $companyId = $this->companyId();

        $logs = ActivityLog::with('user')
            // This company's events only. A failed sign-in against an address
            // that matches no account has no company — it could be aimed at
            // any customer — so those rows belong to the platform owner's
            // security log, not to every company's admin. A failed sign-in
            // against one of *this* company's accounts carries its company_id
            // and still shows here.
            ->where('company_id', $companyId)
            ->when($request->filled('event'), fn ($q) => $q->where('event', $request->event))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->user_id))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->from))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->to))
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w
                ->where('actor_label', 'like', '%' . $request->q . '%')
                ->orWhere('ip_address', 'like', '%' . $request->q . '%')))
            ->latest('created_at')
            ->paginate($this->perPage('activity_logs'))
            ->withQueryString();

        return view('activity.index', [
            'logs'   => $logs,
            'users'  => User::where('company_id', $companyId)->orderBy('name')->get(),
            'events' => ActivityLog::EVENTS,
        ]);
    }
}
