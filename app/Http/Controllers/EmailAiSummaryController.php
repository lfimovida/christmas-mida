<?php

namespace App\Http\Controllers;

use App\Models\EmailAiSummary;
use App\Services\ProcessEmail\EmailAiSummarizer;
use App\Services\ProcessEmail\EmailSummarySources;
use App\Support\ProcessEmailAccess;
use App\Support\ReleaseClientEarly;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmailAiSummaryController extends Controller
{
    // LF-1551 — a caixa inteira dela (ligados ou não); a opção «só ligados» é o resumo antigo.
    public const AI_NOTICE = 'A IA resume os emails da tua caixa (ligados ou não a processos; o texto dos emails sem processo é lido do servidor de email no momento) ou, com a opção «Só emails ligados a processos», os emails de processos autorizados e as prévias elegíveis de envios da plataforma. O resumo é privado e pode conter erros; confirma a informação nos emails originais.';

    private function assertCanUseMailbox(Request $request): void
    {
        abort_unless(ProcessEmailAccess::canUseMailbox($request->user()), 404);
    }

    public function store(Request $request, EmailAiSummarizer $summarizer)
    {
        $this->assertCanUseMailbox($request);
        \App\Services\MockModeService::ensureNotMockMode();
        $data = $request->validate([
            'type' => 'required|in:single_email,period',
            'source_type' => 'required_if:type,single_email|in:process_email,proposal_email_log',
            'source_id' => 'required_if:type,single_email|integer|min:1',
            'from' => 'required_if:type,period|date',
            'to' => 'required_if:type,period|date|after:from',
            'scope' => 'sometimes|in:'.EmailSummarySources::SCOPE_MAILBOX.','.EmailSummarySources::SCOPE_LINKED,
            'regenerate' => 'sometimes|boolean',
        ]);
        $criteria = ['type' => $data['type']];
        if ($data['type'] === 'single_email') {
            $criteria += ['source_type' => $data['source_type'], 'source_id' => (int) $data['source_id']];
        } else {
            // LF-1551 — por omissão, a caixa dela toda; «linked» mantém o resumo antigo.
            $criteria['scope'] = $data['scope'] ?? EmailSummarySources::SCOPE_MAILBOX;
            foreach (['from', 'to'] as $field) {
                // Offsets are mandatory: explicit intervals must be unambiguous around DST.
                if (! preg_match('/(?:Z|[+-]\d{2}:\d{2})$/', $data[$field])) {
                    throw ValidationException::withMessages(['summary' => 'Indica as datas com o respetivo fuso horário.']);
                }
                $criteria[$field] = Carbon::parse($data[$field])->setTimezone(config('app.timezone'))->toIso8601String();
            }
            if (Carbon::parse($criteria['to'])->gt(now()->addMinute())) {
                throw ValidationException::withMessages(['summary' => 'A data de fim não pode ser posterior à data atual.']);
            }
        }
        $row = $summarizer->request($request->user(), $criteria, $request->boolean('regenerate'));
        $payload = $summarizer->payload($row, $request->user());
        if ($row->status === 'pending') {
            $id = $row->id;
            $generation = $row->generation;
            ReleaseClientEarly::afterResponse(static fn () => app(EmailAiSummarizer::class)->generate($id, $generation));
        }

        return response()->json($payload, $row->status === 'pending' ? 202 : 200);
    }

    public function show(Request $request, EmailAiSummarizer $summarizer, int $summaryId)
    {
        abort_unless(ProcessEmailAccess::canUseMailbox($request->user()), 404);

        return response()->json($summarizer->payload(EmailAiSummary::findOrFail($summaryId), $request->user()));
    }

    /** Capture the previous visit BEFORE advancing it, serialised per user. */
    public static function visit(int $userId, mixed $snapshot = null): array
    {
        if ($snapshot !== null) {
            abort_unless(is_string($snapshot) && strlen($snapshot) <= 2048, 404);
            try {
                $saved = json_decode(Crypt::decryptString($snapshot), true, flags: JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                abort(404);
            }
            abort_unless(($saved['user_id'] ?? null) === $userId, 404);

            if (DB::table('email_mailbox_visits')->where('user_id', $userId)->exists()) {
                return $saved['period'] + ['snapshot' => $snapshot];
            }
            // Account cleanup invalidates the old interval, not the inbox.
            // Start a fresh visit without reusing any removed marker's period.
        }
        $period = DB::transaction(function () use ($userId) {
            DB::table('email_mailbox_visits')->insertOrIgnore(['user_id' => $userId, 'visited_at' => null]);
            // MariaDB scopes UTC to each statement, including retries, without changing the shared session.
            $previous = DB::selectOne("SET STATEMENT time_zone = '+00:00' FOR SELECT visited_at FROM email_mailbox_visits WHERE user_id = ? FOR UPDATE", [$userId], false);
            // Store instants in UTC: Lisbon's repeated autumn hour is ambiguous.
            $to = now('UTC')->startOfSecond();
            DB::update("SET STATEMENT time_zone = '+00:00' FOR UPDATE email_mailbox_visits SET visited_at = ? WHERE user_id = ?", [$to, $userId]);

            return ['from' => $previous->visited_at ? Carbon::parse($previous->visited_at, 'UTC')->setTimezone(config('app.timezone'))->toIso8601String() : null,
                'to' => $to->setTimezone(config('app.timezone'))->toIso8601String(), 'first_visit' => $previous->visited_at === null];
        });

        return $period + ['snapshot' => Crypt::encryptString(json_encode(['user_id' => $userId, 'period' => $period], JSON_THROW_ON_ERROR))];
    }
}
