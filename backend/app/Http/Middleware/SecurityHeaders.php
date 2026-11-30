<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Hardening headers for every API response (JSON is never meant to be framed, sniffed or cached publicly). */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $res = $next($request);
        $h = $res->headers;
        $h->set('X-Content-Type-Options', 'nosniff', false);
        $h->set('X-Frame-Options', 'DENY', false);
        $h->set('Referrer-Policy', 'no-referrer', false);
        if (! $h->has('Content-Security-Policy')) $h->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
        if ($request->isSecure()) $h->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains', false);
        // Player and admin data must never sit in a shared cache.
        if ($request->bearerToken()) $h->set('Cache-Control', 'private, no-store');
        return $res;
    }
}
