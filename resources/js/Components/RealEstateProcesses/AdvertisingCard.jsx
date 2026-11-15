import { useEffect, useState } from "react";
import { router } from "@inertiajs/react";
import { FaChevronDown, FaExclamationTriangle, FaExternalLinkAlt, FaEyeSlash, FaGlobe, FaLock, FaPause, FaPlay } from "react-icons/fa";
import { hasReachedStage } from "@/lib/realEstateProcess";
import { handleToast, toastFlash } from "@/Components/toast";
import { useAskDialog } from "@/Components/AskDialog";
import { Button } from "@/Components/ui/button";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

const toastErrors = (errors, fallback) =>
    handleToast({ message: Object.values(errors || {})[0] || fallback, type: "error" });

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
export default function AdvertisingCard({ process, constants, canManage = false }) {
    const [ask, askDialog] = useAskDialog();
    const ad = process.advertising || {};
    // Começa recolhido até o processo chegar a «Anúncio do Imóvel» — a etapa a
    // que este bloco pertence — e abre-se sozinho quando lá chegar. É o padrão
    // que os cartões de documentos e de marketing já seguem; sem isto, estes
    // três seriam os únicos sempre abertos num processo em «Novo».
    // Recolhido, não escondido: o título fica, por isso o caminho todo é
    // visível, e um clique abre-o mais cedo a quem quiser adiantar-se.
    //
    // O nome da etapa vem do servidor (`constants.advertisingStage`), como o
    // resto do vocabulário deste módulo: uma cópia escrita à mão aqui era mais
    // uma lista a poder divergir da do modelo.
    const reached = hasReachedStage(process.stage, constants.advertisingStage, constants.stages || []);
    const [collapsed, setCollapsed] = useState(!reached);
    // As acções desta página não a remontam, por isso o estado inicial acima
    // não é recalculado quando o processo avança. Isto abre o bloco no momento
    // em que a etapa é atingida. Só abre, nunca fecha: não desfaz o que o
    // consultor escolheu à mão.
    useEffect(() => { if (reached) setCollapsed(false); }, [reached]);
    // O que interessa ao cartão é se **este** processo põe o imóvel no site —
    // não se o imóvel lá está. Um imóvel pode estar publicado por outro
    // processo do mesmo imóvel (re-angariação), e a faixa verde «publicado»
    // aberta a partir de um processo escriturado era verdade sobre o imóvel e
    // mentira sobre o processo que se estava a ver.
    const mine = !!ad.published_by_this_process;
    const byOther = ad.published_by_other_process;
    // Suspend / resume without changing the stage (Ricardo, 25/09). The
    // reason is required: it goes to the process notes.
    const [suspending, setSuspending] = useState(false);
    const [reason, setReason] = useState("");
    const [busy, setBusy] = useState(false);

    const suspend = () => {
        setBusy(true);
        router.patch(route("real-estate.process.suspend-advertising", { id: process.id }), { reason }, {
            preserveScroll: true,
            onSuccess: (page) => { setSuspending(false); setReason(""); toastFlash(page, "Anúncio suspenso."); },
            onError: (e) => toastErrors(e, "Não foi possível suspender o anúncio."),
            onFinish: () => setBusy(false),
        });
    };

    const resume = async () => {
        if (!(await ask({ title: "Voltar a publicar o imóvel no site público?", confirmLabel: "Publicar" }))) return;
        setBusy(true);
        router.patch(route("real-estate.process.resume-advertising", { id: process.id }), {}, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Anúncio retomado."),
            onError: (e) => toastErrors(e, "Não foi possível voltar a publicar."),
            onFinish: () => setBusy(false),
        });
    };

    // Agrupado pela palavra da Margarida, não etapa a etapa: «reservado
    // («CPCV»), reservado («Processo em Análise de Crédito»), …» repetia a
    // mesma palavra três vezes e tornava a regra mais difícil de ler do que é.
    const exitGroups = Object.entries(ad.exit_reasons || {}).reduce((acc, [stage, word]) => {
        (acc[word] = acc[word] || []).push(stage);
        return acc;
    }, {});

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            {askDialog}
            <div className="flex items-center justify-between gap-3 mb-4">
                <h3 className="text-primary font-extrabold text-lg sm:text-xl">Anúncio do Imóvel</h3>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent-ink p-1" title={collapsed ? "Expandir" : "Recolher"}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>

            {!collapsed && (
                <div className="space-y-5">
                    {/* ---------------------------------------- estado actual */}
                    <div
                        className={`rounded-2xl px-4 py-4 border-l-8 ${
                            mine ? "bg-green-50 border-green-500" : byOther ? "bg-amber-50 border-accent" : "bg-neutral-50 border-neutral-200"
                        }`}
                    >
                        <p className={`font-bold flex items-start gap-2 ${mine ? "text-green-800" : byOther ? "text-amber-900" : "text-neutral-800"}`}>
                            {mine ? <FaGlobe className="w-4 h-4 mt-1 flex-shrink-0" /> : <FaEyeSlash className="w-4 h-4 mt-1 flex-shrink-0" />}
                            <span>
                                {mine
                                    ? "O imóvel está publicado no site público por este processo."
                                    : byOther
                                      ? "Este processo já não anuncia o imóvel."
                                      : "O imóvel não está no site público."}
                            </span>
                        </p>

                        {mine && ad.since_formatted && (
                            <p className="text-sm text-green-900 mt-1.5 ml-6">
                                {ad.since_kind === "resumed"
                                    ? `Desde ${ad.since_formatted}, quando o anúncio foi retomado.`
                                    : `Desde ${ad.since_formatted}, quando o processo entrou em «${ad.advertising_stage}».`}
                            </p>
                        )}

                        {byOther && (
                            <p className="text-sm text-amber-900 mt-1.5 ml-6">
                                {ad.exit_reason ? `Ficou ${ad.exit_reason} («${process.stage}»). ` : ""}
                                O imóvel continua no site público por causa de outro processo deste imóvel —
                                o <strong>N° {byOther.number}</strong>, em «{byOther.stage}».
                            </p>
                        )}

                        {!mine && !byOther && ad.blocked_reason && (
                            <p className="text-sm text-neutral-700 mt-1.5 ml-6">{ad.blocked_reason}</p>
                        )}

                        {/* O link só existe quando o imóvel está mesmo no site —
                            seja por este processo, seja por outro. Um «Ver» que
                            desse 404 era o defeito da F3 outra vez. */}
                        {ad.public_url && (
                            <a
                                href={ad.public_url}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="mt-3 ml-6 inline-flex items-center gap-2 text-sm font-bold text-accent-ink hover:underline"
                            >
                                <FaExternalLinkAlt className="w-3 h-3" />
                                Ver no site público
                            </a>
                        )}

                        {canManage && ad.can_suspend && !suspending && (
                            <button
                                type="button"
                                onClick={() => setSuspending(true)}
                                className="mt-3 ml-6 inline-flex items-center gap-2 rounded-full border border-neutral-200 px-4 py-1.5 text-sm font-bold text-neutral-800 hover:bg-white"
                            >
                                <FaPause className="w-3 h-3" />
                                Suspender anúncio
                            </button>
                        )}
                        {canManage && ad.can_suspend && suspending && (
                            <div className="mt-3 ml-6 space-y-2">
                                <label className="block text-sm font-bold text-black" htmlFor="ad-suspend-reason">
                                    Porque é que o anúncio fica suspenso?
                                </label>
                                <textarea
                                    id="ad-suspend-reason"
                                    value={reason}
                                    onChange={(e) => setReason(e.target.value)}
                                    rows={2}
                                    maxLength={500}
                                    placeholder="Ex.: o proprietário pediu uma pausa; vamos refazer as fotografias."
                                    className={cn(fieldClass({ multiline: true }), "bg-white border-neutral-300 w-full")}
                                />
                                <p className="text-xs text-neutral-600">
                                    O imóvel sai do site já, e o processo continua em «{process.stage}». O motivo fica nas notas do processo.
                                </p>
                                <div className="flex flex-wrap gap-2">
                                    <button type="button" onClick={() => { setSuspending(false); setReason(""); }} className="rounded-full px-4 py-1.5 text-sm font-bold text-neutral-700 hover:bg-neutral-50">
                                        Anular
                                    </button>
                                    <Button variant="primary" size="sm" type="button" onClick={suspend} disabled={busy || !reason.trim()}>
                                        {busy ? "A suspender…" : "Suspender e retirar do site"}
                                    </Button>
                                </div>
                            </div>
                        )}
                        {canManage && ad.can_resume && (
                            <Button variant="primary" size="sm" className="mt-3 ml-6"
                                type="button"
                                onClick={resume}
                                disabled={busy}
                            >
                                <FaPlay className="w-3 h-3" />
                                {busy ? "A publicar…" : "Voltar a publicar"}
                            </Button>
                        )}
                        {/* LF-100650: o que a gestão desligou ou rejeitou não se
                            retoma daqui; diz-se de quem é, em vez de esconder. */}
                        {canManage && !ad.can_resume && ad.resume_refusal && (
                            <p className="text-sm text-neutral-700 mt-1.5 ml-6">{ad.resume_refusal}</p>
                        )}
                    </div>

                    {/* Publicado sem fotografias é um anúncio vazio a sério —
                        e quem está a olhar não tem como saber sem descer ao
                        cartão de marketing. */}
                    {mine && ad.photo_count === 0 && (
                        <p className="text-sm text-amber-800 bg-amber-50 border-l-8 border-accent rounded-2xl px-4 py-3 flex items-start gap-2">
                            <FaExclamationTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" />
                            <span>
                                <strong className="block">O anúncio está no ar sem fotografias.</strong>
                                Carrega as fotografias no cartão «Marketing do Imóvel», acima.
                            </span>
                        </p>
                    )}
                    {mine && !ad.has_listing_text && (
                        <p className="text-sm text-amber-800 bg-amber-50 border-l-8 border-accent rounded-2xl px-4 py-3 flex items-start gap-2">
                            <FaExclamationTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" />
                            <span>O anúncio está no ar sem texto. O texto escreve-se no cartão «Marketing do Imóvel».</span>
                        </p>
                    )}

                    {/* ------------------------------------------- como funciona */}
                    <section className="rounded-2xl border border-neutral-50 px-4 py-4">
                        <h4 className="font-bold text-black text-sm mb-2">Como entra e como sai</h4>
                        <ul className="text-sm text-neutral-800 space-y-1.5 list-disc pl-5">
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
                        <p className="text-sm text-neutral-800 mt-3">
                            <strong>Para tirar do site sem mudar de etapa</strong> usa «Suspender anúncio», acima; o motivo fica
                            nas notas. Voltar a etapa para trás também o retira do site.
                        </p>
                        <p className="text-xs text-neutral-600 mt-3 flex items-start gap-2">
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
