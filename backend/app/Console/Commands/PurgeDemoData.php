<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * One-off, before launch: removes the demo drops, the demo players and everything they did, and empties the
 * Verity tables so the draw record starts again from zero. Keeps staff accounts, draft drops, waitlist sign-ups,
 * settings, categories, FAQs, banners, discount codes and the admin audit log.
 *
 * Shows what it would remove unless run with --force. Take a database backup first.
 */
class PurgeDemoData extends Command
{
    protected $signature = 'ctv:purge-demo {--force : Actually delete (without this it only reports)}';

    protected $description = 'Pre-launch: remove demo drops, demo players and their activity, and reset the Verity record';

    public function handle(): int
    {
        $keepUsers = DB::table('users')->where('is_admin', true)->pluck('id')->all();
        $goUsers = DB::table('users')->where('is_admin', false)->get(['id', 'username', 'email']);
        // Only fake accounts may go: example addresses from the seeder, and the solicitor's test login.
        $unexpected = $goUsers->reject(fn ($u) => preg_match('/@example\.(com|co\.uk|org)$/i', $u->email) || $u->username === 'sprintlaw_test');
        if ($unexpected->isNotEmpty()) {
            $this->error('Stopping: these accounts are not staff and do not look like demo accounts: '.$unexpected->pluck('username')->implode(', '));

            return self::FAILURE;
        }
        if (! $keepUsers) {
            $this->error('Stopping: no staff account found to keep.');

            return self::FAILURE;
        }
        // Drafts that were never published stay (the real launch drops); every published drop is demo.
        $keepComps = DB::table('competitions')->where('status', 'draft')->whereNull('verity_ref')->pluck('id')->all();
        $goComps = DB::table('competitions')->whereNotIn('id', $keepComps)->get(['id', 'title', 'status']);
        $verity = collect(DB::select('show tables'))->map(fn ($r) => array_values((array) $r)[0])->filter(fn ($t) => str_starts_with($t, 'verity_'))->values();

        $goUserIds = $goUsers->pluck('id')->all();
        $plan = [
            'competitions' => fn () => DB::table('competitions')->whereNotIn('id', $keepComps),
            'prize_claims' => fn () => DB::table('prize_claims'),
            'draws' => fn () => DB::table('draws'),
            'tickets' => fn () => DB::table('tickets'),
            'order_items' => fn () => DB::table('order_items'),
            'orders' => fn () => DB::table('orders'),
            'instant_wins' => fn () => DB::table('instant_wins')->whereNotIn('competition_id', $keepComps),
            'wallet_transactions' => fn () => DB::table('wallet_transactions'),
            'omnisend_outbox' => fn () => DB::table('omnisend_outbox'),
            'sessions' => fn () => DB::table('sessions')->whereIn('user_id', $goUserIds),
            'personal_access_tokens' => fn () => DB::table('personal_access_tokens')->whereIn('tokenable_id', $goUserIds),
            'password_reset_tokens' => fn () => DB::table('password_reset_tokens')->whereIn('email', $goUsers->pluck('email')->all()),
            'users' => fn () => DB::table('users')->whereIn('id', $goUserIds),
        ];

        $this->info($this->option('force') ? 'REMOVING demo data' : 'DRY RUN: nothing will be deleted (add --force to delete)');
        $this->line('Drops to remove: '.$goComps->map(fn ($c) => "#{$c->id} {$c->title} ({$c->status})")->implode('; '));
        $this->line('Drops kept: '.DB::table('competitions')->whereIn('id', $keepComps)->pluck('title')->implode('; '));
        $this->line('Accounts to remove: '.$goUsers->pluck('username')->implode(', '));
        $this->line('Accounts kept: '.DB::table('users')->whereIn('id', $keepUsers)->pluck('username')->implode(', '));
        foreach ($plan as $table => $q) {
            $this->line(sprintf('  %-24s %d rows', $table, $q()->count()));
        }
        foreach ($verity as $t) {
            $this->line(sprintf('  %-24s %d rows (all)', $t, DB::table($t)->count()));
        }
        $this->line('Kept untouched: waitlist_signups ('.DB::table('waitlist_signups')->count().'), settings, categories, faqs, banners, discount_codes, admin_audit');
        if (! $this->option('force')) {
            return self::SUCCESS;
        }

        // Verity guards its tables with database triggers (the audit log is append-only, drawn competitions are
        // frozen). Its own migrations lift them with drop() and put them back with install(); do the same here,
        // and always reinstall them, even if the removal fails.
        $guards = class_exists(\RaffleLabs\Verity\Support\IntegrityGuards::class) ? \RaffleLabs\Verity\Support\IntegrityGuards::class : null;
        $guards && $guards::drop();
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            DB::transaction(function () use ($plan, $verity, $keepUsers) {
                foreach ($plan as $q) {
                    $q()->delete();
                }
                foreach ($verity as $t) {
                    DB::table($t)->delete();
                }
                // Staff accounts start clean too: no leftover test credit or tier progress.
                DB::table('users')->whereIn('id', $keepUsers)->update(['wallet_pence' => 0, 'points' => 0, 'tier' => 'bronze']);
            });
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
            $guards && $guards::install();
        }
        if ($guards && ($missing = $guards::missing())) {
            $this->error('Verity guards missing after reinstall: '.implode(', ', $missing).'. Run php artisan migrate.');

            return self::FAILURE;
        }
        $guards && $this->info('Verity guards reinstalled.');
        Cache::flush();
        $this->info('Done. Remaining: '.DB::table('competitions')->count().' drops, '.DB::table('users')->count().' accounts, '.DB::table('tickets')->count().' tickets, '
            .$verity->sum(fn ($t) => DB::table($t)->count()).' Verity rows.');

        return self::SUCCESS;
    }
}
