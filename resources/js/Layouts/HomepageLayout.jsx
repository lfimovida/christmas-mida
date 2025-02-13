import SearchInput from "@/Components/SearchInput";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head } from "@inertiajs/react";

export default function Homepage({ auth, children }) {
    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                    Homepage
                </h2>
            }
        >
            <Head title="Homepage" />
            <div className="pt-12 px-40">
                <section className="flex justify-center">
                    <div className="w-full flex justify-between items-center">
                        <span className="uppercase font-black text-5xl text-lf-blue">
                            Página inicial
                        </span>
                        <SearchInput />
                    </div>
                </section>

                <section className="mt-10 py-10 flex bg-white rounded-lg">
                    <div className="px-10 flex flex-col space-y-6  w-1/2">
                        <span className="text-lf-orange text-xs font-normal">
                            #seguros #financiamentos #imobiliaria
                        </span>
                        <span className="text-lf-blue text-5xl font-black uppercase">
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
                            <a
                                href="https://www.facebook.com/groups/570707111381801/"
                                target="_blank"
                                rel="noopener noreferrer"
                                className="inline-flex items-center rounded-full text-white text-xs font-bold bg-lf-blue uppercase px-2 py-2"
                            >
                                Redes sociais
                            </a>
                        </div>
                    </div>
                    <img src="img/BannerHomepage.png"></img>
                </section>

                {children}

                <section className="mt-10 px-10 py-10 flex space-x-4 bg-white rounded-lg w-full">
                    <div className=" flex flex-col space-y-6 w-1/3">
                        <span className="text-lf-orange text-xs font-normal">
                            #jornal #noticias
                        </span>
                        <span className="text-lf-blue text-5xl font-black uppercase">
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
                            <a
                                href="https://www.facebook.com/groups/570707111381801/"
                                target="_blank"
                                rel="noopener noreferrer"
                                className="inline-flex items-center rounded-full text-white text-xs font-bold bg-lf-blue uppercase px-2 py-2"
                            >
                                Visitar
                            </a>
                        </div>
                    </div>
                    <div>
                        <img src="img/DetalhedoPdfdoJornal.png"></img>
                    </div>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
