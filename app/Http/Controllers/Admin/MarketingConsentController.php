<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MarketingConsent;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin view over marketing_consents — the "alguém tem de conseguir ver e honrar
 * o estado" the #195 review called for. Lists every recorded consent with its
 * real status (active / pending confirmation / declined / withdrawn) and lets an
 * authorised user withdraw one by hand.
 */
class MarketingConsentController extends Controller
{
    private function checkAccess(): void
    {
        $user = auth()->user();
        if (!$user || !$user->hasAnyRole(['CEO', 'SuperAdmin', 'MarketingDirector'])) {
            abort(403, 'Não tem permissão para aceder a esta página.');
        }
    }

    public function index(Request $request): Response
    {
        $this->checkAccess();

        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');

        $query = MarketingConsent::query()->latest('id');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('email', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%");
            });
        }

        // Status is a computed condition over consented/confirmed_at/withdrawn_at.
        switch ($status) {
            case 'active':
                $query->active();
                break;
            case 'pending':
                $query->where('consented', true)
                    ->whereNull('confirmed_at')
                    ->whereNull('withdrawn_at');
                break;
            case 'withdrawn':
                $query->whereNotNull('withdrawn_at');
                break;
            case 'declined':
                $query->where('consented', false)
                    ->whereNull('withdrawn_at');
                break;
        }

        $consents = $query->paginate(25)->withQueryString();

        $consents->getCollection()->transform(function (MarketingConsent $c) {
            return [
                'id' => $c->id,
                'email' => $c->email,
                'name' => $c->name,
                'source' => $c->source,
                'status' => $this->statusFor($c),
                'consented_at' => optional($c->consented_at)->format('d/m/Y H:i'),
                'confirmed_at' => optional($c->confirmed_at)->format('d/m/Y H:i'),
                'withdrawn_at' => optional($c->withdrawn_at)->format('d/m/Y H:i'),
                'created_at' => optional($c->created_at)->format('d/m/Y H:i'),
                'can_withdraw' => $c->withdrawn_at === null && $c->consented,
            ];
        });

        return Inertia::render('Admin/MarketingConsents', [
            'consents' => $consents,
            'filters' => [
                'search' => $search,
                'status' => $status,
            ],
            'stats' => [
                'active' => MarketingConsent::query()->active()->count(),
                'pending' => MarketingConsent::where('consented', true)
                    ->whereNull('confirmed_at')->whereNull('withdrawn_at')->count(),
                'withdrawn' => MarketingConsent::whereNotNull('withdrawn_at')->count(),
                // Declines are kept on purpose (PR #195) as the evidence that
                // this address said no. Counted here so the «Recusados» filter
                // returning nothing reads as "there are none" rather than as a
                // broken filter.
                'declined' => MarketingConsent::where('consented', false)
                    ->whereNull('withdrawn_at')->count(),
                'total' => MarketingConsent::count(),
            ],
            // When the confirmation email type is off/missing, no double opt-in
            // mail goes out and every new consent sticks on "Por confirmar"
            // forever. Surface that instead of letting them pile up silently.
            'confirmationEmailEnabled' => \App\Services\EmailNotificationService::isEnabled('marketing_consent_confirmation'),
        ]);
    }

    /**
     * The withdrawal path from the admin side. Withdraws every consent for the
     * address, matching what the public unsubscribe link does.
     */
    public function withdraw(Request $request, int $id)
    {
        $this->checkAccess();

        $consent = MarketingConsent::findOrFail($id);
        MarketingConsent::withdrawAll($consent->email);

        return back()->with('success', 'Consentimento retirado com sucesso.');
    }

    private function statusFor(MarketingConsent $c): string
    {
        if ($c->withdrawn_at !== null) {
            return 'withdrawn';
        }
        if (!$c->consented) {
            return 'declined';
        }
        if ($c->confirmed_at === null) {
            return 'pending';
        }

        return 'active';
    }
}
