import { Link } from "@inertiajs/react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import SeoHead from "@/Components/SeoHead";
import { FaUser } from "react-icons/fa";

export default function TermsOfUsePage() {
    return (
        <>
            <SeoHead
                title="Condições Gerais de Utilização"
                description="Consulte as condições gerais de utilização do site da LF Seguros. Informações sobre termos de uso, responsabilidades e direitos dos utilizadores."
                canonical="/condicoes-gerais"
                ogImage="/img/logo.png"
            />

            <div className="relative min-h-screen flex flex-col bg-white">
                {/* Header */}
                <section
                    style={{
                        backgroundImage: "url(img/background.png)",
                        backgroundSize: "cover",
                        backgroundPosition: "bottom"
                    }}
                    className="min-h-[300px] flex flex-col pt-6 sm:pt-8 md:pt-10 lg:pt-[50px] pb-6 sm:pb-8 md:pb-10 bg-neutral-900"
                >
                    <div className="flex justify-between px-4 sm:px-6 md:px-8 lg:px-[50px] items-center">
                        <Link href={route("welcome")}>
                            <ApplicationLogo
                                src="img/logo.png"
                                className="w-auto h-12 sm:h-16 md:h-20"
                            />
                        </Link>
                        <div className="inline-flex items-center space-x-4 sm:space-x-6">
                            <Link href={route("login")}>
                                <FaUser className="w-6 h-6 sm:w-[30px] sm:h-[30px] text-white" />
                            </Link>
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
                            <p className="text-sm text-gray-600 mb-6">
                                <strong>Última actualização:</strong> {new Date().toLocaleDateString('pt-PT', { year: 'numeric', month: 'long', day: 'numeric' })}
                            </p>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">1. Aceitação das Condições</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Ao aceder e utilizar este site, aceita ficar vinculado às presentes Condições Gerais de Utilização. Se não concordar com alguma parte destas condições, não deve utilizar o nosso site.
                                </p>
                                <p className="text-gray-700 leading-relaxed">
                                    A LF Seguros e Financiamentos reserva-se o direito de actualizar estas condições a qualquer momento. A utilização continuada do site após tais alterações constitui aceitação das novas condições.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">2. Informações sobre a Empresa</h2>
                                <div className="bg-gray-50 p-4 rounded-lg mb-4">
                                    <p className="text-gray-700 mb-2"><strong>LF Seguros e Financiamentos</strong></p>
                                    <p className="text-gray-700 mb-2">Regia Douro Park - Parque de Ciência e Tecnologia</p>
                                    <p className="text-gray-700 mb-2">Edifício Incubadora, Sala Cowork</p>
                                    <p className="text-gray-700 mb-2">5000-033 Andrães, Vila Real, Portugal</p>
                                    <p className="text-gray-700 mb-2"><strong>E-mail:</strong> geral@lfimovida.pt</p>
                                </div>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">3. Serviços Disponíveis</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    O nosso site oferece os seguintes serviços:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-gray-700">
                                    <li>Simulação de seguros de vida (habitação e pleno)</li>
                                    <li>Simulação de seguros de saúde</li>
                                    <li>Simulação de seguros de acidentes pessoais</li>
                                    <li>Informações sobre produtos seguradores</li>
                                    <li>Contacto com consultores de seguros</li>
                                </ul>
                                <p className="text-gray-700 leading-relaxed">
                                    As simulações fornecidas são meramente informativas e não constituem propostas de seguro vinculativas. Os valores apresentados são estimativas baseadas nas informações fornecidas pelo utilizador.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">4. Utilização do Site</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Compromete-se a utilizar o site apenas para fins legais e de forma a não violar os direitos de terceiros. Especificamente, compromete-se a:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-gray-700">
                                    <li>Fornecer informações verdadeiras, exactas e completas</li>
                                    <li>Não utilizar o site para actividades fraudulentas ou ilegais</li>
                                    <li>Não tentar aceder não autorizadamente a áreas restritas do site</li>
                                    <li>Não interferir com o funcionamento do site ou dos servidores</li>
                                    <li>Não reproduzir, copiar ou revender qualquer parte do site sem autorização</li>
                                    <li>Respeitar todos os direitos de propriedade intelectual</li>
                                </ul>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">5. Registo e Conta de Utilizador</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Para aceder a determinadas funcionalidades, pode ser necessário criar uma conta. Ao registar-se, compromete-se a:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-gray-700">
                                    <li>Manter a confidencialidade das suas credenciais de acesso</li>
                                    <li>Ser responsável por todas as actividades realizadas com a sua conta</li>
                                    <li>Notificar-nos imediatamente sobre qualquer uso não autorizado</li>
                                    <li>Manter os dados da sua conta actualizados e precisos</li>
                                </ul>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">6. Propriedade Intelectual</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Todo o conteúdo do site, incluindo textos, gráficos, logos, ícones, imagens, clips áudio, downloads digitais e software, é propriedade da LF Seguros e Financiamentos ou dos seus fornecedores de conteúdo e está protegido pelas leis portuguesas e internacionais de propriedade intelectual.
                                </p>
                                <p className="text-gray-700 leading-relaxed">
                                    É proibida a reprodução, distribuição, modificação, criação de obras derivadas, exibição pública ou execução pública do conteúdo sem autorização prévia por escrito.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">7. Limitação de Responsabilidade</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    A LF Seguros e Financiamentos esforça-se para garantir a exactidão das informações no site, mas não assume qualquer responsabilidade por:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-gray-700">
                                    <li>Erros ou omissões no conteúdo do site</li>
                                    <li>Danos resultantes da utilização ou impossibilidade de utilização do site</li>
                                    <li>Interrupções, erros ou falhas no funcionamento do site</li>
                                    <li>Vírus ou outros componentes nocivos transmitidos através do site</li>
                                    <li>Prejuízos decorrentes de decisões tomadas com base em informações do site</li>
                                </ul>
                                <p className="text-gray-700 leading-relaxed">
                                    As simulações disponibilizadas são meramente indicativas e não vinculam a LF Seguros e Financiamentos ou qualquer seguradora parceira.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">8. Ligações para Sites de Terceiros</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    O nosso site pode conter ligações para sites de terceiros. Não nos responsabilizamos pelo conteúdo, políticas de privacidade ou práticas de sites de terceiros. A inclusão de qualquer ligação não implica endosso do site ligado.
                                </p>
                                <p className="text-gray-700 leading-relaxed">
                                    Recomendamos que leia os termos e condições e políticas de privacidade de qualquer site de terceiros que visite.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">9. Protecção de Dados</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    O tratamento dos seus dados pessoais é realizado em conformidade com o Regulamento Geral sobre a Protecção de Dados (RGPD) e a legislação portuguesa aplicável. Para mais informações, consulte a nossa <Link href={route("privacy-policy")} className="text-accent hover:underline">Política de Privacidade</Link>.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">10. Contratos de Seguro</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Importa esclarecer que:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-gray-700">
                                    <li>As simulações não constituem propostas vinculativas de seguro</li>
                                    <li>A celebração de contratos de seguro está sujeita à aprovação da seguradora</li>
                                    <li>Os termos e condições definitivos constam da proposta comercial e da apólice</li>
                                    <li>A LF Seguros e Financiamentos actua como intermediário de seguros</li>
                                </ul>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">11. Modificações do Site</h2>
                                <p className="text-gray-700 leading-relaxed">
                                    Reservamo-nos o direito de modificar, suspender ou descontinuar qualquer aspecto do site a qualquer momento, sem aviso prévio. Não seremos responsáveis perante si ou qualquer terceiro por qualquer modificação, suspensão ou descontinuação do site.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">12. Rescisão</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Podemos, a nosso exclusivo critério, terminar ou suspender o seu acesso ao site imediatamente, sem aviso prévio, por qualquer motivo, incluindo se violar estas Condições Gerais de Utilização.
                                </p>
                                <p className="text-gray-700 leading-relaxed">
                                    Após a rescisão, o seu direito de utilizar o site cessará imediatamente.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">13. Lei Aplicável e Jurisdição</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Estas Condições Gerais de Utilização são regidas pela lei portuguesa. Qualquer disputa relacionada com estas condições será submetida à jurisdição exclusiva dos tribunais competentes de Vila Real, Portugal.
                                </p>
                                <p className="text-gray-700 leading-relaxed">
                                    Sem prejuízo do disposto acima, enquanto consumidor, mantém os direitos que lhe assistem ao abrigo da legislação portuguesa e europeia de protecção do consumidor.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">14. Resolução Alternativa de Litígios</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Nos termos da legislação aplicável, em caso de litígio, pode recorrer aos seguintes mecanismos:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-gray-700">
                                    <li><strong>Centro de Arbitragem de Conflitos de Consumo:</strong> pode apresentar reclamações através do <a href="https://www.arbitragemdeconsumo.org" target="_blank" rel="noopener noreferrer" className="text-accent hover:underline">Centro de Arbitragem de Conflitos de Consumo</a></li>
                                    <li><strong>Livro de Reclamações:</strong> pode apresentar reclamações através do <a href="https://www.livroreclamacoes.pt" target="_blank" rel="noopener noreferrer" className="text-accent hover:underline">Livro de Reclamações Online</a></li>
                                    <li><strong>Autoridade Supervisora:</strong> pode contactar a Autoridade de Supervisão de Seguros e Fundos de Pensões (ASF)</li>
                                </ul>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">15. Disposições Gerais</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Se alguma disposição destas condições for considerada inválida ou inexequível, as restantes disposições permanecerão em pleno vigor e efeito.
                                </p>
                                <p className="text-gray-700 leading-relaxed">
                                    O facto de não exercermos qualquer direito ou disposição previsto nestas condições não constitui renúncia a esse direito ou disposição.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">16. Contacto</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Para questões sobre estas Condições Gerais de Utilização, contacte-nos:
                                </p>
                                <div className="bg-gray-50 p-4 rounded-lg">
                                    <p className="text-gray-700 mb-2"><strong>E-mail:</strong> <a href="mailto:geral@lfimovida.pt" className="text-accent hover:underline">geral@lfimovida.pt</a></p>
                                    <p className="text-gray-700"><strong>Morada:</strong> Regia Douro Park - Parque de Ciência e Tecnologia, Edifício Incubadora, Sala Cowork, 5000-033 Andrães, Vila Real, Portugal</p>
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

