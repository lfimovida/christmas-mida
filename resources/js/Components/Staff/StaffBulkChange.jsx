import { useState } from "react";
import BulkChangeDialog from "@/Components/Staff/BulkChangeDialog";
import { cn } from "@/lib/utils";

// LF-1394 — alteração em massa nos Registos Internos: o cargo e/ou o
// supervisor de várias pessoas numa só ação.
//
// A confirmação do supervisor do LF-1362 aplica-se aqui: quem pode mudar o
// supervisor (o CEO) tem de dizer, ao mudar o cargo, se cada pessoa mantém o
// supervisor atual ou passa para outro — o «Rever» só acende com essa escolha.
// Os outros papéis não mudam o supervisor na ficha, e aqui também não.

export const KEEP = "keep";
export const CHANGE = "change";

/** O corpo do POST /equipa/alteracao-em-massa. */
export function staffBulkPayload({ ids, roleId, supervisorMode, supervisorId }) {
    const payload = { user_ids: ids };
    if (roleId) payload.role = Number(roleId);
    if (supervisorMode === CHANGE) {
        payload.change_supervisor = true;
        payload.supervisor = supervisorId ? Number(supervisorId) : null;
    }
    return payload;
}

/** O formulário está completo (LF-1362: com cargo novo, o supervisor é confirmado). */
export function staffBulkReady({ ids, roleId, supervisorMode, canSupervisor }) {
    if (!ids?.length) return false;
    if (!canSupervisor) return !!roleId;
    if (roleId) return supervisorMode === KEEP || supervisorMode === CHANGE;
    return supervisorMode === CHANGE;
}

const fieldClass = "mt-1 w-full rounded-full border border-neutral-300 px-4 py-2 text-sm";

export default function StaffBulkChange({ show, onClose, ids, bulkChange, onDone }) {
    const [roleId, setRoleId] = useState("");
    const [supervisorMode, setSupervisorMode] = useState(null);
    const [supervisorId, setSupervisorId] = useState("");

    const canRole = bulkChange?.canRole === true;
    const canSupervisor = bulkChange?.canSupervisor === true;

    const resetAndClose = () => {
        setRoleId("");
        setSupervisorMode(null);
        setSupervisorId("");
        onClose();
    };

    return (
        <BulkChangeDialog
            show={show}
            onClose={resetAndClose}
            title="Alteração em massa"
            count={ids.length}
            url={route("staff.bulk-update")}
            method="post"
            payload={staffBulkPayload({ ids, roleId, supervisorMode, supervisorId })}
            ready={staffBulkReady({ ids, roleId, supervisorMode, canSupervisor })}
            onDone={(message) => {
                setRoleId("");
                setSupervisorMode(null);
                setSupervisorId("");
                onDone(message);
            }}
        >
            {canRole && (
                <div className="flex flex-col">
                    <label htmlFor="bulk-role" className="text-sm text-neutral-700">Cargo novo</label>
                    <select id="bulk-role" value={roleId} onChange={(e) => setRoleId(e.target.value)} className={fieldClass}>
                        <option value="">Manter o cargo de cada pessoa</option>
                        {(bulkChange.roles ?? []).map((role) => (
                            <option key={role.id} value={role.id}>{role.display_name ?? role.name}</option>
                        ))}
                    </select>
                </div>
            )}

            {canSupervisor && (
                <fieldset className="flex flex-col gap-y-2">
                    <legend className="text-sm text-neutral-700">
                        {roleId ? "Confirme o supervisor" : "Supervisor"}
                    </legend>
                    <label className="flex min-h-11 sm:min-h-0 items-center gap-2 text-sm text-neutral-800">
                        <input type="radio" name="bulk-supervisor-mode" checked={supervisorMode === KEEP} onChange={() => setSupervisorMode(KEEP)} />
                        Cada pessoa mantém o supervisor atual
                    </label>
                    <label className="flex min-h-11 sm:min-h-0 items-center gap-2 text-sm text-neutral-800">
                        <input type="radio" name="bulk-supervisor-mode" checked={supervisorMode === CHANGE} onChange={() => setSupervisorMode(CHANGE)} />
                        Todas passam para o supervisor:
                    </label>
                    <select
                        aria-label="Supervisor novo"
                        value={supervisorId}
                        disabled={supervisorMode !== CHANGE}
                        onChange={(e) => setSupervisorId(e.target.value)}
                        className={cn(fieldClass, supervisorMode !== CHANGE && "opacity-50")}
                    >
                        <option value="">Sem Supervisor(a) atribuído(a)</option>
                        {(bulkChange.supervisors ?? []).map((person) => (
                            <option key={person.id} value={person.id}>
                                {person.name}{person.role ? ` - ${person.role}` : ""}
                            </option>
                        ))}
                    </select>
                </fieldset>
            )}

            <p className="text-xs text-neutral-600">
                Antes de gravar vê o que muda em cada pessoa. Se alguma não puder ser alterada, nada é gravado.
            </p>
        </BulkChangeDialog>
    );
}
