<?php

namespace App\Support;

use InvalidArgumentException;

class MidaGlb
{
    /** Teto do chunk JSON (os GLB atuais da Mida têm 146 KB e 279 KB). */
    public const MAX_JSON_BYTES = 4 * 1024 * 1024;

    public const WARNING_NO_ANIMATIONS = 'Sem animações: a Mida fica parada.';

    public const WARNING_NO_SKIN = 'Sem esqueleto (skin): o corpo não se pode animar.';

    public const WARNING_NO_MOUTH = 'Sem morph de boca: sem lip-sync.';

    /**
     * Image types the viewer can decode (drei's useGLTF, no KTX2 transcoder configured).
     * KTX2 later = configure the transcoder in the viewer, then add 'image/ktx2' here and
     * 'KHR_texture_basisu' to TEXTURE_SOURCE_EXTENSIONS.
     */
    public const SUPPORTED_IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp'];

    /** Texture extensions whose `source` the viewer loads instead of the core `source`. */
    public const TEXTURE_SOURCE_EXTENSIONS = ['EXT_texture_webp'];

    /**
     * Throws only for a file that is truly broken (not a GLB, unparseable,
     * too big, external resources, no mesh): the viewer cannot show it.
     *
     * What the full Mida needs but a static model lacks is returned as
     * warnings, and the release is accepted (André 02/11: the artist's first
     * combined GLBs are static meshes; they go in now, and the backoffice says
     * what is missing). The viewer copes: no clips = rest pose with a subtle
     * procedural idle; no mouth morph = no lip-sync.
     *
     * $slot: 'bust' (head clips idle/speaking), 'full' (body clips stand/talk)
     * or 'model', one combined GLB with the whole character that serves both
     * views with the body clips (CLIP_FOR_STATE.full in the viewer).
     *
     * @return list<string> warnings, in pt-PT, for the backoffice
     */
    public static function validate(string $path, string $slot): array
    {
        $json = self::validateStructure($path);
        $warnings = [];

        $clips = array_filter(array_column($json['animations'] ?? [], 'name'), 'is_string');
        $required = $slot === 'bust' ? ['idle', 'speaking'] : ['stand', 'talk']; // 'full' and 'model'
        if (! $clips) {
            $warnings[] = self::WARNING_NO_ANIMATIONS;
        } elseif ($missing = array_values(array_diff($required, $clips))) {
            $warnings[] = 'Faltam as animações '.implode(', ', $missing).': nesses estados a Mida usa outra animação.';
        }

        if (empty($json['skins'])) {
            $warnings[] = self::WARNING_NO_SKIN;
        }

        $morphs = [];
        foreach ($json['meshes'] as $mesh) {
            if (! is_array($mesh) || ! is_array($mesh['extras']['targetNames'] ?? null)) {
                continue;
            }
            $morphs = array_merge($morphs, array_filter($mesh['extras']['targetNames'], 'is_string'));
        }
        if (! array_intersect(['viseme_aa', 'aa_02', 'aa_ah_ax_01', 'jawOpen'], $morphs)) {
            $warnings[] = self::WARNING_NO_MOUTH;
        }

        return $warnings;
    }

    public static function validateEnvironment(string $path): void
    {
        $json = self::validateStructure($path);
        $scene = $json['scene'] ?? 0;
        $roots = is_int($scene) ? ($json['scenes'][$scene]['nodes'] ?? null) : null;
        if (! is_array($roots) || ! $roots) {
            throw new InvalidArgumentException('O GLB do ambiente não contém uma cena utilizável.');
        }
        $pending = $roots;
        $visited = [];
        $hasMesh = false;
        while ($pending) {
            $index = array_pop($pending);
            if (! is_int($index) || ! isset($json['nodes'][$index]) || ! is_array($json['nodes'][$index])) {
                throw new InvalidArgumentException('O GLB do ambiente contém um node inválido.');
            }
            if (isset($visited[$index])) {
                continue;
            }
            $visited[$index] = true;
            $node = $json['nodes'][$index];
            if (isset($node['mesh'])) {
                $mesh = is_int($node['mesh']) ? ($json['meshes'][$node['mesh']] ?? null) : null;
                if (! is_array($mesh) || ! is_array($mesh['primitives'] ?? null) || ! $mesh['primitives']) {
                    throw new InvalidArgumentException('O GLB do ambiente contém uma mesh inválida.');
                }
                $hasMesh = true;
            }
            if (isset($node['children']) && ! is_array($node['children'])) {
                throw new InvalidArgumentException('O GLB do ambiente contém nodes inválidos.');
            }
            array_push($pending, ...($node['children'] ?? []));
        }
        if (! $hasMesh) {
            throw new InvalidArgumentException('O GLB do ambiente não contém geometria visível.');
        }
    }

