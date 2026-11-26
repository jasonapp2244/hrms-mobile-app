<?php

namespace App\Services;

use App\Models\Company;
use Illuminate\Validation\ValidationException;

/**
 * The paid employee limit.
 *
 * A company on a plan has bought a number of employees ("seats"). Only
 * *active* employees count — someone who left is set inactive and frees the
 * seat. Every path that adds an active employee asks here first: creating one,
 * setting one back to active, and the CSV import.
 *
 * Complimentary companies and companies from before plans existed have no
 * limit (Company::seatLimit() is null) and are never stopped.
 */
class SeatGuard
{
    /** How many more active employees $company may add, or null for no limit. */
    public function remaining(Company $company): ?int
    {
        $limit = $company->seatLimit();

        return $limit === null ? null : max(0, $limit - $company->activeEmployeeCount());
    }

    /**
     * Stop the request (422 / back with errors) when adding $adding active
     * employees would go over the paid number.
     */
    public function assertCanAdd(Company $company, int $adding = 1, string $field = 'status'): void
    {
        $remaining = $this->remaining($company);

        if ($remaining === null || $adding <= $remaining) {
            return;
        }

        throw ValidationException::withMessages([$field => $this->message($company, $adding, $remaining)]);
    }

    public function message(Company $company, int $adding, int $remaining): string
    {
        $limit = $company->seatLimit();
        $more = $adding - $remaining;

        return "Your plan covers {$limit} active employees and "
            . ($remaining === 0 ? 'all of them are in use' : "only {$remaining} " . ($remaining === 1 ? 'is' : 'are') . ' free')
            . ". Add {$more} more on the Billing page (one payment for the rest of your paid year), "
            . 'or set people who have left to inactive.';
    }
}
