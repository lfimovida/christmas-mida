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
        'leads' => 'leads',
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
     * Ler o turno da Mida e devolver o destino que ela AFIRMA estar a abrir.
     *
     * O terceiro caminho do «descrever versus fazer»: o modelo não chama a
     * ferramenta e limita-se a dizer «Claro! A abrir o calendário… já o tem no
     * ecrã.». Nada verificava isso — era exactamente o bug que esta feature
     * existe para corrigir, mitigado só pelo prompt. Com este detector o
     * MidaChatService pode executar a navegação afirmada (e a frase passa a ser
     * verdade) ou recusá-la (e a frase é substituída pelo motivo).
     *
     * Deliberadamente conservador: só conta como afirmação uma forma assertiva
     * («a abrir», «vou abrir», «abri», «a redirecionar para», «vou levá-lo a»…)
     * seguida do nome de um destino conhecido. Ofertas («posso abrir o
     * calendário»), perguntas e negações não são afirmações e não disparam nada.
     * Uma afirmação que NÃO nomeie um destino do catálogo continua a depender do
     * prompt — não há nada que possamos executar em vez dela.
     */
    public function claimedDestination(string $assistantText): ?string
    {
        // Frase a frase: a negação de uma frase não pode apagar a afirmação de
        // outra, nem o contrário («Não abri as leads. A abrir o calendário…»).
        foreach (preg_split('/(?<=[.!?\x{2026}])\s+/u', trim($assistantText), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $sentence) {
            $destination = self::claimIn($sentence);
            if ($destination !== null) {
                return $destination;
            }
        }

        return null;
    }

    /** O destino afirmado numa única frase, ou null. */
    private static function claimIn(string $sentence): ?string
    {
        $text = Str::squish(Str::lower(Str::ascii($sentence)));
        // Uma negação em qualquer ponto da frase desqualifica-a: «não vou abrir
        // o calendário» descreve o que ela NÃO fez.
        if (preg_match('/\bnao\b/', $text)) {
            return null;
        }
        // Formas assertivas. Presente simples («abro o calendário») fica de fora
        // de propósito: em PT-PT lê-se tantas vezes como oferta como afirmação.
        $verbs = implode('|', [
            '(?:ja )?(?:estou )?a abrir',
            'vou abrir',
            '(?:ja )?abri',
            '(?:ja )?(?:estou )?a mostrar',
            'vou mostrar',
            '(?:ja )?mostrei',
            '(?:estou )?a (?:redirecion|encaminh)\w+ (?:para|a|ao|aos)',
            'vou (?:redirecion|encaminh)\w+ (?:para|a|ao|aos)',
            '(?:redirecionei|encaminhei)\S* (?:para|a|ao|aos)',
            '(?:estou )?a leva\S* (?:para|a|ao|aos|as)',
            'vou leva\S* (?:para|a|ao|aos|as)',
            'levei\S* (?:para|a|ao|aos|as)',
        ]);
        $page = '(?:(?:a pagina|o ecra) (?:de|do|da|dos|das) )?';
        $article = '(?:(?:o|a|os|as|ao|aos|seu|sua|seus|suas|meu|minha|meus|minhas) )*';
        foreach (self::TARGET_NOUNS as $destination => $target) {
            if (preg_match('/\b(?:' . $verbs . ') ' . $page . $article . $target . '\b/', $text)) {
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
            return $this->failure('Não tem acesso a esta página com o seu perfil.');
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