    private static function validateStructure(string $path): array
    {
        $size = filesize($path);
        $stream = fopen($path, 'rb');
        if (! $stream || $size < 28) {
            throw new InvalidArgumentException('O ficheiro GLB está incompleto.');
        }

        try {
            $header = fread($stream, 20);
            if (strlen($header) !== 20 || substr($header, 0, 4) !== 'glTF') {
                throw new InvalidArgumentException('O ficheiro não é um GLB válido.');
            }
            $version = unpack('V', substr($header, 4, 4))[1];
            $length = unpack('V', substr($header, 8, 4))[1];
            $jsonLength = unpack('V', substr($header, 12, 4))[1];
            if ($version !== 2 || $length !== $size || $jsonLength < 2 || $jsonLength > $size - 28 || $jsonLength % 4 !== 0 || substr($header, 16, 4) !== 'JSON') {
                throw new InvalidArgumentException('O GLB tem versão ou estrutura inválida.');
            }
            // O JSON de um modelo real tem centenas de KB; sem teto, um chunk de
            // vários MB feito de arrays vazios esgota a memória no json_decode
            // (erro fatal, o worker morre) antes de qualquer validação.
            if ($jsonLength > self::MAX_JSON_BYTES) {
                throw new InvalidArgumentException('O JSON interno do GLB é demasiado grande.');
            }
            $json = json_decode(fread($stream, $jsonLength), true, 64);
            if (! is_array($json) || ! is_array($json['asset'] ?? null) || ($json['asset']['version'] ?? null) !== '2.0') {
                throw new InvalidArgumentException('O JSON interno do GLB é inválido.');
            }
            foreach (['scenes', 'nodes', 'meshes', 'buffers'] as $key) {
                if (! isset($json[$key]) || ! is_array($json[$key]) || ! array_is_list($json[$key])) {
                    throw new InvalidArgumentException('O GLB não contém uma cena 3D utilizável.');
                }
            }
            if (isset($json['images']) && ! is_array($json['images'])) {
                throw new InvalidArgumentException('As imagens do GLB são inválidas.');
            }
            $binHeader = fread($stream, 8);
            if (strlen($binHeader) !== 8 || substr($binHeader, 4, 4) !== "BIN\0") {
                throw new InvalidArgumentException('O GLB não contém dados binários válidos.');
            }
            $binLength = unpack('V', substr($binHeader, 0, 4))[1];
            if ($binLength % 4 !== 0 || 28 + $jsonLength + $binLength !== $size
                || count($json['buffers']) !== 1
                || ! is_array($json['buffers'][0])
                || ! is_int($json['buffers'][0]['byteLength'] ?? null)
                || $json['buffers'][0]['byteLength'] < 0
                || $json['buffers'][0]['byteLength'] > $binLength) {
                throw new InvalidArgumentException('O comprimento dos dados GLB é inválido.');
            }
        } finally {
            fclose($stream);
        }

        if (empty($json['scenes']) || empty($json['nodes']) || empty($json['meshes']) || empty($json['buffers'])) {
            throw new InvalidArgumentException('O GLB não contém uma cena 3D utilizável.');
        }
        $hasUri = false;
        array_walk_recursive($json, function ($value, $key) use (&$hasUri) {
            if ($key === 'uri') {
                $hasUri = true;
            }
        });
        if ($hasUri) {
            throw new InvalidArgumentException('O GLB não pode referenciar recursos externos.');
        }

        self::validateSemantics($json);

        return $json;
    }

