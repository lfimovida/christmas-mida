import { Link } from "@inertiajs/react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import SeoHead from "@/Components/SeoHead";
import LoginIconLink from "@/Components/Guest/LoginIconLink";

// LF-100369 G4 — data FIXA da última alteração ao texto (era `new Date()`:
// a página dizia que as condições mudavam todos os dias). Atualizar à mão
// sempre que o texto desta página mudar.
const LAST_UPDATED = "22 de maio de 2026";

export default function TermsOfUsePage() {
    return (
        <>
            <SeoHead
                title="Condições Gerais de Utilização"
                description="Consulte as condições gerais de utilização do site da Grupo L&F. Informações sobre termos de uso, responsabilidades e direitos dos utilizadores."
                canonical="/condicoes-gerais"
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
                            Condições gerais de utilização
                        </h1>

                        <div className="prose prose-lg max-w-none bg-white rounded-2xl p-6 sm:p-8 md:p-10 lg:p-12 shadow-lg">
                            <p className="text-sm text-neutral-700 mb-6">
                                <strong>Última atualização:</strong> {LAST_UPDATED}
                            </p>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">1. Aceitação das Condições</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Ao aceder e utilizar este site, aceita ficar vinculado às presentes Condições Gerais de Utilização. Se não concordar com alguma parte destas condições, não deve utilizar o nosso site.
                                </p>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    O Grupo Liberdade Financeira Unipessoal, Lda. reserva-se o direito de atualizar estas condições a qualquer momento. A utilização continuada do site após tais alterações constitui aceitação das novas condições.
                                </p>
                                <p className="text-neutral-800 leading-relaxed">
                                    Recomendamos a consulta periódica destas Condições Gerais de Utilização.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">2. Informações sobre a Empresa</h2>
                                <div className="bg-neutral-50 p-4 rounded-lg mb-4">
                                    <p className="text-neutral-800 mb-2"><strong>GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL LDA</strong></p>
                                    <p className="text-neutral-800 mb-2"><strong>NIPC:</strong> 515326720</p>
                                    <p className="text-neutral-800 mb-2"><strong>Morada:</strong> Rua Padre Américo, nº 300 - 5000-761 Vila Cova, Vila Real, Portugal</p>
                                    <p className="text-neutral-800 mb-2"><strong>E-mail:</strong> geral@lfimovida.pt</p>
                                </div>
                                <p className="text-neutral-800 leading-relaxed">
                                    O Grupo L&amp;F poderá prestar determinados serviços através de empresas participadas ou pertencentes ao grupo empresarial.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">3. Serviços Disponíveis</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    O nosso site oferece os seguintes serviços:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-neutral-800">
                                    <li>Simulação de seguros de vida (habitação e pleno)</li>
                                    <li>Simulação de seguros de saúde</li>
                                    <li>Simulação de seguros de acidentes pessoais</li>
                                    <li>Simulação de financiamentos (habitação normal e a 100%)</li>
                                    <li>Transferências de Financiamentos</li>
                                    <li>Informações sobre produtos seguradores</li>
                                    <li>Contacto com consultores de seguros</li>
                                    <li>Serviços de intermediação de crédito e financiamento (quando aplicável)</li>
                                    <li>Informações sobre serviços financeiros, imobiliários ou de consultoria disponibilizados pelo Grupo L&amp;F</li>
                                </ul>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    As simulações fornecidas são meramente informativas e não constituem propostas de Seguro ou Financiamento vinculativas. Os valores apresentados são estimativas baseadas nas informações fornecidas pelo utilizador.
                                </p>
                                <p className="text-neutral-800 leading-relaxed">
                                    As informações disponibilizadas no website não constituem aconselhamento financeiro, jurídico ou fiscal.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">4. Utilização do Site</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Compromete-se a utilizar o site apenas para fins legais e de forma a não violar os direitos de terceiros. Especificamente, compromete-se a:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-neutral-800">
                                    <li>Fornecer informações verdadeiras, exactas e completas</li>
                                    <li>Não utilizar o site para actividades fraudulentas ou ilegais</li>
                                    <li>Não tentar aceder não autorizadamente a áreas restritas do site</li>
                                    <li>Não interferir com o funcionamento do site ou dos servidores</li>
                                    <li>Não reproduzir, copiar ou revender qualquer parte do site sem autorização</li>
                                    <li>Respeitar todos os direitos de propriedade intelectual</li>
                                    <li>Não utilizar o website para recolha automatizada de dados, scraping, mineração de dados ou actividades semelhantes sem autorização expressa</li>
                                </ul>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">5. Registo e Conta de Utilizador</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Para aceder a determinadas funcionalidades, pode ser necessário criar uma conta. Ao registar-se, compromete-se a:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-neutral-800">
                                    <li>Manter a confidencialidade das suas credenciais de acesso</li>
                                    <li>Ser responsável por todas as actividades realizadas com a sua conta</li>
                                    <li>Notificar-nos imediatamente sobre qualquer uso não autorizado</li>
                                    <li>Manter os dados da sua conta atualizados e precisos</li>
                                </ul>
                                <p className="text-neutral-800 leading-relaxed">
                                    Reservamo-nos o direito de suspender ou remover contas que violem estas Condições Gerais de Utilização ou a legislação aplicável.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">6. Propriedade Intelectual</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Todo o conteúdo do site, incluindo textos, gráficos, logos, ícones, imagens, clips áudio, downloads digitais e software, é propriedade do Grupo Liberdade Financeira ou dos seus fornecedores de conteúdo e está protegido pelas leis portuguesas e internacionais de propriedade intelectual.
                                </p>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    As marcas, nomes comerciais, logótipos e elementos gráficos associados ao Grupo L&amp;F não poderão ser utilizados sem autorização prévia por escrito.
                                </p>
                                <p className="text-neutral-800 leading-relaxed">
                                    É proibida a reprodução, distribuição, modificação, criação de obras derivadas, exibição pública ou execução pública do conteúdo sem autorização prévia por escrito.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">7. Limitação de Responsabilidade</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    O Grupo Liberdade Financeira esforça-se para garantir a exactidão das informações no site, mas não assume qualquer responsabilidade por:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-neutral-800">
                                    <li>Erros ou omissões no conteúdo do site</li>
                                    <li>Danos resultantes da utilização ou impossibilidade de utilização do site</li>
                                    <li>Interrupções, erros ou falhas no funcionamento do site</li>
                                    <li>Vírus ou outros componentes nocivos transmitidos através do site</li>
                                    <li>Prejuízos decorrentes de decisões tomadas com base em informações do site</li>
                                </ul>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    As simulações disponibilizadas são meramente indicativas e não vinculam a LF Seguros e Financiamentos ou qualquer seguradora parceira.
                                </p>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Não garantimos que o website esteja permanentemente disponível, livre de erros ou totalmente seguro.
                                </p>
                                <p className="text-neutral-800 leading-relaxed">
                                    O utilizador reconhece que a utilização do website é feita por sua conta e risco.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">8. Ligações para Sites de Terceiros</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    O nosso site pode conter ligações para sites de terceiros. Não nos responsabilizamos pelo conteúdo, políticas de privacidade ou práticas de sites de terceiros. A inclusão de qualquer ligação não implica endosso do site ligado.
                                </p>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Recomendamos que leia os termos e condições e políticas de privacidade de qualquer site de terceiros que visite.
                                </p>
                                <p className="text-neutral-800 leading-relaxed">
                                    A disponibilização de hiperligações para websites externos não implica qualquer relação de parceria, associação ou aprovação por parte do Grupo L&amp;F.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">9. Protecção de Dados</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    O tratamento dos seus dados pessoais é realizado em conformidade com o Regulamento Geral sobre a Protecção de Dados (RGPD) e a legislação portuguesa aplicável. Para mais informações, consulte a nossa <Link href={route("privacy-policy")} className="text-accent-ink hover:underline">Política de Privacidade</Link>.
                                </p>
                                <p className="text-neutral-800 leading-relaxed">
                                    A utilização de cookies e tecnologias semelhantes encontra-se regulada na <Link href={route("cookies")} className="text-accent-ink hover:underline">Política de Cookies</Link> disponível no website.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">10. Contratos de Seguro</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Importa esclarecer que:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-neutral-800">
                                    <li>As simulações não constituem propostas vinculativas de seguro</li>
                                    <li>A celebração de contratos de seguro está sujeita à aprovação da seguradora</li>
                                    <li>Os termos e condições definitivos constam da proposta comercial e da apólice</li>
                                    <li>O Grupo Liberdade Financeira atua como intermediário de seguros e a sua empresa subsidiária Liberdade Financeira Lda. atua como intermediária de créditos</li>
                                    <li>A análise e aprovação de operações de crédito dependem exclusivamente das entidades financeiras parceiras</li>
                                    <li>A aprovação de seguros ou financiamentos poderá depender da análise de risco efectuada pelas entidades competentes</li>
                                </ul>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">11. Modificações do Site</h2>
                                <p className="text-neutral-800 leading-relaxed">
                                    Reservamo-nos o direito de modificar, suspender ou descontinuar qualquer aspeto do site a qualquer momento, sem aviso prévio. Não seremos responsáveis perante si ou qualquer terceiro por qualquer modificação, suspensão ou descontinuação do site. Poderemos atualizar conteúdos, funcionalidades, produtos ou serviços sem obrigação de aviso prévio.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">12. Rescisão</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Podemos, a nosso exclusivo critério, terminar ou suspender o seu acesso ao site imediatamente, sem aviso prévio, por qualquer motivo, incluindo se violar estas Condições Gerais de Utilização.
                                </p>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Após a rescisão, o seu direito de utilizar o site cessará imediatamente.
                                </p>
                                <p className="text-neutral-800 leading-relaxed">
                                    A suspensão ou cessação do acesso ao website não prejudica quaisquer direitos adquiridos pela empresa ao abrigo destas condições.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">13. Lei Aplicável e Jurisdição</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Estas Condições Gerais de Utilização são regidas pela lei portuguesa. Qualquer disputa relacionada com estas condições será submetida à jurisdição exclusiva dos tribunais competentes de Vila Real, Portugal.
                                </p>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Sem prejuízo do disposto acima, enquanto consumidor, mantém os direitos que lhe assistem ao abrigo da legislação portuguesa e europeia de protecção do consumidor.
                                </p>
                                <p className="text-neutral-800 leading-relaxed">
                                    Em caso de conflito entre versões traduzidas destas condições, prevalecerá a versão em língua portuguesa.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">14. Resolução Alternativa de Litígios</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Nos termos da legislação aplicável, em caso de litígio, pode recorrer aos seguintes mecanismos:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-neutral-800">
                                    <li><strong>Centro Nacional de Informação e Arbitragem de Conflitos de Consumo (CNIACC):</strong> pode apresentar reclamações através do <a href="https://www.arbitragemdeconsumo.org" target="_blank" rel="noopener noreferrer" className="text-accent-ink hover:underline">Centro de Arbitragem de Conflitos de Consumo</a></li>
                                    <li><strong>Livro de Reclamações Eletrónico:</strong> pode apresentar reclamações através do <a href="https://www.livroreclamacoes.pt" target="_blank" rel="noopener noreferrer" className="text-accent-ink hover:underline">Livro de Reclamações Online</a></li>
                                    <li><strong>Autoridade de Supervisão de Seguros e Fundos de Pensões (ASF):</strong> pode contactar a <a href="https://www.asf.com.pt" target="_blank" rel="noopener noreferrer" className="text-accent-ink hover:underline">Autoridade de Supervisão de Seguros e Fundos de Pensões</a> (quando aplicável)</li>
                                    <li><strong>Banco de Portugal:</strong> <a href="https://www.bportugal.pt" target="_blank" rel="noopener noreferrer" className="text-accent-ink hover:underline">Banco de Portugal</a>, no âmbito dos serviços de intermediação de crédito (quando aplicável)</li>
                                </ul>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">15. Disposições Gerais</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Se alguma disposição destas condições for considerada inválida ou inexequível, as restantes disposições permanecerão em pleno vigor e efeito.
                                </p>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    O facto de não exercermos qualquer direito ou disposição previsto nestas condições não constitui renúncia a esse direito ou disposição.
                                </p>
                                <p className="text-neutral-800 leading-relaxed">
                                    Estas Condições Gerais constituem o acordo integral entre o utilizador e o Grupo L&amp;F relativamente à utilização do website.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">16. Contacto</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Para questões sobre estas Condições Gerais de Utilização, contacte-nos:
                                </p>
                                <div className="bg-neutral-50 p-4 rounded-lg">
                                    <p className="text-neutral-800 mb-2"><strong>GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL LDA</strong></p>
                                    <p className="text-neutral-800 mb-2"><strong>NIPC:</strong> 515326720</p>
                                    <p className="text-neutral-800 mb-2"><strong>Morada:</strong> Rua Padre Américo, nº 300 - 5000-761 Vila Cova, Vila Real, Portugal</p>
                                    <p className="text-neutral-800"><strong>E-mail:</strong> <a href="mailto:geral@lfimovida.pt" className="text-accent-ink hover:underline">geral@lfimovida.pt</a></p>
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
