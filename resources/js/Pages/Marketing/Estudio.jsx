import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import { handleToast } from "@/Components/toast";
import { Head } from "@inertiajs/react";
import axios from "axios";
import { useEffect, useRef, useState } from "react";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";
import { createStudioPoller, errorMessage, pendingIds, quotaRefund, statusInfo, studioDate, upsert } from "@/lib/marketingStudio";

// LF-1558 — Marketing → Estúdio: imagens por IA (post 1:1, story 9:16, flyer
// A4) no visual da Mida/L&F, com ou sem a Mida e, se se quiser, a partir de
// uma casa. O pedido corre depois da resposta: a página pergunta pelo estado
// de cada pedido pendente até ele terminar. O histórico é só desta pessoa.

const EMPTY = { format: "post", prompt: "", house_id: "", include_mida: false, variations: 1 };

function HistoryItem({ item, busy, canGenerate, onRegenerate, onEdit, onDelete }) {
    const status = statusInfo(item.status);

    return (
        <li className="bg-white rounded-lg shadow-sm p-4" aria-label={`Pedido de ${studioDate(item.created_at)}`}>
            <div className="flex flex-wrap items-center gap-2 mb-2">
                <span className={`text-xs font-semibold px-2 py-1 rounded-full ${status.className}`}>{status.label}</span>
                <span className="text-xs font-semibold px-2 py-1 rounded-full bg-accent-light text-accent-foreground">
                    {item.ai_mark}
                </span>
                <span className="text-xs text-neutral-500">
                    {item.format_label} · {item.variations} {item.variations === 1 ? "variação" : "variações"}
                    {item.include_mida ? " · com a Mida" : ""}
                    {item.house ? ` · ${item.house.title}` : ""}
                    {" · "}
                    {item.author ? `${item.author}, ` : ""}
                    {studioDate(item.created_at)}
                </span>
            </div>

            <p className="text-sm text-neutral-800 whitespace-pre-line mb-3">{item.prompt}</p>

            {item.status === "unconfirmed" && (
                <div className="flex flex-wrap items-center gap-3 text-sm text-neutral-700 mb-3" role="status">
                    <span>Não foi possível confirmar o estado deste pedido. Recarregue a página para ver o resultado.</span>
                    <button type="button" className="inline-flex items-center min-h-11 min-w-11 text-accent-ink underline" onClick={() => window.location.reload()}>
                        Recarregar
                    </button>
                </div>
            )}

            {item.status === "failed" && item.error && (
                <p className="text-sm text-red-700 mb-3" role="alert">{item.error}</p>
            )}

            {item.status === "completed" && item.images.length > 0 && item.images.length < item.variations && (
                // LF-101156 — a segunda via (ou o próprio modelo) pode devolver menos
                // imagens do que as pedidas: dizê-lo, em vez de «4 variações» com 1.
                <p className="text-sm text-neutral-700 mb-2" role="note" data-testid="studio-fewer-images">
                    Foram geradas {item.images.length} de {item.variations} imagens: o serviço de imagens devolveu menos do que as pedidas. A quota e o custo contam só as imagens guardadas.
                </p>
            )}

            {item.images.length > 0 && (
                // LF-1912 — o modelo de imagem erra o texto que escreve na imagem
                // («Casa nova, vida mela», «4 gartrós»): rever antes de publicar.
                <p className="text-sm text-neutral-700 mb-2" role="note">
                    Reveja o texto que aparece nas imagens antes de as publicar: o modelo de imagem pode trocar letras ou palavras. Se houver erros, use «Editar o pedido» ou «Voltar a gerar».
                </p>
            )}

            {item.images.length > 0 && (
                <div className="grid grid-cols-2 md:grid-cols-4 gap-3 mb-3">
                    {item.images.map((image) => (
                        <figure key={image.index} className="flex flex-col gap-1">
                            <img
                                src={image.url}
                                alt={`Imagem ${image.index + 1} — ${item.ai_mark}`}
                                className="w-full rounded-lg border border-neutral-200 bg-neutral-50 object-contain"
                                loading="lazy"
                            />
                            <figcaption className="flex flex-wrap items-center justify-between gap-x-2 text-xs text-neutral-600">
                                <span>{item.ai_mark}</span>
                                <a href={image.download_url} className="inline-flex items-center min-h-11 min-w-11 text-accent-ink underline" download={image.filename}>
                                    Descarregar
                                </a>
                            </figcaption>
                        </figure>
                    ))}
                </div>
            )}

            <div className="flex flex-wrap gap-3 text-sm">
                <button type="button" className="inline-flex items-center min-h-11 min-w-11 text-accent-ink underline disabled:opacity-50" disabled={busy || !canGenerate} onClick={() => onRegenerate(item)}>
                    Voltar a gerar
                </button>
                <button type="button" className="inline-flex items-center min-h-11 min-w-11 text-accent-ink underline disabled:opacity-50" disabled={busy || !canGenerate} onClick={() => onEdit(item)}>
                    Editar o pedido
                </button>
                <button type="button" className="inline-flex items-center min-h-11 min-w-11 text-red-700 underline disabled:opacity-50" disabled={busy || item.status === "pending"} onClick={() => onDelete(item)}>
                    Apagar
                </button>
            </div>
        </li>
    );
}

