import NavButton from "@/Components/Dashboard/NavButton";
import PersonalDashboard from "@/Components/Dashboard/Personal";
import TeamDashboard from "@/Components/Dashboard/Team";
import WalletsDashboard from "@/Components/Dashboard/WalletsDashboard";
import ProductionDashboard from "@/Components/Dashboard/ProductionDashboard";

/**
 * The Coordenador Nacional's dashboard (LF-1374).
 *
 * Pessoal is the coordinator's OWN production — the same tab, numbers and
 * tooltips as the consultant's (LF-1390). C's / DE's / DDJ's are the WHOLE
 * production network: every consultant, Diretor de Equipa and Diretor
 * Distrital Júnior in the company, whoever they report to, so the two
 * coordinators read the same network figures (DashboardController::tabMembers).
 * The tab wording, headings and ⓘ say "de todos os … da L&F" so a network
 * figure is never mistaken for a branch's.
 *
 * LF-100341 (reunião de 25/09): Produção é a carteira global da rede; Carteiras
 * segue o âmbito do LF-100408. Em ambas, sem a produção pessoal do CEO
 * (App\Support\ProductionScope).
 */
export default function NationalCoordinatorDashboard({
    role,
    reference,
    resultados,
}) {
    return (
        <>
            <div className="flex flex-col sm:flex-row justify-start sm:justify-end gap-2 sm:gap-0 overflow-x-auto pb-2 sm:pb-0">
                <div className="flex gap-2 sm:gap-0 min-w-max sm:min-w-0">
                    <NavButton
                        label="C's"
                        path="dashboard.cs"
                        active={reference === "cs"}
                    />
                    <NavButton
                        label="DE's"
                        path="dashboard.des"
                        active={reference === "des"}
                    />
                    <NavButton
                        label="DDJ's"
                        path="dashboard.ddjs"
                        active={reference === "ddjs"}
                    />
                    <NavButton
                        label="Carteiras"
                        path="dashboard.wallets"
                        active={reference === "wallets"}
                    />
                    <NavButton
                        label="Produção"
                        path="dashboard.production"
                        active={reference === "production"}
                    />
                    <NavButton
                        label="Pessoal"
                        path="dashboard"
                        active={reference === "people"}
                    />
                </div>
            </div>

            {/*
             * The "dashboard" route builds the personal payload, so its tab has
             * to render the personal component. It was labelled "Todos" and fell
             * through to the team component below, which promised the whole
             * structure and was handed one person's numbers.
             */}
            {reference === "people" && <PersonalDashboard resultados={resultados} />}
            {reference === "wallets" && <WalletsDashboard resultados={resultados} />}
            {reference === "production" && <ProductionDashboard resultados={resultados} />}
            {["cs", "des", "ddjs"].includes(reference) && <TeamDashboard resultados={resultados} />}
        </>
    );
}
