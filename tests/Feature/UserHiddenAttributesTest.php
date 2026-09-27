<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-100339: o api_token (escrito no registo e na importação, lido por nada)
 * saía em qualquer payload que levasse o modelo User inteiro.
 *
 * IBAN e NIF NÃO são escondidos aqui de propósito: a ficha e a listagem da
 * equipa usam-nos, e o IBAN é filtrado por papel no payload da ficha (PR #387).
 */
class UserHiddenAttributesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_api_token_never_leaves_in_a_serialized_user(): void
    {
        $token = Str::random(60);
        $user = User::factory()->create(['api_token' => $token, 'taxpayer_number' => '123456789']);
        $user = User::query()->findOrFail($user->id);

        // Âncora: o token está mesmo na linha e no modelo carregado.
        $this->assertSame($token, $user->getAttribute('api_token'));
        $array = $user->toArray();
        $this->assertSame('123456789', $array['taxpayer_number']); // serialização viva, com o NIF

        $this->assertArrayNotHasKey('api_token', $array);
        $this->assertStringNotContainsString($token, $user->toJson());
        $this->assertStringNotContainsString($token, json_encode(User::query()->get()));
    }
}
