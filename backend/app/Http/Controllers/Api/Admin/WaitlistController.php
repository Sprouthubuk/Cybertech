<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\WaitlistSignup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WaitlistController extends Controller
{
    public function index(Request $r)
    {
        $q = WaitlistSignup::query();
        $search = trim((string) $r->input('search'));
        $source = trim((string) $r->input('source'));
        $list = (clone $q)
            ->when($search !== '', fn ($w) => $w->where(fn ($x) => $x->where('email', 'like', "%{$search}%")->orWhere('first_name', 'like', "%{$search}%")->orWhere('phone', 'like', '%'.preg_replace('/\D/', '', $search).'%')))
            ->when($source !== '', fn ($w) => $w->where('source', $source))
            ->latest('id')->paginate(50);

        return [
            'stats' => [
                'total' => (clone $q)->count(),
                'email' => (clone $q)->where('email_opt_in', true)->count(),
                'sms' => (clone $q)->where('sms_opt_in', true)->count(),
                'today' => (clone $q)->where('created_at', '>=', now('Europe/London')->startOfDay())->count(),
                'week' => (clone $q)->where('created_at', '>=', now()->subDays(7))->count(),
                'joined_site' => (clone $q)->whereNotNull('user_id')->count(),
            ],
            'sources' => (clone $q)->select('source', DB::raw('count(*) as n'))->groupBy('source')->orderByDesc('n')->limit(12)->get(),
            'signups' => collect($list->items())->map(fn (WaitlistSignup $s) => self::row($s)),
            'page' => $list->currentPage(),
            'pages' => $list->lastPage(),
        ];
    }

    public function export()
    {
        $headers = ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="pre-launch-signups-'.now()->format('Y-m-d').'.csv"'];
        return response()->stream(function () {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['signed_up_at', 'first_name', 'email', 'email_opt_in', 'email_consent_at', 'phone', 'sms_opt_in', 'sms_consent_at', 'source', 'campaign', 'created_account']);
            // Leading = + - @ would run as a formula in Excel: prefix with an apostrophe.
            $safe = fn ($v) => is_string($v) && $v !== '' && str_contains('=+-@', $v[0]) && ! preg_match('/^\+\d+$/', $v) ? "'".$v : $v;
            WaitlistSignup::query()->orderBy('id')->lazyById(500)->each(function (WaitlistSignup $s) use ($out, $safe) {
                fputcsv($out, array_map($safe, [
                    $s->created_at?->timezone('Europe/London')->format('Y-m-d H:i'), $s->first_name, $s->email,
                    $s->email_opt_in ? 'yes' : 'no', $s->email_consent_at?->toIso8601String(),
                    $s->phone, $s->sms_opt_in ? 'yes' : 'no', $s->sms_consent_at?->toIso8601String(),
                    $s->source, $s->campaign, $s->user_id ? 'yes' : 'no',
                ]));
            });
            fclose($out);
        }, 200, $headers);
    }

    /** Erase someone on request (also removes anything still waiting to go to Omnisend). */
    public function destroy(WaitlistSignup $signup)
    {
        $signup->delete();
        return ['ok' => true];
    }

    private static function row(WaitlistSignup $s): array
    {
        return [
            'id' => $s->id, 'first_name' => $s->first_name, 'email' => $s->email, 'phone' => $s->phone,
            'email_opt_in' => $s->email_opt_in, 'sms_opt_in' => $s->sms_opt_in,
            'source' => $s->source, 'campaign' => $s->campaign, 'joined_site' => (bool) $s->user_id,
            'created_at' => $s->created_at?->toIso8601String(),
        ];
    }
}
