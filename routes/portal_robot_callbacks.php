<?php

use App\Http\Controllers\PortalRobotCallbackController;
use Illuminate\Support\Facades\Route;

/*
 * LF-1560 (fatia 2) — o serviço de sessões dos portais (tools/portal-robot/serve.mjs)
 * chama a plataforma de volta.
 *
 * FORA dos grupos `web` e `api` (carregado em bootstrap/app.php), como os
 * callbacks das reuniões da Mida: sem sessão, sem CSRF; a autenticação é a
 * assinatura HMAC do pedido, no controlador. O corpo do `result` traz os PDFs
 * em base64 (o upload do cliente tem o mesmo tecto de 16 MB por ficheiro).
 */
Route::post('internal/portal-robot/sessions/{uuid}/{kind}', [PortalRobotCallbackController::class, 'handle'])
    ->whereUuid('uuid')
    ->where('kind', '[a-z]{1,16}')
    ->middleware('throttle:portal-robot-callback')
    ->name('portal-robot.callback');
