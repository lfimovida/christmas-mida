<?php

use App\Support\EnvDefault;

/*
|--------------------------------------------------------------------------
| Timeline única do processo (LF-100452)
|--------------------------------------------------------------------------
|
| Ligada por omissão: substitui no detalhe os quatro cartões da comunicação
| (notas, conversa WhatsApp, email do processo, emails enviados) por uma só
| caixa cronológica. É também o interruptor de reversão: com
| PROCESS_TIMELINE_ENABLED=false o detalhe volta aos quatro cartões de antes,
| sem deploy de código. `?:`/EnvDefault porque a Coolify passa uma variável não
| definida como "" (ver EnvDefault).
|
*/

return [
    'enabled' => filter_var(EnvDefault::get('PROCESS_TIMELINE_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
];
