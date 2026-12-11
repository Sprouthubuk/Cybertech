<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Competition terms v1.1, clause 5.2(d): each competition shows its own postal entry cut-off. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competitions', fn (Blueprint $t) => $t->timestamp('postal_cutoff_at')->nullable()->after('draw_at'));
    }

    public function down(): void
    {
        Schema::table('competitions', fn (Blueprint $t) => $t->dropColumn('postal_cutoff_at'));
    }
};
