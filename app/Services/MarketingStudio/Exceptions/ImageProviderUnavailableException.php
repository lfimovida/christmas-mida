<?php

namespace App\Services\MarketingStudio\Exceptions;

use RuntimeException;

/**
 * LF-101136 — o fornecedor de imagens não respondeu (ligação falhada ou fora
 * de tempo, 429, 5xx). É a única falha em que o FallbackImageGenerator passa
 * para a segunda via: uma recusa do filtro ou uma resposta sem imagens não
 * mudam com outro fornecedor. A mensagem continua a ser a que vai ao ecrã.
 */
class ImageProviderUnavailableException extends RuntimeException {}
