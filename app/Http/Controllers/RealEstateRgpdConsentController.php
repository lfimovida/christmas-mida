<?php

namespace App\Http\Controllers;

use App\Models\RealEstateProcess;
use App\Models\RealEstateProcessStageHistory;
use App\Services\RealEstateStageAutoAdvance;
use App\Models\RealEstateListingContractRequest;
use App\Models\RealEstateRgpdConsent;
use App\Models\MarketingConsent;
use App\Services\EmailNotificationService;
use App\Services\RgpdConsentWithdrawalService;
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
        // LF-100646: a página mostra o endereço actual. Só nesta resposta; a coluna
        // fica como prova do que foi assinado.
        $consent->client_email = $consent->process?->owner_email ?: $consent->client_email;

        // Um pedido substituído (o email do proprietário foi corrigido) está na
        // caixa de correio errada: nem formulário nem dados — lê-se como expirado.
        // LF-252: a withdrawal after signing is recorded, not a refusal: the
        // page confirms it instead of offering it again.
        $withdrawnAt = $consent->isSigned() ? self::withdrawnAt($consent) : null;

        $state = match (true) {
            $consent->isRejected(), $consent->superseded_at !== null => 'expired',
            $withdrawnAt !== null => 'withdrawn',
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
            'withdrawnAt' => $withdrawnAt?->toIso8601String(),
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

            $accepted = DB::transaction(function () use (&$consent, $token, $validated, $request, $marketingConsent) {
                RealEstateProcess::whereKey($consent->real_estate_process_id)->lockForUpdate()->firstOrFail();
                $consent = RealEstateRgpdConsent::with('process')->where('token', $token)
                    ->whereNull('superseded_at')->lockForUpdate()->firstOrFail();
                if (! $consent->isPending()) {
                    return false;
                }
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
                return true;
            });

            if (! $accepted) {
                return redirect()->route('public.real-estate-rgpd.show', ['token' => $consent->token]);
            }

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

            $consent->sendConfirmedEmail();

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
            $rejected = DB::transaction(function () use (&$consent, $token, $request) {
                RealEstateProcess::whereKey($consent->real_estate_process_id)->lockForUpdate()->firstOrFail();
                $consent = RealEstateRgpdConsent::with('process')->where('token', $token)
                    ->whereNull('superseded_at')->lockForUpdate()->firstOrFail();
                if (! $consent->isPending()) {
                    return false;
                }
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
                return true;
            });

            if ($rejected) {
                $this->notifyConsultant($consent->process?->fresh(['house']), $consent->fresh(), true);
            }
        }

        return redirect()->route('public.real-estate-rgpd.show', ['token' => $consent->token]);
    }

    /**
     * LF-252 — the owner withdraws AFTER signing. What to erase in a
     * real-estate process (listing contract, CPCV, the published listing) has
     * no rule yet (LF-100135), so this does not erase: it stops what rested on
     * consent alone — marketing — records the request in
     * rgpd_withdrawal_requests (the proof, and one row per consent: a repeat is
     * a no-op) and tells the consultant, who handles the erasure.
     *
     * The NIF the owner signed with confirms it is him, the same check as the
     * credit page. A wrong NIF and an unknown token answer the way they always
     * did (an error on the field / 404), so the page reveals nothing new.
     */
    public function withdraw(Request $request, string $token)
    {
        $consent = RealEstateRgpdConsent::with('process')->where('token', $token)->firstOrFail();
        abort_unless($consent->isSigned() && ! $consent->isRejected() && $consent->superseded_at === null, 404);

        $validated = $request->validate([
            'nif' => ['required', 'string'],
        ], [
            'nif.required' => 'Indica o teu NIF para confirmares a retirada.',
        ]);

        $expected = preg_replace('/\D/', '', (string) $consent->client_nif);
        $supplied = preg_replace('/\D/', '', (string) $validated['nif']);
        if ($expected === '' || ! hash_equals($expected, $supplied)) {
            return back()->withErrors(['nif' => 'NIF não confere com o titular deste consentimento.']);
        }

        $created = DB::transaction(function () use (&$consent, $token): bool {
            RealEstateProcess::whereKey($consent->real_estate_process_id)->lockForUpdate()->firstOrFail();
            $consent = RealEstateRgpdConsent::with('process')->where('token', $token)
                ->whereNull('superseded_at')->lockForUpdate()->firstOrFail();
            abort_unless($consent->isSigned() && ! $consent->isRejected(), 404);
            $process = $consent->process;
            $inserted = DB::table('rgpd_withdrawal_requests')->insertOrIgnore([
                'kind' => RgpdConsentWithdrawalService::PARTIAL_KIND_REAL_ESTATE,
                'consent_id' => $consent->id,
                'proposal_id' => null,
                'real_estate_process_id' => $process?->id,
                'stopped' => json_encode(['marketing'], JSON_THROW_ON_ERROR),
                'requested_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]) > 0;
            if (! $inserted) {
                return false;
            }

            collect([$consent->client_email, $process?->owner_email])
                ->map(fn ($e) => mb_strtolower(trim((string) $e)))
                ->filter()->unique()
                ->each(fn ($e) => MarketingConsent::withdrawAll($e));

            if ($process) {
                RealEstateProcessStageHistory::create([
                    'real_estate_process_id' => $process->id,
                    'user_id' => null,
                    'from_stage' => $process->stage,
                    'to_stage' => $process->stage,
                    'description' => 'O proprietário retirou o consentimento RGPD na página pública. O marketing parou; '
                        .'a eliminação dos restantes dados é feita pela equipa (os que o contrato ou a lei não obriguem a guardar).',
                ]);
            }

            return true;
        });

        if ($created) {
            $this->notifyConsultant($consent->process?->fresh(['house']), $consent->fresh(), false, true);
        }

        return redirect()->route('public.real-estate-rgpd.show', ['token' => $consent->token]);
    }

    /** When the owner withdrew this consent after signing (LF-252), or null. */
    public static function withdrawnAt(RealEstateRgpdConsent $consent): ?\Illuminate\Support\Carbon
    {
        $at = DB::table('rgpd_withdrawal_requests')
            ->where('kind', RgpdConsentWithdrawalService::PARTIAL_KIND_REAL_ESTATE)
            ->where('consent_id', $consent->id)
            ->value('requested_at');

        return $at ? \Illuminate\Support\Carbon::parse($at) : null;
    }

    private function notifyConsultant(?RealEstateProcess $process, RealEstateRgpdConsent $consent, bool $rejected, bool $withdrawn = false): void
    {
        if (! $process) {
            return;
        }

        try {
            EmailNotificationService::send('real_estate_rgpd_signed', [
                'client_name' => $consent->client_name,
                'process_number' => $process->number,
                'property_label' => $process->house?->location,
                'signed_at_formatted' => $withdrawn
                    ? now()->format('d-m-Y H:i')
                    : ($rejected ? $consent->rejected_at : $consent->signed_at)?->format('d-m-Y H:i'),
                'rejected' => $rejected,
                'withdrawn' => $withdrawn,
                'detail_url' => route('real-estate.process.detail', ['id' => $process->id]),
            ], $process);
        } catch (\Throwable $e) {
            Log::warning('real_estate_rgpd_signed não enviado', ['process_id' => $process->id, 'error' => $e->getMessage()]);
        }
    }
}
