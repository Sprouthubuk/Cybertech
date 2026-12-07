<?php

namespace App\Services\Reports;

use App\Models\Competition;
use App\Models\DiscountCode;
use App\Models\InstantWin;
use App\Models\Order;
use App\Models\PrizeClaim;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Models\WaitlistSignup;
use App\Models\WalletTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Admin reports. Every report returns the same shape so the admin can render any of them and export any table:
 *   summary: [{key, label, value, prev, format, better}]   (prev = same-length period just before)
 *   series:  {label, format, points: [{label, value}]}     (one measure over time, or null)
 *   tables:  {key: {title, columns: [{key, label, format}], rows: [...]}}
 * Formats: money (pence), int, pct (0-100), text, date, datetime.
 */
class ReportService
{
    public const TYPES = [
        'sales' => 'Sales',
        'drops' => 'Drop performance',
        'players' => 'Players',
        'instant' => 'Safe & instant wins',
        'marketing' => 'Marketing',
        'finance' => 'Finance & credit',
        'compliance' => 'Responsible play',
    ];

    private CarbonImmutable $from;
    private CarbonImmutable $to;
    private CarbonImmutable $prevFrom;
    private CarbonImmutable $prevTo;

    public function run(string $type, ?string $from, ?string $to): array
    {
        $tz = 'Europe/London';
        $this->to = ($to ? CarbonImmutable::parse($to, $tz) : CarbonImmutable::now($tz))->endOfDay();
        $this->from = ($from ? CarbonImmutable::parse($from, $tz) : $this->to->subDays(29))->startOfDay();
        if ($this->from->gt($this->to)) [$this->from, $this->to] = [$this->to->startOfDay(), $this->from->endOfDay()];
        $days = $this->from->diffInDays($this->to) + 1;
        $this->prevTo = $this->from->subSecond();
        $this->prevFrom = $this->from->subDays((int) ceil($days));

        $out = match ($type) {
            'sales' => $this->sales(),
            'drops' => $this->drops(),
            'players' => $this->players(),
            'instant' => $this->instant(),
            'marketing' => $this->marketing(),
            'finance' => $this->finance(),
            'compliance' => $this->compliance(),
            default => abort(404),
        };

        return ['type' => $type, 'title' => self::TYPES[$type], 'from' => $this->from->toDateString(), 'to' => $this->to->toDateString(),
            'prev_from' => $this->prevFrom->toDateString(), 'prev_to' => $this->prevTo->toDateString()] + $out + ['series' => null, 'tables' => []];
    }

    // ---------------------------------------------------------------- helpers

    private static function kpi(string $key, string $label, $value, $prev = null, string $format = 'int', string $better = 'up'): array
    {
        return compact('key', 'label', 'value', 'prev', 'format', 'better');
    }

    private static function col(string $key, string $label, string $format = 'text'): array
    {
        return compact('key', 'label', 'format');
    }

    private function paid(?CarbonImmutable $from = null, ?CarbonImmutable $to = null)
    {
        return Order::query()->where('status', 'paid')->whereBetween('paid_at', [($from ?? $this->from)->utc(), ($to ?? $this->to)->utc()]);
    }

    private function inPeriod($q, string $col = 'created_at', bool $prev = false)
    {
        return $q->whereBetween($col, $prev ? [$this->prevFrom->utc(), $this->prevTo->utc()] : [$this->from->utc(), $this->to->utc()]);
    }

    /** Day buckets up to ~2 months, week buckets up to a year, then months. */
    private function bucketOf(\DateTimeInterface $d): string
    {
        $d = CarbonImmutable::instance($d)->timezone('Europe/London');
        $days = $this->from->diffInDays($this->to);
        if ($days <= 62) return $d->format('Y-m-d');
        if ($days <= 370) return $d->startOfWeek()->format('Y-m-d');
        return $d->format('Y-m');
    }

    /** Every bucket in the period (so quiet days show as zero, not as gaps). */
    private function buckets(): array
    {
        $out = [];
        for ($d = $this->from; $d->lte($this->to); $d = $d->addDay()) $out[$this->bucketOf($d)] = 0;
        return $out;
    }

    private function bucketLabel(string $b): string
    {
        $days = $this->from->diffInDays($this->to);
        if (strlen($b) === 7) return CarbonImmutable::parse($b.'-01')->format('M Y');
        return CarbonImmutable::parse($b)->format($days <= 62 ? 'D j M' : '\w/\c j M');
    }

    private function series(string $label, string $format, array $buckets): array
    {
        return ['label' => $label, 'format' => $format, 'points' => collect($buckets)->map(fn ($v, $k) => ['label' => $this->bucketLabel($k), 'value' => $v])->values()->all()];
    }

