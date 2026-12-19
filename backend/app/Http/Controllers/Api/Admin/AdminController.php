<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Competition;
use App\Models\ContactMessage;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\PrizeClaim;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\DrawService;
use App\Services\EntryService;
use App\Services\Omnisend;
use App\Services\VerityBridge;
use App\Services\WalletService;
use App\Support\Present;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RaffleLabs\Verity\Engine\VerityException;
use RaffleLabs\Verity\Facades\Verity;
use RuntimeException;

class AdminController extends Controller
{
    // ---------- Dashboard & reports ----------

    /** Prize image upload for drops and instant wins. Re-encoded server-side is not needed: only real JPG/PNG/WebP pass the mimes check. */
    public function upload(Request $r)
    {
        $r->validate(['image' => 'required|file|mimes:jpg,jpeg,png,webp|mimetypes:image/jpeg,image/png,image/webp|max:8192|dimensions:max_width=6000,max_height=6000']);
        $file = $r->file('image');
        $id = \Illuminate\Support\Str::uuid()->toString();
        // Phone and camera photos are often 4000px and several MB: shrink to 1600px WebP so drop pages stay fast.
        // Transparent PNG/WebP cut-outs keep their transparency. Falls back to the original if GD can't read it.
        $webp = $this->optimisedWebp($file->getRealPath());
        if ($webp !== null) {
            \Illuminate\Support\Facades\Storage::disk('local')->put("prize-images/$id.webp", $webp);
            return ['url' => "/media/prize-images/$id.webp"];
        }
        $name = $id.'.'.strtolower($file->extension() === 'jpeg' ? 'jpg' : $file->extension());
        $file->storeAs('prize-images', $name, 'local');

        return ['url' => '/media/prize-images/'.$name];
    }

