<?php

namespace App\Services;

use App\Models\AccountHolder;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\RealEstateOffer;
use App\Models\RealEstateProcess;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Exceptions\RealEstateCreditHandoffException;

/**
 * «O trabalho passa para a Gestora de Crédito» — LF-100244 (Q7, Margarida 09/09).
 *
 * ## Ligar, não duplicar
 *
 * A análise de crédito já existe e tem dono: o módulo de Financiamentos. Este
 * serviço **abre lá um processo** — uma `proposals` do sector 2, com Gestora
 * atribuída pelas regras da LF-148 — e guarda o id no processo de imobiliário.
 * Não copia etapas, não copia documentos, não reimplementa nada. O ecrã do
 * imobiliário mostra o estado ao vivo e dá a porta; quem trabalha a análise
 * trabalha-a onde ela vive.
 *
 * ## É o mesmo caminho que a conversão de lead
 *
 * `LeadController::convertToProposal` é o precedente, e o aviso que ele deixa
 * escrito vale aqui na íntegra: quem cria uma proposta e salta o bloco de
 * pós-commit deixa o processo **invisível para a triagem das Gestoras** e
 * **sem RGPD**. Por isso os três passos vão todos: auditar a atribuição por
 * omissão, avisar a fila quando ficou por atribuir, e disparar o pedido de
 * consentimento (que é também o que faz a etapa passar a «RGPD enviado»).
 *
 * ## O cliente do crédito é o COMPRADOR
 *
 * Não o proprietário. Quem pede o crédito é quem compra, e é o nome e o
 * contacto da proposta aceite que vão para o titular. Sem proposta aceite não
 * há a quem abrir crédito, e o serviço recusa em vez de inventar um titular.
 */
class RealEstateCreditHandoff
{
    /**
     * Abre (ou reaproveita) o processo de crédito do comprador.
     *
     * Idempotente pelo mesmo desenho da conversão de lead: se o processo já
     * tem `credit_proposal_id`, devolve-a. Abrir um segundo processo para o
     * mesmo negócio seria duas análises para o mesmo comprador.
     *
     * @throws RealEstateCreditHandoffException quando falta o que é preciso para o abrir.
     */
    public static function open(
        RealEstateProcess $process,
        RealEstateOffer $offer,
        User $actor,
        ?float $requestedCapital = null
    ): Proposal {
        if ($process->credit_proposal_id && ($existing = $process->creditProposal)) {
            return $existing;
        }

        $buyerName = trim((string) $offer->buyer_name);

        if ($buyerName === '') {
            throw new RealEstateCreditHandoffException('A proposta não tem o nome do comprador — sem ele não se abre um processo de crédito.');
        }

        if (! $offer->buyer_email && ! $offer->buyer_phone) {
            throw new RealEstateCreditHandoffException('A proposta não tem email nem telefone do comprador. Preenche um contacto antes de entregar o processo à Gestora de Crédito.');
        }

        if (! $offer->isLive()) {
            throw new RealEstateCreditHandoffException('Só se abre a análise de crédito sobre uma proposta registada e em vigor.');
        }

        $consultant = $process->responsibleConsultant() ?: $actor;
        $capital = $requestedCapital !== null && $requestedCapital > 0
            ? $requestedCapital
            : (float) $offer->amount;

        $opened = DB::transaction(function () use ($process, $offer, $actor, $consultant, $buyerName, $capital) {
            // The row lock is what makes open() idempotent under concurrency: the
            // check at the top reads a model loaded before the click, so a double
            // click or two consultants at once both saw no credit process and each
            // opened one (two RGPD emails, the first process orphaned). Re-read
            // under the lock; the second request waits here and finds the first.
            $locked = RealEstateProcess::whereKey($process->id)->lockForUpdate()->first();

            if ($locked && $locked->credit_proposal_id && ($existing = Proposal::find($locked->credit_proposal_id))) {
                $process->setRawAttributes($locked->getAttributes(), true);

                return [$existing, false];
            }

            $status = ProposalStatus::where('business_sector_id', 2)
                ->where('slug', 'funding-pending-validation')
                ->first();

            if (! $status) {
                throw new RealEstateCreditHandoffException('Estado de proposta de financiamento não encontrado.');
            }

            $proposal = new Proposal();
            $proposal->business_sector_id = 2; // Financiamentos
            $proposal->creator_id = $consultant->id;
            $proposal->assigned_id = $consultant->id;
            // LF-148: a Gestora sai das regras que já existem (a própria, se o
            // responsável for uma; senão a Gestora por omissão do utilizador;
            // senão a fila «Por atribuir»). Não se inventa aqui uma regra nova.
            $proposal->credit_manager_id = ProcessAssignmentService::creditManagerOnCreate($consultant);
            $proposal->proposal_status_id = $status->id;
            $proposal->stage = 'Novo';
            // As prioridades do imobiliário têm quatro níveis e as do crédito
            // três: «Muito Alta» cai em «alta», que é o topo do outro lado.
            $proposal->priority = match ($process->priority) {
                'muito_alta', 'alta' => 'alta',
                'baixa' => 'baixa',
                default => 'media',
            };
            $proposal->pending_side = 'Cliente';
            $proposal->save();

            $proposal->proposalStatusHistory()->save(ProposalStatusHistory::make([
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id' => $actor->id,
                'description' => 'Processo criado a partir do processo de imobiliário ' . $process->number . '.',
            ]));

            $funding = new FundingProposal();
            $funding->requested_capital = $capital;
            $funding->loan_capital = $capital;
            $funding->acquisition_value = (float) $offer->amount;
            $funding->notes = 'Aquisição do imóvel do processo de imobiliário ' . $process->number
                . ($process->resolvedHouse()?->location ? ' (' . $process->resolvedHouse()->location . ')' : '')
                . '. Proposta de compra aceite: ' . number_format((float) $offer->amount, 2, ',', ' ') . ' EUR.';
            $proposal->proposalDetails()->save($funding);

            $holder = new AccountHolder();
            $holder->name = $buyerName;
            // account_holders.email/.phone_number são NOT NULL sem default e uma
            // proposta de compra é válida com só um dos dois (ver o guard acima):
            // o que falta entra como string vazia, como na conversão de lead.
            $holder->email = $offer->buyer_email ?? '';
            $holder->phone_number = $offer->buyer_phone ?? '';
            $holder->first_holder = true;
            $funding->accountHolders()->save($holder);

            $process->credit_mode = RealEstateProcess::CREDIT_MODE_INTERNAL;
            $process->credit_proposal_id = $proposal->id;
            $process->credit_offer_id = $offer->id;
            $process->credit_handoff_at = now();
            $process->credit_handoff_by = $actor->id;
            $process->save();

            return [$proposal, true];
        });

        [$proposal, $created] = $opened;

        if (! $created) {
            return $proposal;
        }

        // Pós-commit, tudo best-effort: o processo já está gravado e uma falha
        // de email não o pode perder. Mas nenhum destes passos é opcional em
        // termos de negócio — ver o cabeçalho.
        try {
            ProcessAssignmentService::recordDefaultGcAssignment($proposal, $buyerName);
        } catch (\Throwable $e) {
            Log::warning('Imobiliário → crédito: atribuição por omissão não auditada', [
                'proposal_id' => $proposal->id, 'error' => $e->getMessage(),
            ]);
        }

        if (! $proposal->credit_manager_id) {
            try {
                EmailNotificationService::send('gc_process_unassigned', [
                    'proposal_id' => $proposal->id,
                    'proposal_number' => $proposal->number,
                    'client_name' => $buyerName,
                    'submitted_by_name' => $actor->name,
                    'detail_url' => url("/processos/detalhe/{$proposal->detailKey()}"),
                ], $proposal->fresh(), null, $actor->id);
            } catch (\Throwable $e) {
                Log::warning('Imobiliário → crédito: aviso de processo por atribuir não saiu', [
                    'proposal_id' => $proposal->id, 'error' => $e->getMessage(),
                ]);
            }
        }

        try {
            ProposalRgpdConsent::dispatchForProposal($proposal);
        } catch (\Throwable $e) {
            Log::warning('Imobiliário → crédito: pedido de RGPD não disparado', [
                'proposal_id' => $proposal->id, 'error' => $e->getMessage(),
            ]);
        }

        return $proposal->fresh();
    }

