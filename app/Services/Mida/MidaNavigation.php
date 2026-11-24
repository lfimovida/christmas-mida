<?php

namespace App\Services\Mida;

use App\Http\Controllers\HomepageController;
use App\Models\User;
use App\Policies\MidaMeetingFinancePolicy;
use App\Support\DashboardObjectiveShortcuts;
use App\Support\HomepageNavigationAccess;
use App\Support\MidaMeetingAccess;
use App\Support\WhatsAppUnmatchedAccess;
use App\Support\ProcessManagementAccess;
use App\Support\ReviewProposalsAccess;
use App\Support\VisualDesignerAccess;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Only named, read-only platform pages may become browser actions. */
class MidaNavigation
{
    public const DESTINATIONS = [
        // Personal commissions by default; CEO/FinancialDirector resolve to the
        // financial card's route below.
        'monthly_receipts' => ['comissoes', 'os recibos do mês'],
        'commissions' => ['comissoes', 'as comissões'],
        // LF-1399 — DE, DDJ e Coordenador Nacional (HierarchyFinanceScope).
        'team_commissions' => ['commissions.team', 'as comissões da equipa'],
        'processes' => ['processes', 'os processos de crédito'],
        // O simulador interno: a página «Simular» (/simular) oferece-o a todos
        // os perfis autenticados. A rota tem `verified`: desde a LF-100154 trava
        // quem mudou o email e ainda não o confirmou, e a Mida também (resolve()).
        'credit_simulator' => ['credit-simulator.internal', 'o simulador de crédito'],
        'policies' => ['proposal.review', 'as apólices'],
        // LF-101046 — o separador «Propostas» do Rever (a mesma rota sem `view`).
        'review_proposals' => ['proposal.review', 'as propostas para rever'],
        'at_risk_policies' => ['reminders.at-risk', 'as apólices em risco'],
        // LF-100712 — o nome que a plataforma dá ao ecrã (cartão da homepage).
        'leads' => ['leads.index', 'o Centro de Leads'],
        'documents' => ['documents', 'os documentos'],
        'notifications' => ['notifications.index', 'as notificações'],
        'calendar' => ['calendar', 'o calendário'],
        // LF-100512 — o painel das reuniões da Mida (MidaMeetingAccess).
        'mida_meetings' => ['mida-meetings.index', 'as reuniões da Mida'],
        'mida_finance' => ['mida-meetings.finance', 'o painel financeiro da Mida'],
        // LF-1132 — WhatsAppUnmatchedAccess (o `role:` da rota).
        'whatsapp_unmatched' => ['whatsapp-unmatched.index', 'as mensagens WhatsApp por associar'],
        // LF-1592 — «O Meu Contrato» (LF-1161): ConsultantContractAccess, por pessoa.
        'my_contract' => ['academy.trainee.contract', 'O Meu Contrato'],
        // LF-101039 — sem estes dois, «em que lugar estou no ranking» abria os
        // recibos e «as simulações que guardei» o simulador (o enum só tinha
        // destinos vizinhos). As mesmas guardas que o mapa (platformMap).
        'ranking' => ['ranking.index', 'o ranking'],
        'simulation_history' => ['simulations.history', 'o histórico de simulações'],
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
     * partilhada; não há fonte única de onde derivar isto em PHP. SuperAdmin
     * usa a homepage CEO através de HomepageController::homepageRole(). Para a lista
     * não voltar a divergir, MidaLeadCentreAudienceTest recalcula-a a partir da
     * árvore de componentes (Pages/Homepage/<Role>.jsx → … → LeadCenter) e falha
     * se deixar de coincidir com esta constante. A decisão de produto está
     * registada em tests/js/homepageLeadCenterCard.test.mjs.
     */
    public const LEAD_CENTRE_ROLES = [
        'CEO', 'Consultant', 'Coordinator', 'JuniorDistrictDirector',
        'NationalCoordinator', 'OperationsDirector', 'TeamDirector',
    ];

    /** The Academy cards use their own pages rather than the generic library/calendar. */
    public const ACADEMY_DESTINATIONS = [
        'AcademyDirector' => ['documents' => 'academy.documents.index', 'calendar' => 'academy.schedule.index'],
        'Trainer' => ['documents' => 'academy.trainer.documents.index', 'calendar' => 'academy.trainer.schedule.index'],
        'Trainee' => ['documents' => 'academy.trainee.documents', 'calendar' => 'academy.trainee.schedule'],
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
        // Antes de «processos de credito»: sem destino próprio, o modelo
        // mandava «abre o simulador de crédito» para /processos.
        'credit_simulator' => 'simulador de credito(?: habitacao)?',
        'processes' => 'processos(?: de credito)?',
        'at_risk_policies' => 'apolices em risco',
        // Antes de «apolices»: «as propostas para rever» é o outro separador do Rever.
        'review_proposals' => '(?:propostas (?:para|a|por) rever|rever propostas)',
        'policies' => 'apolices',
        'documents' => 'documentos',
        // «Centro de Leads» é o nome que a plataforma dá ao ecrã na homepage.
        'leads' => '(?:centro de )?leads',
        'monthly_receipts' => 'recibos?(?: (?:do|deste) mes)?',
        // Antes de «comissoes»: senão «as comissões da equipa» abria as próprias.
        'team_commissions' => 'comissoes da (?:minha )?equipa',
        'commissions' => 'comissoes',
        'mida_meetings' => 'reunioes(?: da mida)?',
        'mida_finance' => '(?:painel )?financeiro(?: da mida)?',
        'whatsapp_unmatched' => '(?:mensagens )?whats ?app por associar',
        // Só formas na primeira pessoa: «o contrato» solto é de um processo ou casa.
        'my_contract' => 'meu contrato(?: de (?:consultor|formacao))?',
        'ranking' => 'ranking',
        'simulation_history' => 'historico (?:das |de )?simulacoes',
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
     * `também` está cá por causa do MEDIUM A: «Vou abrir TAMBÉM os processos»
     * é a forma exacta da segunda afirmação que ficava de pé por cumprir.
     */
    private const ADVERBS = 'ja|agora|entao|de imediato|imediatamente|desde ja|de seguida|a seguir'
        . '|rapidamente|neste momento|em seguida|tambem|igualmente';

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
     * Morfologia de cada verbo que pode afirmar uma navegação, escrita à mão
     * porque PT-PT não a deriva de um radical (-ar/-er/-ir divergem e há
     * irregulares: «naveguei», «carreguei»).
     *
     * `clitic` é o radical que fica quando o clítico se junta ao infinitivo e
     * come o -r: «levá-lo» → ascii «leva-lo», «redirecioná-lo» → «redireciona-lo».
     */
    private const VERB_FORMS = [
        'abrir' => ['abrir', 'abri', 'abri|abrimos', 'abrirei|abriremos', 'abrindo', 'abro'],
        'redirecionar' => ['redirecionar', 'redireciona', 'redirecionei|redirecionamos', 'redirecionarei|redirecionaremos', 'redirecionando', 'redireciono'],
        'encaminhar' => ['encaminhar', 'encaminha', 'encaminhei|encaminhamos', 'encaminharei|encaminharemos', 'encaminhando', 'encaminho'],
        'levar' => ['levar', 'leva', 'levei|levamos', 'levarei|levaremos', 'levando', 'levo'],
        'mostrar' => ['mostrar', 'mostra', 'mostrei|mostramos', 'mostrarei|mostraremos', 'mostrando', 'mostro'],
        'apresentar' => ['apresentar', 'apresenta', 'apresentei|apresentamos', 'apresentarei|apresentaremos', 'apresentando', 'apresento'],
        'exibir' => ['exibir', 'exibi', 'exibi|exibimos', 'exibirei|exibiremos', 'exibindo', 'exibo'],
        'navegar' => ['navegar', 'navega', 'naveguei|navegamos', 'navegarei|navegaremos', 'navegando', 'navego'],
        'aceder' => ['aceder', 'acede', 'acedi|acedemos', 'acederei|acederemos', 'acedendo', 'acedo'],
        'carregar' => ['carregar', 'carrega', 'carreguei|carregamos', 'carregarei|carregaremos', 'carregando', 'carrego'],
    ];

    /**
     * Os verbos cujo sentido é SEMPRE «mudar o utilizador de ecrã».
     *
     * Os restantes (`mostrar`, `apresentar`, `exibir`, `navegar`, `aceder`,
     * `carregar`) tanto podem querer dizer isso como outra coisa inteiramente:
     * «A carregar os documentos do recibo para o servidor», «Vou navegar para as
     * apólices consigo ao telefone». Continuam a contar como afirmação — senão
     * perdíamos metade das detecções do PT-PT real — mas só estes quatro dão
     * confiança suficiente para REESCREVER uma frase que não foi cumprida (ver
     * MidaChatService). Detectar de mais custa uma navegação a menos; reescrever
     * de mais custa texto do utilizador.
     */
    private const UNAMBIGUOUS_VERBS = ['abrir', 'redirecionar', 'encaminhar', 'levar'];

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
     * Quatro travões, todos necessários:
     *   1. (no MidaChatService) o turno do UTILIZADOR tem de parecer um pedido
     *      de navegação — ver navigationRequest();
     *   2. (no MidaChatService) e tem de nomear O MESMO destino — ver
     *      requestedDestinations(). Sem isto, «A carregar os documentos…» numa
     *      resposta a «abre-me as comissões» levava o utilizador a /documentos:
     *      pior do que não navegar;
     *   3. a forma assertiva tem de ser a ORAÇÃO PRINCIPAL — ancorada no início
     *      da frase, tolerando só interjeições e advérbios;
     *   4. a frase não pode conter marcas de condição, negação, frequência ou
     *      modalidade (self::NOT_ASSERTIVE), nem ser uma pergunta.
     *
     * O QUE O TRAVÃO 1 CUSTA, por inteiro: não é «um turno em que o utilizador
     * não pediu nada», é «um turno cuja FORMA o navigationRequest() não
     * reconhece». Isso inclui anáforas («leva-me lá»), seguimentos curtos («e as
     * comissões?», «os documentos») e perguntas com uma ordem anexada
     * («Quantos processos tenho? abre os processos») — o filtro de palavras de
     * instrução dispara em qualquer posição, ao contrário dos travões 3 e 4, que
     * têm lógica posicional. Nesses turnos a afirmação fica por cumprir, que é o
     * comportamento anterior a esta PR, e o texto NUNCA é destruído. A posição
     * do filtro está cardada à parte.
     *
     * O que continua a escapar ao detector, também de propósito: o presente
     * simples sem clítico lido como oferta, e frases em inglês.
     */
    public function claimedDestination(string $assistantText): ?string
    {
        return $this->claims($assistantText)[0]['destination'] ?? null;
    }

    /**
     * TODAS as frases do turno que afirmam um destino do catálogo, por ordem.
     *
     * Era `claim()` e parava na primeira. A revisão da #347 mostrou o custo: com
     * «A abrir o calendário. Vou abrir também os processos de crédito.» o
     * calendário abria, a segunda frase ficava de pé — e o «descrever versus
     * fazer» voltava pela porta que abrimos para o fechar. O chamador precisa de
     * ver a mensagem toda para cumprir uma e não deixar as outras a mentir.
     *
     * `offset` é a posição em BYTES da frase no texto original, para o chamador
     * poder substituir cirurgicamente sem tocar no resto. `certain` diz se o
     * verbo é um dos que só pode querer dizer navegação (UNAMBIGUOUS_VERBS).
     *
     * @return list<array{destination: string, sentence: string, offset: int, certain: bool}>
     */
    public function claims(string $assistantText): array
    {
        $found = [];
        foreach (self::sentences($assistantText) as [$sentence, $offset]) {
            $destination = self::claimIn($sentence, self::VERB_FORMS);
            if ($destination === null) {
                continue;
            }
            $found[] = [
                'destination' => $destination,
                'sentence' => $sentence,
                'offset' => $offset,
                'certain' => self::claimIn($sentence, array_intersect_key(
                    self::VERB_FORMS,
                    array_flip(self::UNAMBIGUOUS_VERBS)
                )) !== null,
            ];
        }

        return $found;
    }

    /**
     * Os destinos do catálogo que o turno do UTILIZADOR nomeia.
     *
     * O travão 1 pergunta SE o utilizador quis navegar; este pergunta PARA ONDE.
     * Sem a segunda pergunta, uma afirmação sobre um ecrã qualquer cumpria-se num
     * turno que pedia outro — reproduzido na 2.ª volta da revisão da #347, com o
     * utilizador a pedir as comissões e a aterrar em /documentos.
     *
     * @return list<string>
     */
    public function requestedDestinations(string $text): array
    {
        $text = self::normalise($text);
        $found = [];
        foreach (self::TARGET_NOUNS as $destination => $target) {
            if (preg_match('/\b(?:' . $target . ')\b/', $text)) {
                $found[] = $destination;
            }
        }
        // «recibos» e «comissões» são o mesmo ecrã (/comissoes, com e sem filtro
        // de mês): pedir um autoriza a afirmação sobre o outro.
        if (array_intersect($found, ['monthly_receipts', 'commissions']) !== []) {
            $found = array_merge($found, ['monthly_receipts', 'commissions']);
        }

        return array_values(array_unique($found));
    }

    /**
     * O turno do utilizador parece um pedido de navegação?
     *
     * Versão relaxada do explicitCommand(): sem âncoras, tolerando clíticos,
     * cortesias e complementos («leva-me ao calendário, por favor», «quero ver
     * as comissões deste ano», «quero saber o total do meu recibo»). Não decide
     * nada sozinha — só autoriza o MidaChatService a cumprir uma afirmação da
     * Mida. Perguntas de instrução («como…», «quanto…», «qual…») pedem
     * explicação, não navegação, e são excluídas antes de mais nada (ver o custo
     * completo no docblock de claimedDestination()).
     */
    public function navigationRequest(string $text): bool
    {
        $normalised = self::normalise($text);
        if ($normalised === '') {
            return false;
        }
        if (preg_match('/\b(?:como|porque|por que|quando|qual|quais|quanto|quantos|quanta|quantas)\b/', $normalised)) {
            return false;
        }
        $clitic = '(?:-(?:me|nos|lhe|lhes|lo|la|los|las))?';
        $action = '(?:abr(?:e|es|a|am|ir|i|o)|mostr(?:a|as|e|em|ar|o)|ver|veja|vejo|lev(?:a|as|e|em|ar|o)'
            . '|aced(?:e|es|a|er)|naveg(?:a|as|ar)|consult(?:a|ar)|entr(?:a|ar)|ir|vai|vamos|va)';
        $desire = '(?:quero|queria|gostaria|preciso|precisava|podes|pode|podia|poderia|consegues|consegue'
            . '|da-me|de-me|deixa-me)';
        $asks = preg_match('/\b(?:' . $action . ')' . $clitic . '\b/', $normalised)
            || preg_match('/\b' . $desire . '\b/', $normalised);

        return (bool) $asks && $this->requestedDestinations($text) !== [];
    }

    /**
     * LF-100712 — o alvo de uma ação de página, pela chave do catálogo (nunca
     * pelo rótulo): form:lead_create, record:process, destination:calendar.
     */
    public static function actionTarget(string $tool, array $args): string
    {
        if ($tool === 'open_page') {
            return is_string($args['form'] ?? null) ? 'form:'.$args['form']
                : 'record:'.(is_string($args['record_type'] ?? null) ? $args['record_type'] : '');
        }

        return 'destination:'.(is_string($args['destination'] ?? null) ? $args['destination'] : '');
    }

    /**
     * LF-100712 — a impressão digital de uma chamada: HMAC-SHA256 (chave
     * derivada da APP_KEY) da ferramenta, do alvo e dos argumentos
     * canonicalizados. Só serve para comparar duas chamadas por igualdade;
     * nem os argumentos nem os valores ficam guardados.
     */
    public static function actionHash(string $tool, array $args): string
    {
        $fields = $tool === 'open_page' && is_string($args['form'] ?? null) ? (self::PREFILL_FORMS[$args['form']]['fields'] ?? []) : [];
        $phoneKeys = array_keys(array_filter($fields, fn ($rule) => ($rule['type'] ?? null) === 'phone'));
        $payload = json_encode([$tool, self::actionTarget($tool, $args), self::canonicalArgs($args, $phoneKeys)], JSON_UNESCAPED_UNICODE);

        return hash_hmac('sha256', (string) $payload, 'mida-action|'.config('app.key'));
    }

    /**
     * Chaves ordenadas; texto só aparado e com espaços colapsados (maiúsculas
     * e acentos contam: «Conceicao» → «Conceição» é uma correção); números
     * como texto («5077» = 5077); vazios e nulos largados. Os campos de
     * telefone do catálogo (type=phone) perdem espaços, pontos, traços e um
     * +351/00351 inicial — e só esses.
     *
     * @param  list<string>  $phoneKeys
     */
    private static function canonicalArgs(array $args, array $phoneKeys = []): array
    {
        $out = [];
        foreach ($args as $key => $value) {
            if (is_array($value)) {
                $value = self::canonicalArgs($value, $phoneKeys);
                if ($value === []) {
                    continue;
                }
            } elseif (is_string($value) || is_int($value) || is_float($value)) {
                $value = Str::squish((string) $value);
                if (in_array($key, $phoneKeys, true)) {
                    $value = (string) preg_replace('/\A(?:\+351|00351)/', '', (string) preg_replace('/[\s.()\-]+/', '', $value));
                }
                if ($value === '') {
                    continue;
                }
            } elseif ($value === null) {
                continue;
            }
            $out[(string) $key] = $value;
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /**
     * Um pedido explícito para (re)abrir: abre/abrir/reabre, «volta a abrir»,
     * «de novo», «novamente», ou «outra vez» junto de um formulário/página.
     * «Mostra-me…», «vamos ver…» ou «leva-me…» não contam: são perguntas ou
     * navegação para onde a pessoa já está.
     */
    public static function reopenRequested(string $text): bool
    {
        $text = self::normalise($text);
        $noun = '(?:formulario|pagina|ecra|ficha)';

        return (bool) preg_match('/\b(?:abr(?:e|es|a|ir)|reabr(?:e|es|a|ir)|de novo|novamente)\b/', $text)
            || (bool) preg_match('/\b'.$noun.'\b.{0,30}\boutra vez\b|\boutra vez\b.{0,30}\b'.$noun.'\b/', $text);
    }

    /**
     * LF-100712 — esta chamada repete, tal e qual, uma ação já feita?
     *
     * A guarda visa só o bug medido (DEV, conversa 443: o formulário «Nova
     * lead» aberto outra vez numa pergunta de contagem): a chamada é idêntica
     * à última ação concluída (mesma ferramenta, mesmo alvo, mesmos argumentos
     * — args_hash) e a mensagem não pede para reabrir. Qualquer argumento
     * diferente (outro registo, outro mês, um campo tirado ou corrigido)
     * passa. O MidaChatService só recusa se, além disto, o alvo ainda estiver
     * à frente da pessoa (o contexto da página).
     *
     * @param  array{tool?: string, target?: string, args_hash?: string}  $previous  a marca action_done
     */
    public static function repeatsAction(array $previous, string $tool, array $args, string $text): bool
    {
        return ($previous['tool'] ?? null) === $tool
            && ($previous['target'] ?? null) === self::actionTarget($tool, $args)
            && is_string($previous['args_hash'] ?? null)
            && hash_equals($previous['args_hash'], self::actionHash($tool, $args))
            && ! self::reopenRequested($text);
    }

    /**
     * Substituir, no texto original, as frases indicadas — e só essas.
     *
     * Usado para trocar afirmações que não se cumpriram pelo motivo (ou por uma
     * frase honesta) sem destruir o resto da resposta: um total já calculado por
     * uma ferramenta, por exemplo. As edições são aplicadas do fim para o
     * princípio para os offsets se manterem válidos.
     *
     * @param list<array{offset: int, sentence: string, text: string}> $edits
     */
    public static function replaceSentences(string $text, array $edits): string
    {
        usort($edits, fn ($a, $b) => $b['offset'] <=> $a['offset']);
        foreach ($edits as $edit) {
            $text = substr_replace($text, $edit['text'], $edit['offset'], strlen($edit['sentence']));
        }
        // A substituição pode deixar dois espaços onde havia uma frase.
        return trim((string) preg_replace('/[ \t]{2,}/', ' ', $text));
    }

    /**
     * Partir o texto em frases, com a posição de cada uma.
     *
     * Só se corta num ponto final (ou `!`, `?`, `…`) quando o que vem a seguir
     * NÃO é minúscula. Sem essa condição, «A abrir o calendário… já o tem no
     * ecrã.» ficava em duas, e substituir a primeira deixava «… recusa. já o tem
     * no ecrã.» — português partido à vista do utilizador (achado da 2.ª volta da
     * revisão da #347). Juntar de mais é o lado seguro: uma frase maior tem mais
     * hipóteses de conter uma marca de NOT_ASSERTIVE e de falhar a ancoragem.
     *
     * @return list<array{0: string, 1: int}>
     */
    private static function sentences(string $text): array
    {
        $pieces = preg_split(
            '/(?<=[.!?\x{2026}])\s+(?![\p{Ll}])|\R+/u',
            trim($text),
            -1,
            PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE
        );

        return $pieces === false ? [] : $pieces;
    }

    /** Minúsculas, sem acentos, sem pontuação (menos o hífen dos clíticos). */
    private static function normalise(string $text): string
    {
        $text = Str::lower(Str::ascii($text));

        return Str::squish((string) preg_replace('/[^a-z0-9\- ]+/', ' ', $text));
    }

    /**
     * O destino afirmado numa única frase, ou null.
     *
     * @param array<string, list<string>> $verbs subconjunto de self::VERB_FORMS
     */
    private static function claimIn(string $sentence, array $verbs): ?string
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
        $infinitives = $clitics = $preterite = $future = $gerund = $present = [];
        foreach ($verbs as [$infinitive, $cliticStem, $pret, $fut, $ger, $pres]) {
            $infinitives[] = $infinitive;
            $clitics[] = $cliticStem;
            $preterite[] = $pret;
            $future[] = $fut;
            $gerund[] = $ger;
            $present[] = $pres;
        }
        // «abrir-lhe» mantém o infinitivo; «levá-lo» corta o -r (ascii: «leva-lo»).
        $infinitive = '(?:(?:' . implode('|', $infinitives) . ')' . $clitic
            . '|(?:' . implode('|', $clitics) . ')-(?:lhe|lhes|lo|la|los|las|nos|me))';
        $preterite = '(?:' . implode('|', $preterite) . ')' . $clitic;
        $future = '(?:' . implode('|', $future) . ')' . $clitic;
        $gerund = '(?:' . implode('|', $gerund) . ')' . $clitic;
        // Presente simples só com clítico: «levo-o ao calendário» afirma, «abro o
        // calendário» lê-se em PT-PT tantas vezes como oferta que fica de fora.
        $present = '(?:' . implode('|', $present) . ')-(?:lhe|lhes|lo|la|los|las|nos|o|a|os|as)';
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

    /**
     * «Apólices em Risco» é oferecida pelo cartão da página inicial OU pelos
     * atalhos do /painel (DashboardObjectiveShortcuts). A rota exige a área de
     * seguros, e o atalho do /painel não a verifica: a Mida verifica.
     */
    public static function offersAtRisk(User $user): bool
    {
        return (bool) $user->can_access_insurance
            && (HomepageNavigationAccess::atRiskPolicies($user)
                || DashboardObjectiveShortcuts::offers($user, 'at-risk'));
    }

    /**
     * A página de comissões que a plataforma oferece ao papel, ou null: a
     * financeira (cartão da CEO/Direção Financeira), a pessoal (cartão
     * «Comissões» ou atalho ganho no /painel).
     */
    public static function commissionsRoute(User $user): ?string
    {
        if (HomepageNavigationAccess::financialCommissions($user)) {
            return 'commissions.financial';
        }
        if (HomepageNavigationAccess::personalCommissions($user)
            || DashboardObjectiveShortcuts::offers($user, 'commissions')) {
            return 'comissoes';
        }

        return null;
    }

    public function resolve(array $args, User $user): array
    {
        $destination = $args['destination'] ?? null;
        if (!is_string($destination) || !isset(self::DESTINATIONS[$destination])) {
            return $this->failure('Não reconheço essa página. Indique qual pretende abrir.');
        }
        if ($destination === 'processes' && !ProcessManagementAccess::allows($user)) {
            return $this->failure('Não tem acesso a esta página com o seu perfil.');
        }
        if (in_array($destination, ['policies', 'review_proposals', 'at_risk_policies'], true) && !$user->can_access_insurance) {
            return $this->failure('Não tem acesso a esta página: a área de seguros não está disponível para o seu perfil.');
        }
        // O destino abre /proposta/revisao. Quem lá entra decide-o UMA fonte —
        // a mesma que o controlador (404) e o cartão da página inicial usam.
        // LF-100322: aqui havia uma lista própria que esqueceu o
        // NationalCoordinator quando a rota o passou a aceitar (LF-1374).
        if (in_array($destination, ['policies', 'review_proposals'], true) && !ReviewProposalsAccess::allows($user)) {
            return $this->failure('Não tem acesso a esta página com o seu perfil.');
        }
        if ($destination === 'team_commissions' && !\App\Support\HierarchyFinanceScope::allows($user)) {
            return $this->failure('Esse ecrã não faz parte do seu perfil.');
        }
        if ($destination === 'at_risk_policies' && !self::offersAtRisk($user)) {
            return $this->failure('Esse ecrã não faz parte do seu perfil.');
        }
        // A rota exige email confirmado; o produto restringe ainda mais quem vê
        // o Centro de Leads (ver LEAD_CENTRE_ROLES). A Mida segue a plataforma,
        // não o middleware em bruto.
        $homepageRole = HomepageController::homepageRole((string) $user->getRoleNames()->first());
        if ($destination === 'leads' && !in_array($homepageRole, self::LEAD_CENTRE_ROLES, true)) {
            // A recusa tem de ser VERDADE: ao contrário de /processes e
            // /proposta/revisao, a rota /leads só exige sessão — quem colar o
            // URL na barra entra. O que não existe é o ecrã no perfil
            // dele, e é isso que a frase diz.
            return $this->failure('Esse ecrã não faz parte do seu perfil.');
        }
        // LF-100512 — a mesma regra que desenha o item do menu e que a
        // MidaMeetingPolicy aplica à rota (Definições Gerais, só CEO por omissão).
        if ($destination === 'mida_meetings' && !MidaMeetingAccess::allows($user)) {
            return $this->failure('Esse ecrã não faz parte do seu perfil.');
        }
        // LF-1132 — a mesma lista de papéis da rota e do contador no menu.
        if ($destination === 'whatsapp_unmatched' && !WhatsAppUnmatchedAccess::allowsByRoleNames($user)) {
            return $this->failure('Esse ecrã não faz parte do seu perfil.');
        }
        // LF-1592 — a mesma regra do cartão e da página (formando, ou convertido
        // com o contrato assinado). Sem contrato (ex.: CEO) a Mida não encaminha.
        if ($destination === 'my_contract' && !\App\Support\ConsultantContractAccess::allows($user)) {
            return $this->failure('Esse ecrã não faz parte do seu perfil.');
        }
        if ($destination === 'mida_finance' && !app(MidaMeetingFinancePolicy::class)->viewAny($user)->allowed()) {
            return $this->failure('Esse ecrã não faz parte do seu perfil.');
        }
        // LF-101039 — a rota tem `national-coordinator.blocked`; pelo nome do
        // papel, como o mapa ($notBlocked em platformMap), que não lhe dá /ranking.
        if ($destination === 'ranking'
            && (string) $user->getRoleNames()->first() === \App\Support\NationalCoordinatorBlockedRoutes::ROLE) {
            return $this->failure('Esse ecrã não faz parte do seu perfil.');
        }
        if (in_array($destination, ['documents', 'calendar'], true)
            && !isset(self::ACADEMY_DESTINATIONS[$homepageRole])
            && !HomepageNavigationAccess::genericDocumentsCalendar($user)) {
            return $this->failure('Esse ecrã não faz parte do seu perfil.');
        }

        [$routeName, $label] = self::DESTINATIONS[$destination];
        if (in_array($destination, ['documents', 'calendar'], true)) {
            $routeName = self::ACADEMY_DESTINATIONS[$homepageRole][$destination] ?? $routeName;
        }
        if (in_array($destination, ['monthly_receipts', 'commissions'], true)) {
            $routeName = self::commissionsRoute($user);
            if ($routeName === null) {
                return $this->failure('Esse ecrã não faz parte do seu perfil.');
            }
        }
        if (!Route::has($routeName)) {
            return $this->failure('Esta página não está disponível neste ambiente.');
        }
        // LF-1437 — o 3D Designer é recusado fora de VisualDesignerAccess: a
        // Mida não o manda para uma página que lhe devolve 403.
        if (VisualDesignerAccess::restricts($user)
            && !VisualDesignerAccess::allowsRoute(Route::getRoutes()->getByName($routeName), 'GET')) {
            return $this->failure('Esse ecrã não faz parte do seu perfil.');
        }
        // LF-100154 — o `verified` passou a valer (User implementa
        // MustVerifyEmail): a rota manda para /verificar-email quem ainda não
        // confirmou o email (hoje: quem o mudou no perfil). A Mida segue o que a
        // plataforma deixa abrir, lido no middleware da própria rota.
        if (!$user->hasVerifiedEmail()
            && in_array('verified', Route::getRoutes()->getByName($routeName)?->gatherMiddleware() ?? [], true)) {
            return $this->failure('Confirme primeiro o seu endereço de email (link enviado por email) para abrir esse ecrã.');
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
            if ($routeName === 'commissions.financial') {
                $start = sprintf('%04d-%02d-01', $parameters['year'], $parameters['month']);
                $parameters = ['start_date' => $start, 'end_date' => date('Y-m-t', strtotime($start))];
            }
        }
        $action = ['url' => route($routeName, $parameters, false), 'label' => $label];

        return ['ok' => true, 'navigation' => $action, 'content' => json_encode($action, JSON_UNESCAPED_UNICODE)];
    }

    /**
     * LF-1559 — os formulários que open_page pode pré-preencher. Só campos de
     * texto/escolha que a pessoa revê de uma vista de olhos; tudo o que não está
     * aqui é largado sem aviso. `access` diz quem a plataforma deixa usar o
     * formulário (a mesma regra da ferramenta de escrita equivalente).
     */
    public const PREFILL_FORMS = [
        'lead_create' => [
            'route' => 'leads.index',
            'label' => 'o formulário «Nova lead»',
            'fields' => [
                'name' => ['max' => 255],
                'phone' => ['max' => 32, 'type' => 'phone'],
                'email' => ['max' => 255],
                'interest' => ['allowed' => \App\Models\Lead::INTERESTS],
                'source' => ['allowed' => \App\Models\Lead::SOURCES],
                'notes' => ['max' => 2000],
            ],
        ],
    ];

    /** LF-1559 — o detalhe de um registo: tipo => [rota, artigo]. */
    public const RECORD_PAGES = [
        'process' => ['process.detail.by-id', 'o processo'],
        'lead' => ['leads.show', 'a lead'],
        'house' => ['admin.houses.edit', 'a casa'],
    ];

    /**
     * open_page: uma navegação para a pessoa REVER — um formulário com valores
     * já escritos ou o detalhe de um registo. Nunca submete: o cliente só
     * navega e preenche. Os valores do formulário vão na acção de navegação (que
     * não fica guardada: MidaMessage::$navigation) e nunca no conteúdo que volta
     * ao modelo, que só fica a saber que campos foram preenchidos.
     */
    public function openPage(array $args, User $user, MidaToolRegistry $tools): array
    {
        $form = $args['form'] ?? null;
        $recordType = $args['record_type'] ?? null;
        if (($form === null) === ($recordType === null)) {
            return $this->failure('Indique um formulário ou um registo a abrir, não os dois.');
        }

        if ($form !== null) {
            $spec = is_string($form) ? (self::PREFILL_FORMS[$form] ?? null) : null;
            if ($spec === null) {
                return $this->failure('Esse formulário não pode ser preparado pela Mida.');
            }
            // Quem a plataforma deixa criar leads: o Centro de Leads do perfil
            // (o mesmo gate do create_lead).
            if ($form === 'lead_create' && ! HomepageNavigationAccess::leadCentre($user)) {
                return $this->failure('Esse ecrã não faz parte do seu perfil.');
            }
            if (! Route::has($spec['route'])) {
                return $this->failure('Esta página não está disponível neste ambiente.');
            }
            $values = self::prefillValues($spec['fields'], $args['prefill'] ?? []);
            $action = ['url' => route($spec['route'], [], false), 'label' => $spec['label'],
                'prefill' => ['form' => $form, 'values' => $values]];

            return ['ok' => true, 'navigation' => $action, 'content' => json_encode([
                'url' => $action['url'], 'label' => $action['label'], 'prefilled_fields' => array_keys($values),
                'submitted' => false,
            ], JSON_UNESCAPED_UNICODE)];
        }

        $page = is_string($recordType) ? (self::RECORD_PAGES[$recordType] ?? null) : null;
        $id = MidaToolRegistry::positiveId($args['record_id'] ?? null);
        if ($page === null || $id === null) {
            return $this->failure('Indique o tipo e o id do registo a abrir.');
        }
        // Quem a página de destino deixa entrar; um registo que a pessoa não vê
        // recebe a mesma frase de um que não existe.
        //  • processo: a regra do detalhe da plataforma (canOpenProcess), não a
        //    capacidade get_process (revisão #794: os Coordenadores Norte/Sul
        //    abrem os da sua estrutura). Só quando a Mida também LÊ o processo
        //    para esta pessoa (canReadProcess) o número entra na resposta e o
        //    turno fica ligado ao processo em mida_message_proposals, como no
        //    get_process — a retirada RGPD apaga-o. Senão vai só o id.
        //  • lead / casa: a mesma verificação das ferramentas desse tipo.
        $readable = $recordType === 'process' && $tools->canReadProcess($user, $id);
        $reference = match ($recordType) {
            'process' => ! $tools->canOpenProcess($user, $id) ? null
                : ($readable ? (string) (\App\Models\Proposal::whereKey($id)->value('number') ?: $id) : ''),
            'lead' => $tools->canReadLead($user, $id) ? \App\Models\Lead::find($id)?->reference() : null,
            // Pelo acesso, não pelo título (nulo em casas antigas, e texto livre).
            'house' => $tools->readableHouse($user, $id) !== null ? '' : null,
        };
        if ($reference === null) {
            return $this->failure('Registo não encontrado ou sem acesso.');
        }
        $linked = $readable ? $id : null;
        if ($recordType === 'lead') {
            // A lead convertida liga o turno ao seu processo, como as ferramentas de leads.
            $leadProcess = (int) \App\Models\Lead::whereKey($id)->value('proposal_id');
            $linked = $leadProcess > 0 && $tools->canReadProcess($user, $leadProcess) ? $leadProcess : null;
        }
        [$routeName, $noun] = $page;
        if (! Route::has($routeName)) {
            return $this->failure('Esta página não está disponível neste ambiente.');
        }
        $label = $reference === '' ? $noun.' (id '.$id.')' : $noun.' «'.$reference.'»';
        $action = ['url' => route($routeName, ['id' => $id], false), 'label' => $label];
        if ($linked === null) {
            return ['ok' => true, 'navigation' => $action, 'content' => json_encode($action, JSON_UNESCAPED_UNICODE)];
        }
        // O selo do processo antes de o dar como fonte (o mesmo do get_process).
        $versions = app(MidaFragmentStore::class)->snapshot([$linked], $user);
        if ((int) ($versions[$linked] ?? 0) < 1) {
            return $this->failure('Registo não encontrado ou sem acesso.');
        }

        return ['ok' => true, 'navigation' => $action, 'process_versions' => [$linked => (int) $versions[$linked]],
            'content' => json_encode($action + ['process_id' => $linked], JSON_UNESCAPED_UNICODE)];
    }

    /**
     * Só as chaves da lista do formulário, só texto, com o tamanho da validação
     * do controlador; uma escolha fora da lista é largada (não corrigida).
     *
     * @param  array<string, array{max?: int, allowed?: list<string>}>  $fields
     * @return array<string, string>
     */
    public static function prefillValues(array $fields, mixed $prefill): array
    {
        $values = [];
        foreach (is_array($prefill) ? $prefill : [] as $key => $value) {
            $rule = is_string($key) ? ($fields[$key] ?? null) : null;
            if ($rule === null || ! (is_string($value) || is_int($value))) {
                continue;
            }
            $value = trim((string) $value);
            if ($value === '' || (isset($rule['allowed']) && ! in_array($value, $rule['allowed'], true))) {
                continue;
            }
            $values[$key] = mb_substr($value, 0, $rule['max'] ?? 255);
        }

        return $values;
    }

    private function failure(string $message): array
    {
        return ['ok' => false, 'content' => json_encode(['error' => $message], JSON_UNESCAPED_UNICODE)];
    }
}
