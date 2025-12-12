<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware to ensure session is available for API routes
 * This is needed because Sanctum's EnsureFrontendRequestsAreStateful
 * might not recognize requests as stateful on the server
 */
class EnsureApiSession
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // If session is not started, try to start it from cookies
        if (!$request->hasSession()) {
            // Get session ID from cookie
            $sessionName = config('session.cookie');
            $sessionId = $request->cookie($sessionName);
            
            if ($sessionId) {
                // Try to load the session
                $session = app('session.store');
                $session->setId($sessionId);
                $session->start();
                $request->setLaravelSession($session);
            }
        }

        return $next($request);
    }
}

