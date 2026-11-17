// LF-100369 D4 — quando a seguradora falha num simulador PÚBLICO, o visitante
// ficava num beco: «Dados não disponíveis» e mais nada, e a lead perdia-se (a
// lead só nasce de uma simulação bem-sucedida). Agora o painel de erro leva ao
// formulário de contacto que cria a lead: o do microsite de onde veio, ou o
// «Fale connosco» de /sobre (lead do Centro de Leads). Nos simuladores
// internos (equipa com login) não há nada a oferecer: devolve null.
export function simulatorFailureContact({ isPublic, consultor, aboutUrl }) {
    if (!isPublic) return null;
    if (consultor?.slug) {
        return {
            href: `/consultor/${encodeURIComponent(consultor.slug)}#contacto`,
            label: consultor.name ? `Pedir contacto a ${consultor.name}` : "Pedir contacto ao consultor",
        };
    }
    return { href: `${aboutUrl}#contact`, label: "Pedir que um consultor me contacte" };
}
