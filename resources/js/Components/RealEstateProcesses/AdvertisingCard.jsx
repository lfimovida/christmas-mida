import { useState } from "react";
import { FaChevronDown, FaExclamationTriangle, FaExternalLinkAlt, FaEyeSlash, FaGlobe, FaLock } from "react-icons/fa";

/**
 * «Anúncio do Imóvel» — a publicação no site público (LF-100243).
 *
 * A regra é a resposta da Margarida de 09/09: o imóvel é publicado **assim que
 * o processo entra em «Anúncio do Imóvel»** e sai quando fica vendido,
 * reservado ou cancelado.
 *
 * **Tudo o que este cartão diz é derivado do estado, não posto ao lado dele.**
 * Não há botão «publicar»: mudar a etapa publica, mudar outra vez despublica.
 * O «Ver no site» só existe quando o imóvel está mesmo lá (um link para um 404
 * foi um dos quatro defeitos da F3), e quando não está, o cartão diz porquê —
 * a frase vem do servidor, da mesma função que decide.
 */
export default function AdvertisingCard({ process, constants }) {
    const ad = process.advertising || {};
    const [collapsed, setCollapsed] = useState(false);
    const published = !!ad.published;

    // Agrupado pela palavra da Margarida, não etapa a etapa: «reservado
    // («CPCV»), reservado («Processo em Análise de Crédito»), …» repetia a
    // mesma palavra três vezes e tornava a regra mais difícil de ler do que é.
    const exitGroups = Object.entries(ad.exit_reasons || {}).reduce((acc, [stage, word]) => {
        (acc[word] = acc[word] || []).push(stage);
        return acc;
    }, {});

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
            <div className="flex items-center justify-between gap-3 mb-4">
                <h3 className="text-primary font-extrabold text-lg sm:text-xl">Anúncio do Imóvel</h3>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent p-1" title={collapsed ? "Expandir" : "Recolher"}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>

            {!collapsed && (
                <div className="space-y-5">
                    {/* ---------------------------------------- estado actual */}
                    <div
                        className={`rounded-2xl px-4 py-4 border-l-8 ${
                            published ? "bg-green-50 border-green-500" : "bg-gray-50 border-gray-300"
                        }`}
                    >
                        <p className={`font-bold flex items-start gap-2 ${published ? "text-green-800" : "text-gray-700"}`}>
                            {published ? <FaGlobe className="w-4 h-4 mt-1 flex-shrink-0" /> : <FaEyeSlash className="w-4 h-4 mt-1 flex-shrink-0" />}
                            <span>
                                {published
                                    ? "O imóvel está publicado no site público."
                                    : "O imóvel não está no site público."}
                            </span>
                        </p>

                        {published && ad.since_formatted && (
                            <p className="text-sm text-green-900 mt-1.5 ml-6">
                                Desde {ad.since_formatted}, quando o processo entrou em «{ad.advertising_stage}».
                            </p>
                        )}

                        {!published && ad.blocked_reason && (
                            <p className="text-sm text-gray-600 mt-1.5 ml-6">{ad.blocked_reason}</p>
                        )}

                        {published && ad.public_url && (
                            <a
                                href={ad.public_url}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="mt-3 ml-6 inline-flex items-center gap-2 text-sm font-bold text-accent hover:underline"
                            >
                                <FaExternalLinkAlt className="w-3 h-3" />
                                Ver no site público
                            </a>
                        )}
                    </div>

                    {/* Publicado sem fotografias é um anúncio vazio a sério —
                        e quem está a olhar não tem como saber sem descer ao
                        cartão de marketing. */}
                    {published && ad.photo_count === 0 && (
                        <p className="text-sm text-amber-800 bg-amber-50 border-l-8 border-accent rounded-xl px-4 py-3 flex items-start gap-2">
                            <FaExclamationTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" />
                            <span>
                                <strong className="block">O anúncio está no ar sem fotografias.</strong>
                                Carrega as fotografias no cartão «Marketing do Imóvel», acima.
                            </span>
                        </p>
                    )}
                    {published && !ad.has_listing_text && (
                        <p className="text-sm text-amber-800 bg-amber-50 border-l-8 border-accent rounded-xl px-4 py-3 flex items-start gap-2">
                            <FaExclamationTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" />
                            <span>O anúncio está no ar sem texto. O texto escreve-se no cartão «Marketing do Imóvel».</span>
                        </p>
                    )}

                    {/* ------------------------------------------- como funciona */}
                    <section className="rounded-2xl border border-gray-100 px-4 py-4">
                        <h4 className="font-bold text-black text-sm mb-2">Como entra e como sai</h4>
                        <ul className="text-sm text-gray-700 space-y-1.5 list-disc pl-5">
                            <li>
                                <strong>Entra</strong> quando o processo chega a «{ad.advertising_stage}» — sem ninguém
                                carregar em nada.
                            </li>
                            <li>
                                <strong>Continua</strong> enquanto estiver em{" "}
                                {(ad.advertised_stages || []).map((s) => `«${s}»`).join(" ou ")} — receber propostas não
                                tira o imóvel do mercado.
                            </li>
                            <li>
                                <strong>Sai</strong> assim que o processo ficar:
                                <ul className="mt-1 space-y-0.5 list-none">
                                    {Object.entries(exitGroups).map(([word, stages]) => (
                                        <li key={word}>
                                            <strong>{word}</strong> — {stages.map((s) => `«${s}»`).join(", ")}
                                        </li>
                                    ))}
                                </ul>
                            </li>
                        </ul>
                        <p className="text-xs text-gray-500 mt-3 flex items-start gap-2">
                            <FaLock className="w-3 h-3 mt-0.5 flex-shrink-0" />
                            <span>
                                As fotografias do imóvel seguem a mesma regra: só são visíveis fora da plataforma
                                enquanto o imóvel estiver publicado. Fora disso, só quem tem acesso a este processo as
                                consegue abrir.
                            </span>
                        </p>
                    </section>
                </div>
            )}
        </div>
    );
}
