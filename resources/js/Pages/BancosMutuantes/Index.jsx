import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router, useForm } from "@inertiajs/react";
import { useRef, useState } from "react";
import Modal from "@/Components/Modal";
import { Button } from "@/Components/ui/button";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";
import { FaPlus, FaTrash, FaArrowLeft, FaChevronDown } from "react-icons/fa";

const DIAS = [
    "segunda-feira",
    "terça-feira",
    "quarta-feira",
    "quinta-feira",
    "sexta-feira",
    "sábado",
    "domingo",
];

// Brand styling used to render a wordmark fallback when the logo image is
// missing (public/img/bancos/{slug}.png). Keyed by the normalised bank name.
const KNOWN_BRANDS = {
    "caixa geral de depositos": { short: "CGD", fg: "#0072BC", cardBg: "#ffffff" },
    "banco bpi": { short: "BPI", fg: "#003DA5", cardBg: "#ffffff" },
    "bpi": { short: "BPI", fg: "#003DA5", cardBg: "#ffffff" },
    "santander": { short: "Santander", fg: "#EC0000", cardBg: "#ffffff" },
    "banco santander": { short: "Santander", fg: "#EC0000", cardBg: "#ffffff" },
    "uci": { short: "UCI", fg: "#E30613", cardBg: "#ffffff" },
    "credito agricola": { short: "CA", sub: "Crédito Agrícola", fg: "#009640", cardBg: "#ffffff" },
    "ca credito agricola": { short: "CA", sub: "Crédito Agrícola", fg: "#009640", cardBg: "#ffffff" },
    "bankinter": { short: "bankinter", fg: "#FF6200", cardBg: "#ffffff" },
};

const normalize = (s) =>
    (s || "")
        .toLowerCase()
        .normalize("NFD")
        .replace(/[̀-ͯ]/g, "")
        .replace(/\s+/g, " ")
        .trim();

// Shared field styles (matches the mock: pill-shaped light-grey inputs).
const PILL = "w-full bg-neutral-50 rounded-full px-5 py-3 text-neutral-800 placeholder-neutral-400 border-0 focus:ring-2 focus:ring-accent focus:bg-white transition-colors";
const PILL_SM = "w-full bg-neutral-50 rounded-full px-4 py-2 text-neutral-800 placeholder-neutral-400 border-0 focus:ring-2 focus:ring-accent focus:bg-white text-sm";
const TIME_PILL = "bg-neutral-50 rounded-full px-3 py-1.5 text-neutral-800 border-0 focus:ring-2 focus:ring-accent text-sm";
const DAY_SELECT = "appearance-none bg-transparent font-bold text-neutral-900 cursor-pointer focus:outline-none focus:ring-0 border-0 p-0 pr-1";

function BankCard({ bank, onClick }) {
    const brand = KNOWN_BRANDS[normalize(bank.bank_name)];
    // Show the brand wordmark by default; only swap to the logo image once it
    // has genuinely loaded. (A missing file at /img/bancos/*.png falls through to
    // Laravel and returns HTML, not a clean 404 — so onLoad is the reliable signal.)
    const [imgLoaded, setImgLoaded] = useState(false);
    const cardBg = imgLoaded ? "#ffffff" : brand?.cardBg || "#ffffff";
    // Scale the wordmark down for longer names so it never overflows the card.
    const shortLen = (brand?.short || "").length;
    const wordSize = shortLen <= 4 ? "text-5xl sm:text-6xl" : shortLen <= 7 ? "text-4xl" : "text-3xl";

    return (
        <button
            type="button"
            onClick={onClick}
            style={{ backgroundColor: cardBg }}
            className="rounded-full shadow-sm w-full max-w-[220px] aspect-square flex flex-col items-center justify-center p-7 cursor-pointer hover:shadow-lg transition-shadow"
        >
            {bank.logo && (
                <img
                    src={bank.logo}
                    alt={bank.bank_name}
                    onLoad={() => setImgLoaded(true)}
                    onError={() => setImgLoaded(false)}
                    className={imgLoaded ? "w-full h-full object-contain" : "hidden"}
                />
            )}
            {!imgLoaded && (
                brand ? (
                    <div className="flex flex-col items-center leading-tight w-full">
                        <span style={{ color: brand.fg }} className={`${wordSize} font-black whitespace-nowrap max-w-full`}>
                            {brand.short}
                        </span>
                        {brand.sub && (
                            <span style={{ color: brand.fg }} className="text-base font-semibold mt-1">
                                {brand.sub}
                            </span>
                        )}
                    </div>
                ) : (
                    <span className="text-center text-lg font-bold text-primary leading-tight">
                        {bank.bank_name}
                    </span>
                )
            )}
        </button>
    );
}

