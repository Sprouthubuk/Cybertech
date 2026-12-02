<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The headline prize, shown on the homepage and drop headings (was hard-coded).
        Schema::table('competitions', function (Blueprint $t) {
            $t->string('prize_name', 120)->nullable()->after('subtitle');
        });
        DB::table('competitions')->where('slug', 'launch-special-asus-rog-xbox-ally')->update(['prize_name' => 'ASUS ROG Xbox Ally']);

        // Safe Drop 1 changed from the ROG Ally X to a Nintendo Switch 2 setup (client request, 2 Dec 2026).
        DB::table('competitions')->where('slug', 'the-safe-rog-ally-x')->update(\App\Support\LaunchContent::safeDropOne() + ['updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('competitions', fn (Blueprint $t) => $t->dropColumn('prize_name'));
    }
};
