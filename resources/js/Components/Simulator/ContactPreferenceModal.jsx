import { useState, useEffect, useRef, useCallback } from "react";
import Modal from "@/Components/Modal";
import TextInput from "@/Components/TextInput";
import MarketingConsentCheckbox from "@/Components/MarketingConsentCheckbox";
import { Button } from "@headlessui/react";
import { refreshCsrfToken } from "@/lib/csrfToken";

// LF-100310 — o ÚNICO sítio do atraso. O «Deseja ser contactado?» disparava aos
// 3 s, antes de alguém conseguir ler três cartões de plano («penso que aparece
// muito cedo, temos de dar mais tempo» — Francisco, 23/09). Vive aqui, e só
// aqui: os simuladores não passam atraso nenhum — quem monta o modal chama
// `useContactPreference`, e o temporizador é o desse hook. O modal não é
// fechável sem responder, e o temporizador só o abre uma vez por simulação:
// depois de respondido, só o botão «Quero ser contactado» o reabre.
export const CONTACT_PROMPT_DELAY_MS = 20_000;

// LF-100328 — as mensagens de falha do POST, no próprio modal. Antes o passo 1
// não desenhava erro nenhum: um «Não, obrigado» que falhasse (rede, 419, ou o
// limite de 10/min da rota) deixava o modal aberto, mudo e sem saída.
export const CONTACT_ERROR_GENERIC = "Não foi possível registar a sua resposta. Tente novamente.";
export const CONTACT_ERROR_TOO_MANY = "Demasiadas tentativas. Aguarde um momento e tente novamente.";
// A validação do Laravel (422 com `errors`) não traz `error`, e «tente
// novamente» com o mesmo email nunca resultava: o passo 2 não tem <form>, por
// isso «joao@» chega ao servidor e volta com `errors.email`.
export const CONTACT_ERROR_EMAIL = "O email indicado não é válido. Corrija-o e tente novamente.";
export const CONTACT_ERROR_PHONE = "O telefone indicado não é válido. Corrija-o e tente novamente.";

// A mensagem para uma falha do axios. 429 = o throttle `public-simulation-contact`
// (o corpo dele vem em inglês, «Too Many Attempts.», e não se mostra). Um `error`
// no corpo é uma mensagem nossa, em pt-PT (o 422 «Indique um email ou um
// telefone…» do SimulateController). Um 422 da validação do Laravel diz qual
// campo corrigir (o texto dele não se mostra: vem com o nome técnico do campo).
// Tudo o resto — rede, 419 que sobreviveu à renovação do token, 500 — é a
// genérica.
export function contactErrorMessage(error) {
    const status = error?.response?.status;
    if (status === 429) return CONTACT_ERROR_TOO_MANY;
    const data = error?.response?.data;
    const serverMessage = data?.error;
    if (typeof serverMessage === "string" && serverMessage.trim() !== "") return serverMessage;
    if (status === 422 && data?.errors) {
        if (data.errors.email) return CONTACT_ERROR_EMAIL;
        if (data.errors.phone) return CONTACT_ERROR_PHONE;
    }
    return CONTACT_ERROR_GENERIC;
}

