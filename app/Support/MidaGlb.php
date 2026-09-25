<?php

namespace App\Support;

use InvalidArgumentException;

class MidaGlb
{
    public static function validate(string $path, string $slot): void
    {
        $json = self::validateStructure($path);
        if (! isset($json['animations']) || ! is_array($json['animations'])) {
            throw new InvalidArgumentException('O GLB não contém animações válidas da MIDA.');
        }

        $clips = array_column($json['animations'], 'name');
        $required = $slot === 'bust' ? ['idle', 'speaking'] : ['stand', 'talk'];
        if (array_diff($required, $clips)) {
            throw new InvalidArgumentException('O GLB não contém as animações essenciais da MIDA: '.implode(', ', $required).'.');
        }

        $morphs = [];
        foreach ($json['meshes'] as $mesh) {
            if (! is_array($mesh) || ! is_array($mesh['extras']['targetNames'] ?? null)) {
                continue;
            }
            $morphs = array_merge($morphs, $mesh['extras']['targetNames'] ?? []);
        }
        if (! array_intersect(['viseme_aa', 'aa_02', 'aa_ah_ax_01', 'jawOpen'], $morphs)) {
            throw new InvalidArgumentException('O GLB não contém um morph target para a boca da MIDA.');
        }
    }

    public static function validateEnvironment(string $path): void
    {
        $json = self::validateStructure($path);
        $roots = $json['scenes'][$json['scene'] ?? 0]['nodes'] ?? null;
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
            $json = json_decode(fread($stream, $jsonLength), true);
            if (! is_array($json) || ! is_array($json['asset'] ?? null) || ($json['asset']['version'] ?? null) !== '2.0') {
                throw new InvalidArgumentException('O JSON interno do GLB é inválido.');
            }
            foreach (['scenes', 'nodes', 'meshes', 'buffers'] as $key) {
                if (! isset($json[$key]) || ! is_array($json[$key])) {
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

        return $json;
    }
}
