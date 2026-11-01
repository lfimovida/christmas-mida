import { useState } from "react";
import axios from "axios";
import Modal from "@/Components/Modal";
import { Button } from "@/Components/ui/button";

// LF-1394 — o diálogo das alterações em massa (Registos Internos e Organograma).
//
// Dois passos, sempre: «Rever» pede ao servidor o relatório pessoa a pessoa
// SEM gravar (dry_run) e só depois «Confirmar e Guardar» grava. Quem decide é
// o servidor: o relatório mostra o que ele aceita e recusa, com as mesmas
// regras da ficha / do arrastar. Uma linha recusada => nada é gravado.

/** O corpo do pedido; `dryRun` acrescenta dry_run. */
export function withDryRun(payload, dryRun) {
    return dryRun ? { ...payload, dry_run: true } : { ...payload };
}

/**
 * Do erro do axios para { message, rows }: 422 com relatório (rows), 422 de
 * validação (errors), 403, ou rede.
 */
export function describeError(error) {
    const status = error?.response?.status;
    const data = error?.response?.data ?? {};
    if (Array.isArray(data.rows)) {
        return { message: data.message ?? "Há pessoas que não podem ser alteradas. Nada foi gravado.", rows: data.rows };
    }
    if (data.errors) {
        const first = Object.values(data.errors).flat()[0];
        return { message: first ?? data.message ?? "Pedido inválido.", rows: null };
    }
    if (status === 403) {
        return { message: data.message || "Não tem permissão para esta alteração.", rows: null };
    }
    return { message: "Não foi possível contactar o servidor. Nada foi gravado.", rows: null };
}

/** Quantas linhas mudam, quantas ficam iguais, quantas falham. */
export function summarizeRows(rows = []) {
    return rows.reduce(
        (acc, row) => {
            if (!row.ok) acc.failed += 1;
            else if ((row.changes ?? []).length > 0) acc.changing += 1;
            else acc.unchanged += 1;
            return acc;
        },
        { changing: 0, unchanged: 0, failed: 0 }
    );
}

export function ReportRows({ rows }) {
    return (
        <ul className="flex flex-col divide-y divide-neutral-100 rounded-2xl border border-neutral-100 max-h-80 overflow-auto">
            {rows.map((row) => (
                <li key={row.id} className={`p-3 text-sm ${row.ok ? "" : "bg-red-50"}`}>
                    <p className="font-semibold text-neutral-900">
                        {row.name ?? `#${row.id}`}
                        {!row.ok && <span className="ml-2 text-xs font-bold text-red-800">Recusado</span>}
                    </p>
                    {row.error && <p className="text-red-800">{row.error}</p>}
                    {(row.changes ?? []).map((c) => (
                        <p key={c} className="text-neutral-700">{c}</p>
                    ))}
                    {(row.warnings ?? []).map((w) => (
                        <p key={w} className="text-amber-800">{w}</p>
                    ))}
                </li>
            ))}
        </ul>
    );
}

/**
 * @param {object} props
 * @param {boolean} props.show
 * @param {() => void} props.onClose
 * @param {string} props.title
 * @param {number} props.count            pessoas selecionadas
 * @param {string} props.url
 * @param {"post"|"patch"} props.method
 * @param {object} props.payload          o pedido (sem dry_run)
 * @param {boolean} props.ready           o formulário está completo
 * @param {(message: string) => void} props.onDone
 * @param {React.ReactNode} props.children os campos do formulário
 */
export default function BulkChangeDialog({ show, onClose, title, count, url, method = "post", payload, ready, onDone, children }) {
    const [report, setReport] = useState(null); // { message, rows, ok }
    const [busy, setBusy] = useState(false);

    const reset = () => {
        setReport(null);
        setBusy(false);
    };

    const close = () => {
        if (busy) return;
        reset();
        onClose();
    };

    const send = async (dryRun) => {
        setBusy(true);
        try {
            const { data } = await axios[method](url, withDryRun(payload, dryRun));
            if (dryRun) {
                setReport({ message: data.message, rows: data.rows ?? [], ok: true });
                setBusy(false);
            } else {
                reset();
                onDone(data.message);
            }
        } catch (error) {
            const { message, rows } = describeError(error);
            setReport({ message, rows: rows ?? [], ok: false });
            setBusy(false);
        }
    };

    const summary = summarizeRows(report?.rows);

    return (
        <Modal show={show} onClose={close} closeable={!busy} maxWidth="lg" labelledBy="bulk-change-title" panelClassName="mb-0 p-6 flex flex-col gap-y-4">
            <div>
                <h2 id="bulk-change-title" className="text-primary text-lg font-black">{title}</h2>
                <p className="text-sm text-neutral-600">
                    {count === 1 ? "1 pessoa selecionada." : `${count} pessoas selecionadas.`}
                </p>
            </div>

            {!report && <div className="flex flex-col gap-y-3">{children}</div>}

            {report && (
                <div className="flex flex-col gap-y-3">
                    <p className={`text-sm font-semibold ${report.ok ? "text-neutral-800" : "text-red-800"}`} role={report.ok ? undefined : "alert"}>
                        {report.message}
                    </p>
                    {report.ok && summary.changing === 0 && (
                        <p className="text-sm text-neutral-600">Ninguém muda: não há nada para gravar.</p>
                    )}
                    {report.rows.length > 0 && <ReportRows rows={report.rows} />}
                </div>
            )}

            <div className="flex justify-end gap-3 pt-2">
                {report ? (
                    <Button variant="secondary" type="button" disabled={busy} onClick={() => setReport(null)}>
                        Voltar
                    </Button>
                ) : (
                    <Button variant="secondary" type="button" disabled={busy} onClick={close}>
                        Cancelar
                    </Button>
                )}
                {!report && (
                    <Button variant="primary" type="button" disabled={busy || !ready} onClick={() => send(true)}>
                        {busy ? "A verificar..." : "Rever alterações"}
                    </Button>
                )}
                {report?.ok && summary.changing > 0 && (
                    <Button variant="primary" type="button" disabled={busy} onClick={() => send(false)}>
                        {busy ? "A guardar..." : "Confirmar e Guardar"}
                    </Button>
                )}
            </div>
        </Modal>
    );
}
