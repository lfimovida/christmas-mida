<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * LF-100369 G3 — título, descrição e Open Graph escritos NO SERVIDOR.
 *
 * O `SeoHead` só existe no browser (não há SSR do Inertia): o HTML que o
 * WhatsApp, o Facebook, o LinkedIn e os motores de busca leem dizia
 * «LF Seguros WEB», sem descrição nem imagem. Um link do microsite partilhado
 * no WhatsApp saía genérico. Aqui fica o mesmo texto que o `SeoHead` de cada
 * página mostra, por nome de rota; o Blade escreve-o com o atributo `inertia`,
 * e o `<Head>` do cliente substitui-o nas navegações seguintes.
 *
 * Regras:
 *  - páginas com token (RGPD, escolha de banco, documentos, contratos,
 *    simulação partilhada) → noindex e sem canonical (o token não pode ir
 *    parar a um índice nem a um og:url);
 *  - backoffice (rota com login) → noindex;
 *  - o resto → descrição, canonical sem query e a imagem de partilha 1200×630.
 */
final class PageMeta
{
    public const BRAND = 'Grupo L&F';

    public const DEFAULT_IMAGE = '/img/og-default.png';

    /** Rotas públicas indexáveis: nome da rota → [título, descrição]. */
    private const PUBLIC_PAGES = [
        'welcome' => ['Seguros, intermediação de crédito e imobiliário', 'Seguros de vida, saúde e acidentes pessoais, crédito habitação e imobiliário: simula, compara e fala com um consultor do Grupo L&F, com acompanhamento em todo o país.'],
        'about' => ['Sobre nós', 'Conheça o Grupo L&F: uma equipa de consultores dedicada a seguros de vida, saúde e acidentes pessoais, intermediação de crédito habitação e imobiliário.'],
        'terms-of-use' => ['Condições gerais de utilização', 'Condições gerais de utilização do site do Grupo L&F: termos de uso, responsabilidades e direitos dos utilizadores.'],
        'privacy-policy' => ['Política de privacidade', 'Como o Grupo Liberdade Financeira protege e trata os seus dados pessoais, em conformidade com o RGPD e a legislação portuguesa.'],
        'cookies' => ['Política de cookies', 'Como o Grupo L&F utiliza cookies e tecnologias semelhantes no website, e como pode gerir as suas preferências.'],
        'simulate' => ['Simuladores', 'Simule o seu seguro de Vida Habitação, Vida Pleno, Saúde ou Acidentes Pessoais, ou o seu crédito habitação, com o Grupo L&F. Cotação rápida e sem compromisso.'],
        'simulate.vp.public' => ['Simulador Vida Pleno', 'Simule o seguro de vida Vida Pleno com o Grupo L&F: escolha o capital e as coberturas e veja o prémio em minutos.'],
        'simulate.vh.public' => ['Simulador Vida Habitação', 'Simule o seguro de vida para o crédito habitação com o Grupo L&F e compare o prémio com o do seu banco.'],
        'simulate.health.public' => ['Simulador de Saúde', 'Simule o seu seguro de saúde, e o do seu agregado familiar, com o Grupo L&F.'],
        'simulate.personal-accidents.public' => ['Simulador de Acidentes Pessoais', 'Simule um seguro de acidentes pessoais adequado à sua profissão com o Grupo L&F.'],
        'credit-simulator.public' => ['Simulador de crédito', 'Simule o seu crédito habitação com o Grupo L&F: prestação, impostos de escritura e seguro de vida, em cenários de taxa variável, mista e fixa.'],
        'financiamento' => ['Financiamento', 'Peça uma proposta de financiamento ao Grupo L&F: preencha o formulário e um consultor contacta-o com uma solução adaptada.'],
        'real-estate' => ['Imobiliário', 'Imóveis para compra e arrendamento com o acompanhamento dos consultores imobiliários do Grupo L&F.'],
        'recrutamento' => ['Recrutamento', 'Quer fazer parte da equipa do Grupo L&F? Candidate-se como consultor e desenvolva a sua carreira connosco.'],
        'simulations.public' => ['Consultar simulações', 'Consulte as simulações de seguro que fez no site do Grupo L&F.'],
        'favorites' => ['Favoritos', 'Os imóveis que guardou como favoritos no site do Grupo L&F.'],
        'login' => ['Iniciar sessão', 'Área reservada aos membros do Grupo L&F.'],
        'password.request' => ['Recuperar palavra-passe', 'Recupere o acesso à área reservada do Grupo L&F.'],
        'cofinanced-projects' => ['Projetos cofinanciados','Projeto FMB Connect.AI, cofinanciado pelo Plano de Recuperação e Resiliência e pela União Europeia — NextGenerationEU (Linha IA nas PME).',],
    ];

