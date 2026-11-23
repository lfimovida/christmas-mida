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

    private const MESHOPT = __DIR__.'/../../Fixtures/mida/mida-meshopt.glb';

    /**
     * The current bust through gltf-transform meshopt (3.6 → 1.6 MB): BIN + a meshopt
     * fallback buffer. The viewer (drei useGLTF) decodes it; the contract is unchanged.
     */
    public function test_a_meshopt_compressed_model_passes_like_the_original(): void
    {
        $this->assertSame(MidaGlb::validate(__DIR__.'/../../../public/mida/avatar/mida.glb', 'bust'), MidaGlb::validate(self::MESHOPT, 'bust'));
        MidaGlb::validateEnvironment(self::MESHOPT);
        $this->addToAssertionCount(1);
    }

    public function test_broken_meshopt_structures_are_refused(): void
    {
        $firstMeshopt = function (array $json): int {
            foreach ($json['bufferViews'] as $i => $view) {
                if (isset($view['extensions']['EXT_meshopt_compression'])) {
                    return $i;
                }
            }
            $this->fail('fixture sem bufferView meshopt');
        };
        $cases = [
            'segundo buffer sem ser fallback meshopt' => fn (&$json) => $json['buffers'][1] = ['byteLength' => 16],
            'fallback sem a extensão em extensionsUsed' => fn (&$json) => $json['extensionsUsed'] = array_values(array_diff($json['extensionsUsed'], ['EXT_meshopt_compression'])),
            'fallback que pede GBs ao browser' => fn (&$json) => $json['buffers'][1]['byteLength'] = MidaGlb::MAX_MESHOPT_DECODED_BYTES + 1,
            'bufferView no fallback sem dados meshopt' => function (&$json) use ($firstMeshopt) { unset($json['bufferViews'][$firstMeshopt($json)]['extensions']); },
            'dados comprimidos fora do BIN' => function (&$json) use ($firstMeshopt) { $json['bufferViews'][$firstMeshopt($json)]['extensions']['EXT_meshopt_compression']['byteOffset'] = $json['buffers'][0]['byteLength']; },
            'dados comprimidos apontados ao fallback' => function (&$json) use ($firstMeshopt) { $json['bufferViews'][$firstMeshopt($json)]['extensions']['EXT_meshopt_compression']['buffer'] = 1; },
            'stride × count diferente do bufferView' => function (&$json) use ($firstMeshopt) { $json['bufferViews'][$firstMeshopt($json)]['extensions']['EXT_meshopt_compression']['count'] += 1; },
            'modo desconhecido' => function (&$json) use ($firstMeshopt) { $json['bufferViews'][$firstMeshopt($json)]['extensions']['EXT_meshopt_compression']['mode'] = 'DRACO'; },
            'filtro desconhecido' => function (&$json) use ($firstMeshopt) { $json['bufferViews'][$firstMeshopt($json)]['extensions']['EXT_meshopt_compression']['filter'] = 'ZIP'; },
            'filtro fora de ATTRIBUTES' => function (&$json) {
                foreach ($json['bufferViews'] as &$view) {
                    if (in_array($view['extensions']['EXT_meshopt_compression']['mode'] ?? null, ['TRIANGLES', 'INDICES'], true)) {
                        $view['extensions']['EXT_meshopt_compression']['filter'] = 'OCTAHEDRAL';

                        return;
                    }
                }
                $this->fail('fixture sem índices meshopt');
            },
        ];
        foreach ($cases as $label => $change) {
            $path = $this->mutate($change, self::MESHOPT);
            try {
                MidaGlb::validate($path, 'bust');
                $this->fail("Aceite: {$label}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            } finally {
                unlink($path);
            }
        }
    }

    /** t44 on #1660: the viewer allocates every decoded view on its own, so overlapping views count in full. */
    public function test_overlapping_meshopt_views_count_toward_the_decoded_cap(): void
    {
        $path = $this->mutate(function (&$json) {
            foreach ($json['bufferViews'] as $i => $view) {
                if (isset($view['extensions']['EXT_meshopt_compression'])) {
                    break;
                }
            }
            $whole = $json['buffers'][1]['byteLength'];   // one view spanning the whole fallback buffer
            $view = ['buffer' => 1, 'byteOffset' => 0, 'byteLength' => $whole, 'extensions' => ['EXT_meshopt_compression' => [
                'buffer' => 0, 'byteOffset' => $view['extensions']['EXT_meshopt_compression']['byteOffset'],
                'byteLength' => $view['extensions']['EXT_meshopt_compression']['byteLength'],
                'mode' => 'ATTRIBUTES', 'byteStride' => 4, 'count' => intdiv($whole, 4)]]];
            for ($n = intdiv(MidaGlb::MAX_MESHOPT_DECODED_BYTES, $whole) + 1; $n > 0; $n--) {
                $json['bufferViews'][] = $view;
            }
        }, self::MESHOPT);
        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('demasiado grande depois de descomprimida');
            MidaGlb::validate($path, 'bust');
        } finally {
            unlink($path);
        }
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
            $this->assertSame([MidaGlb::WARNING_NO_ANIMATIONS, MidaGlb::WARNING_NO_MOUTH, MidaGlb::WARNING_NO_BLINK], MidaGlb::validate($path, 'full'));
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
     * (no `source`, no EXT_texture_webp). GLTFLoader then threw "reading 'uri'" in the preview,
     * which fell back to the static portrait. LF-101082: the viewer drops such a texture before
     * loading, so the upload accepts the GLB and WARNS, naming material + texture. The
     * environment stays strict.
     */
    public function test_missing_texture_images_are_warnings_naming_material_and_texture(): void
    {
        $usedTexture = fn (array $json) => $json['materials'][0]['pbrMetallicRoughness']['baseColorTexture']['index'];
        $cases = [
            'texture with no image (Indy #4)' => ['textura ', function (&$json) use ($usedTexture) {
                $json['textures'][$usedTexture($json)] = ['sampler' => 0];
            }],
            'EXT_texture_webp source out of range' => ['textura ', function (&$json) use ($usedTexture) {
                $json['textures'][$usedTexture($json)]['extensions']['EXT_texture_webp']['source'] = 999999;
            }],
            'fallback source out of range' => ['textura ', function (&$json) use ($usedTexture) {
                $json['textures'][$usedTexture($json)]['source'] = 999999;
            }],
            'material texture index out of range' => ['textura 999999 (inexistente)', fn (&$json) => $json['materials'][0]['pbrMetallicRoughness']['baseColorTexture']['index'] = 999999],
            'image bufferView out of range' => ['textura «MidaCollarTex»', fn (&$json) => $json['images'][0]['bufferView'] = 999999],
            'image without data' => ['textura ', fn (&$json) => $json['images'][0] = ['mimeType' => 'image/webp']],
        ];

        foreach ($cases as $label => [$texture, $mutation]) {
            $path = $this->mutate($mutation);
            try {
                $warnings = MidaGlb::validate($path, 'bust');
                self::assertCount(1, $warnings, $label);
                self::assertStringContainsString('O material «MidaCollar» não tem a imagem da '.$texture, $warnings[0], $label);
                self::assertStringContainsString('(cor base)', $warnings[0], $label);
                try {
                    MidaGlb::validateEnvironment($path);
                    $this->fail("O ambiente aceitou uma textura sem imagem: {$label}.");
                } catch (InvalidArgumentException $exception) {
                    self::assertSame($warnings[0], $exception->getMessage(), $label);
                }
            } finally {
                unlink($path);
            }
        }

        // An extension slot (clearcoat) out of range names its slot key.
        $path = $this->mutate(fn (&$json) => $json['materials'][0]['extensions']['KHR_materials_clearcoat']['clearcoatTexture'] = ['index' => 999999]);
        try {
            self::assertSame(['O material «MidaCollar» não tem a imagem da textura 999999 (inexistente) (clearcoatTexture): a Mida carrega com a cor do material. Volte a exportar o GLB com as imagens incluídas.'], MidaGlb::validate($path, 'bust'));
        } finally {
            unlink($path);
        }
    }

    /** KTX2 is not decoded by the viewer yet (no transcoder): the warning says KTX2, not «missing image». */
    public function test_ktx2_only_texture_gets_its_own_warning(): void
    {
        $path = $this->mutate(function (&$json) {
            $json['textures'][$json['materials'][0]['pbrMetallicRoughness']['baseColorTexture']['index']] = ['sampler' => 0, 'extensions' => ['KHR_texture_basisu' => ['source' => 0]]];
        });
        try {
            $warnings = MidaGlb::validate($path, 'bust');
            self::assertCount(1, $warnings);
            self::assertMatchesRegularExpression('/^O material «MidaCollar» usa a textura \\d+ \\(cor base\\) só em KTX2, que a Mida ainda não lê: .+PNG, JPEG ou WebP\\.$/u', $warnings[0]);
        } finally {
            unlink($path);
        }
    }

    /** The shape of Indy's MIDA_WEBP_v02 / Midas_Actions_v01: three materials, base colour without image. */
    public function test_indy_webp_shape_warns_once_per_material(): void
    {
        $path = $this->mutate(function (&$json) {
            foreach ([0, 2, 6] as $m) {
                $json['textures'][$json['materials'][$m]['pbrMetallicRoughness']['baseColorTexture']['index']] = ['extensions' => [], 'sampler' => 0];
            }
        });
        try {
            $warnings = MidaGlb::validate($path, 'model');
            $textureWarnings = array_values(array_filter($warnings, fn ($w) => str_contains($w, 'não tem a imagem')));
            self::assertCount(3, $textureWarnings, implode("\n", $warnings));
            foreach (['«MidaCollar»', '«Mida.body»', '«Mida.mida_suit»'] as $i => $material) {
                self::assertStringContainsString($material, $textureWarnings[$i]);
            }
        } finally {
            unlink($path);
        }
    }

    public function test_texture_problems_the_viewer_cannot_skip_are_still_refused(): void
    {
        $usedTexture = fn (array $json) => $json['materials'][0]['pbrMetallicRoughness']['baseColorTexture']['index'];
        $mutations = [
            'texture sampler out of range' => ['sampler inexistente', function (&$json) use ($usedTexture) {
                $json['textures'][$usedTexture($json)]['sampler'] = 999999;
            }],
            'image format the viewer cannot decode' => ['formato', fn (&$json) => $json['images'][0]['mimeType'] = 'image/ktx2'],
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

    /** LF-101082: what the face lacks for lip-sync and blinking, in the viewer's order. */
    public function test_face_contract_warnings(): void
    {
        $body = 25; // mesh «Mida.body», the one with the 74 morphs (node 56)
        $rename = function (array &$json, array $map) use ($body) {
            foreach ($json['meshes'][$body]['extras']['targetNames'] as &$name) {
                $name = $map[$name] ?? $name;
            }
        };
        $cases = [
            'two visemes missing' => [
                fn (&$json) => $rename($json, ['sil_00' => 'silence', 'p_b_m_21' => 'pbm']),
                ['Faltam visemas _00, _21: nesses sons a boca não mexe.'],
            ],
            'no visemes, jawOpen only' => [
                function (&$json) use ($body) {
                    $json['meshes'][$body]['extras']['targetNames'] = array_map(
                        fn ($n) => preg_match('/_\d{2}$/', $n) ? 'x'.preg_replace('/_(\d{2})$/', '-$1', $n) : $n,
                        $json['meshes'][$body]['extras']['targetNames']
                    );
                    $json['meshes'][$body]['extras']['targetNames'][0] = 'jawOpen';
                },
                ['Sem os 22 visemas da Azure (sufixos _00 a _21): o lip-sync só abre a boca (jawOpen).'],
            ],
            'one eye only' => [
                fn (&$json) => $rename($json, ['eyeBlinkRight' => 'eyeWinkRight']),
                ['Piscar só com um olho: faltam eyeBlinkLeft ou eyeBlinkRight.'],
            ],
            'no blink' => [
                fn (&$json) => $rename($json, ['eyeBlinkRight' => 'a', 'eyeBlinkLeft' => 'b']),
                [MidaGlb::WARNING_NO_BLINK],
            ],
            'blink morph alone is enough' => [
                fn (&$json) => $rename($json, ['eyeBlinkRight' => 'a', 'eyeBlinkLeft' => 'blink']),
                [],
            ],
            'mouth open at rest' => [
                function (&$json) use ($body) {
                    $k = array_search('aa_02', $json['meshes'][$body]['extras']['targetNames'], true);
                    $json['meshes'][$body]['weights'][$k] = 0.4;
                    $k = array_search('eyeBlinkLeft', $json['meshes'][$body]['extras']['targetNames'], true);
                    $json['meshes'][$body]['weights'][$k] = 0.5; // not a mouth morph: no warning
                },
                ['No modelo parado a boca já está aberta: o morph «aa_02» tem peso 0.4. Ponha os pesos da boca a 0 antes de exportar.'],
            ],
            'body clip moves the mouth' => [
                function (&$json) {
                    $json['animations'][0]['channels'][] = ['sampler' => 0, 'target' => ['node' => 56, 'path' => 'weights']];
                    $json['animations'][0]['channels'][] = ['sampler' => 0, 'target' => ['node' => 56, 'path' => 'weights']];
                },
                ['A animação «idle» mexe na boca (morphs): durante a fala luta com o lip-sync.'],
            ],
        ];

        foreach ($cases as $label => [$mutation, $expected]) {
            $path = $this->mutate($mutation);
            try {
                self::assertSame($expected, MidaGlb::validate($path, 'bust'), $label);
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

        // LF-101082: accepted now, with a warning that names the material.
        $warnings = MidaGlb::validate("{$dir}/indy-webp.glb", 'model');
        self::assertNotEmpty(array_filter($warnings, fn ($w) => str_contains($w, '«COTTON Absolute Black» não tem a imagem')), implode("\n", $warnings));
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

    private function mutate(callable $change, string $source = __DIR__.'/../../../public/mida/avatar/mida.glb'): string
    {
        $bytes = file_get_contents($source);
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
