// LF-100429 — a Designer 3D é externa e não é paga pela plataforma (RGPD,
// minimização): o Registo interno não lhe pede os dados de pagamento (data de
// nascimento, IBAN, NIF) nem os da estrutura comercial e das comissões. Quem
// decide é o servidor (StaffController::DESIGNER_OPTIONAL_FIELDS e
// DESIGNER_DISCARDED_ON_REGISTER); isto só esconde os campos no formulário.
export const VISUAL_DESIGNER_ROLE = '3D Designer';

/** O cargo escolhido (id, como o formulário o guarda) é o 3D Designer. */
export function isVisualDesignerRole(roles, roleId) {
    if (roleId === undefined || roleId === null || roleId === '') {
        return false;
    }

    return (roles ?? []).find((role) => String(role.id) === String(roleId))?.name === VISUAL_DESIGNER_ROLE;
}
