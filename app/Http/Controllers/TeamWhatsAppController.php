<?php

namespace App\Http\Controllers;

use App\Models\MidaMeeting;
use App\Models\Policy;
use App\Models\Proposal;
use App\Models\RealEstateProcess;
use App\Services\Reminders\ClientContactResolver;
use App\Services\TeamWhatsApp\Conversation;
use App\Services\TeamWhatsApp\TeamMeetings;
use App\Services\TeamWhatsApp\TeamWhatsApp;
use App\Services\TeamWhatsApp\TeamWhatsAppTemplates;
use App\Support\Features;
use App\Support\PhoneNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * LF-100389 (fase 1) — escrever na conversa WhatsApp de uma equipa.
 *
 * NADA SAI PARA A META: «enviar» grava a mensagem como «Simulação — não
 * enviado» (TeamWhatsApp::recordOutbound). «Simular mensagem do cliente» só
 * existe fora de produção, para a demonstração mostrar os dois sentidos.
 *
 * Flag desligada = 404. O acesso é o da página onde o painel está (ver
 * TeamWhatsApp): apólice = policyViewDenial + vê o cliente; proposta de seguro
 * = a regra da «Autorização de contacto» dessa página; imobiliário = canOpen +
 * visibleTo + pode pôr uma nota.
 */
class TeamWhatsAppController extends Controller
{
    public function send(Request $request, string $subject, int $id): RedirectResponse
    {
        abort_unless(Features::whatsappTeams(), 404);

        $validated = $request->validate([
            'template' => 'nullable|string|max:64',
            'body' => 'required_without:template|nullable|string|max:' . TeamWhatsApp::MAX_BODY,
        ], [], ['body' => 'mensagem', 'template' => 'modelo']);

        $target = $this->resolveWritable($subject, $id);
        $this->refuseWithoutWhatsAppConsent($target);
        $conversation = $target['conversation'];

        // LF-1772: com modelo, o texto é o do modelo, preenchido aqui (o que o
        // browser manda em `body` não conta). Sem modelo, só com a janela de
        // 24 h aberta — a regra da Meta, já na fase 1 para não ensinar o
        // contrário à equipa.
        if (! empty($validated['template'])) {
            $body = TeamWhatsAppTemplates::render($conversation->team(), $validated['template'], $target['name'], Auth::user()->name);
            if ($body === null) {
                return back()->withErrors(['template' => 'Modelo desconhecido para esta equipa.']);
            }
            // U1: the panel does not offer it; a hand-made request is refused.
            abort_unless(TeamWhatsAppTemplates::appliesTo($validated['template'], $conversation), 422, 'Este modelo só se envia depois de a apólice ser emitida.');
        } else {
            $body = trim((string) $validated['body']);
            if ($body === '') {
                return back()->withErrors(['body' => 'Escreva a mensagem.']);
            }
            if (! TeamWhatsApp::window($conversation)['open']) {
                return back()->withErrors(['body' => 'A janela de 24 h está fechada: só pode enviar um modelo.']);
            }
        }

        TeamWhatsApp::recordOutbound(Auth::user(), $conversation, $target['phone'], $body);

        return back()->with('success', 'Mensagem registada como simulação — não foi enviada ao cliente.');
    }

