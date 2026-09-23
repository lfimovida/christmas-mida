<?php

namespace App\Http\Controllers;

use App\Models\RealEstateProcess;
use App\Models\RealEstateProcessStageHistory;
use App\Services\RealEstateStageAutoAdvance;
use App\Models\RealEstateListingContractRequest;
use App\Models\RealEstateRgpdConsent;
use App\Services\EmailNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Página pública do consentimento RGPD do proprietário (LF-1166, F2) —
 * /publico/rgpd-imobiliario/{token}. O mesmo fluxo do RgpdConsentController
 * do crédito: mostrar, aceitar (com confirmação dos dados e prova), recusar.
 *
 * O que muda é o âmbito (mediação imobiliária, sem bancos nem documentos
 * exigidos) e o efeito da recusa: o processo passa a «Recusado», o estado
 * terminal do funil imobiliário.
 */
class RealEstateRgpdConsentController extends Controller
{
    public function show(string $token): Response
    {
        $consent = RealEstateRgpdConsent::with('process.house')->where('token', $token)->firstOrFail();

        // Um pedido substituído (o email do proprietário foi corrigido) está na
        // caixa de correio errada: nem formulário nem dados — lê-se como expirado.
        $state = match (true) {
            $consent->isRejected(), $consent->superseded_at !== null => 'expired',
            $consent->isSigned() => 'accepted',
            default => 'pending',
        };

        $process = $consent->process;

        // Os dados só viajam quando a página os mostra: o formulário (pendente,
        // pré-preenchido como no crédito) e o recibo (assinado).
        $clientData = $state === 'expired' ? null : [
            'name' => $consent->client_name ?? $process?->owner_name ?? '',
            'email' => $consent->client_email ?? $process?->owner_email ?? '',
            'nif' => $consent->client_nif ?? $process?->owner_nif ?? '',
            'phone' => $consent->client_phone ?? $process?->owner_phone ?? '',
        ];

        return Inertia::render('Public/RealEstateRgpdConsent', [
            'state' => $state,
            'token' => $consent->token,
            'clientName' => $state === 'expired' ? null : $consent->client_name,
            'clientData' => $clientData,
            'signedAt' => $consent->signed_at?->toIso8601String(),
            'rejectedAt' => $consent->rejected_at?->toIso8601String(),
            'rejectedExplicit' => $consent->rejected_ip !== null,
            'marketingConsent' => $consent->marketing_consent,
        ]);
    }

    public function accept(Request $request, string $token)
    {
        $consent = RealEstateRgpdConsent::with('process')->where('token', $token)->firstOrFail();

        if ($consent->isPending()) {
            $validated = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255'],
                'nif' => ['required', 'digits:9'],
                'phone' => ['required', 'string', 'max:30'],
                'terms_accepted' => ['accepted'],
            ], [
                'name.required' => 'Indica o teu nome.',
                'email.required' => 'Indica o teu email.',
                'email.email' => 'Indica um email válido.',
                'nif.required' => 'Indica o teu NIF.',
                'nif.digits' => 'O NIF deve ter 9 dígitos.',
                'phone.required' => 'Indica o teu contacto telefónico.',
                'terms_accepted.accepted' => 'Tens de aceitar as Condições Gerais de Utilização e a Política de Privacidade para avançar.',
            ]);

            $marketingConsent = $request->boolean('marketing_consent');

            DB::transaction(function () use ($consent, $validated, $request, $marketingConsent) {
                $consent->update([
                    'client_name' => $validated['name'],
                    'client_email' => $validated['email'],
                    'client_nif' => $validated['nif'],
                    'client_phone' => $validated['phone'],
                    'signed_at' => now(),
                    'signed_ip' => $request->ip(),
                    'signed_user_agent' => substr((string) $request->userAgent(), 0, 255),
                    'marketing_consent' => $marketingConsent,
                    'marketing_consent_at' => now(),
                ]);

                // Os dados confirmados pelo proprietário passam para o processo.
                if ($process = $consent->process) {
                    $process->forceFill([
                        'owner_name' => $validated['name'],
                        'owner_email' => $validated['email'],
                        'owner_nif' => $validated['nif'],
                        'owner_phone' => $validated['phone'],
                    ])->save();

                    // user_id nulo: quem agiu foi o proprietário, na página
                    // pública — o detalhe mostra-o como tal, não como o consultor.
                    RealEstateProcessStageHistory::create([
                        'real_estate_process_id' => $process->id,
                        'user_id' => null,
                        'from_stage' => $process->stage,
                        'to_stage' => $process->stage,
                        'description' => 'O proprietário assinou o consentimento RGPD na página pública.',
                    ]);
                }
            });

