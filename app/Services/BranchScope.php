<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which branches (offices) an HR user or custom-role user may see (SaaS 4b).
 *
 * No rows in `user_offices` = the whole company, which is what every account
 * that existed before branch limits gets, and what an admin always gets. Rows
 * = those branches only, on the HR screens that call `apply()`.
 *
 * Applied on top of the company filter, never instead of it: the office ids
 * are only ever this company's (the setter checks), and the company scope at
 * every call site still stands.
 */
class BranchScope
{
    /** @return array<int, int>|null  null = no limit */
    public function officeIds(?User $user): ?array
    {
        if (! $user || $user->hasRole('admin')) {
            return null;
        }

        $ids = DB::table('user_offices')->where('user_id', $user->id)->pluck('office_id')->map(fn ($id) => (int) $id)->all();

        return $ids === [] ? null : $ids;
    }

    public function limited(?User $user): bool
    {
        return $this->officeIds($user) !== null;
    }

    /**
     * Narrow a query to the user's branches.
     *
     * @param  string  $column  the office column on the query's table, or a
     *                          relation path for a row that hangs off an
     *                          employee ("employee.office_id")
     */
    public function apply(Builder $query, ?User $user, string $column = 'office_id'): Builder
    {
        $ids = $this->officeIds($user);

        if ($ids === null) {
            return $query;
        }

        if (str_contains($column, '.')) {
            [$relation, $field] = explode('.', $column, 2);

            return $query->whereHas($relation, fn (Builder $q) => $q->whereIn($field, $ids));
        }

        return $query->whereIn($column, $ids);
    }

    /** Replace a user's branch limits. Ids outside the company are dropped. */
    public function set(User $user, array $officeIds): void
    {
        $valid = DB::table('offices')
            ->where('company_id', $user->company_id)
            ->whereIn('id', array_map('intval', $officeIds))
            ->pluck('id');

        DB::transaction(function () use ($user, $valid) {
            DB::table('user_offices')->where('user_id', $user->id)->delete();
            DB::table('user_offices')->insert(
                $valid->map(fn ($id) => ['user_id' => $user->id, 'office_id' => $id])->all(),
            );
        });
    }
}