    /**
     * LF-1772 (fatia 2) — marcar uma reunião no registo e enviar o convite
     * (email pelas Definições de Email; WhatsApp em simulação). Mesmo acesso
     * que escrever ao cliente.
     */
    public function scheduleMeeting(Request $request, string $subject, int $id): RedirectResponse
    {
        abort_unless(Features::whatsappTeams(), 404);

        $validated = $request->validate([
            'platform' => ['required', Rule::in(array_keys(MidaMeeting::PLATFORMS))],
            'join_url' => 'required|string|max:2000|url:https',
            'starts_at' => 'required|date_format:Y-m-d\TH:i',
            'with_mida' => 'boolean',
            'authority_confirmed' => 'boolean',
        ], [], [
            'platform' => 'plataforma',
            'join_url' => 'ligação da reunião',
            'starts_at' => 'data e hora',
            'authority_confirmed' => 'declaração do organizador',
        ]);

        $target = $this->resolveWritable($subject, $id);
        // LF-1773: the invite goes by WhatsApp (policies have no client email).
        $this->refuseWithoutWhatsAppConsent($target);

        $withMida = (bool) ($validated['with_mida'] ?? false);
        // A declaração do organizador da Mida Meet (André 29/10), só com a Mida.
        if ($withMida && ! ($validated['authority_confirmed'] ?? false)) {
            return back()->withErrors(['authority_confirmed' => 'Para a Mida entrar, confirme a declaração do organizador.']);
        }

        if (! MidaMeetingController::hostMatchesPlatform($validated['join_url'], $validated['platform'])) {
            return back()->withErrors(['join_url' => 'A ligação não é de uma reunião ' . MidaMeeting::PLATFORMS[$validated['platform']] . '.']);
        }
        // A hora escrita é a de Lisboa (APP_TIMEZONE="" = Lisboa; aqui explícito).
        $startsAt = Carbon::createFromFormat('!Y-m-d\TH:i', $validated['starts_at'], 'Europe/Lisbon');
        // Eloquent grava a hora como vem, sem converter: passa para o fuso da
        // app antes de gravar (senão uma reunião às 15:30 de Lisboa ficava
        // uma hora fora quando a app não corre em Lisboa).
        $startsAt = $startsAt->copy()->setTimezone(config('app.timezone') ?: 'Europe/Lisbon');
        if ($startsAt->lte(now()) || $startsAt->gt(now()->addDays(TeamMeetings::MAX_AHEAD_DAYS))) {
            return back()->withErrors(['starts_at' => 'Escolha uma data e hora no futuro (até um ano).']);
        }

        $meeting = TeamMeetings::schedule(Auth::user(), [
            'conversation' => $target['conversation'],
            'client_name' => $target['name'], 'phone' => $target['phone'], 'email' => $target['email'], 'related' => $target['related'],
        ], $validated['platform'], $validated['join_url'], $startsAt, $withMida);

        $email = match ($meeting->invite_email_status) {
            \App\Models\TeamMeeting::EMAIL_SENT => 'convite enviado por email',
            \App\Models\TeamMeeting::EMAIL_FAILED => 'o email do convite falhou',
            \App\Models\TeamMeeting::EMAIL_DISABLED => 'o email de convite está desligado nas Definições de Email',
            default => 'sem email do cliente',
        };

        return back()->with('success', "Reunião marcada: {$email}; WhatsApp registado como simulação.");
    }

    public function simulateInbound(Request $request, string $subject, int $id): RedirectResponse
    {
        abort_unless(TeamWhatsApp::inboundSimulatorAvailable(), 404);

        $validated = $request->validate([
            'body' => 'required|string|max:' . TeamWhatsApp::MAX_BODY,
        ], [], ['body' => 'mensagem']);
        $body = trim($validated['body']);
        if ($body === '') {
            return back()->withErrors(['body' => 'Escreva a mensagem do cliente.']);
        }

        $target = $this->resolveWritable($subject, $id);

        TeamWhatsApp::recordSimulatedInbound($target['conversation'], $target['phone'], $body);

        return back()->with('success', 'Mensagem do cliente simulada (DEV).');
    }

