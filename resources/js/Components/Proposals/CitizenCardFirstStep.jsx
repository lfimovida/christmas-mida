import { useEffect, useId, useState } from "react";
import axios from "axios";
import { MdOutlineFileUpload, MdPhotoCamera, MdDelete, MdCheckCircle } from "react-icons/md";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import {
    CC_FIRST_ACCEPT,
    CC_FIRST_LABELS,
    citizenCardDisplay,
    citizenCardFileProblem,
    citizenCardMarked,
    ofPerson,
    planCitizenCardFill,
} from "@/lib/ccFirst";

// LF-1556 — o passo «Cartão de Cidadão» no topo do formulário de cada pessoa
// da emissão, quando a leitura do CC está ativa (ccFirst.enabled, do servidor).

const READ_FAILED = "Não foi possível ler o Cartão de Cidadão. Preencha os dados manualmente.";

/**
 * The state the person form needs around the CC step: which stage shows
 * (the CC step first, then the form), the fields filled from the reading
 * («lido do CC»), the differences left for the consultant, and whether the
 * submit must carry the «verifiquei os dados lidos» confirmation.
 */
export function useCitizenCardFirst({ ccFirst, data, setData, fields, startWithForm = false }) {
    const enabled = !!ccFirst?.enabled;
    const hasFiles = !!(ccFirst?.files?.front || ccFirst?.files?.back);
    const [stage, setStage] = useState(enabled && !startWithForm && !hasFiles ? "cc" : "form");
    const [suggestions, setSuggestions] = useState(null);
    const [marks, setMarks] = useState({});
    const [conflicts, setConflicts] = useState({});

    const onRead = (read) => {
        const plan = planCitizenCardFill(data, read, fields);
        if (Object.keys(plan.fill).length) setData((prev) => ({ ...prev, ...plan.fill }));
        setSuggestions(read);
        setMarks(Object.fromEntries([...Object.keys(plan.fill), ...plan.same].map((f) => [f, true])));
        setConflicts(plan.conflicts);
        setStage("form");
    };

    const applyRead = (field) => {
        const read = conflicts[field]?.read;
        if (read === undefined) return;
        setData(field, typeof read === "number" ? read : String(read));
        setMarks((m) => ({ ...m, [field]: true }));
        setConflicts(({ [field]: _used, ...rest }) => rest);
    };

    const dismissConflict = (field) => setConflicts(({ [field]: _kept, ...rest }) => rest);

    const hasSuggestions = !!suggestions && Object.keys(suggestions).length > 0;

    return {
        enabled,
        stage,
        showForm: stage === "form",
        showStep: () => setStage("cc"),
        skip: () => setStage("form"),
        onRead,
        conflicts,
        applyRead,
        dismissConflict,
        marked: (field) => citizenCardMarked(field, marks, data, suggestions),
        // The server asks for the confirmation once a reading suggested
        // something for this person (also after a reload: ccFirst.suggested).
        reviewRequired: enabled && (hasSuggestions || !!ccFirst?.suggested),
    };
}

export function CcReadMark() {
    return (
        <span className="-mt-3 inline-flex w-fit items-center gap-1 rounded-full bg-neutral-100 px-2 py-0.5 text-xs font-medium text-neutral-700" data-cc-read-mark="">
            <MdCheckCircle aria-hidden="true" /> lido do CC — confirme
        </span>
    );
}

