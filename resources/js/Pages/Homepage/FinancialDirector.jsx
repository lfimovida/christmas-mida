import HomepageLayout from "@/Layouts/HomepageLayout";
import FinancialDirectorResponsibilities from "@/Components/Homepage/Responsibilities/FinancialDirectorResponsibilities";

export default function FinancialDirectorHomepage({ auth }) {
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
                    <FinancialDirectorResponsibilities />
                </div>
            </section>
        </HomepageLayout>
    );
}
