import HomepageLayout from "@/Layouts/HomepageLayout";
import ResponsibilitiesContainer from "@/Components/Homepage/ResponsibilitiesContainer";
import ResponsibilityContainer from "@/Components/Homepage/ResponsibilityContainer";
import CreditCard from "@/Components/Homepage/ResponsibilityCards/Credit";

export default function CoordinatorHomepage({ auth, userRole }) {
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
                        </ResponsibilityContainer>
                    </div>
                </div>
            </section>
        </HomepageLayout>
    );
}
