import HomepageLayout from "@/Layouts/HomepageLayout";
import RealEstateManagerResponsibilities from "@/Components/Homepage/Responsibilities/RealEstateManagerResponsibilities";

// LF-100326 — Gestor(a) de Imobiliário (antes: 500, não havia página).
export default function RealEstateManagerHomepage({ auth }) {
    return (
        <HomepageLayout auth={auth}>
            <section className="mt-10 py-10 flex flex-col items-center rounded-lg">
                <span className="text-xs font-normal text-accent-ink">
                    Não percas tempo
                </span>
                <span className="mt-4 uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-[42px] text-primary">
                    Navega aqui
                </span>

                <div className="mt-10">
                    <RealEstateManagerResponsibilities />
                </div>
            </section>
        </HomepageLayout>
    );
}
