<?php

use App\Http\Controllers\AcademyVideoCallbackController;
use Illuminate\Support\Facades\Route;

/*
 * LF-100445 — o worker dos vídeos de formação devolve o resultado de um pedido
 * (`/api/academia-videos/{uuid}`).
 *
 * FORA dos grupos `web` e `api` de propósito (carregado em bootstrap/app.php),
 * como os callbacks das reuniões da Mida: sem sessão nem CSRF, e sem o
 * `throttle:api` por IP. A autenticação é o token do pedido, no controlador.
 */
Route::post('/api/academia-videos/{uuid}', AcademyVideoCallbackController::class)
    ->whereUuid('uuid')
    ->middleware(['throttle:academy-video-callback'])
    ->name('academy.video-generations.callback');
