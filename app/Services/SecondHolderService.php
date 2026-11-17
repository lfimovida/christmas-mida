<?php

namespace App\Services;

use App\Models\AccountHolder;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use App\Services\DocumentStorageService;
use App\Services\Mida\MidaFragmentStore;
use App\Support\ProcessNotificationLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Adding a 2.º titular to a credit process that is already running (LF-100084).
 *
 * A second titular is not a new field: he brings his own RGPD consent, his own
 * per-holder document categories, and he lands on a process whose 1st titular
 * may already have signed the RGPD and had documents approved. So the process
 * has to go back for HIM without undoing anything that was done for the other.
 *
 * The rule this implements — see the PR body, the team can veto it:
 *
 *  1. The new titular gets his own RGPD consent request immediately. The 1st
 *     titular is never asked to sign again.
 *  2. The PROCESS stage rewinds to "RGPD enviado", because that is genuinely
 *     the earliest step still pending on it. Where it came from is recorded in
 *     ProposalStatusHistory and shown on the detail page.
 *  3. `docs_approved_at` is cleared when it was set: the documentation is no
 *     longer complete, so "Documentos Aprovados" stopped being true the moment
 *     a titular with no documents joined.
 *  4. NOTHING else is undone. `docs_submitted_at`, the upload token, every
 *     uploaded file and every per-document verdict (approved ones included)
 *     stay exactly as they were — the 1st titular never re-uploads or
 *     re-validates anything, which is the whole point of LF-298's
 *     "recomposição sem apagar".
 *  5. When the new titular signs, the ordinary RGPD→documentos machinery takes
 *     over: RgpdConsentController::accept() sees every consent signed on a
 *     process at "RGPD enviado" and re-dispatches the documents request with
 *     the updated list. That re-stamps `docs_request_sent_at`, so the 30-day
 *     documentation window restarts from the date the new titular's documents
 *     were actually asked for.
 */
class SecondHolderService
{
    /**
     * Stages that refuse a new titular.
     *
     * The feature request said "em qualquer etapa antes da escritura", but the
     * bank stages cannot survive a rewind: a scheduled bank send keeps firing
     * on a process moved back to "RGPD enviado" while the card that would
     * cancel it disappears from the detail page (it only renders from
     * "Simulação banco" on), and that same disappearance also hides "Outros
     * Documentos" — which the 19/08 decision says must be available through
     * the whole process — and an already-filled Mapa de Simulações.
     *
     * Underneath that is a business reason: from "Simulação banco" on, the
     * analysis the banks are working from describes ONE titular. A second one
     * does not amend it, it invalidates it. So the cut-off is the end of the
     * documentation phase; past it the process has to be redone rather than
     * rewound, and the endpoint says so instead of silently mangling it.
     */
    public const BLOCKED_STAGES = [
        'Simulação banco',
        'Simulação de Bancos Enviada',
        'Banco Selecionado',
        'Crédito Aprovado',
        'Escrituras Agendada',
        'Escriturado',
        'Cancelado',
        'Descontinuado',
        'Recusado RGPD',
    ];

    /**
     * Of those, the ones that are closed rather than merely too far along.
     * They earn a different message: "já está fechado" and "já foi para os
     * bancos" call for different next moves from the gestor(a).
     */
    private const CLOSED_STAGES = ['Escriturado', 'Cancelado', 'Descontinuado', 'Recusado RGPD'];

    /**
     * A credit process carries at most two titulares — the creation form, the
     * documents panel, the public upload page and the simulation map are all
     * built around 1º/2º. Adding a third is a much larger change than this.
     */
    public const MAX_HOLDERS = 2;

    /**
     * How many titulares this process may carry. A company process (LF-1494)
     * holds its managing partners, as many as the company has: its documents
     * are paused, so the 1º/2º-only surfaces above never come into play.
     */
    public static function maxHoldersFor(FundingProposal $details): ?int
    {
        return \App\Support\FinancingType::isCompany($details->financing_type) ? null : self::MAX_HOLDERS;
    }

