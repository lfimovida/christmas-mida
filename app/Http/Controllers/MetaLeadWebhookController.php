<?php

namespace App\Http\Controllers;

use App\Services\MetaLeads\MetaLeadAdsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * LF-100054 — webhook dos lead ads da Meta (Facebook/Instagram).
 *
 * GET: o aperto de mão da subscrição (hub.mode=subscribe + verify token →
 * devolve o hub.challenge). POST: verifica a X-Hub-Signature-256 sobre o corpo
 * cru e regista cada `leadgen` em meta_lead_events (idempotente pelo
 * leadgen_id). Não lê a Graph API aqui: responde já, e o meta-leads:process
 * trata as leads a seguir. Ambas 404 com a integração desligada.
 */
class MetaLeadWebhookController extends Controller
{
    /** Ver WhatsAppWebhookController::MAX_CHALLENGE_LENGTH: não refletir lixo. */
    private const MAX_CHALLENGE_LENGTH = 128;

    /** Um aviso de leadgen tem centenas de bytes; a Meta junta poucos por POST. */
    private const MAX_BODY_BYTES = 256 * 1024;

    public function verify(Request $request)
    {
        abort_unless(MetaLeadAdsService::enabled(), 404);

        // O PHP troca o «.» de hub.mode por «_» na query string.
        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = mb_substr((string) $request->query('hub_challenge', ''), 0, self::MAX_CHALLENGE_LENGTH);
        $expected = (string) config('services.meta_leads.verify_token');

        if ($mode === 'subscribe' && $expected !== '' && is_string($token) && hash_equals($expected, $token)) {
            return response($challenge, 200)
                ->header('Content-Type', 'text/plain')
                ->header('X-Content-Type-Options', 'nosniff');
        }

        return response('Forbidden', 403)->header('X-Content-Type-Options', 'nosniff');
    }

    public function handle(Request $request)
    {
        abort_unless(MetaLeadAdsService::enabled(), 404);

        $body = $request->getContent();
        if (strlen($body) > self::MAX_BODY_BYTES) {
            return response('Payload Too Large', 413);
        }

        if (! MetaLeadAdsService::signatureValid($body, $request->header('X-Hub-Signature-256'))) {
            Log::warning('Meta lead ads webhook rejected — invalid or missing signature');

            return response('Forbidden', 403);
        }

        $payload = json_decode($body, true);
        if (! is_array($payload)) {
            return response('Bad Request', 400);
        }

        $recorded = MetaLeadAdsService::recordWebhook($payload);

        return response()->json(['received' => true, 'recorded' => $recorded]);
    }
}
