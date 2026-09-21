<?php

namespace App\Services\Mida;

use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Only named, read-only platform pages may become browser actions. */
class MidaNavigation
{
    public const DESTINATIONS = [
        'monthly_receipts' => ['comissoes', 'os recibos do mês'],
        'commissions' => ['comissoes', 'as comissões'],
        'processes' => ['processes', 'os processos de crédito'],
        'policies' => ['proposal.review', 'as apólices'],
        'at_risk_policies' => ['reminders.at-risk', 'as apólices em risco'],
        'leads' => ['leads.index', 'as leads'],
        'documents' => ['documents', 'os documentos'],
        'notifications' => ['notifications.index', 'as notificações'],
        'calendar' => ['calendar', 'o calendário'],
    ];

    /**
     * Perfis a quem a plataforma mostra o cartão «Centro de Leads» na homepage.
     *
     * A rota /leads só exige sessão + email confirmado, mas em 17/09/2026 o
     * produto decidiu (LF-100250) que os perfis de crédito, marketing e academia
     * NÃO recebem o cartão. Abrir /leads para esses perfis punha a Mida a
     * oferecer um ecrã que a plataforma acabou de esconder — não é fuga de dados
     * (o LeadController filtra por estrutura), é a assistente a contradizer uma
     * decisão de produto.
     *
     * A audiência do cartão vive nos imports JSX das homepages, não numa lista
     * partilhada; não há fonte única de onde derivar isto em PHP. Para a lista
     * não voltar a divergir, MidaLeadCentreAudienceTest recalcula-a a partir da
     * árvore de componentes (Pages/Homepage/<Role>.jsx → … → LeadCenter) e falha
     * se deixar de coincidir com esta constante. A decisão de produto está
     * registada em tests/js/homepageLeadCenterCard.test.mjs.
     */
    public const LEAD_CENTRE_ROLES = [
        'CEO', 'Consultant', 'Coordinator', 'JuniorDistrictDirector',
        'NationalCoordinator', 'OperationsDirector', 'TeamDirector',
    ];

    /**
     * O substantivo de cada destino, em ascii minúsculo, como o utilizador (ou a
     * Mida) lhe chama. Partilhado por explicitCommand() — que lê o turno do
     * utilizador — e por claimedDestination(), que lê o que a Mida diz ter feito.
     * Ordem importa: 'apolices em risco' tem de ser testado antes de 'apolices'.
     */
    private const TARGET_NOUNS = [
        'calendar' => 'calendario',
        'notifications' => 'notificacoes',
        'processes' => 'processos(?: de credito)?',
        'at_risk_policies' => 'apolices em risco',
        'policies' => 'apolices',
        'documents' => 'documentos',
        // «Centro de Leads» é o nome que a plataforma dá ao ecrã na homepage.
        'leads' => '(?:centro de )?leads',
        'monthly_receipts' => 'recibos?(?: (?:do|deste) mes)?',
        'commissions' => 'comissoes',
    ];

    /**
     * Recognise only a complete, explicit command from the current user turn.
     * Negations, quotations, compound requests and unsupported filters fall
     * through to the model; never infer an action from the assistant's text.
     */
    public function explicitCommand(string $text): ?array
    {
        $text = Str::squish(Str::lower(Str::ascii($text)));
        $text = preg_replace('/[.!?]+$/', '', $text);
        $prefix = '(?:mida[, ]+)?(?:por favor[, ]+)?(?:abre|abrir|abra|mostra|mostrar|mostre|quero ver|quero abrir|vai para|ir para) ';
        $page = '(?:(?:a pagina|o ecra) (?:de|do|da|dos|das) )?';
        $article = '(?:(?:o|a|os|as|meu|minha|meus|minhas) )*';
        foreach (self::TARGET_NOUNS as $destination => $target) {
            if (preg_match('/\A' . $prefix . $page . $article . $target . '(?:,? por favor)?\z/', $text)) {
                return ['destination' => $destination];
            }
        }

        return null;
    }

