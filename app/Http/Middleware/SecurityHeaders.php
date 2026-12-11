<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        return self::apply($next($request), $request);
    }

    public static function apply(Response $response, Request $request): Response
    {
        $sensitivePage = self::isSensitivePage($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set(
            'Referrer-Policy',
            $sensitivePage ? 'no-referrer' : ($response->headers->get('Referrer-Policy') ?? 'strict-origin-when-cross-origin'),
        );
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        $response->headers->set(
            'Content-Security-Policy',
            $response->headers->get('Content-Security-Policy')
                ?? "base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'",
        );

        if ($sensitivePage) {
            if (! str_contains((string) $response->headers->get('Cache-Control'), 'no-store')) {
                $response->headers->set('Cache-Control', 'no-store, private, max-age=0');
            }
            if (! $response->headers->has('Pragma')) {
                $response->headers->set('Pragma', 'no-cache');
            }
            if (! $response->headers->has('Expires')) {
                $response->headers->set('Expires', '0');
            }
            if (! $response->headers->has('X-Robots-Tag')) {
                $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
            }
        }

        if ($response->getStatusCode() >= 400 && ! $response->headers->has('X-Robots-Tag')) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
        }

        if (config('app.env') === 'production' && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }

    private static function isSensitivePage(Request $request): bool
    {
        return $request->user() !== null
            || $request->routeIs(
                'login',
                'password.*',
                'verification.*',
                'mfa.*',
                'profile.*',
                'invitations.*',
            );
    }
}