    private static function validateSemantics(array $json): void
    {
        $buffers = $json['buffers'];
        $bufferViews = $json['bufferViews'] ?? [];
        $accessors = $json['accessors'] ?? [];
        if (! is_array($bufferViews) || ! array_is_list($bufferViews) || ! is_array($accessors) || ! array_is_list($accessors)) {
            throw new InvalidArgumentException('Os dados binários do GLB são inválidos.');
        }
        foreach ($bufferViews as $index => $view) {
            if (! is_array($view) || ! self::validIndex($view['buffer'] ?? null, count($buffers))
                || ! is_array($buffers[$view['buffer']] ?? null)
                || ! self::nonNegativeInt($buffers[$view['buffer']]['byteLength'] ?? null)) {
                throw new InvalidArgumentException('O GLB contém um bufferView inválido.');
            }
            $offset = $view['byteOffset'] ?? 0;
            $length = $view['byteLength'] ?? null;
            if (! self::nonNegativeInt($offset) || ! self::positiveInt($length)
                || $offset + $length > $buffers[$view['buffer']]['byteLength']) {
                throw new InvalidArgumentException('Os limites de um bufferView são inválidos.');
            }
        }
        foreach ($accessors as $index => $accessor) {
            if (! is_array($accessor) || ! self::nonNegativeInt($accessor['count'] ?? null)
                || ! isset($accessor['componentType'], $accessor['type'])
                || ! in_array($accessor['type'], ['SCALAR', 'VEC2', 'VEC3', 'VEC4', 'MAT2', 'MAT3', 'MAT4'], true)) {
                throw new InvalidArgumentException('O GLB contém um accessor inválido.');
            }
            if (! in_array($accessor['componentType'], [5120, 5121, 5122, 5123, 5125, 5126], true)) {
                throw new InvalidArgumentException('O GLB contém um componentType inválido.');
            }
            if (! self::nonNegativeInt($accessor['byteOffset'] ?? 0)) {
                throw new InvalidArgumentException('Os limites de um accessor são inválidos.');
            }
            if (! array_key_exists('bufferView', $accessor)) {
                continue;
            }
            if (! self::validIndex($accessor['bufferView'], count($bufferViews))) {
                throw new InvalidArgumentException('O accessor referencia um bufferView inválido.');
            }
            $view = $bufferViews[$accessor['bufferView']];
            $componentSize = in_array($accessor['componentType'], [5120, 5121], true) ? 1 : (in_array($accessor['componentType'], [5122, 5123], true) ? 2 : 4);
            $components = ['SCALAR' => 1, 'VEC2' => 2, 'VEC3' => 3, 'VEC4' => 4, 'MAT2' => 4, 'MAT3' => 9, 'MAT4' => 16][$accessor['type']];
            $elementSize = $componentSize * $components;
            $lastElementSize = $elementSize;
            if (in_array($accessor['type'], ['MAT2', 'MAT3'], true) && $componentSize < 4) {
                $column = $componentSize * (int) sqrt($components);
                $elementSize = (int) ceil($column / 4) * 4 * (int) sqrt($components);
                // glTF 2.0 permits omitted trailing padding after the last matrix column.
                $lastElementSize = $elementSize - (4 - $column % 4) % 4;
            }
            $stride = $view['byteStride'] ?? $elementSize;
            if (! self::positiveInt($stride)) {
                throw new InvalidArgumentException('Os limites de um accessor são inválidos.');
            }
            $offset = ($view['byteOffset'] ?? 0) + ($accessor['byteOffset'] ?? 0);
            $span = $accessor['count'] === 0 ? 0 : $stride * ($accessor['count'] - 1) + $lastElementSize;
            if (! self::nonNegativeInt($accessor['byteOffset'] ?? 0) || $stride < $elementSize
                || $offset + $span > ($view['byteOffset'] ?? 0) + $view['byteLength']) {
                throw new InvalidArgumentException('Os limites de um accessor são inválidos.');
            }
        }

        $animations = $json['animations'] ?? [];
        if (! is_array($animations) || ! array_is_list($animations)) {
            throw new InvalidArgumentException('As animações do GLB são inválidas.');
        }
        foreach ($animations as $animation) {
            if (! is_array($animation) || ! is_array($animation['samplers'] ?? null) || ! array_is_list($animation['samplers'])
                || ! is_array($animation['channels'] ?? null) || ! array_is_list($animation['channels'])) {
                throw new InvalidArgumentException('As animações do GLB são inválidas.');
            }
            foreach ($animation['samplers'] as $sampler) {
                if (! is_array($sampler)) {
                    throw new InvalidArgumentException('A animação contém um sampler inválido.');
                }
                if (! self::validIndex($sampler['input'] ?? null, count($accessors)) || ! self::validIndex($sampler['output'] ?? null, count($accessors))) {
                    throw new InvalidArgumentException('A animação referencia um accessor inválido.');
                }
            }
            foreach ($animation['channels'] as $channel) {
                if (! is_array($channel)) {
                    throw new InvalidArgumentException('A animação contém um channel inválido.');
                }
                if (! self::validIndex($channel['sampler'] ?? null, count($animation['samplers'] ?? []))) {
                    throw new InvalidArgumentException('A animação referencia um sampler inválido.');
                }
                if (! is_array($channel['target'] ?? null)) {
                    throw new InvalidArgumentException('A animação contém um target inválido.');
                }
                if (array_key_exists('node', $channel['target']) && ! self::validIndex($channel['target']['node'], count($json['nodes']))) {
                    throw new InvalidArgumentException('A animação referencia um node inválido.');
                }
            }
        }
        self::validateNodeGraph($json['nodes']);
        foreach ($json['meshes'] as $mesh) {
            if (! is_array($mesh)) {
                throw new InvalidArgumentException('O GLB contém uma mesh inválida.');
            }
            if (! is_array($mesh['primitives'] ?? null) || ! array_is_list($mesh['primitives'])) {
                throw new InvalidArgumentException('O GLB contém primitives inválidas.');
            }
            foreach ($mesh['primitives'] as $primitive) {
                if (! is_array($primitive)) {
                    throw new InvalidArgumentException('O GLB contém uma primitive inválida.');
                }
                $targets = $primitive['targets'] ?? [];
                if (! is_array($targets) || ! array_is_list($targets)) {
                    throw new InvalidArgumentException('O GLB contém morph targets inválidos.');
                }
                foreach ($targets as $target) {
                    if (! is_array($target)) {
                        throw new InvalidArgumentException('O GLB contém um morph target inválido.');
                    }
                    foreach ($target as $accessorIndex) {
                        if (! self::validIndex($accessorIndex, count($accessors))) {
                            throw new InvalidArgumentException('Um morph target referencia um accessor inválido.');
                        }
                    }
                }
                if (array_key_exists('material', $primitive) && ! self::validIndex($primitive['material'], count($json['materials'] ?? []))) {
                    throw new InvalidArgumentException('Uma mesh do GLB referencia um material inexistente.');
                }
            }
        }
        self::validateTextures($json, count($bufferViews));
    }

