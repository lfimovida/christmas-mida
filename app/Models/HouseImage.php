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

        return self::create([
            'house_id' => $house->id,
            'image_path' => null,
            'stored_path' => $path,
            'disk' => self::DISK,
            'order' => $order,
        ]);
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
