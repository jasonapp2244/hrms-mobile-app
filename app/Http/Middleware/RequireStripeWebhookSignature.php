<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Cashier\Http\Middleware\VerifyWebhookSignature;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every Stripe webhook must carry a valid signature — always.
 *
 * Cashier's controller only checks the signature *when* STRIPE_WEBHOOK_SECRET
 * is set; with it empty it accepts anything. Since a webhook is what marks a
 * company paid, an empty secret would let anyone who found the URL post a fake
 * "invoice.paid" and switch a company on for free. So: no secret, no
 * webhooks (503, so Stripe keeps retrying until it is configured); a secret,
 * and Cashier's own check runs (403 on a bad or missing signature).
 */
class RequireStripeWebhookSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! filled(config('cashier.webhook.secret'))) {
            report(new \RuntimeException('Stripe webhook refused: STRIPE_WEBHOOK_SECRET is not set.'));

            return response('Webhook signing secret is not configured.', 503);
        }

        return app(VerifyWebhookSignature::class)->handle($request, $next);
    }
}
