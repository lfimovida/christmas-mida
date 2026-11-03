<?php

use App\Support\EnvDefault;

/*
|--------------------------------------------------------------------------
| Visitas guiadas (LF-1553)
|--------------------------------------------------------------------------
|
| Cada visita pertence a uma página (o componente Inertia, `page`, por
| prefixo) e é uma lista de passos. Cada passo aponta para um elemento com
| `data-tour="<anchor>"`. Um passo cujo elemento não está na página (o cartão
| que a função da pessoa não tem, a secção que a página esconde) é SALTADO no
| browser: nunca se desenha um destaque sobre o vazio. É assim que a mesma
| visita serve todas as funções; `roles` / `except_roles` num passo estreitam
| ainda mais, por função, quando o texto só faz sentido para algumas.
|
| `version`: subir o número volta a abrir a visita de primeiro acesso (`auto`)
| a quem já a viu ou saltou. Suba-o quando os passos mudarem a sério.
|
| `access`: a visita só é oferecida a quem a página deixa entrar (ver
| App\Support\GuidedTours::mayOpen). Sem `access`, a página é de todos.
|
| `manual`: os artigos do manual (seed_slug, ou o slug) que mostram o botão
| «Ver visita guiada» e cuja resposta da Mida oferece «Quer que lhe mostre?».
|
*/

return [
    // Desligado por omissão: GUIDED_TOURS_ENABLED=true liga as visitas, o
    // «Ver visita guiada» do menu e do manual, e a oferta da Mida.
    'enabled' => (bool) EnvDefault::get('GUIDED_TOURS_ENABLED', false),

    'tours' => [
        'pagina-inicial' => [
            'version' => 1,
            'title' => 'Página inicial',
            'route' => 'homepage',
            'page' => 'Homepage/',
            'auto' => true,
            'access' => null,
            'manual' => ['introducao'],
            'steps' => [
                [
                    'anchor' => 'homepage-title',
                    'title' => 'Bem-vindo(a) à plataforma',
                    'body' => 'Esta é a sua página inicial. Em poucos passos mostramos-lhe onde está cada coisa.',
                ],
                [
                    'anchor' => 'homepage-quick-actions',
                    'title' => 'Ações rápidas',
                    'body' => 'Os cartões levam-no(a) diretamente às ferramentas que a sua função usa no dia a dia. Cada pessoa vê apenas as que lhe dizem respeito.',
                ],
                [
                    'anchor' => 'homepage-areas',
                    'title' => 'As suas áreas',
                    'body' => 'As ferramentas estão agrupadas por área. Abra uma área para ver os cartões que ela contém.',
                ],
                [
                    'anchor' => 'card-dashboard',
                    'title' => 'Dashboard',
                    'body' => 'Acompanhe a produção, os objetivos e os indicadores do mês.',
                ],
                [
                    'anchor' => 'card-emit-proposals',
                    'title' => 'Emitir propostas',
                    'body' => 'Comece aqui a emissão de uma nova proposta.',
                ],
                [
                    'anchor' => 'card-processes',
                    'title' => 'Processos de crédito',
                    'body' => 'Acompanhe cada pedido de crédito, do consentimento RGPD até à escritura.',
                ],
                [
                    'anchor' => 'card-lead-centre',
                    'title' => 'Centro de Leads',
                    'body' => 'Os contactos que chegam pelo site e pelas campanhas, prontos a tratar.',
                ],
                [
                    'anchor' => 'header-manual',
                    'title' => 'Manual',
                    'body' => 'Sempre que tiver uma dúvida, o manual explica cada funcionalidade, passo a passo.',
                ],
                [
                    'anchor' => 'header-ticket',
                    'title' => 'Pedir ajuda',
                    'body' => 'Abra um ticket para a equipa de apoio sem sair da página onde está.',
                ],
                [
                    'anchor' => 'mida',
                    'title' => 'Mida',
                    'body' => 'A Mida, a assistente da plataforma, responde a perguntas como «como faço…?» com o artigo certo do manual.',
                ],
                [
                    'anchor' => 'user-menu',
                    'title' => 'Menu da conta',
                    'body' => 'Aqui encontra o seu perfil e as notificações. Pode rever esta visita quando quiser em «Ver visita guiada».',
                ],
            ],
        ],

        'processos-de-credito' => [
            'version' => 1,
            'title' => 'Processos de crédito',
            'route' => 'processes',
            'page' => 'ProcessManagement/Index',
            'auto' => false,
            'access' => 'processes',
            'manual' => ['processos-de-credito'],
            'steps' => [
                [
                    'anchor' => 'processes-title',
                    'title' => 'Processos de crédito',
                    'body' => 'Este painel reúne os pedidos de crédito que pode acompanhar, do consentimento RGPD até à escritura.',
                ],
                [
                    'anchor' => 'processes-create',
                    'title' => 'Criar novo processo',
                    'body' => 'Comece aqui um processo novo para um cliente.',
                ],
                [
                    'anchor' => 'processes-priority',
                    'title' => 'Por prioridade',
                    'body' => 'Veja primeiro o que é urgente: prioridade Alta, Média ou Baixa.',
                ],
                [
                    'anchor' => 'processes-stage',
                    'title' => 'Por etapa',
                    'body' => 'Cada cartão mostra quantos processos estão nessa etapa. Abra uma etapa para ver a lista.',
                ],
                [
                    'anchor' => 'processes-issuers',
                    'title' => 'Por consultor',
                    'body' => 'Quem tem processos com pendências, e quantos.',
                ],
                [
                    'anchor' => 'processes-credit-managers',
                    'title' => 'Por gestor(a) de crédito',
                    'body' => 'Como os processos estão distribuídos pelas gestoras de crédito.',
                ],
                [
                    'anchor' => 'processes-completed',
                    'title' => 'Concluídos',
                    'body' => 'Os processos escriturados, descontinuados, cancelados ou recusados no RGPD.',
                ],
            ],
        ],
    ],
];
