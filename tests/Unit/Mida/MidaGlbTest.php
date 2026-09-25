<?php

namespace Tests\Unit\Mida;

use App\Support\MidaGlb;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class MidaGlbTest extends TestCase
{
    public function test_current_models_pass_the_contract(): void
    {
        MidaGlb::validate(__DIR__.'/../../../public/mida/avatar/mida.glb', 'bust');
        MidaGlb::validate(__DIR__.'/../../../public/mida/avatar/mida-full.glb', 'full');
        $this->addToAssertionCount(2);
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

    public function test_missing_required_animation_is_rejected(): void
    {
        $path = $this->mutate(fn (&$json) => $json['animations'][0]['name'] = 'other');
        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('animações essenciais');
            MidaGlb::validate($path, 'bust');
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
            $this->expectException(InvalidArgumentException::class);
            MidaGlb::validate($path, 'full');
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
