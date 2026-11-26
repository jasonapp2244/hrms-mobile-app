<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every payment a company made (or failed to make), for the platform owner.
 *
 * One row per Stripe invoice, written by the webhook (and by the daily
 * reconcile, for any webhook that went missing) — `stripe_invoice_id` is
 * unique, so a redelivered event can never add a second row. Payments made
 * outside Stripe (bank transfer, a dealer paying cash) are entered by a
 * platform admin as `manual` rows, with their name on them.
 *
 * Amounts are kept as cents + currency, exactly as Stripe reports them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_payments', function (Blueprint $table) {
            $table->id();
            // Nullable + nullOnDelete: a purged company's money history stays.
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->string('company_name');
            $table->foreignId('plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->string('plan_name')->nullable();
            // first_payment | add_employees | change_plan | renewal | pay_now | manual
            $table->string('type', 20)->index();
            // paid | failed | refunded
            $table->string('status', 10)->index();
            $table->integer('amount_cents');
            $table->integer('refunded_cents')->default(0);
            $table->string('currency', 3)->default('USD');
            $table->unsignedInteger('seats_before')->nullable();
            $table->unsignedInteger('seats_after')->nullable();
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->string('stripe_invoice_id')->nullable()->unique();
            // Either may be all a refund event carries to find its payment by.
            $table->string('stripe_charge_id')->nullable()->index();
            $table->string('stripe_payment_intent')->nullable()->index();
            $table->string('invoice_url', 1000)->nullable();
            $table->string('invoice_pdf', 1000)->nullable();
            $table->string('failure_reason', 500)->nullable();
            $table->string('method', 40)->nullable();      // manual: bank transfer, cash, cheque…
            $table->string('note', 500)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('platform_admins')->nullOnDelete();
            $table->timestamp('occurred_at')->index();     // paid, failed or recorded at
            $table->timestamps();

            $table->index(['company_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_payments');
    }
};
