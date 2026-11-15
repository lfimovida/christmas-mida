<?php

namespace App\Http\Controllers;

use App\Models\AcademyCandidate;
use App\Models\Document;
use App\Models\MarketingConsent;
use App\Models\User;
use App\Services\DocumentStorageService;
use App\Services\EmailNotificationService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use libphonenumber\PhoneNumberUtil;
use libphonenumber\NumberParseException;

class RecrutamentoController extends Controller
{
    /**
     * LF-319 — o currículo enviado pelo formulário público. Só PDF e Word: é o
     * que um currículo é, e nada que o browser execute ao abrir. O limite de
     * tamanho fica bem abaixo dos limites de upload do PHP, para a recusa ser
     * esta mensagem e não um 413 genérico.
     */
    public const CV_DOCUMENT_TYPE = 'curriculo';

    public const CV_MAX_KB = 5120;

    private const CV_TYPES = 'pdf,doc,docx';

    /** Props da página pública: o limite e o prazo de retenção que o formulário anuncia. */
    public static function pageProps(): array
    {
        return [
            'cvMaxMb' => intdiv(self::CV_MAX_KB, 1024),
            'cvRetentionDays' => (int) config('academy.candidate_cv_retention_days'),
        ];
    }

    /**
     * The CV's CONTENT matches its extension. Laravel's `mimes` alone is not
     * enough in either direction: it trusts libmagic, which reports some real
     * Word files only by their container — a .docx as application/zip, a .doc
     * as generic OLE storage — and would turn a genuine candidate away. Those
     * two containers are accepted only under the matching extension, and a zip
     * only when it is a Word document inside (word/document.xml).
     */
    private static function isAcceptedCv(mixed $file): bool
    {
        if (!$file instanceof UploadedFile || !$file->isValid() || $file->getPath() === '') {
            return false;
        }

        $extension = strtolower($file->getClientOriginalExtension());
        // Straight from the bytes (finfo), not getMimeType(): an UploadedFile
        // subclass may answer from the name, and the name is the client's.
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());