function SideSlot({ label, side, file, existing, onPick, onRemove, error, disabled }) {
    const inputId = useId();
    const cameraId = useId();
    const [preview, setPreview] = useState(null);

    useEffect(() => {
        if (!file || !file.type?.startsWith("image/")) {
            setPreview(null);
            return undefined;
        }
        const url = URL.createObjectURL(file);
        setPreview(url);
        return () => URL.revokeObjectURL(url);
    }, [file]);

    const name = file?.name ?? existing?.name ?? null;

    return (
        <div className="flex flex-1 flex-col gap-2 rounded-2xl border border-neutral-200 p-3" data-cc-side={side}>
            <span className="text-sm font-semibold uppercase text-neutral-800">{label}</span>
            <div className="flex aspect-[85/54] w-full items-center justify-center overflow-hidden rounded-lg bg-neutral-50">
                {preview ? (
                    <img src={preview} alt={`Pré-visualização: ${label.toLowerCase()}`} className="h-full w-full object-contain" />
                ) : name ? (
                    <span className="px-2 text-center text-sm text-neutral-700">{name}</span>
                ) : (
                    <MdOutlineFileUpload className="h-8 w-8 text-neutral-400" aria-hidden="true" />
                )}
            </div>
            <div className="flex flex-wrap gap-2">
                <label htmlFor={inputId} className="cursor-pointer rounded-full border border-neutral-200 px-3 py-1.5 text-xs font-semibold text-neutral-800">
                    {name ? "Substituir" : "Escolher ficheiro"}
                </label>
                <input id={inputId} type="file" accept={CC_FIRST_ACCEPT} className="sr-only" disabled={disabled}
                    onChange={(e) => { onPick(e.target.files?.[0] ?? null); e.target.value = ""; }} />
                {/* No telemóvel abre a câmara traseira; no computador é um seletor de imagem. */}
                <label htmlFor={cameraId} className="inline-flex cursor-pointer items-center gap-1 rounded-full border border-neutral-200 px-3 py-1.5 text-xs font-semibold text-neutral-800">
                    <MdPhotoCamera aria-hidden="true" /> Tirar fotografia
                </label>
                <input id={cameraId} type="file" accept="image/*" capture="environment" className="sr-only" disabled={disabled}
                    onChange={(e) => { onPick(e.target.files?.[0] ?? null); e.target.value = ""; }} />
                {file && (
                    <button type="button" onClick={onRemove} disabled={disabled} className="inline-flex items-center gap-1 rounded-full px-3 py-1.5 text-xs font-semibold text-neutral-700">
                        <MdDelete aria-hidden="true" /> Remover
                    </button>
                )}
            </div>
            {error && <p role="alert" className="text-xs text-red-600">{error}</p>}
        </div>
    );
}

/**
 * The CC step: front and back side by side (or one PDF with both faces),
 * the consultant's statement that the titular authorised the reading, and
 * «Ler o Cartão de Cidadão». The reading only fills the form below; the
 * consultant reviews it there.
 */
export default function CitizenCardFirstStep({ cc, ccFirst, personLabel = "o titular", genders = [] }) {
    const [front, setFront] = useState(null);
    const [back, setBack] = useState(null);
    const [errors, setErrors] = useState({});
    const [authorised, setAuthorised] = useState(false);
    const [reading, setReading] = useState(false);
    const [message, setMessage] = useState(null);
    const [files, setFiles] = useState(ccFirst?.files ?? { front: null, back: null });
    const authId = useId();

    if (!cc?.enabled) return null;

    const pick = (side, set) => (file) => {
        const problem = citizenCardFileProblem(file);
        setErrors((e) => ({ ...e, [side]: problem }));
        set(problem ? null : file);
    };

    const read = async () => {
        if (!front) {
            setErrors((e) => ({ ...e, front: "Carregue a frente do Cartão de Cidadão (ou o PDF com as duas faces)." }));
            return;
        }
        if (!authorised) {
            setErrors((e) => ({ ...e, authorised: "Confirme que o titular autorizou a leitura automática do Cartão de Cidadão." }));
            return;
        }
        const body = new FormData();
        body.append("step", ccFirst.step);
        body.append("front", front);
        if (back) body.append("back", back);
        body.append("holder_authorised", "1");
        setReading(true);
        setMessage(null);
        setErrors({});
        try {
            const { data } = await axios.post(route("proposal.cc-first.read"), body);
            setFiles(data.files ?? { front: null, back: null });
            setFront(null);
            setBack(null);
            if (data.message) setMessage(data.message);
            cc.onRead(data.suggestions ?? {});
        } catch (error) {
            const data = error?.response?.data;
            setMessage(typeof data?.message === "string" ? data.message : READ_FAILED);
        } finally {
            setReading(false);
        }
    };

    if (cc.stage === "cc") {
        return (
            <section aria-label="Cartão de Cidadão" className="mb-6 flex flex-col gap-4 rounded-2xl border border-neutral-200 p-4" data-cc-first-step="">
                <div>
                    <h3 className="font-bold text-primary">Cartão de Cidadão</h3>
                    <p className="mt-1 text-sm text-neutral-700">
                        Carregue a frente e o verso do Cartão de Cidadão {ofPerson(personLabel)} (ou um PDF com as duas faces).
                        Os dados lidos preenchem o formulário seguinte para confirmar.
                    </p>
                </div>
                <div className="flex flex-col gap-3 sm:flex-row">
                    <SideSlot label="Frente" side="front" file={front} existing={files.front} onPick={pick("front", setFront)} onRemove={() => setFront(null)} error={errors.front} disabled={reading} />
                    <SideSlot label="Verso" side="back" file={back} existing={files.back} onPick={pick("back", setBack)} onRemove={() => setBack(null)} error={errors.back} disabled={reading} />
                </div>
                <label htmlFor={authId} className="flex items-start gap-2 text-sm text-neutral-800">
                    <input id={authId} type="checkbox" checked={authorised} disabled={reading} onChange={(e) => setAuthorised(e.target.checked)} className="mt-0.5 accent-accent" />
                    Confirmo que {personLabel} autorizou a leitura automática do Cartão de Cidadão para preencher esta proposta.
                </label>
                {errors.authorised && <p role="alert" className="text-xs text-red-600">{errors.authorised}</p>}
                {reading && <p role="status" className="text-sm text-neutral-700">A ler o Cartão de Cidadão…</p>}
                {message && <p role="alert" className="text-sm text-neutral-800">{message}</p>}
                <div className="flex flex-wrap gap-2">
                    <PrimaryButton type="button" onClick={read} disabled={reading}>
                        {reading ? "A ler…" : "Ler o Cartão de Cidadão"}
                    </PrimaryButton>
                    <SecondaryButton type="button" onClick={cc.skip} disabled={reading}>
                        Continuar sem ler o CC
                    </SecondaryButton>
                </div>
            </section>
        );
    }

    return (
        <section aria-label="Cartão de Cidadão" className="mb-6 flex flex-col gap-2 rounded-2xl border border-neutral-200 p-4 text-sm text-neutral-800" data-cc-first-summary="">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <span>
                    {files.front || files.back
                        ? `Cartão de Cidadão carregado${files.front ? ` — frente: ${files.front.name}` : ""}${files.back ? `; verso: ${files.back.name}` : ""}.`
                        : "Cartão de Cidadão ainda não carregado (pode carregá-lo no último passo)."}
                </span>
                <button type="button" onClick={cc.showStep} className="rounded-full border border-neutral-200 px-3 py-1.5 text-xs font-semibold">
                    {files.front || files.back ? "Carregar de novo e ler" : "Carregar e ler o CC"}
                </button>
            </div>
            {message && <p role="alert">{message}</p>}
            <CitizenCardConflicts cc={cc} genders={genders} />
        </section>
    );
}

