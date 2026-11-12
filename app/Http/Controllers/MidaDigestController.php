<?php

namespace App\Http\Controllers;

use App\Services\MidaDigest\MidaDigestService;
use App\Support\MidaAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The one endpoint that lets Mida speak first: what is worth raising today for
 * the caller, at most three lines. Session-authenticated (web-api) and behind
 * the same visibility gate as the rest of her API — a user who cannot see her
 * cannot ask her what is new either.
 */
class MidaDigestController extends Controller
{
    public function __construct()
    {
        if (! MidaAccess::forUser(request()->user(), request())) {
            abort(404);
        }
    }

    public function index(Request $request, MidaDigestService $service): JsonResponse
    {
        // LF-1737 — a conta do evento não lê dados da plataforma, nem no resumo do dia.
        if (\App\Support\MidaEventMode::forUser($request->user())) {
            return response()->json(['items' => []]);
        }

        return response()->json([
            'items' => $service->forUser($request->user()),
        ]);
    }
}
