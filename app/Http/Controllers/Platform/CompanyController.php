<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Services\CompanyAccess;
use App\Services\CompanyProvisioner;
use App\Support\Timezones;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * The platform owner's view of every customer company.
 *
 * Status changes go through CompanyAccess, never straight to the column, so
 * the panel, Stripe and the daily sweep cannot disagree about who is paid.
 */
class CompanyController extends Controller
{
    public function __construct(private CompanyAccess $access) {}

    public function index(Request $request)
    {
        $companies = Company::query()
            ->withCount([
                'employees',
                'employees as active_employees_count' => fn ($q) => $q->where('status', 'active'),
            ])
            ->with('plan')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->query('billing') === Company::BILLING_COMPLIMENTARY, fn ($q) => $q->where('billing_mode', Company::BILLING_COMPLIMENTARY))
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'like', '%' . $request->q . '%')
                ->orWhere('email', 'like', '%' . $request->q . '%')))
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        // Last sign-in per company, from the audit trail every sign-in writes.
        $lastSeen = ActivityLog::whereIn('company_id', $companies->pluck('id'))
            ->where('event', ActivityLog::LOGIN)
            ->selectRaw('company_id, MAX(created_at) as seen')
            ->groupBy('company_id')
            ->pluck('seen', 'company_id');

        return view('platform.companies.index', [
            'companies' => $companies,
            'lastSeen'  => $lastSeen,
            'counts'    => Company::selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status'),
            'complimentaryCount' => Company::where('billing_mode', Company::BILLING_COMPLIMENTARY)->count(),
            'statuses'  => Company::STATUSES,
            'revenue'   => $this->revenue(),
        ]);
    }

    /**
     * The headline numbers. An estimate from the yearly price and the
     * companies paying through Stripe — Stripe's own dashboard is the
     * accounting record (refunds, tax, discounts are only there).
     *
     * @return array<string, mixed>
     */
    private function revenue(): array
    {
        $paying = Company::where('billing_mode', Company::BILLING_STRIPE)
            ->whereIn('status', [Company::STATUS_ACTIVE, Company::STATUS_PAST_DUE]);

        // Yearly recurring revenue: what each paying company's subscription
        // bills a year — its employees × the per-employee price it pays.
        // Companies still on the old flat price have no seat count and are
        // counted, not guessed at.
        $arr = (int) (clone $paying)->whereNotNull('seats')->whereNotNull('seat_price_cents')
            ->selectRaw('COALESCE(SUM(seats * seat_price_cents), 0) as n')->value('n');

        $collected = (int) \App\Models\CompanyPayment::whereIn('status', ['paid', 'refunded'])
            ->where('occurred_at', '>=', now()->startOfYear())
            ->selectRaw('COALESCE(SUM(amount_cents - refunded_cents), 0) as n')->value('n');

        return [
            'paying'        => (clone $paying)->count(),
            'legacy'        => (clone $paying)->whereNull('seats')->count(),
            'past_due'      => Company::where('status', Company::STATUS_PAST_DUE)->count(),
            'complimentary' => Company::where('billing_mode', Company::BILLING_COMPLIMENTARY)->allowed()->count(),
            'renewing_30'   => (clone $paying)->whereBetween('paid_until', [now(), now()->addDays(30)])->count(),
            'new_30'        => Company::where('created_at', '>=', now()->subDays(30))->count(),
            'arr'           => \App\Models\Plan::money($arr),
            'collected'     => \App\Models\Plan::money($collected),
        ];
    }

    public function create()
    {
        return view('platform.companies.create', ['timezones' => Timezones::grouped()]);
    }

    public function store(Request $request, CompanyProvisioner $provisioner)
    {
        $data = $request->validate([
            'company_name'  => 'required|string|max:255',
            'timezone'      => ['required', 'string', fn ($a, $v, $fail) => Timezones::isUs($v) || $fail('Pick a US timezone.')],
            'owner_name'    => 'required|string|max:255',
            'owner_email'   => 'required|email|max:255|unique:users,email',
            'owner_password'=> 'required|string|min:10',
            'access'        => 'required|in:pending,complimentary',
            'paid_until'    => 'nullable|date|after:today',
        ]);

        $owner = $provisioner->create(
            ['name' => $data['company_name'], 'timezone' => $data['timezone']],
            ['name' => $data['owner_name'], 'email' => $data['owner_email'], 'password' => $data['owner_password']],
            $data['access'] === 'pending' ? Company::STATUS_PENDING : Company::STATUS_ACTIVE,
        );

        $company = $owner->company;

        if ($data['access'] === 'complimentary') {
            $this->access->grantComplimentary($company, ($data['paid_until'] ?? null) ? Carbon::parse($data['paid_until'])->endOfDay() : null);
        }

        return redirect()->route('platform.companies.show', $company)
            ->with('success', "Company created. The owner signs in as {$owner->email}.");
    }

    public function show(Company $company)
    {
        $company->loadCount(['employees', 'offices']);

        return view('platform.companies.show', [
            'company' => $company,
            'owner'   => $company->owner,
            'admins'  => User::role('admin')->where('company_id', $company->id)->get(),
            'history' => ActivityLog::where('company_id', $company->id)
                ->where('event', ActivityLog::COMPANY_STATUS_CHANGED)
                ->latest('created_at')->limit(20)->get(),
            'users'   => User::where('company_id', $company->id)->count(),
            'active'  => Employee::where('company_id', $company->id)->where('status', 'active')->count(),
            'modules' => config('modules.modules'),
            'plans'   => \App\Models\Plan::orderBy('sort')->orderBy('max_employees')->get(),
            'payments' => $company->payments()->with('recorder')->latest('occurred_at')->limit(50)->get(),
            'paidTotal' => \App\Models\Plan::money((int) $company->payments()->whereIn('status', ['paid', 'refunded'])
                ->selectRaw('COALESCE(SUM(amount_cents - refunded_cents), 0) as n')->value('n')),
            'dealHistory' => ActivityLog::where('company_id', $company->id)
                ->where('event', ActivityLog::SETTINGS_CHANGED)
                ->where('description', 'like', 'Platform owner%')
                ->latest('created_at')->limit(20)->get(),
            'methods' => PaymentController::MANUAL_METHODS,
        ]);
    }

    /**
     * Open the company's panel read-only, as its owner (or first active admin).
     * Recorded on the company's own activity log, so the customer can see the
     * platform owner looked. Ended with viewAsStop() or by signing out here.
     */
    public function viewAs(Request $request, Company $company)
    {
        $as = ($company->owner && $company->owner->is_active !== false ? $company->owner : null)
            ?? User::role('admin')->where('company_id', $company->id)->where('is_active', true)->first();

        if (! $as) {
            return back()->with('error', 'This company has no active administrator to view as.');
        }

        $platformAdmin = $request->user('platform');

        $request->session()->put(\App\Http\Middleware\EnforceViewAsReadOnly::KEY, [
            'platform_admin' => $platformAdmin->email,
            'company_id'     => $company->id,
            'company'        => $company->name,
            'as'             => $as->email,
        ]);

        \Illuminate\Support\Facades\Auth::guard('web')->login($as);

        ActivityLog::record(
            event: ActivityLog::LOGIN,
            description: "Platform owner {$platformAdmin->email} opened a read-only view of the panel as {$as->email}",
            actor: $as,
            actorLabel: 'KEMP platform: ' . $platformAdmin->email,
            companyId: $company->id,
        );

        return redirect()->route('dashboard');
    }

    public function viewAsStop(Request $request)
    {
        $viewAs = $request->session()->get(\App\Http\Middleware\EnforceViewAsReadOnly::KEY);

        // Sign the company account out while the flag is still set, so the
        // audit listener does not record it as the customer signing out.
        \Illuminate\Support\Facades\Auth::guard('web')->logout();
        $request->session()->forget(\App\Http\Middleware\EnforceViewAsReadOnly::KEY);

        return $viewAs
            ? redirect()->route('platform.companies.show', $viewAs['company_id'])
            : redirect()->route('platform.companies.index');
    }

    public function complimentary(Request $request, Company $company)
    {
        $data = $request->validate(['paid_until' => 'nullable|date|after:today']);

        $this->access->grantComplimentary(
            $company,
            ($data['paid_until'] ?? null) ? Carbon::parse($data['paid_until'])->endOfDay() : null,
        );

        return back()->with('success', 'Complimentary access granted.');
    }

    public function suspend(Request $request, Company $company)
    {
        $data = $request->validate(['reason' => 'required|string|max:255']);

        $this->access->suspend($company, $data['reason']);

        return back()->with('success', 'Company suspended. Its staff are signed out of everything but the billing page.');
    }

    public function reactivate(Company $company)
    {
        $this->access->reactivate($company);

        return back()->with('success', 'Company reactivated.');
    }

    /**
     * A deal for this one company: its own price per employee and/or its own
     * employee limit (a dealer, a big customer, more than the biggest plan).
     * Applies to its next purchase or change; a running subscription keeps
     * its price until then. Empty fields remove that part of the deal.
     */
    public function deal(Request $request, Company $company, \App\Services\PlanPricing $pricing)
    {
        $data = $request->validate([
            'plan_id'              => 'nullable|exists:plans,id',
            'custom_price'         => 'nullable|numeric|min:0.5|max:100000',
            'custom_max_employees' => 'nullable|integer|min:1|max:100000',
        ]);

        $describe = fn (Company $c) => trim(
            ($c->custom_price_cents !== null ? \App\Models\Plan::money($c->custom_price_cents) . '/employee/year' : 'plan price')
            . ', ' . ($c->custom_max_employees !== null ? "up to {$c->custom_max_employees} employees" : 'plan limit')
            . ($c->plan ? ", plan {$c->plan->name}" : '')
        );

        $company->loadMissing('plan');
        $before = $describe($company);

        $price = isset($data['custom_price']) ? (int) round(((float) $data['custom_price']) * 100) : null;
        $repriced = $price !== $company->custom_price_cents;

        $company->forceFill([
            'plan_id'              => $data['plan_id'] ?? $company->plan_id,
            'custom_price_cents'   => $price,
            'custom_max_employees' => $data['custom_max_employees'] ?? null,
        ])->save();

        if ($repriced) {
            $pricing->dealRepriced($company);
        }

        $company->load('plan');
        $after = $describe($company);

        if ($before !== $after) {
            ActivityLog::record(
                event: ActivityLog::SETTINGS_CHANGED,
                description: "Platform owner set the company's deal: {$before} → {$after}",
                subject: $company,
                actorLabel: 'KEMP platform: ' . $request->user('platform')->email,
                companyId: $company->id,
            );
        }

        return back()->with('success', 'Deal saved. It applies to the next purchase or change of employees by this company.');
    }

    public function modules(Request $request, Company $company)
    {
        $data = $request->validate([
            'modules'   => 'array',
            'modules.*' => ['string', Rule::in(array_keys(config('modules.modules')))],
        ]);

        $on = $data['modules'] ?? [];
        $off = array_values(array_diff(array_keys(config('modules.modules')), $on));

        $settings = $company->settings ?? [];
        $settings['modules_off'] = $off;
        $company->forceFill(['settings' => $settings])->save();

        ActivityLog::record(
            event: ActivityLog::SETTINGS_CHANGED,
            description: 'Platform owner set modules: ' . ($off ? 'off — ' . implode(', ', $off) : 'all on'),
            subject: $company,
            companyId: $company->id,
        );

        return back()->with('success', 'Modules saved. The change reaches the panel and the app immediately.');
    }
}
