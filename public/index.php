<?php

use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
// When deployed: index.php is at /public_html/, app is at /public_html/app/
if (file_exists($maintenance = __DIR__.'/app/storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/app/vendor/autoload.php';

// Bootstrap Laravel and handle the request...
(require_once __DIR__.'/app/bootstrap/app.php')
    ->handleRequest(Request::capture());
