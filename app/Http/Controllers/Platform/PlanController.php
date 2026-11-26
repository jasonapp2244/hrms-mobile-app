<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\Plan;
use App\Services\PlanPricing;
use Illuminate\Http\Request;

/**
 * The platform owner's plans: name, yearly price per employee, employee
 * limit. Changing a price never needs a deploy — the next purchase uses it.
 *
 * Plans are retired, never deleted: companies and past payments point at
 * them. A retired plan is no longer offered; companies already on it keep it.
 */
class PlanController extends Controller
{
    public function __construct(private PlanPricing $pricing) {}

    public function index()
    {
        $plans = Plan::query()
            ->withCount(['companies as paying_count' => fn ($q) => $q->whereIn('status', [Company::STATUS_ACTIVE, Company::STATUS_PAST_DUE])])
            ->orderByDesc('is_active')->orderBy('sort')->orderBy('max_employees')
            ->get();

        return view('platform.plans.index', [
            'plans'   => $plans,
            'history' => ActivityLog::where('subject_type', Plan::class)->latest('created_at')->limit(30)->get(),
        ]);
    }

    public function create()
    {
        return view('platform.plans.form', ['plan' => new Plan(['currency' => 'USD', 'is_active' => true])]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $plan = Plan::create($data);

        $this->log($plan, $request, "Created plan {$plan->name}: {$plan->priceLabel()} per employee per year, up to {$plan->max_employees} employees");

        return redirect()->route('platform.plans.index')->with('success', "Plan {$plan->name} created. It is offered to companies straight away.");
    }

    public function edit(Plan $plan)
    {
        return view('platform.plans.form', ['plan' => $plan]);
    }

    public function update(Request $request, Plan $plan)
    {
        $data = $this->validated($request);
        $before = "{$plan->name}, {$plan->priceLabel()}, up to {$plan->max_employees}" . ($plan->is_active ? '' : ', retired');
        $repriced = (int) $data['price_cents'] !== $plan->price_cents || $data['currency'] !== $plan->currency;

        $plan->update($data);

        if ($repriced) {
            $this->pricing->planRepriced($plan);
        }

        $after = "{$plan->name}, {$plan->priceLabel()}, up to {$plan->max_employees}" . ($plan->is_active ? '' : ', retired');

        if ($before !== $after) {
            $this->log($plan, $request, "Plan changed: {$before} → {$after}");
        }

        return redirect()->route('platform.plans.index')->with('success', $repriced
            ? "Plan {$plan->name} saved. New subscriptions pay the new price; companies already on it keep their price until they change plan."
            : "Plan {$plan->name} saved.");
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name'          => 'required|string|max:60',
            // Stripe's smallest charge is $0.50.
            'price'         => 'required|numeric|min:0.5|max:100000',
            'currency'      => 'required|string|size:3|in:USD',
            'max_employees' => 'required|integer|min:1|max:100000',
            'sort'          => 'nullable|integer|min:0|max:1000',
            'is_active'     => 'nullable|boolean',
        ]);

        return [
            'name'          => $data['name'],
            'price_cents'   => (int) round(((float) $data['price']) * 100),
            'currency'      => strtoupper($data['currency']),
            'max_employees' => (int) $data['max_employees'],
            'sort'          => (int) ($data['sort'] ?? 0),
            'is_active'     => $request->boolean('is_active'),
        ];
    }

    private function log(Plan $plan, Request $request, string $what): void
    {
        ActivityLog::record(
            event: ActivityLog::SETTINGS_CHANGED,
            description: $what,
            subject: $plan,
            actorLabel: 'KEMP platform: ' . $request->user('platform')->email,
        );
    }
}
