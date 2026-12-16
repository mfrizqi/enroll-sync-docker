<?php

declare(strict_types=1);

use EnrolmentSync\Http\ApiApplication;
use EnrolmentSync\Http\HttpRequest;
use EnrolmentSync\Http\HttpResponse;
use EnrolmentSync\Infrastructure\Config;
use EnrolmentSync\Infrastructure\ConfigException;
use EnrolmentSync\Infrastructure\Database;
use EnrolmentSync\Infrastructure\ImportApplier;
use EnrolmentSync\Infrastructure\JsonLogger;
use EnrolmentSync\Infrastructure\PostgresExistingEnrolments;
use EnrolmentSync\Infrastructure\PreviewStore;

require __DIR__ . '/../src/bootstrap.php';

$request = HttpRequest::fromGlobals();
if (!str_starts_with($request->path, '/api')) {
    if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . $request->path)) {
        return false; // let the built-in server hand out static files
    }
    HttpResponse::error(404, 'not_found', 'This server only provides the /api endpoints.')->emit();

    return true;
}

try {
    $config = Config::fromEnv();
} catch (ConfigException $e) {
    HttpResponse::error(500, 'configuration_error', $e->getMessage())->emit();

    return true;
}

$logger = new JsonLogger($config->logPath);
$pdo = null;
$connect = static function () use (&$pdo, $config, $logger): PDO {
    return $pdo ??= Database::connect($config, $logger);
};

(new ApiApplication(
    new PreviewStore($config->storagePath),
    static fn () => new PostgresExistingEnrolments($connect, $logger),
    static fn (string $path) => (new ImportApplier($connect(), $logger))->apply($path),
    $logger,
))->handle($request)->emit();

return true;
