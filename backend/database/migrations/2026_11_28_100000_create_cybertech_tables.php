<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Core CyberTech Vaults schema.
 *
 * All money is stored as integer pence to avoid rounding errors.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('username')->nullable()->unique()->after('name');
            $table->string('first_name')->nullable()->after('username');
            $table->string('last_name')->nullable()->after('first_name');
            $table->string('phone')->nullable();
            $table->date('date_of_birth')->nullable();
            $table->boolean('is_admin')->default(false);
            $table->boolean('marketing_opt_in')->default(false);
            $table->unsignedInteger('points')->default(0);
            $table->string('tier', 10)->default('bronze');
            $table->integer('wallet_pence')->default(0);
            $table->unsignedInteger('monthly_limit_pence')->nullable();
            $table->timestamp('cooling_off_until')->nullable();
            $table->timestamp('self_excluded_until')->nullable();
            $table->string('discord_handle')->nullable();
            $table->json('delivery_address')->nullable();
            $table->boolean('two_factor_enabled')->default(false);
            $table->timestamp('suspended_at')->nullable();
        });

        Schema::create('competitions', function (Blueprint $table) {
            $table->id();
            $table->string('type', 10); // vault | safe | rapid | free
            $table->string('slug')->unique();
            $table->string('title');
            $table->string('subtitle')->nullable();
            $table->text('description')->nullable();
            $table->string('image_url')->nullable();
            $table->json('gallery')->nullable();
            $table->json('specs')->nullable();
            $table->unsignedInteger('price_pence')->default(0);
            $table->unsignedInteger('max_tickets')->nullable(); // null = uncapped
            $table->unsignedInteger('max_per_user')->nullable();
            $table->json('bundles')->nullable(); // [{qty, price_pence}]
            $table->string('status', 12)->default('draft'); // draft|live|closed|drawn
            $table->timestamp('opens_at')->nullable(); // public (Bronze) open time
            $table->unsignedSmallInteger('early_access_hours')->default(0);
            $table->boolean('gold_only')->default(false);
            $table->timestamp('closes_at')->nullable();
            $table->timestamp('draw_at')->nullable();
            $table->string('skill_question')->nullable();
            $table->json('skill_options')->nullable();
            $table->unsignedTinyInteger('skill_answer')->nullable();
            $table->unsignedInteger('cash_alternative_pence')->nullable();
            $table->unsignedInteger('instant_win_range')->nullable(); // number range for uncapped instant wins
            $table->string('draw_method')->default('Live stream');
            $table->string('stream_url')->nullable();
            $table->boolean('featured')->default(false);
            $table->integer('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('reference')->unique();
            $table->unsignedInteger('subtotal_pence');
            $table->unsignedInteger('discount_pence')->default(0);
            $table->unsignedInteger('wallet_pence')->default(0);
            $table->unsignedInteger('total_pence'); // charged to card
            $table->string('status', 12)->default('pending'); // pending|paid|failed|cancelled|refunded
            $table->string('gateway')->nullable();
            $table->string('gateway_job_ref')->nullable();
            $table->string('gateway_payment_ref')->nullable();
            $table->foreignId('discount_code_id')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('competition_id')->constrained();
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('line_pence');
            $table->unsignedTinyInteger('skill_answer')->nullable();
            $table->boolean('skill_correct')->default(false);
            $table->timestamps();
        });

        Schema::create('instant_wins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('competition_id')->constrained()->cascadeOnDelete();
            $table->string('prize_name');
            $table->string('prize_type', 10)->default('physical'); // physical | credit
            $table->unsignedInteger('value_pence')->default(0);
            $table->string('image_url')->nullable();
            $table->unsignedInteger('ticket_number');
            $table->foreignId('ticket_id')->nullable();
            $table->timestamp('won_at')->nullable();
            $table->timestamps();
            $table->unique(['competition_id', 'ticket_number']);
        });

        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('competition_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('number');
            $table->string('code', 24)->unique();
            $table->boolean('is_valid')->default(true); // false when skill answer was wrong
            $table->boolean('is_postal')->default(false);
            $table->foreignId('instant_win_id')->nullable();
            $table->timestamp('revealed_at')->nullable();
            $table->timestamps();
            $table->unique(['competition_id', 'number']);
        });

        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->integer('amount_pence');
            $table->integer('balance_after_pence');
            $table->string('type', 20); // instant_win|photo_reward|tier_bonus|purchase|refund|admin
            $table->string('description');
            $table->nullableMorphs('source');
            $table->timestamps();
        });

        Schema::create('discount_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('type', 10)->default('percent'); // percent | fixed
            $table->unsignedInteger('value'); // percent or pence
            $table->unsignedInteger('max_uses')->nullable();
            $table->unsignedInteger('used')->default(0);
            $table->unsignedInteger('min_basket_pence')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('draws', function (Blueprint $table) {
            $table->id();
            $table->foreignId('competition_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('seed_hash'); // published before the draw
            $table->string('seed')->nullable(); // revealed after the draw
            $table->foreignId('winning_ticket_id')->nullable();
            $table->unsignedInteger('entries_count')->default(0);
            $table->timestamp('drawn_at')->nullable();
            $table->string('replay_url')->nullable();
            $table->timestamps();
        });

        Schema::create('prize_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('competition_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->string('source', 10); // main | instant
            $table->string('prize_name');
            $table->string('image_url')->nullable();
            $table->string('status', 12)->default('pending'); // pending|approved|shipped|delivered
            $table->json('delivery_address')->nullable();
            $table->string('id_document_path')->nullable();
            $table->string('tracking_ref')->nullable();
            $table->string('photo_path')->nullable();
            $table->string('photo_status', 10)->default('none'); // none|pending|approved|rejected
            $table->boolean('photo_featured')->default(false);
            $table->timestamps();
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->json('value')->nullable();
            $table->timestamps();
        });

        Schema::create('contact_messages', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('topic')->nullable();
            $table->string('order_reference')->nullable();
            $table->text('message');
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['contact_messages', 'settings', 'prize_claims', 'draws', 'discount_codes', 'wallet_transactions', 'tickets', 'instant_wins', 'order_items', 'orders', 'competitions'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['username', 'first_name', 'last_name', 'phone', 'date_of_birth', 'is_admin', 'marketing_opt_in', 'points', 'tier', 'wallet_pence', 'monthly_limit_pence', 'cooling_off_until', 'self_excluded_until', 'discord_handle', 'delivery_address', 'two_factor_enabled', 'suspended_at']);
        });
    }
};
