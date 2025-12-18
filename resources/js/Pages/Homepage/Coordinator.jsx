import HomepageLayout from "@/Layouts/HomepageLayout";
import CoordinatorResponsibilities from "@/Components/Homepage/Responsibilities/CoordinatorResponsibilities";

export default function CoordinatorHomepage({ auth }) {
    return (
        <HomepageLayout auth={auth}>
            <section className="mt-10 py-10 flex flex-col items-center rounded-lg">
                <span className="text-xs font-normal text-accent">
                    Não percas tempo
                </span>
                <span className="mt-4 uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-primary">
                    Navega aqui
                </span>

                <div className="mt-10">
                    <CoordinatorResponsibilities user={auth.user} />
                </div>
            </section>
        </HomepageLayout>
    );
}
