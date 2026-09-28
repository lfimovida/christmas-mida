<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Checklist de documentos do imóvel (LF-100242, etapa «Requisição de
 * Documentos do Imóvel»).
 *
 * É o gémeo imobiliário do FundingRequiredDocument do crédito, de propósito: lá
 * a checklist é DADOS (tabela `funding_required_documents`, lida por
 * `forType()` com recurso quando o tipo não tem lista), não código. Aqui é
 * igual — a lista vive na base, edita-se no ecrã de backoffice
 * (Admin\RequiredDocumentsController) e responder à Q3 do épico LF-1148
 * («que documentos compõem a checklist?») é uma alteração de dados, não um
 * deploy.
 *
 * `property_type` existe pela mesma razão que `financing_type` existe no
 * crédito: se a L&F responder que a lista muda conforme o tipo de imóvel
 * (apartamento, moradia, terreno…), basta semear linhas com esse tipo. Enquanto
 * a resposta não chegar, tudo vive sob o tipo genérico e `forProperty()` cai
 * lá — nenhum processo fica sem checklist.
 */
class PropertyRequiredDocument extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'order' => 'integer',
        'is_required' => 'boolean',
    ];

    /**
     * O tipo «serve qualquer imóvel». Guardado como valor literal e não como
     * null para o índice (property_type, order) continuar a servir de chave e
     * para o ecrã de backoffice poder mostrar o grupo com um nome.
     */
    public const GENERIC_TYPE = '*';

    public const GENERIC_TYPE_LABEL = 'Todos os tipos de imóvel';

    /**
     * LISTA INICIAL, A CONFIRMAR PELO FRANCISCO (Q3 do épico LF-1148).
     *
     * A Margarida remeteu a pergunta para o Francisco a 09/09 e a resposta
     * ainda não chegou. Estes seis são a sugestão que o próprio cartão usa para
     * arrancar a conversa — não são uma decisão da L&F. Estão aqui para o
     * produto existir enquanto se espera; quando a resposta vier, acrescentar,
     * tirar ou reordenar faz-se no ecrã de backoffice, sem tocar em código.
     *
     * `is_required` = true em todos por decisão nossa e também por confirmar:
     * é o que dá sentido ao avanço automático da etapa (a checklist completa é
     * o acontecimento que leva o processo ao Marketing). Tornar um deles
     * opcional é um clique no mesmo ecrã.
     */
    public const INITIAL_LIST = [
        ['title' => 'Caderneta Predial',            'subtitle' => 'Emitida pelo Portal das Finanças, atualizada.'],
        ['title' => 'Certidão Permanente',          'subtitle' => 'Certidão do registo predial (predialonline.pt).'],
        ['title' => 'Licença de Utilização',        'subtitle' => 'Emitida pela Câmara Municipal.'],
        ['title' => 'Certificado Energético',       'subtitle' => 'Obrigatório para anunciar o imóvel.'],
        ['title' => 'Ficha Técnica de Habitação',   'subtitle' => 'Para imóveis construídos depois de 2004.'],
        ['title' => 'Planta do Imóvel',             'subtitle' => 'Planta de arquitetura ou planta cadastral.'],
    ];

    /**
     * A chave que decide se dois títulos são «o mesmo documento».
     *
     * **Uma definição só, usada por quem pergunta** — e pergunta-se em dois
     * sítios que têm de concordar: o guarda de títulos repetidos no ecrã de
     * backoffice, e o cruzamento por título que impede que uma mudança de lista
     * faça desaparecer o que o proprietário já entregou
     * (RealEstateProcess::propertyDocumentChecklist).
     *
     * Terem sido duas normalizações diferentes abriu um buraco sério (H2): o
     * guarda só fazia `mb_strtolower(trim())`, o cruzamento também colapsava
     * espaços, e por isso «Caderneta Predial» e «Caderneta  Predial» passavam o
     * guarda como títulos distintos e colidiam no cruzamento — **um ficheiro
     * satisfazia duas linhas obrigatórias** e o processo avançava sozinho para
     * o marketing com documentos por entregar.
     *
     * NÃO dobra acentos, de propósito: «Certidão» e «Certidao» ficam títulos
     * diferentes. Dobrá-los arriscava juntar dois documentos genuinamente
     * distintos, e o erro neste sentido é o seguro — o documento aparece como
     * entregue fora da checklist e a linha fica por preencher, em vez de dar
     * uma checklist por completa que não está. O ecrã assinala a parecença para
     * que ninguém tenha de adivinhar.
     */
    public static function titleKey(?string $title): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $title)));
    }

    /**
     * A mesma chave, mas com os acentos dobrados — **só para assinalar
     * parecenças no ecrã**, nunca para decidir que dois documentos são o mesmo.
     */
    public static function looseTitleKey(?string $title): string
    {
        $key = self::titleKey($title);

        $folded = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $key);

        return $folded === false ? $key : mb_strtolower(preg_replace('/[^a-z0-9 ]/i', '', $folded));
    }

    public function uploadedDocuments()
    {
        return $this->hasMany(Document::class, 'property_required_document_id');
    }

    /** A lista de um tipo de imóvel, pela ordem definida no backoffice. */
    public function scopeForType($query, string $propertyType)
    {
        return $query->where('property_type', $propertyType)->orderBy('order');
    }

    /**
     * A checklist que se aplica a este imóvel: a do seu tipo, se existir, senão
     * a genérica. O mesmo recurso de segurança que o crédito tem em
     * DocumentUploadController / FundingDocumentRequestService — um tipo sem
     * lista nunca deixa o processo sem checklist.
     */
    public static function forProperty(?House $house)
    {
        $type = trim((string) ($house?->property_type ?? ''));

        if ($type !== '' && $type !== self::GENERIC_TYPE) {
            $specific = self::forType($type)->get();
            if ($specific->isNotEmpty()) {
                return $specific;
            }
        }

        return self::forType(self::GENERIC_TYPE)->get();
    }

    /**
     * A checklist ainda é exactamente a que semeámos?
     *
     * Serve o aviso «lista inicial, a confirmar pelo Francisco»: enquanto for
     * verdade mostra-se, e assim que a L&F lhe mexer cala-se — repetir que a
     * lista é sugestão nossa depois de ela a ter editado seria falso (M2).
     *
     * Só a genérica conta, e basta existir uma lista de tipo para a resposta
     * ser não: nessa altura a L&F já decidiu alguma coisa.
     */
    public static function listIsUntouched(): bool
    {
        if (self::where('property_type', '!=', self::GENERIC_TYPE)->exists()) {
            return false;
        }

        $current = self::forType(self::GENERIC_TYPE)->get()
            ->map(fn (self $row) => [
                'title' => $row->title,
                'subtitle' => $row->subtitle,
                'is_required' => (bool) $row->is_required,
            ])->all();

        $seeded = array_map(fn (array $doc) => [
            'title' => $doc['title'],
            'subtitle' => $doc['subtitle'],
            'is_required' => true,
        ], self::INITIAL_LIST);

        return $current === $seeded;
    }

    /** Os tipos que têm lista própria, para o ecrã de backoffice. */
    public static function knownTypes(): array
    {
        return self::query()
            ->select('property_type')
            ->distinct()
            ->orderByRaw("property_type = ? DESC", [self::GENERIC_TYPE])
            ->orderBy('property_type')
            ->pluck('property_type')
            ->all();
    }
}
