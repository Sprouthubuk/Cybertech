<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // When a drop first went live on the site: a drop can't close early within 3 days of this (terms 7.2).
        Schema::table('competitions', function (Blueprint $t) {
            $t->timestamp('published_at')->nullable()->after('status');
        });
        // Drops already published: use their opening time, or when they were last changed if they have none.
        DB::table('competitions')->whereIn('status', ['live', 'closed', 'drawn'])->whereNull('published_at')->orderBy('id')->each(function ($c) {
            $opens = $c->opens_at ? \Illuminate\Support\Carbon::parse($c->opens_at)->subHours((int) ($c->early_access_hours ?? 0)) : null;
            DB::table('competitions')->where('id', $c->id)->update(['published_at' => $opens ?? $c->updated_at ?? $c->created_at]);
        });

        // Players can close their own account (terms 3.5 and 13.5).
        Schema::table('users', function (Blueprint $t) {
            $t->timestamp('closed_at')->nullable()->after('suspended_at');
        });
    }

    public function down(): void
    {
        Schema::table('competitions', fn (Blueprint $t) => $t->dropColumn('published_at'));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('closed_at'));
    }
};
