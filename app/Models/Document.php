<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Document extends Model
{
    use HasFactory;
    protected $guarded = [];

    /** The verdict shown by the credit checklist (staff uploads are outside its cycle). */
    public static function checklistFileStatus(array $file): string
    {
        return !empty($file['outside_cycle']) ? 'approved' : ($file['review_status'] ?: 'pending');
    }

    /** Shared by the process panel and MIDA; presence alone is not approval. */
    public static function checklistCategoryStatus(array $files): string
    {
        $active = array_filter($files, fn ($file) => empty($file['purged']) && empty($file['identity_only']));
        if (empty($active)) {
            return 'nao_submetido';
        }
        $statuses = array_map([self::class, 'checklistFileStatus'], $active);

        return in_array('rejected', $statuses, true) ? 'rejected'
            : (in_array('pending', $statuses, true) ? 'pending' : 'approved');
    }

    /**
     * Get the user who created this document
     */
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Get the users assigned to this document
     */
    public function assignedUsers()
    {
        return $this->belongsToMany(User::class, 'document_user')
            ->withTimestamps();
    }

    /**
     * Get the proposal this document belongs to
     */
    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }

    /**
     * Get the account holder this document belongs to (for funding proposals)
     */
    public function accountHolder()
    {
        return $this->belongsTo(AccountHolder::class);
    }

    /**
     * LF-100657 (auditoria #66) — todos os documentos de um processo, para o
     * apagar ou expurgar: os do proposal_id e os ligados SÓ a um titular dele
     * (proposal_id nulo, account_holder_id de um titular deste processo —
     * linhas de código antigo; a leitura em Proposal já as trata como do
     * titular). Selecionar só pelo proposal_id deixava esses ficheiros no
     * disco depois de uma retirada do RGPD ou de «Eliminar Processo».
     *
     * Um documento com o proposal_id de OUTRO processo nunca entra, mesmo que
     * aponte para um titular deste.
     */
    public function scopeOfProcess($query, Proposal $proposal)
    {
        $proposalId = (int) $proposal->id;
        $holderIds = (int) $proposal->business_sector_id === 2
            ? AccountHolder::whereIn(
                'funding_proposal_id',
                FundingProposal::where('proposal_id', $proposalId)->select('id')
            )->pluck('id')->all()
            : [];

        return $query->where(function ($q) use ($proposalId, $holderIds) {
            $q->where('proposal_id', $proposalId);
            if ($holderIds !== []) {
                $q->orWhere(fn ($h) => $h->whereNull('proposal_id')->whereIn('account_holder_id', $holderIds));
            }
        });
    }

    /**
     * The funding required-document slot this file fills (for client uploads).
     */
    /**
     * LF-1460 — tira os ficheiros do pedido de documentos do imóvel de uma
     * leitura do ciclo da análise (submeter, por submeter, por validar, mudança
     * de tipo). Estes ficheiros têm `funding_required_document_id`, por isso
     * qualquer `whereNotNull('funding_required_document_id')` que conte
     * ficheiros os apanhava — e um ficheiro do imóvel não é um documento da
     * análise: não se submete, não se valida e não se apaga numa mudança de tipo.
     */
    public function scopeOutsidePropertySlots($query)
    {
        return $query->where(fn ($q) => $q->whereNull('funding_required_document_id')
            ->orWhereNotIn('funding_required_document_id', FundingRequiredDocument::query()
                ->where('kind', FundingRequiredDocument::KIND_PROPERTY)
                ->select('id')));
    }

    /**
     * LF-1101 — tira os ficheiros dos pedidos «Outros documentos» de uma
     * leitura que compara os slots com a lista do TIPO do processo (o aviso de
     * reparação, a re-ligação de uma mudança de tipo). Esses pedidos são do
     * processo, não do tipo: um tipo novo não os torna «de outra lista», e
     * uma mudança de tipo não os desliga nem os apaga. Continuam no ciclo da
     * análise (submeter, validar), por isso só estas leituras os excluem.
     */
    public function scopeOutsideExtraSlots($query)
    {
        return $query->where(fn ($q) => $q->whereNull('funding_required_document_id')
            ->orWhereNotIn('funding_required_document_id', FundingRequiredDocument::query()
                ->where('kind', FundingRequiredDocument::KIND_EXTRA)
                ->select('id')));
    }

    public function fundingRequiredDocument()
    {
        return $this->belongsTo(FundingRequiredDocument::class);
    }

    /**
     * The system field/slot name this document fills (e.g. "Comprovativo de
     * Morada") when it was submitted into a funding required-document slot.
     * Null for ad-hoc documents that aren't tied to a slot.
     *
     * A two-sided document carries the side (LF-100077). Without it a rejected
     * Cartão de Cidadão reached the client as "Cartão de Cidadão: está
     * ilegível" with two files in the slot and no way to tell which of them to
     * replace — the panel numbered them "(1)"/"(2)", which means nothing to
     * whoever is reading the email. Single-sided documents are unaffected:
     * document_side is null and the label is the plain title.
     */
    public function fieldLabel(): ?string
    {
        if (!$this->funding_required_document_id) {
            return null;
        }
        // LF-1104: a passport / título de residência uploaded into the identity
        // slot is named after its own type, not after the slot («Cartão de
        // Cidadão»). Only that slot stores a type on an upload.
        if ($this->identity_document_type && !\App\Support\HolderIdentity::isCc($this->identity_document_type)) {
            return \App\Support\HolderIdentity::label($this->identity_document_type);
        }
        // Lazy loading is disabled app-wide (strict mode), so only touch the
        // relation when it was eager-loaded; otherwise read the title with an
        // explicit query. Keeps this safe regardless of how the doc was fetched.
        $title = $this->relationLoaded('fundingRequiredDocument')
            ? optional($this->fundingRequiredDocument)->title
            : FundingRequiredDocument::whereKey($this->funding_required_document_id)->value('title');

        return $title === null ? null : $title . self::sideSuffix($this->document_side ?: $this->cc_side);
    }

    /** " (frente)" / " (verso)" / "" — how a side is named to the client. */
    public static function sideSuffix(?string $side): string
    {
        return match ($side) {
            'front' => ' (frente)',
            'back'  => ' (verso)',
            default => '',
        };
    }

    /**
     * Human label for an identity document (Cartão de Cidadão / Passaporte /
     * etc., with the side when applicable), or null if this isn't an identity
     * document. Mirrors the labels used in the process-detail identity section.
     */
    public function identityLabel(): ?string
    {
        $isIdentity = $this->document_type === 'cc'
            || in_array($this->identity_document_type, ['cc', 'passport', 'titulo_residencia', 'other'], true);
        if (!$isIdentity) {
            return null;
        }

        $labels = [
            'cc' => 'Cartão de Cidadão',
            'passport' => 'Passaporte',
            'titulo_residencia' => 'Título de Residência',
            'other' => 'Outro Documento',
        ];
        $base = $labels[$this->identity_document_type ?? 'cc'] ?? 'Documento de Identificação';

        return $base . self::sideSuffix($this->document_side ?: $this->cc_side);
    }

    /**
     * The URL a payload should hand the frontend for this document.
     *
     * Since LF-100089 no file-backed document has a web-served URL: the bytes
     * live on the private disk and only the authenticated, authorization-checked
     * `documents.view` route serves them. The stored `url` column survives only
     * for the academy's external links (a row with no file, just an href) — and
     * for legacy rows still holding an absolute /storage URL, which we ignore
     * because that URL stops resolving once the file has been moved.
     */
    public function viewUrl(): ?string
    {
        return $this->path ? route('documents.view', $this->id) : $this->url;
    }

    /**
     * The name to present/serve for this document: the system field name when
     * the file fills a slot, the identity-document label for sensitive identity
     * docs, otherwise the original filename (so the client's own filename is
     * never shown in the credit process). Always carries the on-disk extension.
     */
    public function presentationFilename(): string
    {
        $extension = pathinfo($this->path, PATHINFO_EXTENSION);
        $base = $this->fieldLabel()
            ?: $this->identityLabel()
            ?: ($this->name ?: pathinfo($this->path, PATHINFO_FILENAME));
        if ($extension && !str_ends_with(strtolower($base), '.' . strtolower($extension))) {
            $base .= '.' . $extension;
        }
        return $base;
    }

    /**
     * Get the policyholder this document belongs to (for insurance proposals)
     */
    public function policyholder()
    {
        return $this->belongsTo(Policyholder::class);
    }

    /**
     * Get the insured person this document belongs to (for insurance proposals)
     */
    public function insuredPerson()
    {
        return $this->belongsTo(InsuredPerson::class);
    }

    /**
     * Get the commission this document belongs to (for commission receipts)
     */
    public function commission()
    {
        return $this->belongsTo(Commission::class);
    }

    /**
     * Get the salary payment this document belongs to (for salary receipts)
     */
    public function salaryPayment()
    {
        return $this->belongsTo(SalaryPayment::class);
    }

    /**
     * Get the academy candidate this document belongs to
     */
    public function academyCandidate()
    {
        return $this->belongsTo(AcademyCandidate::class, 'candidate_id');
    }

    /**
     * Get the academy trainee this document belongs to
     */
    public function academyTrainee()
    {
        return $this->belongsTo(AcademyTrainee::class, 'trainee_id');
    }

    /**
     * Get the house this document belongs to
     */
    /**
     * O processo de imobiliário a que este documento pertence (contrato de
     * angariação assinado; mais tarde, os documentos do imóvel do processo).
     */
    public function realEstateProcess()
    {
        return $this->belongsTo(RealEstateProcess::class, 'real_estate_process_id');
    }

    /**
     * A linha da checklist de documentos do imóvel que este ficheiro preenche
     * (LF-100242). Null para tudo o resto — o contrato de angariação incluído.
     */
    public function propertyRequiredDocument()
    {
        return $this->belongsTo(PropertyRequiredDocument::class, 'property_required_document_id');
    }

    public function house()
    {
        return $this->belongsTo(House::class);
    }

    /**
     * Scope a query to only include public documents
     */
    public function scopePublic($query)
    {
        return $query->where('is_public', true);
    }

    /**
     * Scope a query to only include academy-specific documents
     */
    public function scopeAcademy($query)
    {
        return $query->where('academy_specific', true);
    }

    /**
     * Scope a query to filter by category
     */
    public function scopeCategory($query, $category)
    {
        return $query->where('category', $category);
    }

    /**
     * Scope a query to filter by assigned role
     */
    public function scopeAssignedRole($query, $role)
    {
        return $query->where('assigned_role', $role);
    }

    /**
     * Scope a query to only include private documents
     */
    public function scopePrivate($query)
    {
        return $query->where('is_public', false);
    }

    /**
     * Scope a query to only include documents assigned to a specific user
     */
    public function scopeAssignedTo($query, $userId)
    {
        return $query->whereHas('assignedUsers', function ($q) use ($userId) {
            $q->where('users.id', $userId);
        });
    }

    /**
     * Scope a query to include documents accessible by a user
     * (public documents OR documents assigned to the user)
     */
    public function scopeAccessibleBy($query, $userId)
    {
        return $query->where(function ($q) use ($userId) {
            $q->where('is_public', true)
              ->orWhereHas('assignedUsers', function ($subQ) use ($userId) {
                  $subQ->where('users.id', $userId);
              });
        });
    }

    /**
     * Scope a query to only include sensitive documents
     */
    public function scopeSensitive($query)
    {
        return $query->where('is_sensitive', true);
    }

    /**
     * Get the titular (holder) associated with this document
     * Returns the appropriate model based on which titular field is set
     */
    public function getTitular()
    {
        if ($this->account_holder_id) {
            return $this->accountHolder;
        }
        if ($this->policyholder_id) {
            return $this->policyholder;
        }
        if ($this->insured_person_id) {
            return $this->insuredPerson;
        }
        return null;
    }

    /**
     * Get the titular type (account_holder, policyholder, or insured_person)
     */
    public function getTitularType()
    {
        if ($this->account_holder_id) {
            return 'account_holder';
        }
        if ($this->policyholder_id) {
            return 'policyholder';
        }
        if ($this->insured_person_id) {
            return 'insured_person';
        }
        return null;
    }

    /**
     * Boot the model and add validation
     */
    protected static function boot()
    {
        parent::boot();

        static::saving(function ($document) {
            // Ensure only one titular type is set
            $titularCount = 0;
            if ($document->account_holder_id) $titularCount++;
            if ($document->policyholder_id) $titularCount++;
            if ($document->insured_person_id) $titularCount++;

            if ($titularCount > 1) {
                throw new \InvalidArgumentException('A document can only be associated with one titular type.');
            }
        });
    }
}