function SectionTitle({ children }) {
    return <h3 className="text-[15px] font-bold text-neutral-900 mb-3">{children}</h3>;
}

// Small logo box used by the edit form. Same guarded pattern as BankCard: the
// image stays hidden until it genuinely loads; otherwise we render the brand
// wordmark fallback (or the bank name) — never a broken image icon.
export function BankLogoBox({ src, name }) {
    const brand = KNOWN_BRANDS[normalize(name)];
    const [imgLoaded, setImgLoaded] = useState(false);

    return (
        <div className="w-24 h-24 rounded-2xl bg-neutral-50 border border-neutral-100 flex items-center justify-center overflow-hidden shrink-0">
            {src && (
                <img
                    src={src}
                    alt={name}
                    onLoad={() => setImgLoaded(true)}
                    onError={() => setImgLoaded(false)}
                    className={imgLoaded ? "w-full h-full object-contain p-2" : "hidden"}
                />
            )}
            {!(src && imgLoaded) && (
                brand ? (
                    <div className="flex flex-col items-center leading-tight w-full px-1">
                        <span style={{ color: brand.fg }} className="text-lg font-black whitespace-nowrap max-w-full truncate">
                            {brand.short}
                        </span>
                        {brand.sub && (
                            <span style={{ color: brand.fg }} className="text-xs font-semibold mt-0.5 text-center">
                                {brand.sub}
                            </span>
                        )}
                    </div>
                ) : name ? (
                    <span className="text-center text-xs font-bold text-primary leading-tight px-1">
                        {name}
                    </span>
                ) : (
                    <span className="text-neutral-600 text-xs text-center px-1">Sem foto</span>
                )
            )}
        </div>
    );
}

// LF-1102 — o horário por omissão de um formulário (o da empresa, ou o fixo).
const horarioFrom = (h) => ({
    diaDe: h?.diaDe || "segunda-feira",
    horaDe1: h?.horaDe1 || "09:00:00",
    horaDe2: h?.horaDe2 || "18:00:00",
    diaAte: h?.diaAte || "sexta-feira",
    horaAte1: h?.horaAte1 || "09:00:00",
    horaAte2: h?.horaAte2 || "18:00:00",
});

function HorarioFields({ horario, onChange, disabled = false }) {
    const set = (key, value) => onChange({ ...horario, [key]: value });
    return (
        <div className="flex flex-wrap items-center gap-2 text-sm text-neutral-700">
            <span>De</span>
            <select disabled={disabled} value={horario.diaDe} onChange={(e) => set("diaDe", e.target.value)} className={DAY_SELECT}>
                {DIAS.map((d) => <option key={d} value={d}>{d}</option>)}
            </select>
            <span>das</span>
            <input disabled={disabled} type="time" step="1" value={horario.horaDe1} onChange={(e) => set("horaDe1", e.target.value)} className={TIME_PILL} />
            <span>às</span>
            <input disabled={disabled} type="time" step="1" value={horario.horaDe2} onChange={(e) => set("horaDe2", e.target.value)} className={TIME_PILL} />
            <span>até</span>
            <select disabled={disabled} value={horario.diaAte} onChange={(e) => set("diaAte", e.target.value)} className={DAY_SELECT}>
                {DIAS.map((d) => <option key={d} value={d}>{d}</option>)}
            </select>
            <span>das</span>
            <input disabled={disabled} type="time" step="1" value={horario.horaAte1} onChange={(e) => set("horaAte1", e.target.value)} className={TIME_PILL} />
            <span>às</span>
            <input disabled={disabled} type="time" step="1" value={horario.horaAte2} onChange={(e) => set("horaAte2", e.target.value)} className={TIME_PILL} />
        </div>
    );
}

