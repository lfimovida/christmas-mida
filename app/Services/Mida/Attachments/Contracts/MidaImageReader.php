<?php

namespace App\Services\Mida\Attachments\Contracts;

/**
 * LF-1661 (decisão D1 b) — quem lê uma fotografia enviada no chat da Mida.
 * Em produção é o modelo de visão do Azure (AzureMidaImageReader, o mesmo
 * fornecedor e a mesma configuração da Mida); nos testes, um falso.
 *
 * Recebe só a imagem já recodificada (JPEG/PNG, sem EXIF, máx. 4096 px). Devolve o
 * texto transcrito, o tipo provável e se parece um Cartão de Cidadão: quem
 * chama deita o texto fora nesse caso (decisão D5 b).
 */
interface MidaImageReader
{
    /**
     * @return array{text: string, detected_type: ?string, citizen_card: bool}
     */
    public function read(#[\SensitiveParameter] string $bytes, string $mime): array;
}
