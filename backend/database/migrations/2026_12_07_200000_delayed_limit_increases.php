<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // A raised (or removed) monthly limit waits 24 hours before it applies; lowering it applies at once.
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->unsignedInteger('pending_limit_pence')->nullable()->after('monthly_limit_pence'); // null + pending_limit_at = remove the limit
            $t->timestamp('pending_limit_at')->nullable()->after('pending_limit_pence');
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['pending_limit_pence', 'pending_limit_at']));
    }
};
