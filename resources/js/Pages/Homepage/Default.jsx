import HomepageLayout from "@/Layouts/HomepageLayout";

// LF-100326 — página inicial por omissão, para um papel sem
// Homepage/<Papel>.jsx (HomepageController::pageFor). Antes disso a página
// rebentava com 500. Sem cartões: não se sabe que rotas o papel pode abrir.
export default function DefaultHomepage({ auth }) {
    return (
        <HomepageLayout auth={auth}>
            <section className="mt-10 py-10 flex flex-col items-center rounded-lg text-center px-4">
                <span className="mt-4 uppercase font-black text-2xl sm:text-3xl md:text-4xl lg:text-[42px] text-primary">
                    Bem-vindo(a)
                </span>
                <p className="mt-6 text-sm text-neutral-700 max-w-xl">
                    Ainda não há atalhos configurados para o teu cargo. Usa o menu para navegar
                    ou contacta o suporte.
                </p>
            </section>
        </HomepageLayout>
    );
}