            $consent->refresh();
            $process = $consent->process?->fresh(['house']);

            // LF-100242 — a assinatura é um acontecimento: se for a última
            // coisa que faltava, o processo avança sozinho (para, no máximo,
            // «Marketing do Imóvel»). Fora da transacção acima de propósito: um
            // avanço que falhe não desfaz a assinatura do proprietário.
            if ($process) {
                try {
                    RealEstateStageAutoAdvance::evaluate($process);
                } catch (\Throwable $e) {
                    Log::warning('Avanço automático falhou depois da assinatura RGPD', [
                        'process_id' => $process->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            try {
                EmailNotificationService::send('real_estate_rgpd_consent_confirmed', [
                    'client_name' => $consent->client_name,
                    'client_email' => $consent->client_email,
                    'client_nif' => $consent->client_nif,
                    'client_phone' => $consent->client_phone,
                    'process_number' => $process?->number,
                    'signed_at_formatted' => $consent->signed_at?->format('d-m-Y H:i:s'),
                    'marketing_consent' => $consent->marketing_consent,
                ], $process, $consent->client_email);
            } catch (\Throwable $e) {
                Log::warning('real_estate_rgpd_consent_confirmed não enviado', ['consent_id' => $consent->id, 'error' => $e->getMessage()]);
            }

            // The consent is what lets us ask for the contract, so this is the
            // moment it can go out — after the confirmation above, so the owner
            // reads the two emails in the order things happened. Only when the
            // consultant has already registered the terms and the prepared
            // contract; otherwise the detail page tells him what is missing and
            // it goes out when he completes it. Outside the transaction: a
            // failed dispatch must never undo the owner's signature.
            if ($process) {
                try {
                    RealEstateListingContractRequest::dispatchIfReady($process->fresh());
                } catch (\Throwable $e) {
                    Log::warning('Pedido automático do contrato falhou depois da assinatura RGPD', [
                        'process_id' => $process->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $this->notifyConsultant($process, $consent, false);
        }

        return redirect()->route('public.real-estate-rgpd.show', ['token' => $consent->token]);
    }

    public function reject(Request $request, string $token)
    {
        $consent = RealEstateRgpdConsent::with('process')->where('token', $token)->firstOrFail();

        if ($consent->isPending()) {
            DB::transaction(function () use ($consent, $request) {
                $consent->update([
                    'rejected_at' => now(),
                    'rejected_ip' => $request->ip(),
                    'rejected_user_agent' => substr((string) $request->userAgent(), 0, 255),
                ]);

                $process = $consent->process;
                if ($process && ! $process->isCompleted()) {
                    $old = $process->stage;
                    $process->stage = 'Recusado';
                    $process->closed_at = now();
                    $process->save();

                    RealEstateProcessStageHistory::create([
                        'real_estate_process_id' => $process->id,
                        'user_id' => null,
                        'from_stage' => $old,
                        'to_stage' => 'Recusado',
                        'description' => 'O proprietário recusou explicitamente o RGPD na página pública.',
                    ]);
                }
            });

            $this->notifyConsultant($consent->process?->fresh(['house']), $consent->fresh(), true);
        }

        return redirect()->route('public.real-estate-rgpd.show', ['token' => $consent->token]);
    }

    private function notifyConsultant(?RealEstateProcess $process, RealEstateRgpdConsent $consent, bool $rejected): void
    {
        if (! $process) {
            return;
        }

        try {
            EmailNotificationService::send('real_estate_rgpd_signed', [
                'client_name' => $consent->client_name,
                'process_number' => $process->number,
                'property_label' => $process->house?->location,
                'signed_at_formatted' => ($rejected ? $consent->rejected_at : $consent->signed_at)?->format('d-m-Y H:i'),
                'rejected' => $rejected,
                'detail_url' => route('real-estate.process.detail', ['id' => $process->id]),
            ], $process);
        } catch (\Throwable $e) {
            Log::warning('real_estate_rgpd_signed não enviado', ['process_id' => $process->id, 'error' => $e->getMessage()]);
        }
    }
}
