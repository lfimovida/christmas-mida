<?php

namespace App\Models;

use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * LF-100391 — um ticket da caixa de tickets.
 *
 * Quem o abriu vê-o; quem gere os tickets (MANAGER_ROLES) vê e gere todos.
 * Ninguém mais — nem a estrutura do autor: um ticket pode falar de uma
 * dificuldade da própria pessoa, não é um registo da equipa.
 */
class SupportTicket extends Model
{
    /** Quem vê e gere todos os tickets. */
    public const MANAGER_ROLES = ['SuperAdmin', 'CEO'];

    /**
     * Categoria => [rótulo, tipo do card no ProjectsTasks, técnico].
     *
     * `technical` decide o público do card no quadro: um card técnico (acessos,
     * contas, equipamento) não é algo que o cliente abra e verifique, por isso
     * leva o badge `technical`; os outros são cards do cliente.
     */
    public const CATEGORIES = [
        'problema_plataforma' => ['label' => 'Problema na plataforma', 'kind' => 'bug', 'technical' => false],
        'duvida' => ['label' => 'Dúvida', 'kind' => 'question', 'technical' => false],
        'pedido' => ['label' => 'Pedido', 'kind' => 'feature', 'technical' => false],
        'imobiliario' => ['label' => 'Imobiliário', 'kind' => 'question', 'technical' => false],
        'credito' => ['label' => 'Crédito', 'kind' => 'question', 'technical' => false],
        'seguros' => ['label' => 'Seguros', 'kind' => 'question', 'technical' => false],
        'tecnico' => ['label' => 'Acessos e questões técnicas', 'kind' => 'question', 'technical' => true],
    ];

    public const STATUS_OPEN = 'aberto';
    public const STATUS_IN_REVIEW = 'em_analise';
    public const STATUS_RESOLVED = 'resolvido';
    public const STATUS_CLOSED = 'fechado';

    public const STATUSES = [
        self::STATUS_OPEN => 'Aberto',
        self::STATUS_IN_REVIEW => 'Em análise',
        self::STATUS_RESOLVED => 'Resolvido',
        self::STATUS_CLOSED => 'Fechado',
    ];

    protected $fillable = [
        'user_id',
        'category',
        'title',
        'description',
        'status',
        'assigned_to',
        'process_reference',
        'proposal_id',
        'real_estate_process_id',
        'page_url',
        'user_agent',
        'author_role',
        'attachment_path',
        'attachment_name',
        'attachment_size',
        'projectstasks_task_id',
        'projectstasks_synced_status',
        'projectstasks_synced_at',
        'resolved_at',
        'closed_at',
    ];

    protected $casts = [
        'mida_suggestion' => 'array',
        'mida_automation' => 'array',
        'projectstasks_synced_at' => 'datetime',
        'resolved_at' => 'datetime',
        'closed_at' => 'datetime',
        'escalated_at' => 'datetime',
    ];

    /** LF-100391 Slice 2: the ProjectsTasks card is created with the ticket (NULL means this too). */
    public const CARD_IMMEDIATE = 'immediate';

    /** LF-100391 Slice 2: the card waits until a human is needed. */
    public const CARD_ON_ESCALATION = 'on_escalation';

    protected static function booted(): void
    {
        // The card mode is decided once, when the ticket is created; it never changes afterwards,
        // so tickets created before Slice 2 (NULL) keep their behaviour.
        // Limit: this is a model event. A direct query-builder update (SupportTicket::whereKey()
        // ->update(), ->toBase()->update(), DB::table()) skips it; no code writes this column
        // that way, and none may.
        static::updating(function (self $ticket) {
            if ($ticket->isDirty('projectstasks_card_mode')) {
                throw new \LogicException('projectstasks_card_mode is set at creation only.');
            }
        });
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(SupportTicketComment::class)->orderBy('created_at')->orderBy('id');
    }

    /** A human edit invalidates queued work without changing ticket workflow states. */
    public function invalidateMidaAutomation(): void
    {
        $automation = $this->mida_automation;
        if (($automation['state'] ?? null) === 'queued') {
            $automation['state'] = 'invalidated';
            $automation['reason'] = 'ticket_changed';
            $this->forceFill(['mida_automation' => $automation]);
        }
    }

    /**
     * LF-100391 Slice 2: anonymised by an RGPD consent withdrawal. Either sign is enough on its own:
     * - the Mida marker anonymiseSupportTickets() writes from Slice 2 on (state «purged»), or
     * - the title and description placeholders it has always written together, since the ticket
     *   box shipped (exact bytes), which also covers tickets anonymised before the marker (NULL).
     * Neither needs the process link: proposal_id has no foreign key and can be cleared later
     * (review of 364f06da9, HIGH). One placeholder alone is not enough. Such a ticket takes no card
     * work and no recovery.
     */
    public function isAnonymised(): bool
    {
        return ($this->mida_automation['state'] ?? null) === 'purged'
            || self::isRgpdPlaceholderPair((string) $this->title, (string) $this->description);
    }

    /**
     * The exact title + description pair the RGPD anonymisation writes. Reserved: store() refuses
     * it (review of 4416aa260, MEDIUM: a ticket typed that way would be read as anonymised). Only
     * the purge writes it, through the query builder.
     */
    public static function isRgpdPlaceholderPair(string $title, string $description): bool
    {
        return $title === RgpdConsentWithdrawalService::PURGED_PLACEHOLDER
            && $description === RgpdConsentWithdrawalService::PURGED_DESCRIPTION_NOTE;
    }

    /**
     * The SQL form of isAnonymised(), negated. BINARY: the column collation ignores case and
     * accents. COALESCE: with no Mida record the JSON test is NULL, and NOT (NULL OR false) would
     * drop the row; title and description are NOT NULL columns.
     */
    public function scopeWhereNotAnonymised(Builder $query): Builder
    {
        return $query->whereRaw("NOT (COALESCE(BINARY JSON_UNQUOTE(JSON_EXTRACT(`mida_automation`, '$.state')) = ?, 0)"
            .' OR (BINARY `title` = ? AND BINARY `description` = ?))',
            ['purged', RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, RgpdConsentWithdrawalService::PURGED_DESCRIPTION_NOTE]);
    }

    /** Pode ver e gerir todos os tickets. */
    public static function canManage(?User $user): bool
    {
        return (bool) $user?->hasAnyRole(self::MANAGER_ROLES);
    }

    /** O autor, ou quem gere os tickets. */
    public function isVisibleTo(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return (int) $this->user_id === (int) $user->id || self::canManage($user);
    }

    public function scopeOwnedBy(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id);
    }

    /** Referência curta mostrada ao utilizador e usada no card do quadro. */
    public function reference(): string
    {
        return 'TK-' . $this->id;
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category]['label'] ?? $this->category;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function isTechnical(): bool
    {
        return (bool) (self::CATEGORIES[$this->category]['technical'] ?? false);
    }

    public function kind(): string
    {
        return self::CATEGORIES[$this->category]['kind'] ?? 'question';
    }

    /** Um ticket fechado já não recebe respostas do autor (quem gere pode reabri-lo). */
    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }

    /**
     * O cargo do autor como se lê na plataforma — é o que viaja para o card do
     * ProjectsTasks, em vez do nome da pessoa.
     */
    public static function roleLabelFor(User $user): string
    {
        $role = $user->roles()->first();

        return $role?->display_name ?: ($role?->name ?: 'Utilizador');
    }
}
