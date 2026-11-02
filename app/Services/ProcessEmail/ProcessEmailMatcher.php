<?php

namespace App\Services\ProcessEmail;

use App\Models\BankContact;
use App\Models\ProcessEmail;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\User;
use App\Services\BankEmailCorrelation;
use App\Support\ProcessEmailAccess;

/**
 * Decide se um email da caixa de uma gestora é de um processo, e de qual.
 *
 * Duas portas, por esta ordem (decisão do André, 29/09):
 *
 *  1. Resposta a um email nosso: um Message-ID de In-Reply-To/References que
 *     está na nossa base — nas linhas que a plataforma escreveu ao enviar
 *     (proposal_email_logs.message_id, 24 caracteres aleatórios que ninguém
 *     adivinha) ou num email de processo já guardado. É a mais fiável porque
 *     ninguém a reescreve à mão. NUNCA se lê o id do processo de dentro do
 *     Message-ID (BankEmailCorrelation::proposalIdFromMessageId avisa porquê):
 *     só conta uma linha que existe.
 *  2. O token `[LF-n]` no assunto (BankEmailCorrelation::TOKEN_PATTERN, a
 *     mesma autoridade que o escreve).
 *
 * Qualquer das duas só vale se a DONA DA CAIXA gere esse processo
 * (ProcessEmailAccess::allows). Um assunto é texto que qualquer pessoa
 * escreve: sem esta verificação, «[LF-5001]» num email para a gestora A metia
 * o email no processo 5001 da gestora B. Um processo com o consentimento RGPD
 * retirado também não recebe nada.
 *
 * Tudo o que não casa fica sem processo: desde o LF-100454 é guardado na
 * caixa da dona (só ela o vê) até ela o ligar a um processo à mão.
 */
class ProcessEmailMatcher
{
    /** Webmail público: um domínio destes não identifica um banco. */
    private const PUBLIC_DOMAINS = [
        'gmail.com', 'googlemail.com', 'hotmail.com', 'hotmail.pt', 'outlook.com', 'outlook.pt',
        'live.com', 'live.com.pt', 'msn.com', 'yahoo.com', 'yahoo.com.br', 'icloud.com', 'me.com',
        'sapo.pt', 'clix.pt', 'netcabo.pt', 'mail.telepac.pt', 'aeiou.pt', 'iol.pt', 'gmx.com', 'gmx.net',
        'protonmail.com', 'proton.me', 'lfimovida.pt',
    ];

    /**
     * @param  array<string, string>  $headers  nome em minúsculas => valor (MimeParser::parseHeaderBlock)
     * `ours` diz se o id citado é de um email que SAIU de nós (uma linha que a
     * plataforma escreveu ao enviar, ou um email dela guardado como enviado).
     * Um id de um email RECEBIDO foi escolhido por quem o mandou: serve para
     * juntar a conversa ao processo, nunca para afirmar que um banco respondeu.
     *
     * @return array{proposal: Proposal, matched_by: string, log: ?ProposalEmailLog, ours: bool}|null
     */
    public function match(User $owner, array $headers): ?array
    {
        $references = array_values(array_unique(array_merge(
            MimeParser::messageIds($headers['in-reply-to'] ?? ''),
            array_reverse(MimeParser::messageIds($headers['references'] ?? ''))
        )));

        foreach ($this->replyCandidates($references) as [$proposalId, $log, $ours]) {
            $proposal = Proposal::find($proposalId);
            if ($this->usable($owner, $proposal)) {
                return ['proposal' => $proposal, 'matched_by' => ProcessEmail::MATCHED_BY_REPLY, 'log' => $log, 'ours' => $ours];
            }
        }

        $subject = MimeParser::decodeHeader($headers['subject'] ?? '');
        $proposal = $this->proposalForToken(BankEmailCorrelation::processReferenceFromSubject($subject));
        if ($this->usable($owner, $proposal)) {
            return ['proposal' => $proposal, 'matched_by' => ProcessEmail::MATCHED_BY_TOKEN, 'log' => null, 'ours' => false];
        }

        return null;
    }

