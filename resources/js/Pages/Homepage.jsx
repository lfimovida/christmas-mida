import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import SeoHead from "@/Components/SeoHead";
import ResponsibilitiesContainer from "@/Components/Homepage/ResponsibilitiesContainer";
import SearchInput from "@/Components/SearchInput";
import { FaFacebook } from "react-icons/fa";

export default function Homepage({ auth }) {
    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                    Dashboard
                </h2>
            }
        >
            <SeoHead
                title="Dashboard"
                noindex={true}
            />
            <div className="pt-6 sm:pt-8 md:pt-12 px-4 sm:px-6 md:px-12 lg:px-20 xl:px-40">
                <section className="flex justify-center">
                    <div className="w-full flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 sm:gap-0">
                        <h1 className="uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-primary">
                            Página inicial
                        </h1>
                        {/* Search box commented out for now */}
                        {/* <div className="w-full sm:w-auto">
                            <SearchInput />
                        </div> */}
                    </div>
                </section>

                <section className="mt-6 sm:mt-8 md:mt-10 py-6 sm:py-8 md:py-10 flex flex-col md:flex-row bg-white rounded-lg">
                    <div className="px-4 sm:px-6 md:px-10 flex flex-col space-y-4 sm:space-y-6 w-full md:w-1/2">
                        <span className="text-accent-ink text-xs font-normal">
                            #seguros #financiamentos #imobiliaria
                        </span>
                        <span className="text-primary text-3xl sm:text-4xl md:text-5xl lg:text-6xl xl:text-7xl font-black uppercase">
                            Já estávamos com saudades tuas!
                        </span>
                        <span className="text-sm sm:text-base font-normal">
                            Bem-vindo de volta à aplicação que está aqui para
                            facilitar a tua vida na tua jornada na L&F! O nosso
                            objetivo é proporcionar-te sempre mais tempo, saúde,
                            felicidade e prosperidade. Vamos trabalhar juntos
                            para cultivar o melhor para nós próprios e para o
                            mundo que nos rodeia!
                        </span>
                    </div>
                    <div className="w-full md:w-1/2 mt-4 md:mt-0 flex justify-center md:justify-end">
                        <img src="img/BannerHomepage.png" className="w-full max-w-sm md:max-w-md lg:max-w-lg h-auto object-contain" alt="Banner" />
                    </div>
                </section>

                <section className="mt-6 sm:mt-8 md:mt-10 py-6 sm:py-8 md:py-10 flex flex-col items-center bg-white rounded-lg px-4 sm:px-6">
                    <span className="text-xs font-normal text-accent-ink">
                        Não percas tempo
                    </span>
                    <span className="mt-2 sm:mt-4 uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-5xl text-primary text-center">
                        Navega aqui
                    </span>

                    <div className="mt-6 sm:mt-8 md:mt-10 flex flex-col items-center space-y-6 sm:space-y-8 md:space-y-10 w-full">
                        <ResponsibilitiesContainer user={auth.user} />
                    </div>
                </section>

                <section className="mt-6 sm:mt-8 md:mt-10 px-4 sm:px-6 md:px-10 py-6 sm:py-8 md:py-10 flex flex-col md:flex-row gap-4 md:gap-6 bg-white rounded-lg w-full">
                    <div className="flex flex-col space-y-4 sm:space-y-6 w-full md:w-1/3">
                        <span className="text-accent-ink text-xs font-normal">
                            #jornal #noticias
                        </span>
                        <span className="text-primary text-3xl sm:text-4xl md:text-5xl lg:text-6xl xl:text-7xl font-black uppercase">
                            As nossas novidades
                        </span>
                        <span className="text-sm sm:text-base font-normal">
                            Mantém-te atualizado com as últimas notícias, novidades e atualizações da L&F Seguros e Financiamentos. Descobre as nossas campanhas, eventos e informações importantes para a tua jornada profissional.
                        </span>
                    </div>
                    <div className="w-full md:flex-1 flex justify-end items-center">
                        <a
                            href="https://www.facebook.com/groups/570707111381801/"
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex items-center gap-2 rounded-full text-white text-sm sm:text-base font-bold bg-primary uppercase px-4 sm:px-6 py-2 sm:py-3 hover:bg-primary-hover transition-colors"
                        >
                            <FaFacebook className="w-5 h-5 sm:w-6 sm:h-6" />
                            Visitar
                        </a>
                    </div>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
