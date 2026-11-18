<?php

namespace App\Http\Controllers;

use App\Models\ClientContactConsent;
use App\Models\Policy;
use App\Models\Policyholder;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Reminders\ClientContactVisibility;
use App\Support\InsuranceProposalViewAccess;
use App\Services\TeamWhatsApp\TeamWhatsApp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * LF-1773 — a team member changes the client's contact authorisation at the
 * client's request («Alterar» on the policy page). Always a new history row in
 * the user's name, never an edit of an old one.
 */
class ContactConsentController extends Controller
{
    public function updateForPolicy(Request $request, int $id): RedirectResponse
    {
        $user = Auth::user();
        $policy = Policy::findOrFail($id);

        // Same doors as writing to the client of this policy: who cannot see
        // the client gets a 404, who sees but may not write a 403.
        if (! TeamWhatsApp::policyVisibleTo($user, $policy)) {
            abort(404);
        }
        if (! TeamWhatsApp::policyWritableBy($user, $policy)) {
            abort(403, 'Sem permissão para alterar a autorização de contacto desta apólice.');
        }

        $holder = Policyholder::forPolicy($policy);
        abort_if($holder === null, 404);

        $validated = $this->validated($request);

        ClientContactConsent::record(
            $holder,
            [
                ClientContactConsent::CHANNEL_EMAIL => (bool) $validated['email'],
                ClientContactConsent::CHANNEL_WHATSAPP => (bool) $validated['whatsapp'],
            ],
            ClientContactConsent::SOURCE_CONSULTANT_CHANGED,
            ClientContactConsent::CONSULTANT_QUESTIONS,
            $user,
            $request->ip(),
            $request->userAgent(),
            $validated['note'] ?? null,
        );

        return back()->with('success', 'Autorização de contacto atualizada.');
    }

    /** «Alterar» on the insurance proposal page (where the review list opens an issued policy). */
    public function updateForProposal(Request $request, int $id): RedirectResponse
    {
        $user = Auth::user();
        $proposal = Proposal::findOrFail($id);

        if (! self::proposalShowsConsentTo($user, $proposal)) {
            abort(404);
        }
        if (! self::proposalWritableBy($user, $proposal)) {
            abort(403, 'Sem permissão para alterar a autorização de contacto desta proposta.');
        }

        $holder = $proposal->insuranceProposal?->policyHolder;
        abort_if($holder === null, 404);

        $validated = $this->validated($request);

        ClientContactConsent::record(
            $holder,
            [
                ClientContactConsent::CHANNEL_EMAIL => (bool) $validated['email'],
                ClientContactConsent::CHANNEL_WHATSAPP => (bool) $validated['whatsapp'],
            ],
            ClientContactConsent::SOURCE_CONSULTANT_CHANGED,
            ClientContactConsent::CONSULTANT_QUESTIONS,
            $user,
            $request->ip(),
            $request->userAgent(),
            $validated['note'] ?? null,
        );

        return back()->with('success', 'Autorização de contacto atualizada.');
    }

    /**
     * Who sees the section on the proposal page: who may open the page and is
     * shown the client (a coordinator gets the client anonymised, LF-1374).
     */
    public static function proposalShowsConsentTo(User $user, Proposal $proposal): bool
    {
        return InsuranceProposalViewAccess::refusal($user, $proposal) === null
            && ! in_array($user->getRoleNames()->first(), ClientContactVisibility::NEVER_ROLES, true);
    }

    /**
     * Who may change it: the owner (the policy's once issued, as on the policy
     * page; the proposal's creator before), the team heads, the admin
     * coordinator and the CEO.
     */
    public static function proposalWritableBy(User $user, Proposal $proposal): bool
    {
        $ownerId = Policy::where('proposal_id', $proposal->id)->orderByDesc('id')->value('user_id') ?? $proposal->creator_id;

        return self::proposalShowsConsentTo($user, $proposal)
            && ((int) $ownerId === (int) $user->id || $user->hasAnyRole(TeamWhatsApp::POLICY_WRITE_ROLES));
    }

    /** @return array{email: bool, whatsapp: bool, note: ?string} */
    private function validated(Request $request): array
    {
        return $request->validate([
            'email' => ['required', 'boolean'],
            'whatsapp' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'email.required' => 'Responde às duas perguntas.',
            'whatsapp.required' => 'Responde às duas perguntas.',
        ], [
            'note' => 'nota',
        ]);
    }
}
