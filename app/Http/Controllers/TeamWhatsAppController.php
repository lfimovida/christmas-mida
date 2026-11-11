<?php

namespace App\Http\Controllers;

use App\Models\Policy;
use App\Models\RealEstateProcess;
use App\Services\Reminders\ClientContactResolver;
use App\Services\TeamWhatsApp\TeamWhatsApp;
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
            'body' => 'required|string|max:' . TeamWhatsApp::MAX_BODY,
        ], [], ['body' => 'mensagem']);
        $body = trim($validated['body']);
        if ($body === '') {
            return back()->withErrors(['body' => 'Escreve a mensagem.']);
        }

        [$team, $type, $subjectId, $phone] = $this->resolveWritable($subject, $id);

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
            return back()->withErrors(['body' => 'Escreve a mensagem do cliente.']);
        }

        [$team, $type, $subjectId, $phone] = $this->resolveWritable($subject, $id);

        TeamWhatsApp::recordSimulatedInbound($team, $type, $subjectId, $phone, $body);

        return back()->with('success', 'Mensagem do cliente simulada (DEV).');
    }

    /**
     * The subject, checked the way its page checks it, plus the client's number.
     * 404 when the user may not see it (as the page), 403 when they see it but
     * may not write. The number is null when there is no usable one.
     *
     * @return array{0:string,1:string,2:int,3:?string}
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
                abort(403, 'Não tens permissão para escrever ao cliente desta apólice.');
            }
            $raw = ClientContactResolver::for([$policy->taxpayer_number], [$policy->id])
                ->contact($policy->taxpayer_number, $policy->id, null)['phone'];

            return ['seguros', TeamWhatsApp::SUBJECT_POLICY, (int) $policy->id, $this->usablePhone($raw)];
        }

        if ($subject === 'imobiliario') {
            if (! RealEstateProcessController::canOpen($user)) {
                abort(404);
            }
            $process = RealEstateProcess::query()->visibleTo($user)->findOrFail($id);
            if (! app(RealEstateProcessController::class)->canMessageClient($process)) {
                abort(403, 'Não tens permissão para escrever ao cliente deste processo.');
            }

            return ['imobiliario', TeamWhatsApp::SUBJECT_REAL_ESTATE, (int) $process->id, $this->usablePhone($process->owner_phone)];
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
