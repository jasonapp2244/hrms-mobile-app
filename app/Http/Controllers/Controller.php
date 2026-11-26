<?php

namespace App\Http\Controllers;

abstract class Controller
{
    /**
     * The company whose data this request may touch.
     *
     * **One definition, and it fails closed.** This used to be a method copied
     * into twenty-three controllers, each reading
     * `auth()->user()->company_id ?? Office::value('company_id')` — falling back
     * to whichever company happened to own the first office row when the signed
     * in user had none of their own.
     *
     * On a single-company install that fallback was a harmless convenience. It
     * is the wrong shape for A2.10: with a second company on the box it hands a
     * user with no company of their own a **different company's data**, silently
     * and with a 200. Twenty-three doors held shut only by the absence of a key.
     *
     * Nothing reached it — `users.company_id` is nullable but both paths that
     * create a user set it — which is exactly why it was worth closing while
     * that was still true rather than after somebody added a third path.
     *
     * A user with no company has nothing to be shown. Refusing says so;
     * guessing says something false in a way nobody can see.
     */
    protected function companyId(): int
    {
        $companyId = auth()->user()?->company_id;

        abort_if(
            $companyId === null,
            403,
            'This account is not linked to a company. Contact your administrator.',
        );

        return (int) $companyId;
    }

    /**
     * A validation rule: the id exists in `$table` **and belongs to this company**.
     *
     * Plain `exists:offices,id` only proves the row is somewhere in the
     * database. With more than one company on the box that lets an admin attach
     * another company's office, shift or manager to their own record by
     * editing the id in the form — and from then on their screens read the
     * other company's row through the relation.
     */
    protected function ownedExists(string $table): \Illuminate\Validation\Rules\Exists
    {
        return \Illuminate\Validation\Rule::exists($table, 'id')
            ->where('company_id', $this->companyId());
    }

    /**
     * Narrow an HR query to the branches the signed-in user is limited to
     * (SaaS 4b). No limit = unchanged. See App\Services\BranchScope.
     */
    protected function branchScoped(\Illuminate\Database\Eloquent\Builder $query, string $column = 'office_id'): \Illuminate\Database\Eloquent\Builder
    {
        return app(\App\Services\BranchScope::class)->apply($query, auth()->user(), $column);
    }

    /** The signed-in user's branch limit: office ids, or null for the whole company. */
    protected function branchOffices(): ?array
    {
        return app(\App\Services\BranchScope::class)->officeIds(auth()->user());
    }

    /** Refuse a record from a branch the signed-in user is not limited to. */
    protected function assertInBranch(?int $officeId): void
    {
        $ids = app(\App\Services\BranchScope::class)->officeIds(auth()->user());

        abort_if($ids !== null && ! in_array((int) $officeId, $ids, true), 403, 'That record belongs to a branch you do not manage.');
    }

    /**
     * The time at the signed-in user's company, now.
     *
     * Every default date range, every "this month", every "today" on a screen
     * starts here, not at now(): the server is on UTC, and for a US company a
     * UTC "today" turns into tomorrow every evening.
     */
    protected function companyNow(): \Illuminate\Support\Carbon
    {
        return \App\Models\Company::localNowFor($this->companyId());
    }

    /**
     * The company's today as midnight in the app zone — the frame a stored
     * date is read back in.
     *
     * For comparing against date columns ($day->lt($today), isSameDay). The
     * company's own midnight is a different instant (04:00 UTC in New York),
     * so comparing a stored date to companyNow()->startOfDay() calls today
     * "past".
     */
    protected function companyToday(): \Illuminate\Support\Carbon
    {
        return \Illuminate\Support\Carbon::parse($this->companyNow()->toDateString());
    }

    /**
     * How many rows a list shows at once.
     *
     * Twenty-three controllers carried a literal `paginate(n)` between them,
     * across five different values, with no stated rule for which list got
     * which. The numbers themselves were mostly reasonable — a dense audit
     * table does want more rows than a card grid — but they lived at the call
     * site, so the only way to learn the house default was to read all of them
     * and take a vote.
     *
     * `$list` names an entry in `config('pagination.web.lists')`. **An unknown
     * key falls back to the default rather than failing**: a list added next
     * year should render at a sane size without its author having to discover
     * this file first, and a typo should cost a slightly wrong page length
     * rather than a 500 on a screen that was working.
     */
    protected function perPage(?string $list = null): int
    {
        $default = (int) config('pagination.web.default', 15);

        return $list === null
            ? $default
            : (int) config("pagination.web.lists.$list", $default);
    }
}
