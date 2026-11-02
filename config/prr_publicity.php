<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Publicitação do apoio do PRR (LF-1572)
    |--------------------------------------------------------------------------
    |
    | A L&F recebeu apoio do PRR (Linha IA nas PME) e as regras de publicitação
    | obrigam o beneficiário a mostrá-lo no seu site: a barra de logótipos e a
    | ficha do projeto. O texto é o da «FICHA WEB» entregue pela L&F, copiado
    | TAL COMO VEIO (aspas incluídas): não é texto de marketing, não reescrever.
    | A página /projetos-cofinanciados lê isto; o rodapé público liga-lhe.
    |
    */

    'sheet' => [
        ['label' => 'Aviso', 'value' => '03/C05-i14.01/2025 “Linha IA nas PME”'],
        ['label' => 'Projeto', 'value' => '25857 “FMB Connect.AI”'],
        ['label' => 'Entidade beneficiária', 'value' => 'GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL, LDA'],
        ['label' => 'Região de intervenção', 'value' => 'Norte'],
        ['label' => 'Custo total elegível', 'value' => '378.051,83 €'],
        ['label' => 'Apoio financeiro da União Europeia', 'value' => '283.538,87 €'],
    ],

    'objectives' => [
        'O projeto “FMB Connect.AI” tem como principal objetivo transformar digitalmente a empresa através da integração de soluções de Inteligência Artificial que permitam automatizar processos internos, aumentar a produtividade e melhorar a qualidade do serviço prestado nas áreas da mediação de seguros e da intermediação de crédito. Para tal, prevê o desenvolvimento e implementação de uma plataforma inteligente capaz de automatizar tarefas administrativas, apoiar a análise e validação de processos, disponibilizar assistentes virtuais, gerar dashboards e análises preditivas para suporte à decisão, integrar a informação das diferentes áreas de negócio e reforçar a segurança e a conformidade dos processos.',
        'As atividades do projeto incluem o levantamento e análise dos processos atuais da empresa, a definição dos requisitos funcionais e técnicos, o desenvolvimento e integração de uma plataforma com soluções de Inteligência Artificial. O projeto prevê ainda a configuração das integrações com os sistemas existentes, a realização de testes e validações, a implementação progressiva das soluções, a formação dos utilizadores, a produção de documentação técnica e operacional, o acompanhamento da gestão do projeto e dos indicadores de desempenho, bem como a contratação de dois recursos humanos especializados para assegurar a implementação, monitorização e operacionalização das ferramentas de IA. Espera-se que o projeto permita reduzir significativamente o tempo despendido em tarefas administrativas, diminuir erros e retrabalho, acelerar a submissão e validação de propostas e melhorar a capacidade de resposta aos clientes.',
        'O FMB Connect.AI pretende afirmar a empresa como uma PME inteligente, digital e sustentável, combinando tecnologia, eficiência e responsabilidade. O projeto contribuirá para reforçar a competitividade, transformar a digitalização em valor económico e posicionar a empresa como uma referência de transformação digital responsável, com impacto positivo na produtividade, inclusão e transição verde da economia portuguesa.',
    ],

    // Os logótipos e o cartaz são ficheiros de public/img/prr, referidos por
    // resources/js/lib/prrPublicity.js (a página e o rodapé público).

];
