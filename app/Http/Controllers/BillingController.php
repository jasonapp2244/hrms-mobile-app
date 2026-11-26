<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use App\Services\Billing;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * The company admin's Billing page in the web panel (`manage-billing`).
 *
 * Reachable while the company is held — it is the page a held admin is sent
 * to. Every button hands over to a Stripe-hosted page; nothing here takes a
 * card or decides that anything was paid (see App\Services\Billing).
 */
class BillingController extends Controller
{
    public function __construct(private Billing $billing) {}

    public function show(Request $request)
    {
        $company = $request->user()->company;

        return view('billing.show', [
            'company' => $company,
            'summary' => $this->billing->summary($company),
        ]);
    }

    public function subscribe(Request $request)
    {
        $data = $request->validate([
            'plan_id' => 'nullable|integer|exists:plans,id',
            'seats'   => 'required|integer|min:1|max:100000',
        ]);

        return $this->handOver(fn ($company) => $this->billing->checkoutUrl(
            $company,
            isset($data['plan_id']) ? Plan::find($data['plan_id']) : null,
            (int) $data['seats'],
            route('billing.show', ['paid' => 1]),
            route('billing.show'),
        ), $request);
    }

    /**
     * Add employees (or move plan): the confirm step, with what Stripe will
     * charge today for the rest of the paid year.
     */
    public function confirmChange(Request $request)
    {
        $data = $request->validate([
            'plan_id' => 'nullable|integer|exists:plans,id',
            'seats'   => 'required|integer|min:1|max:100000',
        ]);

        $company = $request->user()->company;
        $plan = isset($data['plan_id']) ? Plan::find($data['plan_id']) : null;

        try {
            $preview = $this->billing->previewChange($company, (int) $data['seats'], $plan);
        } catch (RuntimeException $e) {
            return redirect()->route('billing.show')->with('error', $e->getMessage());
        } catch (\Stripe\Exception\ApiErrorException $e) {
            report($e);

            return redirect()->route('billing.show')->with('error', 'Stripe could not be reached just now. Please try again in a minute.');
        }

        return view('billing.change', [
            'company' => $company->loadMissing('plan'),
            'preview' => $preview,
            'plan'    => $plan ?? $company->plan,
        ]);
    }

    public function change(Request $request)
    {
        $data = $request->validate([
            'plan_id' => 'nullable|integer|exists:plans,id',
            'seats'   => 'required|integer|min:1|max:100000',
        ]);

        $company = $request->user()->company;

        try {
            $result = $this->billing->changeSeats($company, (int) $data['seats'], isset($data['plan_id']) ? Plan::find($data['plan_id']) : null);
        } catch (RuntimeException $e) {
            return redirect()->route('billing.show')->with('error', $e->getMessage());
        } catch (\Stripe\Exception\ApiErrorException $e) {
            report($e);

            return redirect()->route('billing.show')->with('error', 'Stripe could not be reached just now. Please try again in a minute.');
        }

        \App\Models\ActivityLog::record(
            event: \App\Models\ActivityLog::SETTINGS_CHANGED,
            description: "Changed the subscription to {$data['seats']} employees" . ($result['paid'] ? '' : ' (waiting for payment)'),
        );

        if (! $result['paid']) {
            // No saved card, or the bank wants a check: Stripe's invoice page.
            return $result['invoice_url']
                ? redirect()->away($result['invoice_url'])
                : redirect()->route('billing.show')->with('error', 'The payment did not go through. Nothing was changed. Update your card under "Manage" and try again.');
        }

        return redirect()->route('billing.show')->with('success', "Done. Your plan now covers {$data['seats']} employees.");
    }

    public function pay(Request $request)
    {
        return $this->handOver(fn ($company) => $this->billing->openInvoiceUrl($company)
            ?? throw new RuntimeException('There is no unpaid invoice right now.'), $request);
    }

    public function portal(Request $request)
    {
        return $this->handOver(fn ($company) => $this->billing->portalUrl($company, route('billing.show')), $request);
    }

    /**
     * Everything the company holds, as CSV files in a ZIP — so a company that
     * leaves can take its records before the purge. On the Billing page, which
     * a held company's admin can still reach.
     */
    public function export(Request $request, \App\Services\CompanyExport $export)
    {
        $company = $request->user()->company;

        \App\Models\ActivityLog::record(
            event: \App\Models\ActivityLog::SETTINGS_CHANGED,
            description: 'Downloaded the full company data export',
        );

        return response()
            ->download($export->zip($company), 'kemp-export-' . \Illuminate\Support\Str::slug($company->name) . '-' . now()->format('Y-m-d') . '.zip')
            ->deleteFileAfterSend();
    }

    /**
     * Where Stripe sends a payer back to from the app. On a phone with KEMP
     * installed the verified app link opens the app instead; this page is the
     * fallback for a browser, and says the truth: the payment is being
     * confirmed, and the app refreshes on its own.
     */
    public function done()
    {
        return view('billing.done');
    }

    private function handOver(callable $url, Request $request)
    {
        try {
            return redirect()->away($url($request->user()->company));
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Stripe\Exception\ApiErrorException $e) {
            report($e);

            return back()->with('error', 'Stripe could not be reached just now. Please try again in a minute.');
        }
    }
}
