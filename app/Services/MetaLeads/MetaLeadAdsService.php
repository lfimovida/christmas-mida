<?php

namespace App\Services\MetaLeads;

use App\Models\Lead;
use App\Models\MarketingConsent;
use App\Models\MetaLeadEvent;
use App\Services\EmailNotificationService;
use App\Services\LeadCaptureService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * LF-100054 — Leads Fase 3: lead ads da Meta → Centro de Leads.
 *
 * 1. O webhook (MetaLeadWebhookController) verifica a assinatura e regista cada
 *    `leadgen` em meta_lead_events, uma vez por leadgen_id (idempotente).
 * 2. O `meta-leads:process` (agendado, de minuto a minuto) lê cada lead
 *    pendente na Graph API e entra pelo MESMO caminho das capturas do site,
 *    o LeadCaptureService (centro_lf, no centro por distribuir, com dedupe por
 *    email/telefone). Regista o consentimento de marketing como as outras
 *    entradas (MarketingConsent::record), mas só quando o formulário da Meta
 *    fez a pergunta. Avisa pelas Definições de Email (`new_meta_lead`).
 *
 * Desligado de origem (services.meta_leads.enabled): sem a flag, nada disto corre.
 */
class MetaLeadAdsService
{
    /** Campos do formulário da Meta que são a pessoa, não uma resposta. */
    private const IDENTITY_FIELDS = ['full_name', 'first_name', 'last_name', 'email', 'phone_number', 'phone'];

    private const MAX_NOTE_LENGTH = 2000;

    public function __construct(private MetaLeadGraphClient $client)
    {
    }

    public static function enabled(): bool
    {
        return (bool) config('services.meta_leads.enabled');
    }

