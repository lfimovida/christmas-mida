<?php

namespace App\Support;

use App\Enums\IdentityDocumentTypeEnum;
use App\Models\Document;
use Illuminate\Support\Collection;

/**
 * LF-1104 — o documento de identificação de cada titular, no pedido «Cartão
 * de Cidadão» da página de documentos do cliente.
 *
 * O wizard pergunta, por titular, com que documento ele se identifica (Cartão
 * de Cidadão, passaporte, título de residência, outro) e guarda-o em
 * account_holders.identity_document_type. Até aqui a página do cliente pedia
 * SEMPRE o Cartão de Cidadão (frente e verso) e recusava a submissão a quem
 * tinha passaporte. Agora o pedido «Cartão de Cidadão» (kind = 'cc') é o pedido
 * do documento de identificação, e o que ele pede vem do titular:
 *
 *  - Cartão de Cidadão (ou nada registado: os titulares antigos eram todos CC)
 *    → frente e verso, como sempre;
 *  - passaporte / título de residência / outro → um documento único, com o
 *    rótulo do tipo.
 *
 * Um documento de outro tipo do que o do titular (p. ex. um passaporte de
 * quem está registado com CC) continua a não cumprir o pedido: é mostrado,
 * mas não conta. Mudar o tipo é na ficha do titular.
 */
final class HolderIdentity
{
    /** O tipo do titular; vazio ou desconhecido = Cartão de Cidadão. */
    public static function type(?string $type): string
    {
        return in_array($type, IdentityDocumentTypeEnum::values(), true) ? $type : IdentityDocumentTypeEnum::CC->value;
    }

    public static function isCc(?string $type): bool
    {
        return self::type($type) === IdentityDocumentTypeEnum::CC->value;
    }

    /** Como o documento se chama na página do cliente e nos emails. */
    public static function label(?string $type): string
    {
        return match (self::type($type)) {
            'passport' => 'Passaporte',
            'titulo_residencia' => 'Título de Residência',
            'other' => 'Documento de identificação',
            default => 'Cartão de Cidadão',
        };
    }

    /** O tipo de um documento de identificação (os antigos não o tinham: CC). */
    public static function documentType(Document $document): string
    {
        return self::type($document->identity_document_type);
    }

    /**
     * Os documentos de identificação dados na criação (document_type 'cc',
     * sensíveis) que são do tipo do respetivo titular. É isto que cumpre o
     * pedido sem um upload novo.
     *
     * @param  Collection  $holders  titulares com id e identity_document_type
     */
    public static function onFileQuery(Collection $holders)
    {
        return Document::where('document_type', 'cc')
            ->where('is_sensitive', true)
            ->where(function ($q) use ($holders) {
                if ($holders->isEmpty()) {
                    $q->whereRaw('1 = 0');

                    return;
                }
                foreach ($holders->groupBy(fn ($h) => self::type($h->identity_document_type)) as $type => $group) {
                    $q->orWhere(function ($w) use ($type, $group) {
                        $w->whereIn('account_holder_id', $group->pluck('id')->all());
                        if ($type === IdentityDocumentTypeEnum::CC->value) {
                            $w->where(fn ($t) => $t->where('identity_document_type', 'cc')->orWhereNull('identity_document_type'));
                        } else {
                            $w->where('identity_document_type', $type);
                        }
                    });
                }
            });
    }
}
