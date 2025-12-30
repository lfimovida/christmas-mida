<?php
// Maintenance mode handler
// This file serves maintenance.html with proper 503 status code

http_response_code(503);
header('Retry-After: 3600');
header('Content-Type: text/html; charset=UTF-8');

// Read and output maintenance.html
$maintenanceFile = __DIR__ . '/maintenance.html';
if (file_exists($maintenanceFile)) {
    readfile($maintenanceFile);
} else {
    // Fallback if maintenance.html doesn't exist
    echo '<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manutenção - LF Seguros</title>
</head>
<body style="font-family: Arial, sans-serif; text-align: center; padding: 50px;">
    <h1>Em Manutenção</h1>
    <p>O site está temporariamente indisponível devido a trabalhos de manutenção.</p>
    <p>Por favor, tente novamente mais tarde.</p>
</body>
</html>';
}
exit;

