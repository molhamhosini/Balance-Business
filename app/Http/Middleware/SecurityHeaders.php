<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browser-side protections on every response: no framing by other sites (clickjacking),
 * no MIME sniffing, no referrer leaks of signed links, no search-engine indexing,
 * HTTPS pinned with HSTS once the site is served over HTTPS.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $h = $response->headers;

        $h->set('X-Frame-Options', 'SAMEORIGIN', false);
        $h->set('X-Content-Type-Options', 'nosniff', false);
        $h->set('Referrer-Policy', 'same-origin', false);
        $h->set('X-Robots-Tag', 'noindex, nofollow', false);
        $h->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()', false);
        $h->set('Cross-Origin-Opener-Policy', 'same-origin', false);
        if (! $h->has('Content-Security-Policy')) {
            // Filament/Livewire need inline scripts and styles, so the policy locks down what can be
            // locked down without breaking the panel: framing, plugins, <base> and form targets.
            $h->set('Content-Security-Policy', "frame-ancestors 'self'; object-src 'none'; base-uri 'self'; form-action 'self'");
        }
        if ($request->isSecure()) {
            $h->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains', false);
        }
        $h->remove('X-Powered-By');
        if (function_exists('header_remove') && ! headers_sent()) {
            header_remove('X-Powered-By');
        }

        return $response;
    }
}
