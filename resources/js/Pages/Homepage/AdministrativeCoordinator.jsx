import HomepageLayout from "@/Layouts/HomepageLayout";
import AdministrativeCoordinatorResponsibilities from "@/Components/Homepage/Responsibilities/AdministrativeCoordinatorResponsibilities";

export default function AdministrativeCoordinatorHomepage({ auth }) {
    return (
        <HomepageLayout auth={auth}>
            <section className="mt-10 py-10 flex flex-col items-center rounded-lg">
                <span className="text-xs font-normal text-lf-orange">
                    Não percas tempo
                </span>
                <span className="mt-4 uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-neutral-800">
                    Navega aqui
                </span>

                <div className="mt-10">
                    <AdministrativeCoordinatorResponsibilities />
                </div>
            </section>
        </HomepageLayout>
    );
}
