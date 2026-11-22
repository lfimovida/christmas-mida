<?php

namespace App\Support;

use App\Http\Controllers\CCDocumentController;
use App\Models\Gender;
use App\Services\CitizenCard\CitizenCardExtractionService;
use App\Services\MockModeService;

/**
 * LF-1556 — o Cartão de Cidadão como primeiro passo de cada pessoa na emissão
 * de propostas (tomador e pessoas seguras nos seguros, titulares no
 * financiamento).
 *
 * O consultor carrega a frente e o verso no topo do formulário da pessoa; o
 * leitor partilhado (CitizenCardReader) lê-os e a página preenche os campos
 * como sugestões marcadas «lido do CC». Os ficheiros ficam em
 * `proposal.cc_first.<passo>` (a mesma pasta temporária da sessão que o passo
 * «Carregar CC» usa) até o formulário da pessoa ser submetido: aí passam a
 * ser o CC dessa pessoa (`cc_documents`), com a impressão digital do
 * LF-100554, e o último passo já os mostra carregados.
 *
 * Nada do que o modelo leu fica na sessão nem no disco: só a resposta ao
 * browser. O que fica é o que o consultor submete no formulário.
 */
final class EmissionCitizenCard
{
    public const REVIEW_MESSAGE = 'Confirme que verificou os dados lidos do Cartão de Cidadão antes de continuar.';

    /** Os passos de pessoa de cada assistente: passo => sector. */
    public const STEPS = [
        'proposal.policyholder' => 1,
        'proposal.first-insured-person' => 1,
        'proposal.second-insured-person' => 1,
        'proposal.third-insured-person' => 1,
        'proposal.fourth-insured-person' => 1,
        'proposal.first-holder' => 2,
        'proposal.second-holder' => 2,
    ];

    /**
     * UMA só lista dos campos que o leitor do assistente lê no seguro
     * (LF-1113 P5): campo do formulário => campo do leitor partilhado. Hoje são
     * 8, como a LF-1556 aprovou, com a declaração do consultor. Cortar para
     * nome + data de nascimento (pergunta P5, em aberto com o André e a
     * Liliana) é editar só esta constante: o que se pede ao modelo e o que o
     * formulário aceita saem daqui.
     */
    public const INSURANCE_FIELDS = [
        'name' => 'name',
        'taxpayer_number' => 'nif',
        'citizen_card' => 'citizen_card',
        'citizen_card_expiration' => 'citizen_card_expiration',
        'birth_date' => 'birth_date',
        'citizenship' => 'nationality',
        'gender' => 'gender',
        'place_of_birth' => 'birth_place',
    ];

    /** No financiamento só nome e data de nascimento (o titular não pede mais). */
    public const FUNDING_FIELDS = ['name', 'birth_date'];

    /** Os campos do formulário que cada assistente pode receber da leitura. */
    private static function formFields(int $sector): array
    {
        return $sector === 1 ? array_keys(self::INSURANCE_FIELDS) : ($sector === 2 ? self::FUNDING_FIELDS : []);
    }

    /** Os campos do leitor partilhado que cada assistente pede ao modelo (nada além do que o formulário usa). */
    public static function readFields(int $sector): array
    {
        return $sector === 1 ? array_values(self::INSURANCE_FIELDS) : ($sector === 2 ? self::FUNDING_FIELDS : []);
    }

    /**
     * Leitura ativa na emissão: as três aprovações da #691 (e o Azure
     * configurado), o interruptor próprio da emissão e fora do modo de treino
     * (um formando não envia CCs a lado nenhum).
     */
    public static function enabled(): bool
    {
        return CitizenCardExtractionService::enabled()
            && filter_var(config('services.citizen_card.emission_enabled', false), FILTER_VALIDATE_BOOLEAN)
            && ! MockModeService::isMockModeEnabled();
    }

    /** O sector (1 seguros, 2 financiamento) da sessão do assistente. */
    public static function sector(?array $proposal): ?int
    {
        $sector = $proposal['steps']['proposal.business-sector']['business_sector'] ?? null;

        return $sector === null ? null : (int) $sector;
    }