    /**
     * Every texture a material uses must resolve to an embedded PNG/JPEG/WebP image: GLTFLoader
     * loads textures per material and throws on a dangling one, so the viewer shows the static
     * portrait. Textures no material uses are never loaded and are left alone.
     */
    private static function validateTextures(array $json, int $bufferViewCount): void
    {
        $materials = $json['materials'] ?? [];
        $textures = $json['textures'] ?? [];
        $images = $json['images'] ?? [];
        $samplers = $json['samplers'] ?? [];
        if (! is_array($materials) || ! array_is_list($materials) || ! is_array($textures) || ! array_is_list($textures)
            || ! is_array($images) || ! array_is_list($images) || ! is_array($samplers) || ! array_is_list($samplers)) {
            throw new InvalidArgumentException('As texturas do GLB são inválidas.');
        }

        foreach ($materials as $materialIndex => $material) {
            if (! is_array($material)) {
                throw new InvalidArgumentException('O GLB contém um material inválido.');
            }
            $name = is_string($material['name'] ?? null) ? '«'.mb_substr($material['name'], 0, 80).'»' : "#{$materialIndex}";
            foreach (self::textureIndices($material) as $textureIndex) {
                if (! self::validIndex($textureIndex, count($textures)) || ! is_array($textures[$textureIndex])) {
                    throw new InvalidArgumentException("O material {$name} usa uma textura inexistente. Volte a exportar o GLB.");
                }
                $texture = $textures[$textureIndex];
                if (array_key_exists('sampler', $texture) && ! self::validIndex($texture['sampler'], count($samplers))) {
                    throw new InvalidArgumentException("O material {$name} usa uma textura com um sampler inexistente.");
                }
                $sources = [];
                if (array_key_exists('source', $texture)) {
                    $sources[] = $texture['source'];
                }
                foreach (self::TEXTURE_SOURCE_EXTENSIONS as $extension) {
                    if (is_array($texture['extensions'] ?? null) && is_array($texture['extensions'][$extension] ?? null)) {
                        $sources[] = $texture['extensions'][$extension]['source'] ?? null;
                    }
                }
                if (! $sources) {
                    throw new InvalidArgumentException("O material {$name} usa uma textura sem imagem (textura {$textureIndex}). Volte a exportar o GLB com as imagens incluídas.");
                }
                foreach ($sources as $imageIndex) {
                    if (! self::validIndex($imageIndex, count($images))) {
                        throw new InvalidArgumentException("O material {$name} usa uma imagem inexistente (textura {$textureIndex}). Volte a exportar o GLB.");
                    }
                    $image = $images[$imageIndex];
                    if (! is_array($image) || ! self::validIndex($image['bufferView'] ?? null, $bufferViewCount)) {
                        throw new InvalidArgumentException('Uma imagem do GLB é inválida: não está incluída no ficheiro.');
                    }
                    if (! in_array($image['mimeType'] ?? null, self::SUPPORTED_IMAGE_TYPES, true)) {
                        throw new InvalidArgumentException('Uma imagem do GLB tem um formato não suportado: use PNG, JPEG ou WebP.');
                    }
                }
            }
        }
    }

