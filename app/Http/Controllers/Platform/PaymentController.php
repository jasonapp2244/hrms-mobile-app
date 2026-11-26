<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\CompanyPayment;
use App\Models\Plan;
use App\Services\BillingNotifier;
use App\Services\CompanyAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Every payment, and who owes, renews or never paid — for the platform owner.
 *
 * Tabs:
 *  - payments  every Stripe invoice and manual payment, filtered, with CSV
 *  - overdue   companies whose renewal failed: how much, since when, days left
 *  - renewals  companies renewing in the next 30/60/90 days and what will come in
 *  - unpaid    sign-ups that never paid, and when they are removed
 *
 * Read-only except "Record manual payment" (money paid outside Stripe), which
 * goes through CompanyAccess when it extends the paid date, like every other
 * status change.
 */
class PaymentController extends Controller
{
    public const MANUAL_METHODS = ['Bank transfer', 'Cash', 'Cheque', 'Dealer', 'Other'];

    public function index(Request $request)
    {
        $tab = in_array($request->query('tab'), ['payments', 'overdue', 'renewals', 'unpaid'], true)
            ? $request->query('tab')
            : 'payments';

        $view = [
            'tab'      => $tab,
            'tiles'    => $this->tiles(),
            'counts'   => [
                'overdue'  => Company::where('status', Company::STATUS_PAST_DUE)->count(),
                'renewals' => $this->renewing(30)->count(),
                'unpaid'   => Company::where('status', Company::STATUS_PENDING)->count(),
            ],
        ];

        return view('platform.payments.index', $view + match ($tab) {
            'payments' => [
                'payments' => $this->filtered($request)->with('recorder')->latest('occurred_at')->paginate(50)->withQueryString(),
                'types'    => CompanyPayment::TYPES,
                'statuses' => CompanyPayment::STATUSES,
            ],
            'overdue'  => ['companies' => $this->overdue()],
            'renewals' => [
                'days'      => $days = in_array((int) $request->query('days'), [30, 60, 90], true) ? (int) $request->query('days') : 30,
                'companies' => $this->renewing($days)->with(['plan', 'owner'])->orderBy('paid_until')->get(),
            ],
            'unpaid'   => [
                'companies' => Company::where('status', Company::STATUS_PENDING)->with('owner')->orderBy('created_at')->get(),
                'keepDays'  => (int) config('billing.unpaid_signup_days'),
            ],
        });
    }