    /** O passo pertence ao assistente desta sessão? */
    public static function stepBelongs(string $step, ?array $proposal): bool
    {
        return isset(self::STEPS[$step]) && self::sector($proposal) === self::STEPS[$step];
    }

    /**
     * O que a página da pessoa precisa: se o passo do CC aparece, e os
     * ficheiros já carregados nesse passo (nome e tamanho, nunca o caminho).
     *
     * @return array{enabled: bool, step: string, files: array{front: ?array, back: ?array}, suggested: bool, stored: bool}
     */
    public static function props(string $step, ?array $proposal): array
    {
        $enabled = self::enabled() && self::stepBelongs($step, $proposal);
        $pending = $enabled ? ($proposal['cc_first'][$step] ?? []) : [];

        $lastStep = $enabled ? self::lastStepCard($step, $proposal) : [];
        $files = [];
        foreach (['front', 'back'] as $side) {
            $entry = $pending[$side] ?? null;
            if (! (is_array($entry) && WizardTempUpload::usable($entry, WizardTempUpload::CC_DIRECTORY))) {
                $entry = $lastStep[$side] ?? null;
            }
            $files[$side] = is_array($entry)
                ? ['name' => $entry['original_name'] ?? null, 'size' => $entry['size'] ?? null]
                : null;
        }

        return ['enabled' => $enabled, 'step' => $step, 'files' => $files, 'suggested' => $enabled && ! empty($pending['suggested']), 'stored' => isset($proposal['steps'][$step])];
    }

    /**
     * LF-1934 (3) — o CC desta pessoa carregado no último passo da emissão
     * (cc_documents, «pode carregá-lo no último passo»): voltar ao passo da
     * pessoa dizia «ainda não carregado» com a frente e o verso lá. A ligação
     * ficheiro → passo é a do CCDocumentController::titularStep (os dois
     * assistentes). Só Cartão de Cidadão, com o ficheiro ainda no disco.
     *
     * @return array{front?: array, back?: array}
     */
    private static function lastStepCard(string $step, ?array $proposal): array
    {
        $found = [];
        foreach (WizardTempUpload::usableCcDocuments($proposal['cc_documents'] ?? []) as $entry) {
            $side = $entry['side'] ?? null;
            if (($entry['document_type'] ?? null) !== 'cc' || ! in_array($side, ['front', 'back'], true)
                || ! isset($entry['titular_type'], $entry['titular_index'])) {
                continue;
            }
            if (\App\Http\Controllers\CCDocumentController::titularStep((string) $entry['titular_type'], (int) $entry['titular_index'], $proposal['steps'] ?? []) === $step
                && self::uploadedForThisPerson($entry, $step, $proposal['steps'][$step] ?? null)) {
                $found[$side] = $entry;
            }
        }

        return $found;
    }

    /**
     * LF-1934 (3, a2 t3z LOW-1) — o ficheiro do último passo é desta PESSOA,
     * não só deste lugar: mudar as pessoas antes de submeter não pode pôr no
     * resumo o nome do ficheiro de outra. A mesma prova dos reconciliadores
     * (CCDocumentController): o passo para que foi carregado e a impressão
     * da pessoa (financiamento: os campos do LF-1591, ou a impressão antiga;
     * seguros: insuranceTitularToken). Um ficheiro à espera de confirmação
     * (unconfirmed/held) ainda não conta.
     */
    private static function uploadedForThisPerson(array $entry, string $step, ?array $stepData): bool
    {
        $cc = \App\Http\Controllers\CCDocumentController::class;
        if (! empty($entry['unconfirmed']) || ! empty($entry['held']) || ($entry['titular_step'] ?? null) !== $step || ! is_array($stepData)) {
            return false;
        }
        if (in_array($step, ['proposal.first-holder', 'proposal.second-holder'], true)) {
            if (is_array($entry['titular_holder'] ?? null)) {
                $now = $cc::fundingHolderFields($stepData);
                foreach ($now as $field => $hash) {
                    if (! is_string($entry['titular_holder'][$field] ?? null) || ! hash_equals($hash, $entry['titular_holder'][$field])) {
                        return false;
                    }
                }

                return true;
            }

            return hash_equals((string) ($entry['titular_fingerprint'] ?? ''), $cc::fundingTitularToken($step, $stepData));
        }

        return hash_equals((string) ($entry['titular_fingerprint'] ?? ''), $cc::insuranceTitularToken($step, $stepData));
    }

