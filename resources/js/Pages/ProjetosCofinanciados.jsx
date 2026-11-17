import { Link } from "@inertiajs/react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import SeoHead from "@/Components/SeoHead";
import LoginIconLink from "@/Components/Guest/LoginIconLink";
import { PRR_LOGOS, PRR_POSTER } from "@/lib/prrPublicity";

// LF-1572 — publicitação do apoio do PRR (Linha IA nas PME), obrigatória no
// site do beneficiário. A ficha e o texto vêm de config/prr_publicity.php (a
// «FICHA WEB» da L&F, copiada tal como veio): esta página só os mostra.
export default function ProjetosCofinanciados({ sheet = [], objectives = [] }) {
    return (
        <>
            <SeoHead
                title="Projetos cofinanciados"
                description="Projeto FMB Connect.AI, cofinanciado pelo Plano de Recuperação e Resiliência e pela União Europeia — NextGenerationEU (Linha IA nas PME)."
                canonical="/projetos-cofinanciados"
            />

            <div className="relative min-h-screen flex flex-col bg-white">
                <section className="bg-hero flex flex-col pt-6 sm:pt-8 md:pt-10 lg:pt-[50px] pb-6 sm:pb-8 md:pb-10 bg-neutral-900">
                    <div className="flex justify-between px-4 sm:px-6 md:px-8 lg:px-[50px] items-center">
                        <Link href={route("welcome")}>
                            <ApplicationLogo src="img/logo.png" className="w-auto h-12 sm:h-16 md:h-20" />
                        </Link>
                        <div className="inline-flex items-center space-x-4 sm:space-x-6">
                            <LoginIconLink iconClassName="w-6 h-6 sm:w-[30px] sm:h-[30px] text-white" />
                        </div>
                    </div>
                </section>

                <section className="py-10 sm:py-14 md:py-16 px-4 sm:px-6 md:px-8 lg:px-12">
                    <div className="max-w-4xl mx-auto">
                        {/* A barra de logótipos a cores, em fundo branco, no topo. */}
                        <img
                            src={PRR_LOGOS.color}
                            alt={PRR_LOGOS.alt}
                            width={2000}
                            height={289}
                            className="w-full max-w-3xl h-auto mx-auto mb-10"
                        />

                        <h1 className="text-3xl sm:text-4xl md:text-5xl font-black text-primary mb-8 sm:mb-10 text-center">
                            Projetos cofinanciados
                        </h1>

                        <div className="bg-white rounded-2xl p-6 sm:p-8 md:p-10 shadow-lg">
                            <table className="w-full text-sm sm:text-base border-collapse">
                                <tbody>
                                    {sheet.map(({ label, value }) => (
                                        <tr key={label} className="border-b border-neutral-200 align-top">
                                            <th scope="row" className="text-left font-bold text-primary py-3 pr-4 sm:w-1/3">{label}</th>
                                            <td className="py-3 text-neutral-800">{value}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>

                            <h2 className="text-xl sm:text-2xl font-bold text-primary mt-8 mb-4">Objetivos, atividades e resultados esperados</h2>
                            {objectives.map((paragraph) => (
                                <p key={paragraph.slice(0, 32)} className="text-neutral-800 leading-relaxed mb-4">{paragraph}</p>
                            ))}

                            <a
                                href={PRR_POSTER}
                                download
                                className="inline-flex items-center gap-2 mt-4 rounded-full bg-primary text-white font-bold text-sm px-5 py-3 hover:opacity-90"
                            >
                                Descarregar o cartaz do projeto (PDF)
                            </a>
                            <p className="mt-4 text-sm text-neutral-700">
                                Mais informação sobre o PRR em{" "}
                                <a
                                    href="https://recuperarportugal.gov.pt/"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="text-primary underline"
                                >
                                    recuperarportugal.gov.pt
                                </a>.
                            </p>
                        </div>
                    </div>
                </section>

                <GuestFooter />
            </div>
        </>
    );
}
