<?php

namespace App\Services\MidaMeet\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class SyntheticBillingImport
{
    public function import(string|BillingImportSource $input): int
    {
        $raw = $input instanceof BillingImportSource ? $input->document() : $input;
        $document = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        Validator::make($document, [
            'schema_version' => 'required|integer|in:1', 'synthetic' => 'required|accepted',
            'source' => 'required|string|max:255', 'records' => 'required|array|min:1|max:10000',
        ])->validate();
        if (($document['synthetic'] ?? null) !== true) {
            throw new \InvalidArgumentException('Only explicitly synthetic data may be imported');
        }
        $normalized = array_map($this->normalize(...), $document['records']);
        $hash = hash('sha256', $raw);

        return DB::transaction(function () use ($document, $normalized, $hash): int {
            DB::table('mida_finance_imports')->insertOrIgnore([
                'file_hash' => $hash, 'source' => $document['source'], 'schema_version' => 1,
                // Retain normalized financial data only, never arbitrary meeting content.
                'document' => json_encode(['synthetic' => true, 'records' => $normalized], JSON_THROW_ON_ERROR),
            ]);
            $id = DB::table('mida_finance_imports')->where('file_hash', $hash)->value('id');
            foreach ($normalized as $record) {
                $identity = hash('sha256', json_encode(array_intersect_key($record, array_flip(['kind', 'provider', 'account', 'external_id'])), JSON_THROW_ON_ERROR));
                $payloadHash = hash('sha256', json_encode($record, JSON_THROW_ON_ERROR));
                DB::table('mida_finance_records')->insertOrIgnore([
                    ...array_diff_key($record, ['payload' => true]), 'import_id' => $id,
                    'identity_hash' => $identity, 'payload_hash' => $payloadHash,
                    'payload' => json_encode($record['payload'], JSON_THROW_ON_ERROR),
                ]);
                $saved = DB::table('mida_finance_records')->where('identity_hash', $identity)->where('version', $record['version'])->first();
                if (! $saved || $saved->payload_hash !== $payloadHash) {
                    throw new \InvalidArgumentException('Conflicting immutable billing version; increment version for corrections');
                }
            }

            return (int) $id;
        });
    }

    private function normalize(array $record): array
    {
        $data = Validator::make($record, [
            'kind' => 'required|in:invoice,usage,credit,limit', 'provider' => 'required|string|max:80',
            'account' => 'required|string|max:80', 'service' => 'required|string|max:80',
            'external_id' => 'required|string|max:120', 'version' => 'required|integer|min:1|max:2147483647',
            'from' => 'required|string', 'until' => 'required|string',
            'currency' => 'nullable|regex:/^[A-Z]{3}$/D', 'payload' => 'required|array',
        ])->validate();
        $from = Tariff::date($data['from']);
        $until = Tariff::date($data['until']);
        if ($from >= $until) {
            throw new \InvalidArgumentException('Invalid billing period');
        }
        $rules = [
            'invoice' => ['amount' => 'required', 'complete' => 'required|boolean', 'reason' => 'nullable|in:tax,rounding,provider_adjustment,credit,late_usage'],
            'usage' => ['quantity' => 'nullable', 'unit' => 'required|in:second,hour,credit,character,input_token,output_token,token', 'complete' => 'required|boolean',
                'observed' => 'nullable', 'billable' => 'nullable', 'billed' => 'nullable', 'estimated' => 'nullable', 'eligible' => 'nullable'],
            'credit' => ['granted' => 'nullable', 'balance' => 'nullable', 'unit' => 'required|in:second,hour,credit',
                'balance_status' => 'required|in:synthetic_confirmed,unavailable', 'conditions' => 'required|string|max:500'],
            'limit' => ['threshold' => 'required', 'basis' => 'required|in:estimated,invoiced'],
        ][$data['kind']];
        foreach (['amount', 'quantity', 'observed', 'billable', 'billed', 'estimated', 'eligible', 'granted', 'balance', 'threshold'] as $field) {
            if (isset($rules[$field])) {
                $rules[$field] .= '|string|regex:/^\d{1,18}(?:\.\d{1,12})?$/D';
            }
        }
        $payload = Validator::make($data['payload'], [...$rules,
            'scope' => 'sometimes|required|in:aggregate,bot_session',
            'origin' => 'sometimes|required|in:workspace_usage,bot_lifecycle,billing_document,manual_correction',
            'reference' => 'sometimes|required|string|max:255',
            'workspace_id' => 'sometimes|required|string|max:80', 'region' => 'sometimes|required|string|max:80',
            'bot_id' => 'sometimes|nullable|string|max:80', 'session_id' => 'sometimes|nullable|string|max:80',
            'recording_id' => 'sometimes|nullable|string|max:80',
        ])->validate();
        if (($payload['scope'] ?? null) === 'bot_session' && (empty($payload['bot_id']) || empty($payload['session_id']))) {
            throw new \InvalidArgumentException('Bot sessions require explicit identities');
        }
        if (($payload['scope'] ?? null) === 'aggregate' && array_filter(array_intersect_key($payload, array_flip(['bot_id', 'session_id', 'recording_id'])))) {
            throw new \InvalidArgumentException('Aggregate data cannot claim bot attribution');
        }
        if (in_array($payload['origin'] ?? null, ['workspace_usage', 'bot_lifecycle'])
            && ($data['kind'] !== 'usage' || isset($payload['billed']))) {
            throw new \InvalidArgumentException('Usage observations are not billing evidence');
        }
        if (in_array($data['kind'], ['invoice', 'limit']) && empty($data['currency'])) {
            throw new \InvalidArgumentException('Monetary records require a currency');
        }
        if ($data['kind'] === 'credit' && $payload['balance_status'] === 'unavailable' && ($payload['balance'] ?? null) !== null) {
            throw new \InvalidArgumentException('Unavailable credit balance must be null');
        }
        if ($data['kind'] === 'credit' && $payload['balance_status'] === 'synthetic_confirmed' && ! isset($payload['balance'])) {
            throw new \InvalidArgumentException('Confirmed synthetic balance is required');
        }
        ksort($payload);

        return [
            'kind' => $data['kind'], 'provider' => $data['provider'], 'account' => $data['account'],
            'service' => $data['service'], 'external_id' => $data['external_id'], 'version' => (int) $data['version'],
            'from' => $from->format($from->format('u') === '000000' ? 'Y-m-d\TH:i:s\Z' : 'Y-m-d\TH:i:s.u\Z'),
            'until' => $until->format($until->format('u') === '000000' ? 'Y-m-d\TH:i:s\Z' : 'Y-m-d\TH:i:s.u\Z'),
            'currency' => $data['currency'] ?? null, 'payload' => $payload,
        ];
    }
}
