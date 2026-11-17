<?php

namespace App\Services\Academy;

use App\Models\AcademyTrainee;
use App\Models\Document;
use App\Services\DocumentStorageService;
use App\Services\CitizenCard\CitizenCardReader as SharedCitizenCardReader;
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
 *
 * LF-1556 — o pedido ao modelo e a validação são os do leitor partilhado
 * (App\Services\CitizenCard\CitizenCardReader, o mesmo da emissão de
 * propostas); aqui ficam só as imagens do formando e os nomes da candidatura.
 */
class CitizenCardReader extends SharedCitizenCardReader
{
    /** Os campos da candidatura que a leitura pode preencher. */
    public const FIELDS = ['numero_cc', 'validade_cc', 'nif', 'nome_completo', 'data_nascimento'];

    /** Os campos do leitor partilhado que se pedem ao modelo (os da candidatura). */
    private const READ_FIELDS = ['citizen_card', 'citizen_card_expiration', 'nif', 'name', 'birth_date'];

    /**
     * Tempo máximo do pedido ao Azure. A leitura corre no GET da página do
     * contrato: mais do que isto e o formando fica a olhar para uma página
     * que não abre (e um worker do Apache fica preso).
     */
    public const REQUEST_TIMEOUT_SECONDS = 20;

    /** Imagens maiores do que isto não se enviam (uma fotografia do CC tem centenas de KB). */
    private const MAX_IMAGE_BYTES = 8 * 1024 * 1024;

    private const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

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
        // Só os campos da candidatura: a Academia não pede ao modelo mais nada.
        return $this->academyFields($this->readImages($this->images($trainee), ['trainee_id' => $trainee->id], self::READ_FIELDS));
    }

    /**
     * Os valores que passam a validação de formato, com os nomes da
     * candidatura. Público para os testes poderem exercitar a validação sem
     * o modelo.
     *
     * @return array<string, string>
     */
    public function validated(array $raw): array
    {
        return $this->academyFields($this->fields($raw));
    }

    /**
     * Os campos do leitor partilhado que a candidatura usa, com os nomes das
     * colunas dela. Um consultor tem pelo menos 16 anos (e menos de 100): uma
     * data de nascimento fora disso é uma leitura errada.
     *
     * @param  array<string, string>  $fields
     * @return array<string, string>
     */
    private function academyFields(array $fields): array
    {
        $out = [];
        foreach (['citizen_card' => 'numero_cc', 'citizen_card_expiration' => 'validade_cc', 'nif' => 'nif', 'name' => 'nome_completo'] as $from => $to) {
            if (isset($fields[$from])) {
                $out[$to] = $fields[$from];
            }
        }
        $birth = isset($fields['birth_date']) ? Carbon::parse($fields['birth_date']) : null;
        if ($birth && $birth->isBefore(today()->subYears(16)) && $birth->isAfter(today()->subYears(100))) {
            $out['data_nascimento'] = $fields['birth_date'];
        }

        // A mesma ordem de antes (numero_cc, validade_cc, nif, nome_completo, data_nascimento).
        return array_intersect_key(array_replace(array_flip(self::FIELDS), $out), $out);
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
}
