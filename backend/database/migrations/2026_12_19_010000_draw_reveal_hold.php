<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A main-draw win is held until it has been revealed on the live draw.
 * revealed_at: shown on the stream screen. announce_after: when the scheduler announces it (a short while after the
 * reveal, or the fallback time). announced_at: winner emailed, claim opened and shown on the site.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('draws', function (Blueprint $t) {
            $t->timestamp('revealed_at')->nullable();
            $t->timestamp('announce_after')->nullable();
            $t->timestamp('announced_at')->nullable();
            $t->boolean('reveal_on_draw')->default(false);
        });
        // Draws that already ran were announced at the time.
        DB::table('draws')->whereNotNull('drawn_at')->update(['revealed_at' => DB::raw('drawn_at'), 'announced_at' => DB::raw('drawn_at')]);
    }

    public function down(): void
    {
        Schema::table('draws', fn (Blueprint $t) => $t->dropColumn(['revealed_at', 'announce_after', 'announced_at', 'reveal_on_draw']));
    }
};
