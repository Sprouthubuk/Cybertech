<?php

namespace App\Services;

use App\Models\OmnisendOutbox;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Omnisend (email + SMS). The site never waits on Omnisend: contact updates and events are written
 * to an outbox table and `omnisend:flush` (every minute) sends them, retrying on failure.
 * With no API key set, nothing is recorded or sent.
 */
class Omnisend
{
    // Custom event names (shown in Omnisend under Store settings → API → Custom events).
    public const SIGNED_UP = 'signed up';
    public const FREE_TICKET = 'claimed free ticket';
    public const CREDIT_ADDED = 'site credit added';
    public const CREDIT_EXPIRING = 'site credit expiring soon';
    public const CHECKOUT_STARTED = 'checkout started';
    public const CHECKOUT_ABANDONED = 'checkout abandoned';
    public const ORDER_PAID = 'order paid';
    public const INSTANT_WIN = 'won instant win';
    public const MAIN_DRAW_WIN = 'won main draw';
    public const TIER_UNLOCKED = 'clearance tier unlocked';
    public const DROP_CLOSING = 'drop closing soon';

    /** Marketing events go only to players who opted in and are not self-excluded or cooling off. */
    public const MARKETING = [self::CHECKOUT_ABANDONED, self::DROP_CLOSING];

    public function enabled(): bool
    {
        return (bool) config('services.omnisend.key');
    }

    /** Demo and test accounts (example.com, .test …) never reach the real Omnisend account. */
    public static function reachable(User $u): bool
    {
        $domain = strtolower(substr(strrchr((string) $u->email, '@') ?: '', 1));
        return $domain !== '' && ! in_array($domain, ['example.com', 'example.org', 'example.net'], true)
            && ! preg_match('/\.(test|invalid|local|localhost|example)$/', $domain);
    }

    /** Queue a contact create/update (one pending update per player is enough). */
    public function syncContact(User $user): void
    {
        if (! $this->enabled() || ! $user->exists || ! self::reachable($user)) return;
        $pending = OmnisendOutbox::query()->where('user_id', $user->id)->where('kind', 'contact')->whereNull('sent_at')->where('attempts', 0)->exists();
        if (! $pending) OmnisendOutbox::create(['user_id' => $user->id, 'kind' => 'contact', 'available_at' => now()]);
    }

    /** Queue an event for a player. Contact details are refreshed first so flows have current data. */
    public function event(User $user, string $name, array $properties = [], bool $force = false): void
    {
        if (! $this->enabled() || ! $user->exists || ! self::reachable($user)) return;
        if (! $force && in_array($name, self::MARKETING, true) && ! self::canMarket($user)) return;
        $this->syncContact($user);
        OmnisendOutbox::create([
            'user_id' => $user->id, 'kind' => 'event', 'event_name' => $name, 'available_at' => now(),
            'payload' => ['eventID' => (string) Str::uuid(), 'eventTime' => now()->toIso8601String(), 'properties' => $properties],
        ]);
    }

    /** Shared fields for instant-win and main-draw winner events. */
    public static function winProps(string $prize, string $prizeType, ?int $valuePence, ?string $code, $competition): array
    {
        $front = rtrim(config('services.frontend_url'), '/');
        return [
            'prize_name' => $prize,
            'prize_type' => $prizeType, // credit | physical
            'prize_value' => $valuePence ? $valuePence / 100 : null,
            'winning_code' => $code,
            'competition' => $competition?->title,
            'competition_type' => $competition?->type,
            'claim_url' => $front.'/account/wins',
            'id_verification_required' => $prizeType !== 'credit',
            'photo_review_credit' => (int) Setting::get('winner_photo_credit_pence') / 100,
            'video_review_credit' => (int) Setting::get('winner_video_credit_pence', 300) / 100,
        ];
    }

    public static function canMarket(User $u): bool
    {
        return ($u->marketing_opt_in || $u->sms_opt_in) && ! self::suppressed($u);
    }

    public static function suppressed(User $u): bool
    {
        return (bool) $u->suspended_at
            || ($u->self_excluded_until && $u->self_excluded_until->isFuture())
            || ($u->cooling_off_until && $u->cooling_off_until->isFuture());
    }

    /** UK numbers to E.164 (+447…); anything we can't read is left out rather than sent wrong. */
    public static function phone(?string $raw): ?string
    {
        $d = preg_replace('/[^\d+]/', '', (string) $raw);
        if ($d === '') return null;
        if (str_starts_with($d, '00')) $d = '+'.substr($d, 2);
        if (str_starts_with($d, '0')) $d = '+44'.substr($d, 1);
        if (str_starts_with($d, '44')) $d = '+'.$d;
        return preg_match('/^\+\d{10,15}$/', $d) ? $d : null;
    }

