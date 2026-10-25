<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * LF-100376 — os ficheiros que os assistentes de criação guardam em temp/ (CC
 * dos titulares, «Documento Importante») só existem enquanto o
 * proposals:purge-abandoned-uploads não os apaga, mas o caminho sobrevive no
 * rascunho do browser (draftStorage.js) e volta à sessão no restoreDraft.
 *
 * Uma entrada só conta como carregada se o ficheiro ainda estiver no disco
 * `local`, dentro da pasta onde o CCDocumentController o gravou — o rascunho
 * vem do cliente, e um caminho para outro sítio não é um upload deste
 * assistente. As entradas de simulação (Trainee em modo mock) não têm ficheiro
 * e contam enquanto o modo mock estiver ligado.
 */
final class WizardTempUpload
{
    public const CC_DIRECTORY = 'temp/identity-documents/';
    public const IMPORTANT_DIRECTORY = 'temp/important-documents/';

    public static function usable(mixed $entry, string $directory): bool
    {
        if (! is_array($entry)) {
            return false;
        }
        // Só em modo mock: fora dele, um «is_mock» vindo do rascunho não pode
        // fazer passar um CC obrigatório que nunca foi carregado.
        if (! empty($entry['is_mock']) && empty($entry['temp_path'])) {
            return \App\Services\MockModeService::isMockModeEnabled();
        }

        $path = $entry['temp_path'] ?? null;
        if (! is_string($path) || ! str_starts_with($path, $directory) || str_contains($path, '..')) {
            return false;
        }

        try {
            return Storage::disk('local')->exists($path);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * As entradas de cc_documents cujo ficheiro ainda existe.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function usableCcDocuments(mixed $ccDocuments): array
    {
        if (! is_array($ccDocuments)) {
            return [];
        }

        return array_filter($ccDocuments, fn ($entry) => self::usable($entry, self::CC_DIRECTORY));
    }

    /**
     * A sessão do assistente sem as entradas cujo ficheiro já não existe: o
     * passo de upload volta a pedi-las em vez de a emissão seguir sem elas.
     */
    public static function withoutMissingFiles(array $proposal): array
    {
        if (array_key_exists('cc_documents', $proposal)) {
            $proposal['cc_documents'] = self::usableCcDocuments($proposal['cc_documents']);
        }
        if (array_key_exists('important_document', $proposal)
            && ! self::usable($proposal['important_document'], self::IMPORTANT_DIRECTORY)) {
            unset($proposal['important_document']);
        }

        return $proposal;
    }
}
