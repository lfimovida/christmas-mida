import HomepageLayout from "@/Layouts/HomepageLayout";
import ResponsibilitiesContainer from "@/Components/Homepage/ResponsibilitiesContainer";

export default function OperationsDirectorHomepage({ auth, userRole }) {
    return (
        <HomepageLayout auth={auth}>
            <section className="mt-10 py-10 flex flex-col items-center bg-white rounded-lg">
                <span className="text-xs font-normal text-accent-ink">
                    Não percas tempo
                </span>
                <span className="mt-4 uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-[42px] text-primary">
                    Navega aqui
                </span>

                <div className="mt-10 flex flex-col items-center w-full">
                    <ResponsibilitiesContainer disableFinancial user={auth.user} userRole={userRole} />
                </div>
            </section>
        </HomepageLayout>
    );
}
