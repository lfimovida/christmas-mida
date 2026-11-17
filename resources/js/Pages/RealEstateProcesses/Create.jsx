import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router, useForm } from "@inertiajs/react";
import { useMemo, useState } from "react";
import { FaArrowLeft, FaSearch, FaSpinner } from "react-icons/fa";
import PrimaryButton from "@/Components/PrimaryButton";
import TextInput from "@/Components/TextInput";
import InputError from "@/Components/InputError";
import { matchesPersonQuery } from "@/lib/personSearch";
import { PRIORITY_META, PRIORITY_ORDER, formatPrice } from "@/lib/realEstateProcess";
import { enterDoesNotSubmit } from "@/lib/enterDoesNotSubmit";

const PROPERTY_TYPES = ["Apartamento T0", "Apartamento T1", "Apartamento T2", "Apartamento T3", "Apartamento T4+", "Moradia T2", "Moradia T3", "Moradia T4", "Moradia T5+", "Terreno", "Loja / Escritório", "Armazém", "Quinta", "Outro"];

function Field({ label, error, children, required = false }) {
    return (
        <div>
            <label className="block text-sm font-bold text-neutral-800 mb-2">{label}{required && " *"}</label>
            {children}
            <InputError message={error} />
        </div>
    );
}

/**
 * «+ Criar Processo» (o ecrã que o XD ainda não tem — Margarida entrega-o
 * sexta): proprietário + imóvel (novo ou já registado em /imobiliario) +
 * prioridade, e «em nome de» para quem gere uma estrutura.
 */
