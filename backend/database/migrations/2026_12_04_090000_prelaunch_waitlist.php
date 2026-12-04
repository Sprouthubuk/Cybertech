<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Pre-launch email/SMS sign-ups. Kept here as well as in Omnisend so nothing is lost before
        // the Omnisend key is set, and so the list can be exported or erased on request.
        Schema::create('waitlist_signups', function (Blueprint $t) {
            $t->id();
            $t->string('email', 190)->unique();
            $t->string('first_name', 60)->nullable();
            $t->string('phone', 20)->nullable(); // E.164, e.g. +447700900123
            $t->boolean('email_opt_in')->default(false);
            $t->boolean('sms_opt_in')->default(false);
            $t->timestamp('email_consent_at')->nullable();
            $t->timestamp('sms_consent_at')->nullable();
            $t->string('source', 60)->nullable();   // utm_source / ref of their first visit
            $t->string('campaign', 80)->nullable(); // utm_campaign of their first visit
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // set once they create an account
            $t->timestamp('omnisend_queued_at')->nullable();
            $t->timestamps();
            $t->index('created_at');
            $t->index('source');
        });

        Schema::table('omnisend_outbox', function (Blueprint $t) {
            $t->foreignId('waitlist_signup_id')->nullable()->after('user_id')->constrained('waitlist_signups')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('omnisend_outbox', function (Blueprint $t) {
            $t->dropConstrainedForeignId('waitlist_signup_id');
        });
        Schema::dropIfExists('waitlist_signups');
    }
};
