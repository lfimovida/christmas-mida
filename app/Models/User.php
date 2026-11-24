<?php

namespace App\Models;


use App\Casts\PasswordCast;
use App\Notifications\EmailVerificationNotification;
use App\Notifications\CustomResetPasswordNotification;
use App\Services\Academy\AcademyConsultantContractService;
use App\Support\AccountDeletionGuard;
use Carbon\Carbon;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Traits\HasRoles;

/**
 * LF-100154 — implementa MustVerifyEmail: sem isto o middleware `verified`
 * deixava passar toda a gente. As contas que já existiam foram marcadas como
 * verificadas pela migração 2026_10_31_100000 (no DEV, 405 de 416 tinham
 * email_verified_at a null). Ver creating() em boot() para as contas novas.
 */
class User extends Authenticatable implements MustVerifyEmail
{
    use HasFactory, HasRoles, Notifiable {
        HasRoles::assignRole as protected spatieAssignRole;
        HasRoles::syncRoles as protected spatieSyncRoles;
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $guarded = [];

    /**
     * Roles whose holders get a public lead-generation microsite
     * (/consultor/{slug}) — the commercial structure that actually sells
     * (Leads Fase 2, LF-100053). Kept deliberately narrower than
     * LeadController::ASSIGNABLE_STAFF_ROLES: back-office/support roles can
     * still be assigned leads but do not need a personal public page.
     */
    public const MICROSITE_ROLES = [
        'Consultant',
        'TeamDirector',
        'JuniorDistrictDirector',
        'Coordinator',
        'NorthCoordinator',
        'SouthCoordinator',
        'NationalCoordinator',
        'CEO',
    ];

    /**
     * Slug for /consultor/{slug} derived from a name: "João Silva" →
     * "joao-silva"; a taken slug gets a numeric suffix ("joao-silva-2").
     * $ignoreId lets a user keep their own slug on regeneration.
     *
     * Names that slugify to nothing usable — empty (emoji/symbol-only) or
     * digits-only (a user literally named "298" produced slug "298", which
     * collides with the numeric-suffix dedupe space and reads like an id) —
     * fall back to "consultor-{id}" so every agent still gets a stable,
     * human-shareable link.
     */
    public static function generateUniqueMicrositeSlug(string $name, ?int $ignoreId = null): string
    {
        $base = \Illuminate\Support\Str::slug($name);

        if ($base === '' || ctype_digit($base)) {
            $base = $ignoreId !== null ? 'consultor-'.$ignoreId : 'consultor';
        }

        $slug = $base;
        $suffix = 2;

        while (static::query()
            ->where('microsite_slug', $slug)
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }

    /**
     * Spatie's assignRole/syncRoles, wrapped so that the moment a user gains a
     * commercial role (registration, promotion, academy graduation — every
     * call site in the codebase goes through these two methods) they are
     * guaranteed a microsite slug. Existing slugs are never touched: they are
     * shared publicly, regenerating would break live links.
     */
    public function assignRole(...$roles)
    {
        // Dentro de syncRoles: o spatie tira os papéis e chama este método;
        // o estado «antes» já foi lido lá fora (aqui seria sempre «sem papel»,
        // e um re-arquivo contaria como passagem a Inactive).
        if ($this->syncingRoles) {
            return $this->spatieAssignRole(...$roles);
        }

        $wasInactive = $this->exists && $this->hasRole('Inactive');
        $result = $this->spatieAssignRole(...$roles);
        $this->ensureMicrositeSlug();
        $this->ensureAcademyTrainerRecord();
        $this->endSessionsIfNowInactive($wasInactive);

        return $result;
    }

    public function syncRoles(...$roles)
    {
        $wasInactive = $this->exists && $this->hasRole('Inactive');
        $this->syncingRoles = true;
        try {
            $result = $this->spatieSyncRoles(...$roles);
        } finally {
            $this->syncingRoles = false;
        }
        $this->ensureMicrositeSlug();
        $this->ensureAcademyTrainerRecord();
        $this->endSessionsIfNowInactive($wasInactive);

        return $result;
    }

    /** LF-100349 — true enquanto o spatie syncRoles chama o assignRole. */
    private bool $syncingRoles = false;

    /**
     * LF-100349 — no momento em que um utilizador PASSA a Inactive (arquivar,
     * mudança de papel na ficha, histórico de papéis: todas as vias passam
     * por assignRole/syncRoles), as sessões dele acabam e o cookie
     * «lembrar-me» deixa de valer. O middleware EnsureUserIsActive recusa-o
     * de qualquer forma; isto fecha a porta também do lado do servidor.
     */
    private function endSessionsIfNowInactive(bool $wasInactive): void
    {
        if ($wasInactive || ! $this->exists || ! $this->hasRole('Inactive')) {
            return;
        }

        $this->endAllSessions();
    }

    /**
     * Apaga as sessões guardadas deste utilizador (só existe registo por
     * utilizador com o driver `database`, o de dev e o do docker-compose) e
     * roda o remember_token, o que invalida todos os cookies «lembrar-me»
     * já emitidos (o SessionGuard compara o token do cookie com o da BD).
     * LF-100648 — $exceptSessionId mantém viva a sessão de quem mudou a
     * própria password (as outras acabam).
     */
    public function endAllSessions(?string $exceptSessionId = null): void
    {
        // LF-100648 — primeiro o token: a partir daqui nenhum cookie antigo
        // abre sessões novas, e só depois se apagam as que existem. Os pedidos
        // que já estavam em curso ficam a cargo do EndSessionOnPasswordChange.
        $this->forceFill(['remember_token' => \Illuminate\Support\Str::random(60)])->saveQuietly();

        if (config('session.driver') === 'database') {
            \Illuminate\Support\Facades\DB::connection(config('session.connection'))
                ->table(config('session.table', 'sessions'))
                ->where('user_id', $this->getKey())
                ->when($exceptSessionId !== null, fn ($q) => $q->where('id', '!=', $exceptSessionId))
                ->delete();
        }
    }

    /**
     * LF-100331 — este utilizador tem um microsite vivo: tem slug, tem um
     * papel da estrutura comercial (MICROSITE_ROLES) e não é Inactive.
     *
     * É a ÚNICA regra: a página pública (findMicrositeAgent → 404), a posse das
     * simulações feitas a partir dela e o link do backoffice (micrositeUrl)
     * passam todos por aqui, para que o link nunca aponte para uma página que
     * recusa. Arquivar faz syncRoles(['Inactive']), que já tira o papel
     * comercial, mas um utilizador com Inactive E um papel comercial
     * (atribuição por assignRole, importação) passava a guarda dos papéis
     * (revisão do #381). O login recusa quem tem Inactive, seja qual for o
     * resto (LoginRequest); o microsite e as leads seguem a mesma regra.
     */
    public function hasLiveMicrosite(): bool
    {
        return (bool) $this->microsite_slug
            && $this->hasAnyRole(self::MICROSITE_ROLES)
            && ! $this->hasRole('Inactive');
    }

    /**
     * LF-1138 — o microsite deste utilizador tem «Junta-te à minha equipa»:
     * microsite vivo E um papel recrutador (AcademyCandidatePolicy::DIRECTOR_TIER,
     * o mesmo conjunto que trabalha o funil de recrutamento). O consultor não
     * recruta; o CEO (que tem microsite mas não está no DIRECTOR_TIER) também
     * não ganha a secção. A página e a rota de candidatura perguntam aqui.
     */
    public function micrositeRecruits(): bool
    {
        return $this->hasLiveMicrosite()
            && $this->hasAnyRole(\App\Policies\AcademyCandidatePolicy::DIRECTOR_TIER);
    }

    /**
     * O URL público do microsite deste utilizador (/consultor/{slug}), ou null
     * se não tiver um microsite vivo (hasLiveMicrosite: a mesma regra com que
     * a página pública decide servir ou dar 404), por isso um link devolvido
     * aqui nunca abre num 404.
     */
    public function micrositeUrl(): ?string
    {
        if (! $this->hasLiveMicrosite()) {
            return null;
        }

        return route('microsite.show', ['slug' => $this->microsite_slug]);
    }

    /**
     * LF-100313 — o dono de um microsite a partir do slug público, ou null.
     *
     * É a ÚNICA guarda do slug: serve a página do microsite
     * (MicrositeController::resolveAgent, que dá 404 com null) e decide a quem
     * pertence uma simulação pública feita a partir dele (?consultor={slug}),
     * que com null cai no cesto central. A regra é hasLiveMicrosite (slug,
     * papel MICROSITE_ROLES, não Inactive) — um slug antigo de quem saiu da
     * venda (Inactive, back-office) não gera leads para ninguém. O cliente só manda
     * o slug; o utilizador é sempre resolvido aqui, nunca a partir de um id.
     */
    public static function findMicrositeAgent(mixed $slug): ?self
    {
        if (! is_string($slug) || trim($slug) === '') {
            return null;
        }

        $agent = static::where('microsite_slug', $slug)->first();

        return $agent && $agent->hasLiveMicrosite() ? $agent : null;
    }

    /**
     * LF-1594 — o cargo que o microsite mostra por baixo do nome: o papel mais
     * alto da estrutura comercial (MICROSITE_ROLES, por ordem crescente) com o
     * nome de apresentação que a plataforma usa noutros sítios. O consultor
     * mantém «Consultor Exclusivo»; sem nome de apresentação, também.
     */
    public function micrositeRoleLabel(): string
    {
        $default = 'Consultor Exclusivo';
        $names = $this->roles->pluck('name')->all();

        foreach (array_reverse(self::MICROSITE_ROLES) as $roleName) {
            if (! in_array($roleName, $names, true)) {
                continue;
            }
            if ($roleName === 'Consultant') {
                return $default;
            }

            return $this->roles->firstWhere('name', $roleName)?->display_name ?: $default;
        }

        return $default;
    }

    /**
     * LF-100313 — o número deste utilizador pronto para https://wa.me/{n}:
     * só dígitos, com o indicativo 351 quando o número tem os 9 dígitos de um
     * número português (a mesma normalização do BirthdayPopup), e sem o «00»
     * internacional, que o wa.me não aceita. null quando o perfil não tem um
     * número utilizável — quem chama decide o recurso.
     */
    public function whatsappNumber(): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $this->phone_number);
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 9) {
            $digits = '351'.$digits;
        }

