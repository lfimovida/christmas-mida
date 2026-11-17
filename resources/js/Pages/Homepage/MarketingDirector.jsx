import HomepageLayout from "@/Layouts/HomepageLayout";
import MarketingDirectorResponsibilities from "@/Components/Homepage/Responsibilities/MarketingDirectorResponsibilities";

export default function MarketingDirectorHomepage({ auth }) {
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
                    <MarketingDirectorResponsibilities user={auth.user} />
                </div>
            </section>
        </HomepageLayout>
    );
}
