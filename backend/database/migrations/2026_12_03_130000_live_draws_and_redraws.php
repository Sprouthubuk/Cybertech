<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Live draws and redraws (RaffleLabs Verity, protocol R2).
 * - prize_claims: a forfeit/redraw is requested by one admin and approved by another (two-person rule),
 *   recorded here until it is approved or cancelled. A forfeited claim gets status "forfeited".
 * - draws: redraw_round is the drand round a pending redraw is tied to; unawarded marks a prize left
 *   unawarded (forfeited with no redraw, or no redraw possible).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prize_claims', function (Blueprint $t) {
            $t->foreignId('forfeit_requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('forfeit_mode', 8)->nullable(); // redraw | forfeit
            $t->string('forfeit_reason', 255)->nullable();
            $t->timestamp('forfeit_requested_at')->nullable();
            $t->foreignId('forfeit_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('forfeited_at')->nullable();
        });
        Schema::table('draws', function (Blueprint $t) {
            $t->unsignedBigInteger('redraw_round')->nullable();
            $t->boolean('unawarded')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('draws', fn (Blueprint $t) => $t->dropColumn(['redraw_round', 'unawarded']));
        Schema::table('prize_claims', function (Blueprint $t) {
            $t->dropConstrainedForeignId('forfeit_requested_by');
            $t->dropConstrainedForeignId('forfeit_approved_by');
            $t->dropColumn(['forfeit_mode', 'forfeit_reason', 'forfeit_requested_at', 'forfeited_at']);
        });
    }
};