    /**
     * Os valores lidos, com os nomes e o formato do formulário do assistente:
     * no financiamento só nome e data de nascimento (o titular não pede mais).
     *
     * @param  array<string, string>  $read  campos do CitizenCardReader
     * @return array<string, string|int>
     */
    public static function suggestions(array $read, int $sector): array
    {
        $mapped = [
            'name' => $read['name'] ?? null,
            'taxpayer_number' => $read['nif'] ?? null,
            'citizen_card' => $read['citizen_card'] ?? null,
            'citizen_card_expiration' => $read['citizen_card_expiration'] ?? null,
            'birth_date' => $read['birth_date'] ?? null,
            'citizenship' => ($read['nationality'] ?? null) === 'PRT' ? 'Portuguesa' : null,
            'gender' => isset($read['gender'])
                ? Gender::where('name', $read['gender'] === 'M' ? 'Masculino' : 'Feminino')->value('id')
                : null,
            'place_of_birth' => $read['birth_place'] ?? null,
        ];

        return array_filter(
            array_intersect_key($mapped, array_flip(self::formFields($sector))),
            fn ($value) => $value !== null && $value !== '',
        );
    }

    /**
     * O formulário desta pessoa recebeu sugestões do CC nesta sessão: o
     * submit tem de trazer a confirmação do consultor (cc_read_reviewed).
     */
    public static function needsReview(?string $step): bool
    {
        if ($step === null || ! self::enabled()) {
            return false;
        }

        return ! empty(session()->get('proposal')['cc_first'][$step]['suggested'] ?? false);
    }

    /**
     * Depois de o formulário da pessoa ser guardado em `steps[$step]`: os
     * ficheiros carregados no passo do CC passam a ser o CC dessa pessoa.
     * Se a pessoa afinal entregou outro documento (passaporte, …) ou é uma
     * empresa, os ficheiros saem (e o temporário é apagado).
     */
    public static function bindToStep(array $proposal, string $step): array
    {
        if ((self::STEPS[$step] ?? null) === 1) {
            $proposal = self::bindRead($proposal, $step);
        }
        $pending = $proposal['cc_first'][$step] ?? null;
        unset($proposal['cc_first'][$step]);
        if (! is_array($pending)) {
            return $proposal;
        }

        $files = [];
        foreach (['front', 'back'] as $side) {
            $entry = $pending[$side] ?? null;
            if (is_array($entry) && CCDocumentController::ownedTempPath($entry['temp_path'] ?? null, CCDocumentController::CC_TEMP_DIR, 'cc-first-bind') !== null) {
                $files[$side] = $entry;
            }
        }

        $steps = $proposal['steps'] ?? [];
        $data = $steps[$step] ?? [];
        $sector = self::STEPS[$step] ?? null;

        $slot = null;
        if ($sector === 1 && ($data['identity_document_type'] ?? 'cc') === 'cc') {
            $slot = CCDocumentController::insuranceSlotByStep($steps)[$step] ?? null;
        } elseif ($sector === 2) {
            $slot = ['account_holder', $step === 'proposal.first-holder' ? 0 : 1];
        }

        if ($slot === null) {
            foreach ($files as $entry) {
                CCDocumentController::deleteOwnedTemp($entry['temp_path'], 'cc-first-unbound');
            }

            return $proposal;
        }

        [$titularType, $titularIndex] = $slot;
        foreach ($files as $side => $entry) {
            $key = "{$titularType}_{$titularIndex}_cc_{$side}";
            $previous = $proposal['cc_documents'][$key]['temp_path'] ?? null;
            if ($previous && $previous !== $entry['temp_path']) {
                CCDocumentController::deleteOwnedTemp($previous, 'cc-first-replace');
            }
            $document = [
                'temp_path' => $entry['temp_path'],
                'original_name' => $entry['original_name'] ?? null,
                'size' => $entry['size'] ?? null,
                'mime_type' => $entry['mime_type'] ?? null,
                'titular_type' => $titularType,
                'titular_index' => $titularIndex,
                'document_type' => 'cc',
                'side' => $side,
                'is_mock' => false,
            ];
            if ($sector === 1) {
                // LF-100554 — o ficheiro segue esta pessoa (ver reconcileInsuranceSessionDocuments).
                $document += [
                    'titular_step' => $step,
                    'titular_fingerprint' => CCDocumentController::insuranceTitularToken($step, $data),
                    'titular_name' => $data['name'] ?? null,
                ];
            } else {
                // LF-1591 — o titular a quem o ficheiro pertence (ver
                // reconcileFundingSessionDocuments); sem isto a página dos
                // documentos descartava-o como de ninguém.
                $document += [
                    'titular_step' => $step,
                    'titular_fingerprint' => CCDocumentController::fundingTitularToken($step, $data),
                    'titular_name' => $data['name'] ?? null,
                    'titular_holder' => CCDocumentController::fundingHolderFields($data),
                ];
            }
            $proposal['cc_documents'][$key] = $document;
        }

        return $proposal;
    }

