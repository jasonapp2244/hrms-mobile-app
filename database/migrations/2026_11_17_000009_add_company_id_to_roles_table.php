<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Custom roles a company builds for itself (SaaS phase 1b).
 *
 * The four built-in roles stay platform-wide rows (`company_id` null), managed
 * by the platform owner. A role a customer creates carries its company, is
 * listed only to that company, and can only be assigned there.
 *
 * Spatie keeps `roles.name` unique per guard, and two customers will both
 * want a "Supervisor" — so a custom role's `name` is an internal key
 * (`c{company}-{slug}`) and `label` is what people read. Spatie's "teams"
 * mode would scope this differently, but it makes every role check depend on a
 * team id being set first, which jobs, commands and notifications never do.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            $table->string('label')->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('company_id');
            $table->dropColumn('label');
        });
    }
};
