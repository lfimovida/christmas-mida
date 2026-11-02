<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * LF-324 — rascunho da emissão de propostas, guardado na conta de quem o
 * gravou (antes vivia no localStorage do browser e não passava para outro
 * dispositivo).
 *
 * Decisão do André (26/10/2026):
 *  - só o dono o vê, lista, retoma ou apaga (mesmo quando a proposta é emitida
 *    em nome de outra pessoa; a autoria volta a ser validada ao retomar);
 *  - expira 30 dias depois da última gravação e o `proposals:purge-expired-drafts`
 *    apaga-o;
 *  - nunca leva ficheiros nem caminhos de ficheiros: o CC e o documento
 *    importante voltam a ser carregados no outro dispositivo.
 *
 * `payload` é a sessão do assistente (passos, autor), com dados de clientes
 * (NIF, CC, respostas de saúde): fica cifrado com a APP_KEY.
 */
class ProposalDraft extends Model
{
    public const RETENTION_DAYS = 30;

    /** Como no localStorage: um utilizador não acumula rascunhos sem fim. */
    public const MAX_PER_USER = 50;

    /** Um passo do assistente tem uns poucos KB; isto é só um travão. */
    public const MAX_PAYLOAD_BYTES = 256 * 1024;

    /**
     * Chave, dentro de session('proposal'), do rascunho que esta sessão está a
     * continuar: gravar outra vez atualiza esse rascunho em vez de criar outro,
     * e emitir a proposta apaga-o. É o servidor que a escreve (restoreDraft);
     * o sanitize tira-a de tudo o que se grava.
     */
    public const SESSION_KEY = 'saved_draft_id';

    /** O que nunca entra num rascunho: ficheiros e o que aponta para eles. */
    private const FILE_KEYS = ['cc_documents', 'important_document', 'uploadedFiles', 'uploaded_files'];

    protected $fillable = [
        'user_id',
        'business_sector_id',
        'name',
        'payload',
        'expires_at',
    ];

    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'expires_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function scopeOwnedBy(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->where('expires_at', '>', now());
    }

    public function scopeExpired(Builder $query): Builder
    {
        return $query->where('expires_at', '<=', now());
    }

    /**
     * A sessão do assistente sem ficheiros: sem `cc_documents`, sem
     * `important_document`, sem nenhum `temp_path` a qualquer profundidade
     * (o mesmo filtro do LF-100554 no restoreDraft, agora também ao gravar),
     * e sem a chave de controlo SESSION_KEY.
     */
    public static function sanitize(array $data): array
    {
        unset($data[self::SESSION_KEY]);

        return self::withoutFiles($data);
    }

    /** A qualquer profundidade: um passo também pode trazer a lista de uploads. */
    private static function withoutFiles(array $data): array
    {
        unset($data['temp_path']);
        foreach (self::FILE_KEYS as $key) {
            unset($data[$key]);
        }
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::withoutFiles($value);
            }
        }

        return $data;
    }

    public static function businessSectorOf(array $payload): ?int
    {
        $sector = $payload['steps']['proposal.business-sector']['business_sector'] ?? null;

        return filter_var($sector, FILTER_VALIDATE_INT) ?: null;
    }

    /** O tipo de proposta, para a lista. Nunca o nome do cliente. */
    public static function labelFor(array $payload): string
    {
        $sector = self::businessSectorOf($payload);
        if ($sector === 1) {
            $typeId = filter_var($payload['steps']['proposal.insurance-type']['insurance'] ?? null, FILTER_VALIDATE_INT);
            $type = $typeId ? InsuranceType::query()->whereKey($typeId)->value('name') : null;

            return mb_substr($type ? "Seguros - {$type}" : 'Seguros', 0, 120);
        }

        return $sector === 2 ? 'Financiamentos' : 'Desconhecido';
    }

    /**
     * Quem é o cliente, para o dono distinguir os rascunhos na lista. Lido do
     * payload cifrado no momento de listar; nunca gravado em claro.
     */
    public function clientLabel(): ?string
    {
        try {
            $steps = $this->payload['steps'] ?? [];
        } catch (DecryptException) {
            // APP_KEY rodada sem APP_PREVIOUS_KEYS: o rascunho já não se lê.
            return null;
        }

        $name = $steps['proposal.first-holder']['name'] ?? $steps['proposal.policyholder']['name'] ?? null;

        return is_string($name) && trim($name) !== '' ? mb_substr(trim($name), 0, 80) : null;
    }

    /**
     * Grava a sessão do assistente como rascunho de $userId. Atualiza o
     * rascunho $draftId quando é dele e ainda não expirou; caso contrário
     * cria outro. Cada gravação dá mais 30 dias.
     */
    public static function saveFor(int $userId, array $payload, ?int $draftId = null): self
    {
        $payload = self::sanitize($payload);

        $attributes = [
            'business_sector_id' => self::businessSectorOf($payload),
            'name' => self::labelFor($payload),
            'payload' => $payload,
            'expires_at' => now()->addDays(self::RETENTION_DAYS),
        ];

        $draft = $draftId
            ? self::query()->ownedBy($userId)->live()->whereKey($draftId)->first()
            : null;

        if ($draft) {
            $draft->fill($attributes)->save();
        } else {
            $draft = self::create(['user_id' => $userId] + $attributes);
        }

        // Os mais antigos além do limite saem (como o MAX_DRAFTS do localStorage).
        $keep = self::query()->ownedBy($userId)->orderByDesc('updated_at')->orderByDesc('id')
            ->limit(self::MAX_PER_USER)->pluck('id');
        self::query()->ownedBy($userId)->whereNotIn('id', $keep)->delete();

        return $draft;
    }

    /**
     * Emitir a proposta apaga o rascunho que a sessão estava a continuar: os
     * dados do cliente já estão no processo, a cópia não tem mais finalidade.
     */
    public static function forgetSessionDraft(?int $userId, array $proposal): void
    {
        $draftId = filter_var($proposal[self::SESSION_KEY] ?? null, FILTER_VALIDATE_INT);
        if ($userId && $draftId) {
            self::query()->ownedBy($userId)->whereKey($draftId)->delete();
        }
    }
}
