<?php

namespace App\Http\Controllers;

use App\Models\PortalRobotSession;
use App\Services\PortalRobot\PortalRobotSessionService;
use App\Services\PortalRobot\PortalRobotSigner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * LF-1560 (fatia 2) — o serviço de sessões dos portais chama a plataforma de
 * volta: `POST /internal/portal-robot/sessions/{uuid}/{streaming|authenticated|failed|result|closed}`.
 * `closed` (LF-1628) is the last one: the session browser is destroyed.
 *
 * A autenticação é a assinatura HMAC do pedido (método, caminho e corpo, com
 * a hora), com o segredo partilhado; sem ela, 401. Nada aqui recebe dados de
 * login: o serviço só manda estados, o manifest do robô e os PDFs.
 */
class PortalRobotCallbackController extends Controller
{
    private const KINDS = ['streaming', 'authenticated', 'failed', 'result', 'closed'];

    public function handle(Request $request, string $uuid, string $kind): JsonResponse
    {
        abort_unless(PortalRobotSessionService::available(), 404);
        abort_unless(in_array($kind, self::KINDS, true), 404);
        if (! PortalRobotSigner::verify($request->header(PortalRobotSigner::HEADER), 'POST', $request->getPathInfo(), (string) $request->getContent())) {
            return response()->json(['error' => 'signature'], 401);
        }

        $session = PortalRobotSession::where('uuid', $uuid)->first();
        if (! $session) {
            return response()->json(['error' => 'unknown_session'], 404);
        }
        $payload = json_decode((string) $request->getContent(), true);
        if (! is_array($payload)) {
            return response()->json(['error' => 'invalid_json'], 400);
        }

        $accepted = match ($kind) {
            'result' => PortalRobotSessionService::result(
                $session,
                is_array($payload['manifest'] ?? null) ? $payload['manifest'] : [],
                is_array($payload['files'] ?? null) ? $payload['files'] : []
            ),
            // accepted on a session that already ended (cancel/fail end it first); a repeat is a no-op
            'closed' => PortalRobotSessionService::closed($session, $payload),
            default => PortalRobotSessionService::event($session, $kind, $payload),
        };

        return $accepted
            ? response()->json(['ok' => true])
            : response()->json(['error' => 'session_over'], 409);
    }
}
