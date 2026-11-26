<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tiered yearly plans, priced per employee (client pricing, 2026-11-23).
 *
 * Plans are rows the platform owner edits, not config: a price or a limit
 * changes from the platform panel without a deploy. `stripe_price_id` is
 * filled the first time somebody buys the plan (App\Services\PlanPricing) and
 * cleared when its price changes, so a server without Stripe keys can still
 * hold and show the plans.
 *
 * On the company:
 *  - `plan_id` + `seats`: what it bought — the plan, and how many employees.
 *  - `seat_price_cents`: the per-employee price its subscription actually
 *    bills (a company keeps the price it bought at until it changes plan).
 *  - `custom_*`: a deal the platform owner made for this one company, which
 *    overrides the plan's price and/or limit.
 *
 * Every existing company keeps working unchanged: no plan and no seats means
 * no employee limit (complimentary companies, and anyone who paid the old
 * flat yearly price).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->unsignedInteger('price_cents');          // per employee, per year
            $table->string('currency', 3)->default('USD');
            $table->unsignedInteger('max_employees');
            $table->string('stripe_price_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->foreignId('plan_id')->nullable()->after('billing_mode')->constrained('plans')->nullOnDelete();
            $table->unsignedInteger('seats')->nullable()->after('plan_id');
            $table->unsignedInteger('seat_price_cents')->nullable()->after('seats');
            $table->unsignedInteger('custom_price_cents')->nullable()->after('seat_price_cents');
            $table->unsignedInteger('custom_max_employees')->nullable()->after('custom_price_cents');
            $table->string('custom_stripe_price_id')->nullable()->after('custom_max_employees');
        });

        // The client's starting tiers. Renamed or repriced later from the panel.
        $now = now();
        DB::table('plans')->insert([
            ['name' => 'Tier 1', 'price_cents' => 800,  'currency' => 'USD', 'max_employees' => 25,  'is_active' => true, 'sort' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Tier 2', 'price_cents' => 1800, 'currency' => 'USD', 'max_employees' => 50,  'is_active' => true, 'sort' => 2, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Tier 3', 'price_cents' => 2500, 'currency' => 'USD', 'max_employees' => 100, 'is_active' => true, 'sort' => 3, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_id');
            $table->dropColumn(['seats', 'seat_price_cents', 'custom_price_cents', 'custom_max_employees', 'custom_stripe_price_id']);
        });

        Schema::dropIfExists('plans');
    }
};
