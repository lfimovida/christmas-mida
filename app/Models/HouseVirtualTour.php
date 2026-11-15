<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Uma visita virtual de um imóvel — LF-1554.
 *
 * Três tipos, e só dois aceites hoje:
 *  - `panorama` — divisões com imagens equirretangulares 360° carregadas por
 *    nós e mostradas no Pannellum da página pública (sem CDN).
 *  - `external` — um link para uma visita alojada fora (Kuula, Matterport,
 *    CloudPano). Só esses domínios: o link é embebido num iframe da página
 *    pública, e um iframe para um domínio qualquer era pôr na nossa página o
 *    conteúdo de quem quer que escrevesse o URL.
 *  - `model_3d` — reservado para o 3D da LF-1555. Existe para o ecrã o poder
 *    mostrar como «Brevemente»; o servidor recusa criá-lo.
 *
 * Visível ao público exactamente quando o imóvel está anunciado
 * (House::isPubliclyAdvertised, a regra das fotografias) E a visita está
 * publicada. Ver HouseVirtualTourMediaController.
 */
class HouseVirtualTour extends Model
{
    public const TYPE_PANORAMA = 'panorama';
    public const TYPE_EXTERNAL = 'external';
    public const TYPE_MODEL_3D = 'model_3d';

    /** Os tipos que se podem criar hoje. */
    public const ACCEPTED_TYPES = [self::TYPE_PANORAMA, self::TYPE_EXTERNAL];

    public const TYPE_LABELS = [
        self::TYPE_PANORAMA => 'Panorama 360°',
        self::TYPE_EXTERNAL => 'Link externo',
        self::TYPE_MODEL_3D => 'Modelo 3D',
    ];

    /**
     * Domínios das visitas externas. Aceita o domínio e os subdomínios
     * (my.matterport.com, app.cloudpano.com); mais nenhum.
     */
    public const EXTERNAL_HOSTS = ['kuula.co', 'matterport.com', 'cloudpano.com'];

    protected $fillable = [
        'house_id', 'name', 'type', 'external_url', 'cover_path', 'disk',
        'is_published', 'order', 'created_by',
    ];

    protected $casts = [
        'is_published' => 'boolean',
        'order' => 'integer',
    ];

    public function house(): BelongsTo
    {
        return $this->belongsTo(House::class);
    }

    public function scenes(): HasMany
    {
        return $this->hasMany(HouseVirtualTourScene::class)->orderBy('order')->orderBy('id');
    }

    /**
     * O link é https e de um dos EXTERNAL_HOSTS? Lido do host que o
     * `parse_url` devolve, não do texto: `https://kuula.co@exemplo.com/` tem
     * o host `exemplo.com`, e `https://kuula.co.exemplo.com/` também não é
     * da Kuula.
     */
    public static function isAllowedExternalUrl(?string $url): bool
    {
        return self::normaliseExternalUrl($url) !== null;
    }

    /**
     * O link reescrito a partir das partes que o `parse_url` leu, ou null
     * quando não é aceite.
     *
     * Revisão do PR #791: o `parse_url` e o browser não lêem os URLs da mesma
     * maneira. `https://evil.com\.kuula.co/x` tem para o PHP o host
     * `evil.com\.kuula.co` (acaba em `.kuula.co`) e para o browser o host
     * `evil.com` (o `\` é uma `/`). O mesmo com `;`, `%2f`, tabs e espaços.
     * Por isso: nada de `\`, espaços nem caracteres de controlo em lado
     * nenhum do URL; o host só com letras, dígitos, pontos e hífenes; e o que
     * se guarda e embebe é o URL reconstruído das partes, não o texto escrito.
     */
    public static function normaliseExternalUrl(?string $url): ?string
    {
        if (! is_string($url) || $url === '' || strlen($url) > 500) {
            return null;
        }

        if (preg_match('/[\\\\\s\x00-\x1f\x7f]/u', $url)) {
            return null;
        }

        $parts = parse_url($url);

        if (! is_array($parts)
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host'])) {
            return null;
        }

        // Userinfo (`https://kuula.co@exemplo.com/`, `https://x@kuula.co/`)
        // e portas não têm uso numa visita: recusados à partida.
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        $host = strtolower($parts['host']);

        if (! preg_match('/^[a-z0-9.-]+$/', $host) || str_contains($host, '..')) {
            return null;
        }

        $allowed = false;
        foreach (self::EXTERNAL_HOSTS as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                $allowed = true;
                break;
            }
        }

        if (! $allowed) {
            return null;
        }

        return 'https://' . $host
            . ($parts['path'] ?? '/')
            . (isset($parts['query']) ? '?' . $parts['query'] : '')
            . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
    }

    /**
     * A visita tem o que mostrar? Um panorama sem divisões ou um link fora da
     * lista não sai para a página pública, mesmo publicado.
     */
    public function hasContent(): bool
    {
        return match ($this->type) {
            self::TYPE_PANORAMA => $this->relationLoaded('scenes')
                ? $this->scenes->isNotEmpty()
                : $this->scenes()->exists(),
            self::TYPE_EXTERNAL => self::isAllowedExternalUrl($this->external_url),
            default => false,
        };
    }

    public function coverUrl(): ?string
    {
        if ($this->cover_path) {
            return route('house-virtual-tours.cover', ['id' => $this->id, 'v' => $this->updated_at?->timestamp]);
        }

        $first = $this->relationLoaded('scenes') ? $this->scenes->first() : $this->scenes()->first();

        return $first ? $first->url('thumb') : null;
    }

    /**
     * Apaga os ficheiros (capa e divisões) e a linha.
     *
     * Um `delete()` de disco falhado não levanta excepção, devolve false
     * (regra da casa). Tirar uma visita do ar tem de funcionar sempre, por isso
     * a linha sai na mesma — e o que ficou para trás fica escrito no log com o
     * caminho, em vez de desaparecer em silêncio.
     *
     * @return array<int, string> caminhos que não foi possível apagar
     */
    public function deleteWithFiles(): array
    {
        $left = [];

        foreach ($this->scenes()->get() as $scene) {
            $left = array_merge($left, $scene->deleteWithFiles());
        }

        if ($this->cover_path && ! self::deleteFile($this->disk, $this->cover_path)) {
            $left[] = $this->cover_path;
        }

        $this->delete();

        return $left;
    }

    /** true quando, no fim, o ficheiro já não existe. */
    public static function deleteFile(?string $disk, string $path): bool
    {
        $storage = Storage::disk($disk ?: HouseImage::DISK);

        if (! $storage->exists($path)) {
            return true;
        }

        if ($storage->delete($path) && ! $storage->exists($path)) {
            return true;
        }

        Log::error('Visita virtual: ficheiro não apagado', ['disk' => $disk, 'path' => $path]);

        return false;
    }
}
