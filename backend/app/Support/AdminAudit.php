<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminAudit
{
    private const LABELS = [
        'POST uploads' => 'Uploaded an image', 'POST competitions' => 'Created a drop', 'PUT competitions/{competition}' => 'Edited a drop',
        'DELETE competitions/{competition}' => 'Deleted a drop', 'POST competitions/{competition}/instant-wins' => 'Added instant wins',
        'POST competitions/{competition}/postal-entry' => 'Added a postal entry', 'POST competitions/{competition}/draw/prepare' => 'Prepared a draw',
        'POST competitions/{competition}/draw/run' => 'Ran a draw', 'POST competitions/{competition}/draw/replay' => 'Set a draw replay link',
        'POST competitions/{competition}/draw/reveal' => 'Revealed a draw winner', 'POST competitions/{competition}/draw/announce' => 'Announced a draw winner',
        'POST claims/{claim}/forfeit' => 'Requested a forfeit', 'POST claims/{claim}/forfeit/approve' => 'Approved a forfeit', 'DELETE claims/{claim}/forfeit' => 'Cancelled a forfeit',
        'POST players/{user}/wallet' => 'Adjusted a player\'s credit', 'POST players/{user}/suspend' => 'Suspended or restored a player',
        'PUT claims/{claim}' => 'Updated a prize claim', 'POST claims/{claim}/photo' => 'Reviewed a winner photo', 'GET claims/{claim}/id-document' => 'Viewed an ID document', 'DELETE claims/{claim}/id-document' => 'Deleted an ID document', 'POST staff/{user}/reset-two-factor' => 'Reset a staff member\'s two-factor sign-in',
        'POST orders/{reference}/refunded' => 'Marked an order refunded', 'POST discount-codes' => 'Created a discount code', 'PUT discount-codes/{code}' => 'Edited a discount code',
        'PUT settings' => 'Changed site settings', 'POST content/{kind}' => 'Added content', 'PUT content/{kind}/{id}' => 'Edited content', 'DELETE content/{kind}/{id}' => 'Deleted content',
        'GET waitlist/export' => 'Exported the pre-launch list', 'DELETE waitlist/{signup}' => 'Removed a pre-launch sign-up', 'GET reports/{type}/export/{table}' => 'Exported a report',
        'POST preview-link/rotate' => 'Made a new preview link', 'POST staff' => 'Added a staff member', 'POST staff/{user}/invite' => 'Re-sent a staff invite', 'PUT staff/{user}' => 'Changed a staff role', 'DELETE staff/{user}' => 'Removed a staff member',
        'GET preview-link' => 'Viewed the preview link',
    ];

    private const HIDE = ['password', 'password_confirmation', 'token', 'api_key', 'image', 'image_file', 'id_document', 'current_password'];

    public static function record(Request $r, ?User $user, ?string $action = null): void
    {
        $uri = preg_replace('#^api/admin/#', '', (string) $r->route()?->uri());
        $key = $r->method().' '.$uri;
        $params = collect($r->route()?->parameters() ?? [])->map(fn ($v, $k) => $k.' '.(is_object($v) ? ($v->reference ?? $v->code ?? $v->slug ?? $v->id ?? '') : $v))->implode(', ');
        $details = collect($r->except(self::HIDE))->map(fn ($v) => is_string($v) ? Str::limit($v, 300) : $v)->all();
        $json = json_encode($details ?: null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        DB::table('admin_audit')->insert([
            'user_id' => $user?->id,
            'action' => $action ?? (self::LABELS[$key] ?? ucfirst(strtolower($r->method())).' '.$uri),
            'method' => $r->method(),
            'path' => Str::limit('/'.$r->path(), 250, ''),
            'subject' => $params !== '' ? Str::limit($params, 250, '') : null,
            'details' => $json && strlen($json) <= 20000 ? $json : null,
            'ip' => $r->ip(),
            'created_at' => now(),
        ]);
    }
}