    private function optimisedWebp(string $path, int $max = 1600): ?string
    {
        if (! function_exists('imagewebp') || ! ($info = @getimagesize($path))) return null;
        [$w, $h, $type] = $info;
        $src = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            IMAGETYPE_WEBP => @imagecreatefromwebp($path),
            default => false,
        };
        if (! $src) return null;
        if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            // Phone photos are stored sideways with an orientation flag: turn them the right way up.
            $o = (int) (@exif_read_data($path)['Orientation'] ?? 1);
            $rot = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
            if ($rot && ($r = imagerotate($src, $rot, 0))) { imagedestroy($src); $src = $r; [$w, $h] = [imagesx($src), imagesy($src)]; }
        }
        $scale = min(1, $max / max($w, $h));
        $nw = max(1, (int) round($w * $scale)); $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        $ok = imagewebp($dst, null, 84);
        $data = ob_get_clean();
        imagedestroy($src); imagedestroy($dst);

        return $ok && $data ? $data : null;
    }

    public function dashboard(Request $r)
    {
        $period = in_array($r->query('period'), ['today', '7d', '30d'], true) ? $r->query('period') : 'today';
        $uk = now('Europe/London');
        $from = match ($period) { 'today' => $uk->toDateString(), '7d' => $uk->copy()->subDays(6)->toDateString(), default => $uk->copy()->subDays(29)->toDateString() };
        $reports = app(\App\Services\Reports\ReportService::class);
        $sales = $reports->run('sales', $from, $uk->toDateString());
        $trend = $reports->run('sales', $uk->copy()->subDays(13)->toDateString(), $uk->toDateString())['series'];
        $newPlayers = collect($reports->run('players', $from, $uk->toDateString())['summary'])->firstWhere('key', 'new');
        $kpis = collect($sales['summary'])->whereIn('key', ['gross', 'card', 'orders', 'aov', 'buyers', 'tickets'])->values()->push($newPlayers);

        $paid = Order::query()->where('status', 'paid');
        $today = (clone $paid)->where('paid_at', '>=', now()->startOfDay());
        $live = Competition::query()->where('status', 'live')->withCount('tickets')->orderBy('closes_at')->get();

        return [
            'stats' => [
                'revenue_today_pence' => (int) (clone $today)->sum('subtotal_pence'),
                'orders_today' => (clone $today)->count(),
                'revenue_month_pence' => (int) (clone $paid)->where('paid_at', '>=', now()->startOfMonth())->sum('subtotal_pence'),
                'tickets_today' => Ticket::query()->where('created_at', '>=', now()->startOfDay())->count(),
                'players' => User::query()->count(),
                'new_players_today' => User::query()->where('created_at', '>=', now()->startOfDay())->count(),
                'claims_pending' => PrizeClaim::query()->where('status', 'pending')->count(),
                'photos_pending' => PrizeClaim::query()->where('photo_status', 'pending')->count(),
                'refunds_due' => Order::query()->where('status', 'refund_due')->count(),
                'wallet_liability_pence' => (int) User::query()->sum('wallet_pence'),
            ],
            'live' => $live->map(fn ($c) => Present::competition($c)),
            'recent_orders' => Order::query()->with(['user', 'items.competition'])->latest()->limit(8)->get()->map(fn ($o) => $this->orderRow($o)),
            'upcoming_draws' => Competition::query()->where('status', 'live')->whereNotNull('draw_at')->orderBy('draw_at')->limit(5)->get(['id', 'title', 'type', 'draw_at']),
            'period' => $period,
            'kpis' => $kpis,
            'trend' => $trend,
            'attention' => $this->attention(),
        ];
    }

    /** Everything waiting on a person, most urgent first. Only items with something to do are returned. */
    private function attention(): array
    {
        $items = [];
        $add = function (string $level, int $count, string $label, string $href) use (&$items) { if ($count > 0) $items[] = compact('level', 'count', 'label', 'href'); };

        $add('critical', Order::query()->where('status', 'refund_due')->count(), 'card refunds needed (paid after the order expired)', '/admin/orders?status=refund_due');
        $add('critical', Competition::query()->where('type', '!=', 'free')->whereIn('status', ['live', 'closed'])->whereNotNull('draw_at')->where('draw_at', '<', now()->subHour())
            ->whereDoesntHave('draw', fn ($q) => $q->whereNotNull('drawn_at'))->count(), 'draws overdue by more than an hour', '/admin/draws');
        // Terms 7.2: a sold-out drop is drawn within 24 hours of selling out, with the new time announced.
        $soldOut = Competition::query()->whereIn('status', ['live', 'closed'])->whereNotNull('max_tickets')->where('type', '!=', 'free')
            ->whereDoesntHave('draw', fn ($q) => $q->whereNotNull('drawn_at'))->withCount('tickets')->withMax('tickets', 'created_at')->get()
            ->filter(function ($c) {
                if ($c->tickets_count < $c->max_tickets) return false;
                $deadline = \Illuminate\Support\Carbon::parse($c->tickets_max_created_at)->addDay();
                $earliest = $c->earliestCloseAt();
                if ($earliest && $earliest->gt($deadline)) $deadline = $earliest->copy()->addDay();
                return ! $c->draw_at || $c->draw_at->gt($deadline);
            });
        $add('critical', $soldOut->count(), 'sold-out drops need their draw time moved forward (within 24 hours of selling out). Entrants are emailed when you change it', '/admin/competitions?status=live');
        $add('warning', PrizeClaim::query()->whereNotNull('forfeit_requested_at')->whereNull('forfeited_at')->count(), 'forfeits waiting for a second admin to approve', '/admin/draws');
        $add('warning', PrizeClaim::query()->where('status', 'pending')->count(), 'prize claims to verify', '/admin/winners');
        $add('warning', \App\Models\ContactMessage::query()->whereNull('handled_at')->count(), 'unanswered messages', '/admin/messages');
        $add('warning', (int) DB::table('failed_jobs')->count(), 'background jobs failed (emails, draws). Check the server logs', '/admin/settings');
        $add('warning', \App\Models\OmnisendOutbox::query()->whereNull('sent_at')->where('attempts', '>=', 5)->count(), 'Omnisend updates failing to send', '/admin/settings#marketing');

        $safe = Competition::query()->where('status', 'live')->whereHas('instantWins')->withCount(['instantWins', 'instantWins as left_count' => fn ($q) => $q->whereNull('ticket_id')])->get()
            ->filter(fn ($c) => $c->instant_wins_count > 0 && $c->left_count / $c->instant_wins_count < 0.1);
        $add('info', $safe->count(), 'Safe drops with under 10% of instant wins left', '/admin/reports?type=instant');
        $slow = Competition::query()->where('status', 'live')->whereNotNull('max_tickets')->whereBetween('closes_at', [now(), now()->addDay()])->withCount('tickets')->get()
            ->filter(fn ($c) => $c->tickets_count / max(1, $c->max_tickets) < 0.5);
        $add('info', $slow->count(), 'drops closing within 24 hours under 50% sold', '/admin/reports?type=drops');
        $add('info', PrizeClaim::query()->where('photo_status', 'pending')->count(), 'winner photos to approve', '/admin/winners?photos=1');
        $add('info', Competition::query()->whereIn('status', ['live', 'scheduled'])->where('type', '!=', 'free')->whereNull('prize_cost_pence')->count(), 'live or scheduled drops without a prize cost (needed for profit reports)', '/admin/competitions');
        $exp = (int) \App\Models\WalletTransaction::query()->where('amount_pence', '>', 0)->where('remaining_pence', '>', 0)->whereNotNull('expires_at')->where('expires_at', '<=', now()->addDays(7))->sum('remaining_pence');
        if ($exp > 0) $items[] = ['level' => 'info', 'count' => null, 'label' => '£'.number_format($exp / 100, 2).' of player credit expires in the next 7 days', 'href' => '/admin/reports?type=finance'];

        return $items;
    }

    public function reports(Request $r)
    {
        $from = $r->date('from') ?? now()->subDays(30)->startOfDay();
        $rows = Competition::query()->withCount('tickets')->get()->map(function ($c) use ($from) {
            $items = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->where('orders.status', 'paid')->where('orders.paid_at', '>=', $from)->where('order_items.competition_id', $c->id);

            return ['title' => $c->title, 'type' => $c->type, 'tickets' => $c->tickets_count, 'max_tickets' => $c->max_tickets, 'gross_pence' => (int) $items->sum('order_items.line_pence')];
        });
        $byDay = Order::query()->where('status', 'paid')->where('paid_at', '>=', $from)->get()
            ->groupBy(fn ($o) => $o->paid_at->format('Y-m-d'))->map(fn ($g, $d) => ['date' => $d, 'gross_pence' => $g->sum('subtotal_pence'), 'orders' => $g->count()])->values();

        return [
            'from' => $from->toDateString(),
            'gross_pence' => (int) Order::query()->where('status', 'paid')->where('paid_at', '>=', $from)->sum('subtotal_pence'),
            'card_pence' => (int) Order::query()->where('status', 'paid')->where('paid_at', '>=', $from)->sum('total_pence'),
            'credit_used_pence' => (int) Order::query()->where('status', 'paid')->where('paid_at', '>=', $from)->sum('wallet_pence'),
            'discounts_pence' => (int) Order::query()->where('status', 'paid')->where('paid_at', '>=', $from)->sum('discount_pence'),
            'free_entries' => Ticket::query()->whereNull('order_id')->where('created_at', '>=', $from)->count(),
            'by_competition' => $rows,
            'by_day' => $byDay,
        ];
    }

    // ---------- Competitions ----------

    public function competitions(Request $r)
    {
        $q = Competition::query()->withCount(['tickets', 'instantWins', 'instantWins as instant_wins_left_count' => fn ($x) => $x->whereNull('ticket_id')])->latest();
        if ($s = $r->query('status')) {
            $q->where('status', $s);
        }
        if ($t = $r->query('type')) {
            $q->where('type', $t);
        }

        return ['competitions' => $q->get()->map(fn ($c) => Present::competition($c))];
    }

    public function competition(Competition $competition)
    {
        $competition->loadCount('tickets');

        return [
            'competition' => Present::competition($competition, null, true) + ['skill_answer' => $competition->skill_answer, 'instant_win_range' => $competition->instant_win_range, 'sort' => $competition->sort, 'prize_cost_pence' => $competition->prize_cost_pence],
        ];
    }

    private function competitionRules(?Competition $c = null): array
    {
        return [
            'type' => ['required', Rule::in(['vault', 'safe', 'rapid', 'free'])],
            'title' => 'required|string|max:160',
            'slug' => ['nullable', 'alpha_dash', Rule::unique('competitions', 'slug')->ignore($c?->id)],
            'subtitle' => 'nullable|string|max:200',
            'description' => 'nullable|string',
            'prize_name' => 'nullable|string|max:120',
            'image_url' => 'nullable|string|max:500',
            'gallery' => 'nullable|array|max:12',
            'gallery.*' => 'string|max:500',
            'specs' => 'nullable|array',
            'specs.*.k' => 'required|string|max:40',
            'specs.*.v' => 'required|string|max:200',
            'price_pence' => 'required|integer|min:0',
            'max_tickets' => 'nullable|integer|min:1',
            'max_per_user' => 'nullable|integer|min:1',
            'bundles' => 'nullable|array',
            'bundles.*.qty' => 'required|integer|min:1',
            'bundles.*.price_pence' => 'required|integer|min:0',
            'status' => ['required', Rule::in(['draft', 'live', 'closed', 'drawn'])],
            'opens_at' => 'nullable|date',
            'early_access_hours' => 'nullable|integer|min:0|max:168',
            'gold_only' => 'boolean',
            'closes_at' => 'nullable|date',
            'draw_at' => 'nullable|date',
            'postal_cutoff_at' => 'nullable|date',
            'skill_question' => 'required|string|max:255',
            'skill_options' => 'required|array|min:2|max:6',
            'skill_options.*' => 'required|string|max:120',
            'skill_answer' => 'required|integer|min:0',
            'cash_alternative_pence' => 'nullable|integer|min:0',
            'prize_cost_pence' => 'nullable|integer|min:0',
            'category_id' => 'nullable|integer|exists:categories,id',
            'instant_win_range' => 'nullable|integer|min:1',
            'draw_method' => 'nullable|string|max:60',
            'stream_url' => 'nullable|string|max:500',
            'featured' => 'boolean',
            'sort' => 'nullable|integer',
        ];
    }

    /** Terms 5.2(d): postal entries close when the drop closes, so a drop can't set its own earlier postal time. */
    private function checkPostalCutoff(array &$data, ?Competition $existing = null): void
    {
        $data['postal_cutoff_at'] = null;
    }

    public function storeCompetition(Request $r)
    {
        $data = $r->validate($this->competitionRules());
        $this->checkGoldOnly($data);
        $this->checkPostalCutoff($data);
        $data['slug'] = $data['slug'] ?? Str::slug($data['title']).'-'.Str::lower(Str::random(4));
        $data['early_access_hours'] = $data['early_access_hours'] ?? 0;
        $c = DB::transaction(function () use ($data) {
            $c = Competition::create($data);
            $this->publishIfLive($c);

            return $c;
        });

        return response()->json(['competition' => Present::competition($c->loadCount('tickets'), null, true)], 201);
    }

    public function updateCompetition(Request $r, Competition $competition)
    {
        $data = $r->validate($this->competitionRules($competition));
        $this->checkGoldOnly($data + ['type' => $competition->type]);
        $this->checkPostalCutoff($data, $competition);
        $oldDrawAt = $competition->draw_at;
        if ($competition->tickets()->exists() && isset($data['max_tickets']) && $data['max_tickets'] < $competition->tickets()->max('number')) {
            throw ValidationException::withMessages(['max_tickets' => 'Max tickets cannot be lower than tickets already issued.']);
        }
        if ($competition->verity_ref) {
            // Published to Verity: the terms the draw depends on are fixed. A later closing time is allowed
            // (recorded publicly with a reason); anything else needs a new drop.
            foreach (['max_tickets' => 'Ticket cap', 'price_pence' => 'Ticket price', 'max_per_user' => 'Max per player', 'instant_win_range' => 'Instant-win range'] as $k => $label) {
                if (array_key_exists($k, $data) && (string) $data[$k] !== (string) $competition->{$k}) {
                    throw ValidationException::withMessages([$k => "$label can't change once a drop is live: the draw is fixed to it. Close this drop and create a new one."]);
                }
            }
            // The form only shows minutes, so a closing time within the same minute is "unchanged" (keeps the exact one).
            if (! empty($data['closes_at']) && $competition->closes_at && Carbon::parse($data['closes_at'])->startOfMinute()->eq($competition->closes_at->copy()->startOfMinute())) {
                unset($data['closes_at']);
            }
            if (! empty($data['closes_at']) && $competition->closes_at && ! Carbon::parse($data['closes_at'])->eq($competition->closes_at)) {
                $new = Carbon::parse($data['closes_at']);
                if ($new->lt($competition->closes_at)) {
                    throw ValidationException::withMessages(['closes_at' => 'A live drop can only be extended, not closed earlier. Use "Run draw" to close it now.']);
                }
                try {
                    Verity::extend($competition->verity_ref, $new, $r->input('extend_reason') ?: 'Closing time extended by CyberTech Vaults');
                } catch (VerityException $e) {
                    throw ValidationException::withMessages(['closes_at' => $e->getMessage()]);
                }
            }
            if (isset($data['status']) && $data['status'] === 'draft') {
                throw ValidationException::withMessages(['status' => 'A published drop can\'t go back to draft.']);
            }
        }
        DB::transaction(function () use ($competition, $data) {
            $competition->update($data);
            $this->publishIfLive($competition);
        });
        // Terms 7.2 and 7.7: when a published drop's draw time changes, email everyone who has entered.
        if ($competition->published_at && $competition->draw_at && (! $oldDrawAt || ! $oldDrawAt->eq($competition->draw_at))
            && ! $competition->draw?->drawn_at) {
            $this->tellEntrantsNewDrawTime($competition);
        }

        return ['competition' => Present::competition($competition->loadCount('tickets'), null, true)];
    }

    /** Terms 10.5: Gold member draws are free to enter, one entry per Gold member. */
    private function checkGoldOnly(array $data): void
    {
        if (! empty($data['gold_only']) && ($data['type'] ?? null) !== 'free') {
            throw ValidationException::withMessages(['gold_only' => 'Gold member draws must be free to enter (competition terms 10.5). Make it a free draw (Launch Special type), or untick Gold-only.']);
        }
    }

    private function tellEntrantsNewDrawTime(Competition $c): void
    {
        $soldOut = $c->max_tickets && $c->tickets()->count() >= $c->max_tickets;
        \App\Models\User::query()->whereIn('id', $c->tickets()->select('user_id'))->whereNull('closed_at')->chunkById(500, function ($users) use ($c, $soldOut) {
            foreach ($users as $u) {
                \App\Support\Mail::safely(fn () => $u->notify(new \App\Notifications\DrawTimeChanged($c, $soldOut)));
            }
        });
    }

    /** A drop goes on sale through Verity: its seed commitment and instant-win table are fixed now. */
    private function publishIfLive(Competition $c): void
    {
        if ($c->status !== 'live' || $c->verity_ref) {
            return;
        }
        try {
            app(VerityBridge::class)->ensurePublished($c);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }
    }

    public function destroyCompetition(Competition $competition)
    {
        if ($competition->tickets()->exists()) {
            throw ValidationException::withMessages(['competition' => 'Drops with entries cannot be deleted. Close it instead.']);
        }
        if ($competition->verity_ref) {
            throw ValidationException::withMessages(['competition' => 'This drop has been published to the draw engine, so it stays on record. Close it instead.']);
        }
        $competition->delete();

        return ['ok' => true];
    }

    public function addInstantWins(Request $r, Competition $competition, EntryService $entries)
    {
        $data = $r->validate(['prizes' => 'required|array|min:1', 'prizes.*.name' => 'required|string', 'prizes.*.type' => 'required|in:physical,credit', 'prizes.*.value_pence' => 'nullable|integer|min:0', 'prizes.*.count' => 'required|integer|min:1|max:5000', 'prizes.*.image_url' => 'nullable|string']);
        try {
            $entries->seedInstantWins($competition, $data['prizes'], 'admin:'.$r->user()->id);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['prizes' => $e->getMessage()]);
        }

        return ['instant_wins' => $competition->instantWins()->count()];
    }

    public function postalEntry(Request $r, Competition $competition, EntryService $entries)
    {
        $data = $r->validate(['email' => 'required|email|exists:users,email', 'skill_answer' => 'required|integer']);
        $user = User::query()->where('email', strtolower($data['email']))->firstOrFail();
        // Postal entries follow the same rules as paid ones: only into a drop on sale, never for a player who is
        // self-excluded, cooling off or suspended.
        if ($competition->status !== 'live' || ($competition->closes_at && $competition->closes_at->isPast())) {
            throw ValidationException::withMessages(['email' => 'This drop is not open for entries.']);
        }
        if ($reason = $user->isBlockedFromPlay()) {
            throw ValidationException::withMessages(['email' => 'This player can\'t be entered: '.$reason]);
        }
        try {
            $ticket = $entries->issue($competition, $user, 1, null, (int) $data['skill_answer'] === $competition->skill_answer, true)->first();
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['email' => $e->getMessage()]);
        }

        return response()->json(['ticket' => Present::ticket($ticket->load(['competition', 'instantWin']))], 201);
    }

    // ---------- Draws ----------

    public function draws()
    {
        return [
            'draws' => Competition::query()->whereIn('status', ['live', 'closed', 'drawn'])->withCount(['tickets', 'tickets as valid_tickets_count' => fn ($q) => $q->where('is_valid', true)])
                ->with('draw.winningTicket.user')->orderBy('draw_at')->get()
                ->map(fn ($c) => ['id' => $c->id, 'slug' => $c->slug, 'title' => $c->title, 'type' => $c->type, 'status' => $c->status, 'draw_at' => $c->draw_at?->toIso8601String(), 'closes_at' => $c->closes_at?->toIso8601String(), 'entries' => $c->tickets_count, 'valid_entries' => $c->valid_tickets_count, 'method' => $c->draw_method,
                    'draw' => $c->draw ? Present::draw($c->draw, true) + ['redraw_round' => $c->draw->redraw_round, 'unawarded' => (bool) $c->draw->unawarded,
                        // Reveal hold: sealed until revealed on the live draw, announced shortly after (or at the fallback time).
                        'revealed_at' => $c->draw->revealed_at?->toIso8601String(), 'announced_at' => $c->draw->announced_at?->toIso8601String(), 'announce_after' => $c->draw->announce_after?->toIso8601String()] : null,
                    // Main-draw winners, newest first (a redraw adds a new one; the forfeited one stays on record).
                    'claims' => PrizeClaim::query()->with('user')->where('competition_id', $c->id)->where('source', 'main')->latest('id')->get()->map(fn ($pc) => $this->claimForfeitRow($pc))->all(),
                ]),
        ];
    }

    public function prepareDraw(Competition $competition, DrawService $draws)
    {
        return ['draw' => Present::draw($draws->prepare($competition), true)];
    }

    /** Link to the stream/video of a completed draw (shown on results and community pages). */
    public function setReplay(Request $r, Competition $competition)
    {
        $data = $r->validate(['replay_url' => 'nullable|url:https|max:255']);
        $draw = $competition->draw;
        if (! $draw?->drawn_at) {
            throw ValidationException::withMessages(['replay_url' => 'Add the replay once the draw has run.']);
        }
        $draw->update(['replay_url' => $data['replay_url'] ?: null]);

        return ['draw' => Present::draw($draw->fresh(), true)];
    }

    /** "Reveal winner" on the live draw: the stream screen shows the winner now, the announcement follows shortly after. */
    public function revealDraw(Competition $competition, \App\Services\VerityBridge $verity)
    {
        if (! $verity->reveal($competition)) {
            throw ValidationException::withMessages(['draw' => 'There is no drawn winner to reveal yet.']);
        }
        \Illuminate\Support\Facades\Cache::forget("live-draw:{$competition->id}");

        return ['draw' => Present::draw($competition->fresh()->draw, true)];
    }

    /** "Announce now": email the winner, open their claim and show the result on the site straight away. */
    public function announceDraw(Competition $competition, \App\Services\VerityBridge $verity)
    {
        if (! $verity->announce($competition)) {
            throw ValidationException::withMessages(['draw' => 'There is no drawn winner to announce yet.']);
        }
        \Illuminate\Support\Facades\Cache::forget("live-draw:{$competition->id}");

        return ['draw' => Present::draw($competition->fresh()->draw, true)];
    }

    public function runDraw(Competition $competition, DrawService $draws)
    {
        try {
            $draw = $draws->run($competition);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['draw' => $e->getMessage()]);
        }

        return ['draw' => Present::draw($draw->fresh(), true), 'status' => $draws->status($competition->fresh())];
    }

    /** Ask for a main-draw winner to be forfeited (with or without a redraw). A second admin must approve it. */
    public function requestForfeit(Request $r, PrizeClaim $claim)
    {
        $data = $r->validate(['mode' => 'required|in:redraw,forfeit', 'reason' => 'required|string|min:15|max:255']);
        if ($claim->source !== 'main' || $claim->status === 'forfeited') {
            throw ValidationException::withMessages(['claim' => 'Only an active main-draw winner can be forfeited.']);
        }
        if (in_array($claim->status, ['shipped', 'delivered'], true)) {
            throw ValidationException::withMessages(['claim' => 'This prize has already been sent.']);
        }
        $claim->forceFill(['forfeit_requested_by' => $r->user()->id, 'forfeit_mode' => $data['mode'], 'forfeit_reason' => trim($data['reason']), 'forfeit_requested_at' => now()])->save();

        return ['claim' => $this->claimForfeitRow($claim->fresh())];
    }

    /** The second admin approves: the forfeit (and redraw) is recorded publicly in the draw record. */
    public function approveForfeit(Request $r, PrizeClaim $claim, \App\Services\VerityBridge $verity)
    {
        if (! $claim->forfeit_requested_by || $claim->status === 'forfeited') {
            throw ValidationException::withMessages(['claim' => 'There is no forfeit waiting for approval.']);
        }
        if ((int) $claim->forfeit_requested_by === (int) $r->user()->id) {
            throw ValidationException::withMessages(['claim' => 'A different admin has to approve this (two-person rule).']);
        }
        try {
            $res = $verity->forfeitWinner($claim, $claim->forfeit_mode === 'redraw', $claim->forfeit_reason, 'admin:'.$claim->forfeit_requested_by, 'admin:'.$r->user()->id);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['claim' => $e->getMessage()]);
        }
        $claim->forceFill(['forfeit_approved_by' => $r->user()->id])->save();

        return ['claim' => $this->claimForfeitRow($claim->fresh()), 'redraw' => $res['redraw'], 'redraw_round' => $res['round']];
    }

    public function cancelForfeit(PrizeClaim $claim)
    {
        if ($claim->status === 'forfeited') throw ValidationException::withMessages(['claim' => 'Already forfeited.']);
        $claim->forceFill(['forfeit_requested_by' => null, 'forfeit_mode' => null, 'forfeit_reason' => null, 'forfeit_requested_at' => null])->save();

        return ['claim' => $this->claimForfeitRow($claim->fresh())];
    }

    private function claimForfeitRow(?PrizeClaim $c): ?array
    {
        if (! $c) return null;
        return [
            'id' => $c->id, 'status' => $c->status, 'player' => $c->user?->username, 'name' => trim(($c->user?->first_name ?? '').' '.($c->user?->last_name ?? '')), 'email' => $c->user?->email,
            'forfeit' => $c->forfeit_requested_by ? ['mode' => $c->forfeit_mode, 'reason' => $c->forfeit_reason, 'by' => $c->forfeit_requested_by, 'by_name' => User::find($c->forfeit_requested_by)?->username, 'at' => $c->forfeit_requested_at?->toIso8601String()] : null,
            'forfeited_at' => $c->forfeited_at?->toIso8601String(),
        ];
    }

    /** Countdown to the committed drand round, then the winner (polled by the admin draw screen). */
    public function drawStatus(Competition $competition, DrawService $draws)
    {
        $status = $draws->status($competition);

        return ['status' => $status, 'draw' => $competition->fresh()->draw ? Present::draw($competition->fresh()->draw, true) : null];
    }

    // ---------- Orders, players, wallet ----------

    private function orderRow(Order $o): array
    {
        return [
            'reference' => $o->reference, 'status' => $o->status, 'player' => $o->user?->username ?? $o->user?->email, 'user_id' => $o->user_id,
            'items' => $o->items->map(fn ($i) => $i->competition->title.' ×'.$i->quantity)->implode(', '),
            'subtotal_pence' => $o->subtotal_pence, 'wallet_pence' => $o->wallet_pence, 'discount_pence' => $o->discount_pence, 'total_pence' => $o->total_pence,
            'gateway' => $o->gateway, 'created_at' => $o->created_at->toIso8601String(), 'paid_at' => $o->paid_at?->toIso8601String(),
        ];
    }

    public function orders(Request $r)
    {
        $q = Order::query()->with(['user', 'items.competition'])->latest();
        if ($s = $r->query('status')) {
            $q->where('status', $s);
        }
        if ($t = $r->query('search')) {
            $q->where(fn ($x) => $x->where('reference', 'like', "%$t%")->orWhereHas('user', fn ($u) => $u->where('email', 'like', "%$t%")->orWhere('username', 'like', "%$t%")));
        }

        return ['orders' => $q->limit(200)->get()->map(fn ($o) => $this->orderRow($o))];
    }

    public function players(Request $r)
    {
        $q = User::query()->withCount('tickets')->withSum(['orders as spent_pence' => fn ($x) => $x->where('status', 'paid')], 'subtotal_pence')->latest();
        if ($t = $r->query('search')) {
            $q->where(fn ($x) => $x->where('email', 'like', "%$t%")->orWhere('username', 'like', "%$t%")->orWhere('name', 'like', "%$t%"));
        }
        if ($tier = $r->query('tier')) {
            $q->where('tier', $tier);
        }

        return ['players' => $q->limit(200)->get()->map(fn ($u) => ['id' => $u->id, 'username' => $u->username, 'name' => $u->name, 'email' => $u->email, 'tier' => $u->tier, 'points' => $u->points, 'wallet_pence' => $u->wallet_pence, 'tickets' => $u->tickets_count, 'spent_pence' => (int) $u->spent_pence, 'suspended' => (bool) $u->suspended_at, 'closed' => (bool) $u->closed_at, 'joined' => $u->created_at->toIso8601String()])];
    }

    public function player(User $user)
    {
        return [
            'player' => Present::user($user) + ['suspended' => (bool) $user->suspended_at, 'closed_at' => $user->closed_at?->toIso8601String(), 'joined' => $user->created_at->toIso8601String()],
            'orders' => $user->orders()->with('items.competition', 'user')->latest()->limit(20)->get()->map(fn ($o) => $this->orderRow($o)),
            'transactions' => $user->walletTransactions()->latest()->limit(20)->get(),
            'claims' => $user->claims()->with(['ticket', 'competition', 'user'])->latest()->get()->map(fn ($c) => Present::claim($c)),
        ];
    }

    public function adjustWallet(Request $r, User $user, WalletService $wallet)
    {
        $data = $r->validate(['amount_pence' => 'required|integer|not_in:0', 'reason' => 'required|string|max:160']);
        try {
            $wallet->adjust($user, $data['amount_pence'], 'admin', $data['reason']);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['amount_pence' => $e->getMessage()]);
        }

        return ['player' => Present::user($user->fresh())];
    }

    public function suspend(Request $r, User $user)
    {
        $user->forceFill(['suspended_at' => $r->boolean('suspended') ? now() : null])->save();
        app(Omnisend::class)->syncContact($user);

        return ['ok' => true];
    }

    public function walletLedger()
    {
        return [
            'liability_pence' => (int) User::query()->sum('wallet_pence'),
            'transactions' => WalletTransaction::query()->with('user:id,username,email')->latest()->limit(200)->get()
                ->map(fn ($t) => ['player' => $t->user?->username ?? $t->user?->email, 'amount_pence' => $t->amount_pence, 'balance_after_pence' => $t->balance_after_pence, 'type' => $t->type, 'description' => $t->description, 'created_at' => $t->created_at->toIso8601String()]),
        ];
    }

    // ---------- Winners & photo credit ----------

    public function claims(Request $r)
    {
        $q = PrizeClaim::query()->with(['ticket', 'competition', 'user'])->latest();
        if ($s = $r->query('status')) {
            $q->where('status', $s);
        }
        if ($r->boolean('photos')) {
            $q->where('photo_status', 'pending');
        }

        return ['claims' => $q->limit(200)->get()->map(fn ($c) => Present::claim($c) + ['player_email' => $c->user->email])];
    }

    public function updateClaimStatus(Request $r, PrizeClaim $claim)
    {
        $data = $r->validate(['status' => 'required|in:pending,approved,shipped,delivered', 'tracking_ref' => 'nullable|string|max:80']);
        $claim->update($data);

        return ['claim' => Present::claim($claim->fresh(['ticket', 'competition', 'user']))];
    }

    public function reviewPhoto(Request $r, PrizeClaim $claim, WalletService $wallet)
    {
        $data = $r->validate(['decision' => 'required|in:approve,reject', 'featured' => 'boolean']);
        // Lock and re-check inside the transaction so a double click (or two admins) can't pay the reward twice.
        DB::transaction(function () use (&$claim, $data, $wallet) {
            $claim = PrizeClaim::query()->lockForUpdate()->findOrFail($claim->id);
            if ($claim->photo_status !== 'pending') {
                throw ValidationException::withMessages(['decision' => 'There is no photo waiting for review.']);
            }
            if ($data['decision'] === 'approve') {
                $credit = (int) Setting::get('winner_photo_credit_pence');
                $claim->forceFill(['photo_status' => 'approved', 'photo_featured' => (bool) ($data['featured'] ?? true)])->save();
                if ($credit > 0) {
                    $wallet->adjust($claim->user, $credit, 'photo_reward', 'Winner photo approved: '.$claim->prize_name, $claim);
                }
            } else {
                $claim->forceFill(['photo_status' => 'rejected'])->save();
            }
        });

        return ['claim' => Present::claim($claim->fresh(['ticket', 'competition', 'user']))];
    }

    public function idDocument(PrizeClaim $claim)
    {
        abort_unless($claim->id_document_path && Storage::disk('local')->exists($claim->id_document_path), 404);

        return Storage::disk('local')->response($claim->id_document_path, null, ['Cache-Control' => 'no-store']);
    }

    /** Delete a winner's ID document once it has been checked (data minimisation). */
    public function deleteIdDocument(PrizeClaim $claim)
    {
        abort_unless($claim->id_document_path, 404);
        Storage::disk('local')->delete($claim->id_document_path);
        $claim->forceFill(['id_document_path' => null])->save();
        return ['ok' => true];
    }

    public function markRefunded(string $reference)
    {
        $order = Order::query()->where('reference', $reference)->firstOrFail();
        if ($order->status !== 'refund_due') {
            throw ValidationException::withMessages(['order' => 'Only orders awaiting a refund can be marked refunded.']);
        }
        $order->forceFill(['status' => 'refunded'])->save();

        return ['ok' => true];
    }

    // ---------- Promotions ----------

    public function discountCodes()
    {
        return ['codes' => DiscountCode::query()->latest()->get()];
    }

    public function storeDiscountCode(Request $r)
    {
        $data = $r->validate(['code' => 'required|alpha_dash|max:30|unique:discount_codes,code', 'type' => 'required|in:percent,fixed', 'value' => 'required|integer|min:1', 'max_uses' => 'nullable|integer|min:1', 'min_basket_pence' => 'nullable|integer|min:0', 'expires_at' => 'nullable|date', 'active' => 'boolean']);
        $data['code'] = strtoupper($data['code']);

        return response()->json(['code' => DiscountCode::create($data)], 201);
    }

    public function updateDiscountCode(Request $r, DiscountCode $code)
    {
        $code->update($r->validate(['active' => 'boolean', 'max_uses' => 'nullable|integer|min:1', 'expires_at' => 'nullable|date']));

        return ['code' => $code];
    }

    // ---------- Settings & inbox ----------

    public function settings()
    {
        return ['settings' => Setting::allPublic()];
    }

    /** Which outside services are set up (yes/no only: never the keys themselves). */
    public function integrations()
    {
        $cf = config('services.cashflows');
        return ['integrations' => [
            ['name' => 'Cashflows payments', 'ok' => config('services.payment_gateway') === 'cashflows' && ! empty($cf['configuration_id']) && ! empty($cf['api_key']),
                'detail' => config('services.payment_gateway') !== 'cashflows' ? 'Test payments only (no real card payments)' : (! empty($cf['live']) ? 'Live: real card payments' : 'Cashflows sandbox (test cards)')],
            ['name' => 'Cashflows debit-only page', 'ok' => ! empty($cf['debit_configuration_id']), 'detail' => 'Needed for Safe drops and players over the credit card limit'],
            ['name' => 'Emails (Resend)', 'ok' => config('mail.default') === 'resend' && ! empty(config('services.resend.key')), 'detail' => 'Order, winner and password emails'],
            ['name' => 'Omnisend', 'ok' => ! empty(config('services.omnisend.key')), 'detail' => 'Marketing emails/SMS and sign-up syncing'],
            ['name' => 'Verity draw engine', 'ok' => ! empty(config('verity.seed_key')), 'detail' => 'Verifiable draws and instant wins'],
        ]];
    }

    public function updateSettings(Request $r)
    {
        // Managers may only change the announcement bar; everything else is owner-only.
        if (! \App\Support\AdminPermissions::can($r->user(), 'settings')) {
            $other = collect(array_keys((array) $r->input('settings', [])))->reject(fn ($k) => str_starts_with($k, 'announcement_'));
            abort_if($other->isNotEmpty(), 403, 'Only an owner can change site settings.');
        }
        // Every setting must have a rule: validate() only returns fields it has rules for.
        $data = $r->validate([
            'settings' => 'required|array',
            'settings.company_name' => 'sometimes|string|max:120',
            'settings.company_number' => 'sometimes|string|max:20',
            'settings.registered_address' => 'sometimes|string|max:255',
            'settings.postal_entry_address' => 'sometimes|string|max:255',
            'settings.postal_address' => 'sometimes|string|max:255',
            'settings.support_email' => 'sometimes|email',
            'settings.points_per_pound' => 'sometimes|integer|min:0|max:10000',
            'settings.winner_photo_credit_pence' => 'sometimes|integer|min:0',
            'settings.winner_video_credit_pence' => 'sometimes|integer|min:0',
            'settings.credit_expiry_days' => 'sometimes|integer|min:0|max:365',
            'settings.basket_hold_minutes' => 'sometimes|integer|min:1|max:120',
            'settings.tiers' => 'sometimes|array|min:1|max:6',
            'settings.tiers.*.key' => 'required_with:settings.tiers|alpha_dash|max:20',
            'settings.tiers.*.name' => 'required_with:settings.tiers|string|max:30',
            'settings.tiers.*.points' => 'required_with:settings.tiers|integer|min:0',
            'settings.tiers.*.bonus_pence' => 'required_with:settings.tiers|integer|min:0',
            'settings.tiers.*.perks' => 'required_with:settings.tiers|array',
            'settings.tiers.*.perks.*' => 'string|max:120',
            'settings.stream_schedule' => 'sometimes|array',
            'settings.stream_schedule.*.day' => 'required|string|max:20',
            'settings.stream_schedule.*.time' => 'required|string|max:20',
            'settings.stream_schedule.*.title' => 'nullable|string|max:120',
            'settings.socials' => 'sometimes|array',
            'settings.socials.*' => 'nullable|url:https|max:255', // https links only (no javascript: hrefs)
            'settings.prelaunch_mode' => 'sometimes|boolean',
            'settings.maintenance_mode' => 'sometimes|boolean',
            'settings.maintenance_message' => 'sometimes|nullable|string|max:300',
            'settings.announcement_active' => 'sometimes|boolean',
            'settings.announcement_text' => 'sometimes|nullable|string|max:160',
            'settings.announcement_link' => ['sometimes', 'nullable', 'string', 'max:300', 'regex:#^(/|https://)#'],
            'settings.announcement_tone' => 'sometimes|in:promo,info',
            'settings.credit_card_monthly_cap_pence' => 'sometimes|integer|min:0|max:10000000',
            'settings.card_fee_percent' => 'sometimes|numeric|min:0|max:20',
            'settings.card_fee_fixed_pence' => 'sometimes|integer|min:0|max:500',
            'settings.launch_at' => 'sometimes|nullable|date',
        ]);
        foreach ($data['settings'] as $k => $v) {
            if (array_key_exists($k, Setting::DEFAULTS)) {
                Setting::put($k, $v);
            }
        }

        return ['settings' => Setting::allPublic()];
    }

    public function messages()
    {
        return ['messages' => ContactMessage::query()->latest()->limit(100)->get()];
    }
}
