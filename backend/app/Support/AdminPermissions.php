<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Staff roles and what each can do. Every admin API route maps to one ability; a route that isn't listed
 * is owner-only, so a new route is never accidentally open to every role.
 */
class AdminPermissions
{
    public const ROLES = [
        'owner' => 'Owner',
        'manager' => 'Manager',
        'support' => 'Support',
    ];

    public const ROLE_HELP = [
        'owner' => 'Everything, including site settings, staff and the audit log.',
        'manager' => 'Drops, draws, claims, refunds, promotions, content and reports. Not settings or staff.',
        'support' => 'Fulfilment: orders, players, inbox, prize claims and delivery, winner ID checks (view and delete) and photo approvals, postal entries. No draws, credit top-ups, refunds or settings.',
    ];

    private const ABILITIES = [
        'manager' => ['view', 'reports', 'drops', 'draws', 'postal', 'claims', 'claims.id', 'players.manage', 'refunds', 'promos', 'content', 'waitlist', 'preview', 'announcement'],
        'support' => ['view', 'postal', 'claims', 'claims.id'],
    ];

    /** "METHOD route-uri" (without the api/admin/ prefix) => ability. */
    private const ROUTES = [
        'GET dashboard' => 'view', 'GET competitions' => 'view', 'GET competitions/{competition}' => 'view', 'GET draws' => 'view',
        'GET competitions/{competition}/draw/status' => 'view', 'GET orders' => 'view', 'GET players' => 'view', 'GET players/{user}' => 'view',
        'GET wallet' => 'view', 'GET claims' => 'view', 'GET messages' => 'view', 'GET settings' => 'view', 'GET content' => 'view',
        'GET discount-codes' => 'view', 'GET me' => 'view', 'GET integrations' => 'settings',
        'GET reports' => 'reports', 'GET report-types' => 'reports', 'GET reports/{type}' => 'reports', 'GET reports/{type}/export/{table}' => 'reports',
        'POST uploads' => 'drops', 'POST competitions' => 'drops', 'PUT competitions/{competition}' => 'drops', 'DELETE competitions/{competition}' => 'drops',
        'POST competitions/{competition}/instant-wins' => 'drops',
        'POST competitions/{competition}/postal-entry' => 'postal',
        'POST competitions/{competition}/draw/prepare' => 'draws', 'POST competitions/{competition}/draw/run' => 'draws', 'POST competitions/{competition}/draw/replay' => 'draws',
        'POST competitions/{competition}/draw/reveal' => 'draws', 'POST competitions/{competition}/draw/announce' => 'draws',
        'POST claims/{claim}/forfeit' => 'draws', 'POST claims/{claim}/forfeit/approve' => 'draws', 'DELETE claims/{claim}/forfeit' => 'draws',
        'POST players/{user}/wallet' => 'players.manage', 'POST players/{user}/suspend' => 'players.manage',
        'PUT claims/{claim}' => 'claims', 'POST claims/{claim}/photo' => 'claims', 'GET claims/{claim}/id-document' => 'claims.id', 'DELETE claims/{claim}/id-document' => 'claims.id',
        'POST orders/{reference}/refunded' => 'refunds',
        'POST discount-codes' => 'promos', 'PUT discount-codes/{code}' => 'promos',
        'PUT settings' => 'announcement', // full settings need 'settings' (owner); checked again in the controller
        'POST content/{kind}' => 'content', 'PUT content/{kind}/{id}' => 'content', 'DELETE content/{kind}/{id}' => 'content',
        'GET waitlist' => 'waitlist', 'GET waitlist/export' => 'waitlist',
        'GET preview-link' => 'preview', 'POST preview-link/rotate' => 'preview',
    ];

    public static function role(User $u): ?string
    {
        if (! $u->is_admin) return null;
        return isset(self::ROLES[$u->admin_role]) ? $u->admin_role : 'owner';
    }

    public static function can(User $u, string $ability): bool
    {
        $role = self::role($u);
        if ($role === null) return false;
        if ($role === 'owner') return true;
        return in_array($ability, self::ABILITIES[$role] ?? [], true);
    }

    /** Abilities a user has (for the admin menu). */
    public static function abilities(User $u): array
    {
        $role = self::role($u);
        if ($role === null) return [];
        $all = array_values(array_unique(array_merge(array_values(self::ROUTES), ['settings', 'staff', 'audit', 'waitlist.delete'])));
        return $role === 'owner' ? $all : self::ABILITIES[$role];
    }

    public static function abilityFor(Request $r): string
    {
        $uri = preg_replace('#^api/admin/#', '', (string) $r->route()?->uri());
        return self::ROUTES[$r->method().' '.$uri] ?? 'owner-only';
    }
}
