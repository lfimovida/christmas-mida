<?php

namespace App\Http\Controllers;

use App\Models\Policy;
use App\Models\RealEstateProcess;
use App\Services\Reminders\ClientContactResolver;
use App\Services\TeamWhatsApp\TeamWhatsApp;
use App\Services\TeamWhatsApp\TeamWhatsAppTemplates;
use App\Support\Features;
use App\Support\PhoneNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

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
     * @return array{0:string,1:string,2:int,3:?string,4:?string}
     */
    private function resolveWritable(string $subject, int $id): array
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
                TeamWhatsApp::policyClientName($contact, $policy)];
        }

        if ($subject === 'imobiliario') {
            if (! RealEstateProcessController::canOpen($user)) {
                abort(404);
            }
            $process = RealEstateProcess::query()->visibleTo($user)->findOrFail($id);
            if (! app(RealEstateProcessController::class)->canMessageClient($process)) {
                abort(403, 'Sem permissão para escrever ao cliente deste processo.');
            }

            return ['imobiliario', TeamWhatsApp::SUBJECT_REAL_ESTATE, (int) $process->id, $this->usablePhone($process->owner_phone), TeamWhatsApp::realEstateClientName($process)];
        }

        abort(404);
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
