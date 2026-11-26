<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A company's subscription status — the one thing every access check reads.
 *
 * Defaults are `active` + `complimentary` on purpose: every company that
 * exists before this migration (the first customer, the demo company, every
 * test fixture) keeps working exactly as it did, with no end date. Only a
 * self-service sign-up is created as `pending_payment`, explicitly.
 *
 * `is_active` is folded in and dropped. It was never checked anywhere, and
 * two columns that both answer "may this company sign in" would disagree the
 * first time somebody changed one of them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('status', 20)->default('active')->after('settings')->index();
            $table->string('billing_mode', 20)->default('complimentary')->after('status');
            $table->timestamp('paid_until')->nullable()->after('billing_mode');
            $table->timestamp('past_due_since')->nullable()->after('paid_until');
            $table->timestamp('cancelled_at')->nullable()->after('past_due_since');
            $table->timestamp('status_changed_at')->nullable()->after('cancelled_at');
            $table->string('suspended_reason', 255)->nullable()->after('status_changed_at');
            $table->foreignId('owner_user_id')->nullable()->after('suspended_reason')
                ->constrained('users')->nullOnDelete();
        });

        DB::table('companies')->where('is_active', false)->update([
            'status'           => 'suspended',
            'suspended_reason' => 'Was marked inactive before subscriptions existed',
        ]);

        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('is_active')->default(true);
        });

        DB::table('companies')->whereNotIn('status', ['active', 'past_due'])->update(['is_active' => false]);

        Schema::table('companies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('owner_user_id');
            $table->dropIndex(['status']);
            $table->dropColumn([
                'status', 'billing_mode', 'paid_until', 'past_due_since',
                'cancelled_at', 'status_changed_at', 'suspended_reason',
            ]);
        });
    }
};
