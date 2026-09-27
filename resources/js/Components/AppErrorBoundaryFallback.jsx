/**
 * LF-100369 D2 — o que se vê quando uma página rebenta a desenhar.
 *
 * Sem isto, uma excepção de render desmontava a árvore toda e ficava o ecrã
 * em branco, sem mensagem e sem saída. O erro segue para o GlitchTip pelo
 * Sentry.ErrorBoundary (app.jsx); aqui só se dá ao utilizador um caminho.
 * Navegação com recarregamento completo: a app React já não está de pé.
 */
export default function AppErrorBoundaryFallback() {
    return (
        <div role="alert" className="min-h-screen flex items-center justify-center bg-neutral-900 px-4">
            <div className="w-full max-w-md rounded-2xl bg-white p-8 text-center shadow-lg">
                <img src="/img/logo-black.svg" alt="Grupo L&F" className="mx-auto h-12 w-auto" />
                <h1 className="mt-6 text-2xl font-black text-neutral-900">Algo correu mal</h1>
                <p className="mt-3 text-neutral-700">
                    Não foi possível mostrar esta página. A equipa técnica foi avisada.
                </p>
                <div className="mt-8 flex flex-col gap-3 sm:flex-row sm:justify-center">
                    <button
                        type="button"
                        onClick={() => window.location.reload()}
                        className="rounded-full bg-accent px-6 py-3 font-bold text-accent-foreground hover:bg-accent-hover focus:outline-none focus-visible:ring-2 focus-visible:ring-neutral-900 focus-visible:ring-offset-2"
                    >
                        Recarregar
                    </button>
                    <a
                        href="/"
                        className="rounded-full border-2 border-neutral-900 px-6 py-3 font-bold text-neutral-900 hover:bg-neutral-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-accent"
                    >
                        Página inicial
                    </a>
                </div>
            </div>
        </div>
    );
}
