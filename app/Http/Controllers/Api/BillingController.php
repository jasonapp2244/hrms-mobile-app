<?php

namespace App\Http\Controllers\Api;

use App\Models\Plan;
use App\Services\Billing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Billing from the app (company admins only, `manage-billing`).
 *
 * The app never takes a card. Each POST returns a Stripe-hosted URL that the
 * app opens in the phone's browser sheet; when the payment is done Stripe
 * sends the payer to `/app/billing/done`, which the phone opens back in the
 * app, and the app re-reads `/auth/me`. The company is marked paid by Stripe's
 * webhook, not by that return trip.
 *
 * Reachable while the company is held — a held admin is exactly who needs it.
 */
class BillingController extends ApiController
{
    public function __construct(private Billing $billing) {}

    public function show(Request $request): JsonResponse
    {
        return $this->ok(['billing' => $this->billing->summary($request->user()->company)]);
    }

    public function checkout(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => 'nullable|integer|exists:plans,id',
            'seats'   => 'required|integer|min:1|max:100000',
        ]);

        return $this->url(fn ($company) => $this->billing->checkoutUrl(
            $company,
            isset($data['plan_id']) ? Plan::find($data['plan_id']) : null,
            (int) $data['seats'],
            route('billing.done', ['result' => 'paid']),
            route('billing.done', ['result' => 'cancelled']),
        ), $request);
    }

    /** What adding employees (or moving plan) would charge today. */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => 'nullable|integer|exists:plans,id',
            'seats'   => 'required|integer|min:1|max:100000',
        ]);

        return $this->attempt(fn ($company) => ['preview' => $this->billing->previewChange(
            $company,
            (int) $data['seats'],
            isset($data['plan_id']) ? Plan::find($data['plan_id']) : null,
        )], $request);
    }

    /**
     * Add employees / move plan. `paid: true` means done: the limit is
     * already raised. Otherwise `url` is Stripe's page to finish paying; the
     * change applies once it is paid.
     */
    public function seats(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => 'nullable|integer|exists:plans,id',
            'seats'   => 'required|integer|min:1|max:100000',
        ]);

        return $this->attempt(function ($company) use ($data) {
            $result = $this->billing->changeSeats($company, (int) $data['seats'], isset($data['plan_id']) ? Plan::find($data['plan_id']) : null);

            if (! $result['paid'] && ! $result['invoice_url']) {
                throw new RuntimeException(__('api.billing_seats_failed'));
            }

            return ['paid' => $result['paid'], 'url' => $result['invoice_url'], 'billing' => $this->billing->summary($company->fresh())];
        }, $request);
    }

    public function pay(Request $request): JsonResponse
    {
        return $this->url(fn ($company) => $this->billing->openInvoiceUrl($company)
            ?? throw new RuntimeException(__('api.billing_nothing_to_pay')), $request);
    }

    public function portal(Request $request): JsonResponse
    {
        return $this->url(fn ($company) => $this->billing->portalUrl(
            $company,
            route('billing.done', ['result' => 'portal']),
        ), $request);
    }

    private function url(callable $make, Request $request): JsonResponse
    {
        return $this->attempt(fn ($company) => ['url' => $make($company)], $request);
    }

    private function attempt(callable $make, Request $request): JsonResponse
    {
        try {
            return $this->ok($make($request->user()->company));
        } catch (RuntimeException $e) {
            return $this->fail('billing_unavailable', $e->getMessage(), 409);
        } catch (\Stripe\Exception\ApiErrorException $e) {
            report($e);

            return $this->fail('billing_unavailable', __('api.billing_stripe_down'), 503);
        }
    }
}