    /**
     * The subject, checked the way its page checks it, plus the conversation it
     * writes to, the client's number and name (LF-1772: the name fills the
     * templates), the client's email (LF-1772 fatia 2; insurance has none) and
     * the record itself, for the invite email, and the client's WhatsApp
     * answer (LF-1773; null on real estate or when never asked).
     * 404 when the user may not see it (as the page), 403 when they see it but
     * may not write. The number is null when there is no usable one.
     *
     * @return array{conversation: Conversation, phone: ?string, name: ?string, email: ?string, related: \Illuminate\Database\Eloquent\Model, whatsapp: ?bool}
     */
    private function resolveWritable(string $subject, int $id): array
    {
        $user = Auth::user();

        // LF-100389 phase 2: the insurance proposal page, with the rule of its
        // «Autorização de contacto» (ContactConsentController).
        if ($subject === 'proposta') {
            $proposal = Proposal::query()->insurance()->findOrFail($id);
            if (! TeamWhatsApp::proposalVisibleTo($user, $proposal)) {
                abort(404);
            }
            if (! ContactConsentController::proposalWritableBy($user, $proposal)) {
                abort(403, 'Sem permissão para escrever ao cliente desta proposta.');
            }
            $conversation = Conversation::forProposal($proposal);
            $this->refuseAfterErasure($conversation);
            $holder = TeamWhatsApp::proposalHolder($proposal);
            $name = trim((string) $holder?->name);

            return ['conversation' => $conversation, 'phone' => $this->usablePhone($holder?->phone_number),
                'name' => $name !== '' ? $name : null, 'email' => null, 'related' => $proposal,
                'whatsapp' => TeamWhatsApp::proposalWhatsAppAnswer($proposal)];
        }

        if ($subject === 'apolice') {
            $policy = Policy::findOrFail($id);
            if (! TeamWhatsApp::policyVisibleTo($user, $policy)) {
                abort(404);
            }
            if (! TeamWhatsApp::policyWritableBy($user, $policy)) {
                abort(403, 'Sem permissão para escrever ao cliente desta apólice.');
            }
            $contact = ClientContactResolver::for([$policy->taxpayer_number], [$policy->id])
                ->contact($policy->taxpayer_number, $policy->id, $policy->holder_name);

            // The policy page of a proposal is the same door (review fix, LF-100389).
            $conversation = Conversation::forPolicy($policy);
            $this->refuseAfterErasure($conversation);

            return ['conversation' => $conversation, 'phone' => $this->usablePhone($contact['phone'] ?? null),
                'name' => TeamWhatsApp::policyClientName($contact, $policy), 'email' => null, 'related' => $policy,
                'whatsapp' => TeamWhatsApp::policyWhatsAppAnswer($policy)];
        }

        if ($subject === 'imobiliario') {
            if (! RealEstateProcessController::canOpen($user)) {
                abort(404);
            }
            $process = RealEstateProcess::query()->visibleTo($user)->findOrFail($id);
            if (! app(RealEstateProcessController::class)->canMessageClient($process)) {
                abort(403, 'Sem permissão para escrever ao cliente deste processo.');
            }

            return ['conversation' => Conversation::forRealEstate($process), 'phone' => $this->usablePhone($process->owner_phone),
                'name' => TeamWhatsApp::realEstateClientName($process), 'email' => $process->owner_email, 'related' => $process,
                'whatsapp' => null];
        }

        abort(404);
    }

    /** The proposal's RGPD erasure waits or is done: nothing more is written (TeamWhatsApp::erasureBlocksConversation). */
    private function refuseAfterErasure(Conversation $conversation): void
    {
        abort_if(TeamWhatsApp::erasureBlocksConversation($conversation), 403, 'Os dados desta proposta foram ou vão ser apagados (RGPD): já não é possível escrever ao cliente.');
    }

    /**
     * LF-1773 — the insurance client (policy or proposal) answered «Não» to
     * WhatsApp: nothing is written to them, whatever the browser sends.
     * «Not asked» stays as in phase 1 (simulation only).
     */
    private function refuseWithoutWhatsAppConsent(array $target): void
    {
        if ($target['conversation']->isInsurance()
            && \App\Models\ClientContactConsent::insuranceEnabled()
            && $target['whatsapp'] === false) {
            abort(403, 'O cliente não autorizou o contacto por WhatsApp.');
        }
    }

    /**
     * Fase 1: sem número a mensagem grava-se na mesma (nada sai; o painel avisa
     * que não há número). A fase 2 recusa aqui, antes de qualquer envio.
     */
    private function usablePhone(?string $raw): ?string
    {
        return PhoneNumber::toE164($raw);
    }
}
