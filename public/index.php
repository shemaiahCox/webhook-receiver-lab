<?php

/**
 * Career-playbook Project 1 — inbound webhook entrypoint.
 *
 * Flow: verify HMAC on the *raw* body → require idempotency key → reserve or replay
 * outcome → run domain handler → persist success response or dead-letter + abandon on failure.
 */

declare(strict_types=1);

$base = dirname(__DIR__);

require_once $base . '/src/Env.php';
require_once $base . '/src/Logger.php';
require_once $base . '/src/SignatureVerifier.php';
require_once $base . '/src/IdempotencyStore.php';

Env::load($base);

header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/') !== '/webhook') {
    http_response_code(404);
    echo json_encode(['error' => 'not_found']);

    exit;
}

// Wall-clock start for latency fields in structured logs (not for crypto).
$started = microtime(true);

// Correlate this HTTP exchange across logs and partner systems (Project 3 theme).
$requestId = $_SERVER['HTTP_X_REQUEST_ID'] ?? null;
if ($requestId === null || $requestId === '') {
    $requestId = bin2hex(random_bytes(16));
}
header('X-Request-Id: ' . $requestId);

// Read once: signature verification must use these exact bytes (no re-encoding JSON).
$rawBody = file_get_contents('php://input');
if ($rawBody === false) {
    $rawBody = '';
}

$secret = Env::requireString('WEBHOOK_SECRET');
$dbPath = getenv('DATABASE_PATH') ?: $base . '/storage/webhooks.sqlite';

if (! is_dir(dirname($dbPath))) {
    mkdir(dirname($dbPath), 0777, true);
}

$pdo = new PDO('sqlite:' . $dbPath, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$store = new IdempotencyStore($pdo);
$store->migrate();

// Partner proves they know the shared secret without sending it over the wire (see SignatureVerifier).
$signature = $_SERVER['HTTP_X_SIGNATURE'] ?? null;

try {
    (new SignatureVerifier($secret))->verify($rawBody, $signature);
} catch (HttpException $e) {
    Logger::log('warning', 'signature_rejected', [
        'request_id' => $requestId,
        'error' => $e->getMessage(),
        'duration_ms' => (int) ((microtime(true) - $started) * 1000),
    ]);
    http_response_code($e->statusCode);
    echo json_encode(['error' => $e->getMessage(), 'request_id' => $requestId]);

    exit;
}

// Stable key for *logical* delivery: replays with the same key must not double-charge side effects.
$idempotencyKey = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
if ($idempotencyKey === '' && $rawBody !== '') {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded) && isset($decoded['idempotency_key']) && is_string($decoded['idempotency_key'])) {
        $idempotencyKey = $decoded['idempotency_key'];
    }
}
if ($idempotencyKey === '') {
    Logger::log('warning', 'missing_idempotency', [
        'request_id' => $requestId,
        'duration_ms' => (int) ((microtime(true) - $started) * 1000),
    ]);
    http_response_code(400);
    echo json_encode(['error' => 'missing_idempotency_key', 'request_id' => $requestId]);

    exit;
}

// null => we hold the "processing" slot and must complete() or abandon().
$slot = $store->beginOrResume($idempotencyKey);
if ($slot !== null && $slot['kind'] === 'completed') {
    Logger::log('info', 'idempotent_replay', [
        'request_id' => $requestId,
        'idempotency_key' => $idempotencyKey,
        'duration_ms' => (int) ((microtime(true) - $started) * 1000),
    ]);
    http_response_code($slot['status']);
    echo $slot['body'];

    exit;
}
if ($slot !== null && $slot['kind'] === 'processing') {
    Logger::log('warning', 'concurrent_or_inflight', [
        'request_id' => $requestId,
        'idempotency_key' => $idempotencyKey,
        'duration_ms' => (int) ((microtime(true) - $started) * 1000),
    ]);
    http_response_code(409);
    echo json_encode([
        'error' => 'request_in_progress_for_key',
        'request_id' => $requestId,
        'idempotency_key' => $idempotencyKey,
    ]);

    exit;
}

/** Domain logic: replace with real side effects (DB writes, Boomi callbacks, etc.). */
function handleWebhook(string $raw): array
{
    $data = json_decode($raw, true);
    if (! is_array($data)) {
        throw new RuntimeException('invalid_json');
    }
    $event = $data['event'] ?? null;
    // Deliberate failure path to test dead_letters + abandon() — see repo README.
    if ($event === 'test.boom') {
        throw new RuntimeException('simulated_handler_failure');
    }

    return [
        'ok' => true,
        'received' => $data,
    ];
}

try {
    $result = handleWebhook($rawBody);
    $out = json_encode([
        'result' => $result,
        'request_id' => $requestId,
    ], JSON_UNESCAPED_SLASHES);
    $store->complete($idempotencyKey, 200, $out);
    Logger::log('info', 'webhook_ok', [
        'request_id' => $requestId,
        'idempotency_key' => $idempotencyKey,
        'duration_ms' => (int) ((microtime(true) - $started) * 1000),
    ]);
    http_response_code(200);
    echo $out;
} catch (Throwable $e) {
    // Poison message: store for human replay/debug, then drop the idempotency row so retry can succeed.
    $store->recordDeadLetter($idempotencyKey, $rawBody, $e->getMessage() . "\n" . $e->getTraceAsString());
    $store->abandon($idempotencyKey);
    Logger::log('error', 'webhook_failed', [
        'request_id' => $requestId,
        'idempotency_key' => $idempotencyKey,
        'error' => $e->getMessage(),
        'duration_ms' => (int) ((microtime(true) - $started) * 1000),
    ]);
    http_response_code(500);
    echo json_encode([
        'error' => 'handler_failed',
        'request_id' => $requestId,
    ]);
}