    /**
     * Interjeições que a Mida põe antes da frase que interessa. Não mudam o que
     * a frase afirma, por isso não podem impedir a ancoragem na oração principal.
     */
    private const INTERJECTIONS = 'claro|com certeza|certamente|certo|perfeito|sem problema|sem problemas'
        . '|ok|okay|muito bem|combinado|entendido|com todo o gosto|com gosto|otimo|excelente|boa|sim'
        . '|feito|pronto|aqui esta|aqui tem|ora bem|e claro';

    /**
     * Advérbios que se intrometem entre as peças da forma verbal sem lhe mudar a
     * força: «vou JÁ abrir», «estou a abrir JÁ», «a abrir, DE IMEDIATO, o …».
     */
    private const ADVERBS = 'ja|agora|entao|de imediato|imediatamente|desde ja|de seguida|a seguir'
        . '|rapidamente|neste momento|em seguida';

    /**
     * Marcas de que a frase NÃO afirma um facto presente: negação, condição,
     * frequência, sequência, modalidade. Bastam em qualquer ponto da frase —
     * «vou abrir o calendário SÓ DEPOIS DE confirmar» tem a condição no fim.
     *
     * O `(?<!-)` antes de `se` deixa passar o clítico reflexo («carrega-se»),
     * que não é a conjunção condicional.
     */
    private const NOT_ASSERTIVE = 'nao|nunca|jamais|caso|quando|sempre que|assim que|logo que'
        . '|depois de|antes de|da proxima vez|so|apenas|somente|normalmente|geralmente|habitualmente'
        . '|costumo|costumamos|em vez de|ao inves de|talvez|enquanto|desde que|a menos que|embora'
        . '|apesar|posso|podia|poderia|podemos|devo|deveria|devia|quiser|queira|quisesse|primeiro';

    /**
     * Ler o turno da Mida e devolver o destino que ela AFIRMA estar a abrir.
     *
     * O terceiro caminho do «descrever versus fazer»: o modelo não chama a
     * ferramenta e limita-se a dizer «Claro! A abrir o calendário… já o tem no
     * ecrã.». Nada verificava isso — era exactamente o bug que esta feature
     * existe para corrigir, mitigado só pelo prompt.
     *
     * ----------------------------------------------------------------- limites
     * A primeira versão deste detector procurava «verbo assertivo + substantivo»
     * em QUALQUER ponto da frase, com `nao` como único filtro. A revisão da PR
     * #347 mostrou que oito de nove frases explicativas plausíveis disparavam —
     * incluindo «Nunca vou abrir os processos sem o seu pedido» (promete o
     * contrário do que fazia) e «O seu total é 1.234 €. Se quiser, vou abrir as
     * comissões» (que apagava o número pedido). Navegar por engano é mau;
     * apagar a resposta certa do utilizador é pior do que o bug original.
     *
     * Três travões, todos necessários:
     *   1. a forma assertiva tem de ser a ORAÇÃO PRINCIPAL — ancorada no início
     *      da frase, tolerando só interjeições e advérbios;
     *   2. a frase não pode conter marcas de condição, negação, frequência ou
     *      modalidade (self::NOT_ASSERTIVE), nem ser uma pergunta;
     *   3. (no MidaChatService) o turno do UTILIZADOR tem de parecer um pedido
     *      de navegação — ver navigationRequest(). Uma afirmação numa resposta a
     *      «como é que eu filtro as comissões?» nunca é executada.
     *
     * O que continua a escapar, de propósito: o presente simples sem clítico
     * lido como oferta, frases em inglês, e uma afirmação correcta num turno em
     * que o utilizador não pediu nada (fica por cumprir, como antes desta PR —
     * mas o texto dele nunca é destruído). Preferimos deixar a resposta intacta
     * e não navegar a navegar e apagá-la.
     */
    public function claimedDestination(string $assistantText): ?string
    {
        return $this->claim($assistantText)['destination'] ?? null;
    }

