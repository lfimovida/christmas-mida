<?php

use App\Support\EnvDefault;

return [

    /*
    |--------------------------------------------------------------------------
    | Funcionalidades experimentais (LF-100260)
    |--------------------------------------------------------------------------
    |
    | Interruptor único, por ambiente, para o que ainda é PROPOSTA nossa e não
    | decisão da L&F (ex.: os painéis dos dashboards de gestão, LF-1392 e
    | LF-1376). Ligado na Coolify de dev para a L&F ver; ausente em produção,
    | logo desligado. Nunca há um segundo interruptor na base de dados nem por
    | utilizador: é o ambiente que decide.
    |
    | Lido por EnvDefault::get e não por env(): a Coolify passa uma variável
    | sem valor como "" e um "" tem de valer «desligado», nunca «ligado».
    | Aceitam-se true/1/on/yes (e as respetivas negativas); qualquer outro
    | valor é «desligado». No código lê-se App\Support\Features::experimental(),
    | nunca este config diretamente — e nunca env().
    |
    */

    'experimental' => filter_var(
        EnvDefault::get('EXPERIMENTAL_FEATURES', false),
        FILTER_VALIDATE_BOOLEAN
    ),

];