// LF-100310 — o estado do pedido de contacto, partilhado entre o modal e o
// botão «Quero ser contactado» dos resultados. O simulador passa o token da
// simulação pública (ou `null` fora do público / sem resultados) e recebe:
//   • `modalProps` — para espalhar no <ContactPreferenceModal>: é assim que o
//     botão e o temporizador abrem o MESMO modal, com o MESMO token;
//   • `requestContact` — o clique no botão;
//   • `answered` — null (sem resposta) / false («Não») / true («Sim» confirmado).
// Um token novo (nova simulação) recomeça tudo: temporizador e resposta.
export function useContactPreference(simulationToken) {
    const token = simulationToken || null;
    const [show, setShow] = useState(false);
    const [answered, setAnswered] = useState(null);
    // O temporizador lê a resposta por ref: um «Não» dado antes de ele
    // disparar não pode ser desfeito por ele a reabrir o modal.
    const answeredRef = useRef(null);
    // LF-100328 — um «Fechar» (depois de uma falha) também é uma decisão do
    // cliente: o temporizador não volta a abrir o modal por cima dela. O botão
    // «Quero ser contactado» continua a abri-lo.
    const dismissedRef = useRef(false);

    useEffect(() => {
        answeredRef.current = null;
        dismissedRef.current = false;
        setAnswered(null);
        setShow(false);
        if (!token) return undefined;

        const timer = setTimeout(() => {
            if (answeredRef.current === null && !dismissedRef.current) setShow(true);
        }, CONTACT_PROMPT_DELAY_MS);

        return () => clearTimeout(timer);
    }, [token]);

    const requestContact = useCallback(() => {
        // Um «Sim» confirmado já criou a lead e avisou a equipa: repetir o
        // pedido só fabricava uma segunda. O botão mostra «Pedido registado».
        if (answeredRef.current === true) return;
        setShow(true);
    }, []);

    const onAnswered = useCallback((wantsContact) => {
        answeredRef.current = wantsContact;
        setAnswered(wantsContact);
        setShow(false);
    }, []);

    // LF-100328 — o «Fechar» que aparece depois de uma falha: fecha sem
    // gravar nada, e por isso sem resposta — o botão «Quero ser contactado»
    // continua a reabrir o modal; o temporizador já não.
    const onDismiss = useCallback(() => {
        dismissedRef.current = true;
        setShow(false);
    }, []);

    return {
        enabled: token !== null,
        show,
        answered,
        requestContact,
        modalProps: { simulationToken: token, show, onAnswered, onDismiss },
    };
}

// LF-100310 — o botão persistente dos resultados, ao lado de «Imprimir
// Simulação» / «Nova Simulação»: quem fechou o modal com «Não» e mudou de
// ideias abre-o outra vez daqui. Recebe o objeto do `useContactPreference`;
// sem ele (simulador interno) não desenha nada.
export function ContactRequestButton({ contact, className = "" }) {
    if (!contact?.enabled) return null;

    const done = contact.answered === true;
    const look = done
        ? "bg-secondary text-primary cursor-default"
        : "bg-accent hover:bg-accent-hover text-accent-foreground";

    return (
        <Button
            type="button"
            onClick={contact.requestContact}
            disabled={done}
            className={`m-2 md:m-8 print:hidden ${look} p-3 md:p-4 text-base md:text-1xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto ${className}`}
        >
            {done ? "Pedido registado" : "Quero ser contactado"}
        </Button>
    );
}

