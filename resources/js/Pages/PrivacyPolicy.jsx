import { Link } from "@inertiajs/react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import SeoHead from "@/Components/SeoHead";
import { FaUser } from "react-icons/fa";

export default function PrivacyPolicyPage() {
    return (
        <>
            <SeoHead
                title="Política de Privacidade"
                description="Política de privacidade da LF Seguros. Saiba como protegemos e tratamos os seus dados pessoais em conformidade com o RGPD e a legislação portuguesa."
                canonical="/politica-privacidade"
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
                            Política de Privacidade
                        </h1>

                        <div className="prose prose-lg max-w-none bg-white rounded-2xl p-6 sm:p-8 md:p-10 lg:p-12 shadow-lg">
                            <p className="text-sm text-gray-600 mb-6">
                                <strong>Última actualização:</strong> {new Date().toLocaleDateString('pt-PT', { year: 'numeric', month: 'long', day: 'numeric' })}
                            </p>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">1. Introdução</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    A LF Seguros e Financiamentos ("nós", "nosso" ou "empresa") respeita a sua privacidade e está comprometida em proteger os seus dados pessoais. Esta Política de Privacidade explica como recolhemos, utilizamos, partilhamos e protegemos as suas informações pessoais, em conformidade com o Regulamento Geral sobre a Proteção de Dados (RGPD) - Regulamento (UE) 2016/679 e a Lei n.º 58/2019, de 8 de agosto, que garante a execução do RGPD na ordem jurídica nacional.
                                </p>
                                <p className="text-gray-700 leading-relaxed">
                                    Ao utilizar o nosso site e serviços, aceita as práticas descritas nesta política. Se não concordar com esta política, não deve utilizar os nossos serviços.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">2. Responsável pelo Tratamento</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    O responsável pelo tratamento dos seus dados pessoais é:
                                </p>
                                <div className="bg-gray-50 p-4 rounded-lg mb-4">
                                    <p className="text-gray-700 mb-2"><strong>LF Seguros e Financiamentos</strong></p>
                                    <p className="text-gray-700 mb-2">Regia Douro Park - Parque de Ciência e Tecnologia</p>
                                    <p className="text-gray-700 mb-2">Edifício Incubadora, Sala Cowork</p>
                                    <p className="text-gray-700 mb-2">5000-033 Andrães, Vila Real, Portugal</p>
                                    <p className="text-gray-700 mb-2"><strong>E-mail:</strong> geral@lfimovida.pt</p>
                                </div>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">3. Dados Pessoais que Recolhemos</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Recolhemos e processamos os seguintes tipos de dados pessoais:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-gray-700">
                                    <li><strong>Dados de identificação:</strong> nome completo, número de identificação fiscal (NIF), data de nascimento</li>
                                    <li><strong>Dados de contacto:</strong> endereço de correio electrónico, número de telefone, morada postal</li>
                                    <li><strong>Dados de simulação:</strong> informações fornecidas nos nossos simuladores de seguros (vida, saúde, acidentes pessoais, etc.)</li>
                                    <li><strong>Dados de navegação:</strong> endereço IP, tipo de navegador, páginas visitadas, tempo de permanência</li>
                                    <li><strong>Cookies e tecnologias similares:</strong> consulte a nossa <Link href={route("cookies")} className="text-accent hover:underline">Política de Cookies</Link></li>
                                    <li><strong>Dados de comunicação:</strong> correspondência trocada connosco através de e-mail ou outros canais</li>
                                </ul>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">4. Como Utilizamos os Seus Dados</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Utilizamos os seus dados pessoais para as seguintes finalidades:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-gray-700">
                                    <li><strong>Prestação de serviços:</strong> processamento de simulações de seguros, gestão de propostas e contratação de seguros</li>
                                    <li><strong>Comunicação:</strong> resposta a solicitações, envio de informações sobre os nossos serviços</li>
                                    <li><strong>Melhoria dos serviços:</strong> análise de utilização do site para melhorar a experiência do utilizador</li>
                                    <li><strong>Obrigações legais:</strong> cumprimento de obrigações legais e regulamentares aplicáveis ao sector dos seguros</li>
                                    <li><strong>Marketing:</strong> envio de comunicações comerciais (com o seu consentimento prévio)</li>
                                    <li><strong>Prevenção de fraude:</strong> detecção e prevenção de actividades fraudulentas</li>
                                </ul>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">5. Base Legal para o Tratamento</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Processamos os seus dados pessoais com base nas seguintes bases legais:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-gray-700">
                                    <li><strong>Execução de contrato:</strong> para a prestação dos serviços de seguros solicitados</li>
                                    <li><strong>Consentimento:</strong> quando nos dá consentimento explícito para determinadas utilizações</li>
                                    <li><strong>Obrigação legal:</strong> para cumprir obrigações legais aplicáveis ao sector segurador</li>
                                    <li><strong>Interesse legítimo:</strong> para melhorar os nossos serviços e prevenir fraudes</li>
                                </ul>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">6. Partilha de Dados</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Podemos partilhar os seus dados pessoais com:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-gray-700">
                                    <li><strong>Seguradoras parceiras:</strong> para apresentação de propostas e celebração de contratos de seguro</li>
                                    <li><strong>Prestadores de serviços:</strong> empresas que nos prestam serviços de apoio (hospedagem, análise de dados, etc.)</li>
                                    <li><strong>Autoridades competentes:</strong> quando exigido por lei ou para cumprimento de obrigações regulamentares</li>
                                    <li><strong>Advogados e consultores:</strong> para defesa dos nossos interesses legais quando necessário</li>
                                </ul>
                                <p className="text-gray-700 leading-relaxed">
                                    Garantimos que todos os terceiros que acedem aos seus dados cumprem as mesmas obrigações de protecção de dados.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">7. Conservação dos Dados</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Conservamos os seus dados pessoais apenas pelo tempo necessário para as finalidades para as quais foram recolhidos, incluindo:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-gray-700">
                                    <li>Durante a vigência da relação contratual</li>
                                    <li>Após o termo do contrato, pelo período exigido por lei (geralmente 7 anos para documentos contabilísticos e fiscais)</li>
                                    <li>Até que retire o seu consentimento, quando o tratamento se baseie no consentimento</li>
                                </ul>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">8. Os Seus Direitos</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    De acordo com o RGPD, tem os seguintes direitos:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-gray-700">
                                    <li><strong>Direito de acesso:</strong> pode solicitar informações sobre os dados que temos sobre si</li>
                                    <li><strong>Direito de rectificação:</strong> pode solicitar a correcção de dados inexactos ou incompletos</li>
                                    <li><strong>Direito ao apagamento:</strong> pode solicitar a eliminação dos seus dados (quando aplicável)</li>
                                    <li><strong>Direito à limitação do tratamento:</strong> pode solicitar a suspensão do tratamento dos seus dados</li>
                                    <li><strong>Direito à portabilidade:</strong> pode solicitar a transferência dos seus dados para outro responsável</li>
                                    <li><strong>Direito de oposição:</strong> pode opor-se ao tratamento dos seus dados para determinadas finalidades</li>
                                    <li><strong>Direito de retirar o consentimento:</strong> pode retirar o consentimento a qualquer momento</li>
                                </ul>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Para exercer estes direitos, contacte-nos através de: <a href="mailto:geral@lfimovida.pt" className="text-accent hover:underline">geral@lfimovida.pt</a>
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">9. Segurança dos Dados</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Implementamos medidas técnicas e organizativas adequadas para proteger os seus dados pessoais contra acesso não autorizado, alteração, divulgação ou destruição, incluindo:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-gray-700">
                                    <li>Criptografia de dados sensíveis</li>
                                    <li>Controlos de acesso rigorosos</li>
                                    <li>Monitorização regular dos sistemas</li>
                                    <li>Formação regular da equipa sobre protecção de dados</li>
                                </ul>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">10. Transferências Internacionais</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Alguns dos nossos prestadores de serviços podem estar localizados fora da União Europeia. Nesses casos, garantimos que são implementadas salvaguardas adequadas, tais como:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-gray-700">
                                    <li>Cláusulas contratuais tipo aprovadas pela Comissão Europeia</li>
                                    <li>Decisões de adequação da Comissão Europeia</li>
                                    <li>Outros mecanismos legais reconhecidos</li>
                                </ul>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">11. Reclamações</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Se considerar que o tratamento dos seus dados pessoais viola o RGPD, tem o direito de apresentar uma reclamação junto da autoridade de controlo competente:
                                </p>
                                <div className="bg-gray-50 p-4 rounded-lg mb-4">
                                    <p className="text-gray-700 mb-2"><strong>Comissão Nacional de Protecção de Dados (CNPD)</strong></p>
                                    <p className="text-gray-700 mb-2">Av. D. Carlos I, 134, 1.º</p>
                                    <p className="text-gray-700 mb-2">1200-651 Lisboa</p>
                                    <p className="text-gray-700 mb-2"><strong>E-mail:</strong> geral@cnpd.pt</p>
                                    <p className="text-gray-700 mb-2"><strong>Telefone:</strong> +351 213 928 400</p>
                                    <p className="text-gray-700"><strong>Site:</strong> <a href="https://www.cnpd.pt" target="_blank" rel="noopener noreferrer" className="text-accent hover:underline">www.cnpd.pt</a></p>
                                </div>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">12. Alterações a Esta Política</h2>
                                <p className="text-gray-700 leading-relaxed">
                                    Podemos actualizar esta Política de Privacidade periodicamente. Notificaremos sobre alterações significativas através do nosso site ou por e-mail. A data da última actualização encontra-se no topo desta página.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">13. Contacto</h2>
                                <p className="text-gray-700 leading-relaxed mb-4">
                                    Para questões sobre esta Política de Privacidade ou sobre o tratamento dos seus dados pessoais, contacte-nos:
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

