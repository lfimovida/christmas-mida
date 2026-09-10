<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Marca explicitamente os processos que ANTECEDEM o fluxo de consentimento RGPD.
 *
 * Até aqui, "processo legacy" era inferido da AUSÊNCIA de linhas em
 * proposal_rgpd_consents (Proposal::isManagedByOnlineDocsFlow /
 * pendingRgpdHolderNames). Isso confunde duas situações opostas:
 *
 *   a) o processo é anterior ao fluxo e nunca poderia ter consentimentos;
 *   b) o processo é posterior ao fluxo e DEVIA ter consentimentos, mas o
 *      dispatch falhou (ProposalRgpdConsent::dispatchForProposal() devolve
 *      false e não cria nada quando não há proposalDetails ou não há
 *      titulares — e os três chamadores ignoravam esse false).
 *
 * Nos dois casos "não há linhas", pelo que o portão RGPD abria em (b) — um
 * processo sem qualquer consentimento registado avançava até «Escriturado» e a
 * página pública aceitava CC, recibos e extratos do cliente.
 *
 * A distinção passa a ser esta coluna, decidida UMA vez aqui e não a cada
 * pedido: é legacy o processo criado antes do fluxo estar ligado em TODOS os
 * pontos de criação, e que de facto não tem consentimentos. Tudo o resto falha
 * fechado.
 *
 * A data de corte: o consentimento por titular entrou a 22/05/2026 (5a47935f6,
 * emissão pública + criação em backoffice) e o último ponto de entrada — o
 * formulário de Financiamento (FinanciamentoController) — só passou a despachar
 * a 01/06/2026 (97d39ca4b, em main a 02/06). Usa-se 08/06/2026 (uma semana de
 * folga sobre a chegada a main) para nunca bloquear um processo genuinamente
 * antigo por causa do atraso entre merge e deploy. Errar por excesso aqui
 * mantém processos antigos a funcionar; errar por defeito bloquearia trabalho
 * real. A data vive em config/lf.php (`rgpd_consent_flow_live_at`, override por
 * LF_RGPD_CONSENT_FLOW_LIVE_AT) e deve ser ajustada ANTES de correr a migração.
 *
 * Processos posteriores ao corte que estejam sem consentimentos ficam com
 * exempt = 0 de propósito: são exatamente os processos afetados pelo bug e
 * passam a aparecer bloqueados. O desbloqueio é uma ação normal do gestor —
 * mover o processo para «RGPD enviado», que cria e envia os consentimentos em
 * falta (handleRgpdResendOnStageChange).
 */
return new class extends Migration
{
    /** Rede de segurança caso config/lf.php não tenha a chave. */
    private const CONSENT_FLOW_LIVE_AT = '2026-06-08 00:00:00';

    public function up(): void
    {
        if (!Schema::hasColumn('proposals', 'rgpd_consent_flow_exempt')) {
            Schema::table('proposals', function (Blueprint $table) {
                $table->boolean('rgpd_consent_flow_exempt')
                    ->default(false)
                    ->after('pending_side');
            });
        }

        if (!Schema::hasTable('proposal_rgpd_consents')) {
            return;
        }

        // config(), não env(): com a config em cache (produção) env() devolve
        // sempre o default e o override passaria despercebido.
        $liveAt = config('lf.rgpd_consent_flow_live_at') ?: self::CONSENT_FLOW_LIVE_AT;

        // Só processos que (a) nasceram antes do fluxo e (b) realmente não têm
        // consentimentos. Não se limita a business_sector_id = 2: um processo
        // de seguros nunca entra neste fluxo, e marcá-lo evita que um portão
        // apontado por engano a um processo antigo de seguros o bloqueie.
        DB::table('proposals')
            ->where('created_at', '<', $liveAt)
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('proposal_rgpd_consents')
                    ->whereColumn('proposal_rgpd_consents.proposal_id', 'proposals.id');
            })
            ->update(['rgpd_consent_flow_exempt' => true]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('proposals', 'rgpd_consent_flow_exempt')) {
            Schema::table('proposals', function (Blueprint $table) {
                $table->dropColumn('rgpd_consent_flow_exempt');
            });
        }
    }
};