    /**
     * X-Hub-Signature-256 = "sha256=" + HMAC-SHA256(corpo cru, segredo da app).
     * Sem segredo configurado o webhook fica fechado: nunca se aceita um aviso
     * por assinar.
     */
    public static function signatureValid(string $body, ?string $header): bool
    {
        $secret = (string) config('services.meta_leads.app_secret');
        if ($secret === '' || $header === null || $header === '') {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $body, $secret), $header);
    }

    /**
     * Regista os avisos `leadgen` de um POST da Meta. Uma lead que já tem linha
     * (a Meta reenvia) não muda nada.
     *
     * @return int quantas leads novas ficaram por tratar
     */
    public static function recordWebhook(array $payload): int
    {
        if (($payload['object'] ?? null) !== 'page') {
            return 0;
        }

        $pages = self::allowedPages();
        $recorded = 0;

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                if (! is_array($change) || ($change['field'] ?? null) !== 'leadgen' || ! is_array($change['value'] ?? null)) {
                    continue;
                }
                $value = $change['value'];
                $leadgenId = self::metaId($value['leadgen_id'] ?? null);
                if ($leadgenId === null) {
                    continue;
                }
                $pageId = self::metaId($value['page_id'] ?? ($entry['id'] ?? null));
                if ($pages !== [] && ! in_array($pageId, $pages, true)) {
                    Log::notice('Meta lead ads: aviso de uma página que não é da L&F, ignorado', ['page_id' => $pageId]);
                    continue;
                }

                $created = is_numeric($value['created_time'] ?? null)
                    ? now()->setTimestamp((int) $value['created_time'])
                    : null;

                $recorded += DB::table('meta_lead_events')->insertOrIgnore([
                    'leadgen_id' => $leadgenId,
                    'page_id' => $pageId,
                    'form_id' => self::metaId($value['form_id'] ?? null),
                    'ad_id' => self::metaId($value['ad_id'] ?? null),
                    'status' => MetaLeadEvent::STATUS_PENDING,
                    'attempts' => 0,
                    'meta_created_at' => $created,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        return $recorded;
    }

    /** Os ids da Meta são números em texto; outra coisa não se grava. */
    private static function metaId(mixed $value): ?string
    {
        $value = is_int($value) ? (string) $value : $value;

        return is_string($value) && preg_match('/^\d{1,64}$/', $value) ? $value : null;
    }

    /** @return list<string> */
    private static function allowedPages(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) config('services.meta_leads.page_ids')))));
    }

    /** Ligada e com o que é preciso para ler a Graph API. */
    public static function canFetch(): bool
    {
        return self::enabled()
            && (string) config('services.meta_leads.page_access_token') !== ''
            && (string) config('services.meta_leads.app_secret') !== '';
    }

    /**
     * Trata até $limit leads pendentes (e as que ficaram a meio há muito).
     *
     * @return array<string, int> contagem por estado final
     */
    public function processPending(int $limit = 25): array
    {
        $counts = [];

        MetaLeadEvent::query()
            ->where(function ($q) {
                $q->where('status', MetaLeadEvent::STATUS_PENDING)
                    ->orWhere(fn ($q) => $q->where('status', MetaLeadEvent::STATUS_PROCESSING)
                        ->where('updated_at', '<', now()->subMinutes(MetaLeadEvent::STALE_PROCESSING_MINUTES)));
            })
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (MetaLeadEvent $event) use (&$counts) {
                $status = $this->process($event);
                if ($status !== null) {
                    $counts[$status] = ($counts[$status] ?? 0) + 1;
                }
            });

        return $counts;
    }

    /**
     * Trata uma lead: reclama-a (só um processo de cada vez), lê-a na Graph e
     * entra no Centro de Leads.
     *
     * @return string|null o estado final, ou null se outro processo a tinha
     */
    public function process(MetaLeadEvent $event): ?string
    {
        $claimed = MetaLeadEvent::query()
            ->whereKey($event->id)
            ->where('status', $event->status)
            ->where('updated_at', $event->updated_at)
            ->whereIn('status', [MetaLeadEvent::STATUS_PENDING, MetaLeadEvent::STATUS_PROCESSING])
            ->update([
                'status' => MetaLeadEvent::STATUS_PROCESSING,
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => now(),
            ]);
        if ($claimed !== 1) {
            return null;
        }
        $event->refresh();

        try {
            $graphLead = $this->client->fetch($event->leadgen_id);
            $lead = $this->capture($event, $graphLead);
        } catch (MetaLeadFetchException $e) {
            return $this->fail($event, Str::limit($e->getMessage(), 120, ''));
        } catch (\Throwable $e) {
            Log::warning('Meta lead ads: falha ao tratar a lead', ['event_id' => $event->id, 'error' => get_class($e)]);

            return $this->fail($event, 'exception');
        }

        if ($lead === null) {
            // Sem email nem telefone não há lead (LeadCaptureService), e repetir não muda isso.
            $event->forceFill([
                'status' => MetaLeadEvent::STATUS_IGNORED,
                'last_error' => 'no_contact',
                'processed_at' => now(),
            ])->save();

            return MetaLeadEvent::STATUS_IGNORED;
        }

        $event->forceFill([
            'status' => MetaLeadEvent::STATUS_PROCESSED,
            'last_error' => null,
            'lead_id' => $lead->id,
            'processed_at' => now(),
        ])->save();

        return MetaLeadEvent::STATUS_PROCESSED;
    }

    private function fail(MetaLeadEvent $event, string $code): string
    {
        $final = $event->attempts >= MetaLeadEvent::MAX_ATTEMPTS;
        $event->forceFill([
            'status' => $final ? MetaLeadEvent::STATUS_FAILED : MetaLeadEvent::STATUS_PENDING,
            'last_error' => $code,
            'processed_at' => $final ? now() : null,
        ])->save();

        if ($final) {
            Log::error('Meta lead ads: lead desistida depois de '.MetaLeadEvent::MAX_ATTEMPTS.' tentativas', [
                'event_id' => $event->id,
                'error' => $code,
            ]);
        }

        return $event->status;
    }

    /** A lead da Graph → Centro de Leads, consentimento e aviso. */
    private function capture(MetaLeadEvent $event, array $graphLead): ?Lead
    {
        $person = self::personFrom($graphLead);
        $formId = self::metaId($graphLead['form_id'] ?? null) ?? $event->form_id;
        $adId = self::metaId($graphLead['ad_id'] ?? null) ?? $event->ad_id;

        $note = 'Lead de um anúncio da Meta (Facebook/Instagram)'
            .($formId ? ", formulário {$formId}" : '')
            .($adId ? ", anúncio {$adId}" : '')
            .'.';
        if ($person['answers'] !== []) {
            $note .= "\n".implode("\n", $person['answers']);
        }

        $interest = self::interestFor($formId);

        $lead = LeadCaptureService::capture([
            'source' => 'centro_lf',
            'capture_channel' => Lead::CHANNEL_META_LEAD_ADS,
            'interest' => $interest,
            'name' => $person['name'],
            'email' => $person['email'],
            'phone' => $person['phone'],
            'notes' => Str::limit($note, self::MAX_NOTE_LENGTH, '…'),
        ]);

        if (! $lead) {
            return null;
        }

        $consent = self::marketingConsentFrom($graphLead);
        if ($consent !== null) {
            // Depois da lead: perder a linha do consentimento não pode custar a lead.
            MarketingConsent::record(
                MarketingConsent::SOURCE_META_LEAD_ADS,
                $person['email'],
                $consent,
                $lead,
                $person['name'],
            );
        }

        try {
            EmailNotificationService::send('new_meta_lead', [
                'lead_id' => $lead->id,
                'lead_name' => $person['name'],
                'lead_email' => $person['email'],
                'lead_phone' => $person['phone'],
                'interest' => $interest,
                'form_id' => $formId,
                'repeat' => ! $lead->wasRecentlyCreated,
                'marketing_consent' => $consent,
                'detail_url' => route('leads.show', $lead->id),
            ], $lead);
        } catch (\Throwable $e) {
            Log::warning('Meta lead ads: aviso por email falhou', ['lead_id' => $lead->id, 'error' => get_class($e)]);
        }

        return $lead;
    }

    /**
     * Os campos de uma lead da Graph: a pessoa (nome, email, telefone) e as
     * outras respostas do formulário, como linhas «pergunta: resposta».
     *
     * @return array{name: ?string, email: ?string, phone: ?string, answers: list<string>}
     */
    public static function personFrom(array $graphLead): array
    {
        $fields = [];
        foreach ((array) ($graphLead['field_data'] ?? []) as $field) {
            if (! is_array($field) || ! is_string($field['name'] ?? null)) {
                continue;
            }
            $values = array_values(array_filter(
                array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', (array) ($field['values'] ?? [])),
                fn ($v) => $v !== ''
            ));
            if ($values !== []) {
                $fields[Str::lower($field['name'])] = $values;
            }
        }

        $name = $fields['full_name'][0]
            ?? (trim(($fields['first_name'][0] ?? '').' '.($fields['last_name'][0] ?? '')) ?: null);
        $email = $fields['email'][0] ?? null;
        $email = $email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) ? Str::lower($email) : null;
        $phone = $fields['phone_number'][0] ?? $fields['phone'][0] ?? null;

        $answers = [];
        foreach ($fields as $key => $values) {
            if (in_array($key, self::IDENTITY_FIELDS, true)) {
                continue;
            }
            $answers[] = Str::limit(str_replace('_', ' ', $key), 120, '…').': '.Str::limit(implode(', ', $values), 300, '…');
        }

        return [
            'name' => $name !== null ? Str::limit($name, 255, '') : null,
            'email' => $email,
            'phone' => $phone !== null ? Str::limit($phone, 40, '') : null,
            'answers' => $answers,
        ];
    }

    /**
     * A resposta à caixa de marketing do formulário da Meta, ou null se o
     * formulário não a tinha (ou não está configurada): nesse caso não se
     * regista nada, porque a pergunta não foi feita.
     */
    public static function marketingConsentFrom(array $graphLead): ?bool
    {
        $key = (string) config('services.meta_leads.marketing_consent_key');
        if ($key === '') {
            return null;
        }

        foreach ((array) ($graphLead['custom_disclaimer_responses'] ?? []) as $response) {
            if (is_array($response) && ($response['checkbox_key'] ?? null) === $key) {
                return filter_var($response['is_checked'] ?? false, FILTER_VALIDATE_BOOLEAN);
            }
        }

        return null;
    }

    /** «formId:financiamento,formId2:seguro»; o resto cai no interesse por omissão. */
    public static function interestFor(?string $formId): string
    {
        $map = [];
        foreach (explode(',', (string) config('services.meta_leads.form_interests')) as $pair) {
            [$form, $interest] = array_pad(array_map('trim', explode(':', $pair, 2)), 2, '');
            if ($form !== '' && in_array($interest, Lead::INTERESTS, true)) {
                $map[$form] = $interest;
            }
        }

        $default = (string) config('services.meta_leads.default_interest');

        return $map[(string) $formId] ?? (in_array($default, Lead::INTERESTS, true) ? $default : 'seguro');
    }

    /** As linhas (só ids) tratadas há mais do que a retenção saem. */
    public static function purgeOldEvents(): int
    {
        $days = max(1, (int) config('services.meta_leads.event_retention_days', 90));

        return MetaLeadEvent::query()
            ->whereIn('status', [MetaLeadEvent::STATUS_PROCESSED, MetaLeadEvent::STATUS_IGNORED, MetaLeadEvent::STATUS_FAILED])
            ->where('processed_at', '<', now()->subDays($days))
            ->delete();
    }
}
