import HomepageLayout from "@/Layouts/HomepageLayout";
import TraineeResponsibilities from "@/Components/Homepage/Responsibilities/TraineeResponsibilities";
import MockConsultantResponsibilities from "@/Components/Homepage/Responsibilities/MockConsultantResponsibilities";

export default function TraineeHomepage({ auth }) {
    return (
        // O formando já tem «O Meu Contrato» na grelha da Academia (LF-1161).
        <HomepageLayout auth={auth} showMyContract={false}>
            {/* Section 1: Academy Features (XD: "NAVEGA AQUI") */}
            <section className="mt-10 py-10 flex flex-col items-center rounded-lg">
                <span className="text-xs font-normal text-accent-ink">
                    Bem-vindo à Academia da L&F
                </span>
                <span className="mt-4 uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-[42px] text-primary">
                    Navega Aqui
                </span>

                <div className="mt-10">
                    <TraineeResponsibilities />
                </div>
            </section>

            {/* Visual Separator */}
            <div className="my-12 flex items-center justify-center">
                <div className="flex-1 border-t border-neutral-200"></div>
                <div className="px-4 text-neutral-600 text-sm font-semibold">OU</div>
                <div className="flex-1 border-t border-neutral-200"></div>
            </div>

            {/* Section 2: Mock Consultant Features */}
            <section className="py-10 flex flex-col items-center rounded-lg">
                <span className="text-xs font-normal text-accent-ink">
                    Praticar como Consultor
                </span>
                <span className="mt-4 uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-[42px] text-primary">
                    Modo de Treino
                </span>

                <div className="mt-10 w-full max-w-6xl">
                    <MockConsultantResponsibilities />
                </div>
            </section>
        </HomepageLayout>
    );
}

