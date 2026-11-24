<?php

namespace App\Support;

use InvalidArgumentException;

class MidaGlb
{
    /** Teto do chunk JSON (os GLB atuais da Mida têm 146 KB e 279 KB). */
    public const MAX_JSON_BYTES = 4 * 1024 * 1024;

    /**
     * Teto do que a geometria meshopt ocupa depois de descomprimida no browser
     * (a Mida_v02 da Ingruyd: ~29 MB). Sem teto, um GLB pequeno podia pedir GBs.
     */
    public const MAX_MESHOPT_DECODED_BYTES = 128 * 1024 * 1024;

    public const WARNING_NO_ANIMATIONS = 'Sem animações: a Mida fica parada.';

    public const WARNING_NO_SKIN = 'Sem esqueleto (skin): o corpo não se pode animar.';

    public const WARNING_NO_MOUTH = 'Sem morph de boca: sem lip-sync.';

    public const WARNING_NO_BLINK = 'Sem piscar (blink, ou eyeBlinkLeft + eyeBlinkRight): a Mida não pisca os olhos.';

    /** Same order as MOUTH_OPEN_CANDIDATES in the viewer (glbReport.js): the first one present drives the mouth. */
    public const MOUTH_OPEN_CANDIDATES = ['viseme_aa', 'aa_02', 'aa_ah_ax_01', 'jawOpen'];

    /** Azure Speech emits viseme ids 0..21; the viewer finds each morph by its `_NN` suffix. */
    public const VISEME_COUNT = 22;

    private const SLOT_LABELS = [
        'baseColorTexture' => 'cor base',
        'metallicRoughnessTexture' => 'metal/rugosidade',
        'normalTexture' => 'normal',
        'occlusionTexture' => 'oclusão',
        'emissiveTexture' => 'emissão',
    ];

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
        [$json, $warnings] = self::validateStructure($path);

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

        $morphsByMesh = [];
        foreach ($json['meshes'] as $meshIndex => $mesh) {
            $names = is_array($mesh) && is_array($mesh['extras']['targetNames'] ?? null) ? $mesh['extras']['targetNames'] : [];
            $morphsByMesh[$meshIndex] = array_values(array_filter($names, 'is_string'));
        }
        $morphs = array_values(array_unique(array_merge([], ...array_values($morphsByMesh))));

        // LF-101082: the same lip-sync ladder as the viewer: 22 visemes -> one mouth-open morph -> none.
        $visemes = array_unique(array_filter(array_map([self::class, 'visemeId'], $morphs), fn ($id) => $id !== null));
        $mouthFallback = current(array_intersect(self::MOUTH_OPEN_CANDIDATES, $morphs)) ?: null;
        if (! $visemes) {
            $warnings[] = $mouthFallback
                ? "Sem os 22 visemas da Azure (sufixos _00 a _21): o lip-sync só abre a boca ({$mouthFallback})."
                : self::WARNING_NO_MOUTH;
        } elseif ($missing = array_values(array_diff(range(0, self::VISEME_COUNT - 1), $visemes))) {
            $warnings[] = 'Faltam visemas '.implode(', ', array_map(fn ($id) => sprintf('_%02d', $id), $missing)).': nesses sons a boca não mexe.';
        }

        $hasBlink = in_array('blink', $morphs, true) || (in_array('eyeBlinkLeft', $morphs, true) && in_array('eyeBlinkRight', $morphs, true));
        if (! $hasBlink) {
            $warnings[] = in_array('eyeBlinkLeft', $morphs, true) || in_array('eyeBlinkRight', $morphs, true)
                ? 'Piscar só com um olho: faltam eyeBlinkLeft ou eyeBlinkRight.'
                : self::WARNING_NO_BLINK;
        }

