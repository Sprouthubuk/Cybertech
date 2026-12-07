<?php

namespace App\Http\Middleware;

use App\Support\AdminPermissions;
use App\Support\AdminAudit;
use Closure;
use Illuminate\Http\Request;

class EnsureAdmin
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        abort_unless($user?->is_admin, 403, 'Admins only.');
        abort_unless(AdminPermissions::can($user, AdminPermissions::abilityFor($request)), 403, 'Your staff role doesn\'t allow this.');

        $response = $next($request);

        // Record every change, plus exports and ID document views, once they have succeeded.
        $path = (string) $request->route()?->uri();
        if ($response->getStatusCode() < 400 && ($request->method() !== 'GET' || str_contains($path, 'export') || str_contains($path, 'id-document'))) {
            AdminAudit::record($request, $user);
        }
        return $response;
    }
}
