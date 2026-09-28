<?php

namespace Database\Seeders;

use App\Models\PropertyRequiredDocument;
use Illuminate\Database\Seeder;

/**
 * Lista inicial da checklist de documentos do imóvel — LF-100242.
 *
 * **LISTA INICIAL, A CONFIRMAR PELO FRANCISCO (Q3 do épico LF-1148).** Não é
 * uma decisão da L&F: é a sugestão que o próprio cartão escreveu para arrancar
 * a conversa. Quando a resposta chegar, edita-se no backoffice
 * (Admin → Documentos Exigidos) — este seeder não volta a ser preciso.
 *
 * Idempotente e não destrutivo: `updateOrCreate` por (tipo, título) e NUNCA
 * apaga o que não reconhece. É a diferença deliberada face ao
 * FundingRequiredDocumentsSeeder, que limpa títulos fora da lista — aqui a
 * lista de referência é a da L&F, no ecrã, e não a que está neste ficheiro.
 */
class PropertyRequiredDocumentsSeeder extends Seeder
{
    public function run(): void
    {
        foreach (PropertyRequiredDocument::INITIAL_LIST as $index => $doc) {
            PropertyRequiredDocument::updateOrCreate(
                [
                    'property_type' => PropertyRequiredDocument::GENERIC_TYPE,
                    'title' => $doc['title'],
                ],
                [
                    'order' => $index + 1,
                    'subtitle' => $doc['subtitle'],
                    'is_required' => true,
                ]
            );
        }
    }
}