export default function Create({ auth, users = [], houses = [] }) {
    const [userQuery, setUserQuery] = useState("");
    const [houseQuery, setHouseQuery] = useState("");
    const { data, setData, post, processing, errors, clearErrors } = useForm({
        creator_id: null,
        owner_name: "", owner_email: "", owner_phone: "", owner_nif: "",
        priority: "media",
        house_mode: "new",
        house_id: "",
        house: { location: "", city: "", district: "", postal_code: "", property_type: "", price: "", area: "", bedrooms: "", bathrooms: "", listing_type: "buy", description: "" },
        notes: "",
    });

    const filteredUsers = useMemo(() => (userQuery.trim() ? users.filter((u) => matchesPersonQuery(u, userQuery)) : users), [users, userQuery]);
    const filteredHouses = useMemo(() => {
        const q = houseQuery.trim().toLowerCase();
        return q ? houses.filter((h) => h.label.toLowerCase().includes(q)) : houses;
    }, [houses, houseQuery]);

    // Editing a field clears its server error: the message was about the value
    // that was there, and a filled field still saying «é obrigatória» is a
    // sentence about a state that no longer exists.
    const set = (key, value) => { setData(key, value); clearErrors(key); };
    const setHouse = (key, value) => { setData("house", { ...data.house, [key]: value }); clearErrors(`house.${key}`); };
    const submit = (e) => { e.preventDefault(); post(route("real-estate.process.store")); };

    return (
        <AuthenticatedLayout bgColor="bg-secondary" user={auth.user} header={<h2 className="font-semibold text-xl text-neutral-900 leading-tight">Criar Processo de Imobiliário</h2>}>
            <Head title="Criar Processo de Imobiliário" />
            <div className="pt-6 sm:pt-8 md:pt-12 px-2 sm:px-6 md:px-12 lg:px-20 xl:px-40 bg-secondary min-h-screen pb-16">
                <section className="mb-6">
                    <button onClick={() => router.visit(route("real-estate.processes"))} className="flex items-center gap-2 text-primary hover:text-primary/80 mb-4"><FaArrowLeft /><span>Voltar</span></button>
                    <h1 className="font-black text-3xl sm:text-4xl lg:text-5xl text-primary">Criar Processo</h1>
                    <p className="text-accent-ink font-bold text-lg mt-1">Imobiliário</p>
                </section>

                <section className="bg-white rounded-2xl p-6 sm:p-8 shadow-sm max-w-4xl mx-auto">
                    {/* LF-100730 — só o botão «Criar Processo» cria o processo; Enter num campo não. */}
                    <form onSubmit={submit} onKeyDown={enterDoesNotSubmit} className="space-y-8">
                        {errors.error && (
                            <div className="rounded-lg bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-800" role="alert">
                                <p className="font-medium">Não foi possível criar o processo</p><p className="mt-1">{errors.error}</p>
                            </div>
                        )}

                        {users.length > 0 && (
                            <div>
                                <h3 className="text-primary font-bold text-lg mb-2">Em nome de</h3>
                                <p className="text-sm text-neutral-700 mb-4">Opcionalmente, associa este processo a um consultor da tua estrutura. Sem escolha, fica em teu nome.</p>
                                <div className="flex items-center rounded-full bg-white px-4 py-2 border border-neutral-200 focus-within:border-primary mb-3">
                                    <input type="text" className="flex-1 bg-transparent border-none outline-none text-neutral-900 placeholder-neutral-600 focus:ring-0" placeholder="Pesquisar por nome ou email..." value={userQuery} onChange={(e) => setUserQuery(e.target.value)} />
                                    <FaSearch className="w-4 h-4 text-accent-ink" />
                                </div>
                                <div className="max-h-56 overflow-y-auto border border-neutral-100 rounded-lg p-3 space-y-1">
                                    <label className="flex items-center cursor-pointer hover:bg-neutral-50 p-2 rounded-lg">
                                        <input type="radio" name="creator_id" checked={!data.creator_id} onChange={() => set("creator_id", null)} className="mr-3" />
                                        <span className="text-sm font-medium text-neutral-800">Em meu nome</span>
                                    </label>
                                    {filteredUsers.map((u) => (
                                        <label key={u.id} className="flex items-center cursor-pointer hover:bg-neutral-50 p-2 rounded-lg">
                                            <input type="radio" name="creator_id" checked={data.creator_id == u.id} onChange={() => set("creator_id", u.id)} className="mr-3" />
                                            <span className="text-sm font-medium text-neutral-800">{u.name}</span>{u.email && <span className="text-xs text-neutral-600 ml-2">({u.email})</span>}
                                        </label>
                                    ))}
                                </div>
                                <InputError message={errors.creator_id} />
                            </div>
                        )}

                        <div>
                            <h3 className="text-primary font-bold text-lg mb-4">Proprietário do Imóvel</h3>
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <Field label="Nome Completo" required error={errors.owner_name}><TextInput value={data.owner_name} onChange={(e) => set("owner_name", e.target.value)} className="w-full" required /></Field>
                                <Field label="NIF" error={errors.owner_nif}><TextInput inputMode="numeric" maxLength={9} value={data.owner_nif} onChange={(e) => set("owner_nif", e.target.value.replace(/\D/g, ""))} className="w-full" /></Field>
                                <Field label="Contacto" error={errors.owner_phone}><TextInput value={data.owner_phone} onChange={(e) => set("owner_phone", e.target.value)} className="w-full" /></Field>
                                <Field label="Email" error={errors.owner_email}><TextInput type="email" value={data.owner_email} onChange={(e) => set("owner_email", e.target.value)} className="w-full" /></Field>
                            </div>
                            <p className="text-xs text-neutral-600 mt-2">O email é necessário para enviar o pedido RGPD e os lembretes ao proprietário.</p>
                        </div>

                        <div>
                            <h3 className="text-primary font-bold text-lg mb-4">Imóvel</h3>
                            <div className="flex flex-wrap gap-4 mb-4">
                                {[["new", "Registar imóvel novo"], ["existing", "Imóvel já registado"]].map(([v, l]) => (
                                    <label key={v} className="flex items-center gap-2 cursor-pointer text-sm font-medium text-neutral-800">
                                        <input type="radio" name="house_mode" checked={data.house_mode === v} onChange={() => setData("house_mode", v)} /> {l}
                                    </label>
                                ))}
                            </div>

                            {data.house_mode === "existing" ? (
                                <div>
                                    <div className="flex items-center rounded-full bg-white px-4 py-2 border border-neutral-200 focus-within:border-primary mb-3">
                                        <input type="text" className="flex-1 bg-transparent border-none outline-none text-neutral-900 placeholder-neutral-600 focus:ring-0" placeholder="Pesquisar por morada ou tipologia..." value={houseQuery} onChange={(e) => setHouseQuery(e.target.value)} />
                                        <FaSearch className="w-4 h-4 text-accent-ink" />
                                    </div>
                                    <div className="max-h-64 overflow-y-auto border border-neutral-100 rounded-lg p-3 space-y-1">
                                        {filteredHouses.length === 0 && <p className="text-neutral-600 text-sm text-center py-4">Nenhum imóvel disponível sem processo ativo.</p>}
                                        {filteredHouses.map((h) => (
                                            <label key={h.id} className="flex items-center justify-between cursor-pointer hover:bg-neutral-50 p-2 rounded-lg gap-3">
                                                <span className="flex items-center gap-3 min-w-0"><input type="radio" name="house_id" checked={String(data.house_id) === String(h.id)} onChange={() => set("house_id", h.id)} /><span className="text-sm text-neutral-800 truncate">{h.label}</span></span>
                                                <span className="text-xs text-neutral-600 flex-shrink-0">{formatPrice(h.price)}</span>
                                            </label>
                                        ))}
                                    </div>
                                    <InputError message={errors.house_id} />
                                </div>
                            ) : (
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <div className="md:col-span-2"><Field label="Morada" required error={errors["house.location"]}><TextInput value={data.house.location} onChange={(e) => setHouse("location", e.target.value)} className="w-full" /></Field></div>
                                    <Field label="Localidade" required error={errors["house.city"]}><TextInput value={data.house.city} onChange={(e) => setHouse("city", e.target.value)} className="w-full" /></Field>
                                    <Field label="Freguesia / Zona" error={errors["house.district"]}><TextInput value={data.house.district} onChange={(e) => setHouse("district", e.target.value)} className="w-full" /></Field>
                                    <Field label="Código-postal" error={errors["house.postal_code"]}><TextInput value={data.house.postal_code} onChange={(e) => setHouse("postal_code", e.target.value)} className="w-full" placeholder="0000-000" /></Field>
                                    <Field label="Tipologia" required error={errors["house.property_type"]}>
                                        <input list="re-property-types" value={data.house.property_type} onChange={(e) => setHouse("property_type", e.target.value)} className="rounded-full w-full bg-primary-light text-black border-none focus:ring-0" />
                                        <datalist id="re-property-types">{PROPERTY_TYPES.map((t) => <option key={t} value={t} />)}</datalist>
                                    </Field>
                                    <Field label="Preço (€)" required error={errors["house.price"]}><TextInput type="number" step="0.01" min="0" value={data.house.price} onChange={(e) => setHouse("price", e.target.value)} className="w-full" /></Field>
                                    <Field label="Área Bruta (m²)" required error={errors["house.area"]}><TextInput type="number" step="0.01" min="0" value={data.house.area} onChange={(e) => setHouse("area", e.target.value)} className="w-full" /></Field>
                                    <Field label="Quartos" error={errors["house.bedrooms"]}><TextInput type="number" min="0" value={data.house.bedrooms} onChange={(e) => setHouse("bedrooms", e.target.value)} className="w-full" /></Field>
                                    <Field label="Casas de Banho" error={errors["house.bathrooms"]}><TextInput type="number" min="0" value={data.house.bathrooms} onChange={(e) => setHouse("bathrooms", e.target.value)} className="w-full" /></Field>
                                    <Field label="Finalidade" error={errors["house.listing_type"]}>
                                        <select value={data.house.listing_type} onChange={(e) => setHouse("listing_type", e.target.value)} className="rounded-full w-full bg-primary-light text-black border-none focus:ring-0"><option value="buy">Venda</option><option value="rent">Arrendamento</option></select>
                                    </Field>
                                    <div className="md:col-span-2"><Field label="Descrição" error={errors["house.description"]}><textarea rows={3} value={data.house.description} onChange={(e) => setHouse("description", e.target.value)} className="rounded-2xl w-full bg-primary-light text-black border-none focus:ring-0 resize-none" /></Field></div>
                                </div>
                            )}
                        </div>

                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <Field label="Prioridade" error={errors.priority}>
                                <div className="flex flex-wrap gap-3">
                                    {PRIORITY_ORDER.map((p) => (
                                        <label key={p} className={`flex items-center gap-2 px-3 py-2 rounded-full border cursor-pointer text-sm ${data.priority === p ? "border-primary bg-primary/5 font-bold" : "border-neutral-100"}`}>
                                            <input type="radio" name="priority" className="sr-only" checked={data.priority === p} onChange={() => set("priority", p)} />
                                            <span className={`w-3 h-3 rounded-full ${PRIORITY_META[p].bg}`} />{PRIORITY_META[p].label}
                                        </label>
                                    ))}
                                </div>
                            </Field>
                            <Field label="Notas sobre o processo" error={errors.notes}><textarea rows={3} value={data.notes} onChange={(e) => set("notes", e.target.value)} className="rounded-2xl w-full bg-primary-light text-black border-none focus:ring-0 resize-none" placeholder="Insere aqui as tuas observações..." /></Field>
                        </div>

                        <div className="flex gap-4 pt-2">
                            <button type="button" onClick={() => router.visit(route("real-estate.processes"))} className="flex-1 bg-neutral-100 text-neutral-800 px-6 py-2 rounded-full text-sm font-medium hover:bg-neutral-200">Cancelar</button>
                            <PrimaryButton type="submit" disabled={processing} className="flex-1">{processing ? <><FaSpinner className="animate-spin inline mr-2" />A criar...</> : "Criar Processo"}</PrimaryButton>
                        </div>
                    </form>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
