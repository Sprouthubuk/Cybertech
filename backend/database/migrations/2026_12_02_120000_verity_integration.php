<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Draws, ticket numbers and instant wins now come from RaffleLabs Verity (rafflelabs/verity).
 * The site's own tables become a mirror of what the engine decided, for pages, emails and the wallet:
 * - competitions.verity_ref: the engine's reference (VAULT-XXXXXX), set when the drop is published.
 * - tickets.verity_entry_id: the engine entry behind a valid ticket. Invalid entries (wrong skill answer)
 *   never reach the engine, so they have no ticket number.
 * - instant_wins.verity_prize_key: which engine prize a row stands for. The winning numbers live only in the
 *   engine (committed by its seed), so the site no longer stores them.
 * - draws.beacon_round: the drand round the draw used.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competitions', function (Blueprint $t) {
            $t->string('verity_ref', 64)->nullable()->unique()->after('slug');
        });
        Schema::table('tickets', function (Blueprint $t) {
            $t->unsignedInteger('number')->nullable()->change();
            $t->unsignedBigInteger('verity_entry_id')->nullable()->unique()->after('order_id');
        });
        Schema::table('instant_wins', function (Blueprint $t) {
            $t->unsignedInteger('ticket_number')->nullable()->change();
            $t->string('verity_prize_key', 32)->nullable()->after('competition_id');
            $t->index(['competition_id', 'verity_prize_key', 'ticket_id']);
        });
        Schema::table('draws', function (Blueprint $t) {
            $t->unsignedBigInteger('beacon_round')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('draws', fn (Blueprint $t) => $t->dropColumn('beacon_round'));
        Schema::table('instant_wins', function (Blueprint $t) {
            $t->dropIndex(['competition_id', 'verity_prize_key', 'ticket_id']);
            $t->dropColumn('verity_prize_key');
        });
        Schema::table('tickets', fn (Blueprint $t) => $t->dropColumn('verity_entry_id'));
        Schema::table('competitions', fn (Blueprint $t) => $t->dropColumn('verity_ref'));
    }
};
