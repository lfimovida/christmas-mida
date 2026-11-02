<?php

namespace App\Services\MetaLeads;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * LF-100054 — lê UMA lead na Graph API da Meta (GET /{leadgen_id}).
 *
 * O webhook só traz ids; os campos do formulário (nome, email, telefone,
 * respostas, caixas de consentimento) vêm daqui, com o token da página
 * (leads_retrieval) e o appsecret_proof. Só corre com a integração ligada e as
 * credenciais no ambiente (MetaLeadAdsService::canFetch); nos testes a Graph é
 * um Http::fake com os fixtures de tests/Fixtures/meta-leads/.
 */
class MetaLeadGraphClient
{
    private const FIELDS = 'id,created_time,form_id,ad_id,campaign_id,is_organic,field_data,custom_disclaimer_responses';

    /**
     * @return array<string, mixed> a lead tal como a Graph a devolve
     *
     * @throws MetaLeadFetchException com um código técnico (nunca o corpo da resposta)
     */
    public function fetch(string $leadgenId): array
    {
        $config = config('services.meta_leads');
        $token = (string) ($config['page_access_token'] ?? '');
        $secret = (string) ($config['app_secret'] ?? '');

        if ($token === '' || $secret === '') {
            throw new MetaLeadFetchException('not_configured');
        }

        $url = rtrim((string) $config['graph_url'], '/').'/'.trim((string) $config['api_version'], '/').'/'.rawurlencode($leadgenId);

        try {
            $response = Http::timeout(10)
                ->connectTimeout(5)
                ->acceptJson()
                ->withToken($token)
                ->get($url, [
                    'fields' => self::FIELDS,
                    'appsecret_proof' => hash_hmac('sha256', $token, $secret),
                ]);
        } catch (ConnectionException) {
            throw new MetaLeadFetchException('graph_unreachable');
        }

        if (! $response->successful()) {
            throw new MetaLeadFetchException('graph_http_'.$response->status());
        }

        $lead = $response->json();
        if (! is_array($lead) || (string) ($lead['id'] ?? '') !== $leadgenId) {
            throw new MetaLeadFetchException('graph_unexpected_body');
        }

        return $lead;
    }
}
