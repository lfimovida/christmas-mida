<?php

namespace App\Http\Controllers;

use App\Models\MidaMeeting;
use App\Models\Policy;
use App\Models\RealEstateProcess;
use App\Services\Reminders\ClientContactResolver;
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
 * TeamWhatsApp): apólice = policyViewDenial + vê o cliente; imobiliário =
 * canOpen + visibleTo + pode pôr uma nota.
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

        [$team, $type, $subjectId, $phone, $clientName] = $this->resolveWritable($subject, $id);
        $this->refuseWithoutWhatsAppConsent($type, $subjectId);

        // LF-1772: com modelo, o texto é o do modelo, preenchido aqui (o que o
        // browser manda em `body` não conta). Sem modelo, só com a janela de
        // 24 h aberta — a regra da Meta, já na fase 1 para não ensinar o
        // contrário à equipa.
        if (! empty($validated['template'])) {
            $body = TeamWhatsAppTemplates::render($team, $validated['template'], $clientName, Auth::user()->name);
            if ($body === null) {
                return back()->withErrors(['template' => 'Modelo desconhecido para esta equipa.']);
            }
        } else {
            $body = trim((string) $validated['body']);
            if ($body === '') {
                return back()->withErrors(['body' => 'Escreva a mensagem.']);
            }
            if (! TeamWhatsApp::window($type, $subjectId)['open']) {
                return back()->withErrors(['body' => 'A janela de 24 h está fechada: só pode enviar um modelo.']);
            }
        }

        TeamWhatsApp::recordOutbound(Auth::user(), $team, $type, $subjectId, $phone, $body);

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

        [$team, $type, $subjectId, $phone, $clientName, $email, $related] = $this->resolveWritable($subject, $id, true);
        // LF-1773: the invite goes by WhatsApp (policies have no client email).
        $this->refuseWithoutWhatsAppConsent($type, $subjectId);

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
            'team' => $team, 'subject_type' => $type, 'subject_id' => $subjectId,
            'client_name' => $clientName, 'phone' => $phone, 'email' => $email, 'related' => $related,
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

        [$team, $type, $subjectId, $phone] = $this->resolveWritable($subject, $id);

        TeamWhatsApp::recordSimulatedInbound($team, $type, $subjectId, $phone, $body);

        return back()->with('success', 'Mensagem do cliente simulada (DEV).');
    }

    /**
     * The subject, checked the way its page checks it, plus the client's number
     * and name (LF-1772: the name fills the templates).
     * 404 when the user may not see it (as the page), 403 when they see it but
     * may not write. The number is null when there is no usable one.
     *
     * With $withContact (LF-1772 fatia 2) also the client's email (policies
     * have none) and the record itself, for the invite email.
     *
     * @return array{0:string,1:string,2:int,3:?string,4:?string,5?:?string,6?:\Illuminate\Database\Eloquent\Model}
     */
    private function resolveWritable(string $subject, int $id, bool $withContact = false): array
    {
        $user = Auth::user();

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

            return ['seguros', TeamWhatsApp::SUBJECT_POLICY, (int) $policy->id, $this->usablePhone($contact['phone'] ?? null),
                TeamWhatsApp::policyClientName($contact, $policy), null, $policy];
        }

        if ($subject === 'imobiliario') {
            if (! RealEstateProcessController::canOpen($user)) {
                abort(404);
            }
            $process = RealEstateProcess::query()->visibleTo($user)->findOrFail($id);
            if (! app(RealEstateProcessController::class)->canMessageClient($process)) {
                abort(403, 'Sem permissão para escrever ao cliente deste processo.');
            }

            return ['imobiliario', TeamWhatsApp::SUBJECT_REAL_ESTATE, (int) $process->id, $this->usablePhone($process->owner_phone), TeamWhatsApp::realEstateClientName($process),
                $process->owner_email, $process];
        }

        abort(404);
    }

    /**
     * LF-1773 — the client of this policy answered «Não» to WhatsApp: nothing
     * is written to them, whatever the browser sends. «Not asked» stays as in
     * phase 1 (simulation only).
     */
    private function refuseWithoutWhatsAppConsent(string $type, int $subjectId): void
    {
        if ($type === TeamWhatsApp::SUBJECT_POLICY
            && \App\Models\ClientContactConsent::insuranceEnabled()
            && TeamWhatsApp::policyWhatsAppAnswer(Policy::findOrFail($subjectId)) === false) {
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
