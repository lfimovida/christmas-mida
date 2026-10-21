import React from "react";
import InfoTip from "@/Components/InfoTip";
import CardSingle from "./CardSingle";

// The ⓘ texts of this tab, in one place so docs/dashboards/administrativa.md
// and the screen cannot drift apart (LF-1390 method). Each says WHAT is
// counted, WHOSE it is and over WHICH period.
const STATE_NOTE =
    "Sem período: é o estado atual dos registos de pessoal, não uma contagem por mês.";

export const HINTS = {
    section:
        `Pessoas da empresa com conta na plataforma, contadas pelo cargo que têm neste momento. Não conta apólices nem propostas — «contratos» aqui são os contratos de pessoal. Ficam de fora as contas arquivadas («Inativo(a)») e a conta técnica de administração. Cargos sem ninguém não aparecem. ${STATE_NOTE}`,
    role: (label) =>
        `Pessoas com o cargo «${label}» neste momento. Conta só quem está ativo: uma conta arquivada («Inativo(a)») não entra, mesmo que também tenha este cargo. Quem tiver dois cargos ativos conta nos dois, por isso os cartões podem somar mais do que «Pessoal ativo» (hoje ninguém tem dois). ${STATE_NOTE}`,
    active:
        `Total de pessoas com conta ativa — todos os cargos somados, cada pessoa contada uma só vez, sem as contas arquivadas («Inativo(a)») nem a conta técnica de administração. ${STATE_NOTE}`,
    archived:
        `Contas arquivadas pela Gestão de Pessoal (cargo «Inativo(a)»): pessoas que já não estão na empresa mas cujo histórico se mantém. Não entram em nenhum dos outros números. ${STATE_NOTE}`,
};

/**
 * «Contratos» for the Coordenadora Administrativa (LF-1375, decision 4):
 * headcount by job title, not policies. resultados.staff comes from
 * DashboardController::staffContracts().
 *
 * There is no «Mediadores» block: nothing in the data says who is an
 * insurance mediator (agent_code is on almost every account, the CEO and
 * the Financeira included), so the definition is an open question for the
 * L&F rather than a guess drawn here.
 */
export default function StaffContracts({ resultados }) {
    const byRole = resultados?.staff?.by_role ?? [];
    const active = resultados?.staff?.active ?? 0;
    const archived = resultados?.staff?.archived ?? 0;

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-2xl rounded-tr-none flex flex-col space-y-6 sm:space-y-8 md:space-y-10">
            <div className="w-full min-w-0">
                <div className="flex items-center gap-2 mb-4">
                    <span className="font-black text-lg sm:text-xl text-primary">
                        Contratos - Por cargo
                    </span>
                    <InfoTip
                        label='Como funciona "Contratos - Por cargo"'
                        contentClassName="text-left font-normal"
                    >
                        {HINTS.section}
                    </InfoTip>
                </div>
                <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3 sm:gap-4">
                    <CardSingle
                        title="Pessoal ativo"
                        value={String(active)}
                        hint={HINTS.active}
                        backgroundColor="bg-primary"
                        textColor="text-white"
                    />
                    {byRole.map((item) => (
                        <CardSingle
                            key={item.role}
                            title={item.label}
                            value={String(item.value)}
                            hint={HINTS.role(item.label)}
                        />
                    ))}
                    <CardSingle
                        title="Arquivados"
                        value={String(archived)}
                        hint={HINTS.archived}
                        backgroundColor="bg-neutral-100"
                        textColor="text-neutral-600"
                    />
                </div>
            </div>
        </div>
    );
}