export default function Estudio({ auth, available = false, unavailableMessage = "", formats = [], maxVariations = 4, houses = [], quota = { monthly: 0, used: 0 }, history: initialHistory = [] }) {
    const [form, setForm] = useState({ ...EMPTY, format: formats[0]?.value ?? "post" });
    const [history, setHistory] = useState(initialHistory);
    const [used, setUsed] = useState(quota.used ?? 0);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState("");
    const formRef = useRef(null);

    const left = Math.max(0, (quota.monthly ?? 0) - used);
    const pending = pendingIds(history);
    // Apagados nesta página: uma resposta atrasada não os volta a pôr.
    const deletedRef = useRef(new Set());
    const pollerRef = useRef(null);

    // Pergunta pelo estado de cada pedido pendente até terminar (com recuo,
    // a repetir depois de uma falha de rede, e a parar ao sair da página).
    useEffect(() => {
        const poller = createStudioPoller({
            fetchItem: async (id, { signal }) => (await axios.get(route("marketing-studio.show", id), { signal })).data,
            onItem: (data) => {
                if (deletedRef.current.has(data?.id)) return;
                setHistory((current) => upsert(current, data, deletedRef.current));
                const refund = quotaRefund(data);
                if (refund > 0) setUsed((u) => Math.max(0, u - refund));
            },
            // Desistiu sem saber o fim: sai do «A gerar…» para um estado com «Recarregar».
            onGiveUp: (id) => {
                setHistory((current) => current.map((h) => (h.id === id && h.status === "pending" ? { ...h, status: "unconfirmed" } : h)));
            },
            onGone: (id) => {
                deletedRef.current.add(id);
                setHistory((current) => current.filter((h) => h.id !== id));
            },
        });
        pollerRef.current = poller;
        return () => {
            poller.stop();
            pollerRef.current = null;
        };
    }, []);

    useEffect(() => {
        pollerRef.current?.track(pending);
    }, [pending.join(",")]);

    const accepted = (data) => {
        setHistory((current) => upsert(current, data, deletedRef.current));
        setUsed((u) => u + (data.variations ?? 0));
        handleToast({ message: "Pedido enviado. As imagens aparecem no histórico quando estiverem prontas.", type: "success" });
    };

    const submit = async (e) => {
        e.preventDefault();
        setError("");
        setBusy(true);
        try {
            const { data } = await axios.post(route("marketing-studio.store"), {
                ...form,
                house_id: form.house_id === "" ? null : Number(form.house_id),
                variations: Number(form.variations),
            });
            accepted(data);
        } catch (err) {
            setError(errorMessage(err));
        } finally {
            setBusy(false);
        }
    };

    const regenerate = async (item) => {
        setError("");
        setBusy(true);
        try {
            const { data } = await axios.post(route("marketing-studio.regenerate", item.id));
            accepted(data);
        } catch (err) {
            setError(errorMessage(err));
            handleToast({ message: errorMessage(err), type: "error" });
        } finally {
            setBusy(false);
        }
    };

    const edit = (item) => {
        setForm({
            format: item.format,
            prompt: item.prompt,
            house_id: item.house_id ? String(item.house_id) : "",
            include_mida: !!item.include_mida,
            variations: item.variations,
        });
        formRef.current?.scrollIntoView({ behavior: "smooth", block: "start" });
    };

    const remove = async (item) => {
        if (!window.confirm("Apagar este pedido e as suas imagens? Esta ação não pode ser anulada.")) return;
        setBusy(true);
        try {
            await axios.delete(route("marketing-studio.destroy", item.id));
            deletedRef.current.add(item.id);
            pollerRef.current?.forget(item.id);
            setHistory((current) => current.filter((h) => h.id !== item.id));
            handleToast({ message: "Pedido apagado.", type: "success" });
        } catch (err) {
            handleToast({ message: errorMessage(err), type: "error" });
        } finally {
            setBusy(false);
        }
    };

    return (
        <>
            <Head title="Estúdio de Marketing" />
            <AuthenticatedLayout user={auth.user}>
                <div className="py-6 sm:py-12">
                    <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                        <h1 className="text-2xl font-bold text-primary mb-1">Estúdio de Marketing</h1>
                        <p className="text-sm text-neutral-600 mb-6">
                            Crie imagens para redes sociais e flyers no visual da L&F, com ou sem a Mida. Todas as imagens
                            levam a marca «Gerado por IA». Reveja sempre o resultado antes de o publicar.
                        </p>

                        {!available ? (
                            <div className="bg-white rounded-lg shadow-sm p-6 mb-8" role="status">
                                <p className="font-semibold text-primary">Estúdio indisponível</p>
                                <p className="text-sm text-neutral-600 mt-1">{unavailableMessage}</p>
                            </div>
                        ) : (
                            <form ref={formRef} onSubmit={submit} className="bg-white rounded-lg shadow-sm p-6 mb-8 space-y-4" aria-label="Novo pedido">
                                <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                                    <div>
                                        <label htmlFor="studio_format" className="block text-sm font-medium text-primary mb-1">Formato</label>
                                        <select
                                            id="studio_format"
                                            className={cn(fieldClass(), "w-full")}
                                            value={form.format}
                                            onChange={(e) => setForm((f) => ({ ...f, format: e.target.value }))}
                                        >
                                            {formats.map((f) => <option key={f.value} value={f.value}>{f.label}</option>)}
                                        </select>
                                    </div>
                                    <div>
                                        <label htmlFor="studio_house" className="block text-sm font-medium text-primary mb-1">Casa (opcional)</label>
                                        <select
                                            id="studio_house"
                                            className={cn(fieldClass(), "w-full")}
                                            value={form.house_id}
                                            onChange={(e) => setForm((f) => ({ ...f, house_id: e.target.value }))}
                                        >
                                            <option value="">Sem casa</option>
                                            {houses.map((h) => <option key={h.id} value={String(h.id)}>{h.label}</option>)}
                                        </select>
                                    </div>
                                    <div>
                                        <label htmlFor="studio_variations" className="block text-sm font-medium text-primary mb-1">Variações</label>
                                        <select
                                            id="studio_variations"
                                            className={cn(fieldClass(), "w-full")}
                                            value={form.variations}
                                            onChange={(e) => setForm((f) => ({ ...f, variations: Number(e.target.value) }))}
                                        >
                                            {Array.from({ length: maxVariations }, (_, i) => i + 1).map((n) => (
                                                <option key={n} value={n}>{n}</option>
                                            ))}
                                        </select>
                                    </div>
                                </div>

                                <div>
                                    <label htmlFor="studio_prompt" className="block text-sm font-medium text-primary mb-1">O que pretende</label>
                                    <textarea
                                        id="studio_prompt"
                                        className={cn(fieldClass({ multiline: true }), "w-full")}
                                        rows={4}
                                        maxLength={2000}
                                        placeholder="Ex.: Post a anunciar a nova moradia, com luz de fim de tarde e espaço livre para um título."
                                        aria-describedby="studio_prompt_help"
                                        value={form.prompt}
                                        onChange={(e) => setForm((f) => ({ ...f, prompt: e.target.value }))}
                                    />
                                    {/* LF-1912 — descreve-se a imagem (não uma pergunta), e o texto dentro dela pode sair com erros. */}
                                    <p id="studio_prompt_help" className="text-xs text-neutral-500 mt-1">
                                        Descreva a imagem que quer (cena, ambiente, o que deve aparecer), não uma pergunta. O texto escrito dentro da imagem pode sair com erros: peça pouco texto e reveja-o antes de publicar.
                                    </p>
                                    {form.house_id && (
                                        <p className="text-xs text-neutral-500 mt-1">
                                            Os dados da casa (tipologia, área, zona) e a primeira fotografia entram no pedido. A morada, o preço e o proprietário não.
                                        </p>
                                    )}
                                </div>

                                <label className="flex items-center gap-2 text-sm text-primary cursor-pointer">
                                    <input
                                        type="checkbox"
                                        checked={form.include_mida}
                                        onChange={(e) => setForm((f) => ({ ...f, include_mida: e.target.checked }))}
                                    />
                                    Incluir a Mida
                                </label>

                                {error && <p className="text-sm text-red-700" role="alert">{error}</p>}

                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <p className="text-xs text-neutral-600">
                                        Este mês: {used} de {quota.monthly} imagens usadas ({left} disponíveis).
                                    </p>
                                    <PrimaryButton disabled={busy || form.prompt.trim().length < 3 || left === 0}>
                                        Gerar imagens
                                    </PrimaryButton>
                                </div>
                            </form>
                        )}

                        <h2 className="text-xl font-bold text-primary mb-3">O meu histórico</h2>
                        {history.length === 0 ? (
                            <div className="bg-white rounded-lg shadow-sm p-6 text-center text-neutral-600">
                                Ainda não gerou imagens.
                            </div>
                        ) : (
                            <ul className="space-y-4">
                                {history.map((item) => (
                                    <HistoryItem
                                        key={item.id}
                                        item={item}
                                        busy={busy}
                                        canGenerate={available}
                                        onRegenerate={regenerate}
                                        onEdit={edit}
                                        onDelete={remove}
                                    />
                                ))}
                            </ul>
                        )}
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}
