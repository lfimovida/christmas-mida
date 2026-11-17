<?php

namespace App\Http\Controllers\Concerns;

use App\Exceptions\CitizenCardConsentRefused;
use App\Models\AccountHolder;
use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Services\CitizenCard\CitizenCardExtractionService;
use App\Services\DocumentStorageService;
use App\Support\IdentityDocumentAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** CC results live only in the response. No extraction/cache/session record. */
trait ExtractsCitizenCard
{
    private const HOLDER_NAME_RULE = 'required|string|max:255';

    private const HOLDER_BIRTH_DATE_RULE = 'nullable|date|before_or_equal:today';

    public function extractCitizenCard(Request $request, $proposalId, $holderId, $documentId)
    {
        return $this->citizenCardResponse(function () use ($proposalId, $holderId, $documentId) {
            $expires = time() + 600;
            $before = DB::transaction(fn () => $this->citizenCardContext($proposalId, $holderId, $documentId, $expires));
            abort_unless(CitizenCardExtractionService::enabled(), 503);
            $bytes = DocumentStorageService::getDecryptedContents($before['document']);
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'application/pdf'], true), 422);
            $suggestions = app(CitizenCardExtractionService::class)->extract($bytes, $mime ?: '');
            unset($bytes);

            // No network call holds the proposal lock. Reauthorize and reject a
            // replacement, purge, removal or manual edit that happened meanwhile.
            return DB::transaction(function () use ($proposalId, $holderId, $documentId, $expires, $before, $suggestions) {
                $after = $this->citizenCardContext($proposalId, $holderId, $documentId, $expires);
                abort_unless(CitizenCardExtractionService::enabled(), 503);
                abort_unless(hash_equals($before['revision'], $after['revision']), 409);

                // LF-1556 — everything read coincides with the titular: nothing to
                // confirm. Mark the titular as checked against this CC (a timestamp,
                // nothing read is stored) so the button stops being offered.
                // Only with the emission flag (CitizenCardHolderReview::enabled());
                // off, the response and the titular stay as #691 left them.
                if (! \App\Support\CitizenCardHolderReview::enabled()) {
                    return $this->citizenCardPayload($after) + ['suggestions' => $suggestions];
                }
                $matches = $this->citizenCardMatchesHolder($after['holder'], $suggestions);
                if ($matches) {
                    \App\Support\CitizenCardHolderReview::markChecked($after['proposal'], $after['holder']);
                }

                return $this->citizenCardPayload($after) + ['suggestions' => $suggestions, 'matches' => $matches];
            });
        });
    }

    public function confirmCitizenCard(Request $request, $proposalId, $holderId, $documentId)
    {
        return $this->citizenCardResponse(function () use ($request, $proposalId, $holderId, $documentId) {
            $this->checkAccess();
            // Never flash OCR input into the session on validation errors.
            $validator = Validator::make($request->all(), [
                'confirmed' => 'required|accepted',
                'revision' => 'required|string|max:100',
                'document_revision' => 'required|string|size:64',
                'fields' => 'required|array:name,birth_date|min:1',
                'fields.name' => 'sometimes|'.self::HOLDER_NAME_RULE,
                'fields.birth_date' => 'sometimes|'.self::HOLDER_BIRTH_DATE_RULE,
            ]);
            if ($validator->fails()) {
                return response()->json(['message' => 'Verifique os campos selecionados.'], 422);
            }
            $data = $validator->validated();
            $expires = (int) explode('.', $data['revision'])[0];
            abort_unless($expires >= time() && $expires <= time() + 600, 409);

            return DB::transaction(function () use ($proposalId, $holderId, $documentId, $expires, $data) {
                $context = $this->citizenCardContext($proposalId, $holderId, $documentId, $expires);
                abort_unless(CitizenCardExtractionService::enabled(), 503);
                abort_unless(hash_equals($context['revision'], $data['revision'])
                    && hash_equals($context['document_revision'], $data['document_revision']), 409);
                $holder = $context['holder'];
                // The same field rules and account_holder authorization as the
                // manual card, but only explicitly selected fields are written.
                foreach ($data['fields'] as $field => $value) {
                    $holder->{$field} = $value;
                }
                $holder->save();

                return ['current' => $holder->only(['name', 'birth_date'])];
            });
        });
    }

    private function citizenCardContext($proposalId, $holderId, $documentId, int $expires): array
    {
        // A long provider request must not reuse cached role relations after
        // the account was archived or its role changed by another request.
        $actor = Auth::user()?->refresh();
        abort_unless($actor && ! $actor->hasRole(\App\Http\Middleware\EnsureUserIsActive::INACTIVE_ROLE), 403);
        $this->checkAccess();
        $proposal = Proposal::where('business_sector_id', 2)->lockForUpdate()->findOrFail($proposalId);
        abort_unless($this->canEditProposal($proposal, 'account_holder'), 403);
        abort_if($proposal->rgpdRefusedWriteRefusal(), 403);
        abort_if(IdentityDocumentAccess::refusal(Auth::user(), $proposal) !== null, 403);
        $holder = AccountHolder::whereHas('fundingProposal', fn ($q) => $q->where('proposal_id', $proposal->id))
            ->lockForUpdate()->findOrFail($holderId);
        // F4: positive RGPD gate for THIS titular, re-read on every call — so
        // a consent withdrawn while the provider was reading discards the result.
        $this->refuseCitizenCardWithoutConsent($proposal, $holder);
        $document = Document::where('proposal_id', $proposal->id)->where('account_holder_id', $holder->id)
            ->whereNull('purged_at')->lockForUpdate()->findOrFail($documentId);
        $ccSlot = $document->funding_required_document_id
            && FundingRequiredDocument::whereKey($document->funding_required_document_id)->ccSlot()->exists();
        abort_unless($document->identity_document_type === 'cc'
            || ($document->document_type === 'cc' && ! $document->identity_document_type)
            || ($ccSlot && ! $document->identity_document_type), 404);
        abort_if((int) $document->size > 16 * 1024 * 1024, 422);
        $disk = DocumentStorageService::diskFor($document->path);
        abort_unless($disk, 404);
        // Ciphertext is larger than the original; cap before reading it.
        abort_if(Storage::disk($disk)->size($document->path) > 24 * 1024 * 1024, 422);
        $stream = Storage::disk($disk)->readStream($document->path);
        abort_unless(is_resource($stream), 404);
        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);
            $digest = hash_final($hash);
        } finally {
            fclose($stream);
        }
        $docRevision = hash_hmac('sha256', json_encode([
            $document->id, $proposal->id, $holder->id, Auth::id(), $document->path,
            $document->updated_at?->toJSON(), $digest,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
        $revision = $expires.'.'.hash_hmac('sha256', json_encode([
            $docRevision, $expires, $holder->getAttributes(), $proposal->stage,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));

        return ['proposal' => $proposal, 'holder' => $holder, 'document' => $document,
            'revision' => $revision, 'document_revision' => $docRevision];
    }

    /**
     * The policy itself is Proposal::citizenCardOcrConsentRefusal(); this only
     * turns its reason into the endpoint's response (409: a state that can
     * change, as opposed to the 403 of a terminal refusal).
     */
    private function refuseCitizenCardWithoutConsent(Proposal $proposal, AccountHolder $holder): void
    {
        $reason = $proposal->citizenCardOcrConsentRefusal((int) $holder->id, lock: true);
        if ($reason !== null) {
            throw new CitizenCardConsentRefused($reason);
        }
    }

    private function citizenCardMatchesHolder(AccountHolder $holder, array $suggestions): bool
    {
        foreach (\App\Support\CitizenCardHolderReview::FIELDS as $field) {
            $suggestion = $suggestions[$field] ?? null;
            if (! is_array($suggestion) || ! in_array($suggestion['status'] ?? null, ['readable', 'low_confidence'], true)
                || ! \App\Support\CitizenCardHolderReview::sameValue($field, $holder->getRawOriginal($field), $suggestion['value'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    private function citizenCardPayload(array $context): array
    {
        return [
            'proposal_id' => $context['proposal']->id,
            'holder_id' => $context['holder']->id,
            'document_id' => $context['document']->id,
            'current' => $context['holder']->only(['name', 'birth_date']),
            'revision' => $context['revision'],
            'document_revision' => $context['document_revision'],
        ];
    }

    private function citizenCardResponse(callable $work)
    {
        try {
            $result = $work();
            $response = $result instanceof \Illuminate\Http\JsonResponse ? $result : response()->json($result);
        } catch (CitizenCardConsentRefused $refusal) {
            // A fixed, data-free pt-PT reason (the RGPD consent gate).
            $response = response()->json(['message' => $refusal->getMessage(), 'reason' => 'rgpd_consent'], 409);
        } catch (Throwable $error) {
            // In particular: provider bodies, SQL bindings and decrypted bytes
            // must not reach error reporting, traces or the browser.
            $status = $error instanceof HttpExceptionInterface ? $error->getStatusCode() : 503;
            // The transaction has rolled back; require a fresh human review instead of retrying writes.
            if ($error instanceof \Illuminate\Database\QueryException
                && in_array((int) ($error->errorInfo[1] ?? 0), [1020, 1213], true)) {
                $status = 409;
            }
            if ($error instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
                $status = 404;
            }
            $response = response()->json(['message' => match ($status) {
                409 => 'O documento ou os dados mudaram. Repita a extração.',
                403, 404 => 'Não é possível aceder a este documento ou titular.',
                422 => 'O documento não pode ser processado.',
                default => 'A extração está indisponível. Pode preencher os dados manualmente.',
            }], $status);
        }

        return $response->header('Cache-Control', 'private, no-store')->header('Pragma', 'no-cache');
    }
}
