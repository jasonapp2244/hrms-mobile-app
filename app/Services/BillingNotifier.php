<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyPayment;
use App\Models\PlatformAdmin;
use App\Models\User;
use App\Notifications\CompanyBillingNotice;
use App\Notifications\CompanyReady;
use App\Notifications\PlatformAlert;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Every subscription email, to both sides, decided in one place.
 *
 * The customer side goes to the company owner and its admins. The platform
 * side goes to PLATFORM_NOTIFY_EMAIL, or to every platform admin when that is
 * not set — and is skipped when a platform admin made the change themselves
 * from the panel, since they already know.
 *
 * Mail never breaks billing: a failure to queue an email is reported and the
 * status change (or webhook) carries on.
 */
class BillingNotifier
{
    /** Called by CompanyAccess after every status change. */
    public function statusChanged(Company $company, string $event, string $from, array $details = []): void
    {
        $customer = null;
        $platform = null;

        switch ($event) {
            case 'paid':
                if ($from === Company::STATUS_PENDING) {
                    $this->toCustomer($company, new CompanyReady($company));
                    $platform = 'first_payment';
                } elseif (in_array($from, [Company::STATUS_SUSPENDED, Company::STATUS_CANCELLED], true)) {
                    $customer = 'reactivated';
                    $platform = 'paid_reactivated';
                } else {
                    $customer = 'payment_received';
                    $platform = 'renewal_paid';
                }
                break;

            case 'complimentary':
            case 'reactivated':
                // Back on after a pause. Granting free access to a company that
                // was already working (or was just created) says nothing.
                if (in_array($from, [Company::STATUS_PAST_DUE, Company::STATUS_SUSPENDED, Company::STATUS_CANCELLED], true)) {
                    $customer = 'reactivated';
                }
                break;

            case 'past_due':
                $customer = 'payment_failed';
                $platform = 'payment_failed';
                break;

            case 'suspended':
                if ($from !== Company::STATUS_SUSPENDED) {
                    $customer = 'suspended';
                    $platform = 'suspended';
                }
                break;

            case 'cancelled':
                if ($from !== Company::STATUS_CANCELLED) {
                    $customer = 'ended';
                    $platform = 'ended';
                }
                break;
        }

        if ($customer) {
            $this->toCustomer($company, new CompanyBillingNotice($company, $customer, $details));
        }

        if ($platform) {
            $this->toPlatform($platform, $company, $details);
        }
    }

    /** A new company finished sign-up and is waiting to pay. */
    public function signedUp(Company $company): void
    {
        $this->toPlatform('signup', $company);
    }

    /** The admin cancelled in Stripe: it keeps working until $endsOn. */
    public function cancellationScheduled(Company $company, string $endsOn): void
    {
        $this->toCustomer($company, new CompanyBillingNotice($company, 'cancel_scheduled', ['date' => $endsOn]));
        $this->toPlatform('cancel_scheduled', $company, ['date' => $endsOn]);
    }

    /** More employees (or a different plan) paid for mid-year. */
    public function seatsPaid(Company $company, ?CompanyPayment $payment): void
    {
        $kind = $payment?->type === CompanyPayment::TYPE_PLAN ? 'plan_changed' : 'seats_paid';
        $this->toPlatform($kind, $company, $this->paymentDetails($payment));
    }

    /** An add-employees charge failed. Nothing changed for the company. */
    public function seatsFailed(Company $company, ?CompanyPayment $payment): void
    {
        $this->toPlatform('seats_failed', $company, $this->paymentDetails($payment));
    }

    public function refunded(Company $company, CompanyPayment $payment): void
    {
        $this->toPlatform('refunded', $company, ['amount' => \App\Models\Plan::money($payment->refunded_cents, $payment->currency)]);
    }

    /**
     * A platform admin recorded a payment made outside Stripe. Told to the
     * *other* platform recipients — the one who typed it in knows.
     */
    public function manualPayment(Company $company, CompanyPayment $payment, string $recorderEmail): void
    {
        $to = array_values(array_filter(
            $this->platformRecipients(),
            fn (string $email) => strcasecmp($email, $recorderEmail) !== 0,
        ));

        if ($to === []) {
            return;
        }

        $details = $this->paymentDetails($payment) + [
            'company_id' => $company->id,
            'company'    => $company->name,
            'owner'      => $company->owner?->email,
            'method'     => $payment->method,
            'recorder'   => $recorderEmail,
        ];

        $this->safely(fn () => Notification::route('mail', $to)->notify(new PlatformAlert('manual_payment', $details)));
    }

    /** @return array<string, mixed> */
    private function paymentDetails(?CompanyPayment $payment): array
    {
        return $payment === null ? [] : [
            'amount' => $payment->amountLabel(),
            'before' => $payment->seats_before,
            'after'  => $payment->seats_after,
            'plan'   => $payment->plan_name,
        ];
    }

    /** A cancelled company's data was deleted for good. Values, not the model: it is gone. */
    public function purged(int $companyId, string $name, ?string $ownerEmail): void
    {
        $this->sendPlatform('purged', ['company_id' => $companyId, 'company' => $name, 'owner' => $ownerEmail]);
    }

    /** The owner and every admin of the company, once each. */
    public function customerContacts(Company $company): Collection
    {
        return User::where('company_id', $company->id)
            ->get()
            ->filter(fn (User $u) => $u->id === $company->owner_user_id || $u->hasRole('admin'))
            ->values();
    }

    /** @return list<string> */
    public function platformRecipients(): array
    {
        $configured = array_filter(array_map('trim', explode(',', (string) config('billing.platform_notify'))));

        return $configured !== []
            ? array_values($configured)
            : PlatformAdmin::pluck('email')->filter()->values()->all();
    }

    private function toCustomer(Company $company, object $notification): void
    {
        $this->safely(fn () => Notification::send($this->customerContacts($company), $notification));
    }

    private function toPlatform(string $kind, Company $company, array $details = []): void
    {
        // A platform admin acting from the panel already knows what they did.
        if (Auth::guard('platform')->check()) {
            return;
        }

        $this->sendPlatform($kind, $details + [
            'company_id' => $company->id,
            'company'    => $company->name,
            'owner'      => $company->owner?->email,
            'reason'     => $company->suspended_reason,
        ]);
    }

    private function sendPlatform(string $kind, array $details): void
    {
        $to = $this->platformRecipients();

        if ($to === []) {
            return;
        }

        $this->safely(fn () => Notification::route('mail', $to)->notify(new PlatformAlert($kind, $details)));
    }

    private function safely(callable $send): void
    {
        try {
            $send();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
