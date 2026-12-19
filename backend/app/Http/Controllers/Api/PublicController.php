<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Competition;
use App\Models\ContactMessage;
use App\Models\Draw;
use App\Models\InstantWin;
use App\Models\PrizeClaim;
use App\Models\Setting;
use App\Models\Ticket;
use App\Notifications\StaffAlert;
use App\Services\CheckoutService;
use App\Services\TicketCodes;
use App\Services\TierService;
use App\Services\VerityBridge;
use App\Support\Mail;
use App\Support\Present;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use RaffleLabs\Verity\Engine\VerityException;
use RaffleLabs\Verity\Facades\Verity;

class PublicController extends Controller
{
    private function counted()
    {
        return Competition::query()->with('category:id,name,slug')->withCount(['tickets', 'instantWins', 'instantWins as instant_wins_left_count' => fn ($q) => $q->whereNull('ticket_id')]);
    }

    public function settings()
    {
        return ['settings' => Setting::allPublic(), 'tiers' => TierService::tiers()];
    }

    public function home(Request $r)
    {
        $user = $r->user('sanctum');
        $live = $this->counted()->whereIn('status', ['live'])->orderBy('sort')->get();
        $pick = fn ($type) => $live->where('type', $type)->sortByDesc('featured')->first();

        return [
            'vault' => ($v = $pick('vault')) ? Present::competition($v, $user, true) : null,
            'safe' => ($s = $pick('safe')) ? Present::competition($s, $user, true) : null,
            'free' => ($f = $pick('free')) ? Present::competition($f, $user) : null,
            'rapid' => $live->where('type', 'rapid')->values()->map(fn ($c) => Present::competition($c, $user)),
            'recent_breaches' => $this->recentBreaches(8),
            'stream_schedule' => Setting::get('stream_schedule'),
        ];
    }

    private function recentBreaches(int $n): array
    {
        return InstantWin::query()->whereNotNull('ticket_id')->with(['ticket.user', 'competition'])
            ->latest('won_at')->limit($n)->get()
            ->map(fn ($w) => ['prize_name' => $w->prize_name, 'image_url' => $w->image_url, 'competition' => $w->competition->title, 'winner' => Present::handle($w->ticket->user), 'code' => $w->ticket->code, 'won_at' => $w->won_at?->toIso8601String()])
            ->all();
    }

    /** Lightweight feed for the live ticker. */
    public function breaches()
    {
        return ['breaches' => $this->recentBreaches(12)];
    }

    public function competitions(Request $r)
    {
        $user = $r->user('sanctum');
        $q = $this->counted()->whereIn('status', ['live', 'closed']);
        if ($t = $r->query('type')) {
            $q->where('type', $t);
        }
        if ($cat = $r->query('category')) {
            $q->whereHas('category', fn ($w) => $w->where('slug', $cat)->where('active', true));
        }
        $sort = $r->query('sort', 'ending');
        $q->orderByRaw("case when status = 'live' then 0 else 1 end");
        match ($sort) {
            'price' => $q->orderBy('price_pence'),
            'newest' => $q->latest(),
            default => $q->orderByRaw('closes_at is null')->orderBy('closes_at'),
        };

        return ['competitions' => $q->get()->map(fn ($c) => Present::competition($c, $user))];
    }

    /**
     * Categories (with live drop counts), FAQs and showing banners. Cached briefly; admin edits clear it.
     * Only plain arrays go into the cache: the cache refuses to rebuild objects (cache.serializable_classes).
     */
    public function content()
    {
        return \Illuminate\Support\Facades\Cache::remember('public.content', 60, function () {
            $s = \App\Models\Setting::allPublic();
            $fill = fn (string $t) => strtr($t, ['{credit_days}' => (string) ($s['credit_expiry_days'] ?? 28), '{points_per_pound}' => (string) ($s['points_per_pound'] ?? 100)]);
            return [
                'categories' => \App\Models\Category::query()->where('active', true)->withCount(['competitions as live_count' => fn ($q) => $q->where('status', 'live')])->orderBy('sort')->orderBy('name')->get(['id', 'name', 'slug'])->toArray(),
                'faqs' => \App\Models\Faq::query()->where('active', true)->orderBy('sort')->get(['id', 'question', 'answer'])->map(fn ($f) => ['id' => $f->id, 'question' => $f->question, 'answer' => $fill($f->answer)])->values()->all(),
                'banners' => \App\Models\Banner::query()->showing()->orderBy('sort')->get(['id', 'title', 'subtitle', 'image_url', 'link_url', 'button_text'])->toArray(),
            ];
        });
    }