/** Values read that differ from what the consultant had typed: never overwritten without a click. */
export function CitizenCardConflicts({ cc, genders = [] }) {
    const fields = Object.keys(cc?.conflicts ?? {});
    if (!fields.length) return null;
    return (
        <div className="mt-2 rounded-lg bg-neutral-50 p-3" aria-label="Diferenças do Cartão de Cidadão">
            <p className="font-semibold">O Cartão de Cidadão diz outra coisa nestes campos:</p>
            <ul className="mt-1 flex flex-col gap-1">
                {fields.map((field) => (
                    <li key={field} className="flex flex-wrap items-center gap-2" data-cc-conflict={field}>
                        <span>
                            {CC_FIRST_LABELS[field] ?? field}: «{citizenCardDisplay(field, cc.conflicts[field].current, genders)}» no formulário,
                            «{citizenCardDisplay(field, cc.conflicts[field].read, genders)}» no CC.
                        </span>
                        <button type="button" onClick={() => cc.applyRead(field)} className="rounded-full border border-neutral-200 px-2 py-0.5 text-xs font-semibold">Usar o do CC</button>
                        <button type="button" onClick={() => cc.dismissConflict(field)} className="rounded-full px-2 py-0.5 text-xs font-semibold text-neutral-700">Manter</button>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/** The «verifiquei os dados lidos» box above the submit (the server refuses the step without it). */
export function CitizenCardReviewCheckbox({ cc, checked, onChange, error }) {
    const id = useId();
    if (!cc?.reviewRequired) return null;
    return (
        <div className="mt-4">
            <label htmlFor={id} className="flex items-start gap-2 text-sm text-neutral-800">
                <input id={id} type="checkbox" name="cc_read_reviewed" checked={!!checked} onChange={(e) => onChange(e.target.checked)} className="mt-0.5 accent-accent" />
                Confirmo que verifiquei os dados lidos do Cartão de Cidadão (campos marcados «lido do CC»).
            </label>
            {error && <p role="alert" className="mt-1 text-xs text-red-600">{error}</p>}
        </div>
    );
}
