import NavButton from "@/Components/Dashboard/NavButton";
import PersonalDashboard from "@/Components/Dashboard/Personal";
import TeamDashboard from "@/Components/Dashboard/Team";
import WalletsDashboard from "@/Components/Dashboard/WalletsDashboard";
import ProductionDashboard from "@/Components/Dashboard/ProductionDashboard";
import LeadsDashboard from "@/Components/Dashboard/Leads";

/**
 * O painel do Coordenador — e dos Coordenadores Norte e Sul, que o usam tal e
 * qual (LF-100326 / LF-100341).
 *
 * LF-100341 (reunião de 25/09): C's / DE's / DDJ's e Produção são a carteira
 * global de produção da rede; Carteiras segue o âmbito do LF-100408 (com nomes).
 * Em todos, sem a produção pessoal do CEO (App\Support\ProductionScope).
 */

export default function CoordinatorDashboard({ role, reference, resultados }) {

    return (
        <>
            <div className="flex flex-col sm:flex-row justify-start sm:justify-end gap-2 sm:gap-0 overflow-x-auto pb-2 sm:pb-0">
                <div className="flex gap-2 sm:gap-0 min-w-max sm:min-w-0">
                    <NavButton label="C's" path="dashboard.cs" active={reference === 'cs'} />
                    <NavButton label="DE's" path="dashboard.des" active={reference === 'des'} />
                    <NavButton label="DDJ's" path="dashboard.ddjs" active={reference === 'ddjs'} />
                    <NavButton label="Carteiras" path="dashboard.wallets" active={reference === 'wallets'} />
                    <NavButton label="Produção" path="dashboard.production" active={reference === 'production'} />
                    <NavButton label="Pessoal" path="dashboard" active={reference === 'people'} />
                </div>
            </div>

            {/*
             * Same as the national coordinator: the "dashboard" route carries the
             * personal payload, so its tab renders the personal component. The tab
             * was labelled "Sul/Norte" and fell through to the team component.
             */}
            {reference === "people" && <PersonalDashboard resultados={resultados} />}
            {reference === "wallets" && <WalletsDashboard resultados={resultados} />}
            {reference === "production" && <ProductionDashboard resultados={resultados} />}
            {/* LF-1796: cartão «Leads» da página inicial; sem separador novo. */}
            {reference === "leads" && <LeadsDashboard resultados={resultados} />}
            {["cs", "des", "ddjs"].includes(reference) && <TeamDashboard resultados={resultados} />}
        </>
    );
}
