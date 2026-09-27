<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * A single consultant's contract in the "Consulta de Contratos" area.
 *
 * One row per consultant (unique user_id). `status` is the state shown on the
 * dashboard cards and the page filter; the file fields hold the uploaded
 * contract once it is finalised. A consultant with no row at all is presented
 * as PENDENTE — no contract on file yet.
 */
class ConsultantContract extends Model
{
    use HasFactory;

    public const STATUS_FINALIZADO = 'finalizado';
    public const STATUS_PENDENTE = 'pendente';
    public const STATUS_REJEITADO = 'rejeitado';

    public const STATUSES = [
        self::STATUS_FINALIZADO,
        self::STATUS_PENDENTE,
        self::STATUS_REJEITADO,
    ];

    /**
     * LF-100291 — os cargos cujo contrato de trabalho vive nesta biblioteca,
     * na ordem em que o dashboard os mostra. Definição do Francisco (23/09):
     * «Contratos — Por cargo» são «todos os DDJ, DE e Consultores que temos».
     * O #409 começou só com Consultor; um consultor promovido a DE deixava de
     * aparecer, com o contrato já carregado.
     */
    public const HOLDER_ROLES = [
        'Consultant' => 'Consultores',
        'TeamDirector' => 'Diretores de Equipa',
        'JuniorDistrictDirector' => 'Diretores Distritais Júnior',
    ];

    /** Contas arquivadas («Inativo(a)») estão fora dos livros — nunca listadas. */
    public const ARCHIVED_ROLE = 'Inactive';

    protected $fillable = [
        'user_id',
        'status',
        'file_path',
        'original_name',
        'size',
        'uploaded_by',
        'uploaded_at',
    ];

    protected $casts = [
        'uploaded_at' => 'datetime',
        'size' => 'integer',
    ];

    /** The consultant this contract belongs to. */
    public function consultant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Who uploaded the contract file. */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function hasFile(): bool
    {
        return !empty($this->file_path);
    }

    /** Todas as pessoas ativas com um cargo da biblioteca, por nome. */
    public static function holdersQuery()
    {
        // whereHas e não User::role(): o scope do Spatie lança uma excepção se
        // um dos cargos não existir na tabela roles, e o dashboard do CEO
        // caía inteiro por causa de um cargo sem ninguém.
        return User::whereHas('roles', fn ($q) => $q->whereIn('name', array_keys(self::HOLDER_ROLES)))
            ->whereDoesntHave('roles', fn ($q) => $q->where('name', self::ARCHIVED_ROLE))
            ->orderBy('name');
    }

    /**
     * A biblioteca inteira: uma linha por pessoa, com cargo e estado.
     *
     * Quem não tem linha em consultant_contracts está PENDENTE (nenhum
     * contrato em arquivo) — por isso os estados são dobrados DEPOIS de juntar
     * as pessoas, nunca contando só as linhas que existem. É a mesma regra da
     * página «Consulta de Contratos» e dos três blocos do dashboard, para o
     * número do cartão e a lista que ele abre nunca discordarem.
     *
     * @return Collection<int, array{id:int,name:string,email:?string,role:string,status:string,has_file:bool}>
     */
    public static function library(string $search = ''): Collection
    {
        $query = self::holdersQuery()->with('roles:id,name');
        if ($search !== '') {
            $query->where('name', 'like', '%' . $search . '%');
        }
        $people = $query->get(['id', 'name', 'email']);

        $contracts = self::whereIn('user_id', $people->pluck('id'))->get()->keyBy('user_id');

        return $people->map(function (User $person) use ($contracts) {
            $contract = $contracts->get($person->id);
            $held = $person->roles->pluck('name')->all();
            // Um papel por utilizador (regra de 24/09); se houver dois, vale o
            // primeiro na ordem de HOLDER_ROLES, para a pessoa contar uma vez.
            $role = collect(array_keys(self::HOLDER_ROLES))->first(fn ($r) => in_array($r, $held, true));

            return [
                'id' => $person->id,
                'name' => $person->name,
                'email' => $person->email,
                'role' => $role,
                'status' => $contract->status ?? self::STATUS_PENDENTE,
                'has_file' => (bool) ($contract?->hasFile()),
            ];
        })->values();
    }
}
