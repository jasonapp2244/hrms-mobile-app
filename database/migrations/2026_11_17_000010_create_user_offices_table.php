<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Branch limits for HR and managers (SaaS phase 4b).
 *
 * No rows for a user means the whole company — today's behaviour, and the
 * default for everybody who exists before this migration. Rows mean "these
 * branches only" for the HR screens that read App\Services\BranchScope.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_offices', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('office_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'office_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_offices');
    }
};
