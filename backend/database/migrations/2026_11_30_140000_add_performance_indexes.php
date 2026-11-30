<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Indexes for the hot lookups: payment webhooks, order sweeps, recent instant wins.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->index('gateway_job_ref');
            $t->index(['status', 'created_at']);
            $t->index(['user_id', 'status', 'paid_at']);
        });
        Schema::table('instant_wins', function (Blueprint $t) {
            $t->index('ticket_id');
            $t->index('won_at');
        });
        Schema::table('tickets', function (Blueprint $t) {
            $t->index(['user_id', 'competition_id']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->dropIndex(['gateway_job_ref']);
            $t->dropIndex(['status', 'created_at']);
            $t->dropIndex(['user_id', 'status', 'paid_at']);
        });
        Schema::table('instant_wins', function (Blueprint $t) {
            $t->dropIndex(['ticket_id']);
            $t->dropIndex(['won_at']);
        });
        Schema::table('tickets', function (Blueprint $t) {
            $t->dropIndex(['user_id', 'competition_id']);
        });
    }
};
