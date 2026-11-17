import NavButton from "@/Components/Dashboard/NavButton";
import CreditPanel from "@/Components/Dashboard/CreditPanel";
import LeadsDashboard from "@/Components/Dashboard/Leads";

export default function CreditManagerDashboard({ role, reference, resultados }) {
    // Always show credit tab for CreditManager role, default to 'credit' if reference is empty/undefined
    const activeReference = (reference && reference !== '') ? reference : 'credit';

    return (
        <>
            <div className="flex flex-col sm:flex-row justify-start sm:justify-end gap-2 sm:gap-0 overflow-x-auto pb-2 sm:pb-0">
                <div className="flex gap-2 sm:gap-0 min-w-max sm:min-w-0">
                    <NavButton label="Crédito" path="dashboard.credit" active={activeReference === 'credit'} />
                </div>
            </div>

            {activeReference === "credit" && <CreditPanel resultados={resultados} />}
            {/* LF-1796: cartão «Leads» da página inicial; sem separador novo. */}
            {activeReference === "leads" && <LeadsDashboard resultados={resultados} />}
        </>
    );
}