        // Mouth open in the rest pose: a mouth morph with a non-zero default weight (mesh `weights`).
        foreach ($json['meshes'] as $meshIndex => $mesh) {
            $weights = is_array($mesh) && is_array($mesh['weights'] ?? null) ? $mesh['weights'] : [];
            foreach ($morphsByMesh[$meshIndex] as $k => $name) {
                $weight = $weights[$k] ?? 0;
                if (self::isMouthMorph($name) && (is_int($weight) || is_float($weight)) && $weight != 0) {
                    $warnings[] = 'No modelo parado a boca já está aberta: o morph «'.mb_substr($name, 0, 80)."» tem peso {$weight}. Ponha os pesos da boca a 0 antes de exportar.";
                }
            }
        }

        // A clip that animates the mouth morphs fights the lip-sync for the mouth while she speaks.
        foreach ($json['animations'] ?? [] as $animation) {
            foreach ($animation['channels'] as $channel) {
                $mesh = ($channel['target']['path'] ?? null) === 'weights' && isset($channel['target']['node'])
                    ? ($json['nodes'][$channel['target']['node']]['mesh'] ?? null) : null;
                if (is_int($mesh) && array_filter($morphsByMesh[$mesh] ?? [], [self::class, 'isMouthMorph'])) {
                    $name = is_string($animation['name'] ?? null) ? mb_substr($animation['name'], 0, 80) : '(sem nome)';
                    $warnings[] = "A animação «{$name}» mexe na boca (morphs): durante a fala luta com o lip-sync.";
                    break;
                }
            }
        }

