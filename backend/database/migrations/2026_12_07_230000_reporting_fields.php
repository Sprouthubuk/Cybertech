<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // What a main prize cost the business (for profit reports), and where buyers/players came from.
    public function up(): void
    {
        Schema::table('competitions', fn (Blueprint $t) => $t->unsignedInteger('prize_cost_pence')->nullable()->after('cash_alternative_pence'));
        Schema::table('orders', function (Blueprint $t) {
            $t->string('source', 60)->nullable()->after('card_route');
            $t->string('campaign', 80)->nullable()->after('source');
        });
        Schema::table('users', function (Blueprint $t) {
            $t->string('source', 60)->nullable()->after('tier');
            $t->string('campaign', 80)->nullable()->after('source');
        });
    }

    public function down(): void
    {
        Schema::table('competitions', fn (Blueprint $t) => $t->dropColumn('prize_cost_pence'));
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(['source', 'campaign']));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['source', 'campaign']));
    }
};
