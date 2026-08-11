<?php

namespace App\Http\Controllers;

use App\Models\GeneralSetting;
use App\Services\Reminders\BirthdayReminderService;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;


class HomepageController extends Controller
{
    public function __invoke()
    {
        $user_role = Auth::user()->roles->first()?->name;

        if ($user_role == 'SuperAdmin') {
            $user_role = 'CEO';
        }

        // Name of the page does not have spaces thus we need to remove the space from the role. I.e if the role is Diretor De Equipa the page will be DiretorDeEquipa
        $user_role = str_replace(' ', '', $user_role);
        
        // Get homepage simulate URL settings
        $homepageSimulateUrlNormal = GeneralSetting::getValue('homepage_simulate_url_normal', 'simulate');
        $homepageSimulateUrlGod = GeneralSetting::getValue('homepage_simulate_url_god', 'simulate');
        
        // Get homepage welcome section settings
        $homepageWelcomeSection = [
            'tags' => GeneralSetting::getValue('homepage_welcome_tags', ''),
            'title' => GeneralSetting::getValue('homepage_welcome_title', ''),
            'description' => GeneralSetting::getValue('homepage_welcome_description', ''),
            'image' => GeneralSetting::getValue('homepage_welcome_image', ''),
        ];
        
        // Get homepage news section settings
        $homepageNewsSection = [
            'tags' => GeneralSetting::getValue('homepage_news_tags', ''),
            'title' => GeneralSetting::getValue('homepage_news_title', ''),
            'description' => GeneralSetting::getValue('homepage_news_description', ''),
            'buttonText' => GeneralSetting::getValue('homepage_news_button_text', ''),
            'buttonPdf' => GeneralSetting::getValue('homepage_news_button_pdf', ''),
            'image' => GeneralSetting::getValue('homepage_news_image', ''),
        ];
        
        return Inertia::render('Homepage/' . $user_role, [
            'userRole' => $user_role,
            'homepageSimulateUrlNormal' => $homepageSimulateUrlNormal,
            'homepageSimulateUrlGod' => $homepageSimulateUrlGod,
            'homepageWelcomeSection' => $homepageWelcomeSection,
            'homepageNewsSection' => $homepageNewsSection,
            // Pop-ups de prioridade alta — clientes do utilizador que fazem anos
            // HOJE (para o pop-up de aniversário na homepage).
            'birthdaysToday' => $this->birthdaysToday(),
        ]);
    }

    /**
     * Perfis que veem o pop-up de aniversário — apenas os que têm carteira de
     * clientes própria (o consultor que trata do cliente). Perfis de
     * gestão/administração (CEO, coordenadores, diretores nacionais, etc.) já
     * consultam os aniversários nas suas listas, por isso não recebem o pop-up.
     */
    private const BIRTHDAY_POPUP_ROLES = ['Consultant', 'TeamDirector', 'JuniorDistrictDirector'];

    /**
     * Clientes do utilizador autenticado cujo aniversário é hoje.
     * Reutiliza o BirthdayReminderService (mesma resolução de datas dos lembretes).
     */
    private function birthdaysToday(): array
    {
        try {
            $role = Auth::user()?->roles->first()?->name;
            if (!in_array($role, self::BIRTHDAY_POPUP_ROLES, true)) {
                return []; // perfis de gestão não veem o pop-up
            }

            $uid = (int) Auth::id();
            return app(BirthdayReminderService::class)
                ->upcoming(1)
                ->filter(fn ($c) => (int) ($c['days_until'] ?? -1) === 0 && (int) ($c['owner_user_id'] ?? 0) === $uid)
                ->map(fn ($c) => [
                    'name'   => $c['name'] ?? 'Cliente',
                    'phone'  => $c['client_phone'] ?? null,
                    'number' => $c['policies'][0]['number'] ?? null,
                ])
                ->values()
                ->all();
        } catch (\Throwable $e) {
            return [];
        }

    }
}
