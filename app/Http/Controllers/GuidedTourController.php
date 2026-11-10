<?php

namespace App\Http\Controllers;

use App\Models\GuidedTourProgress;
use App\Support\GuidedTours;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * LF-1553 — guarda que a pessoa viu (chegou ao fim) ou saltou uma visita
 * guiada, na versão atual da visita. A visita que a pessoa não pode receber
 * (desligada, formando, página que a função não abre, chave inventada) é 404,
 * como a página que ela não pode ver.
 */
class GuidedTourController extends Controller
{
    public function store(Request $request, string $key): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'string', Rule::in(GuidedTourProgress::STATUSES)],
        ]);

        $row = GuidedTours::record($request->user(), $key, $data['status']);
        abort_if($row === null, 404);

        return response()->json([
            'key' => $row->tour_key,
            'version' => $row->version,
            'status' => $row->status,
        ]);
    }
}
