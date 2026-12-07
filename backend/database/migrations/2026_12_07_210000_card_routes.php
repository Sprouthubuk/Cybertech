<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Which Cashflows payment page an order was sent to: 'any' (credit or debit) or 'debit' (debit cards only).
    public function up(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->string('card_route', 8)->nullable()->after('gateway'));
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('card_route'));
    }
};
