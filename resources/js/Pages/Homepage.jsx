import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head } from "@inertiajs/react";
import ResponsibilitiesContainer from "@/Components/Homepage/ResponsibilitiesContainer";
import SearchInput from "@/Components/SearchInput";

export default function Homepage({ auth }) {
    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                    Dashboard
                </h2>
            }
        >
            <Head title="Dashboard" />
            <div className="pt-6 sm:pt-8 md:pt-12 px-4 sm:px-6 md:px-12 lg:px-20 xl:px-40">
                <section className="flex justify-center">
                    <div className="w-full flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 sm:gap-0">
                        <span className="uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-neutral-800">
                            Página inicial
                        </span>
                        <div className="w-full sm:w-auto">
                            <SearchInput />
                        </div>
                    </div>
                </section>

                <section className="mt-6 sm:mt-8 md:mt-10 py-6 sm:py-8 md:py-10 flex flex-col md:flex-row bg-white rounded-lg">
                    <div className="px-4 sm:px-6 md:px-10 flex flex-col space-y-4 sm:space-y-6 w-full md:w-1/2">
                        <span className="text-lf-orange text-xs font-normal">
                            #seguros #financiamentos #imobiliaria
                        </span>
                        <span className="text-neutral-800 text-2xl sm:text-3xl md:text-4xl lg:text-5xl font-black uppercase">
                            Já estávamos com saudades tuas!
                        </span>
                        <span className="text-xs font-normal">
                            Bem-vindo de volta à aplicação que está aqui para
                            facilitar a tua vida na tua jornada na L&F! O nosso
                            objetivo é proporcionar-te sempre mais tempo, saúde,
                            felicidade e prosperidade. Vamos trabalhar juntos
                            para cultivar o melhor para nós próprios e para o
                            mundo que nos rodeia!
                        </span>

                        <div>
                            <button className="inline-flex items-center rounded-full text-white text-xs font-bold bg-lf-blue uppercase px-2 py-2">
                                Redes sociais
                            </button>
                        </div>
                    </div>
                    <div className="w-full md:w-1/2 mt-4 md:mt-0 flex justify-center md:justify-end">
                        <img src="img/BannerHomepage.png" className="w-full max-w-md md:max-w-none h-auto object-contain" alt="Banner" />
                    </div>
                </section>

                <section className="mt-6 sm:mt-8 md:mt-10 py-6 sm:py-8 md:py-10 flex flex-col items-center bg-white rounded-lg px-4 sm:px-6">
                    <span className="text-xs font-normal text-lf-orange">
                        Não percas tempo
                    </span>
                    <span className="mt-2 sm:mt-4 uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-neutral-800 text-center">
                        Navega aqui
                    </span>

                    <div className="mt-6 sm:mt-8 md:mt-10 flex flex-col items-center space-y-6 sm:space-y-8 md:space-y-10 w-full">
                        <ResponsibilitiesContainer user={auth.user} />
                    </div>
                </section>

                <section className="mt-6 sm:mt-8 md:mt-10 px-4 sm:px-6 md:px-10 py-6 sm:py-8 md:py-10 flex flex-col md:flex-row gap-4 md:gap-6 bg-white rounded-lg w-full">
                    <div className="flex flex-col space-y-4 sm:space-y-6 w-full md:w-1/3">
                        <span className="text-lf-orange text-xs font-normal">
                            #jornal #noticias
                        </span>
                        <span className="text-neutral-800 text-2xl sm:text-3xl md:text-4xl lg:text-5xl font-black uppercase">
                            As nossas novidades
                        </span>
                        <span className="text-xs font-normal">
                            Lorem ipsum dolor sit amet, consectetuer adipiscing
                            elit, sed diam nonummy nibh euismod tincidunt ut
                            laoreet dolore magna aliquam erat volutpat. Ut wisi
                            enim ad minim veniam, quis nostrud exerci tation
                            ullamcorper suscipit lobortis nisl ut aliquip ex ea
                            commodo consequat. Duis autem vel eum iriure dolor
                            in hendrerit in vulputate velit esse molestie
                            consequat, vel illum dolore eu feugiat nulla
                            facilisis at vero eros et accumsan et iusto odio
                            dignissim qui blandit praesent luptatum zzril
                            delenit augue duis dolore te feugait nulla facilisi.
                            Lorem ipsum dolor sit amet, cons ectetuer adipiscing
                            elit, sed diam nonummy nibh euismod tincidunt ut
                            laoreet dolore magna aliquam erat volutpat. Ut wisi
                            enim ad minim veniam, quis nostrud exerci tation
                            ullamcorper suscipit lobortis nisl ut aliquip ex ea
                            commodo consequat. Lorem ipsum dolor sit amet,
                            consectetuer adipiscing elit, sed diam nonummy nibh
                            euismod tincidunt ut laoreet dolore magna aliquam
                            erat volutpat. Ut wisi enim ad minim veniam, quis
                            nostrud exerci tation ullamcorper suscipit lobortis
                            nisl ut aliquip ex ea commodo consequat. Duis autem
                            vel eum iriure dolor in hendrerit in vulputate velit
                            esse molestie consequat, vel illum dolore eu feugiat
                            nulla facilisis at vero eros et accumsan et iusto
                            odio dignissim qui blandit praesent luptatum zzril
                            delenit augue duis dolore te feugait nulla facilisi.
                            Lorem ipsum dolor sit amet, cons ectetuer adipiscing
                            elit, sed diam nonummy nibh euismod tincidunt ut
                            laoreet dolore magna aliquam erat volutpat. Ut wisi
                            enim ad minim veniam, quis nostrud exerci tation
                            ullamcorper suscipit
                        </span>

                        <div>
                            <button className="inline-flex items-center rounded-full text-white text-xs font-bold bg-lf-blue uppercase px-2 py-2">
                                Visitar
                            </button>
                        </div>
                    </div>
                    <div className="w-full md:w-2/3 flex justify-center md:justify-end">
                        <img src="img/DetalhedoPdfdoJornal.png" className="w-full max-w-md md:max-w-none h-auto object-contain" alt="Jornal" />
                    </div>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
