<?php

namespace App\Services;

use App\Models\RealEstateProcess;
use App\Models\RealEstateProcessStageHistory;
use Illuminate\Support\Facades\DB;

/**
 * As etapas iniciais do imobiliário avançam sozinhas até ao marketing, e mais
 * à frente em dois acontecimentos da F5 (propostas enviadas ao proprietário,
 * crédito aberto connosco — LF-100385).
 *
 * Requisito do Francisco (18/09, épico LF-1148): «Os processos iniciais do
 * Imobiliário terão de ser automáticos até ao marketing do imóvel […] não pode
 * estar na pendência do Consultor a ação do processo.»
 *
 * A leitura que este serviço implementa: da abertura até ao marketing não há
 * **decisão** nenhuma a tomar, só **acontecimentos**. Cada acontecimento fecha
 * uma etapa; o funil para em «Marketing do Imóvel», que é onde é mesmo precisa
 * uma pessoa (fotografias, texto do anúncio, drone).
 *
 *   Novo                                → Consentimento RGPD
 *       acontecimento: o pedido de RGPD saiu para o proprietário. É o que o
 *       consultor tinha a fazer em «Novo»; a partir daí a bola é do
 *       proprietário (STAGE_TO_PENDING_SIDE: C → Proprietário).
 *
 *   Consentimento RGPD                  → Angariação do Imóvel
 *       acontecimento: o proprietário assinou. A etapa existe para separar
 *       «à espera da assinatura» de «assinou, falta o contrato»: as duas
 *       esperam pelo proprietário, mas chateiam-se de maneira diferente, e
 *       um contador de funil que as juntasse não dizia o que fazer a seguir.
 *
 *   Angariação do Imóvel                → Requisição de Documentos do Imóvel
 *       acontecimento: contrato de angariação registado. O portão (GATE_STAGE)
 *       continua a exigir OS DOIS — RGPD e contrato — porque alguém pode saltar
 *       etapas à mão e chegar aqui sem ter passado pela de cima.
 *
 *   Requisição de Documentos do Imóvel  → Marketing do Imóvel
 *       acontecimento: a checklist de documentos do imóvel está completa
 *       (todas as linhas marcadas como obrigatórias têm ficheiro).
 *
 *   Marketing do Imóvel                 → PARA AQUI. Nunca avança sozinho.
 *
 * **Onde NÃO há acontecimento, não se inventa um.** De «Marketing do Imóvel»
 * em diante cada passagem depende de trabalho humano, com duas exceções que
 * a F5 trouxe (LF-100385, Ricardo 28/09/2026):
 *
 *   Anúncio do Imóvel                   → Propostas Recebidas
 *       acontecimento: propostas enviadas ao proprietário. Não a primeira
 *       proposta registada: esta etapa põe a bola do lado do proprietário, e
 *       os lembretes dele não podem começar antes de ele ter as propostas.
 *
 *   CPCV                                → Processo em Análise de Crédito
 *       acontecimento: processo de crédito aberto connosco. Só a partir do
 *       CPCV: um crédito aberto antes espera que o consultor mude para
 *       «CPCV» — o automatismo nunca salta o CPCV nem tira o imóvel do site.
 *
 * Continuam manuais: «Marketing» → «Anúncio» (publicar é uma decisão),
 * «Propostas Recebidas» → «CPCV» (reservar o imóvel também) e o que vem
 * depois da análise de crédito.
 *
 * **Saída de emergência.** O avanço manual (updateStage) nunca desaparece.
 * Recuar a etapa à mão desliga o automatismo DESTE processo
 * (`auto_advance_enabled = false`), senão o acontecimento que já aconteceu
 * voltaria a empurrá-lo para a frente no instante seguinte — quem recua fá-lo
 * por alguma razão. Volta a ligar-se no detalhe, num clique.
 *
 * **Rasto.** Cada avanço automático escreve uma linha no histórico de etapas
 * com `trigger_type = 'auto'`, user_id null e a razão por extenso. É essa
 * distinção que torna o funil depurável daqui a três meses.
 */
class RealEstateStageAutoAdvance
{
    /** O funil automático para aqui — a etapa onde é precisa uma pessoa. */
    public const STOP_STAGE = 'Marketing do Imóvel';

    public const TRIGGER_AUTO = 'auto';

    public const TRIGGER_MANUAL = 'manual';

    /**
     * Um passo de cada vez, para o histórico mostrar o caminho todo em vez de
     * um salto. O teto protege contra um ciclo se alguém acrescentar uma regra
     * mal formada; o funil tem 4 etapas até à paragem.
     */
    private const MAX_STEPS = 6;

