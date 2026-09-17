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
        $targets = [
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
        foreach ($targets as $destination => $target) {
            if (preg_match('/\A' . $prefix . $page . $article . $target . '(?:,? por favor)?\z/', $text)) {
                return ['destination' => $destination];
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
