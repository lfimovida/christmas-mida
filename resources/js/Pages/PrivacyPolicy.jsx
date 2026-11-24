import { Link } from "@inertiajs/react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import SeoHead from "@/Components/SeoHead";
import LoginIconLink from "@/Components/Guest/LoginIconLink";

// LF-100369 G4 — data FIXA da última alteração ao texto (era `new Date()`:
// a página dizia que as condições mudavam todos os dias). Atualizar à mão
// sempre que o texto desta página mudar.
const LAST_UPDATED = "24 de novembro de 2026";

export default function PrivacyPolicyPage() {
    return (
        <>
            <SeoHead
                title="Política de Privacidade"
                description="Política de privacidade do Grupo Liberdade Financeira Unipessoal Lda. Saiba como protegemos e tratamos os seus dados pessoais em conformidade com o RGPD e a legislação portuguesa."
                canonical="/politica-privacidade"
            />

            <div className="relative min-h-screen flex flex-col bg-white">
                {/* Header */}
                <section
                    style={{
                        backgroundPosition: "bottom"
                    }}
                    className="bg-hero min-h-[300px] flex flex-col pt-6 sm:pt-8 md:pt-10 lg:pt-[50px] pb-6 sm:pb-8 md:pb-10 bg-neutral-900"
                >
                    <div className="flex justify-between px-4 sm:px-6 md:px-8 lg:px-[50px] items-center">
                        <Link href={route("welcome")}>
                            <ApplicationLogo
                                src="img/logo.png"
                                className="w-auto h-12 sm:h-16 md:h-20"
                            />
                        </Link>
                        <div className="inline-flex items-center space-x-4 sm:space-x-6">
                            <LoginIconLink iconClassName="w-6 h-6 sm:w-[30px] sm:h-[30px] text-white" />
                        </div>
                    </div>
                </section>

                {/* Content */}
                <section className="py-12 sm:py-16 md:py-20 px-4 sm:px-6 md:px-8 lg:px-12">
                    <div className="max-w-4xl mx-auto">
                        <h1 className="text-3xl sm:text-4xl md:text-5xl font-black text-primary mb-8 sm:mb-10 md:mb-12 text-center">
                            Política de Privacidade
                        </h1>

                        <div className="prose prose-lg max-w-none bg-white rounded-2xl p-6 sm:p-8 md:p-10 lg:p-12 shadow-lg">
                            <p className="text-sm text-neutral-700 mb-6">
                                <strong>Última atualização:</strong> {LAST_UPDATED}
                            </p>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">1. Introdução</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    O Grupo Liberdade Financeira Unipessoal Lda. ("nós", "nosso" ou "empresa") respeita a sua privacidade e está comprometido em proteger os seus dados pessoais. Esta Política de Privacidade explica como recolhemos, utilizamos, partilhamos e protegemos as suas informações pessoais, em conformidade com o Regulamento Geral sobre a Proteção de Dados (RGPD) - Regulamento (UE) 2016/679 e a Lei n.º 58/2019, de 8 de agosto, que garante a execução do RGPD na ordem jurídica nacional.
                                </p>
                                <p className="text-neutral-800 leading-relaxed">
                                    Esta política informa sobre o tratamento dos seus dados; não lhe pede qualquer autorização. Quando um tratamento depende do seu consentimento, pedimo-lo à parte, de forma expressa (por exemplo, no pedido de consentimento enviado para cada processo ou no aviso de cookies).
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">2. Responsável pelo Tratamento</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    O responsável pelo tratamento dos seus dados pessoais é:
                                </p>
                                <div className="bg-neutral-50 p-4 rounded-lg mb-4">
                                    <p className="text-neutral-800 mb-2"><strong>Grupo Liberdade Financeira Unipessoal Lda.</strong></p>
                                    <p className="text-neutral-800 mb-2"><strong>NIPC:</strong> 515326720</p>
                                    <p className="text-neutral-800 mb-2"><strong>Morada:</strong> Rua Padre Américo, nº 300, 5000-761 Vila Cova, Vila Real, Portugal</p>
                                    <p className="text-neutral-800 mb-2"><strong>E-mail:</strong> geral@lfimovida.pt</p>
                                    <p className="text-neutral-800 mb-2"><strong>Telefone:</strong> +351 912 653 866</p>
                                </div>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Os pedidos e questões sobre os seus dados pessoais são tratados através do endereço <a href="mailto:geral@lfimovida.pt" className="text-accent-ink hover:underline">geral@lfimovida.pt</a>.
                                </p>
                                <p className="text-neutral-800 leading-relaxed">
                                    Os dados pessoais poderão igualmente ser tratados por empresas pertencentes ao Grupo L&amp;F, sempre que tal seja necessário para a prestação dos serviços solicitados pelo utilizador.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">3. Dados Pessoais que Recolhemos</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Recolhemos e processamos os seguintes tipos de dados pessoais:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-neutral-800">
                                    <li><strong>Dados de identificação:</strong> nome completo, número de identificação fiscal (NIF), data de nascimento</li>
                                    <li><strong>Dados de contacto:</strong> endereço de correio eletrónico, número de telefone, morada postal</li>
                                    <li><strong>Dados de simulação:</strong> informações fornecidas nos nossos simuladores de seguros (vida, saúde, acidentes pessoais, etc.) ou financiamentos (financiamentos de habitação, financiamentos a 100% e transferências de financiamentos)</li>
                                    <li><strong>Dados de navegação:</strong> endereço IP, tipo de navegador, páginas visitadas, tempo de permanência</li>
                                    <li><strong>Cookies e tecnologias similares:</strong> consulte a nossa <Link href={route("cookies")} className="text-accent-ink hover:underline">Política de Cookies</Link></li>
                                    <li><strong>Dados de comunicação:</strong> correspondência trocada connosco através de e-mail ou outros canais</li>
                                    <li><strong>Dados profissionais e financeiros:</strong> informações necessárias à análise de propostas de seguros, crédito, financiamentos ou outros serviços solicitados, incluindo IBAN e dados bancários, recibos de vencimento, declarações de IRS, extratos bancários e o mapa de responsabilidades do Banco de Portugal</li>
                                    <li><strong>Documentos de identificação:</strong> imagem do Cartão de Cidadão ou de outro documento de identificação, com número e fotografia</li>
                                    <li><strong>Dados de saúde:</strong> respostas a questionários de saúde, apenas quando necessárias para uma proposta de seguro de vida</li>
                                    <li><strong>Consentimentos:</strong> o registo do consentimento que nos dá (incluindo a assinatura eletrónica, a data e o endereço IP)</li>
                                    <li><strong>Mensagens:</strong> mensagens trocadas connosco por WhatsApp e e-mails enviados às caixas de correio da nossa equipa</li>
                                    <li><strong>Reuniões:</strong> gravação, transcrição e ata de reuniões online, apenas quando autoriza a sua gravação</li>
                                    <li><strong>Mediação imobiliária:</strong> dados de proprietários e compradores e documentos necessários ao negócio (por exemplo, contrato-promessa, documento de identificação e estado civil)</li>
                                    <li><strong>Recrutamento e formação:</strong> currículo, documento de identificação, certificados e registo criminal de candidatos e formandos</li>
                                </ul>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">4. Como Utilizamos os Seus Dados</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Utilizamos os seus dados pessoais para as seguintes finalidades:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-neutral-800">
                                    <li><strong>Prestação de serviços solicitados:</strong> intermediação de crédito (análise do processo e envio às instituições de crédito), simulações, gestão de propostas e contratação de seguros, e mediação imobiliária</li>
                                    <li><strong>Recrutamento e formação:</strong> análise de candidaturas e formação dos consultores da nossa rede</li>
                                    <li><strong>Comunicação:</strong> resposta a solicitações, envio de informações sobre os nossos serviços</li>
                                    <li><strong>Melhoria dos serviços:</strong> análise de utilização do site para melhorar a experiência do utilizador</li>
                                    <li><strong>Obrigações legais:</strong> cumprimento de obrigações legais e regulamentares aplicáveis ao sector segurador, financeiro e da intermediação de crédito</li>
                                    <li><strong>Marketing:</strong> envio de comunicações comerciais (com o seu consentimento prévio) e publicidade no nosso site, apenas depois de aceitar os cookies respetivos (ver a <Link href={route("cookies")} className="text-accent-ink hover:underline">Política de Cookies</Link>)</li>
                                    <li><strong>Prevenção de fraude:</strong> detecção e prevenção de atividades fraudulentas</li>
                                    <li>Gestão interna e administrativa das empresas do <strong>Grupo Liberdade Financeira Unipessoal Lda.</strong></li>
                                </ul>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">5. Base Legal para o Tratamento</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Processamos os seus dados pessoais com base nas seguintes bases legais:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-neutral-800">
                                    <li><strong>Execução de contrato:</strong> para a prestação dos serviços solicitados</li>
                                    <li><strong>Consentimento:</strong> quando nos dá consentimento explícito para determinadas utilizações</li>
                                    <li><strong>Consentimento explícito para dados de saúde:</strong> as respostas a questionários de saúde só são tratadas com o seu consentimento explícito, para a proposta de seguro a que se destinam</li>
                                    <li><strong>Obrigação legal:</strong> para cumprir obrigações legais aplicáveis ao sector segurador, financeiro e de intermediação de crédito</li>
                                    <li><strong>Interesse legítimo:</strong> para melhorar os nossos serviços, prevenir fraudes e assegurar a gestão administrativa e operacional do Grupo Liberdade Financeira Unipessoal Lda.</li>
                                </ul>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">6. Partilha de Dados</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Podemos partilhar os seus dados pessoais com:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-neutral-800">
                                    <li><strong>Instituições financeiras e entidades de crédito parceiras:</strong> para análise e apresentação de propostas de financiamento ou crédito</li>
                                    <li><strong>Seguradoras parceiras</strong> (por exemplo, a Real Vida Seguros): para simulações, cotações e contratação de seguros</li>
                                    <li><strong>Prestadores de serviços (subcontratantes):</strong> empresas que tratam dados por nossa conta, indicadas abaixo</li>
                                    <li><strong>Autoridades competentes:</strong> quando exigido por lei ou para cumprimento de obrigações regulamentares</li>
                                    <li><strong>Advogados e consultores:</strong> para defesa dos nossos interesses legais quando necessário</li>
                                    <li><strong>Empresas pertencentes ao Grupo Liberdade Financeira Unipessoal Lda.:</strong> para fins administrativos, comerciais, operacionais e de prestação dos serviços solicitados</li>
                                </ul>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Os prestadores de serviços que tratam dados pessoais por nossa conta são:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-neutral-800">
                                    <li><strong>Outsmartis</strong> (Portugal): desenvolvimento e manutenção da plataforma, incluindo o registo de erros técnicos (GlitchTip), alojado em servidores da Hetzner na União Europeia</li>
                                    <li><strong>Hetzner Online GmbH</strong> (Alemanha): alojamento da plataforma, da base de dados e dos documentos</li>
                                    <li><strong>Microsoft</strong> (Azure OpenAI e Azure Speech, num centro de dados na Suécia, União Europeia): inteligência artificial da assistente Mida, das fichas de informação (FINE) e da leitura de documentos (OCR), e a voz da Mida</li>
                                    <li><strong>Mistral AI</strong> (França, União Europeia): fornecedor alternativo de modelos de inteligência artificial, usado só se o principal falhar</li>
                                    <li><strong>Recall.ai</strong> (EUA, servidores na União Europeia): participação da Mida nas reuniões online cuja gravação autorizou</li>
                                    <li><strong>Meta</strong> (WhatsApp, anúncios e formulários do Facebook e Instagram, Meta Pixel): mensagens consigo e publicidade</li>
                                    <li><strong>Google</strong> (Google Ads): publicidade, apenas depois de aceitar os cookies respetivos</li>
                                    <li><strong>OneSignal</strong> (EUA): notificações no telemóvel da nossa equipa, sem dados de clientes além do número do processo</li>
                                    <li><strong>Bunny.net</strong> (União Europeia): tipos de letra do site</li>
                                    <li><strong>Fornecedor de alojamento de correio eletrónico</strong> do Grupo L&amp;F: envio e receção de e-mails</li>
                                </ul>
                                <p className="text-neutral-800 leading-relaxed">
                                    Estes prestadores só tratam os dados segundo as nossas instruções e estão obrigados, por contrato, a protegê-los.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">7. Inteligência Artificial</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    A nossa equipa usa a Mida, uma assistente de inteligência artificial, para ler documentos que nos envia (por exemplo, o Cartão de Cidadão, recibos de vencimento ou a ficha de informação normalizada), preparar textos e responder a perguntas sobre os processos. Os modelos de inteligência artificial são fornecidos pelos prestadores indicados acima. A Microsoft (Azure OpenAI), o nosso fornecedor principal, não usa os dados que lhe enviamos para treinar os seus modelos.
                                </p>
                                <p className="text-neutral-800 leading-relaxed">
                                    Nenhuma decisão com efeitos jurídicos ou que o afete de forma significativa (por exemplo, sobre o seu processo de crédito ou a sua apólice) é tomada só pela inteligência artificial: nessas decisões, a Mida prepara e é uma pessoa da nossa equipa que decide. A Mida pode produzir sozinha conteúdos sem esse efeito, como resumos e atas de reuniões ou respostas a pedidos de apoio da nossa equipa.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">8. Conservação dos Dados</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Conservamos os seus dados pessoais apenas pelo tempo necessário para as finalidades para as quais foram recolhidos, incluindo:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-neutral-800">
                                    <li>Durante a vigência da relação contratual</li>
                                    <li>Após o termo do contrato, pelo período exigido por lei: 10 anos para documentos contabilísticos e fiscais e 7 anos para os dados exigidos pela lei de prevenção do branqueamento de capitais</li>
                                    <li>Até que retire o seu consentimento, quando o tratamento se baseie no consentimento</li>
                                </ul>
                                <p className="text-neutral-800 leading-relaxed">
                                    Em determinadas situações, os dados poderão ser conservados por períodos superiores, quando exigido por obrigações legais, regulatórias ou para defesa de direitos em processo judicial.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">9. Os Seus Direitos</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    De acordo com o RGPD, tem os seguintes direitos:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-neutral-800">
                                    <li><strong>Direito de acesso:</strong> pode solicitar informações sobre os dados que temos sobre si</li>
                                    <li><strong>Direito de rectificação:</strong> pode solicitar a correcção de dados inexactos ou incompletos</li>
                                    <li><strong>Direito ao apagamento:</strong> pode solicitar a eliminação dos seus dados (quando aplicável)</li>
                                    <li><strong>Direito à limitação do tratamento:</strong> pode solicitar a suspensão do tratamento dos seus dados</li>
                                    <li><strong>Direito à portabilidade:</strong> pode solicitar a transferência dos seus dados para outro responsável</li>
                                    <li><strong>Direito de oposição:</strong> pode opor-se ao tratamento dos seus dados para determinadas finalidades</li>
                                    <li><strong>Direito de retirar o consentimento:</strong> pode retirar o consentimento a qualquer momento</li>
                                </ul>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Para exercer estes direitos, contacte-nos através de: <a href="mailto:geral@lfimovida.pt" className="text-accent-ink hover:underline">geral@lfimovida.pt</a>. Pode também retirar o consentimento dado para um processo através da ligação enviada com o pedido de consentimento. Respondemos no prazo de um mês, que pode ser prorrogado nos termos do RGPD.
                                </p>
                                <p className="text-neutral-800 leading-relaxed">
                                    O titular dos dados poderá ainda apresentar reclamação junto da Comissão Nacional de Proteção de Dados (CNPD), caso considere que os seus dados estão a ser tratados em violação da legislação aplicável.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">10. Segurança dos Dados</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Implementamos medidas técnicas e organizativas adequadas para proteger os seus dados pessoais contra acesso não autorizado, alteração, divulgação ou destruição, incluindo:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-neutral-800">
                                    <li>Cifragem de credenciais e de documentos sensíveis selecionados</li>
                                    <li>Acesso aos dados restrito por perfil de utilizador</li>
                                    <li>Monitorização regular dos sistemas</li>
                                </ul>
                                <p className="text-neutral-800 leading-relaxed">
                                    Apesar da adoção de medidas de segurança adequadas, nenhuma transmissão de dados através da Internet ou sistema de armazenamento eletrónico pode ser garantida como absolutamente segura.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">11. Transferências Internacionais</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Alguns dos nossos prestadores de serviços podem estar localizados fora da União Europeia. Nesses casos, garantimos que são implementadas salvaguardas adequadas, tais como:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-neutral-800">
                                    <li>Cláusulas contratuais tipo aprovadas pela Comissão Europeia</li>
                                    <li>Decisões de adequação da Comissão Europeia</li>
                                    <li>Outros mecanismos legais reconhecidos</li>
                                </ul>
                                <p className="text-neutral-800 leading-relaxed">
                                    Em concreto, a Microsoft (empresa com sede nos Estados Unidos, embora a inteligência artificial e a voz da Mida corram num centro de dados na Suécia), a Recall.ai, a Meta, a Google e a OneSignal são empresas com sede ou serviços nos Estados Unidos. Estas transferências assentam no Quadro de Privacidade de Dados UE-EUA, quando a empresa aderiu a ele, ou nas cláusulas contratuais tipo da Comissão Europeia.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">12. Reclamações</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Se considerar que o tratamento dos seus dados pessoais viola o RGPD, tem o direito de apresentar uma reclamação junto da autoridade de controlo competente:
                                </p>
                                <div className="bg-neutral-50 p-4 rounded-lg mb-4">
                                    <p className="text-neutral-800 mb-2"><strong>Comissão Nacional de Proteção de Dados (CNPD)</strong></p>
                                    <p className="text-neutral-800 mb-2">Av. D. Carlos I, 134, 1.º</p>
                                    <p className="text-neutral-800 mb-2">1200-651 Lisboa</p>
                                    <p className="text-neutral-800 mb-2"><strong>E-mail:</strong> geral@cnpd.pt</p>
                                    <p className="text-neutral-800 mb-2"><strong>Telefone:</strong> +351 213 928 400</p>
                                    <p className="text-neutral-800"><strong>Site:</strong> <a href="https://www.cnpd.pt" target="_blank" rel="noopener noreferrer" className="text-accent-ink hover:underline">www.cnpd.pt</a></p>
                                </div>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">13. Alterações a Esta Política</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Podemos atualizar esta Política de Privacidade periodicamente. Publicamos as alterações nesta página. A data da última atualização encontra-se no topo desta página.
                                </p>
                                <p className="text-neutral-800 leading-relaxed">
                                    Recomendamos a consulta periódica desta Política de Privacidade para se manter informado sobre a forma como protegemos os seus dados pessoais.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">14. Contacto</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Para questões sobre esta Política de Privacidade ou sobre o tratamento dos seus dados pessoais, contacte-nos:
                                </p>
                                <div className="bg-neutral-50 p-4 rounded-lg">
                                    <p className="text-neutral-800 mb-2"><strong>E-mail:</strong> <a href="mailto:geral@lfimovida.pt" className="text-accent-ink hover:underline">geral@lfimovida.pt</a></p>
                                    <p className="text-neutral-800 mb-2"><strong>Morada:</strong> Rua Padre Américo, nº 300, 5000-761 Vila Cova, Vila Real, Portugal</p>
                                    <p className="text-neutral-800"><strong>Grupo Liberdade Financeira, Unipessoal Lda</strong></p>
                                </div>
                            </section>
                        </div>
                    </div>
                </section>
            </div>
            <GuestFooter />
        </>
    );
}