    /**
     * LF-100454 (revisão A do #574) — um email que aponta para um processo
     * com o consentimento RGPD retirado, ou para um processo apagado, NÃO
     * entra de todo, nem como email da caixa sem processo: entrava com o
     * corpo e os anexos do cliente que pediu para ser esquecido, e voltava a
     * entrar depois de cada religação da caixa ou mudança de UIDVALIDITY (o
     * hash do Message-ID apagado já não o deduplica).
     *
     * Aponta para um processo quando:
     *  - responde a um email nosso (um id lf.<processo>.… do nosso domínio,
     *    ou um email guardado num processo) cujo processo foi retirado ou já
     *    não existe;
     *  - o assunto tem um token [LF-…] de um processo retirado (um número que
     *    não existe não recusa: fica como linha de índice, sem corpo).
     *
     * Para RECUSAR basta a forma do id (não é autenticação: o pior que um id
     * forjado faz é o email não entrar na cópia da caixa — continua no servidor
     * de email). Para LIGAR, o match() continua a exigir uma linha que existe.
     *
     * @param  array<string, string>  $headers
     */
    public function refusedForRgpd(array $headers): bool
    {
        $references = array_values(array_unique(array_merge(
            MimeParser::messageIds($headers['in-reply-to'] ?? ''),
            MimeParser::messageIds($headers['references'] ?? '')
        )));

        foreach ($references as $id) {
            $proposalId = BankEmailCorrelation::proposalIdFromMessageId($id);
            if ($proposalId !== null && self::goneOrWithdrawn(Proposal::whereKey($proposalId)->value('stage'), Proposal::whereKey($proposalId)->exists())) {
                return true;
            }
        }

        if ($references !== []) {
            $variants = [];
            foreach ($references as $id) {
                $variants[] = $id;
                $variants[] = '<' . $id . '>';
            }
            foreach (ProposalEmailLog::whereIn('message_id', $variants)->distinct()->pluck('proposal_id') as $proposalId) {
                if (self::goneOrWithdrawn(Proposal::whereKey($proposalId)->value('stage'), Proposal::whereKey($proposalId)->exists())) {
                    return true;
                }
            }
        }

        $hashes = array_values(array_filter(array_map(fn ($id) => ProcessEmail::hashMessageId($id), $references)));
        if ($hashes !== []) {
            $proposalIds = ProcessEmail::whereIn('message_id_hash', $hashes)->whereNotNull('proposal_id')->distinct()->pluck('proposal_id');
            foreach ($proposalIds as $proposalId) {
                $stage = Proposal::whereKey($proposalId)->value('stage');
                if (self::goneOrWithdrawn($stage, Proposal::whereKey($proposalId)->exists())) {
                    return true;
                }
            }
        }

        $reference = BankEmailCorrelation::processReferenceFromSubject(MimeParser::decodeHeader($headers['subject'] ?? ''));
        if ($reference !== null && $reference !== '') {
            $stages = preg_match('/^P(\d+)$/i', $reference, $m)
                ? Proposal::whereKey((int) $m[1])->pluck('stage')
                : Proposal::where('number', $reference)->pluck('stage');
            // Um número que não existe NÃO recusa (revisão A, ronda 2): um
            // «[LF-x]» escrito à mão por qualquer pessoa ficava fora da caixa.
            // O processo apagado apanha-se pelas respostas aos nossos ids.
            if ($stages->contains('Recusado RGPD')) {
                return true;
            }
        }

        return false;
    }

    private static function goneOrWithdrawn(?string $stage, bool $exists): bool
    {
        return ! $exists || $stage === 'Recusado RGPD';
    }

    private function usable(User $owner, ?Proposal $proposal): bool
    {
        return $proposal !== null
            && $proposal->stage !== 'Recusado RGPD'
            && ProcessEmailAccess::allows($owner, $proposal);
    }

    /**
     * Os processos a que os ids citados pertencem, pela ordem em que foram
     * citados (In-Reply-To primeiro, depois References do mais recente para o
     * mais antigo).
     *
     * @param  array<int, string>  $references
     * @return array<int, array{0: int, 1: ?ProposalEmailLog, 2: bool}>
     */
    private function replyCandidates(array $references): array
    {
        if ($references === []) {
            return [];
        }

        $variants = [];
        foreach ($references as $id) {
            $variants[] = $id;
            $variants[] = '<' . $id . '>';
        }
        $logs = ProposalEmailLog::whereIn('message_id', $variants)->get()
            ->keyBy(fn ($l) => strtolower(trim((string) $l->message_id, '<>')));

        $hashes = array_filter(array_map(fn ($id) => ProcessEmail::hashMessageId($id), $references));
        // Por hash, os que SAÍRAM primeiro (um id pode estar guardado nos dois
        // sentidos, em caixas diferentes).
        // Só os de um processo: um email da caixa sem processo (LF-100454)
        // não liga nada, e não pode esconder o mesmo id guardado num processo.
        $stored = ProcessEmail::whereIn('message_id_hash', $hashes)
            ->whereNotNull('proposal_id')
            ->orderByRaw("direction = 'out' ASC")
            ->orderBy('id')
            ->get(['proposal_id', 'message_id_hash', 'direction'])
            ->keyBy('message_id_hash');

        $out = [];
        foreach ($references as $id) {
            $key = strtolower($id);
            if ($log = $logs->get($key)) {
                $out[] = [(int) $log->proposal_id, $log, true];
            }
            if ($row = $stored->get(ProcessEmail::hashMessageId($id))) {
                $out[] = [(int) $row->proposal_id, null, $row->direction === ProcessEmail::DIRECTION_OUT];
            }
        }

        return $out;
    }

