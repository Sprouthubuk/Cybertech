<?php

namespace App\Console\Commands;

use App\Services\VerityBridge;
use Illuminate\Console\Command;

/** Announces main-draw winners whose hold has ended: shortly after the live reveal, or at the fallback time. */
class AnnounceDraws extends Command
{
    protected $signature = 'ctv:announce-draws';
    protected $description = 'Announce drawn winners once revealed on the live draw (or at the fallback time)';

    public function handle(VerityBridge $verity): int
    {
        $this->info('Announced '.$verity->announceDue().' draw(s).');

        return self::SUCCESS;
    }
}