        return $warnings;
    }

    /** Viseme id (0..21) of a morph name by its `_NN` suffix, as the viewer resolves them. */
    private static function visemeId(string $name): ?int
    {
        if (! preg_match('/_(\d{2})$/', $name, $m)) {
            return null;
        }
        $id = (int) $m[1];

        return $id < self::VISEME_COUNT ? $id : null;
    }

    private static function isMouthMorph(string $name): bool
    {
        return self::visemeId($name) !== null || in_array($name, self::MOUTH_OPEN_CANDIDATES, true) || preg_match('/^(mouth|jaw)/i', $name) === 1;
    }

    public static function validateEnvironment(string $path): void
    {
        [$json, $textureWarnings] = self::validateStructure($path);
        // The environment stays strict: a missing image is refused (LF-101082 only relaxes the avatar).
        if ($textureWarnings) {
            throw new InvalidArgumentException($textureWarnings[0]);
        }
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

    /** @return array{0: array, 1: list<string>} the JSON and the missing-texture warnings */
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
                || ! is_array($json['buffers'][0] ?? null)
                || ! is_int($json['buffers'][0]['byteLength'] ?? null)
                || $json['buffers'][0]['byteLength'] < 0
                || $json['buffers'][0]['byteLength'] > $binLength) {
                throw new InvalidArgumentException('O comprimento dos dados GLB é inválido.');
            }
            self::validateExtraBuffers($json);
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

        return [$json, self::validateSemantics($json)];
    }

    /** @return list<string> missing-texture warnings */
    private static function validateSemantics(array $json): array
    {
        $buffers = $json['buffers'];
        $bufferViews = $json['bufferViews'] ?? [];
        $accessors = $json['accessors'] ?? [];
        if (! is_array($bufferViews) || ! array_is_list($bufferViews) || ! is_array($accessors) || ! array_is_list($accessors)) {
            throw new InvalidArgumentException('Os dados binários do GLB são inválidos.');
        }
        $meshoptDecoded = 0;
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
            if (self::isMeshoptFallback($buffers[$view['buffer']]) || isset($view['extensions']['EXT_meshopt_compression'])) {
                self::validateMeshoptView($view, $buffers);
                // The viewer allocates every decoded view on its own: overlapping views
                // on one fallback buffer each cost their full byteLength (t44 on #1660).
                $meshoptDecoded += $view['byteLength'];
            }
        }
        if ($meshoptDecoded > self::MAX_MESHOPT_DECODED_BYTES) {
            throw new InvalidArgumentException('A geometria comprimida do GLB é demasiado grande depois de descomprimida.');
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

        return self::validateTextures($json, count($bufferViews));
    }

    /**
     * Every texture a material uses should resolve to an embedded PNG/JPEG/WebP image. GLTFLoader
     * throws on a dangling one, so until LF-101082 the upload refused it (release #4, Indy's WebP
     * export 16/11). The viewer now drops such a texture before loading (glbReport.js) and the
     * material keeps its colour, so a missing image is a WARNING naming material + texture.
     * Still refused: an invalid container, a sampler that does not exist, an image format the
     * viewer cannot decode. Textures no material uses are never loaded and are left alone.
     *
     * @return list<string> warnings
     */
    private static function validateTextures(array $json, int $bufferViewCount): array
    {
        $materials = $json['materials'] ?? [];
        $textures = $json['textures'] ?? [];
        $images = $json['images'] ?? [];
        $samplers = $json['samplers'] ?? [];
        if (! is_array($materials) || ! array_is_list($materials) || ! is_array($textures) || ! array_is_list($textures)
            || ! is_array($images) || ! array_is_list($images) || ! is_array($samplers) || ! array_is_list($samplers)) {
            throw new InvalidArgumentException('As texturas do GLB são inválidas.');
        }

        $warnings = [];
        foreach ($materials as $materialIndex => $material) {
            if (! is_array($material)) {
                throw new InvalidArgumentException('O GLB contém um material inválido.');
            }
            $name = is_string($material['name'] ?? null) && $material['name'] !== '' ? '«'.mb_substr($material['name'], 0, 80).'»' : "#{$materialIndex}";
            foreach (self::textureIndices($material) as [$slot, $textureIndex]) {
                $slotLabel = self::SLOT_LABELS[$slot] ?? $slot;
                $missing = fn (string $what) => "O material {$name} não tem a imagem da {$what} ({$slotLabel}): a Mida carrega com a cor do material. Volte a exportar o GLB com as imagens incluídas.";
                if (! self::validIndex($textureIndex, count($textures)) || ! is_array($textures[$textureIndex])) {
                    $warnings[] = $missing('textura '.(is_int($textureIndex) ? $textureIndex : '?').' (inexistente)');

                    continue;
                }
                $texture = $textures[$textureIndex];
                $textureLabel = is_string($texture['name'] ?? null) && $texture['name'] !== '' ? 'textura «'.mb_substr($texture['name'], 0, 80).'»' : "textura {$textureIndex}";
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
                    // KTX2 (KHR_texture_basisu) is not decoded by the viewer yet: say that, not «missing».
                    $warnings[] = is_array($texture['extensions']['KHR_texture_basisu'] ?? null)
                        ? "O material {$name} usa a {$textureLabel} ({$slotLabel}) só em KTX2, que a Mida ainda não lê: carrega com a cor do material. Exporte as texturas em PNG, JPEG ou WebP."
                        : $missing($textureLabel);

                    continue;
                }
                foreach ($sources as $imageIndex) {
                    if (! self::validIndex($imageIndex, count($images)) || ! is_array($images[$imageIndex])) {
                        $warnings[] = $missing($textureLabel);

                        continue 2;
                    }
                    $image = $images[$imageIndex];
                    if (! self::validIndex($image['bufferView'] ?? null, $bufferViewCount)) {
                        $imageLabel = is_string($image['name'] ?? null) && $image['name'] !== '' ? 'textura «'.mb_substr($image['name'], 0, 80).'»' : $textureLabel;
                        $warnings[] = $missing($imageLabel);

                        continue 2;
                    }
                    if (! in_array($image['mimeType'] ?? null, self::SUPPORTED_IMAGE_TYPES, true)) {
                        throw new InvalidArgumentException('Uma imagem do GLB tem um formato não suportado: use PNG, JPEG ou WebP.');
                    }
                }
            }
        }

        return $warnings;
    }

    /**
     * The texture indices of a material: any `…Texture` textureInfo, in the core material or in
     * its extensions (KHR_materials_sheen, _specular, _clearcoat, …).
     *
     * @return list<array{0: string, 1: mixed}> [slot key, texture index]
     */
    private static function textureIndices(array $node): array
    {
        $indices = [];
        foreach ($node as $key => $value) {
            if (! is_array($value)) {
                continue;
            }
            if (is_string($key) && str_ends_with($key, 'Texture')) {
                $indices[] = [$key, $value['index'] ?? null];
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

    /**
     * Buffer 0 is the GLB's BIN chunk. Any other buffer is accepted only as an
     * EXT_meshopt_compression fallback: it has no bytes in the file, the viewer
     * (drei useGLTF, MeshoptDecoder) decodes the compressed views into it. Its
     * byteLength is what the browser allocates, hence the cap.
     */
    private static function validateExtraBuffers(array $json): void
    {
        $decoded = 0;
        foreach (array_slice($json['buffers'], 1) as $buffer) {
            if (! is_array($buffer) || ! self::isMeshoptFallback($buffer) || ! self::nonNegativeInt($buffer['byteLength'] ?? null)
                || ! in_array('EXT_meshopt_compression', is_array($json['extensionsUsed'] ?? null) ? $json['extensionsUsed'] : [], true)) {
                throw new InvalidArgumentException('O GLB só pode ter os seus próprios dados binários ou geometria comprimida com meshopt.');
            }
            $decoded += $buffer['byteLength'];
        }
        if ($decoded > self::MAX_MESHOPT_DECODED_BYTES) {
            throw new InvalidArgumentException('A geometria comprimida do GLB é demasiado grande depois de descomprimida.');
        }
    }

    private static function isMeshoptFallback(mixed $buffer): bool
    {
        return is_array($buffer) && ($buffer['extensions']['EXT_meshopt_compression']['fallback'] ?? false) === true;
    }

    /**
     * An EXT_meshopt_compression bufferView: its compressed bytes lie inside a real
     * buffer, and they decode to exactly byteStride × count = the view's byteLength.
     * A view on a fallback buffer without the extension would have no data at all.
     */
    private static function validateMeshoptView(array $view, array $buffers): void
    {
        $m = $view['extensions']['EXT_meshopt_compression'] ?? null;
        $fail = fn () => throw new InvalidArgumentException('O GLB contém geometria meshopt inválida.');
        if (! is_array($m) || ! self::validIndex($m['buffer'] ?? null, count($buffers)) || self::isMeshoptFallback($buffers[$m['buffer']])) {
            $fail();
        }
        $offset = $m['byteOffset'] ?? 0;
        $stride = $m['byteStride'] ?? null;
        $count = $m['count'] ?? null;
        $mode = $m['mode'] ?? null;
        if (! self::nonNegativeInt($offset) || ! self::positiveInt($m['byteLength'] ?? null)
            || $offset + $m['byteLength'] > $buffers[$m['buffer']]['byteLength']
            || ! self::positiveInt($stride) || ! self::positiveInt($count) || $stride * $count !== $view['byteLength']
            || ! in_array($m['filter'] ?? 'NONE', ['NONE', 'OCTAHEDRAL', 'QUATERNION', 'EXPONENTIAL'], true)
            || (($m['filter'] ?? 'NONE') !== 'NONE' && $mode !== 'ATTRIBUTES')   // the spec: filters only on attributes
            || match ($mode) {
                'ATTRIBUTES' => $stride % 4 !== 0 || $stride > 256,
                'TRIANGLES' => $count % 3 !== 0 || ! in_array($stride, [2, 4], true),
                'INDICES' => ! in_array($stride, [2, 4], true),
                default => true,
            }) {
            $fail();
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