    /**
     * The texture indices of a material: any `…Texture` textureInfo, in the core material or in
     * its extensions (KHR_materials_sheen, _specular, _clearcoat, …).
     *
     * @return list<mixed>
     */
    private static function textureIndices(array $node): array
    {
        $indices = [];
        foreach ($node as $key => $value) {
            if (! is_array($value)) {
                continue;
            }
            if (is_string($key) && str_ends_with($key, 'Texture')) {
                $indices[] = $value['index'] ?? null;
            } else {
                array_push($indices, ...self::textureIndices($value));
            }
        }

        return $indices;
    }

    private static function validateNodeGraph(array $nodes): void
    {
        $state = [];
        foreach (array_keys($nodes) as $root) {
            $stack = [[$root, false]];
            while ($stack) {
                [$index, $leaving] = array_pop($stack);
                if (! self::validIndex($index, count($nodes))) {
                    throw new InvalidArgumentException('O GLB contém um node inválido.');
                }
                if ($leaving) {
                    $state[$index] = 2;

                    continue;
                }
                if (($state[$index] ?? 0) === 1) {
                    throw new InvalidArgumentException('O GLB contém um ciclo de nodes.');
                }
                if (($state[$index] ?? 0) === 2) {
                    continue;
                }
                if (! is_array($nodes[$index])) {
                    throw new InvalidArgumentException('O GLB contém um node inválido.');
                }
                if (! is_array($nodes[$index]['children'] ?? []) || ! array_is_list($nodes[$index]['children'] ?? [])) {
                    throw new InvalidArgumentException('O GLB contém children inválidos.');
                }
                $state[$index] = 1;
                $stack[] = [$index, true];
                foreach ($nodes[$index]['children'] ?? [] as $child) {
                    if (! self::validIndex($child, count($nodes))) {
                        throw new InvalidArgumentException('O GLB contém um node filho inválido.');
                    }
                    $stack[] = [$child, false];
                }
            }
        }
    }

    private static function validIndex(mixed $index, int $count): bool
    {
        return is_int($index) && $index >= 0 && $index < $count;
    }

    private static function nonNegativeInt(mixed $value): bool
    {
        return is_int($value) && $value >= 0;
    }

    private static function positiveInt(mixed $value): bool
    {
        return is_int($value) && $value > 0;
    }
}