        return match ($extension) {
            'pdf' => $mime === 'application/pdf',
            'doc' => in_array($mime, ['application/msword', 'application/x-ole-storage', 'application/CDFV2'], true),
            'docx' => $mime === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
                || ($mime === 'application/zip' && self::zipIsWordDocument($file->getRealPath())),
            default => false,
        };
    }

    private static function zipIsWordDocument(string|false $path): bool
    {
        if ($path === false) {
            return false;
        }

        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return false;
        }

        $isWord = $zip->locateName('word/document.xml') !== false;
        $zip->close();

        return $isWord;
    }

    public static function emailBucket(string $email): string
    {
        return 'recruitment-form-email:' . sha1(Str::lower(trim($email)));
    }

    /**
     * LF-1138 — campo-armadilha dos formulários de candidatura (o mesmo nome e
     * a mesma regra do simulador público: invisível e fora do tab order, só um
     * robô lhe toca). A resposta é a de uma candidatura boa e nada é gravado.
     */
    public const HONEYPOT_FIELD = 'website';

    public function store(Request $request)
    {
        return $this->receiveApplication(
            $request,
            null,
            fn () => redirect()->route('recrutamento')
                ->with('success', 'A sua candidatura foi enviada com sucesso! Entraremos em contacto em breve.')
        );
    }

    private static function honeypotTripped(Request $request): bool
    {
        $value = $request->input(self::HONEYPOT_FIELD);

        return is_array($value) || (is_string($value) && trim($value) !== '');
    }

    /**
     * A candidatura pública, de onde quer que venha: /recrutamento (sem dono,
     * vai para a Academia) ou o microsite de um diretor (LF-1138: o candidato
     * fica no funil em nome desse diretor e ele é avisado).
     *
     * @param  \Closure(): \Symfony\Component\HttpFoundation\Response  $success
     * @param  array<string, mixed>  $extraRules  regras a mais do formulário que chama
     */
    protected function receiveApplication(Request $request, ?User $owner, \Closure $success, array $extraRules = [], array $extraMessages = [])
    {
        if (self::honeypotTripped($request)) {
            Log::notice('Recruitment form refused: honeypot filled');

            return $success();
        }

        $request->merge(['email' => is_string($request->email) ? Str::lower($request->email) : '']);
        $validated = $request->validate(array_merge([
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
            'localidade' => 'required|string|min:2|max:255',
            // `extensions` confere o nome que o browser enviou; isAcceptedCv
            // confere o CONTEÚDO, e os dois têm de bater: um .pdf que é um
            // executável, ou um PDF chamado .html, ficam à porta.
            'curriculo' => [
                'required',
                'file',
                'max:' . self::CV_MAX_KB,
                'extensions:' . self::CV_TYPES,
                function ($attribute, $value, $fail) {
                    if (!self::isAcceptedCv($value)) {
                        $fail('O currículo tem de ser um ficheiro PDF, DOC ou DOCX.');
                    }
                },
            ],
            // Optional by design: marketing consent must never gate an
            // application.
            'marketing_consent' => 'sometimes|boolean',
        ], $extraRules), array_merge([
            'nomeCompleto.required' => 'O nome completo é obrigatório.',
            'nomeCompleto.min' => 'O nome completo deve ter pelo menos 2 caracteres.',
            'nomeCompleto.max' => 'O nome completo não pode exceder 255 caracteres.',
            'email.required' => 'O email é obrigatório.',
            'email.email' => 'Por favor, introduza um endereço de email válido.',
            'email.max' => 'O email não pode exceder 255 caracteres.',
            'contacto.required' => 'O contacto é obrigatório.',
            'contacto.max' => 'O contacto não pode exceder 255 caracteres.',
            'localidade.required' => 'A localidade é obrigatória.',
            'localidade.min' => 'A localidade deve ter pelo menos 2 caracteres.',
            'localidade.max' => 'A localidade não pode exceder 255 caracteres.',
            'curriculo.required' => 'Anexe o seu currículo.',
            'curriculo.file' => 'O currículo não foi carregado corretamente. Tente novamente.',
            'curriculo.uploaded' => 'O currículo não foi carregado corretamente. Verifique que não excede ' . intdiv(self::CV_MAX_KB, 1024) . ' MB e tente novamente.',
            'curriculo.max' => 'O currículo não pode exceder ' . intdiv(self::CV_MAX_KB, 1024) . ' MB.',
            'curriculo.extensions' => 'O currículo tem de ser um ficheiro PDF, DOC ou DOCX.',
        ], $extraMessages));

        // Só os campos do candidato seguem daqui (log, linha, email): o resto
        // das regras a mais (o consentimento RGPD do microsite) é só portão.
        $validated = array_intersect_key($validated, array_flip(['nomeCompleto', 'email', 'contacto', 'localidade', 'curriculo', 'marketing_consent']));

        // The file never goes into the log line or the notification payload:
        // only the fact that it arrived does.
        $cv = $request->file('curriculo');
        unset($validated['curriculo']);

        // Kept out of $validated so it does not leak into the log line or the
        // notification template's payload.
        unset($validated['marketing_consent']);
        $marketingConsent = $request->boolean('marketing_consent');

        // Public, unauthenticated route: the body is a candidate's name, email
        // and phone number, so only the shape of the submission is logged. The
        // candidate row created below is the record of what was submitted.
        // Per-email allowance (the per-IP one is the recruitment-form middleware).
        // Checked here, after validation, and spent only once a candidacy is
        // stored: invalid submissions with someone else's address cost nothing.
        $emailBucket = self::emailBucket($validated['email']);
        $perEmail = max(1, (int) config('academy.recruitment_form_per_email_per_day'));
        if (RateLimiter::tooManyAttempts($emailBucket, $perEmail)) {
            Log::notice('Recruitment form refused: per-email daily cap reached');

            return back()->withErrors([
                'email' => 'Recebemos várias candidaturas num curto espaço de tempo. Por favor, tente novamente mais tarde.',
            ])->withInput($request->except('curriculo'));
        }

        Log::info('Recruitment form submitted', [
            'fields' => array_keys($validated),
        ]);

        try {
            $cvPath = null;

            try {
                // The candidate row and its CV land together or not at all: a
                // candidate without the CV they sent, or a CV file without a row
                // pointing at it (nobody could read it, nothing would ever purge it).
                $candidate = DB::transaction(function () use ($validated, $cv, $owner, &$cvPath) {
                    $candidate = AcademyCandidate::create([
                        'nome_completo' => $validated['nomeCompleto'],
                        'email' => $validated['email'],
                        'contacto' => $validated['contacto'],
                        'localidade' => $validated['localidade'],
                        'cargo_pretendido' => 'Consultor', // Only accepting Consultant applications for now
                        'status' => 'pending',
                    ] + ($owner ? [
                        // LF-1138 — a candidatura do microsite é do diretor dono
                        // da página: dono e referenciador, como quando ele próprio
                        // cria o candidato (AcademyCandidatesController::store).
                        'owner_id' => $owner->id,
                        'referrer_id' => $owner->id,
                        'recruitment_stage' => 'novo',
                    ] : []));

                    // Same storage as the candidate's other documents (LF-100089 /
                    // LF-100129): private disk, encrypted at rest, 0600, random
                    // file name with the extension taken from the CONTENT. Reads
                    // go through documents.view/download, which authorize on
                    // AcademyCandidatePolicy::viewDocuments.
                    // The extension isAcceptedCv already matched to the content,
                    // not guessExtension(): that one names a zip-looking .docx ".zip".
                    $cvPath = DocumentStorageService::storeEncryptedPersonalFile(
                        $cv,
                        'academy/candidates/' . $candidate->id,
                        strtolower($cv->getClientOriginalExtension())
                    );

                    Document::create([
                        // Never the client's file name: it is free text from a
                        // public form (and often the candidate's full name).
                        'name' => 'Currículo.' . pathinfo($cvPath, PATHINFO_EXTENSION),
                        'path' => $cvPath,
                        'size' => $cv->getSize(),
                        'url' => null,
                        'is_public' => false,
                        'encrypted' => true,
                        'academy_specific' => true,
                        'document_type' => self::CV_DOCUMENT_TYPE,
                        'candidate_id' => $candidate->id,
                        'created_by' => null,
                    ]);

                    return $candidate;
                });

                RateLimiter::hit($emailBucket, 86400);
            } catch (\Throwable $e) {
                // The rows rolled back; the bytes on disk did not.
                DocumentStorageService::deleteFile($cvPath);

                throw $e;
            }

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
                // Only the fact: the CV itself is never attached to an email.
                'curriculo_recebido' => true,
            ]);

            // Send notification email to staff
            try {
                EmailNotificationService::send('recruitment_form_submitted', $dataWithTimestamp, $candidate);
                Log::info('Recruitment staff notification sent successfully');
            } catch (\Exception $e) {
                Log::warning('Failed to send recruitment staff email: ' . $e->getMessage());
            }

            // LF-1138 — o diretor dono do microsite é avisado (user_related →
            // owner_id, em Definições de Email). Quem já recebeu o aviso da
            // Academia acima não recebe um segundo.
            if ($owner) {
                try {
                    EmailNotificationService::send(
                        'microsite_recruitment_submitted',
                        $dataWithTimestamp + [
                            'director_name' => $owner->name,
                            'candidate_url' => route('academy.candidates.show', $candidate->id),
                        ],
                        $candidate,
                        null,
                        null,
                        EmailNotificationService::recipientKeys('recruitment_form_submitted', $candidate)
                    );
                } catch (\Exception $e) {
                    Log::warning('Failed to send microsite recruitment email: ' . $e->getMessage());
                }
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

            return $success();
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