    /**
     * Como claimedDestination(), mas devolve também a frase exacta (tal como
     * aparece no texto original) que faz a afirmação. O MidaChatService precisa
     * dela para substituir SÓ essa frase quando a navegação é recusada, em vez
     * de deitar fora a mensagem inteira.
     *
     * @return array{destination: string, sentence: string}|null
     */
    public function claim(string $assistantText): ?array
    {
        // Frase a frase: a condição de uma frase não pode qualificar a afirmação
        // de outra, nem o contrário («Não abri as leads. A abrir o calendário…»).
        // Quebras de linha contam como fim de frase: um item de lista não é a
        // oração principal de nada.
        $sentences = preg_split('/(?<=[.!?\x{2026}])\s+|\R+/u', trim($assistantText), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($sentences as $sentence) {
            $destination = self::claimIn($sentence);
            if ($destination !== null) {
                return ['destination' => $destination, 'sentence' => $sentence];
            }
        }

        return null;
    }

    /**
     * O turno do utilizador parece um pedido de navegação?
     *
     * Versão relaxada do explicitCommand(): sem âncoras, tolerando clíticos,
     * cortesias e complementos («leva-me ao calendário, por favor», «quero ver
     * as comissões deste ano», «quero saber o total do meu recibo»). Não decide
     * nada sozinha — só autoriza o MidaChatService a cumprir uma afirmação da
     * Mida. Perguntas de instrução («como…», «quanto…», «qual…») pedem
     * explicação, não navegação, e são excluídas antes de mais nada.
     */
    public function navigationRequest(string $text): bool
    {
        $text = self::normalise($text);
        if ($text === '') {
            return false;
        }
        if (preg_match('/\b(?:como|porque|por que|quando|qual|quais|quanto|quantos|quanta|quantas)\b/', $text)) {
            return false;
        }
        $clitic = '(?:-(?:me|nos|lhe|lhes|lo|la|los|las))?';
        $action = '(?:abr(?:e|es|a|am|ir|i|o)|mostr(?:a|as|e|em|ar|o)|ver|veja|vejo|lev(?:a|as|e|em|ar|o)'
            . '|aced(?:e|es|a|er)|naveg(?:a|as|ar)|consult(?:a|ar)|entr(?:a|ar)|ir|vai|vamos|va)';
        $desire = '(?:quero|queria|gostaria|preciso|precisava|podes|pode|podia|poderia|consegues|consegue'
            . '|da-me|de-me|deixa-me)';
        $asks = preg_match('/\b(?:' . $action . ')' . $clitic . '\b/', $text)
            || preg_match('/\b' . $desire . '\b/', $text);
        if (!$asks) {
            return false;
        }

        return (bool) preg_match('/\b(?:' . implode('|', self::TARGET_NOUNS) . ')\b/', $text);
    }

    /**
     * Substituir, no texto original, apenas a frase indicada. Usado para trocar
     * uma afirmação recusada pelo motivo da recusa sem destruir o resto da
     * resposta (um total já calculado, por exemplo).
     */
    public static function replaceSentence(string $text, string $sentence, string $replacement): string
    {
        $position = mb_strpos($text, $sentence);
        if ($position === false) {
            return $replacement;
        }
        $rebuilt = trim(mb_substr($text, 0, $position) . $replacement . mb_substr($text, $position + mb_strlen($sentence)));

        return $rebuilt === '' ? $replacement : $rebuilt;
    }

    /** Minúsculas, sem acentos, sem pontuação (menos o hífen dos clíticos). */
    private static function normalise(string $text): string
    {
        $text = Str::lower(Str::ascii($text));

        return Str::squish((string) preg_replace('/[^a-z0-9\- ]+/', ' ', $text));
    }

    /** O destino afirmado numa única frase, ou null. */
    private static function claimIn(string $sentence): ?string
    {
        // Uma pergunta não afirma nada («Abro-lhe o calendário, quer?»).
        if (str_contains($sentence, '?')) {
            return null;
        }
        $text = self::normalise($sentence);
        if ($text === '' || preg_match('/(?:(?<!-)\bse\b|\b(?:' . self::NOT_ASSERTIVE . ')\b)/', $text)) {
            return null;
        }
        // As interjeições saem para que a ancoragem veja a oração principal.
        $text = (string) preg_replace('/\A(?:(?:' . self::INTERJECTIONS . ') )+/', '', $text);

        $adverbs = '(?:(?:' . self::ADVERBS . ') )*';
        $clitic = '(?:-(?:lhe|lhes|lo|la|los|las|nos|me|o|a|os|as))?';
        // «abrir-lhe» mantém o infinitivo; «levá-lo» corta o -r (ascii: «leva-lo»).
        $infinitive = '(?:(?:abrir|mostrar|apresentar|exibir|redirecionar|encaminhar|levar|navegar|aceder|carregar)' . $clitic
            . '|(?:abri|mostra|apresenta|exibi|redireciona|encaminha|leva|navega|acede|carrega)-(?:lhe|lhes|lo|la|los|las|nos|me))';
        $preterite = '(?:abri|abrimos|mostrei|mostramos|apresentei|apresentamos|exibi|redirecionei|redirecionamos'
            . '|encaminhei|encaminhamos|levei|levamos|naveguei|navegamos|acedi|acedemos|carreguei|carregamos)' . $clitic;
        $future = '(?:abrirei|abriremos|mostrarei|mostraremos|apresentarei|exibirei|redirecionarei|redirecionaremos'
            . '|encaminharei|levarei|levaremos|navegarei|acederei|carregarei)' . $clitic;
        $gerund = '(?:abrindo|mostrando|apresentando|exibindo|redirecionando|encaminhando|levando|navegando'
            . '|acedendo|carregando)' . $clitic;
        // Presente simples só com clítico: «levo-o ao calendário» afirma, «abro o
        // calendário» lê-se em PT-PT tantas vezes como oferta que fica de fora.
        $present = '(?:abro|mostro|apresento|exibo|redireciono|encaminho|levo|navego|acedo|carrego)'
            . '-(?:lhe|lhes|lo|la|los|las|nos|o|a|os|as)';
        $assertive = '(?:'
            . $adverbs . '(?:(?:eu )?(?:estou|estamos) )?' . $adverbs . 'a ' . $adverbs . $infinitive
            . '|' . $adverbs . '(?:eu )?(?:vou|vamos|irei|iremos) ' . $adverbs . $infinitive
            . '|' . $adverbs . '(?:eu )?(?:' . $preterite . '|' . $future . '|' . $gerund . '|' . $present . ')'
            . ')';
        $preposition = '(?:(?:para|ate|em|a|ao|aos|as|na|no|nas|nos) )?';
        $page = '(?:(?:o|a) )?(?:(?:pagina|area|seccao|secao|separador|ecra|vista|lista|ecran) (?:de|do|da|dos|das) )?';
        $article = '(?:(?:o|a|os|as|ao|aos|do|da|dos|das|no|na|nos|nas|seu|sua|seus|suas|meu|minha|meus|minhas) )*';
        foreach (self::TARGET_NOUNS as $destination => $target) {
            // \A: a forma assertiva tem de ser a oração principal da frase.
            if (preg_match('/\A' . $assertive . ' ' . $adverbs . $preposition . $page . $article . $target . '\b/', $text)) {
                return $destination;
            }
        }

        return null;
    }

    public function resolve(array $args, User $user): array
    {
        $destination = $args['destination'] ?? null;
        if (!is_string($destination) || !isset(self::DESTINATIONS[$destination])) {
            return $this->failure('Não reconheço essa página. Indique qual pretende abrir.');
        }
        // Match ProcessManagementController::checkAccess, including its training view.
        if ($destination === 'processes' && !in_array($user->getRoleNames()->first(), [
            'CreditManager', 'CreditTeamManager', 'CEO', 'Consultant', 'TeamDirector',
            'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator',
            'AdministrativeCoordinator', 'OperationsDirector', 'FinancialDirector', 'Trainee',
        ], true)) {
            return $this->failure('Não tem acesso a esta página com o seu perfil.');
        }
        if (in_array($destination, ['policies', 'at_risk_policies'], true) && !$user->can_access_insurance) {
            return $this->failure('Não tem acesso a esta página: a área de seguros não está disponível para o seu perfil.');
        }
        // Match ProposalsController::reviewProposals: insurance access alone is not enough.
        if ($destination === 'policies' && !in_array($user->getRoleNames()->first(), [
            'CEO', 'Coordinator', 'FinancialDirector', 'AdministrativeCoordinator',
            'TeamDirector', 'JuniorDistrictDirector', 'CreditTeamManager', 'Consultant', 'Trainee',
        ], true)) {
            return $this->failure('Não tem acesso a esta página com o seu perfil.');
        }
        // A rota exige email confirmado; o produto restringe ainda mais quem vê
        // o Centro de Leads (ver LEAD_CENTRE_ROLES). A Mida segue a plataforma,
        // não o middleware em bruto.
        if ($destination === 'leads' && !in_array($user->getRoleNames()->first(), self::LEAD_CENTRE_ROLES, true)) {
            // A recusa tem de ser VERDADE: ao contrário de /processes e
            // /proposta/revisao, a rota /leads só exige email confirmado — quem
            // colar o URL na barra entra. O que não existe é o ecrã no perfil
            // dele, e é isso que a frase diz.
            return $this->failure('Esse ecrã não faz parte do seu perfil.');
        }
        if ($destination === 'leads' && !$user->hasVerifiedEmail()) {
            return $this->failure('Confirme o seu endereço de email antes de abrir esta página.');
        }

        [$routeName, $label] = self::DESTINATIONS[$destination];
        if (!Route::has($routeName)) {
            return $this->failure('Esta página não está disponível neste ambiente.');
        }
        // /apolices redirects here without selecting the policies tab.
        $parameters = $destination === 'policies' ? ['view' => 'policies'] : [];
        if ($destination === 'monthly_receipts' || isset($args['month']) || isset($args['year'])) {
            if (!in_array($destination, ['monthly_receipts', 'commissions'], true)) {
                return $this->failure('Esse destino ainda não suporta um filtro por mês.');
            }
            $parameters = ['month' => $args['month'] ?? now()->month, 'year' => $args['year'] ?? now()->year];
            if (Validator::make($parameters, ['month' => 'required|integer|between:1,12', 'year' => 'required|integer|between:2000,2100'])->fails()) {
                return $this->failure('Indique um mês e ano válidos.');
            }
            // `integer` aceita ' 9 ' (o FILTER_VALIDATE_INT tolera espaços) e a
            // string chegaria crua ao query string: /comissoes?month=%209%20.
            // O destino é um inteiro; passa a sê-lo aqui, depois de validado.
            $parameters = ['month' => (int) $parameters['month'], 'year' => (int) $parameters['year']];
            $label .= sprintf(' (%02d/%04d)', $parameters['month'], $parameters['year']);
        }
        $action = ['url' => route($routeName, $parameters, false), 'label' => $label];

        return ['ok' => true, 'navigation' => $action, 'content' => json_encode($action, JSON_UNESCAPED_UNICODE)];
    }

    private function failure(string $message): array
    {
        return ['ok' => false, 'content' => json_encode(['error' => $message], JSON_UNESCAPED_UNICODE)];
    }
}
