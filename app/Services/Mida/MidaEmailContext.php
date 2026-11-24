<?php

namespace App\Services\Mida;

use App\Models\Proposal;
use App\Models\User;
use App\Services\ProcessEmail\EmailSummarySources;
use App\Support\ProcessEmailAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Read-only, process-scoped email context for MIDA. */
final class MidaEmailContext
{
    public function __construct(private readonly EmailSummarySources $sources) {}

    public function canRead(#[\SensitiveParameter] User $user, int $processId): bool
    {
        $fresh = $user->fresh();
        $proposal = Proposal::find($processId);

        return config('services.mida.email_context_enabled', false) && $fresh && ! $fresh->hasRole('Inactive')
            && $proposal && ! $proposal->rgpdWithdrawn() && ProcessEmailAccess::allows($fresh, $proposal)
            && ! app(MidaFragmentStore::class)->lifecycleConnection()->table('mida_process_lifecycles')->where('proposal_id', $processId)->value('revoked');
    }

    /** @return array{content:array,dependencies:array} */
    public function read(#[\SensitiveParameter] User $user, #[\SensitiveParameter] array $args): array
    {
        $user = $user->fresh();
        if (! config('services.mida.email_context_enabled', false)) {
            throw ValidationException::withMessages(['email_context' => 'O contexto de email da MIDA está desligado.']);
        }
        if (! $user || $user->hasRole('Inactive') || ! ProcessEmailAccess::canUseMailbox($user)) {
            throw ValidationException::withMessages(['email_context' => 'Não tens acesso à caixa de email.']);
        }
        $processId = filter_var($args['process_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! $processId) {
            throw ValidationException::withMessages(['process_id' => 'Indica um processo válido.']);
        }
        $proposal = Proposal::query()->find($processId);
        if (! $proposal || ! $this->canRead($user, $processId)) {
            throw ValidationException::withMessages(['process_id' => 'Processo não autorizado.']);
        }

        [$from, $to] = $this->period($args, $user);
        $single = isset($args['source_type']) || isset($args['source_id']);
        $sourceId = filter_var($args['source_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($single && (! $sourceId || ! in_array($args['source_type'] ?? null, ['process_email', 'proposal_email_log'], true))) {
            throw ValidationException::withMessages(['email_context' => 'Indica um email local válido.']);
        }
        // EmailSummarySources applies the authoritative mailbox scope afresh.
        $criteria = [
            'proposal_id' => $processId,
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
        ];
        if ($single) {
            $criteria += ['source_type' => $args['source_type'], 'source_id' => $sourceId, 'allow_unavailable' => true];
        }
        $selected = $this->sources->select($user, $criteria);
        $dependencies = [];
        $emails = [];
        foreach ($selected['selected_links'] as $index => $link) {
            $token = 'E'.($index + 1);
            $dependencies[] = $this->dependency($link);
            $email = $selected['payload'][$index] ?? [];
            $email['ref'] = $token;
            $email['reference'] = '/processos/detalhe/'.(int) $processId;
            $email['source_type'] = $link['source_type'];
            $email['source_id'] = (int) $link['source_id'];
            $dependencies[array_key_last($dependencies)]['ref'] = $token;
            $dependencies[array_key_last($dependencies)]['sent_at'] = $email['sent_at'] ?? null;
            $email['source_notice'] = $link['source_type'] === 'proposal_email_log'
                ? 'Prévia de envio da plataforma; pode não conter o corpo completo.'
                : ($email['direction'] === 'out' ? 'Email enviado.' : 'Email recebido.');
            $emails[] = $email;
        }
        // Coverage also depends on omitted, duplicate and locally unavailable sources.
        // Track those internally without presenting them as consulted email content.
        foreach ($selected['context_links'] as $link) {
            if (! collect($dependencies)->contains(fn ($source) => $source['source_type'] === $link['source_type'] && $source['source_id'] === (int) $link['source_id'])) {
                $dependencies[] = $this->dependency($link);
            }
        }
        if (! $this->canRead($user, $processId) || ! $this->valid($user, $dependencies)) {
            throw ValidationException::withMessages(['email_context' => 'As fontes de email já não estão disponíveis.']);
        }

        return [
            'content' => [
                'process_id' => (int) $processId,
                'status' => $selected['coverage']['total'] === 0 ? 'no_emails'
                    : ($selected['coverage']['selected'] === 0 ? 'no_local_content'
                        : ($selected['coverage']['partial'] ? 'partial' : 'available')),
                'emails' => $emails,
                'coverage' => $selected['coverage'],
                'from' => $from->toIso8601String(),
                'to' => $to->toIso8601String(),
                'notice' => 'Consulta de fontes locais; não confirma o estado atual da caixa externa nem a sincronização. Anexos não analisados. As prévias de envio podem não conter o corpo completo.',
            ],
            'dependencies' => $dependencies,
        ];
    }

    /** A context is valid only if every exact source is still authorised and unchanged. */
    public function valid(#[\SensitiveParameter] User $user, array $dependencies): bool
    {
        if ($dependencies === []) {
            return true;
        }
        $user = $user->fresh();
        if (! config('services.mida.email_context_enabled', false) || ! $user || $user->hasRole('Inactive') || ! ProcessEmailAccess::canUseMailbox($user)) {
            return false;
        }
        foreach ($dependencies as $dependency) {
            if (! is_array($dependency) || ! isset($dependency['source_type'], $dependency['source_id'], $dependency['proposal_id'], $dependency['version'])) {
                return false;
            }
            if (! $this->canRead($user, (int) $dependency['proposal_id'])) {
                return false;
            }
            if (! isset($dependency['revision'])
                || app(MidaEmailLifecycle::class)->revision((string) $dependency['source_type'], (int) $dependency['source_id']) !== (int) $dependency['revision']) {
                return false;
            }
            try {
                $selected = $this->sources->select($user, [
                    'source_type' => $dependency['source_type'],
                    'source_id' => $dependency['source_id'],
                    'proposal_id' => $dependency['proposal_id'],
                    'allow_unavailable' => true,
                ]);
            } catch (\Throwable) {
                return false;
            }
            $link = $selected['context_links'][0] ?? null;
            // Historical snapshots keep their original, conservative contract;
            // never reinterpret old hashes or restore already purged content.
            $versionKey = match ($dependency['version_scheme'] ?? 'legacy') {
                'content-v1' => 'context_version', 'legacy' => 'version', default => null,
            };
            if (! $link || ! $versionKey || (string) $link[$versionKey] !== (string) $dependency['version']) {
                return false;
            }
        }

        return true;
    }

    private function dependency(array $link): array
    {
        $dependency = [
            'proposal_id' => (int) $link['proposal_id'],
            'source_type' => (string) $link['source_type'],
            'source_id' => (int) $link['source_id'],
            'version' => (string) $link['context_version'],
            'version_scheme' => 'content-v1',
        ];
        $dependency['revision'] = app(MidaEmailLifecycle::class)->revision($dependency['source_type'], $dependency['source_id']);

        return $dependency;
    }

    /** @return array{0:Carbon,1:Carbon} */
    private function period(array $args, User $user): array
    {
        $mode = $args['period'] ?? 'recent';
        if (! in_array($mode, ['recent', 'today', 'yesterday', 'since_last_visit', 'explicit'], true)) {
            throw ValidationException::withMessages(['email_context' => 'Indica um período válido.']);
        }
        if ($mode !== 'recent' && $mode !== 'explicit' && (isset($args['from']) || isset($args['to']))) {
            throw ValidationException::withMessages(['email_context' => 'Escolhe um dia ou um intervalo explícito.']);
        }
        if ($mode === 'explicit' && (! isset($args['from']) || ! isset($args['to']))) {
            throw ValidationException::withMessages(['email_context' => 'Indica o início e o fim do período.']);
        }
        $now = Carbon::now(config('app.timezone'));
        if ($mode === 'today' || $mode === 'yesterday') {
            $start = $now->copy()->startOfDay();
            if ($mode === 'yesterday') {
                $args['to'] = $start->copy()->subSecond();
                $start->subDay();
            } else {
                $args['to'] = $now;
            }
            // Local source timestamps have second precision and the lower bound is exclusive.
            $args['from'] = $start->subSecond();
        } elseif ($mode === 'since_last_visit') {
            $visit = DB::selectOne("SET STATEMENT time_zone = '+00:00' FOR SELECT visited_at FROM email_mailbox_visits WHERE user_id = ?", [$user->id], false)?->visited_at;
            if (! $visit) {
                throw ValidationException::withMessages(['email_context' => 'Não existe uma última visita registada. Indica um dia ou um período.']);
            }
            // The mailbox writer stores UTC, not Lisbon wall time. Convert the
            // instant before querying sources whose timestamps use local time.
            $args['from'] = Carbon::parse($visit, 'UTC')->setTimezone(config('app.timezone'));
            $args['to'] = $now;
        }
        $to = $this->date($args['to'] ?? Carbon::now(config('app.timezone')));
        $from = $this->date($args['from'] ?? $to->copy()->subDays(30));
        // LF-101146: the default «last 30 days» start is not the user's choice, so
        // it never lands in the repeated autumn hour (which bounds() refuses): move
        // it to the second before that hour, so the window still covers every
        // email of the 30 days. A start or end the user gave is checked as before.
        if (! isset($args['from']) && ($hour = EmailSummarySources::repeatedHour($from)) !== null) {
            $from = Carbon::createFromTimestamp($hour[0] - 1, config('app.timezone'));
        }
        $now = Carbon::now(config('app.timezone'));
        if ($from->gte($to) || $to->gt($now) || $from->lt($to->copy()->subDays(90)) || $from->diffInSeconds($to) > 90 * 86400) {
            throw ValidationException::withMessages(['email_context' => 'O período deve ter no máximo 90 dias e não pode estar no futuro.']);
        }

        return [$from, $to];
    }

    private function date(mixed $value): Carbon
    {
        if (! is_string($value) && ! $value instanceof Carbon) {
            throw ValidationException::withMessages(['email_context' => 'Data inválida.']);
        }
        if (is_string($value) && ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})$/', $value)) {
            throw ValidationException::withMessages(['email_context' => 'Data inválida.']);
        }
        try {
            $date = Carbon::parse($value, config('app.timezone'));
            if (is_string($value) && substr($value, 0, 16) !== $date->format('Y-m-d\TH:i')) {
                throw new \InvalidArgumentException('Invalid calendar date.');
            }

            return $date;
        } catch (\Throwable) {
            throw ValidationException::withMessages(['email_context' => 'Data inválida.']);
        }
    }
}
