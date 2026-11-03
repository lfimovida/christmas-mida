<?php

namespace App\Http\Controllers;

use App\Models\AcademyModule;
use App\Models\AcademyVideoGeneration;
use App\Services\Academy\VideoGeneration\VideoGenerationService;
use App\Support\UploadLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * LF-100445 — o worker dos vídeos de formação a devolver o resultado
 * (`POST /api/academia-videos/{uuid}`).
 *
 * Sem sessão: cada pedido traz `Authorization: Bearer <callback_token>`, o
 * token que a plataforma deu a ESTE pedido (guardado só como sha256). O token
 * de um pedido não abre outro (401).
 *
 *   status=generating                       o worker começou
 *   status=ready (multipart, `video` MP4,    o vídeo está feito: entra no módulo
 *                 `duration` opcional)
 *   status=failed, error=…                  o worker desistiu
 *
 * O worker repete até 2xx; 410 = o pedido (ou o módulo) já não existe, desiste.
 * Uma segunda entrega do mesmo vídeo responde 200 sem o voltar a gravar.
 */
class AcademyVideoCallbackController extends Controller
{
    public function __invoke(Request $request, VideoGenerationService $service, string $uuid): JsonResponse
    {
        $generation = AcademyVideoGeneration::where('uuid', $uuid)->first();
        if (! $generation) {
            return response()->json(['error' => 'gone'], 410);
        }
        if (! $generation->tokenMatches($request->bearerToken())) {
            return response()->json(['error' => 'unauthorized'], 401);
        }
        if (! AcademyModule::whereKey($generation->module_id)->exists()) {
            return response()->json(['error' => 'gone'], 410);
        }

        $status = (string) $request->input('status');

        if ($status === AcademyVideoGeneration::READY) {
            $maxMb = UploadLimit::effectiveVideoUploadMb();
            $validator = Validator::make($request->all(), [
                'video' => 'required|file|mimetypes:video/mp4|max:'.($maxMb * 1024),
                'duration' => 'nullable|numeric|min:0',
            ]);
            if ($validator->fails()) {
                return response()->json(['error' => 'invalid', 'details' => $validator->errors()->first()], 422);
            }

            $duration = $request->filled('duration') ? (float) $request->input('duration') : null;
            $video = $service->ready($generation, $request->file('video'), $duration);

            return response()->json(['ok' => true, 'video_id' => $video->id]);
        }

        if ($status === AcademyVideoGeneration::FAILED) {
            $service->failed($generation, mb_substr((string) $request->input('error', ''), 0, 500));

            return response()->json(['ok' => true]);
        }

        if ($status === AcademyVideoGeneration::GENERATING) {
            $service->generating($generation);

            return response()->json(['ok' => true]);
        }

        return response()->json(['error' => 'invalid', 'details' => 'status tem de ser generating, ready ou failed'], 422);
    }
}
