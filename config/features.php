<?php

use App\Support\EnvDefault;

return [

    /*
    |--------------------------------------------------------------------------
    | Funcionalidades experimentais (LF-100260)
    |--------------------------------------------------------------------------
    |
    | Interruptor único, por ambiente, para o que ainda é PROPOSTA nossa e não
    | decisão da L&F (ex.: os painéis dos dashboards de gestão, LF-1392 e
    | LF-1376). Ligado na Coolify de dev para a L&F ver; ausente em produção,
    | logo desligado. Nunca há um segundo interruptor na base de dados nem por
    | utilizador: é o ambiente que decide.
    |
    | Lido por EnvDefault::get e não por env(): a Coolify passa uma variável
    | sem valor como "" e um "" tem de valer «desligado», nunca «ligado».
    | Aceitam-se true/1/on/yes (e as respetivas negativas); qualquer outro
    | valor é «desligado». No código lê-se App\Support\Features::experimental(),
    | nunca este config diretamente — e nunca env().
    |
    */

    'experimental' => filter_var(
        EnvDefault::get('EXPERIMENTAL_FEATURES', false),
        FILTER_VALIDATE_BOOLEAN
    ),

    /*
    | LF-1554 — visitas virtuais 360° dos imóveis («Visitas virtuais» no
    | cartão de Marketing do processo e o visualizador na página pública).
    | Desligado por omissão; liga-se com REAL_ESTATE_VIRTUAL_TOURS_ENABLED=true.
    | Desligado, o cartão não mostra a secção, a página pública não mostra
    | visitas e as rotas respondem 404. Lê-se App\Support\Features::virtualTours().
    */
    'virtual_tours' => filter_var(
        EnvDefault::get('REAL_ESTATE_VIRTUAL_TOURS_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN
    ),

    /*
    | LF-100597 — vídeo da Academia gerado pela Mida (LF-100445, «Gerar vídeo
    | com a Mida» na edição do módulo). Desligado por omissão; liga-se com
    | ACADEMY_VIDEO_GENERATION_ENABLED=true. Desligado, o painel não aparece,
    | as rotas de pedido/repetição respondem 404 e o
    | `academy:video-generations-sync` não corre. Lê-se
    | App\Support\Features::academyVideoGeneration().
    */
    'academy_video_generation' => filter_var(
        EnvDefault::get('ACADEMY_VIDEO_GENERATION_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN
    ),

    /*
    | LF-100597 — variáveis financeiras dinâmicas (propostas de Euribor/DRE
    | detetadas por `settings:detect-external`). Desligado por omissão; liga-se
    | com DYNAMIC_FINANCIAL_SETTINGS_ENABLED=true. Desligado, a deteção não
    | corre nem notifica, a página «Variáveis financeiras dinâmicas» responde
    | 404 e a ligação «Propostas» do Simulador de Crédito não aparece. Lê-se
    | App\Support\Features::dynamicFinancialSettings().
    */
    'dynamic_financial_settings' => filter_var(
        EnvDefault::get('DYNAMIC_FINANCIAL_SETTINGS_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN
    ),

    /*
    | LF-1683 — Plataforma 2.0, B1: a banda escura no topo de cada página
    | (logo, «+ Novo», data, notificações, conta, migalhas), no lugar do herói
    | com notícias. Desligado por omissão; liga-se com
    | PLATFORM_V2_SHELL_ENABLED=true. Desligado, o cabeçalho é o de hoje para
    | todos. Lê-se App\Support\Features::platformV2Shell() (ou
    | `features.platformV2Shell` no frontend).
    */
    'platform_v2_shell' => filter_var(
        EnvDefault::get('PLATFORM_V2_SHELL_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN
    ),

    /*
    | LF-1681 — Plataforma 2.0, A2: a letra Geist no lugar da BwModelica (mesmos
    | tamanhos e layout). Desligado por omissão; liga-se com
    | PLATFORM_V2_TYPE_ENABLED=true. Desligado, o <html> não leva
    | data-type="v2" e a letra é a de hoje para todos. Lê-se
    | App\Support\Features::platformV2Type() (ou `features.platformV2Type`).
    */
    'platform_v2_type' => filter_var(
        EnvDefault::get('PLATFORM_V2_TYPE_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN
    ),

    /*
    | LF-1656 — «Contabilidade»: o pacote mensal de faturas, recibos e despesas
    | que a Direção Financeira envia à contabilidade (ZIP + Excel). Desligado
    | por omissão; liga-se com ACCOUNTING_PACK_ENABLED=true. Desligado, as rotas
    | /contabilidade respondem 404 a todos, o cartão não aparece e a fila de
    | leitura por IA não corre. Lê-se App\Support\Features::accounting().
    */
    'accounting' => filter_var(
        EnvDefault::get('ACCOUNTING_PACK_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN
    ),

    /*
    | LF-1814 — tradução das páginas do cliente (fase 1: inglês). Lista de
    | línguas, além do português, que o cliente pode escolher no seletor das
    | páginas públicas já migradas: CLIENT_PAGE_TRANSLATION=en. Ausente ou vazia
    | (o caso da Coolify): nenhuma, sem seletor, a página fica como hoje. Só se
    | aceitam as línguas que existem (hoje só `en`); o resto é ignorado. Liga-se
    | depois de uma pessoa rever as traduções. Lê-se
    | App\Support\Features::clientPageLanguages() (ou
    | `features.clientPageLanguages` no frontend).
    */
    'client_page_languages' => array_values(array_intersect(
        ['en'],
        array_map('trim', explode(',', strtolower((string) EnvDefault::get('CLIENT_PAGE_TRANSLATION', ''))))
    )),

    /*
    | LF-1712 — Plataforma 2.0, AG3: a agenda de trabalho (entradas ligadas a um
    | registo). Desligado por omissão; liga-se com PLATFORM_V2_AGENDA_ENABLED=true.
    | Desligado, /agenda/* responde 404 a todos e /calendario fica como hoje.
    | Lê-se App\Support\Features::agenda().
    */
    'platform_v2_agenda' => filter_var(
        EnvDefault::get('PLATFORM_V2_AGENDA_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN
    ),

    /*
    | LF-1710 — Plataforma 2.0, AG1: o motor «Precisa de ti» (o que espera por
    | cada pessoa, com um botão). Desligado por omissão; liga-se com
    | NEEDS_YOU_ENABLED=true. Desligado, nenhum fornecedor corre, as páginas
    | iniciais não recebem a prop `needsYou` e nada muda para ninguém. Lê-se
    | App\Support\Features::needsYou() (ou `features.needsYou` no frontend).
    */
    'needs_you' => filter_var(
        EnvDefault::get('NEEDS_YOU_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN
    ),

    /*
    | LF-1687 — Plataforma 2.0, C1: a página inicial 2.0 do CEO (indicadores,
    | «Só tu podes decidir», gráficos de 6 meses, Mida e Top 3). Desligado por
    | omissão; liga-se com HOME_V2_CEO_ENABLED=true e só faz efeito com a
    | banda 2.0 ligada (PLATFORM_V2_SHELL_ENABLED: é ela que dá o «Bom dia»).
    | Desligado, o CEO vê a página inicial de hoje e nada muda para ninguém.
    | Lê-se App\Support\Features::homeV2Ceo() (ou `features.homeV2Ceo` no
    | frontend).
    */
    'home_v2_ceo' => filter_var(
        EnvDefault::get('HOME_V2_CEO_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN
    ),

    /*
    | LF-100389 — WhatsApp das equipas de Seguros e Imobiliário (fase 1): a
    | conversa na apólice e no processo de imobiliário e os números por equipa.
    | FASE 1 NÃO ENVIA NADA: cada mensagem fica gravada como «Simulação — não
    | enviado», sem nenhuma chamada à Meta (o envio real é a fase 2). Desligado
    | por omissão; liga-se com WHATSAPP_TEAMS_ENABLED=true. Desligado, o painel
    | não aparece, as rotas respondem 404 e as definições dos números não
    | aparecem. Lê-se App\Support\Features::whatsappTeams().
    */
    // LF-1694 — proposta de seguro 2.0: CC primeiro, 5 passos (desligada por omissão).
    'insurance_proposal_2' => filter_var(
        EnvDefault::get('INSURANCE_PROPOSAL_2_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN
    ),

    'whatsapp_teams' => filter_var(
        EnvDefault::get('WHATSAPP_TEAMS_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN
    ),

    /*
    | LF-1701 — Plataforma 2.0, D9: as páginas da «Rede» (Contratos dos
    | consultores, Organograma, Rede comercial) no layout 2.0 (indicadores,
    | tabela paginada, coluna lateral). Desligado por omissão; liga-se com
    | NETWORK_V2_ENABLED=true. Desligado, as três páginas são as de hoje. Quem
    | abre cada página e o que vê lá dentro não mudam com a flag. Lê-se
    | App\Support\Features::networkV2().
    */
    'network_v2' => filter_var(
        EnvDefault::get('NETWORK_V2_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN
    ),

];
