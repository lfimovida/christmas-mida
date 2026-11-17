<?php

namespace Tests\Unit\Mida;

use App\Support\MidaGlb;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class MidaGlbTest extends TestCase
{
    public function test_current_models_pass_the_contract(): void
    {
        $this->assertSame([], MidaGlb::validate(__DIR__.'/../../../public/mida/avatar/mida.glb', 'bust'), 'the current bust has everything: no warnings');
        $this->assertSame([], MidaGlb::validate(__DIR__.'/../../../public/mida/avatar/mida-full.glb', 'full'));
    }

    public function test_external_resources_are_rejected(): void
    {
        $path = $this->mutate(fn (&$json) => $json['images'][0]['uri'] = 'https://example.com/texture.webp');
        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('recursos externos');
            MidaGlb::validate($path, 'bust');
        } finally {
            unlink($path);
        }
    }

    /** 02/11: a missing clip is a warning, not a refusal. */
    public function test_missing_required_animation_is_a_warning(): void
    {
        $path = $this->mutate(fn (&$json) => $json['animations'][0]['name'] = 'other');
        try {
            $this->assertSame(['Faltam as animações idle: nesses estados a Mida usa outra animação.'], MidaGlb::validate($path, 'bust'));
        } finally {
            unlink($path);
        }
    }

    public function test_malformed_structure_is_rejected_as_validation_error(): void
    {
        $path = $this->mutate(fn (&$json) => $json['buffers'] = 'broken');
        try {
            $this->expectException(InvalidArgumentException::class);
            MidaGlb::validate($path, 'bust');
        } finally {
            unlink($path);
        }
    }

    public function test_avatar_rejects_malformed_animations_without_server_error(): void
    {
        $path = $this->mutate(fn (&$json) => $json['animations'] = 'broken');
        try {
            $this->expectException(InvalidArgumentException::class);
            MidaGlb::validate($path, 'bust');
        } finally {
            unlink($path);
        }
    }

    public function test_environment_needs_geometry_but_not_avatar_animations_or_morphs(): void
    {
        $path = $this->mutate(function (&$json) {
            unset($json['animations']);
            foreach ($json['meshes'] as &$mesh) {
                unset($mesh['extras']['targetNames']);
            }
        });
        try {
            MidaGlb::validateEnvironment($path);
            $this->addToAssertionCount(1);
            // 02/11: a static avatar is accepted, with what it lacks as warnings.
            $this->assertSame([MidaGlb::WARNING_NO_ANIMATIONS, MidaGlb::WARNING_NO_MOUTH], MidaGlb::validate($path, 'full'));
        } finally {
            unlink($path);
        }
    }

    public function test_environment_rejects_external_resources_and_invalid_scene_nodes(): void
    {
        foreach ([
            fn (&$json) => $json['images'][0]['uri'] = 'https://example.com/office.png',
            fn (&$json) => $json['scenes'][$json['scene'] ?? 0]['nodes'] = [999999],
        ] as $change) {
            $path = $this->mutate($change);
            try {
                try {
                    MidaGlb::validateEnvironment($path);
                    $this->fail('O ambiente inválido foi aceite.');
                } catch (InvalidArgumentException $e) {
                    $this->addToAssertionCount(1);
                }
            } finally {
                unlink($path);
            }
        }
    }

    public function test_semantically_invalid_references_are_rejected(): void
    {
        $mutations = [
            'bufferView buffer' => ['bufferView inválido', fn (&$json) => $json['bufferViews'][0]['buffer'] = 999999],
            'accessor bufferView' => ['accessor referencia', fn (&$json) => $json['accessors'][0]['bufferView'] = 999999],
            'accessor offset bounds' => ['limites de um accessor', fn (&$json) => $json['accessors'][0]['byteOffset'] = PHP_INT_MAX],
            'accessor stride' => ['limites de um accessor', fn (&$json) => $json['bufferViews'][$json['accessors'][0]['bufferView']]['byteStride'] = -1],
            'bufferView bounds' => ['limites de um bufferView', fn (&$json) => $json['bufferViews'][0]['byteLength'] = PHP_INT_MAX],
            'animation sampler accessor' => ['animação referencia um accessor', fn (&$json) => $json['animations'][0]['samplers'][0]['input'] = 999999],
            'animation channel sampler' => ['animação referencia um sampler', fn (&$json) => $json['animations'][0]['channels'][0]['sampler'] = 999999],
            'animation channel node' => ['animação referencia um node', fn (&$json) => $json['animations'][0]['channels'][0]['target']['node'] = 999999],
            'node child' => ['node filho inválido', fn (&$json) => $json['nodes'][0]['children'] = [999999]],
            'node cycle' => ['ciclo de nodes', fn (&$json) => $json['nodes'][0]['children'] = [0]],
            'morph target accessor' => ['morph target referencia', function (&$json) {
                foreach ($json['meshes'] as &$mesh) {
                    foreach ($mesh['primitives'] as &$primitive) {
                        if (! empty($primitive['targets'])) {
                            $primitive['targets'][0]['POSITION'] = 999999;

                            return;
                        }
                    }
                }
                $this->fail('O fixture não contém morph targets para testar.');
            }],
        ];

        foreach ($mutations as $label => [$message, $mutation]) {
            $path = $this->mutate($mutation);
            try {
                MidaGlb::validate($path, 'bust');
                $this->fail("O GLB inválido foi aceite: {$label}.");
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
                $this->addToAssertionCount(1);
            } finally {
                unlink($path);
            }
        }
    }

    /**
     * 16/11, release #4: the artist's WebP export left three base-colour textures with no image
     * (no `source`, no EXT_texture_webp). The upload was accepted and GLTFLoader then threw
     * "reading 'uri'" in the preview, which fell back to the static portrait.
     */
    public function test_texture_and_image_references_used_by_materials_are_validated(): void
    {
        $usedTexture = fn (array $json) => $json['materials'][0]['pbrMetallicRoughness']['baseColorTexture']['index'];
        $mutations = [
            'texture with no image (Indy #4)' => ['sem imagem', function (&$json) use ($usedTexture) {
                $json['textures'][$usedTexture($json)] = ['sampler' => 0];
            }],
            'EXT_texture_webp source out of range' => ['imagem inexistente', function (&$json) use ($usedTexture) {
                $json['textures'][$usedTexture($json)]['extensions']['EXT_texture_webp']['source'] = 999999;
            }],
            'fallback source out of range' => ['imagem inexistente', function (&$json) use ($usedTexture) {
                $json['textures'][$usedTexture($json)]['source'] = 999999;
            }],
            'texture sampler out of range' => ['sampler inexistente', function (&$json) use ($usedTexture) {
                $json['textures'][$usedTexture($json)]['sampler'] = 999999;
            }],
            'material texture index out of range' => ['textura inexistente', fn (&$json) => $json['materials'][0]['pbrMetallicRoughness']['baseColorTexture']['index'] = 999999],
            'extension texture index out of range' => ['textura inexistente', fn (&$json) => $json['materials'][0]['extensions']['KHR_materials_clearcoat']['clearcoatTexture'] = ['index' => 999999]],
            'image bufferView out of range' => ['imagem do GLB é inválida', fn (&$json) => $json['images'][0]['bufferView'] = 999999],
            'image without data' => ['imagem do GLB é inválida', fn (&$json) => $json['images'][0] = ['mimeType' => 'image/webp']],
            'image format the viewer cannot decode' => ['formato', fn (&$json) => $json['images'][0]['mimeType'] = 'image/ktx2'],
            // KTX2 is not supported yet (no transcoder in the viewer): its source is not a fallback.
            'KTX2-only texture (KHR_texture_basisu)' => ['sem imagem', function (&$json) use ($usedTexture) {
                $json['textures'][$usedTexture($json)] = ['sampler' => 0, 'extensions' => ['KHR_texture_basisu' => ['source' => 0]]];
            }],
            'primitive material out of range' => ['material inexistente', fn (&$json) => $json['meshes'][0]['primitives'][0]['material'] = 999999],
            'textures container' => ['texturas do GLB são inválidas', fn (&$json) => $json['textures'] = 'broken'],
        ];

        foreach ($mutations as $label => [$message, $mutation]) {
            $path = $this->mutate($mutation);
            try {
                MidaGlb::validate($path, 'bust');
                $this->fail("O GLB inválido foi aceite: {$label}.");
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString($message, $exception->getMessage(), $label);
            } finally {
                unlink($path);
            }
        }
    }

    public function test_valid_optional_textures_and_png_jpeg_fallbacks_are_accepted(): void
    {
        $variants = [
            // An unused broken texture never reaches GLTFLoader (it loads textures per material).
            'unused texture without image' => fn (&$json) => $json['textures'][] = ['sampler' => 0],
            'material without any texture' => function (&$json) {
                foreach ($json['materials'] as &$material) {
                    unset($material['pbrMetallicRoughness']['baseColorTexture'], $material['normalTexture']);
                }
            },
            'plain PNG/JPEG source, no extension' => function (&$json) {
                $json['images'][0]['mimeType'] = 'image/png';
                $json['images'][1]['mimeType'] = 'image/jpeg';
                foreach ($json['textures'] as &$texture) {
                    $texture = ['sampler' => 0, 'source' => $texture['extensions']['EXT_texture_webp']['source']];
                }
            },
            'WebP with PNG fallback source' => function (&$json) {
                $json['textures'][0]['source'] = 0;
            },
            'texture without sampler' => function (&$json) {
                unset($json['textures'][0]['sampler']);
            },
        ];

        foreach ($variants as $label => $mutation) {
            $path = $this->mutate($mutation);
            try {
                $this->assertSame([], MidaGlb::validate($path, 'bust'), $label);
            } finally {
                unlink($path);
            }
        }
    }

    /**
     * The real files from the artist are not committed (12–37 MB). Run locally with
     * MIDA_GLB_SAMPLES_DIR pointing at a folder with indy-webp.glb (original WebP export),
     * indy-webp-fixed.glb (same, without the three dangling references) and indy-png.glb.
     */
    public function test_artist_sample_files_when_available(): void
    {
        $dir = getenv('MIDA_GLB_SAMPLES_DIR');
        if (! $dir || ! is_file("{$dir}/indy-webp.glb")) {
            $this->markTestSkipped('MIDA_GLB_SAMPLES_DIR não definido: amostras da Indy indisponíveis.');
        }

        try {
            MidaGlb::validate("{$dir}/indy-webp.glb", 'model');
            $this->fail('O GLB WebP original da Indy foi aceite.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('COTTON Absolute Black', $exception->getMessage());
        }
        foreach (['indy-webp-fixed.glb', 'indy-png.glb'] as $file) {
            $warnings = MidaGlb::validate("{$dir}/{$file}", 'model');
            self::assertNotContains(MidaGlb::WARNING_NO_SKIN, $warnings, $file);
        }
    }

    public function test_malformed_semantic_containers_are_rejected_cleanly(): void
    {
        foreach ([
            ['dados binários', fn (&$json) => $json['bufferViews'] = 'broken'],
            ['dados binários', fn (&$json) => $json['bufferViews'] = ['broken' => $json['bufferViews'][0]]],
            ['animações', fn (&$json) => $json['animations'][0]['samplers'] = 'broken'],
            ['children', fn (&$json) => $json['nodes'][0]['children'] = 'broken'],
            ['morph targets', fn (&$json) => $json['meshes'][0]['primitives'][0]['targets'] = 'broken'],
        ] as [$message, $mutation]) {
            $path = $this->mutate($mutation);
            try {
                MidaGlb::validate($path, 'bust');
                $this->fail("O GLB inválido foi aceite: {$message}.");
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            } finally {
                unlink($path);
            }
        }
    }

    public function test_sparse_accessor_without_buffer_view_remains_supported(): void
    {
        $path = $this->mutate(function (&$json) {
            unset($json['accessors'][0]['bufferView']);
            $json['accessors'][0]['sparse'] = [
                'count' => 1,
                'indices' => ['bufferView' => 0, 'componentType' => 5123],
                'values' => ['bufferView' => 0],
            ];
        });
        try {
            MidaGlb::validate($path, 'bust');
            $this->addToAssertionCount(1);
        } finally {
            unlink($path);
        }
    }

    public function test_matrix_bounds_allow_omitted_trailing_column_padding(): void
    {
        foreach ([['MAT2', 5121, 6], ['MAT3', 5121, 11], ['MAT3', 5123, 22]] as [$type, $component, $length]) {
            $path = $this->mutate(function (&$json) use ($type, $component, $length) {
                $view = count($json['bufferViews']);
                $json['bufferViews'][] = ['buffer' => 0, 'byteOffset' => 0, 'byteLength' => $length];
                $json['accessors'][] = ['bufferView' => $view, 'componentType' => $component, 'type' => $type, 'count' => 1];
            });
            try {
                MidaGlb::validate($path, 'bust');
                $this->addToAssertionCount(1);
            } finally {
                unlink($path);
            }
        }
        $path = $this->mutate(function (&$json) {
            $view = count($json['bufferViews']);
            $json['bufferViews'][] = ['buffer' => 0, 'byteLength' => 10];
            $json['accessors'][] = ['bufferView' => $view, 'componentType' => 5121, 'type' => 'MAT3', 'count' => 1];
        });
        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('limites de um accessor');
            MidaGlb::validate($path, 'bust');
        } finally {
            unlink($path);
        }
    }

    public function test_oversized_json_chunk_is_rejected_before_decoding(): void
    {
        // Âncora: o mesmo GLB com um extras abaixo do teto passa.
        $small = $this->mutate(fn (&$json) => $json['extras']['pad'] = str_repeat('a', 1024));
        $big = $this->mutate(fn (&$json) => $json['extras']['pad'] = str_repeat('a', MidaGlb::MAX_JSON_BYTES));
        try {
            MidaGlb::validate($small, 'bust');
            $this->addToAssertionCount(1);
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('demasiado grande');
            MidaGlb::validate($big, 'bust');
        } finally {
            unlink($small);
            unlink($big);
        }
    }

    public function test_mistyped_json_values_are_validation_errors_not_server_errors(): void
    {
        // Como o Laravel em runtime: avisos do PHP (Array to string conversion)
        // passam a exceção — um 500 para quem carrega o ficheiro.
        set_error_handler(fn ($no, $message) => throw new \ErrorException($message, 0, $no));
        try {
            // Âncora: um targetNames com um valor aninhado a mais continua a ter
            // o morph da boca, logo o GLB é aceite (e não rebenta).
            $path = $this->mutate(function (&$json) {
                foreach ($json['meshes'] as &$mesh) {
                    if (is_array($mesh['extras']['targetNames'] ?? null)) {
                        $mesh['extras']['targetNames'][] = ['x'];
                    }
                }
            });
            try {
                MidaGlb::validate($path, 'bust');
                $this->addToAssertionCount(1);
            } finally {
                unlink($path);
            }

            // 02/11: a mistyped clip name is a missing clip, a warning (not a 500, not a refusal).
            $path = $this->mutate(fn (&$json) => $json['animations'][0]['name'] = ['idle']);
            try {
                $this->assertSame(['Faltam as animações idle: nesses estados a Mida usa outra animação.'], MidaGlb::validate($path, 'bust'));
            } finally {
                unlink($path);
            }

            foreach ([
                ['cena utilizável', 'environment', fn (&$json) => $json['scene'] = []],
                ['cena utilizável', 'environment', fn (&$json) => $json['scene'] = 1.5],
            ] as [$message, $kind, $mutation]) {
                $path = $this->mutate($mutation);
                try {
                    $kind === 'environment' ? MidaGlb::validateEnvironment($path) : MidaGlb::validate($path, $kind);
                    $this->fail("O GLB inválido foi aceite: {$message}.");
                } catch (InvalidArgumentException $exception) {
                    self::assertStringContainsString($message, $exception->getMessage());
                } finally {
                    unlink($path);
                }
            }
        } finally {
            restore_error_handler();
        }
    }

    private function mutate(callable $change): string
    {
        $bytes = file_get_contents(__DIR__.'/../../../public/mida/avatar/mida.glb');
        $oldLength = unpack('V', substr($bytes, 12, 4))[1];
        $json = json_decode(substr($bytes, 20, $oldLength), true);
        $change($json);
        $newJson = json_encode($json);
        $newJson = str_pad($newJson, strlen($newJson) + (4 - strlen($newJson) % 4) % 4, ' ');
        $bin = substr($bytes, 20 + $oldLength);
        $rebuilt = substr($bytes, 0, 8).pack('V', 20 + strlen($newJson) + strlen($bin))
            .pack('V', strlen($newJson)).'JSON'.$newJson.$bin;
        $path = tempnam(sys_get_temp_dir(), 'mida-glb-');
        file_put_contents($path, $rebuilt);

        return $path;
    }
}
