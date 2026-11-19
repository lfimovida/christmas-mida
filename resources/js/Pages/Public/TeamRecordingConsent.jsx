import { useEffect } from "react";
import { useForm } from "@inertiajs/react";
import SeoHead from "@/Components/SeoHead";
import { Button } from "@/Components/ui/button";

const fmt = (iso) => (iso ? new Date(iso).toLocaleString("pt-PT", { timeZone: "Europe/Lisbon", day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit" }) : "");

/**
 * LF-1772 (fatia 2) — o cliente autoriza (ou recusa / retira) que a Mida grave
 * as reuniões com a L&F e faça a ata. Pedido uma vez por registo; nada da
 * reunião nem do registo aparece aqui, só a decisão. `subjectLabel` diz só o
 * tipo de registo («este processo» / «esta apólice»): o consentimento vale
 * para esse registo, não para todas as reuniões (#1247 validation).
 * Mudou o texto? Sobe TeamRecordingConsent::TEXT_VERSION (fica com cada aceitação).
 */
export default function TeamRecordingConsent({ token, state, subjectLabel = "este processo", acceptedAt = null, withdrawnAt = null }) {
    const { data, setData, post, processing, errors, reset } = useForm({ confirmed: false });
    // A new answer always starts from an empty box: after withdrawing, a
    // ticked «Autorizo…» would turn one stray tap into a new consent.
    useEffect(() => { reset("confirmed"); }, [state]);
    const done = { preserveScroll: true, onSuccess: () => reset("confirmed") };
    const accept = (e) => {
        e.preventDefault();
        post(route("public.team-recording-consent.accept", { token }), done);
    };
    const withdraw = () => post(route("public.team-recording-consent.withdraw", { token }), done);
    // «deste processo» / «desta apólice».
    const ofSubject = subjectLabel.replace(/^este /, "deste ").replace(/^esta /, "desta ");

    return (
        <div className="flex min-h-screen w-full items-center justify-center bg-neutral-100 px-4 py-10 font-sans">
            <SeoHead title="Gravação da reunião — Grupo L&F" noindex />
            <main className="mx-auto w-full max-w-2xl rounded-2xl bg-white px-6 py-10 shadow-[0_12px_40px_rgba(0,0,0,0.08)] sm:px-12 sm:py-12" data-testid="team-recording-consent" data-state={state}>
                <h1 className="text-2xl font-black text-black sm:text-3xl">Gravação das reuniões com a L&amp;F</h1>
                <p className="mt-4 leading-relaxed text-neutral-700">
                    A <span className="font-bold text-black">Mida</span>, a assistente do Grupo L&amp;F, pode participar nas reuniões que marcarmos consigo sobre {subjectLabel} para as
                    gravar, transcrever e fazer a ata. A ata fica no seu processo, para que nada do que combinámos se perca.
                </p>
                <p className="mt-3 text-sm leading-relaxed text-neutral-600">
                    Só o fará com a sua autorização. Sem ela, a reunião acontece na mesma, sem gravação. Pode mudar de ideias a qualquer momento nesta página.
                </p>

                {state === "given" && (
                    <div className="mt-8 rounded-2xl bg-emerald-50 px-5 py-4 text-emerald-900">
                        <p className="font-bold">Autorizou a gravação{acceptedAt ? ` em ${fmt(acceptedAt)}` : ""}.</p>
                        <button type="button" onClick={withdraw} disabled={processing} className="mt-3 min-h-[44px] text-sm font-bold text-emerald-900 underline disabled:opacity-50">
                            Retirar a autorização
                        </button>
                    </div>
                )}

                {state === "refused" && (
                    <div className="mt-8 rounded-2xl bg-neutral-100 px-5 py-4 text-neutral-800">
                        <p className="font-bold">Não autorizou a gravação{withdrawnAt ? ` (${fmt(withdrawnAt)})` : ""}. A Mida não entra nas reuniões {ofSubject}.</p>
                    </div>
                )}

                {state === "withdrawn" && (
                    <div className="mt-8 rounded-2xl bg-neutral-100 px-5 py-4 text-neutral-800">
                        <p className="font-bold">Retirou a autorização{withdrawnAt ? ` em ${fmt(withdrawnAt)}` : ""}. A Mida não entra nas reuniões {ofSubject}.</p>
                    </div>
                )}

                {state !== "given" && (
                    <form onSubmit={accept} className="mt-8" noValidate>
                        <label htmlFor="confirmed" className="flex cursor-pointer items-start gap-3">
                            <input id="confirmed" type="checkbox" checked={data.confirmed} onChange={(e) => setData("confirmed", e.target.checked)} className="mt-0.5 h-5 w-5 flex-shrink-0 rounded-none border-neutral-400 text-accent-ink focus:ring-accent" />
                            <span className="text-sm leading-relaxed text-neutral-700">
                                Autorizo que a Mida grave e transcreva as reuniões com o Grupo L&amp;F sobre {subjectLabel} e faça a ata, nos termos da{" "}
                                <a href={route("privacy-policy")} target="_blank" rel="noopener noreferrer" className="font-bold text-accent-ink underline">Política de Privacidade</a>.
                            </span>
                        </label>
                        {errors.confirmed && <p role="alert" className="mt-2 text-xs font-bold text-red-600">{errors.confirmed}</p>}
                        <div className="mt-8 flex flex-wrap items-center gap-6">
                            {state === "pending" && (
                                <button type="button" onClick={withdraw} disabled={processing} className="min-h-[44px] text-base text-accent-ink underline hover:opacity-80 disabled:opacity-50">
                                    Não autorizo
                                </button>
                            )}
                            <Button variant="primary" size="lg" type="submit" disabled={processing || !data.confirmed}>
                                {processing ? "A registar…" : "Autorizo a gravação"}
                            </Button>
                        </div>
                    </form>
                )}
            </main>
        </div>
    );
}
