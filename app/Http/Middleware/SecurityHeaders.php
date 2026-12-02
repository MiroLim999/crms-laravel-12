<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Browser security headers on every response.
 *
 * SAMEORIGIN rather than DENY: Account Settings prints the recovery codes
 * through a same-origin iframe.
 *
 * Content-Security-Policy: a script runs only if it comes from CRMS itself or
 * carries this request's nonce (`<script @nonce>` in a view; Vite adds it to
 * its own tags). So a script slipped into a page (a value, a file name) never
 * runs, and nothing on a page can send data to another site: the only other
 * address a page may talk to is the OCR service, for model uploads.
 * CRMS_CSP=report-only (or off) is the way back if a page ever breaks.
 *
 * Cache-Control: no-store on every response that did not choose its own
 * caching, so no page with records on it is kept by the browser.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        // Before the views render, so @nonce and @vite print this request's nonce.
        Vite::useCspNonce();

        $response = $next($request);

        $headers = $response->headers;
        // Only where the response has not set its own: set(..., false) would append a second value.
        $defaults = [
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
            'Cross-Origin-Opener-Policy' => 'same-origin',
        ];
        if ($request->isSecure()) {
            $defaults['Strict-Transport-Security'] = 'max-age=31536000';
        }

        $mode = config('crms.csp');
        if ($mode !== 'off') {
            $name = $mode === 'report-only' ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy';
            $defaults[$name] = self::policy(Vite::cspNonce());
        }

        foreach ($defaults as $name => $value) {
            if (! $headers->has($name)) {
                $headers->set($name, $value);
            }
        }

        // Pages hold names and register values: the browser must not keep
        // them on disk or show them again with Back after signing out. Only a
        // response that chose its own caching (a crop kept for a few minutes,
        // say) is left as it is.
        if (! $headers->hasCacheControlDirective('no-store')
            && ! $headers->hasCacheControlDirective('max-age')
            && ! $headers->hasCacheControlDirective('s-maxage')
            && ! $headers->hasCacheControlDirective('public')) {
            $headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }

    public static function policy(string $nonce): string
    {
        $scripts = ["'self'", "'nonce-{$nonce}'"];
        $styles = ["'self'", "'unsafe-inline'"]; // style="" attributes and the charts' own styles
        $connect = ["'self'", 'blob:', 'data:'];

        // The browser uploads OCR models straight to the service.
        $ocr = self::origin((string) config('services.ocr.browser_url'));
        if ($ocr !== null) {
            $connect[] = $ocr;
        }

        // `npm run dev`: scripts, styles and live reload come from Vite's server.
        if (Vite::isRunningHot()) {
            $hot = self::origin(trim((string) @file_get_contents(public_path('hot'))));
            if ($hot !== null) {
                array_push($scripts, $hot);
                array_push($styles, $hot);
                array_push($connect, $hot, preg_replace('/^http/', 'ws', $hot));
            }
        }

        return implode('; ', [
            "default-src 'self'",
            'script-src '.implode(' ', $scripts),
            'style-src '.implode(' ', $styles),
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            'connect-src '.implode(' ', array_unique($connect)),
            "worker-src 'self' blob:", // pdf.js reads PDFs in a worker
            "frame-src 'self' blob:",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
        ]);
    }

    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
