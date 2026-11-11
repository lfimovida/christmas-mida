<?php

use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// LF-100657 (auditoria #10): a aplicação arranca sempre de um nível acima de
// public/. O antigo ramo de alojamento partilhado (app/ dentro do DocumentRoot)
// foi removido: punha .env, .git e logs servíveis pela web.
$basePath = __DIR__.'/..';

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = $basePath.'/storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require $basePath.'/vendor/autoload.php';

// Bootstrap Laravel and handle the request...
(require_once $basePath.'/bootstrap/app.php')
    ->handleRequest(Request::capture());
