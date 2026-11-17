<?php

namespace App\Services\MidaMeet\Finance;

use Illuminate\Support\Facades\Validator;

/** Local normalized contract, not a Recall API response or an HTTP client. */
final class RecallBillingImportSource implements BillingImportSource
{
    public function __construct(private array $document) {}

    public function document(): string
    {
        $data = Validator::make($this->document, [
            'contract_version' => 'required|integer|in:1', 'synthetic' => 'required|boolean',
            'source' => 'required|string|max:255', 'workspace_id' => 'required|string|max:80',
            'region' => 'required|in:eu-central-1,us-east-1,us-west-2,ap-northeast-1',
            'account' => 'required|string|max:80', 'records' => 'required|array|min:1|max:10000',
        ])->validate();
        if ($data['synthetic'] !== true) {
            throw new \InvalidArgumentException('Recall preparation accepts synthetic documents only');
        }

        $records = [];
        foreach ($data['records'] as $record) {
            $reference = Validator::make($record, [
                'kind' => 'required|in:usage,invoice,credit',
                'scope' => 'required|in:aggregate,bot_session',
                'origin' => 'required|in:workspace_usage,bot_lifecycle,billing_document,manual_correction',
                'reference' => 'required|string|max:255',
                'bot_id' => 'nullable|string|max:80', 'session_id' => 'nullable|string|max:80',
                'recording_id' => 'nullable|string|max:80', 'payload' => 'required|array',
            ])->validate();
            if ($reference['scope'] === 'bot_session' && (empty($reference['bot_id']) || empty($reference['session_id']))) {
                throw new \InvalidArgumentException('Bot sessions require explicit bot and session identities');
            }
            if ($reference['scope'] === 'aggregate' && array_filter(array_intersect_key($reference, array_flip(['bot_id', 'session_id', 'recording_id'])))) {
                throw new \InvalidArgumentException('Aggregate records cannot claim bot attribution');
            }
            if ($reference['origin'] === 'bot_lifecycle' && $reference['scope'] !== 'bot_session') {
                throw new \InvalidArgumentException('Lifecycle observations require a bot session');
            }
            if ($reference['origin'] === 'workspace_usage' && ($reference['kind'] !== 'usage' || $reference['scope'] !== 'aggregate')) {
                throw new \InvalidArgumentException('Workspace usage is aggregate usage, not an invoice');
            }
            if (! in_array($reference['origin'], ['billing_document', 'manual_correction'])
                && ($reference['kind'] !== 'usage' || isset($reference['payload']['billed']))) {
                throw new \InvalidArgumentException('Observed usage cannot establish invoiced cost or billed duration');
            }
            $records[] = [
                ...array_intersect_key($record, array_flip(['kind', 'service', 'external_id', 'version', 'from', 'until', 'currency'])),
                'provider' => 'recall', 'account' => $data['account'],
                'payload' => [...$reference['payload'],
                    'scope' => $reference['scope'], 'origin' => $reference['origin'],
                    'reference' => $reference['reference'], 'workspace_id' => $data['workspace_id'], 'region' => $data['region'],
                    ...array_intersect_key($reference, array_flip(['bot_id', 'session_id', 'recording_id'])),
                ],
            ];
        }

        return json_encode(['schema_version' => 1, 'synthetic' => true, 'source' => $data['source'], 'records' => $records], JSON_THROW_ON_ERROR);
    }
}