    /** Rotas públicas com token no URL: nunca indexar, nunca canonical. */
    private const TOKEN_PAGES = [
        'public.rgpd.show' => 'Consentimento RGPD',
        'public.real-estate-rgpd.show' => 'Consentimento RGPD — Imobiliário',
        'public.contact-preferences.show' => 'Preferências de contacto',
        'public.insurance-rgpd.show' => 'Consentimento RGPD — Seguros',
        'public.bank-choice.show' => 'Simulações e comparações',
        'public.docs.show' => 'Documentos necessários',
        'simulation.view.public' => 'Simulação',
        'public.real-estate-listing-contract.show' => 'Contrato de angariação',
        'public.real-estate-property-docs.show' => 'Documentos do imóvel',
        'password.reset' => 'Redefinir palavra-passe',
    ];

    /**
     * @param  array<string,mixed>  $page  o objeto de página do Inertia ($page no Blade)
     * @return array{title:string, description:?string, robots:?string, canonical:?string, image:string, url:?string}
     */
    public static function for(Request $request, array $page = []): array
    {
        $route = $request->route()?->getName();
        $base = rtrim((string) config('app.url'), '/');
        $image = $base . self::DEFAULT_IMAGE;
        $status = (int) ($page['props']['status'] ?? 200);

        if ($route === 'microsite.show' && ! empty($page['props']['agent']['name'])) {
            $name = (string) $page['props']['agent']['name'];

            return self::meta(
                "Consultor(a) {$name}",
                "Fale com {$name}, consultor(a) exclusivo(a) do Grupo L&F: seguros de vida, saúde, acidentes pessoais e intermediação de crédito habitação.",
                null,
                $base . '/' . ltrim($request->path(), '/'),
                $image,
            );
        }

        if ($route !== null && isset(self::PUBLIC_PAGES[$route])) {
            [$title, $description] = self::PUBLIC_PAGES[$route];
            $noindex = in_array($route, ['login', 'password.request', 'simulations.public', 'favorites'], true);

            return self::meta($title, $description, $noindex ? 'noindex, nofollow' : null, $noindex ? null : $base . '/' . ltrim($request->path(), '/'), $image);
        }

        if ($route !== null && isset(self::TOKEN_PAGES[$route])) {
            return self::meta(self::TOKEN_PAGES[$route], null, 'noindex, nofollow', null, $image);
        }

        if ($status === 404 || ($route === null && $request->isMethod('GET') && ! $request->user())) {
            return self::meta('Página não encontrada', 'A página que procura não existe ou foi movida. Visite o site do Grupo L&F.', 'noindex, nofollow', null, $image);
        }

        // Backoffice e tudo o que tem login: nunca indexar.
        return self::meta(null, null, 'noindex, nofollow', null, $image);
    }

    /**
     * LF-100369 G5 — as páginas públicas indexáveis, para o /sitemap.xml
     * (não havia sitemap: 404). As rotas com noindex ficam de fora.
     *
     * @return array<int,string> nomes de rota
     */
    public static function sitemapRoutes(): array
    {
        return array_values(array_filter(
            array_keys(self::PUBLIC_PAGES),
            fn ($r) => ! in_array($r, ['login', 'password.request', 'simulations.public', 'favorites'], true)
                && \Illuminate\Support\Facades\Route::has($r)
        ));
    }

    private static function meta(?string $title, ?string $description, ?string $robots, ?string $canonical, string $image): array
    {
        return [
            'title' => $title ? $title . ' - ' . self::BRAND : self::BRAND,
            'description' => $description,
            'robots' => $robots,
            'canonical' => $canonical,
            'image' => $image,
            'url' => $canonical,
        ];
    }
}
