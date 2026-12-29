<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

$basePath = dirname(__DIR__);

require $basePath.'/vendor/autoload.php';

if (class_exists(Dotenv\Dotenv::class) && is_file($basePath.'/.env')) {
    Dotenv\Dotenv::createImmutable($basePath)->safeLoad();
}

$expectedToken = $_ENV['DEPLOY_TOKEN'] ?? $_SERVER['DEPLOY_TOKEN'] ?? '';
$providedToken = $_SERVER['HTTP_X_DEPLOY_TOKEN'] ?? '';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit('Method Not Allowed');
}

if ($expectedToken === '' || ! hash_equals($expectedToken, $providedToken)) {
    http_response_code(403);
    exit('Forbidden');
}

$app = require_once $basePath.'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$commands = [
    ['optimize:clear', []],
    ['migrate', ['--force' => true]],
    ['db:seed', ['--force' => true]],
    ['optimize', []],
];

try {
    $output = [];

    foreach ($commands as [$command, $arguments]) {
        Artisan::call($command, $arguments);
        $output[$command] = trim(Artisan::output());
    }
} catch (Throwable $exception) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode([
        'ok' => false,
        'error' => $exception->getMessage(),
    ]);
    exit;
}

header('Content-Type: application/json');
echo json_encode([
    'ok' => true,
    'output' => $output,
]);
