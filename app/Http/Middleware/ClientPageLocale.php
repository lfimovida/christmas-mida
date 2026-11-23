<?php

namespace App\Http\Middleware;

use App\Support\Features;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * LF-1814 — the language the client chose on a public client page
 * (`/docs/{token}`, more pages later) also applies to the messages the
 * server sends back (validation errors, refusals): lang/en.json.
 *
 * The page sends its choice in the `X-Client-Lang` header on every Inertia
 * visit; `?lang=` is accepted too (the link a consultant sends, phase 2).
 * Only a language the environment enabled (Features::clientPageLanguages())
 * is applied; anything else, or the flag off, leaves the app locale (pt).
 */
class ClientPageLocale
{
    public const HEADER = 'X-Client-Lang';

    public function handle(Request $request, Closure $next): Response
    {
        $lang = $request->header(self::HEADER) ?? $request->query('lang');

        if (! is_string($lang) || ! in_array($lang, Features::clientPageLanguages(), true)) {
            return $next($request);
        }

        // Back to the app locale afterwards, so nothing else that runs in this
        // process (a second request in a test, a terminating callback) speaks it.
        $previous = App::getLocale();
        App::setLocale($lang);
        try {
            return $next($request);
        } finally {
            App::setLocale($previous);
        }
    }
}
