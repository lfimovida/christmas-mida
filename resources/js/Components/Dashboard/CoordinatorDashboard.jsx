import NavButton from "@/Components/Dashboard/NavButton";
import PersonalDashboard from "@/Components/Dashboard/Personal";
import TeamDashboard from "@/Components/Dashboard/Team";
import WalletsDashboard from "@/Components/Dashboard/WalletsDashboard";

export default function CoordinatorDashboard({ role, reference, resultados }) {

    return (
        <>
            <div className="flex flex-col sm:flex-row justify-start sm:justify-end gap-2 sm:gap-0 overflow-x-auto pb-2 sm:pb-0">
                <div className="flex gap-2 sm:gap-0 min-w-max sm:min-w-0">
                    <NavButton label="C's" path="dashboard.cs" active={reference === 'cs'} />
                    <NavButton label="DE's" path="dashboard.des" active={reference === 'des'} />
                    <NavButton label="DDJ's" path="dashboard.ddjs" active={reference === 'ddjs'} />
                    <NavButton label="Carteiras" path="dashboard.wallets" active={reference === 'wallets'} />
                    <NavButton label="Pessoal" path="dashboard" active={reference === 'people'} />
                </div>
            </div>

            {/*
             * Same as the national coordinator: the "dashboard" route carries the
             * personal payload, so its tab renders the personal component. The tab
             * was labelled "Sul/Norte" and fell through to the team component.
             */}
            {reference === "people" && <PersonalDashboard resultados={resultados} />}
            {/* LF-100408 — carteiras com nomes, só da própria subárvore. */}
            {reference === "wallets" && <WalletsDashboard resultados={resultados} />}
            {reference !== "people" && reference !== "wallets" && <TeamDashboard resultados={resultados} />}
        </>
    );
}