    /** The filtered payments list as CSV — for the accountant. */
    public function export(Request $request): StreamedResponse
    {
        $rows = $this->filtered($request)->with('recorder')->latest('occurred_at');

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Date', 'Company', 'Type', 'Status', 'Amount', 'Refunded', 'Currency', 'Plan', 'Employees before', 'Employees after', 'Period start', 'Period end', 'Method', 'Note', 'Recorded by', 'Stripe invoice', 'Invoice link', 'Failure reason']);

            $rows->chunk(500, function ($chunk) use ($out) {
                foreach ($chunk as $p) {
                    fputcsv($out, array_map(fn ($v) => $this->csvSafe($v), [
                        $p->occurred_at?->format('Y-m-d H:i'),
                        $p->company_name,
                        $p->typeLabel(),
                        $p->status,
                        number_format($p->amount_cents / 100, 2, '.', ''),
                        number_format($p->refunded_cents / 100, 2, '.', ''),
                        $p->currency,
                        $p->plan_name,
                        $p->seats_before,
                        $p->seats_after,
                        $p->period_start?->format('Y-m-d'),
                        $p->period_end?->format('Y-m-d'),
                        $p->method,
                        $p->note,
                        $p->recorder?->email,
                        $p->stripe_invoice_id,
                        $p->invoice_url,
                        $p->failure_reason,
                    ]));
                }
            });

            fclose($out);
        }, 'kemp-payments-' . now()->format('Y-m-d') . '.csv', ['Content-Type' => 'text/csv']);
    }

    /** Money paid outside Stripe: bank transfer, cash, a dealer. */
    public function storeManual(Request $request, Company $company, CompanyAccess $access, BillingNotifier $notifier)
    {
        $data = $request->validate([
            'amount'       => 'required|numeric|min:0.01|max:1000000',
            'paid_on'      => 'required|date|before_or_equal:today',
            'method'       => ['required', Rule::in(self::MANUAL_METHODS)],
            'note'         => 'nullable|string|max:500',
            'seats'        => 'nullable|integer|min:1|max:100000',
            'extend_until' => 'nullable|date|after:today',
        ]);

        $admin = $request->user('platform');
        $company->loadMissing('plan');

        $payment = CompanyPayment::create([
            'company_id'   => $company->id,
            'company_name' => $company->name,
            'plan_id'      => $company->plan_id,
            'plan_name'    => $company->plan?->name ?? ($company->hasCustomDeal() ? 'Custom plan' : null),
            'type'         => CompanyPayment::TYPE_MANUAL,
            'status'       => CompanyPayment::STATUS_PAID,
            'amount_cents' => (int) round(((float) $data['amount']) * 100),
            'currency'     => $company->plan?->currency ?? 'USD',
            'seats_before' => $company->seats,
            'seats_after'  => $data['seats'] ?? $company->seats,
            'period_end'   => isset($data['extend_until']) ? Carbon::parse($data['extend_until'])->endOfDay() : null,
            'method'       => $data['method'],
            'note'         => $data['note'] ?? null,
            'recorded_by'  => $admin->id,
            'occurred_at'  => Carbon::parse($data['paid_on'])->setTimeFrom(now()),
        ]);

        if (isset($data['seats'])) {
            $company->forceFill(['seats' => (int) $data['seats']])->save();
        }

        if (isset($data['extend_until'])) {
            $access->markPaid($company, Carbon::parse($data['extend_until'])->endOfDay(), Company::BILLING_STRIPE, [
                'amount' => $payment->amountLabel(),
            ]);
        }

        ActivityLog::record(
            event: ActivityLog::SETTINGS_CHANGED,
            description: "Platform owner recorded a manual payment of {$payment->amountLabel()} ({$payment->method})"
                . (isset($data['seats']) ? ", {$data['seats']} employees" : '')
                . (isset($data['extend_until']) ? ', paid until ' . Carbon::parse($data['extend_until'])->format('M j, Y') : ''),
            subject: $company,
            actorLabel: 'KEMP platform: ' . $admin->email,
            companyId: $company->id,
        );

        $notifier->manualPayment($company, $payment, $admin->email);

        return back()->with('success', "Manual payment of {$payment->amountLabel()} recorded.");
    }

    /**
     * Money tiles. Net = paid minus refunded; failed attempts are counted
     * separately, never as income.
     *
     * @return array<string, string|int>
     */
    private function tiles(): array
    {
        $net = fn (Builder $q) => (int) $q->whereIn('status', [CompanyPayment::STATUS_PAID, CompanyPayment::STATUS_REFUNDED])
            ->selectRaw('COALESCE(SUM(amount_cents - refunded_cents), 0) as n')->value('n');

        return [
            'month'    => Plan::money($net(CompanyPayment::where('occurred_at', '>=', now()->startOfMonth()))),
            'year'     => Plan::money($net(CompanyPayment::where('occurred_at', '>=', now()->startOfYear()))),
            'failed'   => CompanyPayment::where('status', CompanyPayment::STATUS_FAILED)->where('occurred_at', '>=', now()->subDays(30))->count(),
            'refunded' => Plan::money((int) CompanyPayment::where('refunded_cents', '>', 0)->where('occurred_at', '>=', now()->startOfYear())->sum('refunded_cents')),
        ];
    }

    private function filtered(Request $request): Builder
    {
        $request->validate([
            'type'   => ['nullable', Rule::in(array_keys(CompanyPayment::TYPES))],
            'status' => ['nullable', Rule::in(CompanyPayment::STATUSES)],
            'from'   => 'nullable|date',
            'to'     => 'nullable|date',
            'company'=> 'nullable|integer',
            'q'      => 'nullable|string|max:100',
        ]);

        return CompanyPayment::query()
            ->when($request->filled('company'), fn ($q) => $q->where('company_id', (int) $request->company))
            ->when($request->filled('q'), fn ($q) => $q->where('company_name', 'like', '%' . $request->q . '%'))
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->type))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('from'), fn ($q) => $q->where('occurred_at', '>=', Carbon::parse($request->from)->startOfDay()))
            ->when($request->filled('to'), fn ($q) => $q->where('occurred_at', '<=', Carbon::parse($request->to)->endOfDay()));
    }

    /** Past-due companies with what they owe (their latest failed invoice). */
    private function overdue()
    {
        $grace = (int) config('billing.grace_days');

        return Company::where('status', Company::STATUS_PAST_DUE)->with(['plan', 'owner'])->orderBy('past_due_since')->get()
            ->map(function (Company $c) use ($grace) {
                $failed = $c->payments()->whereIn('status', [CompanyPayment::STATUS_FAILED, CompanyPayment::STATUS_ACTION])->latest('occurred_at')->first();
                $c->setAttribute('owed', $failed?->amountLabel());
                $c->setAttribute('owed_invoice', $failed?->invoice_url);
                $c->setAttribute('days_left', $c->past_due_since
                    ? max(0, $grace - (int) floor($c->past_due_since->diffInDays(now())))
                    : null);

                return $c;
            });
    }

    /** Paying companies whose paid year ends within $days. */
    private function renewing(int $days): Builder
    {
        return Company::where('billing_mode', Company::BILLING_STRIPE)
            ->whereIn('status', [Company::STATUS_ACTIVE, Company::STATUS_PAST_DUE])
            ->whereBetween('paid_until', [now(), now()->addDays($days)]);
    }

    /** A spreadsheet must not run a cell that starts like a formula. */
    private function csvSafe(mixed $value): mixed
    {
        return is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)
            ? "'" . $value
            : $value;
    }
}