    public function competition(Request $r, string $slug)
    {
        $c = $this->counted()->where('slug', $slug)->where('status', '!=', 'draft')->firstOrFail();

        return ['competition' => Present::competition($c, $r->user('sanctum'), true)];
    }

    public function quote(Request $r, CheckoutService $checkout)
    {
        $data = $r->validate(['items' => 'array|max:50', 'items.*.competition_id' => 'required|integer', 'items.*.quantity' => 'required|integer|min:1|max:500', 'discount_code' => 'nullable|string', 'use_wallet' => 'boolean']);
        $user = $r->user('sanctum');
        $q = $checkout->quote($data['items'] ?? [], $user, $data['discount_code'] ?? null, (bool) ($data['use_wallet'] ?? false));

        return [
            'lines' => collect($q['lines'])->map(fn ($l) => [
                'competition' => Present::competition($l['competition'], $user, true),
                'quantity' => $l['quantity'],
                'line_pence' => $l['line_pence'],
                'saving_pence' => $l['saving_pence'],
                'block' => $l['block'],
            ]),
            'subtotal_pence' => $q['subtotal_pence'],
            'discount_pence' => $q['discount_pence'],
            'wallet_pence' => $q['wallet_pence'],
            'total_pence' => $q['total_pence'],
            'min_cash_with_credit_pence' => $q['min_cash_with_credit_pence'],
            'wallet_capped' => $q['wallet_capped'],
            'card_route' => $q['card_route'],
            'card_reason' => $q['card_reason'],
            'credit_left_pence' => $q['credit_left_pence'] ?? null,
        ];
    }

    public function results()
    {
        $drawn = Competition::query()->with(['draw.winningTicket.user', 'draw.competition'])->whereHas('draw', fn ($q) => $q->whereNotNull('drawn_at'))->get()
            ->filter(fn ($c) => $c->draw->isAnnounced()) // sealed until the winner has been announced
            ->sortByDesc(fn ($c) => $c->draw->drawn_at)->values()
            ->map(fn ($c) => ['competition' => ['title' => $c->title, 'slug' => $c->slug, 'type' => $c->type, 'image_url' => $c->image_url, 'max_tickets' => $c->max_tickets], 'draw' => Present::draw($c->draw)]);
        $upcoming = Competition::query()->where('status', 'live')->whereNotNull('draw_at')->orderBy('draw_at')->with('draw')->get()
            ->map(fn ($c) => ['title' => $c->title, 'slug' => $c->slug, 'type' => $c->type, 'draw_at' => $c->draw_at->toIso8601String(), 'method' => $c->draw_method, 'seed_hash' => $c->draw?->seed_hash, 'verity_ref' => $c->verity_ref, 'verify_url' => VerityBridge::verifyUrl($c->verity_ref)]);

        return ['completed' => $drawn, 'upcoming' => $upcoming];
    }