        // E.164: no máximo 15 dígitos; menos de 10 não é um número completo.
        return strlen($digits) >= 10 && strlen($digits) <= 15 ? $digits : null;
    }

    /**
     * LF-100413 — quem passa a Formador fica logo com o registo AcademyTrainer
     * (formador_id das turmas, testes e calendário aponta para ele). Antes só
     * nascia num GET, quando o formador abria as suas páginas. Idempotente:
     * um registo existente não é tocado.
     */
    public function ensureAcademyTrainerRecord(): void
    {
        if (! $this->exists || ! $this->hasRole('Trainer')) {
            return;
        }

        // Migrações antigas atribuem papéis antes de a tabela existir.
        if (! \Illuminate\Support\Facades\Schema::hasTable('academy_trainers')) {
            return;
        }

        AcademyTrainer::ensureRecordFor($this);
    }

    /**
     * Give this user a microsite slug if they belong to the selling structure
     * and do not have one yet. Idempotent and safe to call from anywhere.
     * Writes the column directly (no model events) so it cannot interfere
     * with whatever save cycle triggered it.
     */
    public function ensureMicrositeSlug(): void
    {
        if (! $this->exists || $this->microsite_slug !== null) {
            return;
        }

        // Legacy migrations/seeders may assign roles before the
        // microsite_slug column exists — don't blow up mid-migrate.
        if (! \Illuminate\Support\Facades\Schema::hasColumn('users', 'microsite_slug')) {
            return;
        }

        if (! $this->hasAnyRole(self::MICROSITE_ROLES)) {
            return;
        }

        $slug = static::generateUniqueMicrositeSlug((string) $this->name, $this->id);

        try {
            static::query()->whereKey($this->id)->update(['microsite_slug' => $slug]);
        } catch (\Illuminate\Database\QueryException $e) {
            // generateUniqueMicrositeSlug is SELECT-then-write: two same-named
            // users gaining a commercial role concurrently can both resolve the
            // same free slug, and the second write then trips the unique index.
            // Re-resolve a fresh slug once and retry so a race becomes a
            // dedupe suffix instead of an uncaught 500 during user creation.
            $slug = static::generateUniqueMicrositeSlug((string) $this->name, $this->id);
            static::query()->whereKey($this->id)->update(['microsite_slug' => $slug]);
        }

        $this->microsite_slug = $slug;
        $this->syncOriginalAttribute('microsite_slug');
    }

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        // LF-100339: só é escrito (registo, importação, seeders); nenhum guard,
        // rota ou ecrã o lê. Não tem de sair em nenhum payload que leve o
        // modelo inteiro. IBAN e NIF ficam de fora de propósito: a ficha e a
        // listagem da equipa usam-nos, e o IBAN já é filtrado por papel (PR #387).
        'api_token',
        // LF-1161 — cópia desnormalizada de ConsultantContractAccess (o cartão
        // «O Meu Contrato»); a página lê `routeAccess.myContract`, não isto.
        'academy_contract_id',
        // LF-1493 — caminho do cartão de visita no disco privado; o ficheiro
        // sai só pela rota autenticada (BusinessCardController), nunca por URL.
        'business_card_path',
        // LF-100154 — o endereço novo por confirmar; só sai pelos props
        // explícitos do perfil e da ficha (CEO/SuperAdmin).
        'pending_email',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => PasswordCast::class,
            'is_interno' => 'boolean',
            'can_access_insurance' => 'boolean',
            // LF-1393 — valor sem histórico; o que vale num mês é PayFlags::valueAt.
            'receives_commissions' => 'boolean',
            'receives_salary' => 'boolean',
            'pdeads_eligible_at' => 'datetime',
            // LF-1411 — «já fez o curso PDEADS» (marcado à mão; ver a migração).
            'pdeads_course_done' => 'boolean',
            'pdeads_course_on' => 'date',
            'pdeads_course_marked_at' => 'datetime',
            // LF-1654 — a VALIDADE a que o último aviso disse respeito.
            'pdeads_renewal_warned_expiry' => 'date',
            'pdeads_expiry_notified_on' => 'date',
        ];
    }

    /**
     * Boot the model and register event listeners for password change tracking
     */
    protected static function boot()
    {
        parent::boot();

        // LF-100154 — todas as contas são criadas por alguém da casa (equipa em
        // /equipa/criar, /registar do SuperAdmin, inscrição de formandos pela
        // Academia, importação da carteira, seeders): nasce já verificada. Só
        // fica por verificar quem o pedir EXPLICITAMENTE com
        // 'email_verified_at' => null (um futuro auto-registo tem de o fazer).
        static::creating(function ($user) {
            if (! array_key_exists('email_verified_at', $user->getAttributes())) {
                $user->email_verified_at = now();
            }
        });

        // LF-100432 — `users` é pai, em cascata, de comissões, recibos,
        // pagamentos e processos. Nenhum caminho apaga uma conta que os tenha.
        static::deleting(function ($user) {
            AccountDeletionGuard::assertDeletable($user, ['via' => 'User::deleting']);
            // mida_* uses MyISAM, so the nullable relation is maintained by
            // application lifecycle rather than a database FK cascade.
            \Illuminate\Support\Facades\DB::table('mida_meetings')
                ->where('requested_by', $user->getKey())
                ->update(['requested_by' => null]);
            // LF-100651 — contadores do limite diário da Mida (sem FK, mida_*).
            \Illuminate\Support\Facades\DB::table('mida_daily_usage')->where('user_id', $user->getKey())->delete();
            // LF-1661 — anexos do chat da Mida (ficheiro e texto; sem FK, mida_*).
            if (\Illuminate\Support\Facades\Schema::hasTable('mida_attachments')) {
                \App\Services\Mida\Attachments\MidaAttachmentStore::purgeForUser((int) $user->getKey());
            }
            // LF-1784 — o uso de IA por chamada desta pessoa (sem FK, mida_*).
            \Illuminate\Support\Facades\DB::table('mida_ai_usage')->where('user_id', $user->getKey())->delete();
            // LF-1843 — contas externas ligadas à Mida (sem cascata em MyISAM).
            \Illuminate\Support\Facades\DB::table('mida_channel_identities')->where('user_id', $user->getKey())->delete();
            // LF-324 — os rascunhos da emissão levam dados de clientes; o dev
            // tem MyISAM, onde o cascadeOnDelete da FK não faz nada.
            \App\Models\ProposalDraft::query()->where('user_id', $user->getKey())->delete();
        });

        // AGGRESSIVELY prevent password rehashing - this is critical
        static::saving(function ($user) {
            if ($user->isDirty('password')) {
                $originalPassword = $user->getOriginal('password');
                $newPassword = $user->getAttribute('password');

                // Get route name for checking legitimate password changes
                $route = request()?->route()?->getName() ?? 'unknown';

                // Allow legitimate password changes from password reset and password update routes
                $isLegitimatePasswordChange = in_array($route, ['password.store', 'password.update']);

                // If this is a legitimate password change, skip the blocking logic
                if ($isLegitimatePasswordChange) {
                    // Log the legitimate password change and allow it to proceed
                    Log::info('Legitimate password change allowed', [
                        'user_id' => $user->id,
                        'route' => $route,
                    ]);
                    // Continue with the save - don't block it
                } else {
                    // CRITICAL: If password is already hashed and being set to the same hash, BLOCK IT
                    if ($originalPassword && $newPassword) {
                        // Check if both are bcrypt hashes
                        $originalIsHash = strlen($originalPassword) === 60 && str_starts_with($originalPassword, '$2');
                        $newIsHash = strlen($newPassword) === 60 && str_starts_with($newPassword, '$2');

                        // If both are hashes and they're the same, PREVENT the update
                        if ($originalIsHash && $newIsHash && $originalPassword === $newPassword) {
                            $user->attributes['password'] = $originalPassword;
                            $user->syncOriginal();
                            Log::warning('Password rehashing blocked - same hash detected', [
                                'user_id' => $user->id,
                            ]);

                            return;
                        }

                        // If original is a hash but new is different hash (rehashing attempt), BLOCK IT
                        if ($originalIsHash && $newIsHash && $originalPassword !== $newPassword) {
                            // This means password is being rehashed without user action - BLOCK IT
                            $user->attributes['password'] = $originalPassword;
                            $user->syncOriginal();
                            Log::error('CRITICAL: Password rehashing blocked - attempting to change hash without user action', [
                                'user_id' => $user->id,
                                'original_hash_prefix' => substr($originalPassword, 0, 7),
                                'new_hash_prefix' => substr($newPassword, 0, 7),
                                'route' => $route,
                                'controller' => debug_backtrace()[5]['class'] ?? 'unknown',
                            ]);

                            return;
                        }
                    }
                }

                // If password is being set to an empty value, prevent it
                if (empty($newPassword) && ! $user->exists) {
                    // Only allow empty passwords for new users (they'll set it later)
                    return;
                }

                if (empty($newPassword) && $user->exists) {
                    // Don't allow clearing passwords for existing users
                    $user->attributes['password'] = $originalPassword;
                    $user->syncOriginal();
                    Log::warning('Attempt to clear password prevented', [
                        'user_id' => $user->id,
                    ]);

                    return;
                }

                // Log legitimate password changes
                $isCreating = ! $user->exists;
                $stackTrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 15);

                $controller = null;
                $method = null;

                foreach ($stackTrace as $trace) {
                    if (isset($trace['class']) && str_contains($trace['class'], 'Controller')) {
                        $controller = class_basename($trace['class']);
                        $method = $trace['function'] ?? null;
                        break;
                    }
                }

                Log::info('PASSWORD CHANGE DETECTED', [
                    'user_id' => $user->id,
                    'is_creating' => $isCreating,
                    'route' => $route,
                    'controller' => $controller,
                    'method' => $method,
                    'request_method' => request()?->method(),
                    'authenticated_user_id' => auth()->id(),
                    'timestamp' => now()->toIso8601String(),
                ]);
            }
        });

        // LF-1493 — apagar a conta apaga o cartão de visita do disco privado.
        static::deleting(function ($user) {
            $user->purgeBusinessCardFile($user->business_card_path);
        });

        // LF-1558 — apagar a conta apaga os pedidos e as imagens do Estúdio de
        // Marketing, sem depender da FK em cascata (MyISAM no DEV).
        static::deleting(function ($user) {
            \App\Models\MarketingStudioGeneration::purgeForUser((int) $user->getKey());
        });

        // LF-1712 — a agenda da pessoa vai com a conta, explicitamente: a FK em
        // cascata não existe onde a tabela de utilizadores for MyISAM (DEV).
        static::deleting(function ($user) {
            \App\Models\AgendaEntry::where('owner_user_id', $user->getKey())->delete();
        });

        // LF-100185 — apagar a conta apaga a cópia do BI/CC que ela deixou na
        // Academia. O formando fica com user_id a NULL (onDelete('set null')),
        // por isso a linha do contrato — e o ficheiro — sobreviveriam à conta.
        // O contrato assinado tem finalidade contratual e fica; o documento de
        // identificação, que só servia para conferir a assinatura, não.
        static::deleting(function ($user) {
            try {
                AcademyConsultantContract::whereIn(
                    'trainee_id',
                    AcademyTrainee::where('user_id', $user->id)->pluck('id')
                )->whereNotNull('id_document_path')->get()->each(
                    fn ($contract) => app(AcademyConsultantContractService::class)
                        ->purgeIdDocument($contract, AcademyConsultantContract::PURGE_USER_DELETED)
                );
            } catch (\Throwable $e) {
                Log::warning('Falha ao purgar o BI/CC do contrato de Academia ao apagar o utilizador: '.$e->getMessage());
            }
        });
    }

    /**
     * LF-1493 — remove um ficheiro de cartão de visita do disco privado.
     * `delete` devolve false quando o disco falha: fica registado, nunca
     * silencioso. Um ficheiro já em falta conta como removido.
     */
    public function purgeBusinessCardFile(?string $path): bool
    {
        if (! $path) {
            return true;
        }
        $disk = \Illuminate\Support\Facades\Storage::disk('private');
        try {
            if (! $disk->exists($path)) {
                return true;
            }
            if ($disk->delete($path)) {
                return true;
            }
        } catch (\Throwable $e) {
            Log::error('LF-1493: falha a apagar o cartão de visita: '.$e->getMessage(), ['user_id' => $this->getKey()]);

            return false;
        }
        Log::error('LF-1493: o disco recusou apagar o cartão de visita.', ['user_id' => $this->getKey(), 'path' => $path]);

        return false;
    }

    public function sendPasswordResetNotification($token)
    {
        $this->notify(new CustomResetPasswordNotification($token));
    }

    /**
     * LF-100154 — a regra: enquanto o email de verificação não pode sair
     * (tipo `email_verification` desligado nas Definições de Email, ou o canal
     * email desligado), a verificação não pode ser exigida. Sem isto, quem
     * ficasse por verificar não tinha caminho de volta.
     *
     * A consulta só corre para quem tem a coluna a null (quase ninguém).
     */
    public function hasVerifiedEmail()
    {
        if (! is_null($this->email_verified_at)) {
            return true;
        }

        return ! EmailVerificationNotification::canSend();
    }

    /**
     * LF-100154 — o endereço que o link verifica: o novo por confirmar, quando
     * há, senão o da conta. O EmailVerificationRequest compara o hash do link
     * com isto, por isso um link de um pedido anterior deixa de valer.
     */
    public function getEmailForVerification()
    {
        return $this->pending_email ?: $this->email;
    }

    /**
     * LF-100154 — passa o endereço por confirmar a endereço da conta, já
     * verificado. Falso (e nada muda) quando entretanto outra conta ficou com
     * esse endereço.
     */
    public function confirmPendingEmail(): bool
    {
        $pending = $this->pending_email;
        if (! $pending) {
            return false;
        }

        $taken = static::query()
            ->where('email', $pending)
            ->whereKeyNot($this->getKey())
            ->exists();
        if ($taken) {
            $this->forceFill(['pending_email' => null])->save();

            return false;
        }

        return $this->forceFill([
            'email' => $pending,
            'pending_email' => null,
            'email_verified_at' => $this->freshTimestamp(),
        ])->save();
    }

    /**
     * LF-100154 — o email de verificação passa pelo interruptor das Definições
     * de Email (tipo `email_verification`), nunca pelo VerifyEmail do Laravel.
     * Vai para o endereço a verificar (getEmailForVerification) e só para ele:
     * a linha da configuração existe para o ligar/desligar, não para escolher
     * a quem vai.
     *
     * Envio imediato (notifyNow), não em fila: o resultado tem de dizer se o
     * relay aceitou, porque é dele que depende o ecrã dizer «enviado».
     *
     * @return bool true só quando o relay aceitou o email.
     */
    public function sendEmailVerificationNotification()
    {
        if (! EmailVerificationNotification::canSend()) {
            Log::info('LF-100154: email de verificação desligado nas Definições de Email; não enviado.', ['user_id' => $this->getKey()]);

            return false;
        }

        if ($this->verificationEmailsExhausted()) {
            Log::notice('LF-100154: limite de emails de verificação por hora atingido; não enviado.', ['user_id' => $this->getKey()]);

            return false;
        }

        $address = $this->getEmailForVerification();
        $url = URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes((int) config('auth.verification.expire', 60)),
            ['id' => $this->getKey(), 'hash' => sha1($address)]
        );

        try {
            \Illuminate\Support\Facades\Notification::route('mail', $address)
                // Sem o nome da conta: o endereço ainda não é de ninguém
                // confirmado e o nome é texto que a própria pessoa escreve
                // (até no mesmo pedido). Nada escrito pelo utilizador vai para
                // um endereço por confirmar.
                ->notifyNow(new EmailVerificationNotification([
                    'verification_url' => $url,
                    'expires_minutes' => (int) config('auth.verification.expire', 60),
                ]));
        } catch (\Throwable $e) {
            Log::warning('LF-100154: falhou o envio do email de verificação.', ['user_id' => $this->getKey(), 'error' => $e->getMessage()]);

            return false;
        }

        \Illuminate\Support\Facades\RateLimiter::hit(self::verificationRateKey($this->getKey()), 3600);

        return true;
    }

    /**
     * LF-100154 — cada email de verificação vai para um endereço que ninguém
     * confirmou, a partir do IP que todas as apps do servidor partilham: no
     * máximo 3 por pessoa e por hora (perfil e reenvio contam juntos).
     */
    public const VERIFICATION_EMAILS_PER_HOUR = 3;

    public static function verificationRateKey(int|string|null $userId): string
    {
        return 'email-verification-sent:' . $userId;
    }

    public function verificationEmailsExhausted(): bool
    {
        return \Illuminate\Support\Facades\RateLimiter::tooManyAttempts(
            self::verificationRateKey($this->getKey()),
            self::VERIFICATION_EMAILS_PER_HOUR
        );
    }

    public function entryResponsible()
    {
        return $this->belongsTo(User::class, 'entry_responsible_id');
    }

    public function responsibleEntries()
    {
        return $this->hasMany(User::class, 'entry_responsible_id');
    }

    public function supervisor()
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }

    public function supervisionHistory()
    {
        return $this->hasMany(Supervision::class, 'user_id');
    }

    public function roleHistory()
    {
        return $this->hasMany(RoleHistory::class, 'user_id');
    }

    /**
     * Get the "entry date" — first date with a non-Trainee role.
     * Used for wallet calculations instead of register_date.
     */
    public function getEntryDate(): ?Carbon
    {
        return RoleHistory::firstNonTraineeDate($this);
    }

    public function subordinates()
    {
        return $this->hasMany(User::class, 'supervisor_id');
    }

    /**
     * Get subordinates at a specific date using supervision history.
     * Falls back to current subordinates() if no supervision records exist.
     *
     * Everyone has ONE supervisor at $date (LF-100118): their active Supervision
     * row — the most recent one if rows overlap — and users.supervisor_id only
     * when they have no active row at all. The fallback used to take everyone
     * whose FK named this user, even people whose registo interno put them under
     * somebody else, so the same person reached the team walk by both paths and
     * their production was counted twice in the director above. Nobody is their
     * own subordinate (LF-100119).
     */
    public function subordinatesAt(Carbon $date)
    {
        $activeRows = fn () => Supervision::where('start_date', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('end_date')
                    ->orWhere('end_date', '>=', $date);
            });
        // A row naming the person as their own supervisor is not evidence of
        // anyone's team: counting it would take them out of their real
        // supervisor's team (FK or older row) and drop their production.
        $activeSupervisions = fn () => $activeRows()
            ->whereColumn('supervisions.user_id', '<>', 'supervisions.supervisor_id');

        $supervisionIds = $activeSupervisions()
            ->where('supervisor_id', $this->id)
            ->pluck('user_id')
            ->unique();

        if ($supervisionIds->isEmpty()) {
            $subordinates = $this->subordinates()
                ->whereNotIn('id', $activeSupervisions()->select('user_id'))
                ->get();
        } else {
            // Ordered oldest first, so the latest active row per person wins the key.
            $currentSupervisor = $activeSupervisions()
                ->whereIn('user_id', $supervisionIds)
                ->orderBy('start_date')
                ->orderBy('id')
                ->get(['user_id', 'supervisor_id'])
                ->pluck('supervisor_id', 'user_id');

            $subordinates = User::whereIn('id', $currentSupervisor->filter(fn ($id) => (int) $id === $this->id)->keys())->get();
        }

        $selfSupervised = $activeRows()
            ->whereColumn('supervisions.user_id', 'supervisions.supervisor_id')
            ->whereIn('user_id', $subordinates->pluck('id')->push($this->id))
            ->pluck('user_id');
        if ($subordinates->contains('id', $this->id)) {
            $selfSupervised->push($this->id);
        }
        foreach ($selfSupervised->unique() as $userId) {
            Log::warning("subordinatesAt: user #{$userId} is recorded as their own supervisor at {$date->toDateString()} — ignored (LF-100119).");
        }

        return $subordinates->reject(fn ($user) => $user->id === $this->id)->values();
    }

    public function policies()
    {
        return $this->hasMany(Policy::class, 'user_id');
    }

    /**
     * Get direct subordinates (users directly under this user)
     */
    public function getDirectSubordinates()
    {
        return $this->subordinates()->with('roles')->get();
    }

    /**
     * Get all subordinates in hierarchy (recursive)
     *
     * LF-100264 — com guarda de ciclo: cada pessoa entra uma vez e o próprio
     * nunca. Sem ela uma linha com supervisor_id = id (ou um ciclo mais
     * comprido) recursava até esgotar a memória do pedido. Numa hierarquia sem
     * ciclos o resultado e a ordem são os de sempre (pré-ordem em
     * profundidade).
     */
    public function getAllSubordinates(array &$visited = [])
    {
        // LF-1506 (revisão) — um ciclo em supervisor_id (A→B→A, dados à mão ou
        // importados) fazia esta recursão nunca acabar. Cada pessoa entra uma
        // vez; o próprio utilizador nunca é seu subordinado.
        $visited[$this->id] = true;

        $subordinates = collect();
        $directSubs = $this->getDirectSubordinates();

        foreach ($directSubs as $subordinate) {
            if (isset($visited[$subordinate->id])) {
                continue;
            }
            $subordinates->push($subordinate);
            $subordinates = $subordinates->merge($subordinate->getAllSubordinates($visited));
        }

        return $subordinates;
    }

    /**
     * Get team members based on user role
     */
    public function getTeamMembers()
    {
        $userRole = $this->roles->first()?->name;

        switch ($userRole) {
            case 'Consultant':
                // Consultants have no team members
                return collect();

            case 'TeamDirector':
                // Team Directors see their Consultants
                return $this->getDirectSubordinates();

            case 'JuniorDistrictDirector':
                // DDJs see their Team Directors + their Consultants
                return $this->getAllSubordinates();

            case 'CreditTeamManager':
                // Gestor(a) de Crédito sees her whole structure (DDJ + DE + consultants)
                return $this->getAllSubordinates();

            case 'Coordinator':
            case 'NationalCoordinator':
            case 'CEO':
            case 'OperationsDirector':
            case 'FinancialDirector':
                // Higher roles see everyone under them
                return $this->getAllSubordinates();

            default:
                return collect();
        }
    }

    /**
     * A equipa para efeitos de VER (LF-100264, decisão do André de 20/10/2026).
     *
     * Para ver, a equipa de um Diretor de Equipa é toda a estrutura abaixo
     * dele — os diretos e quem está abaixo deles —, para as listas do «Mais >>»
     * baterem com os contadores do separador Equipa. Para todos os outros
     * papéis é exatamente getTeamMembers(): o DDJ e os de cima já tinham a
     * subárvore.
     *
     * getTeamMembers() continua a ser a equipa para EDITAR (mudar o cargo,
     * gravar a ficha, mexer num processo): para um Diretor de Equipa, só os
     * diretos. Um sítio que lê E escreve com a mesma regra fica em
     * getTeamMembers() até alguém decidir (ver o PR do LF-100264).
     */
    public function getTeamViewScope()
    {
        if ($this->roles->first()?->name === 'TeamDirector') {
            return $this->getAllSubordinates();
        }

        return $this->getTeamMembers();
    }

    /**
     * Check if user can view another user's performance
     */
    public function canViewUserPerformance($targetUserId)
    {
        // LF-100264 — ver a análise de alguém é VER: a Equipa da análise já
        // lista a estrutura inteira (ProductionStructure::descendantIds).
        $teamMembers = $this->getTeamViewScope();

        return $teamMembers->contains('id', $targetUserId);
    }

    public function visiblePolicies($endDate = null)
    {
        $query = ! $this->unlock_start_date
        ? $this->policies()->with(['paymentSplitting', 'insuranceType', 'user', 'priceHistory'])
        : $this->policies()->with(['paymentSplitting', 'insuranceType', 'user', 'priceHistory'])->where('start_date', '>=', $this->unlock_start_date);

        if ($endDate) {
            $query->where('start_date', '<=', $endDate);
        }

        return $query;
    }

    public function visiblePoliciesUpToDate(Carbon $date)
    {
        return ! $this->unlock_start_date
            ? $this->policies
            : $this->policies()
                ->where('start_data', '<=', $date)
                ->where('start_date', '>=', $this->unlock_start_date);
    }

    public function lostPolicies()
    {
        return ! $this->unlock_start_date
            ? $this->policies()->whereRaw('1 = 0')
            : $this->policies()->where('start_date', '<', $this->unlock_start_date);
    }

    public function proposals()
    {
        return $this->hasMany(Proposal::class, 'creator_id');
    }

    public function commissionPolicies()
    {
        return $this->hasMany(CommissionPolicy::class);
    }

    public function fundings()
    {
        return $this->hasMany(Funding::class);
    }

    public function commissions()
    {
        return $this->hasMany(Commission::class);
    }

    public function academyTrainee()
    {
        return $this->hasOne(AcademyTrainee::class, 'user_id');
    }

    /**
     * True only during the 30 days immediately following the user's training
     * end date. Used to gate the "Acompanhamento Pós-Formação" card / route
     * for Consultants — once the window closes the feature should disappear
     * automatically. Returns false when there is no training record or when
     * the training is still in progress (training_end_date in the future).
     */
    public function withinPostTrainingWindow(int $days = 30): bool
    {
        $trainee = $this->academyTrainee;
        if (! $trainee || ! $trainee->training_end_date) {
            return false;
        }
        $end = $trainee->training_end_date;
        $now = now()->startOfDay();
        if ($end->greaterThan($now)) {
            return false;
        }

        return $end->greaterThanOrEqualTo($now->copy()->subDays($days));
    }
}
