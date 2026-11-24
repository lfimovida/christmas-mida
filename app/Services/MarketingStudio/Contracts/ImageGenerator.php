<?php

namespace App\Services\MarketingStudio\Contracts;

use RuntimeException;

/**
 * LF-1558 — quem desenha as imagens do Estúdio de Marketing.
 *
 * O Azure OpenAI (AzureOpenAIImageGenerator), com uma segunda via opcional
 * (FallbackImageGenerator, LF-101136); os testes
 * ligam um falso. O Estúdio fala só com isto, para um modelo novo ser uma
 * classe nova e não uma mudança no Estúdio.
 */
interface ImageGenerator
{
    /** Há um modelo configurado neste ambiente? Sem ele o Estúdio diz «indisponível». */
    public function available(): bool;

    /** Nome do modelo/deployment, para o histórico (nunca a chave nem o endpoint). */
    public function model(): string;

    /**
     * Gera $count imagens.
     *
     * @param  string  $size  `1024x1024` ou `1024x1536`.
     * @param  array<int, string>  $references  caminhos absolutos de imagens de
     *                                          referência (png/jpg/webp); vazio = só o prompt.
     * @return array<int, string> os bytes de cada imagem (PNG).
     *
     * @throws RuntimeException com uma mensagem em pt-PT que pode ir ao ecrã.
     */
    public function generate(string $prompt, int $count, string $size, array $references = []): array;
}
