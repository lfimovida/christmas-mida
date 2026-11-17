import { Link } from "@inertiajs/react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import SeoHead from "@/Components/SeoHead";
import LoginIconLink from "@/Components/Guest/LoginIconLink";

// LF-100369 G4 — data FIXA da última alteração ao texto (era `new Date()`:
// a página dizia que as condições mudavam todos os dias). Atualizar à mão
// sempre que o texto desta página mudar.
const LAST_UPDATED = "22 de maio de 2026";

export default function CookiesPage() {
    return (
        <>
            <SeoHead
                title="Política de Cookies"
                description="Política de cookies da Grupo L&F. Saiba como utilizamos cookies e tecnologias similares no nosso website e como pode gerir as suas preferências."
                canonical="/cookies"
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
                            Política de Cookies
                        </h1>

                        <div className="prose prose-lg max-w-none bg-white rounded-2xl p-6 sm:p-8 md:p-10 lg:p-12 shadow-lg">
                            <p className="text-sm text-neutral-700 mb-6">
                                <strong>Última atualização:</strong> {LAST_UPDATED}
                            </p>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">1. O que são Cookies?</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Os cookies são pequenos ficheiros de texto que são colocados no seu dispositivo (computador, tablet ou telemóvel) quando visita um website. Os cookies são amplamente utilizados para fazer com que os websites funcionem de forma mais eficiente, bem como para fornecer informações aos proprietários do site.
                                </p>
                                <p className="text-neutral-800 leading-relaxed">
                                    Esta Política de Cookies explica como o Grupo Liberdade Financeira, Unipessoal Lda., NIPC 515362720, utiliza cookies e tecnologias similares no nosso website, em conformidade com a Diretiva Europeia e-Privacy e a legislação portuguesa aplicável, nomeadamente a Lei n.º 41/2004, de 18 de agosto, que transpõe a Diretiva 2002/58/CE.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">2. Como Utilizamos os Cookies</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Utilizamos cookies para vários fins:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-neutral-800">
                                    <li><strong>Funcionalidade essencial:</strong> para permitir funcionalidades básicas do site</li>
                                    <li><strong>Análise:</strong> para compreender como os visitantes interagem com o nosso site</li>
                                    <li><strong>Preferências:</strong> para lembrar as suas preferências e configurações</li>
                                    <li><strong>Segurança:</strong> para garantir a segurança do site</li>
                                    <li><strong>Marketing e personalização:</strong> para apresentar conteúdos, campanhas e anúncios mais relevantes para os utilizadores (quando aplicável)</li>
                                </ul>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">3. Tipos de Cookies que Utilizamos</h2>

                                <div className="mb-6">
                                    <h3 className="text-xl font-semibold text-primary mb-3">3.1. Cookies Estritamente Necessários</h3>
                                    <p className="text-neutral-800 leading-relaxed mb-2">
                                        Estes cookies são essenciais para o funcionamento do website e não podem ser desactivados nos nossos sistemas. Geralmente, só são definidos em resposta a acções realizadas por si, como definir preferências de privacidade, iniciar sessão ou preencher formulários. Estes cookies não requerem consentimento prévio do utilizador.
                                    </p>
                                    <div className="bg-neutral-50 p-4 rounded-lg">
                                        <p className="text-sm text-neutral-700 mb-2"><strong>Exemplos:</strong></p>
                                        <ul className="list-disc pl-5 text-sm text-neutral-800">
                                            <li>Cookies de sessão para manter a sua sessão activa</li>
                                            <li>Cookies de segurança (CSRF) para protecção contra fraudes</li>
                                            <li>Cookies de autenticação para utilizadores registados</li>
                                        </ul>
                                    </div>
                                </div>

                                <div className="mb-6">
                                    <h3 className="text-xl font-semibold text-primary mb-3">3.2. Cookies de Performance e Análise</h3>
                                    <p className="text-neutral-800 leading-relaxed mb-2">
                                        Estes cookies permitem-nos contar visitas e fontes de tráfego para que possamos medir e melhorar o desempenho do nosso site. Ajudam-nos a saber quais as páginas mais e menos populares e a ver como os visitantes se movem pelo site.
                                    </p>
                                    <div className="bg-neutral-50 p-4 rounded-lg">
                                        <p className="text-sm text-neutral-700 mb-2"><strong>Exemplos:</strong></p>
                                        <ul className="list-disc pl-5 text-sm text-neutral-800">
                                            <li>Google Analytics (se aplicável) - para análise de tráfego</li>
                                            <li>Cookies de análise interna - para medir o desempenho do site</li>
                                        </ul>
                                    </div>
                                    <p className="text-sm text-neutral-700 mt-2">
                                        <strong>Nota:</strong> Estes cookies só são colocados com o seu consentimento.
                                    </p>
                                </div>

                                <div className="mb-6">
                                    <h3 className="text-xl font-semibold text-primary mb-3">3.3. Cookies de Funcionalidade</h3>
                                    <p className="text-neutral-800 leading-relaxed mb-2">
                                        Estes cookies permitem que o website forneça funcionalidades e personalização melhoradas. Podem ser definidos por nós ou por fornecedores externos cujos serviços adicionámos às nossas páginas. E podem também ser utilizados para personalizar conteúdos, guardar preferências do utilizador e optimizar a experiência de navegação.
                                    </p>
                                    <div className="bg-neutral-50 p-4 rounded-lg">
                                        <p className="text-sm text-neutral-700 mb-2"><strong>Exemplos:</strong></p>
                                        <ul className="list-disc pl-5 text-sm text-neutral-800">
                                            <li>Cookies para lembrar as suas preferências de idioma</li>
                                            <li>Cookies para lembrar informações de formulários</li>
                                            <li>Cookies para melhorar a experiência do utilizador</li>
                                        </ul>
                                    </div>
                                    <p className="text-sm text-neutral-700 mt-2">
                                        <strong>Nota:</strong> Estes cookies só são colocados com o seu consentimento.
                                    </p>
                                </div>

                                <div className="mb-6">
                                    <h3 className="text-xl font-semibold text-primary mb-3">3.4. Cookies de Marketing e Publicidade</h3>
                                    <p className="text-neutral-800 leading-relaxed mb-2">
                                        Estes cookies podem ser utilizados para apresentar anúncios mais relevantes para os utilizadores, medir a eficácia das campanhas publicitárias e limitar a repetição de anúncios.
                                    </p>
                                    <div className="bg-neutral-50 p-4 rounded-lg">
                                        <p className="text-sm text-neutral-700 mb-2"><strong>Exemplos:</strong></p>
                                        <ul className="list-disc pl-5 text-sm text-neutral-800">
                                            <li>Meta Pixel/Facebook Pixel (quando aplicável)</li>
                                            <li>Google Ads e Google Tag Manager (quando aplicável)</li>
                                            <li>Cookies de remarketing e publicidade personalizada</li>
                                        </ul>
                                    </div>
                                    <p className="text-sm text-neutral-700 mt-2">
                                        <strong>Nota:</strong> Estes cookies apenas serão instalados após o consentimento explícito do utilizador.
                                    </p>
                                </div>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">4. Cookies de Terceiros</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Alguns cookies são colocados por serviços de terceiros que aparecem nas nossas páginas. Não controlamos os cookies de terceiros e recomendamos que consulte as políticas de cookies dos respectivos sites de terceiros para obter mais informações.
                                </p>
                                <p className="text-neutral-800 leading-relaxed">
                                    Podemos utilizar serviços de terceiros para:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-neutral-800">
                                    <li>Análise e estatísticas do website</li>
                                    <li>Funcionalidades de redes sociais (quando aplicável)</li>
                                    <li>Publicidade direccionada (se aplicável)</li>
                                    <li>Gestão de campanhas publicitárias e remarketing</li>
                                    <li>Incorporação de conteúdos externos, como vídeos, mapas ou formulários</li>
                                </ul>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">5. Duração dos Cookies</h2>
                                <div className="mb-4">
                                    <h3 className="text-xl font-semibold text-primary mb-3">5.1. Cookies de Sessão</h3>
                                    <p className="text-neutral-800 leading-relaxed">
                                        Estes cookies são temporários e são eliminados quando fecha o seu navegador. Permitem-nos ligar as suas acções durante uma sessão de navegação.
                                    </p>
                                </div>
                                <div className="mb-4">
                                    <h3 className="text-xl font-semibold text-primary mb-3">5.2. Cookies Persistentes</h3>
                                    <p className="text-neutral-800 leading-relaxed">
                                        Estes cookies permanecem no seu dispositivo durante um período definido ou até os eliminar manualmente. Permitem-nos reconhecê-lo como visitante recorrente e adaptar o nosso conteúdo em conformidade.
                                    </p>
                                </div>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">6. Gestão de Cookies</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Pode controlar e/ou eliminar cookies conforme desejar. Pode eliminar todos os cookies que já estão no seu computador e pode configurar a maioria dos navegadores para impedir que sejam colocados. No entanto, se o fizer, poderá ter de ajustar manualmente algumas preferências sempre que visitar um site e alguns serviços e funcionalidades podem não funcionar.
                                </p>

                                <div className="bg-blue-50 border-l-4 border-blue-500 p-4 mb-4">
                                    <p className="text-sm text-blue-800">
                                        <strong>Importante:</strong> A desactivação de cookies estritamente necessários pode afectar o funcionamento do website.
                                    </p>
                                </div>

                                <div className="mb-4">
                                    <h3 className="text-xl font-semibold text-primary mb-3">Como gerir cookies nos principais navegadores:</h3>
                                    <ul className="list-disc pl-6 mb-4 space-y-2 text-neutral-800">
                                        <li><strong>Google Chrome:</strong> Configurações → Privacidade e segurança → Cookies e outros dados de sites</li>
                                        <li><strong>Mozilla Firefox:</strong> Opções → Privacidade e segurança → Cookies e dados de sites</li>
                                        <li><strong>Microsoft Edge:</strong> Configurações → Cookies e permissões de site → Cookies e dados de sites</li>
                                        <li><strong>Safari:</strong> Preferências → Privacidade → Cookies e dados de websites</li>
                                        <li><strong>Opera:</strong> Configurações → Privacidade e segurança → Cookies</li>
                                    </ul>
                                </div>

                                <p className="text-neutral-800 leading-relaxed">
                                    Também pode visitar <a href="https://www.allaboutcookies.org" target="_blank" rel="noopener noreferrer" className="text-accent-ink hover:underline break-all">www.allaboutcookies.org</a> para obter informações detalhadas sobre como gerir cookies em vários navegadores. O utilizador poderá igualmente gerir as suas preferências através do banner de cookies disponibilizado no website.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">7. Consentimento</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Os cookies estritamente necessários são utilizados automaticamente, por serem essenciais ao funcionamento do website.
                                </p>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Todos os restantes cookies, nomeadamente cookies de análise, funcionalidade e marketing, apenas serão utilizados após o consentimento explícito do utilizador através do banner de cookies apresentado no website.
                                </p>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    O utilizador poderá, a qualquer momento, aceitar, recusar ou alterar as suas preferências de cookies através das definições disponibilizadas no website ou nas configurações do navegador.
                                </p>
                                <p className="text-neutral-800 leading-relaxed">
                                    A recusa de determinados cookies poderá afectar algumas funcionalidades do website.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">8. Actualizações desta Política</h2>
                                <p className="text-neutral-800 leading-relaxed">
                                    Podemos atualizar esta Política de Cookies periodicamente para refletir alterações nos cookies que utilizamos ou por outras razões operacionais, legais ou regulamentares. A data da última atualização está indicada no topo desta página. Recomendamos a consulta periódica desta Política de Cookies para se manter informado sobre eventuais alterações.
                                </p>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">9. Mais Informações</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Para mais informações sobre cookies e como são utilizados, pode visitar:
                                </p>
                                <ul className="list-disc pl-6 mb-4 space-y-2 text-neutral-800">
                                    <li><a href="https://www.allaboutcookies.org" target="_blank" rel="noopener noreferrer" className="text-accent-ink hover:underline break-all">www.allaboutcookies.org</a></li>
                                    <li><a href="https://www.youronlinechoices.eu" target="_blank" rel="noopener noreferrer" className="text-accent-ink hover:underline break-all">www.youronlinechoices.eu</a></li>
                                </ul>
                            </section>

                            <section className="mb-8">
                                <h2 className="text-2xl font-bold text-primary mb-4">10. Contacto</h2>
                                <p className="text-neutral-800 leading-relaxed mb-4">
                                    Se tiver questões sobre a nossa utilização de cookies ou esta política, contacte-nos:
                                </p>
                                <div className="bg-neutral-50 p-4 rounded-lg">
                                    <p className="text-neutral-800 mb-2"><strong>Grupo Liberdade Financeira, Unipessoal Lda.</strong></p>
                                    <p className="text-neutral-800 mb-2"><strong>E-mail:</strong> <a href="mailto:geral@lfimovida.pt" className="text-accent-ink hover:underline">geral@lfimovida.pt</a></p>
                                    <p className="text-neutral-800"><strong>Morada:</strong> Rua Padre Américo, nº 300 - 5000-761 Vila Cova, Vila Real, Portugal</p>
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