// LF-1102 — a camada do meio: o contacto habitual DESTA gestora para o banco.
// Vale por inteiro (nome + email + telefone) nos processos atribuídos a ela, por
// cima das predefinições da empresa; o que se escreve num processo continua a
// ganhar a ambos. Começa com os valores da empresa para a gestora só mudar o
// que difere; guardar igual à empresa (ou tudo vazio) repõe a empresa.
function MyBankContact({ bank }) {
    const mine = bank.mine;
    const { data, setData, patch, processing, errors, transform } = useForm({
        gestor_nome: (mine ? mine.gestor_nome : bank.gestor_nome) || "",
        gestor_contacto: (mine ? mine.gestor_contacto : bank.gestor_contacto) || "",
        email: (mine ? mine.email : bank.email) || "",
        ownHorario: !!mine?.horario,
        horario: horarioFrom(mine?.horario || bank.horario),
    });
    transform((d) => ({
        gestor_nome: d.gestor_nome,
        gestor_contacto: d.gestor_contacto,
        email: d.email,
        horario: d.ownHorario ? d.horario : null,
    }));

    const submit = (e) => {
        e.preventDefault();
        patch(route("bancos-mutuantes.update-mine", bank.id), { preserveScroll: true });
    };

    const resetToCompany = () => {
        router.patch(route("bancos-mutuantes.update-mine", bank.id), { gestor_nome: "", gestor_contacto: "", email: "", horario: null }, { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className="bg-white rounded-2xl shadow-sm p-6 sm:p-10 mb-8" aria-labelledby={`my-contact-${bank.id}`}>
            <h3 id={`my-contact-${bank.id}`} className="text-lg font-black text-primary uppercase mb-1">O meu contacto neste banco</h3>
            <p className="text-sm text-neutral-600 mb-6">
                {mine
                    ? "Estás a usar o teu contacto: vale nos processos atribuídos a ti, por cima das predefinições da empresa."
                    : "Estás a usar as predefinições da empresa. Se o teu gestor neste banco é outro, escreve-o aqui: vale só nos processos atribuídos a ti."}
                {" "}O que mudares dentro de um processo fica só nesse processo.
            </p>
            <div className="grid grid-cols-1 md:grid-cols-2 gap-x-8 gap-y-6 mb-6">
                <div>
                    <SectionTitle>Nome do gestor</SectionTitle>
                    <input aria-label="O meu gestor: nome" type="text" value={data.gestor_nome} onChange={(e) => setData("gestor_nome", e.target.value)} placeholder="Nome completo" className={PILL} />
                </div>
                <div>
                    <SectionTitle>Contacto do gestor</SectionTitle>
                    <input aria-label="O meu gestor: contacto" type="text" value={data.gestor_contacto} onChange={(e) => setData("gestor_contacto", e.target.value)} placeholder="Número telefónico" className={PILL} />
                </div>
                <div>
                    <SectionTitle>Email do gestor</SectionTitle>
                    <input aria-label="O meu gestor: email" type="email" value={data.email} onChange={(e) => setData("email", e.target.value)} placeholder="Email" className={PILL} />
                    {errors.email && <p className="mt-1 text-sm text-red-600">{errors.email}</p>}
                </div>
            </div>
            <label className="flex items-center gap-2 text-sm font-bold text-neutral-900 mb-3">
                <input type="checkbox" checked={data.ownHorario} onChange={(e) => setData("ownHorario", e.target.checked)} className="h-4 w-4 rounded-none border-neutral-400 text-accent-ink focus:ring-accent" />
                Horário de atendimento próprio
            </label>
            <div className="mb-6">
                <HorarioFields horario={data.horario} onChange={(h) => setData("horario", h)} disabled={!data.ownHorario} />
            </div>
            <div className="flex flex-wrap justify-end gap-3 border-t border-neutral-50 pt-6">
                {mine && (
                    <Button variant="secondary" type="button" onClick={resetToCompany} disabled={processing}>
                        Usar as predefinições da empresa
                    </Button>
                )}
                <Button variant="primary" type="submit" disabled={processing}>
                    {processing ? "A guardar…" : "Guardar o meu contacto"}
                </Button>
            </div>
        </form>
    );
}

function BankDetail({ bank, onBack, canEditCompany = false, hasPersonalLayer = false }) {
    const { data, setData, post, processing, errors } = useForm({
        // Sent as POST + _method: PHP does not parse multipart bodies on a real
        // PATCH, so a picked logo would arrive as an empty request (LF-1103).
        _method: "patch",
        bank_name: bank.bank_name || "",
        lf_internal_number: bank.lf_internal_number || "",
        gestor_nome: bank.gestor_nome || "",
        gestor_contacto: bank.gestor_contacto || "",
        email: bank.email || "",
        canal_preferencial: bank.canal_preferencial || "",
        logo: null,
        horario: horarioFrom(bank.horario),
        rates: (bank.rates || []).map((r) => ({
            tipo: r.tipo || "",
            anos: r.anos || "",
            valor: r.valor || "",
            observacoes: r.observacoes || "",
        })),
    });
    const [logoPreview, setLogoPreview] = useState(null);

    const pickLogo = (file) => {
        setData("logo", file || null);
        setLogoPreview(file ? URL.createObjectURL(file) : null);
    };

    const setRate = (i, key, value) =>
        setData("rates", data.rates.map((r, idx) => (idx === i ? { ...r, [key]: value } : r)));
    const addRate = () =>
        setData("rates", [...data.rates, { tipo: "", anos: "", valor: "", observacoes: "" }]);
    const removeRate = (i) => setData("rates", data.rates.filter((_, idx) => idx !== i));

    const submit = (e) => {
        e.preventDefault();
        post(route("bancos-mutuantes.update", bank.id), { forceFormData: true, preserveScroll: true });
    };

    const remove = () => {
        if (confirm("Remover este banco? Esta ação não pode ser anulada.")) {
            router.delete(route("bancos-mutuantes.destroy", bank.id));
        }
    };

    return (
        <>
        <div className="flex items-center justify-between mb-6">
            <button type="button" onClick={onBack} className="flex items-center gap-2 text-primary hover:text-accent-ink font-bold">
                <FaArrowLeft /> Voltar
            </button>
            {canEditCompany && (
                <button type="button" onClick={remove} className="flex items-center gap-2 text-red-600 hover:text-red-800 text-sm font-bold">
                    <FaTrash /> Remover banco
                </button>
            )}
        </div>
        {hasPersonalLayer && <MyBankContact key={`mine-${bank.id}-${JSON.stringify(bank.mine)}`} bank={bank} />}
        <form onSubmit={submit} className="bg-white rounded-2xl shadow-sm p-6 sm:p-10">
            {/* LF-1102 — a camada da empresa, rotulada. Só o CEO, o Administrativo
                e a Super Gestora a editam; para as gestoras é só leitura. */}
            <div className="mb-6">
                <h3 className="text-lg font-black text-primary uppercase">Predefinições da empresa</h3>
                <p className="text-sm text-neutral-600">
                    Valem em todos os processos cuja gestora não tem contacto próprio neste banco.
                    {!canEditCompany && " Só o CEO, o Administrativo e a Super Gestora as alteram."}
                </p>
            </div>
            <fieldset disabled={!canEditCompany} className="min-w-0">

            <div className="flex items-center gap-5 mb-10">
                <BankLogoBox key={logoPreview || bank.logo || "none"} src={logoPreview || bank.logo} name={data.bank_name} />
                <div className="flex-1">
                    <input
                        type="text"
                        value={data.bank_name}
                        onChange={(e) => setData("bank_name", e.target.value)}
                        className="w-full text-2xl sm:text-3xl font-black text-primary uppercase border-0 border-b-2 border-secondary focus:border-accent focus:ring-0 px-0"
                    />
                    {canEditCompany && (
                        <label className="inline-block mt-2 cursor-pointer text-sm text-accent-ink font-bold hover:underline">
                            {data.logo ? "Trocar foto" : "Alterar foto"}
                            <input type="file" accept="image/*" className="hidden" onChange={(e) => pickLogo(e.target.files?.[0])} />
                        </label>
                    )}
                    {errors.bank_name && <p className="mt-1 text-sm text-red-600">{errors.bank_name}</p>}
                    {errors.logo && <p className="mt-1 text-sm text-red-600">{errors.logo}</p>}
                </div>
            </div>

            {/* LF-1755: o número da L&F neste banco — vai em todos os emails da plataforma a este banco. */}
            <div className="w-full md:w-1/2 mb-8">
                <SectionTitle>Número interno L&amp;F</SectionTitle>
                <input
                    type="text"
                    aria-label="Número interno L&F"
                    value={data.lf_internal_number}
                    onChange={(e) => setData("lf_internal_number", e.target.value)}
                    placeholder="O número da L&F neste banco"
                    maxLength={64}
                    className={PILL}
                />
                <p className="mt-1 text-xs text-neutral-600">Vai em todos os emails da plataforma a este banco, no assunto logo a seguir ao número do processo.</p>
                {errors.lf_internal_number && <p className="mt-1 text-sm text-red-600">{errors.lf_internal_number}</p>}
            </div>

            {/* Gestor Comercial Responsável */}
            <div className="grid grid-cols-1 md:grid-cols-2 gap-x-8 gap-y-6 mb-8">
                <div>
                    <SectionTitle>Nome do Gestor Comercial Responsável</SectionTitle>
                    <input type="text" value={data.gestor_nome} onChange={(e) => setData("gestor_nome", e.target.value)} placeholder="Nome completo" className={PILL} />
                </div>
                <div>
                    <SectionTitle>Contacto do Gestor Comercial Responsável</SectionTitle>
                    <input type="text" value={data.gestor_contacto} onChange={(e) => setData("gestor_contacto", e.target.value)} placeholder="Número telefónico do GC" className={PILL} />
                </div>
                <div>
                    <SectionTitle>Email do Gestor Comercial Responsável</SectionTitle>
                    <input type="email" value={data.email} onChange={(e) => setData("email", e.target.value)} placeholder="Email do GC" className={PILL} />
                </div>
            </div>

            {/* Horário de atendimento */}
            <SectionTitle>Horário de atendimento</SectionTitle>
            <div className="mb-8">
                <HorarioFields horario={data.horario} onChange={(h) => setData("horario", h)} />
            </div>

            {/* Canal de Comunicação Preferencial */}
            <SectionTitle>Canal de Comunicação Preferencial</SectionTitle>
            <div className="relative w-full md:w-1/2 mb-10">
                <select
                    value={data.canal_preferencial}
                    onChange={(e) => setData("canal_preferencial", e.target.value)}
                    className={`${PILL} appearance-none bg-none pr-12 cursor-pointer`}
                >
                    <option value="">Whatsapp; Email;</option>
                    <option value="Whatsapp">Whatsapp</option>
                    <option value="Email">Email</option>
                </select>
                <FaChevronDown className="pointer-events-none absolute right-5 top-1/2 -translate-y-1/2 text-accent-ink text-sm" />
            </div>

            {/* Taxas Atuais */}
            <SectionTitle>Taxas Atuais</SectionTitle>
            <div className="overflow-x-auto mb-4">
                <table className="w-full border-separate border-spacing-y-2 text-sm">
                    <thead>
                        <tr className="text-left">
                            <th className="w-40 font-bold text-accent-ink pb-2">Tipo de Taxa</th>
                            <th className="w-32 font-bold text-accent-ink pb-2 text-center">Anos</th>
                            <th className="w-40 font-bold text-accent-ink pb-2 text-center">Valor</th>
                            <th className="font-bold text-accent-ink pb-2 text-center">Observações</th>
                            <th className="w-8"></th>
                        </tr>
                    </thead>
                    <tbody>
                        {data.rates.map((r, i) => (
                            <tr key={i}>
                                <td className="pr-3">
                                    <input type="text" value={r.tipo} onChange={(e) => setRate(i, "tipo", e.target.value)} placeholder="Tipo" className="w-full bg-transparent border-0 px-0 py-2 text-neutral-900 focus:ring-0 placeholder-neutral-600" />
                                </td>
                                <td className="pr-3">
                                    <input type="text" value={r.anos} onChange={(e) => setRate(i, "anos", e.target.value)} className={`${PILL_SM} text-center`} />
                                </td>
                                <td className="pr-3">
                                    <input type="text" value={r.valor} onChange={(e) => setRate(i, "valor", e.target.value)} className={`${PILL_SM} text-center`} />
                                </td>
                                <td className="pr-2">
                                    <input type="text" value={r.observacoes} onChange={(e) => setRate(i, "observacoes", e.target.value)} className={`${PILL_SM} text-center`} />
                                </td>
                                <td className="text-center">
                                    <button type="button" onClick={() => removeRate(i)} className="text-neutral-600 hover:text-red-500">
                                        <FaTrash size={12} />
                                    </button>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {canEditCompany && (
                <button type="button" onClick={addRate} className="flex items-center gap-1 text-primary hover:text-accent-ink text-sm font-bold mb-8">
                    <FaPlus size={12} /> Adiciona taxa
                </button>
            )}
            </fieldset>

            {canEditCompany && (
                <div className="flex justify-end gap-3 border-t border-neutral-50 pt-6">
                    <button type="button" onClick={onBack} className="px-6 py-2.5 rounded-full border border-neutral-200 text-neutral-700 font-bold hover:bg-neutral-50">
                        Cancelar
                    </button>
                    <Button variant="primary" type="submit" disabled={processing}>
                        {processing ? "A guardar…" : "Guardar predefinições da empresa"}
                    </Button>
                </div>
            )}
        </form>
        </>
    );
}

export default function BancosMutuantesIndex({ auth, banks = [], canEditCompany = false, hasPersonalLayer = false }) {
    const [selectedId, setSelectedId] = useState(null);
    const [adding, setAdding] = useState(false);
    const newNameRef = useRef(null);
    const [newName, setNewName] = useState("");
    const [newLogo, setNewLogo] = useState(null);
    const [newLogoPreview, setNewLogoPreview] = useState(null);
    const [newLogoError, setNewLogoError] = useState(null);

    const selected = banks.find((b) => b.id === selectedId) || null;

    const closeAdd = () => {
        setAdding(false);
        setNewName("");
        setNewLogo(null);
        setNewLogoPreview(null);
        setNewLogoError(null);
    };

    const pickLogo = (file) => {
        setNewLogo(file || null);
        setNewLogoPreview(file ? URL.createObjectURL(file) : null);
        setNewLogoError(null);
    };

    const addBank = (e) => {
        e.preventDefault();
        if (!newName.trim()) return;
        router.post(route("bancos-mutuantes.store"), { bank_name: newName.trim(), logo: newLogo }, {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => closeAdd(),
            onError: (errors) => setNewLogoError(errors.logo),
        });
    };

    return (
        <AuthenticatedLayout
            bgColor="bg-secondary"
            user={auth.user}
            header={<h2 className="font-semibold text-xl text-neutral-900 leading-tight">Gestão dos Bancos Mutuantes</h2>}
        >
            <Head title="Gestão dos Bancos Mutuantes" />
            <div className="pt-6 sm:pt-8 md:pt-12 px-2 sm:px-6 md:px-12 lg:px-20 xl:px-40 bg-secondary min-h-screen">
                {selected ? (
                    <>
                        <section className="mb-8">
                            <span className="uppercase font-black text-3xl sm:text-4xl md:text-5xl text-primary">
                                Gestão dos Bancos Mutuantes
                            </span>
                        </section>
                        <BankDetail bank={selected} onBack={() => setSelectedId(null)} canEditCompany={canEditCompany} hasPersonalLayer={hasPersonalLayer} />
                    </>
                ) : (
                    <div className="flex flex-col items-center pt-6 sm:pt-10 md:pt-16">
                        <h1 className="uppercase font-black text-3xl sm:text-4xl md:text-5xl text-primary text-center mb-10 sm:mb-14">
                            Gestão dos Bancos Mutuantes
                        </h1>

                        <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-5 sm:gap-8 justify-items-center mx-auto">
                            {banks.map((bank) => (
                                <BankCard key={bank.id} bank={bank} onClick={() => setSelectedId(bank.id)} />
                            ))}

                            {/* Adiciona um banco — só quem edita as predefinições da empresa (LF-1102) */}
                            {canEditCompany && (
                            <button
                                type="button"
                                onClick={() => setAdding(true)}
                                className="bg-white rounded-full shadow-sm w-full max-w-[220px] aspect-square flex flex-col items-center justify-center p-7 cursor-pointer hover:shadow-lg transition-shadow"
                            >
                                <FaPlus className="w-11 h-11 text-accent-ink mb-2" />
                                <span className="text-center text-lg font-bold text-accent-ink leading-tight">
                                    Adiciona<br />um banco
                                </span>
                            </button>
                            )}
                        </div>
                    </div>
                )}
            </div>

            {/* Add-bank modal — Modal partilhado (LF-100369 B4); Esc e clique fora = Cancelar */}
            <Modal
                show={adding}
                onClose={closeAdd}
                maxWidth="md"
                labelledBy="add-bank-title"
                initialFocus={newNameRef}
                panelClassName="mb-0"
            >
                    <form onSubmit={addBank} className="p-6">
                        <h3 id="add-bank-title" className="text-lg font-black text-primary uppercase mb-4">Adicionar banco</h3>

                        <label htmlFor="add-bank-name" className="block text-sm font-semibold text-neutral-600 mb-1">Nome do banco</label>
                        <input id="add-bank-name" ref={newNameRef} type="text" value={newName} onChange={(e) => setNewName(e.target.value)} placeholder="Ex.: Caixa Geral de Depósitos" className={cn(fieldClass(), "w-full mb-5")} />

                        <span className="block text-sm font-semibold text-neutral-600 mb-2">Foto do banco</span>
                        <div className="flex items-center gap-4 mb-6">
                            <div className="w-24 h-24 rounded-2xl bg-neutral-50 border border-neutral-200 flex items-center justify-center overflow-hidden shrink-0">
                                {newLogoPreview ? (
                                    <img src={newLogoPreview} alt="Pré-visualização" className="w-full h-full object-contain p-2" />
                                ) : (
                                    <span className="text-neutral-600 text-xs text-center px-1">Sem foto</span>
                                )}
                            </div>
                            <label className="cursor-pointer inline-flex items-center min-h-10 px-4 py-2 rounded-full border border-neutral-300 bg-white text-neutral-800 font-bold text-sm hover:bg-neutral-50 focus-within:ring-2 focus-within:ring-neutral-800 focus-within:ring-offset-2">
                                {newLogo ? "Trocar foto" : "Escolher foto"}
                                <input type="file" accept="image/*" className="sr-only" onChange={(e) => pickLogo(e.target.files?.[0])} />
                            </label>
                        </div>
                        {newLogoError && <p className="mb-4 text-sm text-red-600">{newLogoError}</p>}

                        <div className="flex justify-end gap-3">
                            <Button variant="secondary" type="button" onClick={closeAdd}>
                                Cancelar
                            </Button>
                            <Button type="submit" variant="primary">
                                Adicionar
                            </Button>
                        </div>
                    </form>
            </Modal>
        </AuthenticatedLayout>
    );
}