    /** Valid entries of a drawn drop in draw order, so anyone can map the winning index to a ticket. */
    public function entries(string $slug)
    {
        $c = Competition::query()->where('slug', $slug)->with('draw')->firstOrFail();
        abort_unless($c->draw?->drawn_at, 404);
        $rows = ['index,ticket_number'];
        Ticket::query()->where('competition_id', $c->id)->where('is_valid', true)->orderBy('number')->pluck('number')
            ->each(function ($n, $i) use (&$rows) {
                $rows[] = $i.','.$n;
            });

        return response(implode("\n", $rows)."\n", 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$c->slug.'-entries.csv"',
        ]);
    }

    public function verify(string $code)
    {
        $norm = TicketCodes::normalise($code);
        $t = $norm ? Ticket::query()->where('code', $norm)->with(['competition.draw', 'instantWin', 'user'])->first() : null;
        if (! $t) {
            return response()->json(['found' => false], 404);
        }

        $draw = $t->competition->draw;
        // The result is only given once the winner has been announced (the Verity verify page is the public record).
        $drawn = $draw && $draw->isAnnounced();
        $isWinner = $drawn && ! $draw->unawarded && $draw->winning_ticket_id === $t->id;

        return [
            'found' => true,
            'code' => $t->code,
            'number' => $t->number,
            'competition' => $t->competition->title,
            'holder' => Present::handle($t->user),
            'is_valid' => $t->is_valid,
            'issued_at' => $t->created_at->toIso8601String(),
            'instant_win' => $t->revealed_at && $t->instantWin ? $t->instantWin->prize_name : null,
            'draw_status' => $drawn ? ($isWinner ? 'winner' : 'not_drawn_winner') : 'pending',
            // Re-check the whole draw (seed, drand round, entries, winner) on the Verity verify page.
            'verity_ref' => $t->competition->verity_ref,
            'verify_url' => VerityBridge::verifyUrl($t->competition->verity_ref),
            'check' => $drawn ? [
                'seed' => $draw->seed,
                'seed_hash' => $draw->seed_hash,
                'entries' => $draw->entries_count,
                'beacon_round' => $draw->beacon_round,
                'winning_number' => $draw->winningTicket?->number,
            ] : null,
        ];
    }

    /**
     * Live draw screen state (the stream overlay polls this every few seconds). Cached for 2 seconds so a crowd of
     * viewers costs one engine read; the read itself draws the winner as soon as the committed drand round is out.
     */
    public function live(string $slug)
    {
        abort_unless(preg_match('/^[a-z0-9-]{1,120}$/', $slug) === 1, 404);
        $c = Competition::query()->where('slug', $slug)->whereIn('status', ['live', 'closed', 'drawn'])->first();
        abort_unless($c !== null, 404);
        $state = \Illuminate\Support\Facades\Cache::remember("live-draw:{$c->id}", 2, fn () => app(\App\Services\VerityBridge::class)->liveState($c));

        return response()->json(['data' => $state])->header('Cache-Control', 'no-store');
    }

    /** The public Verity verification record for a drop (re-checked in the visitor's browser on /verify/{ref}). */
    public function verification(string $ref)
    {
        abort_unless(preg_match('/^[A-Za-z0-9-]{1,60}$/', $ref) === 1, 404);
        abort_unless(Competition::query()->where('verity_ref', $ref)->exists(), 404);
        try {
            $record = Verity::verification($ref);
        } catch (VerityException) {
            abort(404);
        }

        return response()->json(['data' => $record])->header('Cache-Control', 'public, max-age=30');
    }

    public function winners()
    {
        $claims = PrizeClaim::query()->with(['user', 'ticket', 'competition'])->latest()->limit(60)->get();

        return [
            'featured' => $claims->where('photo_status', 'approved')->where('photo_featured', true)->values()->map(fn ($c) => Present::claim($c)),
            'winners' => $claims->map(fn ($c) => Present::claim($c)),
            'stats' => [
                'prizes_won' => PrizeClaim::query()->count() + InstantWin::query()->whereNotNull('ticket_id')->where('prize_type', 'credit')->count(),
                'credit_paid_pence' => (int) InstantWin::query()->whereNotNull('ticket_id')->where('prize_type', 'credit')->sum('value_pence'),
                'draws_completed' => Draw::query()->whereNotNull('drawn_at')->where(fn ($q) => $q->whereNotNull('announced_at')->orWhere('unawarded', true))->count(),
            ],
        ];
    }

    public function contact(Request $r)
    {
        $data = $r->validate(['name' => 'required|string|max:120', 'email' => 'required|email', 'topic' => 'nullable|string|max:60', 'order_reference' => 'nullable|string|max:40', 'message' => 'required|string|max:5000']);
        $msg = ContactMessage::create($data);
        Mail::safely(fn () => Notification::route('mail', Setting::get('support_email'))
            ->notify(new StaffAlert('Website enquiry: '.($msg->topic ?: 'General'), ['From: '.$msg->name.' <'.$msg->email.'>', 'Order: '.($msg->order_reference ?: 'n/a'), $msg->message], $msg->email)));

        return response()->json(['ok' => true], 201);
    }
}
