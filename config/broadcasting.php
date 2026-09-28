<?php

use App\Support\EnvDefault;

/*
|--------------------------------------------------------------------------
| Broadcasting (LF-100120)
|--------------------------------------------------------------------------
|
| Só existe para o BROADCAST_CONNECTION, que o docker-compose.yml passa como
| `${BROADCAST_CONNECTION}`: vazio, o default `null` do framework não se
| aplicava. As ligações continuam a vir do ficheiro do framework.
|
*/

return [

    'default' => EnvDefault::get('BROADCAST_CONNECTION', 'null'),

];