    /**
     * Avalia o processo e avança-o o que der. Devolve as etapas por onde
     * passou, pela ordem (vazio = ficou onde estava).
     *
     * Chamado depois de cada acontecimento: pedido de RGPD enviado, RGPD
     * assinado na página pública, contrato registado, documento do imóvel
     * carregado ou apagado, checklist alterada no backoffice.
     *
     * @return array<int, string>
     */
    public static function evaluate(RealEstateProcess $process): array
    {
        if (! $process->auto_advance_enabled || $process->isCompleted()) {
            return [];
        }

        $moved = [];

        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            $next = self::nextStageFor($process);
            if ($next === null) {
                break;
            }

            [$stage, $reason] = $next;
            self::applyAdvance($process, $stage, $reason);
            $moved[] = $stage;
        }

        return $moved;
    }

    /**
     * A etapa seguinte e a razão, ou null quando não há acontecimento que feche
     * a etapa atual. Só olha para a frente: um processo que já está à frente da
     * etapa que a regra sugere nunca recua por aqui.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function nextStageFor(RealEstateProcess $process): ?array
    {
        $current = $process->stage;

        // Fora do funil (terminais): nada a fazer. As etapas manuais caem no
        // `default` do match.
        if (array_search($current, RealEstateProcess::STAGES, true) === false) {
            return null;
        }

        return match ($current) {
            'Novo' => self::rgpdIsLive($process)
                ? ['Consentimento RGPD', 'Pedido de consentimento RGPD enviado ao proprietário.']
                : null,

            'Consentimento RGPD' => $process->rgpdSigned()
                ? ['Angariação do Imóvel', 'Consentimento RGPD assinado pelo proprietário.']
                : null,

            'Angariação do Imóvel' => $process->gateBlockReason() === null
                ? ['Requisição de Documentos do Imóvel', 'Consentimento RGPD assinado e contrato de angariação registado.']
                : null,

            'Requisição de Documentos do Imóvel' => $process->propertyDocumentsComplete()
                ? [self::STOP_STAGE, 'Documentos do imóvel concluídos e aprovados.']
                : null,

            'Anúncio do Imóvel' => $process->offersSentToOwner()
                ? ['Propostas Recebidas', 'Propostas enviadas ao proprietário.']
                : null,

            'CPCV' => $process->creditHandedOffInternally()
                ? ['Processo em Análise de Crédito', 'Processo de crédito aberto connosco e entregue à Gestora de Crédito.']
                : null,

            default => null,
        };
    }

    /**
     * Há um pedido de RGPD **vivo** — pendente de assinatura ou já assinado.
     *
     * Deliberadamente mais apertado que `rgpdRequested()`, que os lembretes
     * usam: aquele conta qualquer consentimento alguma vez enviado, incluindo
     * um recusado ou substituído. Reabrir um processo recusado e vê-lo saltar
     * logo para «Angariação» por causa de um pedido que já não vale seria
     * exactamente o contrário do que o avanço automático deve fazer.
     */
    private static function rgpdIsLive(RealEstateProcess $process): bool
    {
        return $process->rgpdSigned() || $process->hasPendingRgpdRequest();
    }

    /**
     * Grava o avanço. Sem utilizador (user_id null é «não foi ninguém») e com
     * `trigger_type = 'auto'`, que é o que o histórico mostra como «Automático».
     */
    private static function applyAdvance(RealEstateProcess $process, string $stage, string $reason): void
    {
        self::recordAdvance($process, $stage, $reason);

        // Entering the documents stage asks the owner for them by link
        // (Ricardo, 23/09/2026). Outside the transaction: an email that fails
        // must not undo the move.
        if ($stage === \App\Models\RealEstatePropertyDocsRequest::STAGE) {
            \App\Models\RealEstatePropertyDocsRequest::dispatchIfNotSent($process);
        }
    }

    private static function recordAdvance(RealEstateProcess $process, string $stage, string $reason): void
    {
        DB::transaction(function () use ($process, $stage, $reason) {
            $from = $process->stage;
            $process->stage = $stage;
            $process->save();

            RealEstateProcessStageHistory::create([
                'real_estate_process_id' => $process->id,
                'user_id' => null,
                'from_stage' => $from,
                'to_stage' => $stage,
                'trigger_type' => self::TRIGGER_AUTO,
                'description' => $reason,
            ]);

            // Same rule as the manual move (RealEstateProcessController::
            // updateStage). The automatism never enters the advertising run
            // from outside it («Anúncio» → «Propostas Recebidas» stays inside);
            // this keeps the two paths from diverging if that changes.
            if (RealEstateProcess::stageAdvertises($stage) && ! RealEstateProcess::stageAdvertises($from)) {
                $process->resolvedHouse()?->approveForAdvertising();
            }
        });
    }

    /**
     * O que falta para o processo avançar sozinho — a frase que o detalhe
     * mostra por baixo do cartão de etapa. Null quando não há automatismo
     * aplicável à etapa atual (ou quando está desligado).
     */
    public static function pendingReason(RealEstateProcess $process): ?string
    {
        if (! $process->auto_advance_enabled || $process->isCompleted()) {
            return null;
        }

        return match ($process->stage) {
            'Novo' => self::rgpdIsLive($process)
                ? null
                : 'Assim que o pedido de RGPD for enviado ao proprietário, o processo avança sozinho para «Consentimento RGPD».',

            'Consentimento RGPD' => $process->rgpdSigned()
                ? null
                : 'Assim que o proprietário assinar o consentimento, o processo avança sozinho para «Angariação do Imóvel».',

            'Angariação do Imóvel' => $process->gateBlockReason() === null
                ? null
                : 'Assim que o contrato de angariação estiver registado, o processo avança sozinho para «Requisição de Documentos do Imóvel».',

            'Requisição de Documentos do Imóvel' => $process->propertyDocumentsComplete()
                ? null
                : 'Assim que os documentos do imóvel forem concluídos e aprovados («Concluir e aprovar»), o processo avança sozinho para «Marketing do Imóvel».',

            // LF-100385 — from here on the card also says where the steps are
            // manual, so the consultant always knows whether to wait or act.
            self::STOP_STAGE => 'Passar a «Anúncio do Imóvel» é contigo, quando o anúncio estiver pronto. Depois disso, enviar as propostas ao proprietário leva o processo sozinho para «Propostas Recebidas».',

            // Already met but still here (it happened with the automatism off,
            // or before LF-100385): say what to do instead of promising a move
            // that no event will trigger again.
            'Anúncio do Imóvel' => $process->offersSentToOwner()
                ? 'As propostas já foram enviadas ao proprietário — muda a etapa para «Propostas Recebidas».'
                : 'Assim que enviares propostas ao proprietário («Enviar a proprietário»), o processo avança sozinho para «Propostas Recebidas».',

            'Propostas Recebidas' => $process->creditHandedOffInternally()
                ? 'Passar a «CPCV» é contigo, quando o CPCV avançar. Como o processo de crédito já está aberto connosco, a seguir avança sozinho para «Processo em Análise de Crédito».'
                : 'Passar a «CPCV» é contigo, quando o CPCV avançar. Depois disso, abrir o processo de crédito connosco leva o processo sozinho para «Processo em Análise de Crédito».',

            'CPCV' => $process->creditHandedOffInternally()
                ? 'O processo de crédito já está aberto connosco — muda a etapa para «Processo em Análise de Crédito».'
                :'Assim que abrires o processo de crédito connosco («Abrir processo de crédito»), o processo avança sozinho para «Processo em Análise de Crédito». Com o crédito tratado fora, és tu que mudas a etapa.',

            'Processo em Análise de Crédito' => 'O avanço automático termina aqui: passar a «Escriturado» é contigo.',

            default => null,
        };
    }

    /**
     * LF-100416 — a frase do cartão «Análise de Crédito» quando o processo de
     * crédito já está aberto e este processo ainda não chegou à etapa do
     * crédito. Diz a mesma coisa que pendingReason(): antes do CPCV, o passo
     * manual é «CPCV» (o automatismo nunca salta o CPCV); no CPCV é a etapa do
     * crédito. O cartão dizia sempre «muda para Processo em Análise de
     * Crédito», e em «Propostas Recebidas» contradizia o cartão de etapa, que
     * dizia «CPCV». Null na etapa do crédito, depois dela ou num terminal.
     */
    public static function creditOpenHint(RealEstateProcess $process): ?string
    {
        $stages = RealEstateProcess::STAGES;
        $at = array_search($process->stage, $stages, true);
        $credit = array_search(RealEstateProcess::CREDIT_STAGE, $stages, true);
        $cpcv = array_search('CPCV', $stages, true);

        if ($at === false || $at >= $credit) {
            return null;
        }

        if ($at < $cpcv) {
            return 'O processo de crédito já está aberto. Passar a «CPCV» é contigo, quando o CPCV avançar'
                . ($process->auto_advance_enabled
                    ? '; a seguir o processo avança sozinho para «' . RealEstateProcess::CREDIT_STAGE . '».'
                    : '; depois disso muda a etapa para «' . RealEstateProcess::CREDIT_STAGE . '».');
        }

        return 'O processo de crédito já está aberto — muda a etapa deste processo para «' . RealEstateProcess::CREDIT_STAGE . '».';
    }
}
