/**
 * Integridade do detalhe de um processo de crédito (LF-100125).
 *
 * Um processo de crédito pode chegar à página de detalhe SEM linha em
 * `funding_proposals` (importação, criação falhada a meio, registo apagado)
 * ou com a linha mas SEM nenhum titular. Depois do fix do 500, a página abre
 * — mas sem este aviso abre "normal": «Nome do 1° Titular: N/A», um botão
 * «Editar» que não guarda nada e um «Adicionar 2.º Titular» que recusa com
 * uma mensagem que não explica o problema. O banner de estado da página
 * (RGPD/documentos) é construído a partir de `rgpdConsentsByHolder`, que
 * nestes casos está vazio, por isso também não dizia nada.
 *
 * Esta função decide o banner de integridade a mostrar ANTES de qualquer
 * outro: um problema de dados tem de ser ruidoso para a gestora, não
 * silencioso. Devolve `null` quando há pelo menos um titular.
 *
 * Só lógica pura (sem React) para poder ser testada com `node --test`.
 */

export const INTEGRITY_NO_DETAILS = 'no_details';
export const INTEGRITY_NO_HOLDERS = 'no_holders';

/**
 * @param {object} args
 * @param {object|null|undefined} args.fundingProposal  `proposal.fundingProposal` tal como vem do showDetail
 * @returns {null|{kind: string, tone: string, icon: string, title: string, message: string}}
 */
export function holdersIntegrityBanner({ fundingProposal } = {}) {
    const fp = fundingProposal || {};
    const holders = Array.isArray(fp.accountHolders) ? fp.accountHolders : [];

    if (holders.length > 0) {
        return null;
    }

    if (fp.id === null || fp.id === undefined) {
        return {
            kind: INTEGRITY_NO_DETAILS,
            tone: 'orange',
            icon: '⚠️',
            title: 'Processo sem ficha de financiamento',
            message:
                'Este processo de crédito não tem registo de financiamento (capital, tipo de crédito, titulares) '
                + '— ou não foi criado pela plataforma ou o registo foi apagado. Sem ele não é possível enviar o RGPD, '
                + 'pedir documentos, comunicar com os bancos nem gerar o relatório ao cliente. '
                + 'Pede à equipa técnica para repor o registo antes de trabalhar o processo.',
        };
    }

    return {
        kind: INTEGRITY_NO_HOLDERS,
        tone: 'orange',
        icon: '⚠️',
        title: 'Processo sem titulares',
        message:
            'Este processo não tem nenhum titular registado. Sem titular não há RGPD, pedido de documentos '
            + 'nem relatório ao cliente, e os cartões de titular abaixo ficam vazios. '
            + 'Pede à equipa técnica para repor os titulares antes de trabalhar o processo.',
    };
}

export const DOCS_LINE_PENDING = 'pending';
export const DOCS_LINE_COMPLETE = 'complete';

/**
 * Linha de estado dos documentos no cartão de um titular (LF-100332).
 *
 * O pedido de documentos pertence ao PROCESSO, não à ficha: se a ficha de
 * financiamento foi apagada depois de o cliente submeter, o pedido continua
 * lá, `submitted_at` preenchido, e o cartão do 1.º titular (que se desenha
 * sempre, mesmo vazio) mostrava «✅ Todos os documentos foram submetidos»
 * logo por baixo da faixa laranja «Processo sem ficha de financiamento». A
 * frase verde afirma que a documentação do titular está completa — sem ficha,
 * ou com ficha mas sem nenhum titular, não há titular a quem ela se refira,
 * por isso não se desenha.
 *
 * A linha âmbar (à espera / devolvido / faltam N) mantém-se: é um pedido
 * pendente e é verdade com ou sem ficha.
 *
 * @param {object} args
 * @param {object|null|undefined} args.fundingProposal  `proposal.fundingProposal` tal como vem do showDetail
 * @param {boolean} args.docsSubmitted
 * @param {number}  args.docsMissing
 * @returns {null|'pending'|'complete'}
 */
export function holderDocsStatusLine({ fundingProposal, docsSubmitted = false, docsMissing = 0 } = {}) {
    if (docsMissing > 0 || !docsSubmitted) {
        return DOCS_LINE_PENDING;
    }

    // Sem titular não há linha verde. Cobre os dois casos em que
    // holdersIntegrityBanner desenha uma faixa laranja: sem ficha (não há
    // ficha, logo não há titulares) e ficha sem nenhum titular (revisão do
    // #396). É a mesma regra que decide a faixa, por isso as duas não se
    // podem contradizer.
    const fp = fundingProposal || {};
    const holders = Array.isArray(fp.accountHolders) ? fp.accountHolders : [];
    if (holders.length === 0) {
        return null;
    }

    return DOCS_LINE_COMPLETE;
}

/**
 * LF-1461 — que botão a faixa âmbar «Documentos» oferece ao 1.º titular.
 *
 * «Reenviar Pedido» repete o pedido original e o servidor recusa-o quando o
 * cliente já submeteu («a documentação já foi submetida»). Com a submissão
 * feita e documentos em falta, o que existe é o lembrete («Lembrar cliente»),
 * que envia só o que falta. O lembrete é da gestão de crédito: quem não o
 * pode enviar não vê um botão que o servidor recusa.
 *
 * @returns {'resend'|'remind'|null}
 */
export function docsBannerAction({ docsSubmitted = false, docsMissing = 0, docsReturned = false, canRemind = false } = {}) {
    if (docsReturned) {
        return null;
    }
    if (!docsSubmitted) {
        return 'resend';
    }
    return docsMissing > 0 && canRemind ? 'remind' : null;
}
