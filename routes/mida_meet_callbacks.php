<?php

use App\Http\Controllers\MidaChannelInboundController;
use App\Http\Controllers\MidaMeetAssistantController;
use App\Http\Controllers\MidaMeetAuthorityController;
use App\Http\Controllers\MidaMeetCallbackController;
use Illuminate\Support\Facades\Route;

/*
 * LF-100512 — o worker das reuniões da Mida chama a plataforma de volta
 * (`/api/mida-meet/{uuid}/{events|state|minutes}`).
 *
 * FORA dos grupos `web` e `api` de propósito (carregado em bootstrap/app.php):
 * o grupo `api` abre uma sessão (EnsureApiSession) e traz o `throttle:api` de
 * 60/min por IP, e o worker é um só IP a mandar lotes de várias reuniões ao
 * mesmo tempo — duas reuniões já passavam o limite e a outbox ficava a
 * repetir. Aqui só há o limitador próprio (por token e por IP) e a
 * autenticação é o callback_token da reunião, no controlador.
 */
Route::prefix('api/mida-meet/{uuid}')
    ->whereUuid('uuid')
    ->middleware(['throttle:mida-meet-callback', \Illuminate\Routing\Middleware\SubstituteBindings::class])
    ->group(function () {
        Route::post('/events', [MidaMeetCallbackController::class, 'events'])->name('mida-meet.callback.events');
        Route::post('/state', [MidaMeetCallbackController::class, 'state'])->name('mida-meet.callback.state');
        Route::post('/minutes', [MidaMeetCallbackController::class, 'minutes'])->name('mida-meet.callback.minutes');
        // André 29/10: o worker pergunta aqui se a declaração do organizador ainda o autoriza.
        Route::post('/authority', [MidaMeetAuthorityController::class, 'verify'])->name('mida-meet.callback.authority');
        // LF-100582: o que pedem à Mida na reunião, feito na plataforma como o organizador.
        Route::post('/assistant', [MidaMeetAssistantController::class, 'handle'])->name('mida-meet.callback.assistant');
    });

/*
 * LF-1843 — a porta de canais da Mida (OpenClaw sem modelo → Mida). Também fora
 * dos grupos web/api: sem sessão nem CSRF, autentica pela assinatura HMAC do
 * corpo (no controlador) e tem o limitador próprio por conta externa e por
 * utilizador.
 */
Route::post('/mida/channel/inbound', [MidaChannelInboundController::class, 'handle'])
    ->middleware(['throttle:mida-channel-inbound', \Illuminate\Routing\Middleware\SubstituteBindings::class])
    ->name('mida-channel.inbound');

/*
 * LF-101089 — a Mida ao telefone com clientes (worker tools/mida-calls): o mesmo
 * desenho e a mesma assinatura da porta de canais, desligado por omissão
 * (MIDA_PHONE_CLIENTS_ENABLED).
 */
Route::prefix('/mida/phone')
    ->middleware(['throttle:mida-channel-inbound', \Illuminate\Routing\Middleware\SubstituteBindings::class])
    ->group(function () {
        Route::post('/lookup', [\App\Http\Controllers\MidaPhoneController::class, 'lookup'])->name('mida-phone.lookup');
        Route::post('/verify', [\App\Http\Controllers\MidaPhoneController::class, 'verify'])->name('mida-phone.verify');
        Route::post('/turn', [\App\Http\Controllers\MidaPhoneController::class, 'turn'])->name('mida-phone.turn');
        Route::post('/end', [\App\Http\Controllers\MidaPhoneController::class, 'end'])->name('mida-phone.end');
    });
