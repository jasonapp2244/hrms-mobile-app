<?php

namespace Tests\Feature\Saas;

use App\Services\StripeGateway;

/**
 * Stripe, as far as plans and seats need it, without the network. Records
 * every call so a test can say what would have been sent.
 */
class FakeStripeGateway extends StripeGateway
{
    /** @var list<array<string, mixed>> */
    public array $created = [];

    /** @var list<string> */
    public array $archived = [];

    /** @var list<array<string, mixed>> */
    public array $changes = [];

    public int $previewCents = 2000;

    /** What changeItem answers when it charges now. */
    public array $chargeResult = ['paid' => true, 'invoice_url' => null];

    /** @var list<array<string, mixed>> */
    public array $invoices = [];

    private int $next = 1;

    public function createYearlyPrice(int $cents, string $currency, string $productName, array $metadata): string
    {
        $id = 'price_fake_' . $this->next++;
        $this->created[] = compact('id', 'cents', 'currency', 'productName', 'metadata');

        return $id;
    }

    public function archivePrice(string $priceId): void
    {
        $this->archived[] = $priceId;
    }

    public function previewChange(string $customerId, string $subscriptionId, string $itemId, string $priceId, int $quantity): int
    {
        return $this->previewCents;
    }

    public function changeItem(string $subscriptionId, string $itemId, string $priceId, int $quantity, bool $chargeNow): array
    {
        $this->changes[] = compact('subscriptionId', 'itemId', 'priceId', 'quantity', 'chargeNow');

        return $chargeNow ? $this->chargeResult : ['paid' => true, 'invoice_url' => null];
    }

    public function invoicesSince(int $since): iterable
    {
        yield from $this->invoices;
    }

    /** invoice id => the PaymentIntent that paid it. */
    public array $paymentIntents = [];

    /** @var list<string> */
    public array $stoppedRetries = [];

    /** Invoice ids still open (voidIfOpen voids these). @var list<string> */
    public array $openInvoices = [];

    /** @var list<string> */
    public array $voided = [];

    public function paymentIntentForInvoice(string $invoiceId): ?string
    {
        return $this->paymentIntents[$invoiceId] ?? null;
    }

    public function invoiceForPaymentIntent(string $paymentIntentId): ?string
    {
        $invoice = array_search($paymentIntentId, $this->paymentIntents, true);

        return $invoice === false ? null : $invoice;
    }

    public function stopAutomaticRetries(string $invoiceId): void
    {
        $this->stoppedRetries[] = $invoiceId;
    }

    public function voidIfOpen(string $invoiceId): bool
    {
        if (! in_array($invoiceId, $this->openInvoices, true)) {
            return false;
        }

        $this->voided[] = $invoiceId;
        $this->openInvoices = array_values(array_diff($this->openInvoices, [$invoiceId]));

        return true;
    }
}
