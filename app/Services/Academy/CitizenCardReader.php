<?php

namespace App\Services\Academy;

use App\Models\AcademyTrainee;
use App\Models\Document;
use App\Services\DocumentStorageService;
use App\Services\Mida\Contracts\MidaProvider;
use App\Support\PortugueseIds;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * LF-1509 (parte 2) — lê a cópia do Cartão de Cidadão que o formando já
 * entregou na candidatura (documentos `cc_frente` / `cc_verso`) para preencher
 * o que falta na minuta do contrato de consultor.
 *
 * As imagens vão ao MESMO deployment Azure OpenAI da Mida e da leitura da FINE
 * (MidaProvider, AppServiceProvider) — não há outro fornecedor. Nada fica em
 * disco fora do documento cifrado que já existia: um PDF passa a JPEG num
 * diretório 0700 que desaparece sempre (finally), e as imagens só vivem em
 * memória. O log leva contagens, nunca valores.
 *
 * Tudo o que o modelo devolve passa por uma validação de formato (dígito de
 * controlo do n.º do CC e do NIF, validade no futuro, data de nascimento
 * plausível); o que falhar é descartado em silêncio.
 */
class CitizenCardReader
{
    /** Os campos da candidatura que a leitura pode preencher. */
    public const FIELDS = ['numero_cc', 'validade_cc', 'nif', 'nome_completo', 'data_nascimento'];

    /** Imagens maiores do que isto não se enviam (uma fotografia do CC tem centenas de KB). */
    /**
     * Tempo máximo do pedido ao Azure. A leitura corre no GET da página do
     * contrato: mais do que isto e o formando fica a olhar para uma página
     * que não abre (e um worker do Apache fica preso).
     */
    public const REQUEST_TIMEOUT_SECONDS = 20;

    private const MAX_IMAGE_BYTES = 8 * 1024 * 1024;

    private const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    public function __construct(private readonly MidaProvider $provider)
    {
    }

    /**
     * Os valores lidos e validados, por campo da candidatura (só os que
     * passaram: os outros não aparecem). [] quando não há CC, a leitura falha
     * ou o modelo não leu nada que se aproveite.
     *
     * @return array<string, string> numero_cc / nif / nome_completo como texto,
     *                               validade_cc / data_nascimento como Y-m-d.
     */
    public function read(AcademyTrainee $trainee): array
    {
        $images = $this->images($trainee);
        if ($images === []) {
            return [];
        }

        $content = [['type' => 'text', 'text' => 'Imagens do Cartão de Cidadão (frente e/ou verso). Devolve o JSON pedido.']];
        foreach ($images as [$mime, $bytes]) {
            $content[] = [
                'type' => 'image_url',
                'image_url' => ['url' => 'data:' . $mime . ';base64,' . base64_encode($bytes), 'detail' => 'high'],
            ];
        }

        try {
            $response = $this->provider->chat([
                ['role' => 'system', 'content' => $this->systemPrompt()],
                ['role' => 'user', 'content' => $content],
            ]);
        } catch (Throwable $e) {
            Log::warning('LF-1509 CC reading: the AI call failed', ['error' => $e::class, 'trainee_id' => $trainee->id]);

            return [];
        }

        $raw = json_decode((string) ($response['content'] ?? ''), true);
        if (! is_array($raw)) {
            Log::warning('LF-1509 CC reading: the model did not return JSON', ['trainee_id' => $trainee->id]);

            return [];
        }

        $values = $this->validated($raw);
        Log::info('LF-1509 CC reading: done', [
            'trainee_id' => $trainee->id,
            'images' => count($images),
            'returned' => count(array_filter($raw, fn ($v) => $v !== null && $v !== '')),
            'kept' => count($values),
        ]);

        return $values;
    }

    /**
     * Os valores que passam a validação de formato. Público para os testes
     * poderem exercitar a validação sem o modelo.
     *
     * @return array<string, string>
     */
    public function validated(array $raw): array
    {
        $out = [];

        $number = PortugueseIds::citizenCardNumber(is_string($raw['document_number'] ?? null) ? $raw['document_number'] : null);
        if ($number !== null) {
            $out['numero_cc'] = $number;
        }

        $expiry = self::date($raw['expiry_date'] ?? null);
        // No futuro (um CC caducado não serve para o contrato) e dentro do
        // prazo máximo de um CC (10 anos; 15 de margem para leituras estranhas).
        if ($expiry && $expiry->isAfter(today()) && $expiry->isBefore(today()->addYears(15))) {
            $out['validade_cc'] = $expiry->toDateString();
        }

        $nif = PortugueseIds::nif(is_scalar($raw['nif'] ?? null) ? (string) $raw['nif'] : null);
        if ($nif !== null) {
            $out['nif'] = $nif;
        }

        $name = is_string($raw['full_name'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $raw['full_name'])) : '';
        // Pelo menos dois nomes, só letras (com acentos), espaços, hífen e apóstrofo.
        if ($name !== '' && mb_strlen($name) <= 150 && preg_match("/^\p{L}[\p{L}'’\-]*(?: \p{L}[\p{L}'’\-]*)+$/u", $name)) {
            // O CC imprime em maiúsculas; as partículas ficam em minúsculas.
            $titled = mb_convert_case(mb_strtolower($name), MB_CASE_TITLE);
            $out['nome_completo'] = preg_replace_callback('/(?<= )(De|Da|Do|Das|Dos|E)(?= )/u', fn ($m) => mb_strtolower($m[1]), $titled);
        }

        $birth = self::date($raw['birth_date'] ?? null);
        if ($birth && $birth->isBefore(today()->subYears(16)) && $birth->isAfter(today()->subYears(100))) {
            $out['data_nascimento'] = $birth->toDateString();
        }

        return $out;
    }

