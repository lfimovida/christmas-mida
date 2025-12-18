import HomepageLayout from "@/Layouts/HomepageLayout";
import TraineeResponsibilities from "@/Components/Homepage/Responsibilities/TraineeResponsibilities";

export default function TraineeHomepage({ auth }) {
    return (
        <HomepageLayout auth={auth}>
            <section className="mt-10 py-10 flex flex-col items-center rounded-lg">
                <span className="text-xs font-normal text-accent">
                    Bem-vindo à Academia
                </span>
                <span className="mt-4 uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-primary">
                    A tua área
                </span>

                <div className="mt-10">
                    <TraineeResponsibilities />
                </div>
            </section>
        </HomepageLayout>
    );
}

