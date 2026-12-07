<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->string('admin_role', 12)->nullable()->after('is_admin')); // owner | manager | support
        DB::table('users')->where('is_admin', true)->update(['admin_role' => 'owner']); // existing admins keep full access

        Schema::create('admin_audit', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('action', 80);       // e.g. "Updated drop", "Ran draw"
            $t->string('method', 8);
            $t->string('path', 255);
            $t->string('subject', 255)->nullable(); // what it was done to, e.g. "competition 12"
            $t->json('details')->nullable();         // the submitted values (passwords and files removed)
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['user_id', 'created_at']);
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_audit');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('admin_role'));
    }
};