    /**
     * O processo que um token nomeia: o número, ou «P<id>» num processo ainda
     * sem número (BankEmailCorrelation::processReference). Um número repetido
     * (o índice único pode faltar — ver EnsureProcessNumberIndex) não casa com
     * nenhum: mais vale ficar fora do que cair no processo errado.
     */
    public function proposalForToken(?string $reference): ?Proposal
    {
        if ($reference === null || $reference === '') {
            return null;
        }

        if (preg_match('/^P(\d+)$/i', $reference, $m)) {
            $proposal = Proposal::where('business_sector_id', 2)->whereKey((int) $m[1])->first();

            return $proposal && trim((string) $proposal->number) === '' ? $proposal : null;
        }

        $matches = Proposal::where('business_sector_id', 2)->where('number', $reference)->limit(2)->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * O banco que escreveu, se o remetente é de um banco CONTACTADO neste
     * processo: o domínio do endereço tem de ser o do email para onde a
     * plataforma mandou os documentos a esse banco, ou o do contacto registado
     * do banco. Quando o email responde a um envio concreto, é esse banco que
     * se testa. Webmail público nunca identifica um banco.
     */
    public function bankFor(Proposal $proposal, ?string $fromEmail, ?ProposalEmailLog $repliedTo = null): ?string
    {
        $domain = self::domainOf($fromEmail);
        if ($domain === null || in_array($domain, self::PUBLIC_DOMAINS, true)) {
            return null;
        }

        // LF-100133: agrupado pelo nome ATUAL do banco — as linhas escritas
        // antes e depois de um banco ser renomeado no cadastro são o mesmo banco.
        $identity = \App\Support\BankIdentity::forProposal($proposal->id);
        $contacted = ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'documents_sent_to_bank')
            ->get()
            ->groupBy(fn ($l) => (string) $identity->currentName($l->recipient_name, $l->bank_contact_id));

        $repliedBank = $repliedTo
            ? $identity->currentName($repliedTo->recipient_name, $repliedTo->bank_contact_id)
            : null;
        if ($repliedBank !== null && ! $contacted->has($repliedBank)) {
            $repliedBank = null;
        }

        $matches = [];
        $layers = null;
        foreach ($contacted as $bankName => $rows) {
            $domains = $rows->pluck('recipient_email')->map(fn ($e) => self::domainOf($e))->filter()->all();
            $bankId = $identity->idFor((string) $bankName);
            $bank = $bankId !== null
                ? BankContact::find($bankId)
                : BankContact::where('bank_name', $bankName)->first();
            // LF-1102: the contact this process resolves (process > assigned
            // GC's default > company) and the company default, which is where
            // the bank's own replies have always matched.
            $layers ??= \App\Support\BankContactLayers::forProposal($proposal);
            foreach ([$bank?->email, $bank ? $layers->resolve($bank)['email'] : null] as $known) {
                if ($registered = self::domainOf($known)) {
                    $domains[] = $registered;
                }
            }
            if (in_array($domain, $domains, true)) {
                $matches[] = (string) $bankName;
            }
        }

        if ($repliedBank !== null && in_array($repliedBank, $matches, true)) {
            return $repliedBank;
        }

        // Dois bancos com o mesmo domínio (grupos bancários): não se adivinha.
        return count($matches) === 1 ? $matches[0] : null;
    }

    /** Webmail público (ou o nosso domínio): não identifica um banco. */
    public static function isPublicDomain(string $domain): bool
    {
        return in_array(mb_strtolower($domain), self::PUBLIC_DOMAINS, true);
    }

    public static function domainOf(?string $email): ?string
    {
        $email = mb_strtolower(trim((string) $email));
        $at = strrpos($email, '@');

        return $at === false ? null : (substr($email, $at + 1) ?: null);
    }
}
