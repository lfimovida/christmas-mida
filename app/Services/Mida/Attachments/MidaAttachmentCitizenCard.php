<?php

namespace App\Services\Mida\Attachments;

use App\Models\AccountHolder;
use App\Models\Proposal;
use App\Models\User;
use App\Services\CitizenCard\CitizenCardExtractionService;
use App\Services\Mida\MidaToolRegistry;
use App\Support\IdentityDocumentAccess;

/**
 * LF-1661 (decisão D5 b do André, 10/11) — um Cartão de Cidadão enviado no chat
 * só se lê quando a pessoa disse a que processo e titular pertence E o
 * consentimento RGPD desse titular está assinado: a mesma regra do OCR do CC
 * de 28/10 (Proposal::citizenCardOcrConsentRefusal), com os mesmos interruptores
 * (CitizenCardExtractionService::enabled: ativação, validação jurídica e do
 * fornecedor).
 *
 * O processo e o titular vêm do utilizador: cada um é verificado aqui, e é a
 * mesma pergunta a cada turno (um consentimento retirado depois volta a fechar
 * o CC). Um processo que a Mida não mostra a esta pessoa, ou cujo CC ela não
 * pode abrir na plataforma (IdentityDocumentAccess), recebe a mesma resposta
 * que um processo que não existe.
 */
class MidaAttachmentCitizenCard
{
    public const QUESTION = 'Parece um Cartão de Cidadão. A que processo e titular pertence?';

    public const NOT_FOUND = 'Não encontrei esse processo ou esse titular entre os processos que pode consultar.';

    public const ALREADY_LINKED = 'Este Cartão de Cidadão já está ligado a um processo e titular.';

    public const DISABLED = 'A leitura automática do Cartão de Cidadão não está ativa neste ambiente.';

    public const UNAVAILABLE = 'Um Cartão de Cidadão anexado não foi lido neste turno: o processo ou o consentimento do titular deixou de estar disponível.';

    public function __construct(private readonly MidaToolRegistry $tools) {}

    /**
     * null = pode ler. Senão a frase (pt-PT) que explica porque não.
     *
     * @return array{0: ?string, 1: int} [recusa, status HTTP sugerido]
     */
    public function refusal(User $user, int $proposalId, int $holderId, bool $lock = false): array
    {
        if ($proposalId < 1 || $holderId < 1 || ! $this->tools->canReadProcess($user, $proposalId)) {
            return [self::NOT_FOUND, 404];
        }
        // Com $lock (dentro da transação que guarda o texto): leitura com lock do
        // processo e dos consentimentos, como os endpoints do OCR do CC.
        $proposal = Proposal::where('business_sector_id', IdentityDocumentAccess::CREDIT_SECTOR_ID)
            ->when($lock, fn ($q) => $q->lockForUpdate())->find($proposalId);
        if (! $proposal || IdentityDocumentAccess::refusal($user, $proposal) !== null) {
            return [self::NOT_FOUND, 404];
        }
        $holder = AccountHolder::whereHas('fundingProposal', fn ($q) => $q->where('proposal_id', $proposal->id))->find($holderId);
        if (! $holder) {
            return [self::NOT_FOUND, 404];
        }
        if (! CitizenCardExtractionService::enabled()) {
            return [self::DISABLED, 409];
        }
        $reason = $proposal->citizenCardOcrConsentRefusal((int) $holder->id, lock: $lock);

        return $reason === null ? [null, 200] : [$reason, 409];
    }
}
