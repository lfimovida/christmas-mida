import HomepageLayout from "@/Layouts/HomepageLayout";
import TrainerResponsibilities from "@/Components/Homepage/Responsibilities/TrainerResponsibilities";

export default function TrainerHomepage({ auth }) {
    return (
        <HomepageLayout auth={auth}>
            <section className="mt-10 py-10 flex flex-col items-center rounded-lg">
                <span className="text-xs font-normal text-accent-ink">
                    Bem-vindo à Academia
                </span>
                <span className="mt-4 uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-[42px] text-primary">
                    A tua área
                </span>

                <div className="mt-10">
                    <TrainerResponsibilities />
                </div>
            </section>
        </HomepageLayout>
    );
}

