<?php

namespace Database\Seeders;

use App\Models\Competition;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Ticket;
use App\Models\User;
use App\Services\CheckoutService;
use App\Services\EntryService;
use App\Services\VerityBridge;
use App\Support\LaunchContent;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RaffleLabs\Verity\Facades\Verity;

/**
 * Launch content from the V2 designs plus a little demo activity.
 * Run with: php artisan migrate:fresh --seed
 */
class DatabaseSeeder extends Seeder
{
    public function run(EntryService $entries, CheckoutService $checkout): void
    {
        $img = fn (string $f) => '/images/'.$f;
        $vaultBundles = [['qty' => 3, 'price_pence' => 999], ['qty' => 5, 'price_pence' => 1649], ['qty' => 10, 'price_pence' => 3199]];
        $safeBundles = [['qty' => 3, 'price_pence' => 569], ['qty' => 5, 'price_pence' => 929], ['qty' => 10, 'price_pence' => 1799]];
        $rapidBundles = [['qty' => 3, 'price_pence' => 429], ['qty' => 5, 'price_pence' => 699], ['qty' => 10, 'price_pence' => 1349]];

        if (app()->environment('production') && (! env('ADMIN_EMAIL') || ! env('ADMIN_PASSWORD') || env('ADMIN_PASSWORD') === 'ChangeMe!2026')) {
            throw new \RuntimeException('Set ADMIN_EMAIL and a strong ADMIN_PASSWORD in .env before seeding production.');
        }
        $admin = User::query()->create(['name' => 'Vault Admin', 'first_name' => 'Vault', 'last_name' => 'Admin', 'username' => 'vaultadmin', 'email' => env('ADMIN_EMAIL', 'admin@cybertechvaults.co.uk'), 'password' => env('ADMIN_PASSWORD', 'ChangeMe!2026'), 'date_of_birth' => '1990-01-01']);
        $admin->forceFill(['is_admin' => true])->save();

        $vault = Competition::create([
            'type' => 'vault', 'slug' => 'vault-drop-14-the-sentinel-rig', 'title' => 'Vault Drop #14: The Sentinel Rig',
            'subtitle' => 'Custom liquid-cooled flagship gaming PC. [Final hardware specification to be confirmed]',
            'description' => 'The flagship Vault Drop: a custom liquid-cooled gaming PC, built and stress-tested before it ships. Drawn live on stream when the timer ends or all 2,000 tickets sell, whichever comes first.',
            'image_url' => $img('vault-door-square.webp'),
            'specs' => [['k' => 'GRAPHICS', 'v' => '[GPU to be confirmed]'], ['k' => 'PROCESSOR', 'v' => '[CPU to be confirmed]'], ['k' => 'COOLING', 'v' => 'Custom liquid-cooled loop'], ['k' => 'MEMORY', 'v' => '[To confirm]'], ['k' => 'STORAGE', 'v' => '[To confirm]'], ['k' => 'CASE & PSU', 'v' => '[To confirm]']],
            'price_pence' => 349, 'max_tickets' => 2000, 'max_per_user' => 200, 'bundles' => $vaultBundles,
            'status' => 'live', 'opens_at' => now()->subDays(4), 'early_access_hours' => 24,
            'closes_at' => now()->addDays(3)->addHours(12), 'draw_at' => now()->addDays(3)->addHours(12),
            'skill_question' => 'Which component renders a PC\'s graphics?', 'skill_options' => ['GPU', 'PSU', 'SSD'], 'skill_answer' => 0,
            'cash_alternative_pence' => 250000, 'featured' => true, 'sort' => 1,
        ]);

        $safe = Competition::create(array_merge([
            'type' => 'safe',
            'subtitle' => 'Scratch keycard instant wins · weekly draw',
            'price_pence' => 199, 'max_tickets' => 1500, 'max_per_user' => 150, 'bundles' => $safeBundles,
            'status' => 'live', 'opens_at' => now()->subDays(2), 'early_access_hours' => 24,
            'closes_at' => now()->addDays(5)->addHours(4), 'draw_at' => now()->addDays(5)->addHours(4),
            'skill_question' => 'How many sides does a hexagon have?', 'skill_options' => ['Five', 'Six', 'Eight'], 'skill_answer' => 1,
            'featured' => true, 'sort' => 2,
        ], array_map(fn ($v) => is_string($v) && str_starts_with($v, '[') ? json_decode($v, true) : $v, LaunchContent::safeDropOne())));
        $entries->seedInstantWins($safe, [
            ['name' => 'GravaStar Mercury M2 Mouse', 'image_url' => $img('prize-mercury-m2.webp')],
            ['name' => 'GravaStar Alpha65 Charger', 'image_url' => $img('prize-gravastar-charger.webp')],
            ['name' => 'SteelSeries Arctis Nova 1', 'image_url' => $img('prize-arctis-nova1.webp')],
            ['name' => 'Xbox Wireless Controller', 'image_url' => $img('prize-xbox-controller.webp')],
            ['name' => 'HyperX SoloCast Mic', 'image_url' => $img('prize-hyperx-mic.webp')],
            ['name' => '£25 site credit', 'type' => 'credit', 'value_pence' => 2500, 'count' => 3],
            ['name' => '£10 site credit', 'type' => 'credit', 'value_pence' => 1000, 'count' => 10],
        ]);

        $free = Competition::create([
            'type' => 'free', 'slug' => 'launch-special-asus-rog-xbox-ally', 'title' => 'Launch Special: ASUS ROG Xbox Ally', 'prize_name' => 'ASUS ROG Xbox Ally',
            'subtitle' => 'Handheld gaming console, plus 75 instant site-credit drops hidden in the draw. Up to 3,000 free entries.',
            'description' => 'Claim one free ticket per account, up to 3,000 entries in total. Drawn live on stream when the countdown ends, or earlier if every entry is claimed.',
            'image_url' => $img('prize-rog-ally.webp'),
            'price_pence' => 0, 'max_tickets' => null, 'instant_win_range' => 3000, 'max_per_user' => 1,
            'status' => 'live', 'opens_at' => now()->subDay(), 'closes_at' => now()->addDays(6)->addHours(18), 'draw_at' => now()->addDays(6)->addHours(18),
            'skill_question' => 'Which company makes the ROG Xbox Ally?', 'skill_options' => ['ASUS', 'Sony', 'Nintendo'], 'skill_answer' => 0,
            'sort' => 3,
        ]);
        $entries->seedInstantWins($free, [
            ['name' => '£2 site credit', 'type' => 'credit', 'value_pence' => 200, 'count' => 60],
            ['name' => '£5 site credit', 'type' => 'credit', 'value_pence' => 500, 'count' => 15],
        ]);

        $rapid = [
            ['GravaStar Pro Gaming Set', 'prize-gravastar-set.webp', 350, 1, 9],
            ['SteelSeries Arctis Nova Pro Wireless', 'prize-arctis-nova-pro.webp', 300, 2, 15],
            ['SteelSeries Apex Pro Gen 3', 'prize-apex-pro.webp', 300, 2, 22],
            ['Razer Wolverine V3 Pro', 'prize-razer-wolverine.webp', 250, 0, 21],
        ];
        $rapidComps = [];
        foreach ($rapid as $i => [$title, $file, $cap, $days, $hours]) {
            $rapidComps[] = Competition::create([
                'type' => 'rapid', 'slug' => 'rapid-'.str($title)->slug(), 'title' => $title,
                'subtitle' => 'Rapid Extraction · Drop 0'.($i + 1), 'image_url' => $img($file),
                'description' => 'Fast-turnaround drop. Drawn live on stream as soon as the timer ends.',
                'price_pence' => 149, 'max_tickets' => $cap, 'max_per_user' => 50, 'bundles' => $rapidBundles,
                'status' => 'live', 'opens_at' => now()->subDay(), 'closes_at' => now()->addDays($days)->addHours($hours), 'draw_at' => now()->addDays($days)->addHours($hours),
                'skill_question' => 'What does "PC" stand for?', 'skill_options' => ['Personal computer', 'Private console', 'Power cable'], 'skill_answer' => 0,
                'sort' => 10 + $i,
            ]);
        }

        // A Silver-and-Gold early-access drop: Bronze sees an unlock countdown.
        Competition::create([
            'type' => 'vault', 'slug' => 'vault-drop-15', 'title' => 'Vault Drop #15: [Prize to be announced]',
            'subtitle' => 'Silver & Gold early access', 'image_url' => $img('vault-door-round.webp'),
            'price_pence' => 349, 'max_tickets' => 2000, 'bundles' => $vaultBundles,
            'status' => 'live', 'opens_at' => now()->addHours(23)->addMinutes(14), 'early_access_hours' => 24,
            'closes_at' => now()->addDays(10), 'draw_at' => now()->addDays(10),
            'skill_question' => 'Which part keeps a PC cool?', 'skill_options' => ['Radiator', 'Webcam', 'Monitor'], 'skill_answer' => 0, 'sort' => 5,
        ]);

        // Past drop with a completed, verifiable draw.
        $past = Competition::create([
            'type' => 'vault', 'slug' => 'vault-drop-13-the-obsidian-rig', 'title' => 'Vault Drop #13: The Obsidian Rig',
            'image_url' => $img('vault-door-round.webp'), 'price_pence' => 349, 'max_tickets' => 1800, 'bundles' => $vaultBundles,
            'status' => 'live', 'opens_at' => now()->subDays(20), 'closes_at' => now()->addDay(), 'draw_at' => now()->subDays(6),
            'skill_question' => 'Which component renders a PC\'s graphics?', 'skill_options' => ['GPU', 'PSU', 'SSD'], 'skill_answer' => 0,
        ]);

        DiscountCode::create(['code' => 'LAUNCH10', 'type' => 'percent', 'value' => 10, 'max_uses' => 500]);

        // Every live drop is published to RaffleLabs Verity: seed committed, instant-win table fixed.
        Competition::query()->where('status', 'live')->orderBy('id')->each(fn (Competition $c) => app(VerityBridge::class)->ensurePublished($c));

        // Demo players and activity: always locally; on a server only when DEMO_ACTIVITY=true (preview/staging).
        $production = app()->environment('production');
        if ($production && ! filter_var(env('DEMO_ACTIVITY', false), FILTER_VALIDATE_BOOL)) {
            return;
        }
        // On a server the demo accounts get unguessable passwords, so nobody can sign in as them.
        $demoPassword = $production ? Str::random(40) : 'password';

        $names = [['Ryan', 'K', 'vaultbreaker_ryan'], ['Sophie', 'M', 'sophieplays'], ['Jamie', 'T', 'jt_extracts'], ['Priya', 'S', 'priya_gg'], ['Callum', 'R', 'cal_r'], ['Megan', 'L', 'megz_loot']];
        $players = collect($names)->map(fn ($n) => User::query()->create(['name' => "$n[0] $n[1]", 'first_name' => $n[0], 'last_name' => $n[1], 'username' => $n[2], 'email' => strtolower($n[0]).'@example.com', 'password' => $demoPassword, 'date_of_birth' => '1995-05-05']));

        $demo = User::query()->create(['name' => 'Demo Player', 'first_name' => 'Demo', 'last_name' => 'Player', 'username' => 'demo_player', 'email' => 'player@example.com', 'password' => $demoPassword, 'date_of_birth' => '1994-03-14']);

        // Seed orders skip the payment page and are fulfilled directly.
        $buy = function (User $u, Competition $c, int $qty) use ($checkout) {
            $line = $c->priceFor($qty);
            $o = Order::create(['user_id' => $u->id, 'reference' => 'CTV-'.strtoupper(Str::random(8)), 'subtotal_pence' => $line, 'total_pence' => $line, 'gateway' => 'seed', 'created_at' => now()->subHours(rand(1, 72))]);
            $o->items()->create(['competition_id' => $c->id, 'quantity' => $qty, 'line_pence' => $line, 'skill_answer' => $c->skill_answer, 'skill_correct' => true]);
            $checkout->fulfil($o, 'SEED');
        };
        foreach ($players as $i => $p) {
            $buy($p, $vault, [10, 5, 10, 3, 10, 5][$i] * 12);
            $buy($p, $safe, [10, 10, 5, 10, 3, 10][$i] * 13);
            foreach ($rapidComps as $j => $rc) {
                $buy($p, $rc, [10, 5, 3, 10][($i + $j) % 4] + 10);
            }
            $entries->issue($free, $p, 1);
            $buy($p, $past, 120);
        }
        $buy($demo, $vault, 10);
        $buy($demo, $safe, 10);
        $buy($demo, $rapidComps[0], 5);

        // Extra demo drops so the preview feels busy: one nearly sold out, one ending within hours,
        // and a Rapid drop drawn yesterday so the results page has more than one draw.
        $mkRapid = fn (string $title, string $file, int $cap, $closes, int $sort) => Competition::create([
            'type' => 'rapid', 'slug' => 'rapid-'.str($title)->slug(), 'title' => $title,
            'subtitle' => 'Rapid Extraction', 'image_url' => $img($file),
            'description' => 'Fast-turnaround drop. Drawn live on stream as soon as the timer ends.',
            'price_pence' => 149, 'max_tickets' => $cap, 'max_per_user' => 50, 'bundles' => $rapidBundles,
            'status' => 'live', 'opens_at' => now()->subDays(2), 'closes_at' => $closes, 'draw_at' => $closes,
            'skill_question' => 'What does "PC" stand for?', 'skill_options' => ['Personal computer', 'Private console', 'Power cable'], 'skill_answer' => 0,
            'sort' => $sort,
        ]);
        $almostGone = $mkRapid('HyperX SoloCast Mic', 'prize-hyperx-mic.webp', 150, now()->addDays(1)->addHours(4), 14);
        $endingSoon = $mkRapid('Xbox Wireless Controller', 'prize-xbox-controller.webp', 200, now()->addHours(3)->addMinutes(20), 15);
        $drawnRapid = $mkRapid('SteelSeries Arctis Nova 1', 'prize-arctis-nova1.webp', 120, now()->addDay(), 16);
        foreach ($players as $i => $p) {
            $buy($p, $almostGone, [30, 25, 20, 25, 18, 20][$i]);
            $buy($p, $endingSoon, [20, 15, 10, 20, 12, 18][$i]);
            $buy($p, $drawnRapid, [20, 20, 15, 20, 15, 20][$i]);
        }

        // Reveal everyone's keycards except the demo player's, so the board shows breaches.
        Ticket::query()->where('user_id', '!=', $demo->id)->update(['revealed_at' => now()]);

        // Demo history: two drops drawn through Verity's live draw (the admin "Run draw" route). An early close
        // keeps the draw tied to the advertised closing time; a live draw commits the next drand round instead,
        // so on servers (drand) the scheduler draws them about a minute after seeding. Locally they're drawn now.
        foreach ([$past, $drawnRapid] as $c) {
            Verity::liveDraw($c->fresh()->verity_ref, 'Preview: demo drop drawn to show a completed draw');
            if (config('verity.beacon') === 'local' && Verity::competition($c->fresh()->verity_ref)->status !== 'drawn') {
                Verity::draw($c->fresh()->verity_ref);
            }
            app(VerityBridge::class)->sync($c->fresh());
        }
    }
}
