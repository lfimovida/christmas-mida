<?php

use App\Support\EnvDefault;

/*
| LF-1656 — leitura por IA dos documentos da «Contabilidade».
|
| A quota do Azure (TPM) é partilhada com a Mida e a FINE de produção: um
| carregamento de 40 documentos não pode ir todo de uma vez. O
| `accounting:dispatch-reads` (a cada minuto, com a flag ligada) põe na fila no
| máximo `reads_per_minute` documentos; uma falha do serviço de IA pausa a
| leitura (AccountingExtraction::PAUSE_SECONDS) e o documento volta à fila até
| `max_attempts` tentativas automáticas — depois fica «por ler» com o botão.
*/
return [
    'reads_per_minute' => max(1, (int) EnvDefault::get('ACCOUNTING_READS_PER_MINUTE', 4)),
    'max_attempts' => max(1, (int) EnvDefault::get('ACCOUNTING_READ_MAX_ATTEMPTS', 4)),
    // Minutos sem progresso a partir dos quais um documento está parado.
    'processing_stale_minutes' => 15,
    'queued_stale_minutes' => 30,
];