    /** Contact body for Omnisend's "create or update contact" endpoint. */
    public static function contactPayload(User $u): array
    {
        $front = rtrim(config('services.frontend_url'), '/');
        $lot = WalletService::nextExpiry($u);
        $accessCode = Ticket::query()->where('user_id', $u->id)->whereHas('competition', fn ($q) => $q->where('type', 'free'))->latest('id')->value('code');
        $tier = TierService::progress($u);
        $suppressed = self::suppressed($u);

        $channel = fn (bool $on, $at) => [
            'status' => $on ? 'subscribed' : ($at ? 'unsubscribed' : 'nonSubscribed'),
            'statusChangedAt' => ($at ?? $u->created_at)->toIso8601String(),
        ];
        $identifiers = [[
            'type' => 'email', 'id' => $u->email,
            'channels' => ['email' => $channel((bool) $u->marketing_opt_in, $u->email_consent_at)],
        ] + ($u->marketing_opt_in && $u->email_consent_at ? ['consent' => ['source' => 'cybertech-vaults-site', 'createdAt' => $u->email_consent_at->toIso8601String()]] : [])];
        if ($phone = self::phone($u->phone)) {
            $identifiers[] = [
                'type' => 'phone', 'id' => $phone,
                'channels' => ['sms' => $channel((bool) $u->sms_opt_in, $u->sms_consent_at)],
            ] + ($u->sms_opt_in && $u->sms_consent_at ? ['consent' => ['source' => 'cybertech-vaults-site', 'createdAt' => $u->sms_consent_at->toIso8601String()]] : []);
        }

        return [
            'firstName' => $u->first_name,
            'lastName' => $u->last_name,
            'countryCode' => 'GB',
            'tags' => array_values(array_filter(['cybertech-vaults', 'tier-'.$tier['tier'], $suppressed ? 'marketing-suppressed' : null])),
            'identifiers' => $identifiers,
            'customProperties' => [
                'username' => $u->username ?? '',
                'clearance_tier' => $tier['tier_name'],
                'clearance_points' => (int) $u->points,
                'wallet_credit_balance' => round($u->wallet_pence / 100, 2),
                'credit_expiry_date' => $lot?->expires_at?->toIso8601String() ?? '',
                'credit_expiry_amount' => $lot ? round($lot->remaining_pence / 100, 2) : 0,
                'credit_type' => $lot?->credit_type ?? '',
                'access_code' => $accessCode ?? '',
                'marketing_suppressed' => $suppressed,
                'min_basket' => round((int) Setting::get('min_basket_with_credit_pence') / 100, 2),
                'account_url' => $front.'/account',
            ],
        ];
    }

    /** Send due outbox rows. Called every minute by the scheduler. */
    public function flush(?int $limit = null): array
    {
        $sent = 0; $failed = 0;
        if (! $this->enabled()) return [0, 0];
        $rows = OmnisendOutbox::query()->whereNull('sent_at')->where('attempts', '<', 6)->where('available_at', '<=', now())
            ->orderBy('id')->limit($limit ?? config('services.omnisend.batch'))->get();
        foreach ($rows as $row) {
            $user = $row->user_id ? User::query()->find($row->user_id) : null;
            if (! $user) { $row->forceFill(['sent_at' => now(), 'last_error' => 'player deleted'])->save(); continue; }
            if ($row->kind === 'contact') {
                [$path, $body] = ['/contacts', self::contactPayload($user)];
            } else {
                $contact = array_filter(['email' => $user->email, 'phone' => self::phone($user->phone)]);
                $body = ['eventName' => $row->event_name, 'origin' => 'api', 'contact' => $contact] + ($row->payload ?? []);
                $path = '/events';
            }
            try {
                $res = $this->http()->post($path, $body);
                $ok = $res->successful();
                $retry = $res->status() === 429 || $res->serverError();
                $error = $ok ? null : $res->status().' '.Str::limit($res->body(), 250);
            } catch (\Throwable $e) {
                $ok = false; $retry = true; $error = Str::limit($e->getMessage(), 280);
            }
            if ($ok) {
                $row->forceFill(['sent_at' => now(), 'last_error' => null])->save(); $sent++;
            } else {
                $attempts = $row->attempts + 1;
                // Back off 1, 4, 9, 16, 25 minutes; bad requests are not retried.
                $row->forceFill(['attempts' => $retry ? $attempts : 6, 'available_at' => now()->addMinutes($attempts ** 2), 'last_error' => $error])->save();
                $failed++;
                if ($retry && str_starts_with((string) $error, '429')) break; // rate limited: stop this run
            }
        }
        return [$sent, $failed];
    }

    private function http()
    {
        return Http::baseUrl(config('services.omnisend.base_url'))
            ->withHeaders(['Authorization' => 'Omnisend-API-Key '.config('services.omnisend.key'), 'Omnisend-Version' => config('services.omnisend.version')])
            ->acceptJson()->asJson()->timeout(15);
    }
}
