<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A self-service sign-up waiting for its email code (SaaS phase 2).
 *
 * Nothing is created in `companies` or `users` until the code is confirmed:
 * a typo'd address or an abandoned form leaves one short-lived row here
 * instead of a company nobody can reach. The form (password already hashed)
 * is kept encrypted; the code only as a hash.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('signup_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('token')->unique();
            $table->string('email')->index();
            $table->text('payload');
            $table->string('code_hash');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signup_requests');
    }
};
