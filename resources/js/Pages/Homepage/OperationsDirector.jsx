import HomepageLayout from "@/Layouts/HomepageLayout";
import ResponsibilitiesContainer from "@/Components/Homepage/ResponsibilitiesContainer";

export default function OperationsDirectorHomepage({ auth, userRole }) {
    return (
        <HomepageLayout auth={auth}>
            <section className="mt-10 py-10 flex flex-col items-center bg-white rounded-lg">
                <span className="text-xs font-normal text-lf-orange">
                    Não percas tempo
                </span>
                <span className="mt-4 uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-lf-blue">
                    Navega aqui
                </span>

                <div className="mt-10 flex flex-col items-center space-y-10">
                    <ResponsibilitiesContainer disableFinancial user={auth.user} userRole={userRole} />
                </div>
            </section>
        </HomepageLayout>
    );
}
