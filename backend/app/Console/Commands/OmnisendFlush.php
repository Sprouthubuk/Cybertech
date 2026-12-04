<?php

namespace App\Console\Commands;

use App\Models\OmnisendOutbox;
use App\Models\User;
use App\Models\WaitlistSignup;
use App\Services\Omnisend;
use Illuminate\Console\Command;

class OmnisendFlush extends Command
{
    protected $signature = 'omnisend:flush {--limit= : Max sends this run} {--backfill : Queue a contact update for every player (and pre-launch sign-up not yet sent) first} {--prune : Delete sent rows older than 14 days}';
    protected $description = 'Send queued contact updates and events to Omnisend';

    public function handle(Omnisend $omnisend): int
    {
        if (! $omnisend->enabled()) { $this->warn('OMNISEND_API_KEY is not set; nothing sent.'); return self::SUCCESS; }
        if ($this->option('backfill')) {
            User::query()->where('is_admin', false)->lazyById(500)->each(fn (User $u) => $omnisend->syncContact($u));
            // Pre-launch sign-ups collected before the key was set.
            WaitlistSignup::query()->whereNull('omnisend_queued_at')->lazyById(500)->each(fn (WaitlistSignup $s) => $omnisend->queueWaitlist($s));
        }
        if ($this->option('prune')) {
            OmnisendOutbox::query()->whereNotNull('sent_at')->where('sent_at', '<', now()->subDays(14))->delete();
        }
        [$sent, $failed] = $omnisend->flush($this->option('limit') ? (int) $this->option('limit') : null);
        $this->info("Sent {$sent}, failed {$failed}.");
        return self::SUCCESS;
    }
}
