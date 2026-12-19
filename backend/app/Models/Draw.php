<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Draw extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['seed']; // only exposed once drawn (see resource)

    protected function casts(): array
    {
        return ['drawn_at' => 'datetime', 'unawarded' => 'boolean', 'revealed_at' => 'datetime', 'announce_after' => 'datetime', 'announced_at' => 'datetime', 'reveal_on_draw' => 'boolean'];
    }

    /** The result is public on the site: the winner has been announced, or there is no winner to hold back. */
    public function isAnnounced(): bool
    {
        return (bool) $this->drawn_at && ($this->announced_at !== null || $this->unawarded);
    }

    /** The winner may be shown on the live draw screen. */
    public function isRevealed(): bool
    {
        return (bool) $this->drawn_at && ($this->revealed_at !== null || $this->isAnnounced());
    }

    public function competition(): BelongsTo { return $this->belongsTo(Competition::class); }
    public function winningTicket(): BelongsTo { return $this->belongsTo(Ticket::class, 'winning_ticket_id'); }
}
