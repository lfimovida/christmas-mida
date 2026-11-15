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