// LF-100143 — a preferência de contacto é agora autenticada pelo public_token
// da própria simulação (o padrão de publico/docs/{token} e publico/rgpd/{token}),
// e já não pelo id da linha, que qualquer pessoa podia percorrer.
// LF-100257 — o contacto (email/telefone + consentimento) saiu do formulário
// e chega aqui: o «Sim» abre o passo 2 para pedir os dados. Sem contacto não
// há lead nem registo de consentimento — só o booleano fica guardado.
// LF-100310 — quem abre e fecha é o `useContactPreference` (temporizador ou
// botão); o modal só sabe responder. Monta-se com `{...contact.modalProps}`.
// LF-100328 — se o POST falhar, a mensagem aparece no passo onde se está, os
// botões continuam utilizáveis (o `loading` desliga-se no `finally`) e surge um
// «Fechar» que chama `onDismiss` e não grava nada. O modal continua a não ser
// fechável sem responder enquanto nada falhou.
export default function ContactPreferenceModal({ simulationToken, show = false, onAnswered, onDismiss }) {
    const [step, setStep] = useState(1);
    const [loading, setLoading] = useState(false);
    const [email, setEmail] = useState("");
    const [phone, setPhone] = useState("");
    const [marketingConsent, setMarketingConsent] = useState(false);
    const [error, setError] = useState("");
    // Só uma falha do POST dá saída sem resposta; o erro de validação local
    // («Indique um email ou um telefone…») não.
    const [postFailed, setPostFailed] = useState(false);

    // O formulário pertence a UMA simulação: se o token muda com o modal
    // montado (nova simulação sem desmontar os resultados), o passo 2 de há
    // pouco — com o email de outra pessoa, ou já confirmado — não pode
    // reaparecer.
    useEffect(() => {
        setStep(1);
        setEmail("");
        setPhone("");
        setMarketingConsent(false);
        setError("");
        setPostFailed(false);
    }, [simulationToken]);

    // Reaberto depois de um «Fechar»: a mensagem da falha anterior não volta.
    useEffect(() => {
        if (show) {
            setError("");
            setPostFailed(false);
        }
    }, [show]);

    const postPreference = async (payload) => {
        setLoading(true);
        setError("");
        setPostFailed(false);
        const url = route('simulations.update-contact', simulationToken);
        try {
            try {
                await window.axios.post(url, payload);
            } catch (error) {
                // 419: o pedido nem chegou ao controlador (nada gravado) e a
                // resposta não traz cookie XSRF novo, por isso «tente
                // novamente» repetia o 419 para sempre — e recarregar a página
                // perdia os resultados. Renova-se o token e tenta-se UMA vez.
                if (error?.response?.status !== 419 || !(await refreshCsrfToken())) throw error;
                await window.axios.post(url, payload);
            }
            // LF-100369 D12 — o «Sim» confirmado mostra um passo de
            // agradecimento; antes o modal fechava sem dizer nada e a única
            // confirmação era um botão ~1 300 px abaixo.
            if (payload.wants_contact) {
                setStep(3);
            } else if (onAnswered) {
                onAnswered(false);
            }
        } catch (error) {
            setError(contactErrorMessage(error));
            setPostFailed(true);
            // Só a mensagem do axios e o estado HTTP (LF-100321): o objeto de
            // erro leva o corpo do pedido (email, telefone) e a consola vira
            // breadcrumb no GlitchTip (tests/js/noConsoleLog.test.mjs).
            console.error('Falha ao registar a preferência de contacto', error?.message, error?.response?.status ?? 'sem resposta');
        } finally {
            setLoading(false);
        }
    };

    const errorBlock = error ? (
        <p id="contact-pref-error" role="alert" className="text-red-600 text-sm mt-3">{error}</p>
    ) : null;
    // LF-100369 D12 — que campo está em causa (para aria-invalid).
    const badField = error === CONTACT_ERROR_EMAIL ? "email"
        : error === CONTACT_ERROR_PHONE ? "phone"
        : error && step === 2 && !postFailed ? "both" : null;
    const fieldAria = (field) => ({
        "aria-invalid": badField === field || badField === "both" ? true : undefined,
        "aria-describedby": error ? "contact-pref-error" : undefined,
    });

    const closeButton = postFailed && onDismiss ? (
        <Button
            type="button"
            onClick={onDismiss}
            disabled={loading}
            className="bg-white border-2 border-neutral-200 hover:bg-neutral-50 text-primary p-3 md:p-4 text-base md:text-lg font-bold px-6 md:px-8 rounded-full w-full sm:w-auto"
        >
            Fechar
        </Button>
    ) : null;

    const handleResponse = async (wantsContact) => {
        if (!wantsContact) {
            await postPreference({ wants_contact: false });
            return;
        }

        setError("");
        setPostFailed(false);
        setStep(2);
    };

    const handleConfirmContact = async () => {
        if (!email.trim() && !phone.trim()) {
            setError('Indique um email ou um telefone para podermos contactar.');
            return;
        }
        setError("");
        await postPreference({
            wants_contact: true,
            email: email.trim(),
            phone: phone.trim(),
            marketing_consent: marketingConsent,
        });
    };

    if (!show) return null;

    return (
        <Modal
            show={show}
            onClose={() => {}}
            closeable={false}
            labelledBy="contact-pref-title"
            // LF-100369 D12 — Esc: no passo 1 vale «Não, obrigado»; no 2 volta
            // ao 1; no agradecimento fecha.
            onEscape={() => {
                if (loading) return;
                if (step === 1) handleResponse(false);
                else if (step === 2) { setStep(1); setError(""); setPostFailed(false); }
                else if (onAnswered) onAnswered(true);
            }}
        >
            <div className="p-6 md:p-8">
                {step === 1 ? (
                    <>
                        <h2 id="contact-pref-title" className="text-2xl md:text-3xl font-bold text-primary mb-4 uppercase">
                            Deseja ser contactado?
                        </h2>
                        <p className="text-primary mb-6 text-base md:text-lg">
                            Gostaria que um dos nossos especialistas entrasse em contacto consigo para esclarecer dúvidas sobre esta simulação?
                        </p>
                        {errorBlock}
                        <div className={`flex flex-col sm:flex-row gap-4 justify-end ${error ? "mt-6" : ""}`}>
                            {closeButton}
                            <Button
                                onClick={() => handleResponse(false)}
                                disabled={loading}
                                className="bg-neutral-100 hover:bg-neutral-200 text-primary p-3 md:p-4 text-base md:text-lg font-bold px-6 md:px-8 rounded-full w-full sm:w-auto"
                            >
                                Não, obrigado
                            </Button>
                            <Button
                                onClick={() => handleResponse(true)}
                                disabled={loading}
                                className="bg-accent hover:bg-accent-hover text-accent-foreground p-3 md:p-4 text-base md:text-lg font-bold px-6 md:px-8 rounded-full w-full sm:w-auto"
                            >
                                Sim, contacte-me
                            </Button>
                        </div>
                    </>
                ) : step === 3 ? (
                    <>
                        <h2 id="contact-pref-title" className="text-2xl md:text-3xl font-bold text-primary mb-4 uppercase">
                            Pedido registado
                        </h2>
                        <p role="status" className="text-primary mb-6 text-base md:text-lg">
                            Obrigado! Um especialista L&amp;F vai contactá-lo em breve.
                        </p>
                        <div className="flex justify-end">
                            <Button
                                type="button"
                                autoFocus
                                onClick={() => onAnswered && onAnswered(true)}
                                className="bg-accent hover:bg-accent-hover text-accent-foreground p-3 md:p-4 text-base md:text-lg font-bold px-6 md:px-8 rounded-full w-full sm:w-auto"
                            >
                                Fechar
                            </Button>
                        </div>
                    </>
                ) : (
                    <>
                        <h2 id="contact-pref-title" className="text-2xl md:text-3xl font-bold text-primary mb-4 uppercase">
                            Como o contactamos?
                        </h2>
                        <p className="text-primary mb-6 text-base md:text-lg">
                            Deixe um email ou um telefone (basta um) e um especialista fala consigo.
                        </p>
                        {/* LF-100369 D12 — o foco entra no email (caía no body); o
                            erro fica junto dos campos e ligado a eles; sem «*»,
                            porque basta um dos dois. */}
                        <div className="space-y-4 mb-4">
                            <TextInput
                                name="contact_email"
                                title="Email"
                                optional
                                isFocused={step === 2}
                                autoComplete="email"
                                value={email}
                                onChange={(e) => setEmail(e.target.value)}
                                type="email"
                                noUppercase={true}
                                {...fieldAria("email")}
                            />
                            <TextInput
                                name="contact_phone"
                                title="Telefone"
                                optional
                                autoComplete="tel"
                                value={phone}
                                onChange={(e) => setPhone(e.target.value)}
                                type="tel"
                                noUppercase={true}
                                {...fieldAria("phone")}
                            />
                            {errorBlock}
                        </div>
                        <MarketingConsentCheckbox
                            checked={marketingConsent}
                            onChange={setMarketingConsent}
                        />
                        <div className="flex flex-col sm:flex-row gap-4 justify-end mt-6">
                            {closeButton}
                            <Button
                                onClick={() => { setStep(1); setError(""); setPostFailed(false); }}
                                disabled={loading}
                                className="bg-neutral-100 hover:bg-neutral-200 text-primary p-3 md:p-4 text-base md:text-lg font-bold px-6 md:px-8 rounded-full w-full sm:w-auto"
                            >
                                Voltar
                            </Button>
                            <Button
                                onClick={handleConfirmContact}
                                disabled={loading}
                                className="bg-accent hover:bg-accent-hover text-accent-foreground p-3 md:p-4 text-base md:text-lg font-bold px-6 md:px-8 rounded-full w-full sm:w-auto"
                            >
                                {loading ? "A enviar…" : "Confirmar"}
                            </Button>
                        </div>
                    </>
                )}
            </div>
        </Modal>
    );
}