    /**
     * O retrato ao vivo da análise, para o ecrã do imobiliário.
     *
     * **Derivado, sempre.** Nada do que aqui vai é guardado no processo de
     * imobiliário: a etapa, a Gestora e a data são lidas da `proposals` no
     * momento em que se abre o ecrã. Guardar uma cópia era garantir que um dia
     * o imobiliário dizia «Documentos Aprovados» sobre um processo cancelado.
     *
     * @return array<string, mixed>|null
     */
    public static function snapshot(RealEstateProcess $process): ?array
    {
        $proposal = $process->creditProposal;

        if (! $proposal) {
            return null;
        }

        // LF-1628: the portal robot's entry/exit rows are not a change to the credit process
        $lastHistory = $proposal->proposalStatusHistory()
            ->where(fn ($q) => $q->whereNotNull('user_id')
                ->orWhereNull('description')
                ->orWhere('description', 'not like', addcslashes(\App\Services\PortalRobot\PortalRobotHistory::PREFIX, '\\%_') . '%'))
            ->where(fn ($q) => \App\Services\WhatsAppConsentHistory::excludePrefixes($q, [\App\Services\WhatsAppConsentHistory::PREFIX]))
            ->latest('id')->first();

        return [
            'id' => $proposal->id,
            'number' => $proposal->number ?: ('#' . $proposal->id),
            'stage' => $proposal->stage,
            'pending_side' => $proposal->pending_side,
            'credit_manager' => $proposal->creditManager?->name,
            'credit_manager_email' => $proposal->creditManager?->email,
            'credit_manager_phone' => $proposal->creditManager?->phone_number,
            // Consulta explícita e não `$proposal->proposalDetails`: essa
            // relação resolve-se por `business_sector_id` e devolve null fora
            // de um modelo já hidratado — não se pode eager-load nem confiar
            // nela num caminho que corre com lazy loading proibido.
            'requested_capital' => ($funding = FundingProposal::where('proposal_id', $proposal->id)->first())
                && $funding->requested_capital !== null
                ? (float) $funding->requested_capital
                : null,
            'created_at_formatted' => $proposal->created_at?->format('d-m-Y H:i'),
            'last_change_formatted' => $lastHistory?->created_at?->format('d-m-Y H:i'),
            'detail_url' => route('process.detail', ['processId' => $proposal->detailKey()]),
        ];
    }
}
