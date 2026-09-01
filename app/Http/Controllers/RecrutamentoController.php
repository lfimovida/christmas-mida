<?php

namespace App\Http\Controllers;

use App\Models\AcademyCandidate;
use App\Models\MarketingConsent;
use App\Services\EmailNotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use libphonenumber\PhoneNumberUtil;
use libphonenumber\NumberParseException;

class RecrutamentoController extends Controller
{
    public function store(Request $request)
    {
        $request->merge(['email' => $request->email ? Str::lower($request->email) : '']);
        $validated = $request->validate([
            'nomeCompleto' => 'required|string|min:2|max:255',
            'email' => 'required|string|email:rfc,dns|max:255',
            'contacto' => [
                'required',
                'string',
                'max:255',
                function ($attribute, $value, $fail) {
                    try {
                        $phoneUtil = PhoneNumberUtil::getInstance();
                        // Parse with null region to allow international numbers
                        // If number starts with +, it will be parsed as international
                        // Otherwise, it will try to parse as-is
                        $parsedNumber = $phoneUtil->parse($value, null);

                        // Validate the parsed number
                        if (!$phoneUtil->isValidNumber($parsedNumber)) {
                            $fail('Por favor, introduza um número de telefone válido.');
                        }
                    } catch (NumberParseException $e) {
                        // If parsing fails, the number is invalid
                        $fail('Por favor, introduza um número de telefone válido.');
                    } catch (\Exception $e) {
                        // Catch any other exceptions
                        $fail('Por favor, introduza um número de telefone válido.');
                    }
                },
            ],
            // Optional by design: marketing consent must never gate an
            // application.
            'marketing_consent' => 'sometimes|boolean',
        ], [
            'nomeCompleto.required' => 'O nome completo é obrigatório.',
            'nomeCompleto.min' => 'O nome completo deve ter pelo menos 2 caracteres.',
            'nomeCompleto.max' => 'O nome completo não pode exceder 255 caracteres.',
            'email.required' => 'O email é obrigatório.',
            'email.email' => 'Por favor, introduza um endereço de email válido.',
            'email.max' => 'O email não pode exceder 255 caracteres.',
            'contacto.required' => 'O contacto é obrigatório.',
            'contacto.max' => 'O contacto não pode exceder 255 caracteres.',
        ]);

        // Kept out of $validated so it does not leak into the log line or the
        // notification template's payload.
        unset($validated['marketing_consent']);
        $marketingConsent = $request->boolean('marketing_consent');

        // Public, unauthenticated route: the body is a candidate's name, email
        // and phone number, so only the shape of the submission is logged. The
        // candidate row created below is the record of what was submitted.
        Log::info('Recruitment form submitted', [
            'fields' => array_keys($validated),
        ]);

        try {
            // Create academy candidate
            $candidate = AcademyCandidate::create([
                'nome_completo' => $validated['nomeCompleto'],
                'email' => $validated['email'],
                'contacto' => $validated['contacto'],
                'cargo_pretendido' => 'Consultor', // Only accepting Consultant applications for now
                'status' => 'pending',
            ]);

            Log::info('Academy candidate created', [
                'candidate_id' => $candidate->id,
            ]);

            MarketingConsent::record(
                MarketingConsent::SOURCE_RECRUITMENT,
                $candidate->email,
                $marketingConsent,
                $candidate,
                $candidate->nome_completo,
            );

            // Add submission timestamp and candidate ID to data
            $dataWithTimestamp = array_merge($validated, [
                'submitted_at' => now()->format('d/m/Y H:i'),
                'candidate_id' => $candidate->id,
            ]);

            // Send notification email to staff
            try {
                EmailNotificationService::send('recruitment_form_submitted', $dataWithTimestamp, $candidate);
                Log::info('Recruitment staff notification sent successfully');
            } catch (\Exception $e) {
                Log::warning('Failed to send recruitment staff email: ' . $e->getMessage());
            }

            // Send confirmation email to the candidate (using dynamic email)
            try {
                EmailNotificationService::send(
                    'recruitment_candidate_confirmation',
                    $dataWithTimestamp,
                    null,
                    $validated['email'] // Dynamic email from form
                );
                Log::info('Candidate confirmation email sent', ['candidate_id' => $candidate->id]);
            } catch (\Exception $e) {
                Log::warning('Failed to send candidate confirmation email: ' . $e->getMessage());
            }

            return redirect()->route('recrutamento')->with('success', 'A sua candidatura foi enviada com sucesso! Entraremos em contacto em breve.');
        } catch (\Exception $e) {
            Log::error('Error creating academy candidate: ' . $e->getMessage(), [
                'exception' => $e->getTraceAsString()
            ]);
            return back()->withErrors([
                'email' => 'Ocorreu um erro ao enviar a candidatura. Por favor, tente novamente mais tarde.'
            ])->withInput();
        }
    }
}

