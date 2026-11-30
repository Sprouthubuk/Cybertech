<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each credit is a "lot" that can expire; spending uses the soonest-to-expire credit first.
        Schema::table('wallet_transactions', function (Blueprint $t) {
            $t->string('credit_type', 20)->nullable()->after('type'); // promo | safe | null (never expires)
            $t->timestamp('expires_at')->nullable()->after('credit_type');
            $t->integer('remaining_pence')->nullable()->after('expires_at');
            $t->json('allocations')->nullable()->after('remaining_pence'); // on debits: which lots paid for it
            $t->timestamp('expiry_reminded_at')->nullable()->after('allocations');
            $t->index(['user_id', 'remaining_pence', 'expires_at']);
            $t->index('expires_at');
        });

        // Separate SMS consent (UK PECR) and when each consent was given or withdrawn.
        Schema::table('users', function (Blueprint $t) {
            $t->boolean('sms_opt_in')->default(false)->after('marketing_opt_in');
            $t->timestamp('email_consent_at')->nullable()->after('sms_opt_in');
            $t->timestamp('sms_consent_at')->nullable()->after('email_consent_at');
        });

        Schema::table('competitions', function (Blueprint $t) {
            $t->timestamp('closing_48h_sent_at')->nullable();
            $t->timestamp('closing_24h_sent_at')->nullable();
        });

        // Outbox: the site records what Omnisend should hear about; a scheduled job sends it with retries.
        Schema::create('omnisend_outbox', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('kind', 10); // contact | event
            $t->string('event_name', 60)->nullable();
            $t->json('payload')->nullable();
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('available_at')->useCurrent();
            $t->timestamp('sent_at')->nullable();
            $t->string('last_error', 300)->nullable();
            $t->timestamps();
            $t->index(['sent_at', 'available_at']);
            $t->index(['user_id', 'kind', 'sent_at']);
        });

        // Existing consent: treat the sign-up date as when email consent was given.
        DB::table('users')->where('marketing_opt_in', true)->whereNull('email_consent_at')->update(['email_consent_at' => DB::raw('created_at')]);

        // New minimum basket for site credit (£2.50) unless the admin already chose something else.
        $row = DB::table('settings')->where('key', 'min_basket_with_credit_pence')->first();
        if ($row && (int) json_decode($row->value, true) === 299) {
            DB::table('settings')->where('key', 'min_basket_with_credit_pence')->update(['value' => json_encode(250)]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('omnisend_outbox');
        Schema::table('competitions', fn (Blueprint $t) => $t->dropColumn(['closing_48h_sent_at', 'closing_24h_sent_at']));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['sms_opt_in', 'email_consent_at', 'sms_consent_at']));
        Schema::table('wallet_transactions', function (Blueprint $t) {
            $t->dropIndex(['user_id', 'remaining_pence', 'expires_at']);
            $t->dropIndex(['expires_at']);
            $t->dropColumn(['credit_type', 'expires_at', 'remaining_pence', 'allocations', 'expiry_reminded_at']);
        });
    }
};
