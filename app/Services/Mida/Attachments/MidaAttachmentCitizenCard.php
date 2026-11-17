<?php

namespace App\Services\Mida\Attachments;

use App\Models\AccountHolder;
use App\Models\Proposal;
use App\Models\User;
use App\Services\CitizenCard\CitizenCardExtractionService;
use App\Services\Mida\MidaToolRegistry;
use App\Support\IdentityDocumentAccess;
use App\Services\Reminders\BirthdayReminderService;
use App\Support\PortugueseIds;
use Illuminate\Support\Str;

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

    public const MISMATCH = 'Não consegui confirmar que este Cartão de Cidadão é do titular escolhido. Verifique o titular ou envie uma fotografia nítida só deste cartão.';

    /** Partículas que não contam como nome próprio nem apelido. */
    private const NAME_PARTICLES = ['DE', 'DA', 'DO', 'DAS', 'DOS', 'E'];

    public function __construct(private readonly MidaToolRegistry $tools) {}

    /**
     * LF-1661 (M1) — o texto (OCR local; depois, o lido pelo Azure) mostra UM só
     * cartão e esse cartão é deste titular: TODOS os nomes do titular (sem
     * partículas) E (o NIF do titular OU a data de nascimento). Dois cartões no
     * mesmo texto (o casal digitalizado numa folha), outra pessoa, OCR ilegível
     * ou titular sem dados: false — o CC fica fechado. Não há confirmação manual.
     *
     * Re-review lf-security (M-1): a frente do titular com o verso de outra
     * pessoa conta como um cartão, por isso também (a) qualquer NIF válido que
     * não seja o do titular recusa (sem NIF no titular, qualquer NIF recusa), e
     * (b) havendo MRZ, ele tem de ter a data de nascimento (AAMMDD) e o apelido
     * do titular.
     */
    public static function matchesHolder(#[\SensitiveParameter] string $text, AccountHolder $holder): bool
    {
        $ocr = ' '.self::normalise($text).' ';
        $names = array_values(array_filter(
            explode(' ', self::normalise((string) $holder->name)),
            fn (string $token) => strlen($token) >= 2 && ! in_array($token, self::NAME_PARTICLES, true),
        ));
        if ($names === [] || self::moreThanOneCard($text, $ocr)) {
            return false;
        }
        foreach ($names as $name) {
            if (! str_contains($ocr, ' '.$name.' ')) {
                return false;
            }
        }

        $nif = PortugueseIds::nif((string) $holder->nif);
        foreach (self::validNifs($ocr) as $found) {
            if ($found !== $nif) {
                return false;
            }
        }
        // A coluna é texto: «1980-05-14» ou «14/05/1980» (o mesmo parser dos aniversários).
        $birth = app(BirthdayReminderService::class)->parseBirthDate((string) $holder->birth_date);
        if (preg_match(MidaAttachmentClassifier::MRZ_START, MidaAttachmentClassifier::compact($text))) {
            if (! self::mrzIsTheHolders($text, $birth, end($names))) {
                return false;
            }
        } elseif (preg_match('/ (FISCAL|UTENTE|SAUDE) /', $ocr)) {
            // Re-review L-4: no verso real os rótulos ficam numa linha e os valores na
            // seguinte, por isso só o MRZ prova de quem é o verso. Sem MRZ legível: recusa.
            return false;
        }

        if ($nif !== null && preg_match('/(?<!\d)'.implode(' ?', str_split($nif)).'(?!\d)/', $ocr)) {
            return true;
        }

        return $birth !== null
            && preg_match(sprintf('/(?<!\d)%s ?%s ?%s(?!\d)/', $birth->format('d'), $birth->format('m'), $birth->format('Y')), $ocr) === 1;
    }

    /** Mais de um MRZ (a regra do classificador, com as confusões do OCR), de um rótulo «APELIDO» ou de um n.º de CC. */
    private static function moreThanOneCard(#[\SensitiveParameter] string $text, string $ocr): bool
    {
        if (preg_match_all(MidaAttachmentClassifier::MRZ_START, MidaAttachmentClassifier::compact($text)) > 1
            || substr_count($ocr, ' APELIDO') > 1) {
            return true;
        }
        preg_match_all('/(?<![A-Z0-9])\d{8} ?\d ?[A-Z0-9]{2}\d(?![A-Z0-9])/', $ocr, $cards);

        return count(array_unique(array_filter(array_map(fn ($n) => PortugueseIds::citizenCardNumber($n), $cards[0])))) > 1;
    }

    /**
     * @return list<string> os NIF válidos no texto («245678913» ou «245 678 913»).
     *
     * L-4: o n.º de utente do SNS também tem 9 algarismos e pode passar no dígito
     * de controlo do NIF; um número cujo rótulo mais próximo antes dele é o de
     * utente/saúde não conta. O verso de outra pessoa continua recusado pelo MRZ.
     */
    private static function validNifs(string $ocr): array
    {
        preg_match_all('/(?<!\d)\d{3} ?\d{3} ?\d{3}(?!\d)/', $ocr, $found, PREG_OFFSET_CAPTURE);
        $nifs = [];
        foreach ($found[0] as [$number, $at]) {
            preg_match_all('/(?<= )(FISCAL|NIF|CONTRIBUINTE|TAX|UTENTE|SAUDE|HEALTH)(?= )/', substr($ocr, 0, $at), $labels);
            if (! in_array(end($labels[1]), ['UTENTE', 'SAUDE', 'HEALTH'], true)) {
                $nifs[] = PortugueseIds::nif(str_replace(' ', '', $number));
            }
        }

        return array_values(array_unique(array_filter($nifs)));
    }

    /** O MRZ tem a data de nascimento do titular (AAMMDD + dígito de controlo) e o apelido dele antes do «<<». */
    private static function mrzIsTheHolders(#[\SensitiveParameter] string $text, ?\DateTimeInterface $birth, string $surname): bool
    {
        if ($birth === null) {
            return false;
        }
        $mrz = str_replace('«', '<', MidaAttachmentClassifier::compact($text));
        // L-5: a data é a do início da linha 2 (AAMMDD, controlo, sexo, validade),
        // não a validade de outro cartão nem um pedaço do n.º de documento.
        if (! preg_match('/'.$birth->format('ymd').'\d[MFK<]\d{7}/', $mrz)) {
            return false;
        }
        foreach (preg_split('/\R/', $mrz) ?: [] as $line) {
            if (preg_match('/^([A-Z<]+?)<<[A-Z<]*$/', trim($line), $m) && in_array($surname, explode('<', $m[1]), true)) {
                return true;
            }
        }

        return false;
    }

    /** Maiúsculas sem acentos; tudo o que não é letra ou algarismo passa a um espaço. */
    private static function normalise(#[\SensitiveParameter] string $value): string
    {
        return trim((string) preg_replace('/[^A-Z0-9]+/', ' ', strtoupper(Str::ascii($value))));
    }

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
