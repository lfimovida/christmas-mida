<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Uma fotografia do anúncio de um imóvel.
 *
 * **LF-1421 — as fotografias saíram do disco público.** Até à F3 o ficheiro era
 * escrito em `storage/app/public/houses/{id}/…` e `image_path` guardava o URL
 * `/storage/…` que o servidor web serve sem autenticação nenhuma: qualquer
 * pessoa com o URL via a fotografia de qualquer imóvel, incluindo um imóvel
 * desativado ou um processo que nunca chegou a ser anunciado (confirmado com um
 * 200 anónimo).
 *
 * O que substitui isso **não é uma flag**: é a regra de negócio desta fatia.
 * O ficheiro passa a viver no disco privado e é servido por uma rota
 * (`HouseImageController`) que pergunta `House::isPubliclyAdvertised()` — a
 * mesma função que decide se o imóvel aparece no site público. Anunciado,
 * qualquer um vê; não anunciado, só quem tem acesso ao processo ou à Gestão de
 * Imóveis; mais ninguém, e com 404 para não revelar sequer que existe.
 *
 * Colunas:
 *  - `stored_path` + `disk` — onde os bytes estão mesmo. É isto que conta.
 *  - `image_path` — herança. Nas linhas antigas era o URL `/storage/…`; nas
 *    fotografias de demonstração semeadas pelo HousesSeeder é um caminho
 *    estático do repositório (`img/house/house-1.png`), que não é ficheiro de
 *    cliente nenhum e fica onde está. Quem lê o URL usa `->url`, nunca a
 *    coluna.
 */
class HouseImage extends Model
{
    use HasFactory;

    protected $fillable = ['house_id', 'image_path', 'stored_path', 'disk', 'order'];

    /** O disco onde uma fotografia nova é escrita. */
    public const DISK = 'private';

    /**
     * O que sai para o browser. Sempre o URL da rota controlada quando há
     * ficheiro guardado; o caminho estático apenas para as imagens de
     * demonstração que vêm no repositório.
     */
    protected $appends = ['url'];

    public function house(): BelongsTo
    {
        return $this->belongsTo(House::class);
    }

    public function getUrlAttribute(): ?string
    {
        if ($this->stored_path) {
            return route('house-images.show', ['id' => $this->id]);
        }

        return $this->image_path;
    }

    /** O disco que tem mesmo o ficheiro, ou null quando nenhum tem. */
    public function resolveDisk(): ?string
    {
        if (! $this->stored_path) {
            return null;
        }

        foreach (array_unique([$this->disk ?: self::DISK, self::DISK, 'public']) as $disk) {
            if (Storage::disk($disk)->exists($this->stored_path)) {
                return $disk;
            }
        }

        return null;
    }

    /** Caminho absoluto do ficheiro, ou null. */
    public function absolutePath(): ?string
    {
        $disk = $this->resolveDisk();

        return $disk ? Storage::disk($disk)->path($this->stored_path) : null;
    }

    /**
     * Guarda uma fotografia nova para um imóvel. **O único sítio** que escreve
     * ficheiros de fotografias — Gestão de Imóveis e o marketing do processo
     * chamam os dois este método, para não haver duas convenções de disco.
     */
    public static function storeFor(House $house, UploadedFile $file, int $order): self
    {
        $path = $file->store('houses/' . $house->id, self::DISK);

        if ($path === false) {
            throw new \RuntimeException('Não foi possível guardar a fotografia do imóvel.');
        }

        @chmod(Storage::disk(self::DISK)->path($path), 0600);

        // A fotografia é servida a qualquer visitante do site: o EXIF de um
        // telemóvel traz a posição GPS da casa, que é a morada.
        if (! \App\Support\ImageMetadataStripper::strip(Storage::disk(self::DISK)->path($path))) {
            \Illuminate\Support\Facades\Log::warning('Fotografia de imóvel guardada SEM limpar os metadados (EXIF/GPS): Imagick ausente, formato não suportado ou leitura falhada.', [
                'house_id' => $house->id,
                'extension' => $file->getClientOriginalExtension(),
            ]);
        }

        return self::create([
            'house_id' => $house->id,
            'image_path' => null,
            'stored_path' => $path,
            'disk' => self::DISK,
            'order' => $order,
        ]);
    }

    // ------------------------------------------------ LF-1421: auditoria

    /**
     * O caminho relativo de armazenamento que um `image_path` herdado nomeia,
     * ou null quando não nomeia ficheiro nenhum no nosso disco.
     *
     * **Duas formas, não uma.** `Storage::url()` devolve `/storage/…` quando o
     * disco por omissão é outro, mas devolve um **URL absoluto**
     * (`https://host/storage/…`) quando o disco por omissão é o `public` — que
     * é configuração perfeitamente normal. A primeira versão da migração
     * procurava só `LIKE '/storage/%'`, e uma linha na forma absoluta ficava
     * **em silêncio** com o ficheiro no disco público e o URL a apontar para
     * lá: a fuga sobrevivia à correcção sem uma linha de log.
     *
     * Caminhos estáticos do repositório (`img/house/house-1.png`) devolvem
     * null: não são ficheiros nossos em disco, são imagens versionadas.
     */
    public static function relativePathFromLegacy(?string $imagePath): ?string
    {
        if (! $imagePath) {
            return null;
        }

        $marker = '/storage/';
        $at = strpos($imagePath, $marker);

        if ($at === false) {
            return null;
        }

        $relative = ltrim(substr($imagePath, $at + strlen($marker)), '/');

        return $relative !== '' ? $relative : null;
    }

    /**
     * A migração mediu-se a si própria? — a ÚNICA definição de «está feito».
     *
     * A migração da LF-1421 é uma correcção de privacidade, e uma correcção de
     * privacidade que não consegue dizer o que **falhou** é como não a ter: a
     * primeira versão só registava o que tinha tentado mover, por isso uma
     * linha que nem chegasse a ser escolhida não aparecia em lado nenhum.
     *
     * Chamada no fim do `up()` (que escreve o resultado no log) e pelo comando
     * `imoveis:auditar-fotografias`, que se pode correr depois de um deploy.
     *
     * @return array{rows_left: int, files_left: int, clean: bool, examples: array<int, string>}
     */
    public static function publicDiskAudit(): array
    {
        $rowsLeft = [];

        self::query()
            ->whereNull('stored_path')
            ->whereNotNull('image_path')
            ->orderBy('id')
            ->chunk(500, function ($rows) use (&$rowsLeft) {
                foreach ($rows as $row) {
                    if (self::relativePathFromLegacy($row->image_path) !== null) {
                        $rowsLeft[] = $row->id . ' => ' . $row->image_path;
                    }
                }
            });

        // Ficheiros que ficaram para trás no disco público, mesmo que a linha
        // já aponte para o privado (um `delete()` falhado não levanta excepção).
        $filesLeft = Storage::disk('public')->exists('houses')
            ? Storage::disk('public')->allFiles('houses')
            : [];

        return [
            'rows_left' => count($rowsLeft),
            'files_left' => count($filesLeft),
            'clean' => $rowsLeft === [] && $filesLeft === [],
            'examples' => array_slice(array_merge($rowsLeft, $filesLeft), 0, 20),
        ];
    }

    /** Apaga o ficheiro (onde quer que esteja) e a linha. */
    public function deleteWithFile(): void
    {
        if ($this->stored_path && ($disk = $this->resolveDisk())) {
            Storage::disk($disk)->delete($this->stored_path);
        }

        $this->delete();
    }
}
