<?php

use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine environment: shared hosting (public/app/) or local development (standard Laravel)
$isSharedHosting = file_exists(__DIR__.'/app/vendor/autoload.php');
$basePath = $isSharedHosting ? __DIR__.'/app' : __DIR__.'/..';

// Determine if the application is in maintenance mode...
// When deployed: index.php is at /public_html/, app is at /public_html/app/
if (file_exists($maintenance = $basePath.'/storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require $basePath.'/vendor/autoload.php';

// Bootstrap Laravel and handle the request...
(require_once $basePath.'/bootstrap/app.php')
    ->handleRequest(Request::capture());