    /** Uma data em YYYY-MM-DD ou DD MM YYYY (como vem impressa no CC) que exista no calendário. */
    private static function date(mixed $value): ?Carbon
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            [, $y, $mo, $d] = $m;
        } elseif (preg_match('/^(\d{2})[\s.\/\-](\d{2})[\s.\/\-](\d{4})$/', $value, $m)) {
            [, $d, $mo, $y] = $m;
        } else {
            return null;
        }

        return checkdate((int) $mo, (int) $d, (int) $y) ? Carbon::create((int) $y, (int) $mo, (int) $d)->startOfDay() : null;
    }

    /**
     * Frente e verso do CC do formando, como [mime, bytes]: os documentos da
     * candidatura e os do formando (o mesmo tipo pode existir nos dois).
     *
     * @return list<array{string, string}>
     */
    private function images(AcademyTrainee $trainee): array
    {
        $documents = Document::whereIn('document_type', ['cc_frente', 'cc_verso'])
            ->where(function ($q) use ($trainee) {
                $q->where('trainee_id', $trainee->id);
                if ($trainee->candidate_id) {
                    $q->orWhere('candidate_id', $trainee->candidate_id);
                }
            })
            ->orderByDesc('id')
            ->get()
            ->unique('document_type');

        $images = [];
        foreach ($documents as $document) {
            try {
                $bytes = DocumentStorageService::getDecryptedContents($document);
            } catch (Throwable $e) {
                Log::warning('LF-1509 CC reading: a CC document could not be read', ['document_id' => $document->id, 'error' => $e::class]);

                continue;
            }

            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: '';
            if ($mime === 'application/pdf') {
                $bytes = $this->firstPageAsJpeg($bytes);
                $mime = 'image/jpeg';
            }
            if ($bytes === null || $bytes === '' || ! in_array($mime, self::IMAGE_MIMES, true) || strlen($bytes) > self::MAX_IMAGE_BYTES) {
                Log::info('LF-1509 CC reading: a CC document was skipped', ['document_id' => $document->id, 'mime' => $mime]);

                continue;
            }
            $images[] = [$mime, $bytes];
        }

        return $images;
    }

    /** A primeira página de um PDF em JPEG (pdftoppm, o mesmo da FINE), ou null. */
    private function firstPageAsJpeg(string $pdf): ?string
    {
        $dir = sys_get_temp_dir() . '/academy_cc_' . bin2hex(random_bytes(8));
        if (! @mkdir($dir, 0700)) {
            return null;
        }

        try {
            file_put_contents($dir . '/cc.pdf', $pdf);
            $process = new Process([
                (string) config('services.fine.pdftoppm_bin', 'pdftoppm') ?: 'pdftoppm',
                '-scale-to', '1600', '-jpeg', '-singlefile', '-f', '1', '-l', '1', $dir . '/cc.pdf', $dir . '/cc',
            ]);
            // Corre no GET da página do contrato: uma página de CC converte-se em menos de 1 s.
            $process->setTimeout(10);
            $process->run();

            return $process->isSuccessful() && is_file($dir . '/cc.jpg') ? file_get_contents($dir . '/cc.jpg') : null;
        } catch (Throwable) {
            return null;
        } finally {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
És um extrator de dados de um Cartão de Cidadão português (frente e/ou verso).
Devolve APENAS um objeto JSON com estas chaves:
{"document_number": string|null, "expiry_date": string|null, "nif": string|null, "full_name": string|null, "birth_date": string|null}
- document_number: o «N.º do documento» da frente, com os 12 caracteres (ex.: "12345678 9 ZZ4"). Não é o NIF nem o n.º de utente.
- expiry_date: a «Data de validade», em YYYY-MM-DD.
- nif: o «N.º de identificação fiscal» do verso, 9 algarismos.
- full_name: os «Nome(s)» seguidos dos «Apelido(s)», como estão impressos.
- birth_date: a «Data de nascimento», em YYYY-MM-DD.
Se um campo não estiver visível ou não se ler com certeza, devolve null. Nunca adivinhes nem completes caracteres.
Se as imagens não forem de um Cartão de Cidadão português, devolve todos os campos a null.
PROMPT;
    }
}
