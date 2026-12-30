<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

$basePath = dirname(__DIR__);

$deployConfig = [];

if (is_file($basePath.'/.env')) {
    foreach (file($basePath.'/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (preg_match('/^\s*(DEPLOY_TOKEN|COMPOSER_BINARY)\s*=\s*(.*?)\s*$/', $line, $matches)) {
            $deployConfig[$matches[1]] = trim($matches[2], "\\\"'");
        }
    }
}

$expectedToken = $_ENV['DEPLOY_TOKEN'] ?? $_SERVER['DEPLOY_TOKEN'] ?? $deployConfig['DEPLOY_TOKEN'] ?? '';
$providedToken = $_SERVER['HTTP_X_DEPLOY_TOKEN'] ?? '';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit('Method Not Allowed');
}

if ($expectedToken === '' || ! hash_equals($expectedToken, $providedToken)) {
    http_response_code(403);
    exit('Forbidden');
}

$composer = $_ENV['COMPOSER_BINARY'] ?? $_SERVER['COMPOSER_BINARY'] ?? $deployConfig['COMPOSER_BINARY'] ?? null;

if ($composer === null) {
    $composerCandidates = [
        '/home/hrmrilosoft/.local/bin/composer',
        '/opt/cpanel/composer/bin/composer',
    ];
    $composer = 'composer';

    foreach ($composerCandidates as $composerCandidate) {
        if (is_executable($composerCandidate)) {
            $composer = $composerCandidate;
            break;
        }
    }
}

$composerCommand = [$composer, 'install', '--no-dev', '--optimize-autoloader', '--no-interaction', '--prefer-dist', '--no-progress'];
$composerHome = $basePath.'/storage/framework/composer';

if (! is_dir($composerHome) && ! mkdir($composerHome, 0775, true) && ! is_dir($composerHome)) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode([
        'ok' => false,
        'error' => 'Could not create Composer home directory: '.$composerHome,
    ]);
    exit;
}

if (! is_writable($composerHome)) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode([
        'ok' => false,
        'error' => 'Composer home directory is not writable: '.$composerHome,
    ]);
    exit;
}

$composerEnvironment = getenv();
$composerEnvironment = is_array($composerEnvironment) ? $composerEnvironment : [];
$composerEnvironment['HOME'] = $composerHome;
$composerEnvironment['COMPOSER_HOME'] = $composerHome;

$composerDescriptors = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['redirect', 1],
];

set_time_limit(300);

try {
    $composerProcess = proc_open($composerCommand, $composerDescriptors, $composerPipes, $basePath, $composerEnvironment);
} catch (Throwable $exception) {
    $composerProcess = false;
}

if (! is_resource($composerProcess)) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode([
        'ok' => false,
        'error' => 'Could not start Composer. Set COMPOSER_BINARY to the Composer executable path.',
    ]);
    exit;
}

fclose($composerPipes[0]);
$composerOutput = stream_get_contents($composerPipes[1]);
fclose($composerPipes[1]);
$composerStatus = proc_close($composerProcess);

if ($composerStatus !== 0) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode([
        'ok' => false,
        'error' => 'Composer install failed (exit code '.$composerStatus.'). Check COMPOSER_BINARY if output is empty.',
        'composer_binary' => $composer,
        'output' => trim($composerOutput),
    ]);
    exit;
}

require $basePath.'/vendor/autoload.php';

$app = require_once $basePath.'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$commands = [
    ['migrate', ['--force' => true]],
    ['db:seed', ['--force' => true]],
];

try {
    $output = ['composer' => trim($composerOutput)];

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
