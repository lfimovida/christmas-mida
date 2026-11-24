<?php

namespace App\Models;

use App\Support\ProcessManagementAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * LF-1712 (Plataforma 2.0, AG3) — uma entrada da agenda de trabalho.
 *
 * Ligada a um registo (subject_type/subject_id), exceto uma «reuniao» com
 * colegas, que pode não ter nenhum (§8, André 17/11, LF-1412: RECORDLESS_TYPES;
 * todos os outros tipos têm registo, Q1). subject_type é uma
 * chave curta de SUBJECTS, nunca um nome de classe vindo do pedido: não há
 * morph map no main, e um `Relation::enforceMorphMap` global mudaria as outras
 * colunas polimórficas. Cada chave diz com que regra JÁ EXISTENTE se decide se
 * a pessoa consegue abrir o registo hoje (a mesma que a página do registo):
 * nada de cópias privadas das regras (LF-100350).
 *
 * v1 (Q8 a, 17/11): lead, processo de crédito, processo de imobiliário. Apólice
 * e formando entram quando houver um scope partilhado e testado contra as suas
 * páginas.
 */
class AgendaEntry extends Model
{
    public const TYPES = ['reuniao', 'chamada', 'visita', 'escritura', 'prazo'];

    /** §8 (André 17/11): os tipos que podem existir sem registo. */
    public const RECORDLESS_TYPES = ['reuniao'];

    public const SOURCES = ['manual', 'mida', 'sistema'];

    public const STATUSES = ['proposta', 'confirmada', 'feita', 'cancelada'];

    /** chave => modelo. A visibilidade é decidida em visibleSubjectIds(). */
    public const SUBJECTS = [
        'lead' => Lead::class,
        'processo' => Proposal::class,
        'imovel' => RealEstateProcess::class,
    ];

    protected $fillable = [
        'owner_user_id', 'type', 'title', 'starts_at', 'ends_at', 'all_day',
        'subject_type', 'subject_id', 'source', 'status',
        'created_by_user_id', 'confirmed_by_user_id', 'confirmed_at', 'done_at', 'location',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'all_day' => 'boolean',
        'confirmed_at' => 'datetime',
        'done_at' => 'datetime',
    ];

    /**
     * As horas guardam-se em hora de parede do fuso da app (como o resto da
     * plataforma), seja qual for o fuso do valor que chega: um Carbon em UTC
     * (ou um ISO com «Z») de um escritor futuro (Mida, sincronização) era
     * gravado sem conversão e caía no dia errado perto da meia-noite.
     * Revisão do Vitor 20/11.
     */
    public function setStartsAtAttribute(mixed $value): void
    {
        $this->attributes['starts_at'] = self::toAppWallClock($value);
    }

    public function setEndsAtAttribute(mixed $value): void
    {
        $this->attributes['ends_at'] = self::toAppWallClock($value);
    }

    public function setConfirmedAtAttribute(mixed $value): void
    {
        $this->attributes['confirmed_at'] = self::toAppWallClock($value);
    }

    public function setDoneAtAttribute(mixed $value): void
    {
        $this->attributes['done_at'] = self::toAppWallClock($value);
    }

    public static function appTimezone(): string
    {
        return config('app.timezone') ?: 'Europe/Lisbon';
    }

    /** Um valor sem fuso lê-se no fuso da app; um com fuso converte-se para ele. */
    public static function toAppWallClock(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $tz = self::appTimezone();
        $at = $value instanceof \DateTimeInterface
            ? \Illuminate\Support\Carbon::instance($value)
            : \Illuminate\Support\Carbon::parse((string) $value, $tz);

        return $at->copy()->setTimezone($tz)->format('Y-m-d H:i:s');
    }

    /** Uma reunião sem registo (§8). Outro tipo sem registo é um dado inválido: fica escondido. */
    public function isRecordlessMeeting(): bool
    {
        return $this->subject_type === null && in_array($this->type, self::RECORDLESS_TYPES, true);
    }

    public function scopeOwnedBy(Builder $query, User $user): Builder
    {
        return $query->where('owner_user_id', $user->getKey());
    }

    /**
     * A consulta dos registos de um tipo que a pessoa consegue abrir hoje, ou
     * null para uma chave fora de SUBJECTS (nunca se instancia uma classe a
     * partir do valor guardado).
     */
    public static function visibleSubjectsQuery(string $subjectType, User $user): ?Builder
    {
        // Cada ramo = a guarda da página + o scope da lista dessa página.
        // Processo: os papéis que entram em /processos com dados reais (o
        // Formando só vê a demonstração), depois a lista. Imóvel: canOpen()
        // do controlador, depois a lista. Lead: o scope do Centro de Leads
        // (o mesmo que a Mida usa), que já devolve nada a quem não tem âmbito.
        return match ($subjectType) {
            'lead' => Lead::query()->visibleTo($user),
            'processo' => in_array($user->getRoleNames()->first(), ProcessManagementAccess::midaRoles(), true)
                ? ProcessManagementAccess::proposalsQuery($user)
                : Proposal::query()->whereRaw('1 = 0'),
            'imovel' => \App\Http\Controllers\RealEstateProcessController::canOpen($user)
                ? RealEstateProcess::query()->visibleTo($user)
                : RealEstateProcess::query()->whereRaw('1 = 0'),
            default => null,
        };
    }

    /**
     * Para uma lista de entradas: [subject_type => [id => true]] dos registos
     * que a pessoa consegue abrir. Uma consulta por tipo, não por entrada.
     *
     * @param  iterable<self>  $entries
     * @return array<string, array<int, true>>
     */
    public static function visibleSubjectIds(iterable $entries, User $user): array
    {
        $wanted = [];
        foreach ($entries as $entry) {
            if ($entry->subject_type === null) {
                continue; // sem registo: decide isRecordlessMeeting()
            }
            $wanted[$entry->subject_type][(int) $entry->subject_id] = true;
        }

        $visible = [];
        foreach ($wanted as $type => $ids) {
            $query = self::visibleSubjectsQuery((string) $type, $user);
            if ($query === null) {
                continue;
            }
            $model = $query->getModel();
            $visible[$type] = array_fill_keys(
                $query->whereIn($model->qualifyColumn($model->getKeyName()), array_keys($ids))
                    ->pluck($model->qualifyColumn($model->getKeyName()))
                    ->map(fn ($id) => (int) $id)
                    ->all(),
                true
            );
        }

        return $visible;
    }
}
