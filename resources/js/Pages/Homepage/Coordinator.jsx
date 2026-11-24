import HomepageLayout from "@/Layouts/HomepageLayout";
import ResponsibilitiesContainer from "@/Components/Homepage/ResponsibilitiesContainer";
import ResponsibilityContainer from "@/Components/Homepage/ResponsibilityContainer";
import CreditCard from "@/Components/Homepage/ResponsibilityCards/Credit";
import ReviewProposalsCard from "@/Components/Homepage/ResponsibilityCards/ReviewProposals";
import LeadsCard from "@/Components/Homepage/ResponsibilityCards/Leads";

export default function CoordinatorHomepage({ auth, userRole, withReviewProposals = false }) {
    return (
        <HomepageLayout auth={auth}>
            <section className="mt-10 py-10 flex flex-col items-center bg-white rounded-2xl">
                <span className="text-xs font-normal text-accent-ink">
                    Não percas tempo
                </span>
                <span className="mt-4 uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-[42px] text-primary">
                    Navega aqui
                </span>

                <div className="mt-10 flex flex-col items-center w-full">
                    <ResponsibilitiesContainer user={auth.user} userRole={userRole} />
                    {/* LF-1472 — extrato pessoal (/comissoes); só nesta página, o CEO não o ganha. */}
                    <div className="mt-6 w-full">
                        <ResponsibilityContainer isOpen>
                            <CreditCard invertColors />
                            {/* LF-1931 — o Coordenador abre /painel/leads (LF-1796); o
                                Nacional não (routeAccess.dashboardLeads false), e o
                                cartão esconde-se sozinho. */}
                            <LeadsCard invertColors />
                            {/* LF-1503 — só a página do Nacional pede este cartão: o
                                Coordenador já o tem na «Área Administrativa». O cartão
                                continua a decidir por routeAccess.reviewProposals. */}
                            {withReviewProposals && <ReviewProposalsCard invertColors />}
                        </ResponsibilityContainer>
                    </div>
                </div>
            </section>
        </HomepageLayout>
    );
}