    /**
     * LF-1773 (addendum 19/11) — a reading of this insurance person's CC is
     * about to go to the model, on the consultant's declaration and before
     * any RGPD consent exists. Kept in the session: WHEN and WHO, never what
     * was read. The earliest pending read of the step stays. Insurance only
     * and only with INSURANCE_RGPD_CONSENT_ENABLED (it ends on the person's
     * consent row).
     */
    public static function noteRead(array $proposal, string $step, ?int $userId): array
    {
        if ((self::STEPS[$step] ?? null) !== 1 || ! \App\Models\InsuranceRgpdConsent::enabled()) {
            return $proposal;
        }
        $proposal['cc_reads_pending'][$step] ??= ['at' => now()->toIso8601String(), 'by' => $userId];

        return $proposal;
    }

    /**
     * LF-1773 — the person's form was submitted: the pending read now belongs
     * to that person, by the LF-100554 fingerprint (document + NIF). A later
     * change of person in the same step no longer matches it. Same person
     * read again: the earliest read stays.
     */
    private static function bindRead(array $proposal, string $step): array
    {
        $pending = $proposal['cc_reads_pending'][$step] ?? null;
        unset($proposal['cc_reads_pending'][$step]);
        if (! is_array($pending)) {
            return $proposal;
        }
        $fingerprint = CCDocumentController::insuranceTitularToken($step, $proposal['steps'][$step] ?? []);
        $existing = $proposal['cc_reads'][$step] ?? null;
        if (is_array($existing) && ($existing['fingerprint'] ?? null) === $fingerprint && ($existing['at'] ?? '') <= $pending['at']) {
            return $proposal;
        }
        $proposal['cc_reads'][$step] = $pending + ['fingerprint' => $fingerprint];

        return $proposal;
    }

    /**
     * LF-1773 — the reads that still belong to the person now in each step
     * (fingerprint unchanged), for the submit.
     *
     * @return array<string, array{at: string, by: ?int}>
     */
    public static function boundReads(array $proposal): array
    {
        $reads = [];
        foreach ((array) ($proposal['cc_reads'] ?? []) as $step => $read) {
            $data = $proposal['steps'][$step] ?? null;
            if (is_array($read) && is_array($data)
                && ($read['fingerprint'] ?? null) === CCDocumentController::insuranceTitularToken($step, $data)) {
                $reads[$step] = ['at' => $read['at'], 'by' => $read['by'] ?? null];
            }
        }

        return $reads;
    }

    /** Apaga os ficheiros do passo do CC de uma pessoa (o consultor recomeçou ou removeu). */
    public static function discard(array $proposal, string $step): array
    {
        foreach (['front', 'back'] as $side) {
            $path = $proposal['cc_first'][$step][$side]['temp_path'] ?? null;
            if ($path) {
                CCDocumentController::deleteOwnedTemp($path, 'cc-first-discard');
            }
        }
        unset($proposal['cc_first'][$step]);

        return $proposal;
    }
}