    /**
     * Add a titular to a running process, dispatch his RGPD request and rewind
     * the process to the step he still owes.
     *
     * Returns ['holder' => AccountHolder, 'email_sent' => bool,
     * 'rewound_from' => ?string] — `rewound_from` is the stage the process left,
     * or null when it was already inside the RGPD phase.
     *
     * @throws ValidationException when the process cannot take another titular.
     */
    public static function add(Proposal $proposal, array $data, User $actor): array
    {
        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;

        if (!$details instanceof FundingProposal) {
            throw ValidationException::withMessages([
                'titular' => 'Só é possível adicionar um titular a um processo de crédito.',
            ]);
        }

        if (in_array($proposal->stage, self::CLOSED_STAGES, true)) {
            throw ValidationException::withMessages([
                'titular' => 'Este processo já está fechado (' . $proposal->stage . '). Não é possível adicionar um titular.',
            ]);
        }

        if (in_array($proposal->stage, self::BLOCKED_STAGES, true)) {
            throw ValidationException::withMessages([
                'titular' => 'O processo já está na fase de bancos (' . $proposal->stage . '). A análise enviada aos bancos'
                    . ' é de um só titular, por isso acrescentar outro agora invalidaria-a. Fala com a Super Gestora de'
                    . ' Crédito para decidir se o processo é refeito.',
            ]);
        }

        $oldStage = $proposal->stage;
        // Inside the RGPD phase there is nothing to rewind — the process is
        // already waiting on signatures, the new titular just joins the queue.
        $needsRewind = !in_array($oldStage, ['Novo', 'RGPD enviado'], true);

        $holder = DB::transaction(function () use ($proposal, $details, $data, $actor, $oldStage, $needsRewind) {
            // A linha do PROCESSO primeiro, sempre: o RgpdConsentWithdrawalService
            // bloqueia-a à entrada da retirada e só depois mexe nos titulares.
            // Esta transação fazia o contrário (titulares primeiro, processo no
            // fim) — dois bloqueios sobre as mesmas duas tabelas em ordem oposta,
            // que é um ciclo de deadlock: o InnoDB desfaz uma das transações, e
            // se a vítima fosse a retirada o apagamento do titular falhava
            // (revisão de 11/09).
            $lockedStage = Proposal::whereKey($proposal->id)->lockForUpdate()->value('stage');

            // A etapa lida no início do pedido pode já não ser a de agora: uma
            // retirada de consentimento que acabou enquanto esperávamos pelo
            // bloqueio deixou o processo expurgado em «Recusado RGPD». Escrever
            // aqui os dados de um titular novo, repor «RGPD enviado» e mandar-lhe
            // o pedido de RGPD ressuscitava o processo (revisão do #309, 28/09).
            if (in_array($lockedStage, self::CLOSED_STAGES, true)) {
                throw ValidationException::withMessages([
                    'titular' => 'Este processo já está fechado (' . $lockedStage . '). Não é possível adicionar um titular.',
                ]);
            }

            // Re-check under a row lock: the count above is advisory, and two
            // gestoras clicking at the same moment would otherwise both pass it
            // and leave the process with three titulares — a state no other
            // part of the app (1º/2º everywhere) can render.
            $existing = $details->accountHolders()->lockForUpdate()->get();

            $max = self::maxHoldersFor($details);
            if ($max !== null && $existing->count() >= $max) {
                throw ValidationException::withMessages([
                    'titular' => 'Este processo já tem dois titulares.',
                ]);
            }

            // The same person twice is never intended and would double every
            // per-holder document slot for him.
            $duplicate = $existing->first(function ($other) use ($data) {
                if (strcasecmp(trim((string) $other->email), trim((string) $data['email'])) === 0) {
                    return true;
                }

                $nif = trim((string) ($data['nif'] ?? ''));

                return $nif !== '' && trim((string) $other->nif) === $nif;
            });

            if ($duplicate) {
                throw ValidationException::withMessages([
                    'titular' => \App\Support\FinancingType::isCompany($details->financing_type)
                        ? 'Estes dados já são do sócio-gerente ' . $duplicate->name
                            . ' neste processo. Cada sócio-gerente tem de ter email e NIF próprios.'
                        : 'Estes dados já são do titular ' . $duplicate->name
                            . ' neste processo. O 2.º titular tem de ser outra pessoa, com email e NIF próprios.',
                ]);
            }

            // AccountHolder guards mass assignment (no $fillable), so the FK and
            // the tracking columns are written explicitly.
            $holder = (new AccountHolder())->forceFill([
                'funding_proposal_id' => $details->id,
                'name'                => $data['name'],
                'email'               => $data['email'],
                'phone_number'        => $data['phone'],
                'birth_date'          => $data['birth_date'],
                'nif'                 => $data['nif'] ?? null,
                'first_holder'        => false,
                'added_at'            => now(),
                'added_by_user_id'    => $actor->id,
            ]);
            $holder->save();

            // The documentation can no longer be complete: the new titular's
            // per-holder slots are empty by definition. Everything the 1st
            // titular submitted — and every verdict already given on it —
            // is left untouched.
            $proposal->docs_approved_at = null;
            if ($needsRewind) {
                $proposal->stage = 'RGPD enviado';
            }
            $proposal->save();

            ProposalStatusHistory::create([
                'proposal_id'        => $proposal->id,
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id'            => $actor->id,
                'description'        => self::historyDescription($holder, $oldStage, $needsRewind),
            ]);

            return $holder;
        });

        // Outside the transaction: an email failure must not roll back the
        // titular. A consent with sent_at null surfaces on the detail page as
        // "Enviar novo pedido", the same as any other failed send.
        $emailSent = false;
        try {
            $consent = ProposalRgpdConsent::dispatchForHolder($proposal, $holder, $actor->id);
            $emailSent = $consent->sent_at !== null;
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch RGPD consent for the added titular', [
                'proposal_id' => $proposal->id,
                'holder_id'   => $holder->id,
                'error'       => $e->getMessage(),
            ]);
        }

        // A process still at "Novo" only claims "RGPD enviado" once a request
        // actually left the system — same convention as dispatchForProposal().
        if ($oldStage === 'Novo' && $emailSent) {
            $proposal->stage = 'RGPD enviado';
            $proposal->save();
        }

        // Tell the staff side the process moved back, through the same channel
        // every other stage change uses (respects the admin toggle).
        if ($needsRewind) {
            try {
                EmailNotificationService::send('funding_stage_changed', [
                    'old_stage'       => $oldStage,
                    'new_stage'       => 'RGPD enviado',
                    'proposal_id'     => $proposal->id,
                    'proposal_number' => $proposal->number,
                    'client_name'     => $details->accountHolders()->where('first_holder', true)->first()?->name,
                ], $proposal);
            } catch (\Throwable $e) {
                Log::warning('Failed to notify stage rewind after adding a titular', [
                    'proposal_id' => $proposal->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        return [
            'holder'       => $holder,
            'email_sent'   => $emailSent,
            'rewound_from' => $needsRewind ? $oldStage : null,
        ];
    }

    /**
     * LF-100487: the name and address of the titular leaving also sit in the
     * LF-1459 «email ao cliente» records, outside his own links: the
     * `recipients` JSON of the email, its «Emails enviados» log rows and the
     * failure rows. They get the withdrawal's placeholder; the rows, status,
     * sent_at and message_id stay (the send history survives, the person does not).
     * Runs before the holder is deleted, while his id and address are known.
     */
    private static function purgeClientEmailTraces(Proposal $proposal, AccountHolder $holder): void
    {
        $placeholder = RgpdConsentWithdrawalService::PURGED_PLACEHOLDER;

        $addresses = collect([$holder->email])
            ->merge(\App\Models\ProcessClientEmailLink::where('proposal_id', $proposal->id)
                ->where('account_holder_id', $holder->id)->pluck('recipient_email'))
            ->map(fn ($e) => mb_strtolower(trim((string) $e)))
            ->filter(fn ($e) => $e !== '' && $e !== mb_strtolower($placeholder))
            ->unique()->all();

        \App\Models\ProcessClientEmail::where('proposal_id', $proposal->id)->get()
            ->each(function ($email) use ($holder, $placeholder) {
                $recipients = $email->recipients;
                if (!is_array($recipients)) {
                    return;
                }
                $changed = false;
                foreach ($recipients as $i => $r) {
                    if (is_array($r) && (int) ($r['holder_id'] ?? 0) === (int) $holder->id) {
                        $recipients[$i]['email'] = $placeholder;
                        $recipients[$i]['name']  = $placeholder;
                        $changed = true;
                    }
                }
                if ($changed) {
                    $email->forceFill(['recipients' => $recipients])->saveQuietly();
                }
            });

        DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)
            ->whereIn('email_type_key', [ProcessClientEmailService::TYPE_KEY, \App\Models\ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE])
            ->orderBy('id')
            ->each(function ($row) use ($holder, $addresses, $placeholder) {
                if ($row->email_type_key === ProcessClientEmailService::TYPE_KEY) {
                    $hit = in_array(mb_strtolower(trim((string) $row->recipient_email)), $addresses, true);
                } else {
                    $ctx = json_decode((string) $row->context, true);
                    $hit = is_array($ctx) && (int) ($ctx['holder_id'] ?? 0) === (int) $holder->id;
                }
                if ($hit) {
                    DB::table('proposal_email_logs')->where('id', $row->id)->update([
                        'recipient_email' => $placeholder,
                        'recipient_name'  => $placeholder,
                        'updated_at'      => now(),
                    ]);
                }
            });
    }

    /**
     * LF-100488: o que sobra do 2.º titular depois do #553 — as linhas de
     * histórico que o código escreveu sobre ele e as linhas de
     * `proposal_email_logs` de TODOS os tipos que lhe foram endereçados (pedido
     * de consentimento RGPD, lembretes…). Recebem o placeholder da retirada; as
     * linhas, o estado, as datas e o message_id ficam.
     *
     * O histórico não guarda o holder_id, por isso só se tocam as linhas que o
     * código escreve com o nome dele, pelo modelo exacto: a da adição
     * («2.º titular adicionado: <nome> (<email>).») e as de resposta
     * («<nome> respondeu ao email «…», ProcessClientEmailReplyController). Nunca
     * se procura o nome solto no texto das outras linhas (o do 1.º titular, uma
     * palavra comum…): texto livre é trabalho da retirada de consentimento.
     * O email é trocado em qualquer linha mas só com fronteiras (ana@x.pt não
     * toca em joana@x.pt). Corre antes de $holder->delete().
     * LF-1628: also the portal robot's entry row, which names the holder whose
     * portal account it used («Robô dos portais: entrou … (titular <nome>) …»).
     * Seguimento: guardar account_holder_id em proposal_status_histories.
     */
    private static function purgeHistoryAndEmailLogs(Proposal $proposal, AccountHolder $holder): void
    {
        $placeholder = RgpdConsentWithdrawalService::PURGED_PLACEHOLDER;
        $name  = trim((string) $holder->name);
        $email = trim((string) $holder->email);

        $emailPattern = $email === ''
            ? null
            : '/(?<![\p{L}\p{N}._%+-])' . preg_quote($email, '/') . '(?![\p{L}\p{N}_-]|\.[\p{L}\p{N}])/iu';
        $scrubEmail = fn (?string $text) => $emailPattern === null || $text === null
            ? $text
            : preg_replace($emailPattern, $placeholder, $text);

        // Só nas linhas de log dele (endereçadas ao email dele): o nome por palavra inteira.
        $namePattern = mb_strlen($name) >= 2
            ? '/(?<![\p{L}\p{N}])' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/iu'
            : null;
        $scrubSubject = function (?string $text) use ($scrubEmail, $namePattern, $placeholder) {
            $text = $scrubEmail($text);

            return $namePattern === null || $text === null ? $text : preg_replace($namePattern, $placeholder, $text);
        };

        // Homónimo de outro titular do processo: o prefixo «<nome> respondeu»
        // não distingue quem foi, por isso essas linhas ficam (não se estraga o
        // histórico de quem continua).
        $homonym = $name === '' || AccountHolder::where('funding_proposal_id', $holder->funding_proposal_id)
            ->where('id', '!=', $holder->id)
            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
            ->exists();

        // LF-1494: a managing partner's add line opens with «Sócio-gerente
        // adicionado:» (historyDescription), not «2.º titular adicionado:».
        $addPrefixes = ['2.º titular adicionado: ', 'Sócio-gerente adicionado: '];
        $replyPrefix = $name !== '' ? $name . ' respondeu ao email «' : null;

        $scrubHistory = function (?string $text) use ($scrubEmail, $addPrefixes, $replyPrefix, $name, $email, $placeholder, $homonym) {
            if ($text === null) {
                return $text;
            }
            $addPrefix = null;
            if ($name !== '' && $email !== '') {
                foreach ($addPrefixes as $prefix) {
                    if (str_starts_with($text, $prefix . $name . ' (' . $email . ').')) {
                        $addPrefix = $prefix;
                        break;
                    }
                }
            }
            if ($addPrefix !== null) {
                $addLine = $addPrefix . $name . ' (' . $email . ').';
                $text = $addPrefix . $placeholder . ' (' . $placeholder . ').' . substr($text, strlen($addLine));
            } elseif (!$homonym && $replyPrefix !== null && str_starts_with($text, $replyPrefix)) {
                $text = $placeholder . substr($text, strlen($name));
            } elseif (!$homonym && $name !== '' && str_starts_with($text, \App\Services\PortalRobot\PortalRobotHistory::PREFIX . 'entrou ')) {
                // LF-1628: the robot's entry row names the holder whose portal account it used
                foreach ([' (titular ' . $name . ') às ', ' (titular ' . $name . '); '] as $who) {
                    $pos = strpos($text, $who);
                    if ($pos !== false) {
                        $text = substr($text, 0, $pos) . str_replace($name, $placeholder, $who) . substr($text, $pos + strlen($who));
                        break;
                    }
                }
            }

            return $scrubEmail($text);
        };

        ProposalStatusHistory::where('proposal_id', $proposal->id)->orderBy('id')->each(
            function ($history) use ($scrubHistory) {
                $clean = $scrubHistory($history->description);
                if ($clean !== null && $clean !== $history->description) {
                    DB::table('proposal_status_histories')->where('id', $history->id)->update([
                        'description' => $clean,
                        'updated_at'  => now(),
                    ]);
                }
            }
        );

        // #551: as notas dirigidas a ele deixam de apontar para um id que morre.
        \App\Models\ProcessNote::where('proposal_id', $proposal->id)
            ->where('recipient_holder_id', $holder->id)
            ->update(['recipient_holder_id' => null]);

        if ($email === '') {
            return;
        }

        DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)
            ->whereRaw('LOWER(TRIM(recipient_email)) = ?', [mb_strtolower($email)])
            ->orderBy('id')
            ->each(function ($row) use ($scrubSubject, $placeholder) {
                DB::table('proposal_email_logs')->where('id', $row->id)->update([
                    'recipient_email' => $placeholder,
                    'recipient_name'  => $placeholder,
                    'subject'         => $scrubSubject($row->subject),
                    'updated_at'      => now(),
                ]);
            });
    }

    /**
     * As chaves do `data` de um sino que guardam o nome de um cliente/titular
     * (client_name, holder_name, titular_name, second_holder_name,
     * recipient_name, clientName, name). As outras chaves acabadas em «name»
     * são da equipa ou de coisas (consultant_name, author_name, bank_name…).
     */
    private const CLIENT_NAME_KEY = '/^(name|.*(client|holder|titular|recipient).*name)$/i';

    /**
     * LF-100517: os sinos da equipa que o nomeiam. «RGPD assinado» guarda o
     * nome, o email, o NIF e o telefone dele (RgpdConsentController), o pedido
     * RGPD e os lembretes o nome e o email, «documentos submetidos» por resposta
     * assinada o nome (ProcessClientEmailReplyController), e qualquer outro tipo
     * pode trazê-lo no título. A retirada apaga TODOS os sinos do processo
     * (deleteStaffNotifications); aqui o processo continua, por isso saem só os
     * que o nomeiam e os do 1.º titular ficam.
     *
     * Um sino sai quando algum valor do seu JSON (título incluído) traz o email,
     * o NIF ou o telefone dele, quando um campo de cliente/titular
     * (CLIENT_NAME_KEY) é o nome dele, ou quando um texto traz o nome completo
     * dele por palavra inteira. Os campos de nome da equipa (consultant_name,
     * author_name…) nunca contam: um 2.º titular com o nome do consultor não
     * leva os sinos do processo. O que ele partilha com um titular que fica (o
     * email do casal, o telefone, um homónimo) não decide nada, e uma ocorrência
     * do nome dele só não conta quando está toda dentro do nome de quem fica —
     * «Maria Santos» não apanha «Ana Maria Santos», mas «Pedro João Silva»
     * apanha-se mesmo com um «João Silva» no processo.
     *
     * Aceite (LF-100517, revisão B LOW-1): sem acentos («Joao») ou só o primeiro
     * nome não é reconhecido.
     */
    private static function deleteHolderNotifications(Proposal $proposal, AccountHolder $holder): void
    {
        $consents = ProposalRgpdConsent::where('proposal_id', $proposal->id)->get(['account_holder_id', 'client_name', 'client_email', 'client_nif', 'client_phone']);
        $others = AccountHolder::where('funding_proposal_id', $holder->funding_proposal_id)
            ->where('id', '!=', $holder->id)
            ->get(['id', 'name', 'email', 'nif', 'phone_number']);

        $mine = $consents->where('account_holder_id', $holder->id);
        $theirs = $consents->where('account_holder_id', '!=', $holder->id);

        $norm = fn ($v) => mb_strtolower(trim((string) $v));
        $digits = fn ($v) => substr(preg_replace('/\D/', '', (string) $v), -9);
        // O marcador de expurgo não é de ninguém: um titular já anonimizado não apaga nada por ele.
        $purged = $norm(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER);
        $set = fn (iterable $values, callable $f, int $min) => collect($values)
            ->map($f)->filter(fn ($v) => mb_strlen($v) >= $min && $v !== $purged)->unique()->values();

        $otherNames  = $set($others->pluck('name')->merge($theirs->pluck('client_name')), $norm, 2);
        $otherEmails = $set($others->pluck('email')->merge($theirs->pluck('client_email')), $norm, 3);
        $otherNums   = $set($others->pluck('nif')->merge($others->pluck('phone_number'))
            ->merge($theirs->pluck('client_nif'))->merge($theirs->pluck('client_phone')), $digits, 9);

        $names  = $set([$holder->name, ...$mine->pluck('client_name')], $norm, 2)->diff($otherNames)->values();
        $emails = $set([$holder->email, ...$mine->pluck('client_email')], $norm, 3)->diff($otherEmails)->values();
        $nums   = $set([$holder->nif, $holder->phone_number, ...$mine->pluck('client_nif'), ...$mine->pluck('client_phone')], $digits, 9)
            ->diff($otherNums)->values();

        if ($names->isEmpty() && $emails->isEmpty() && $nums->isEmpty()) {
            return;
        }

        $word = fn (string $needle) => '/(?<![\p{L}\p{N}])' . preg_quote($needle, '/') . '(?![\p{L}\p{N}])/iu';
        $otherNamePatterns = $otherNames->map($word)->all();

        // No meio de um texto, só o nome completo (duas palavras ou mais): um
        // «Sá» ou um «Banco» sozinhos apanhariam sinos de outra coisa. Como
        // valor inteiro de um campo de cliente, qualquer nome.
        $namePatterns  = $names->filter(fn ($n) => str_contains($n, ' '))->map($word)->all();
        $exactNames    = $names->flip()->all();
        $emailPatterns = $emails->map(fn ($e) => '/(?<![\p{L}\p{N}._%+-])' . preg_quote($e, '/') . '(?![\p{L}\p{N}_-]|\.[\p{L}\p{N}])/iu')->all();
        $numbers       = $nums->flip()->all();

        // Uma ocorrência do nome dele que não esteja toda dentro do nome de um
        // titular que fica.
        $mentionsHim = function (string $text) use ($namePatterns, $otherNamePatterns): bool {
            $theirs = [];
            foreach ($otherNamePatterns as $pattern) {
                if (preg_match_all($pattern, $text, $m, PREG_OFFSET_CAPTURE)) {
                    foreach ($m[0] as [$hit, $at]) {
                        $theirs[] = [$at, $at + strlen($hit)];
                    }
                }
            }
            foreach ($namePatterns as $pattern) {
                if (! preg_match_all($pattern, $text, $m, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                foreach ($m[0] as [$hit, $at]) {
                    $end = $at + strlen($hit);
                    $inside = false;
                    foreach ($theirs as [$from, $to]) {
                        if ($from <= $at && $end <= $to) {
                            $inside = true;
                            break;
                        }
                    }
                    if (! $inside) {
                        return true;
                    }
                }
            }

            return false;
        };

        $namesHim = function (string $key, string $value) use ($exactNames, $emailPatterns, $numbers, $mentionsHim, $digits, $norm): bool {
            foreach ($emailPatterns as $pattern) {
                if (preg_match($pattern, $value)) {
                    return true;
                }
            }
            // Um NIF ou um telefone é um valor só de algarismos (com espaços, +, -).
            if (preg_match('/^[\d\s+().\-]+$/', $value) && isset($numbers[$digits($value)])) {
                return true;
            }
            if (preg_match(self::CLIENT_NAME_KEY, $key)) {
                return isset($exactNames[$norm($value)]) || $mentionsHim($value);
            }
            // O nome de alguém da equipa: nunca é o titular, mesmo homónimo.
            if (preg_match('/name$/i', $key)) {
                return false;
            }

            return $mentionsHim($value);
        };

        $doomed = [];
        ProcessNotificationLinks::whereLinkedTo(DB::table('notifications'), [$proposal->id])
            ->select(['id', 'data'])
            ->orderBy('id')
            ->each(function ($row) use ($namesHim, &$doomed) {
                $data = json_decode((string) $row->data, true);
                if (! is_array($data)) {
                    return;
                }
                $hit = false;
                array_walk_recursive($data, function ($value, $key) use ($namesHim, &$hit) {
                    if (! $hit && is_scalar($value) && ! is_bool($value)) {
                        $hit = $namesHim((string) $key, (string) $value);
                    }
                });
                if ($hit) {
                    $doomed[] = $row->id;
                }
            });

        foreach (array_chunk($doomed, 500) as $batch) {
            DB::table('notifications')->whereIn('id', $batch)->delete();
        }
    }

    /**
     * Remove a titular who was added to a running process, and put the process
     * back where it was.
     *
     * The way out of the two dead ends the addition can create: the added
     * titular refuses the RGPD (his consent is parked, and the consent gate
     * then holds the process forever), or he simply never signs. Only a
     * titular carrying `added_at` can be removed — the titulares registered
     * with the process are load-bearing and removing one would destroy it.
     *
     * His documents and consents go with him: he never consented, or withdrew
     * consent, so keeping his data would be the thing the RGPD gate exists to
     * prevent. Nothing belonging to the remaining titular(es) is touched.
     *
     * Returns ['holder_name' => string, 'restored_to' => ?string].
     *
     * @throws ValidationException when this titular may not be removed.
     */
    public static function remove(Proposal $proposal, AccountHolder $holder, User $actor): array
    {
        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;

        if (!$details instanceof FundingProposal || (int) $holder->funding_proposal_id !== (int) $details->id) {
            throw ValidationException::withMessages([
                'titular' => 'Este titular não pertence a este processo.',
            ]);
        }

        if (!$holder->wasAddedMidProcess()) {
            throw ValidationException::withMessages([
                'titular' => 'Só é possível remover um titular que tenha sido acrescentado a meio do processo.'
                    . ' Os titulares com que o processo foi criado não podem ser removidos.',
            ]);
        }

        $holderName = $holder->name;

        // Where the process should land once he is gone: back at the step the
        // remaining titular(es) had actually reached. Computed before the
        // deletion so the consents of the titular leaving don't count.
        $restoredTo = null;

        $store = app(MidaFragmentStore::class);
        $store->invalidateProcess($proposal, function () use ($proposal, $holder, $actor, &$restoredTo): void {
            DB::transaction(function () use ($proposal, $holder, $actor, &$restoredTo): void {
                // A linha do PROCESSO primeiro, sempre: o RgpdConsentWithdrawalService
                // bloqueia-a à entrada da retirada e só depois mexe nos titulares.
                // Esta transação fazia o contrário (titulares primeiro, processo no
                // fim) — dois bloqueios sobre as mesmas duas tabelas em ordem oposta,
                // que é um ciclo de deadlock: o InnoDB desfaz uma das transações, e
                // se a vítima fosse a retirada o apagamento do titular falhava
                // (revisão de 11/09).
                // Relida debaixo do bloqueio: o stageAfterRemoval() e a reposição da
                // etapa decidem sobre ESTE estado, não sobre o do início do pedido.
                // (setRawAttributes e não refresh(): o proposalDetails é uma relação
                // posta à mão, que o refresh() não sabe recarregar.)
                $proposal->setRawAttributes(Proposal::whereKey($proposal->id)->lockForUpdate()->first()->getAttributes(), true);

                foreach (Document::where('account_holder_id', $holder->id)->get() as $document) {
                    // LF-100724 — um disco que recusa apagar devolve false. Seguir
                    // em frente apagava o titular e deixava a linha do documento
                    // sem processo nem titular: nenhum purge a voltava a encontrar.
                    if (! DocumentStorageService::deleteDocument($document)) {
                        throw ValidationException::withMessages([
                            'titular' => 'Não foi possível apagar um ficheiro deste titular, por isso não foi removido. Tente novamente; se voltar a acontecer, contacte o suporte.',
                        ]);
                    }
                }

                // LF-100517: before deleting consent, where the holder's
                // submitted NIF and phone may still be needed for matching.
                self::deleteHolderNotifications($proposal, $holder);

                ProposalRgpdConsent::where('proposal_id', $proposal->id)
                    ->where('account_holder_id', $holder->id)
                    ->delete();

                self::anonymiseWhatsAppMessages($proposal, $holder);

                self::purgeClientEmailTraces($proposal, $holder);

                // LF-100488: o resto do rasto dele neste processo — as linhas de
                // histórico que o nomeiam e os logs de email de qualquer tipo
                // que lhe foram endereçados.
                self::purgeHistoryAndEmailLogs($proposal, $holder);

                // LF-1459: os links «Responder com o documento assinado» deste
                // titular morrem com ele — sem titular, o que ali entrasse não
                // teria dono. Só se fecham; o registo do envio fica.
                \App\Models\ProcessClientEmailLink::where('proposal_id', $proposal->id)
                    ->where('account_holder_id', $holder->id)
                    ->update([
                        'token'           => null,
                        'recipient_email' => RgpdConsentWithdrawalService::PURGED_PLACEHOLDER,
                        'recipient_name'  => RgpdConsentWithdrawalService::PURGED_PLACEHOLDER,
                        'closed_at'       => DB::raw('COALESCE(closed_at, NOW())'),
                        'updated_at'      => now(),
                    ]);

                $holder->delete();

                // Um processo fechado (ex.: expurgado por retirada) fica fechado:
                // remover o titular acrescentado apaga os dados dele, mas nunca
                // tira o processo de «Recusado RGPD».
                $restoredTo = in_array($proposal->stage, self::CLOSED_STAGES, true)
                    ? null
                    : self::stageAfterRemoval($proposal);
                if ($restoredTo !== null && $restoredTo !== $proposal->stage) {
                    $proposal->stage = $restoredTo;
                    $proposal->save();
                } else {
                    $restoredTo = null;
                }

                ProposalStatusHistory::create([
                    'proposal_id'        => $proposal->id,
                    'proposal_status_id' => $proposal->proposal_status_id,
                    'user_id'            => $actor->id,
                    'description'        => 'Titular acrescentado removido. Os documentos e o consentimento RGPD dele foram apagados.'
                        . ($restoredTo ? ' Processo reposto em «' . $restoredTo . '».' : ''),
                ]);
            });
        }, $holder);

        return ['holder_name' => $holderName, 'restored_to' => $restoredTo];
    }

    /**
     * Where a process belongs once the added titular is gone: the documentation
     * step the remaining titular(es) had actually reached. Returns null when
     * there is nothing to restore (RGPD still pending for someone, or the
     * process never got as far as a documents request).
     */
    private static function stageAfterRemoval(Proposal $proposal): ?string
    {
        if ($proposal->pendingRgpdHolderNames() !== []) {
            return null;
        }

        if (empty($proposal->docs_request_token)) {
            return null;
        }

        // docs_approved_at was cleared when the titular was added, and it is
        // deliberately NOT restored: the gestor(a) closes the validation cycle
        // again herself, which is one click and leaves an audit entry.
        return $proposal->docs_submitted_at !== null
            ? 'Documentos em validação'
            : 'Documentos requisitados';
    }

    /**
     * The audit line. Says who joined and, when the process moved back, exactly
     * what was and was not undone — that sentence is what the gestor(a) reads
     * months later to understand why an approved process was at "RGPD enviado".
     */
    private static function historyDescription(AccountHolder $holder, string $oldStage, bool $rewound): string
    {
        $isCompany = \App\Support\FinancingType::isCompany($holder->fundingProposal?->financing_type);
        $base = $isCompany
            ? 'Sócio-gerente adicionado: ' . $holder->name . ' (' . $holder->email . ').'
                . ' Pedido de RGPD enviado ao novo sócio-gerente.'
            : '2.º titular adicionado: ' . $holder->name . ' (' . $holder->email . ').'
                . ' Pedido de RGPD enviado ao novo titular.';

        if (!$rewound) {
            return $base;
        }

        return $base
            . ' Processo recuado de «' . $oldStage . '» para «RGPD enviado»'
            . ($isCompany ? '.' : ' — a documentação já submetida e as validações do 1.º titular mantêm-se.');
    }

    /**
     * Scrub the WhatsApp trail of the titular being removed (LF-152).
     *
     * whatsapp_messages.account_holder_id is nullOnDelete, so without this the
     * rows simply lost their owner and stayed in the process conversation —
     * carrying his phone number and whatever he had typed, on a process he is no
     * longer part of. The confirmation already promises the removal takes "os
     * documentos e o consentimento RGPD dele" with it; his messages belong in
     * that same sentence.
     *
     * Anonymised and not deleted, exactly like the RGPD withdrawal path does it
     * (RgpdConsentWithdrawalService::anonymiseWhatsAppMessages): the ledger is
     * also the record that we messaged somebody, and that record has to survive
     * the personal data inside it.
     *
     * Scoped to THIS holder's rows — the other titular's conversation on the
     * same process must not be touched.
     *
     * MUST run before $holder->delete(), or account_holder_id is already null
     * and there is nothing left to select on.
     */
    private static function anonymiseWhatsAppMessages(Proposal $proposal, AccountHolder $holder): void
    {
        $placeholder = RgpdConsentWithdrawalService::PURGED_PLACEHOLDER;

        // Os ficheiros dele na conversa (LF-100371) — o CC fotografado, os
        // recibos. Um a um e não a pasta: a do processo guarda também os do
        // titular que fica.
        WhatsAppMediaService::purgeFilesOfHolder((int) $holder->id);

        DB::table('whatsapp_messages')
            ->where('account_holder_id', $holder->id)
            ->update([
                'phone'      => $placeholder,
                'body'       => $placeholder,
                // LF-1465 — a transcrição de uma nota de voz dele.
                'transcription_status' => null,
                'transcription_attempt' => null,
                'transcription_started_at' => null,
                'transcription_error' => null,
                'transcription'  => null,
                'transcribed_at' => null,
                'updated_at' => now(),
            ]);

        // Messages held before the matcher could recognise him carry no
        // account_holder_id at all, so they are reached by number instead.
        $phone = \App\Support\PhoneNumber::toE164($holder->phone_number);
        if (! $phone) {
            return;
        }

        // A couple sharing one handset is ordinary, and the held messages from
        // that number are not necessarily his. If a titular who STAYS on the
        // process has the same number, the holding table is left alone: wiping
        // it would destroy the remaining client's messages to settle the other
        // one's removal.
        // Queried, not read off $proposal->proposalDetails->accountHolders:
        // Model::preventLazyLoading() is armed outside production, and that
        // relation is not guaranteed loaded on every caller of remove(). A
        // LazyLoadingViolationException here would abort the whole removal
        // transaction over a number comparison.
        $sharedWithRemaining = AccountHolder::where('funding_proposal_id', $holder->funding_proposal_id)
            ->where('id', '!=', $holder->id)
            ->get(['id', 'phone_number'])
            ->contains(fn ($h) => \App\Support\PhoneNumber::toE164($h->phone_number) === $phone);

        if ($sharedWithRemaining) {
            Log::info('WhatsApp held messages kept — the removed titular shared his number with one who stays', [
                'proposal_id' => $proposal->id,
                'holder_id'   => $holder->id,
            ]);

            return;
        }

        DB::table('whatsapp_unmatched_messages')
            ->where('phone', $phone)
            ->update([
                'phone'      => $placeholder,
                'body'       => $placeholder,
                'updated_at' => now(),
            ]);
    }
}