    private static function pct($part, $whole): ?float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : null;
    }

    /** Estimated card processing fees (percent + fixed per card payment), from Site settings. */
    private static function fees(int $cardPence, int $cardPayments): int
    {
        $pct = (float) Setting::get('card_fee_percent', 0);
        $fixed = (int) Setting::get('card_fee_fixed_pence', 0);
        return (int) round($cardPence * $pct / 100 + $cardPayments * $fixed);
    }

    private function salesTotals(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $q = $this->paid($from, $to);
        $row = (clone $q)->selectRaw('count(*) n, coalesce(sum(subtotal_pence),0) gross, coalesce(sum(discount_pence),0) disc, coalesce(sum(wallet_pence),0) credit, coalesce(sum(total_pence),0) card, count(distinct user_id) buyers, sum(case when total_pence > 0 then 1 else 0 end) card_n')->first();
        $tickets = (int) DB::table('order_items')->whereIn('order_id', (clone $q)->select('id'))->sum('quantity');
        $fees = self::fees((int) $row->card, (int) $row->card_n);
        return ['orders' => (int) $row->n, 'gross' => (int) $row->gross, 'disc' => (int) $row->disc, 'credit' => (int) $row->credit, 'card' => (int) $row->card,
            'buyers' => (int) $row->buyers, 'tickets' => $tickets, 'fees' => $fees, 'net' => (int) $row->card - $fees, 'aov' => $row->n ? (int) round($row->gross / $row->n) : 0];
    }

    // ---------------------------------------------------------------- reports

    private function sales(): array
    {
        $c = $this->salesTotals($this->from, $this->to);
        $p = $this->salesTotals($this->prevFrom, $this->prevTo);
        $free = fn ($prev) => $this->inPeriod(Ticket::query()->whereNull('order_id')->where('is_postal', false), 'created_at', $prev)->count();
        $postal = fn ($prev) => $this->inPeriod(Ticket::query()->where('is_postal', true), 'created_at', $prev)->count();

        $buckets = $this->buckets();
        $daily = [];
        foreach ($this->paid()->with('items')->lazyById(500) as $o) {
            $b = $this->bucketOf($o->paid_at);
            $buckets[$b] = ($buckets[$b] ?? 0) + $o->subtotal_pence;
            $daily[$b] ??= ['period' => $this->bucketLabel($b), 'orders' => 0, 'tickets' => 0, 'gross' => 0, 'discounts' => 0, 'credit' => 0, 'card' => 0];
            $daily[$b]['orders']++;
            $daily[$b]['tickets'] += $o->items->sum('quantity');
            $daily[$b]['gross'] += $o->subtotal_pence;
            $daily[$b]['discounts'] += $o->discount_pence;
            $daily[$b]['credit'] += $o->wallet_pence;
            $daily[$b]['card'] += $o->total_pence;
        }
        ksort($daily);

        $byType = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->join('competitions', 'competitions.id', '=', 'order_items.competition_id')
            ->where('orders.status', 'paid')->whereBetween('orders.paid_at', [$this->from->utc(), $this->to->utc()])
            ->groupBy('competitions.type')->selectRaw('competitions.type as type, count(distinct orders.id) as orders, sum(order_items.quantity) as tickets, sum(order_items.line_pence) as gross')
            ->orderByDesc('gross')->get()->map(fn ($r) => ['type' => ucfirst($r->type), 'orders' => (int) $r->orders, 'tickets' => (int) $r->tickets, 'gross' => (int) $r->gross, 'share' => self::pct($r->gross, $c['gross'])]);

        $hours = array_fill(0, 24, ['orders' => 0, 'gross' => 0]);
        foreach ($this->paid()->get(['paid_at', 'subtotal_pence']) as $o) {
            $h = (int) $o->paid_at->timezone('Europe/London')->format('G');
            $hours[$h]['orders']++;
            $hours[$h]['gross'] += $o->subtotal_pence;
        }

        return [
            'summary' => [
                self::kpi('gross', 'Gross sales', $c['gross'], $p['gross'], 'money'),
                self::kpi('card', 'Taken by card', $c['card'], $p['card'], 'money'),
                self::kpi('net', 'Card after est. fees', $c['net'], $p['net'], 'money'),
                self::kpi('orders', 'Orders', $c['orders'], $p['orders']),
                self::kpi('aov', 'Average order', $c['aov'], $p['aov'], 'money'),
                self::kpi('buyers', 'Paying players', $c['buyers'], $p['buyers']),
                self::kpi('tickets', 'Paid entries', $c['tickets'], $p['tickets']),
                self::kpi('disc', 'Discounts given', $c['disc'], $p['disc'], 'money', 'down'),
                self::kpi('credit', 'Site credit used', $c['credit'], $p['credit'], 'money', 'neutral'),
                self::kpi('fees', 'Est. card fees', $c['fees'], $p['fees'], 'money', 'down'),
                self::kpi('free', 'Free entries', $free(false), $free(true)),
                self::kpi('postal', 'Postal entries', $postal(false), $postal(true), 'int', 'neutral'),
            ],
            'series' => $this->series('Gross sales', 'money', $buckets),
            'tables' => [
                'by_period' => ['title' => 'Sales by period', 'columns' => [self::col('period', 'Period'), self::col('orders', 'Orders', 'int'), self::col('tickets', 'Entries', 'int'), self::col('gross', 'Gross', 'money'), self::col('discounts', 'Discounts', 'money'), self::col('credit', 'Credit used', 'money'), self::col('card', 'Card', 'money')], 'rows' => array_values($daily)],
                'by_type' => ['title' => 'Sales by drop type', 'columns' => [self::col('type', 'Type'), self::col('orders', 'Orders', 'int'), self::col('tickets', 'Entries', 'int'), self::col('gross', 'Gross', 'money'), self::col('share', 'Share', 'pct')], 'rows' => $byType->all()],
                'by_hour' => ['title' => 'When people buy (UK time)', 'columns' => [self::col('hour', 'Hour'), self::col('orders', 'Orders', 'int'), self::col('gross', 'Gross', 'money')],
                    'rows' => collect($hours)->map(fn ($v, $h) => ['hour' => sprintf('%02d:00–%02d:59', $h, $h)] + $v)->values()->all()],
            ],
        ];
    }

    private function drops(): array
    {
        $comps = Competition::query()->withCount(['tickets', 'tickets as free_count' => fn ($q) => $q->whereNull('order_id')->where('is_postal', false), 'tickets as postal_count' => fn ($q) => $q->where('is_postal', true)])
            ->where(fn ($q) => $q->whereIn('status', ['live', 'scheduled'])->orWhere('closes_at', '>=', $this->from->utc())->orWhereHas('tickets', fn ($t) => $t->whereBetween('created_at', [$this->from->utc(), $this->to->utc()])))
            ->orderByDesc('closes_at')->get();
        $pct = (float) Setting::get('card_fee_percent', 0);
        $rows = $comps->map(function (Competition $c) use ($pct) {
            $items = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->where('orders.status', 'paid')->where('order_items.competition_id', $c->id);
            $total = (int) (clone $items)->sum('order_items.line_pence');
            $period = (int) (clone $items)->whereBetween('orders.paid_at', [$this->from->utc(), $this->to->utc()])->sum('order_items.line_pence');
            $qty = (int) (clone $items)->sum('order_items.quantity');
            $wrong = (int) (clone $items)->where('order_items.skill_correct', false)->sum('order_items.quantity');
            $players = (int) Ticket::query()->where('competition_id', $c->id)->distinct()->count('user_id');
            $iwWon = (int) InstantWin::query()->where('competition_id', $c->id)->whereNotNull('ticket_id')->sum('value_pence');
            $cost = $c->prize_cost_pence;
            $profit = $cost === null ? null : $total - (int) $cost - $iwWon - (int) round($total * $pct / 100);
            return [
                'title' => $c->title, 'type' => ucfirst($c->type), 'status' => ucfirst($c->status), 'closes' => $c->closes_at?->toIso8601String(),
                'sold' => $c->tickets_count, 'max' => $c->max_tickets, 'sell_through' => $c->max_tickets ? self::pct($c->tickets_count, $c->max_tickets) : null,
                'revenue_period' => $period, 'revenue_total' => $total, 'players' => $players, 'per_player' => $players ? round($c->tickets_count / $players, 1) : null,
                'free' => $c->free_count, 'postal' => $c->postal_count, 'wrong' => self::pct($wrong, $qty),
                'prize_cost' => $cost, 'instant_paid' => $iwWon ?: null, 'profit' => $profit, 'margin' => $profit !== null && $total > 0 ? round($profit / $total * 100, 1) : null,
            ];
        });
        $closed = $rows->filter(fn ($r) => in_array($r['status'], ['Closed', 'Drawn'], true) && $r['sell_through'] !== null);
        $withProfit = $rows->whereNotNull('profit');

        return [
            'summary' => [
                self::kpi('live', 'Drops live now', Competition::query()->where('status', 'live')->count()),
                self::kpi('revenue', 'Drop sales in period', (int) $rows->sum('revenue_period'), null, 'money'),
                self::kpi('sell', 'Avg sell-through (closed)', $closed->count() ? round($closed->avg('sell_through'), 1) : null, null, 'pct'),
                self::kpi('profit', 'Est. profit (drops with a prize cost)', $withProfit->count() ? (int) $withProfit->sum('profit') : null, null, 'money'),
                self::kpi('nocost', 'Drops missing a prize cost', $rows->filter(fn ($r) => $r['prize_cost'] === null && $r['type'] !== 'Free')->count(), null, 'int', 'down'),
            ],
            'tables' => ['drops' => ['title' => 'Drops', 'columns' => [
                self::col('title', 'Drop'), self::col('type', 'Type'), self::col('status', 'Status'), self::col('closes', 'Closes', 'datetime'),
                self::col('sold', 'Entries', 'int'), self::col('max', 'Max', 'int'), self::col('sell_through', 'Sold %', 'pct'),
                self::col('revenue_period', 'Sales (period)', 'money'), self::col('revenue_total', 'Sales (all time)', 'money'),
                self::col('players', 'Players', 'int'), self::col('per_player', 'Entries/player', 'num'), self::col('free', 'Free', 'int'), self::col('postal', 'Postal', 'int'),
                self::col('wrong', 'Wrong answers', 'pct'), self::col('prize_cost', 'Prize cost', 'money'), self::col('instant_paid', 'Instant wins paid', 'money'),
                self::col('profit', 'Est. profit', 'money'), self::col('margin', 'Margin', 'pct'),
            ], 'rows' => $rows->values()->all()]],
        ];
    }

    private function players(): array
    {
        $base = User::query()->where('is_admin', false);
        $new = fn ($prev) => $this->inPeriod(clone $base, 'created_at', $prev)->count();
        $buyerStats = function (CarbonImmutable $from, CarbonImmutable $to) {
            $per = $this->paid($from, $to)->groupBy('user_id')->selectRaw('user_id, count(*) n, sum(subtotal_pence) spent')->get();
            $firstTime = $per->filter(fn ($r) => ! Order::query()->where('user_id', $r->user_id)->where('status', 'paid')->where('paid_at', '<', $from->utc())->exists())->count();
            return ['buyers' => $per->count(), 'repeat' => $per->where('n', '>=', 2)->count(), 'first' => $firstTime, 'spend' => $per->count() ? (int) round($per->avg('spent')) : 0];
        };
        $c = $buyerStats($this->from, $this->to);
        $p = $buyerStats($this->prevFrom, $this->prevTo);
        $total = (clone $base)->count();

        $buckets = $this->buckets();
        foreach ($this->inPeriod(clone $base)->get(['created_at']) as $u) { $b = $this->bucketOf($u->created_at); $buckets[$b] = ($buckets[$b] ?? 0) + 1; }

        $top = $this->paid()->groupBy('user_id')->selectRaw('user_id, count(*) orders, sum(subtotal_pence) spent, max(paid_at) last_at')->orderByDesc('spent')->limit(50)->get();
        $users = User::query()->whereIn('id', $top->pluck('user_id'))->get()->keyBy('id');
        $tickets = Ticket::query()->whereIn('order_id', $this->paid()->select('id'))->groupBy('user_id')->selectRaw('user_id, count(*) n')->pluck('n', 'user_id');
        $lifetime = Order::query()->where('status', 'paid')->whereIn('user_id', $top->pluck('user_id'))->groupBy('user_id')->selectRaw('user_id, sum(subtotal_pence) s')->pluck('s', 'user_id');
        $topRows = $top->map(fn ($r) => [
            'player' => $users[$r->user_id]?->username ?? '–', 'name' => trim(($users[$r->user_id]?->first_name ?? '').' '.($users[$r->user_id]?->last_name ?? '')), 'email' => $users[$r->user_id]?->email,
            'tier' => ucfirst((string) ($users[$r->user_id]?->tier ?? '')), 'orders' => (int) $r->orders, 'entries' => (int) ($tickets[$r->user_id] ?? 0), 'spent' => (int) $r->spent,
            'lifetime' => (int) ($lifetime[$r->user_id] ?? 0), 'last' => CarbonImmutable::parse($r->last_at, 'UTC')->toIso8601String(),
        ]);

        $tiers = (clone $base)->groupBy('tier')->selectRaw('tier, count(*) n')->pluck('n', 'tier');
        $sources = (clone $base)->groupBy('source')->selectRaw("coalesce(source, '(not tracked)') source, count(*) n")->orderByDesc('n')->limit(20)->get()
            ->map(fn ($r) => ['source' => $r->source, 'players' => (int) $r->n, 'share' => self::pct($r->n, $total)]);

        return [
            'summary' => [
                self::kpi('new', 'New accounts', $new(false), $new(true)),
                self::kpi('buyers', 'Paying players', $c['buyers'], $p['buyers']),
                self::kpi('first', 'First-time buyers', $c['first'], $p['first']),
                self::kpi('repeat', 'Bought 2+ times', self::pct($c['repeat'], $c['buyers']), self::pct($p['repeat'], $p['buyers']), 'pct'),
                self::kpi('spend', 'Avg spend per buyer', $c['spend'], $p['spend'], 'money'),
                self::kpi('total', 'Total accounts', $total, null),
                self::kpi('email', 'Email opt-in', self::pct((clone $base)->where('marketing_opt_in', true)->count(), $total), null, 'pct'),
                self::kpi('sms', 'SMS opt-in', self::pct((clone $base)->where('sms_opt_in', true)->count(), $total), null, 'pct'),
            ],
            'series' => $this->series('New accounts', 'int', $buckets),
            'tables' => [
                'top' => ['title' => 'Top spenders in period', 'columns' => [self::col('player', 'Player'), self::col('name', 'Name'), self::col('email', 'Email'), self::col('tier', 'Tier'), self::col('orders', 'Orders', 'int'), self::col('entries', 'Entries', 'int'), self::col('spent', 'Spent (period)', 'money'), self::col('lifetime', 'Spent (all time)', 'money'), self::col('last', 'Last order', 'datetime')], 'rows' => $topRows->all()],
                'tiers' => ['title' => 'Players by tier', 'columns' => [self::col('tier', 'Tier'), self::col('players', 'Players', 'int'), self::col('share', 'Share', 'pct')],
                    'rows' => $tiers->map(fn ($n, $t) => ['tier' => ucfirst((string) $t), 'players' => (int) $n, 'share' => self::pct($n, $total)])->values()->all()],
                'sources' => ['title' => 'Where players came from', 'columns' => [self::col('source', 'Source'), self::col('players', 'Players', 'int'), self::col('share', 'Share', 'pct')], 'rows' => $sources->all()],
            ],
        ];
    }

    private function instant(): array
    {
        $won = fn ($prev) => $this->inPeriod(InstantWin::query()->whereNotNull('ticket_id'), 'won_at', $prev);
        $valueBy = fn ($prev) => $won($prev)->groupBy('prize_type')->selectRaw('prize_type, count(*) n, sum(value_pence) v')->get()->keyBy('prize_type');
        $c = $valueBy(false);
        $p = $valueBy(true);
        $v = fn ($set, $type) => (int) ($set[$type]->v ?? 0);

        $buckets = $this->buckets();
        foreach ($won(false)->get(['won_at', 'value_pence']) as $w) { $b = $this->bucketOf($w->won_at); $buckets[$b] = ($buckets[$b] ?? 0) + $w->value_pence; }

        $comps = Competition::query()->whereHas('instantWins')->withCount(['instantWins', 'instantWins as won_count' => fn ($q) => $q->whereNotNull('ticket_id')])
            ->withSum('instantWins as total_value', 'value_pence')->withSum(['instantWins as won_value' => fn ($q) => $q->whereNotNull('ticket_id')], 'value_pence')
            ->withCount('tickets')->orderByDesc('closes_at')->get()
            ->map(fn ($c) => ['title' => $c->title, 'status' => ucfirst($c->status), 'entries' => $c->tickets_count, 'max' => $c->max_tickets,
                'prizes' => $c->instant_wins_count, 'won' => $c->won_count, 'left' => $c->instant_wins_count - $c->won_count,
                'value_total' => (int) $c->total_value, 'value_won' => (int) $c->won_value, 'value_left' => (int) $c->total_value - (int) $c->won_value,
                'won_pct' => self::pct($c->won_count, $c->instant_wins_count), 'sold_pct' => $c->max_tickets ? self::pct($c->tickets_count, $c->max_tickets) : null]);

        $list = $won(false)->with(['competition:id,title', 'ticket.user:id,username,email'])->latest('won_at')->limit(500)->get()
            ->map(fn ($w) => ['when' => $w->won_at?->toIso8601String(), 'drop' => $w->competition?->title, 'prize' => $w->prize_name, 'type' => ucfirst((string) $w->prize_type),
                'value' => (int) $w->value_pence, 'ticket' => $w->ticket_number, 'player' => $w->ticket?->user?->username, 'email' => $w->ticket?->user?->email]);

        return [
            'summary' => [
                self::kpi('won', 'Prizes won', $won(false)->count(), $won(true)->count(), 'int', 'neutral'),
                self::kpi('value', 'Value won', $c->sum('v'), $p->sum('v'), 'money', 'neutral'),
                self::kpi('credit', 'Paid as site credit', $v($c, 'credit'), $v($p, 'credit'), 'money', 'neutral'),
                self::kpi('cash', 'Paid as cash', $v($c, 'cash'), $v($p, 'cash'), 'money', 'neutral'),
                self::kpi('physical', 'Physical prizes (value)', $v($c, 'physical'), $v($p, 'physical'), 'money', 'neutral'),
                self::kpi('left', 'Value still to win (live drops)', (int) $comps->where('status', 'Live')->sum('value_left'), null, 'money', 'neutral'),
            ],
            'series' => $this->series('Instant-win value paid out', 'money', $buckets),
            'tables' => [
                'drops' => ['title' => 'Instant-win drops', 'columns' => [self::col('title', 'Drop'), self::col('status', 'Status'), self::col('entries', 'Entries', 'int'), self::col('sold_pct', 'Sold %', 'pct'),
                    self::col('prizes', 'Prizes', 'int'), self::col('won', 'Won', 'int'), self::col('left', 'Left', 'int'), self::col('won_pct', 'Won %', 'pct'),
                    self::col('value_total', 'Total value', 'money'), self::col('value_won', 'Paid out', 'money'), self::col('value_left', 'Still to win', 'money')], 'rows' => $comps->values()->all()],
                'winners' => ['title' => 'Instant wins in period', 'columns' => [self::col('when', 'Won', 'datetime'), self::col('drop', 'Drop'), self::col('prize', 'Prize'), self::col('type', 'Type'),
                    self::col('value', 'Value', 'money'), self::col('ticket', 'Ticket'), self::col('player', 'Player'), self::col('email', 'Email')], 'rows' => $list->all()],
            ],
        ];
    }

    private function marketing(): array
    {
        $codes = DiscountCode::query()->get()->map(function (DiscountCode $d) {
            $o = $this->paid()->where('discount_code_id', $d->id);
            return ['code' => $d->code, 'offer' => $d->type === 'percent' ? $d->value.'% off' : '£'.number_format($d->value / 100, 2).' off',
                'active' => $d->active && (! $d->expires_at || $d->expires_at->isFuture()) ? 'Yes' : 'No', 'used_total' => (int) $d->used, 'limit' => $d->max_uses,
                'orders' => (clone $o)->count(), 'discount' => (int) (clone $o)->sum('discount_pence'), 'revenue' => (int) (clone $o)->sum('subtotal_pence')];
        })->sortByDesc('orders')->values();

        $sources = $this->paid()->groupBy('source', 'campaign')->selectRaw("coalesce(source, '(not tracked)') source, coalesce(campaign, '') campaign, count(*) orders, count(distinct user_id) buyers, sum(subtotal_pence) revenue")
            ->orderByDesc('revenue')->get()->map(fn ($r) => ['source' => $r->source, 'campaign' => $r->campaign, 'orders' => (int) $r->orders, 'buyers' => (int) $r->buyers, 'revenue' => (int) $r->revenue]);
        $orders = $this->paid()->count();
        $tracked = $this->paid()->whereNotNull('source')->count();

        $wl = fn ($prev) => $this->inPeriod(WaitlistSignup::query(), 'created_at', $prev);
        $wlSources = $wl(false)->groupBy('source')->selectRaw("coalesce(source,'direct') source, count(*) n, sum(case when user_id is not null then 1 else 0 end) joined, sum(case when sms_opt_in then 1 else 0 end) sms")
            ->orderByDesc('n')->get()->map(fn ($r) => ['source' => $r->source, 'signups' => (int) $r->n, 'sms' => (int) $r->sms, 'joined' => (int) $r->joined, 'conversion' => self::pct($r->joined, $r->n)]);

        $buckets = $this->buckets();
        foreach ($wl(false)->get(['created_at']) as $s) { $b = $this->bucketOf($s->created_at); $buckets[$b] = ($buckets[$b] ?? 0) + 1; }

        return [
            'summary' => [
                self::kpi('code_orders', 'Orders with a code', $this->paid()->whereNotNull('discount_code_id')->count(), $this->paid($this->prevFrom, $this->prevTo)->whereNotNull('discount_code_id')->count()),
                self::kpi('discount', 'Discount given', (int) $this->paid()->sum('discount_pence'), (int) $this->paid($this->prevFrom, $this->prevTo)->sum('discount_pence'), 'money', 'neutral'),
                self::kpi('tracked', 'Orders with a known source', self::pct($tracked, $orders), null, 'pct'),
                self::kpi('wl', 'Pre-launch sign-ups', $wl(false)->count(), $wl(true)->count()),
                self::kpi('wl_total', 'Pre-launch list total', WaitlistSignup::query()->count(), null),
                self::kpi('wl_joined', 'List members with an account', WaitlistSignup::query()->whereNotNull('user_id')->count(), null),
            ],
            'series' => $this->series('Pre-launch sign-ups', 'int', $buckets),
            'tables' => [
                'codes' => ['title' => 'Discount codes', 'columns' => [self::col('code', 'Code'), self::col('offer', 'Offer'), self::col('active', 'Active'), self::col('orders', 'Orders (period)', 'int'),
                    self::col('revenue', 'Sales with code', 'money'), self::col('discount', 'Discount given', 'money'), self::col('used_total', 'Used (all time)', 'int'), self::col('limit', 'Use limit', 'int')], 'rows' => $codes->all()],
                'sources' => ['title' => 'Sales by source (tagged links)', 'columns' => [self::col('source', 'Source'), self::col('campaign', 'Campaign'), self::col('orders', 'Orders', 'int'), self::col('buyers', 'Buyers', 'int'), self::col('revenue', 'Sales', 'money')], 'rows' => $sources->all()],
                'prelaunch' => ['title' => 'Pre-launch sign-ups by source', 'columns' => [self::col('source', 'Source'), self::col('signups', 'Sign-ups', 'int'), self::col('sms', 'Text alerts', 'int'), self::col('joined', 'Made an account', 'int'), self::col('conversion', 'Conversion', 'pct')], 'rows' => $wlSources->all()],
            ],
        ];
    }

    private function finance(): array
    {
        $liability = (int) User::query()->sum('wallet_pence');
        $open = WalletTransaction::query()->where('amount_pence', '>', 0)->where('remaining_pence', '>', 0);
        $byType = (clone $open)->groupBy('credit_type')->selectRaw("coalesce(credit_type,'standard') t, sum(remaining_pence) s, count(distinct user_id) u")->get()
            ->map(fn ($r) => ['type' => ucfirst($r->t), 'balance' => (int) $r->s, 'players' => (int) $r->u]);
        $exp7 = (int) (clone $open)->whereNotNull('expires_at')->where('expires_at', '<=', now()->addDays(7))->sum('remaining_pence');
        $exp30 = (int) (clone $open)->whereNotNull('expires_at')->where('expires_at', '<=', now()->addDays(30))->sum('remaining_pence');

        $flows = function (bool $prev) {
            $q = $this->inPeriod(WalletTransaction::query(), 'created_at', $prev);
            $rows = $q->groupBy('type')->selectRaw('type, sum(case when amount_pence > 0 then amount_pence else 0 end) inn, sum(case when amount_pence < 0 then -amount_pence else 0 end) outt, count(*) n')->get()->keyBy('type');
            return $rows;
        };
        $f = $flows(false);
        $issued = (int) $f->except(['purchase', 'expired'])->sum('inn');
        $used = (int) ($f['purchase']->outt ?? 0);
        $expired = (int) ($f['expired']->outt ?? 0);

        $status = fn ($s, $col = 'created_at') => $this->inPeriod(Order::query()->where('status', $s), $col);
        $abandoned = $this->inPeriod(Order::query()->whereIn('status', ['cancelled', 'failed', 'expired']));
        $route = $this->paid()->where('total_pence', '>', 0)->groupBy('card_route')->selectRaw("coalesce(card_route,'any') r, count(*) n, sum(total_pence) s")->get()
            ->map(fn ($r) => ['route' => $r->r === 'debit' ? 'Debit only' : 'Any card', 'payments' => (int) $r->n, 'value' => (int) $r->s]);
        $claims = PrizeClaim::query()->groupBy('status')->selectRaw('status, count(*) n')->get()->map(fn ($r) => ['status' => ucfirst(str_replace('_', ' ', $r->status)), 'claims' => (int) $r->n]);
        $refundDue = Order::query()->where('status', 'refund_due')->with('user:id,email,username')->latest()->get()
            ->map(fn ($o) => ['reference' => $o->reference, 'player' => $o->user?->username, 'email' => $o->user?->email, 'card' => (int) $o->total_pence, 'credit' => (int) $o->wallet_pence, 'created' => $o->created_at?->toIso8601String()]);

        return [
            'summary' => [
                self::kpi('liability', 'Site credit owed to players', $liability, null, 'money', 'neutral'),
                self::kpi('exp7', 'Credit expiring in 7 days', $exp7, null, 'money', 'neutral'),
                self::kpi('exp30', 'Credit expiring in 30 days', $exp30, null, 'money', 'neutral'),
                self::kpi('issued', 'Credit issued (period)', $issued, (int) $flows(true)->except(['purchase', 'expired'])->sum('inn'), 'money', 'neutral'),
                self::kpi('used', 'Credit spent (period)', $used, (int) ($flows(true)['purchase']->outt ?? 0), 'money', 'neutral'),
                self::kpi('expired', 'Credit expired (period)', $expired, null, 'money', 'neutral'),
                self::kpi('refund_due', 'Refunds waiting', $refundDue->count(), null, 'int', 'down'),
                self::kpi('refunded', 'Refunded (period)', (int) $status('refunded', 'updated_at')->sum('total_pence'), null, 'money', 'down'),
                self::kpi('abandoned', 'Unfinished checkouts', (clone $abandoned)->count(), null, 'int', 'down'),
                self::kpi('abandoned_v', 'Value of unfinished checkouts', (int) (clone $abandoned)->sum('subtotal_pence'), null, 'money', 'down'),
            ],
            'tables' => [
                'refunds' => ['title' => 'Refunds waiting (paid after the order expired)', 'columns' => [self::col('reference', 'Order'), self::col('player', 'Player'), self::col('email', 'Email'), self::col('card', 'Card', 'money'), self::col('credit', 'Credit', 'money'), self::col('created', 'Created', 'datetime')], 'rows' => $refundDue->all()],
                'credit' => ['title' => 'Credit owed by type', 'columns' => [self::col('type', 'Credit type'), self::col('balance', 'Balance', 'money'), self::col('players', 'Players', 'int')], 'rows' => $byType->all()],
                'flows' => ['title' => 'Credit movements in period', 'columns' => [self::col('type', 'Reason'), self::col('in', 'Added', 'money'), self::col('out', 'Taken', 'money'), self::col('count', 'Entries', 'int')],
                    'rows' => $f->map(fn ($r, $t) => ['type' => ucfirst(str_replace('_', ' ', $t)), 'in' => (int) $r->inn, 'out' => (int) $r->outt, 'count' => (int) $r->n])->values()->all()],
                'routes' => ['title' => 'Card payments by payment page', 'columns' => [self::col('route', 'Payment page'), self::col('payments', 'Payments', 'int'), self::col('value', 'Value', 'money')], 'rows' => $route->all()],
                'claims' => ['title' => 'Prize claims by status (all time)', 'columns' => [self::col('status', 'Status'), self::col('claims', 'Claims', 'int')], 'rows' => $claims->all()],
            ],
        ];
    }

    private function compliance(): array
    {
        $players = User::query()->where('is_admin', false);
        $wrong = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->join('competitions', 'competitions.id', '=', 'order_items.competition_id')
            ->where('orders.status', 'paid')->whereBetween('orders.paid_at', [$this->from->utc(), $this->to->utc()])
            ->groupBy('competitions.title')->selectRaw('competitions.title as drop_title, sum(order_items.quantity) entries, sum(case when order_items.skill_correct = 0 then order_items.quantity else 0 end) wrong')
            ->get()->map(fn ($r) => ['drop' => $r->drop_title, 'entries' => (int) $r->entries, 'wrong' => (int) $r->wrong, 'rate' => self::pct($r->wrong, $r->entries)])->sortByDesc('wrong')->values();

        // Debit-only orders without a Safe drop in them were sent there by the monthly credit card cap.
        $capHits = fn ($prev) => $this->inPeriod(Order::query()->where('card_route', 'debit')->whereDoesntHave('items.competition', fn ($q) => $q->where('type', 'safe')), 'created_at', $prev);

        $restricted = (clone $players)->where(fn ($q) => $q->where('self_excluded_until', '>', now())->orWhere('cooling_off_until', '>', now())->orWhereNotNull('suspended_at')->orWhereNotNull('pending_limit_at'))
            ->get()->map(fn (User $u) => [
                'player' => $u->username, 'email' => $u->email,
                'status' => $u->self_excluded_until?->isFuture() ? 'Self-excluded' : ($u->suspended_at ? 'Suspended' : ($u->cooling_off_until?->isFuture() ? 'Taking a break' : 'Limit increase pending')),
                'until' => ($u->self_excluded_until?->isFuture() ? $u->self_excluded_until : ($u->cooling_off_until?->isFuture() ? $u->cooling_off_until : $u->pending_limit_at))?->toIso8601String(),
                'limit' => $u->monthly_limit_pence,
            ]);

        return [
            'summary' => [
                self::kpi('limits', 'Players with a spend limit', (clone $players)->whereNotNull('monthly_limit_pence')->count(), null, 'int', 'neutral'),
                self::kpi('pending', 'Limit increases pending', (clone $players)->whereNotNull('pending_limit_at')->count(), null, 'int', 'neutral'),
                self::kpi('break', 'Taking a break now', (clone $players)->where('cooling_off_until', '>', now())->count(), null, 'int', 'neutral'),
                self::kpi('excluded', 'Self-excluded now', (clone $players)->where('self_excluded_until', '>', now())->count(), null, 'int', 'neutral'),
                self::kpi('suspended', 'Suspended accounts', (clone $players)->whereNotNull('suspended_at')->count(), null, 'int', 'neutral'),
                self::kpi('cap', 'Orders moved to debit by the credit card cap', $capHits(false)->count(), $capHits(true)->count(), 'int', 'neutral'),
                self::kpi('wrong', 'Entries with a wrong answer', (int) $wrong->sum('wrong'), null, 'int', 'neutral'),
                self::kpi('postal', 'Postal entries', $this->inPeriod(Ticket::query()->where('is_postal', true))->count(), null, 'int', 'neutral'),
            ],
            'tables' => [
                'restricted' => ['title' => 'Players with restrictions now', 'columns' => [self::col('player', 'Player'), self::col('email', 'Email'), self::col('status', 'Status'), self::col('until', 'Until', 'datetime'), self::col('limit', 'Monthly limit', 'money')], 'rows' => $restricted->all()],
                'wrong' => ['title' => 'Wrong answers by drop (period)', 'columns' => [self::col('drop', 'Drop'), self::col('entries', 'Paid entries', 'int'), self::col('wrong', 'Wrong answers', 'int'), self::col('rate', 'Rate', 'pct')], 'rows' => $wrong->all()],
            ],
        ];
    }

    /** One table of a report as CSV rows (header first). */
    public static function csv(array $report, string $table): array
    {
        $t = $report['tables'][$table] ?? abort(404);
        $out = [array_map(fn ($c) => $c['label'], $t['columns'])];
        foreach ($t['rows'] as $r) {
            $out[] = array_map(function ($c) use ($r) {
                $v = $r[$c['key']] ?? null;
                if ($v === null) return '';
                return match ($c['format']) {
                    'money' => number_format($v / 100, 2, '.', ''),
                    'datetime' => CarbonImmutable::parse($v)->timezone('Europe/London')->format('Y-m-d H:i'),
                    default => is_string($v) && $v !== '' && str_contains('=+-@', $v[0]) ? "'".$v : $v,
                };
            }, $t['columns']);
        }
        return $out;
    }
}
