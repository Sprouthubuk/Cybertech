<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $t) {
            $t->id();
            $t->string('name', 60);
            $t->string('slug', 60)->unique();
            $t->unsignedInteger('sort')->default(0);
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        Schema::table('competitions', fn (Blueprint $t) => $t->foreignId('category_id')->nullable()->after('type')->constrained()->nullOnDelete());

        Schema::create('faqs', function (Blueprint $t) {
            $t->id();
            $t->string('question', 255);
            $t->text('answer');
            $t->unsignedInteger('sort')->default(0);
            $t->boolean('active')->default(true);
            $t->timestamps();
        });

        Schema::create('banners', function (Blueprint $t) {
            $t->id();
            $t->string('title', 120);
            $t->string('subtitle', 255)->nullable();
            $t->string('image_url', 500)->nullable();
            $t->string('link_url', 500)->nullable();
            $t->string('button_text', 40)->nullable();
            $t->unsignedInteger('sort')->default(0);
            $t->boolean('active')->default(true);
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable();
            $t->timestamps();
        });

        $now = now();
        DB::table('categories')->insert(collect([['Consoles', 'consoles'], ['Gaming PCs', 'gaming-pcs'], ['Peripherals', 'peripherals'], ['Cash & credit', 'cash']])
            ->map(fn ($c, $i) => ['name' => $c[0], 'slug' => $c[1], 'sort' => $i, 'active' => true, 'created_at' => $now, 'updated_at' => $now])->all());

        // The FAQs that were written into the How it works page. {credit_days} and {points_per_pound} are filled in from settings.
        $faqs = [
            ['How are ticket numbers allocated?', 'At random from the remaining pool when your payment is confirmed. Each ticket gets a unique encrypted code (CTV-XXXX-XXXX-XXXX) sealed to that number.'],
            ['What is the skill question?', 'UK law requires a skill element. Each competition has a multiple-choice question. Incorrect answers mean those entries are not valid for the draw or instant wins, and they are not refunded.'],
            ['How do Safe instant wins work?', 'Instant-win ticket numbers are locked in before the drop opens. Every Safe entry is a Security Keycard: scratch it to reveal whether your code holds a prize. Credit wins go straight to your wallet.'],
            ['How are main draws run?', 'On RaffleLabs Verity, our verifiable draw engine. When a drop goes live we lock in a secret seed and publish its SHA-256 fingerprint; instant wins are fixed from it at the same moment. At the close the valid entries are frozen and the draw is tied to a future round of drand, a public random number published by a group of universities and companies that nobody can know in advance. Once that round is out, the winner is picked from valid entries only and the seed is revealed. Every result has a verify page that re-runs every check in your own browser.'],
            ['What is site credit?', 'Credit from instant wins, clearance bonuses and winner photos. Use it at checkout alongside at least one ticket paid by card. Prize credit lasts {credit_days} days. It has no cash value.'],
            ['What is Vault Clearance?', 'Earn {points_per_pound} points per £1 on paid entries. Silver and Gold unlock bonus credit and 24-hour early access to The Vault and The Safe.'],
            ['Is there a free way to enter?', 'Yes. Every paid drop has a free postal entry route, and the Launch Special is free to enter online.'],
            ['When will I get my prize?', 'Once you confirm delivery details and ID in My Wins, we verify and dispatch. You can track progress in your account.'],
        ];
        DB::table('faqs')->insert(collect($faqs)->map(fn ($f, $i) => ['question' => $f[0], 'answer' => $f[1], 'sort' => $i, 'active' => true, 'created_at' => $now, 'updated_at' => $now])->all());
    }

    public function down(): void
    {
        Schema::table('competitions', fn (Blueprint $t) => $t->dropConstrainedForeignId('category_id'));
        Schema::dropIfExists('banners');
        Schema::dropIfExists('faqs');
        Schema::dropIfExists('categories');
    }
};
