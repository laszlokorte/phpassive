<?php

declare(strict_types=1);

/**
 * @return array<string, mixed>
 */
function pushConfig(): array
{
    $config = appConfig()['push'] ?? null;
    if (!is_array($config)) {
        throw new RuntimeException('Missing push configuration');
    }

    foreach (['public_key', 'private_key', 'subject', 'admin_token'] as $key) {
        if (!is_string($config[$key] ?? null) || trim($config[$key]) === '') {
            throw new RuntimeException('Invalid push configuration: ' . $key);
        }
    }

    $ttl = $config['ttl'] ?? 3600;
    if (!is_int($ttl) || $ttl < 0) {
        throw new RuntimeException('Invalid push ttl configuration');
    }

    return $config;
}

function validatePushChannel(mixed $channel): string
{
    if (!is_string($channel) || preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $channel) !== 1) {
        throw new InvalidArgumentException('Invalid push channel');
    }
    return $channel;
}

function validatePushEndpoint(mixed $endpoint): string
{
    if (
        !is_string($endpoint)
        || strlen($endpoint) > 2048
        || filter_var($endpoint, FILTER_VALIDATE_URL) === false
    ) {
        throw new InvalidArgumentException('Invalid push endpoint');
    }

    $parts = parse_url($endpoint);
    if (
        !is_array($parts)
        || strtolower($parts['scheme'] ?? '') !== 'https'
        || !isset($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
    ) {
        throw new InvalidArgumentException('Push endpoint must be an https URL');
    }

    return $endpoint;
}

/**
 * @return array{endpoint:string, p256dh:string, auth:string}
 */
function validatePushSubscription(mixed $subscription): array
{
    if (!is_array($subscription)) {
        throw new InvalidArgumentException('Missing push subscription');
    }

    $endpoint = validatePushEndpoint($subscription['endpoint'] ?? null);
    $keys = $subscription['keys'] ?? null;
    if (!is_array($keys)) {
        throw new InvalidArgumentException('Missing push subscription keys');
    }

    $p256dh = $keys['p256dh'] ?? null;
    $auth = $keys['auth'] ?? null;
    if (
        !is_string($p256dh)
        || $p256dh === ''
        || strlen($p256dh) > 512
        || preg_match('/^[A-Za-z0-9_-]+={0,2}$/', $p256dh) !== 1
    ) {
        throw new InvalidArgumentException('Invalid push p256dh key');
    }
    if (
        !is_string($auth)
        || $auth === ''
        || strlen($auth) > 256
        || preg_match('/^[A-Za-z0-9_-]+={0,2}$/', $auth) !== 1
    ) {
        throw new InvalidArgumentException('Invalid push auth key');
    }

    return ['endpoint' => $endpoint, 'p256dh' => $p256dh, 'auth' => $auth];
}

function ensurePushSchema(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
        return;
    }

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS push_subscriptions ('
        . 'id INTEGER PRIMARY KEY AUTOINCREMENT, '
        . 'channel TEXT NOT NULL, '
        . 'endpoint TEXT NOT NULL, '
        . 'p256dh TEXT NOT NULL, '
        . 'auth TEXT NOT NULL, '
        . 'created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, '
        . 'UNIQUE(channel, endpoint))'
    );
}

function storePushSubscription(string $channel, array $subscription): void
{
    $channel = validatePushChannel($channel);
    $subscription = validatePushSubscription([
        'endpoint' => $subscription['endpoint'] ?? null,
        'keys' => [
            'p256dh' => $subscription['p256dh'] ?? null,
            'auth' => $subscription['auth'] ?? null,
        ],
    ]);

    $pdo = database();
    ensurePushSchema($pdo);
    $pdo->beginTransaction();

    try {
        $pdo->prepare('DELETE FROM push_subscriptions WHERE channel = ? AND endpoint = ?')
            ->execute([$channel, $subscription['endpoint']]);
        $pdo->prepare('INSERT INTO push_subscriptions (channel, endpoint, p256dh, auth) VALUES (?, ?, ?, ?)')
            ->execute([$channel, $subscription['endpoint'], $subscription['p256dh'], $subscription['auth']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function deletePushSubscription(string $channel, mixed $endpoint): void
{
    $channel = validatePushChannel($channel);
    $endpoint = validatePushEndpoint($endpoint);

    $pdo = database();
    ensurePushSchema($pdo);
    $pdo->prepare('DELETE FROM push_subscriptions WHERE channel = ? AND endpoint = ?')
        ->execute([$channel, $endpoint]);
}

/**
 * @return list<array{endpoint:string, p256dh:string, auth:string}>
 */
function loadPushSubscriptions(string $channel): array
{
    $channel = validatePushChannel($channel);

    $pdo = database();
    ensurePushSchema($pdo);

    $statement = $pdo->prepare('SELECT endpoint, p256dh, auth FROM push_subscriptions WHERE channel = ? ORDER BY id');
    $statement->execute([$channel]);

    $subscriptions = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (
            !is_array($row)
            || !is_string($row['endpoint'] ?? null)
            || !is_string($row['p256dh'] ?? null)
            || !is_string($row['auth'] ?? null)
        ) {
            continue;
        }

        $subscriptions[] = [
            'endpoint' => $row['endpoint'],
            'p256dh' => $row['p256dh'],
            'auth' => $row['auth'],
        ];
    }

    return $subscriptions;
}

function renderNotificationTemplate(string $template, array $post): string
{
    $result = preg_replace_callback(
        '/\{([A-Za-z0-9_.-]+)\}/',
        static fn (array $match): string => fieldValue($post, $match[1]),
        $template
    );

    return $result ?? $template;
}

function truncateNotificationText(string $value, int $maxLength): string
{
    if (function_exists('mb_substr')) {
        return mb_strlen($value) > $maxLength ? mb_substr($value, 0, $maxLength - 1) . '…' : $value;
    }

    return strlen($value) > $maxLength ? substr($value, 0, $maxLength - 1) . '…' : $value;
}

/**
 * @param array<string, mixed> $action
 */
function sendPushNotification(array $action, array $post): void
{
    $channel = validatePushChannel($action['channel'] ?? null);

    $title = $action['title'] ?? null;
    if (!is_string($title) || trim($title) === '') {
        throw new RuntimeException('Push action requires a "title"');
    }
    $body = $action['body'] ?? null;
    if (!is_string($body)) {
        throw new RuntimeException('Push action requires a "body"');
    }

    $payload = [
        'title' => truncateNotificationText(renderNotificationTemplate($title, $post), 200),
        'body' => truncateNotificationText(renderNotificationTemplate($body, $post), 1000),
    ];

    foreach (['icon', 'badge', 'url', 'tag'] as $field) {
        $value = $action[$field] ?? null;
        if ($value === null) {
            continue;
        }
        if (!is_string($value) || trim($value) === '') {
            throw new RuntimeException('Invalid push action "' . $field . '"');
        }
        $payload[$field] = $value;
    }

    $payloadJson = json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    );

    $subscriptions = loadPushSubscriptions($channel);
    if ($subscriptions === []) {
        return;
    }

    $autoload = APP_ROOT . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('Composer dependencies are not installed');
    }
    require_once $autoload;

    $pushConfig = pushConfig();

    $ttl = $action['ttl'] ?? $pushConfig['ttl'];
    if (!is_int($ttl) || $ttl < 0) {
        throw new RuntimeException('Invalid push action "ttl"');
    }

    $urgency = $action['urgency'] ?? 'normal';
    if (!is_string($urgency) || !in_array($urgency, ['very-low', 'low', 'normal', 'high'], true)) {
        throw new RuntimeException('Invalid push action "urgency"');
    }

    $webPush = new \Minishlink\WebPush\WebPush(
        [
            'VAPID' => [
                'subject' => $pushConfig['subject'],
                'publicKey' => $pushConfig['public_key'],
                'privateKey' => $pushConfig['private_key'],
            ],
        ],
        [
            'TTL' => $ttl,
            'urgency' => $urgency,
            'contentType' => 'application/json',
        ]
    );

    foreach ($subscriptions as $row) {
        $subscription = \Minishlink\WebPush\Subscription::create([
            'endpoint' => $row['endpoint'],
            'publicKey' => $row['p256dh'],
            'authToken' => $row['auth'],
            'contentEncoding' => 'aes128gcm',
        ]);
        $webPush->queueNotification($subscription, $payloadJson);
    }

    foreach ($webPush->flush() as $report) {
        if ($report->isSuccess()) {
            continue;
        }
        if ($report->isSubscriptionExpired()) {
            deletePushSubscription($channel, $report->getEndpoint());
            continue;
        }
        throw new RuntimeException('Push delivery failed: ' . $report->getReason());
    }
}

function pushJsonResponse(int $status, array $data): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo is_string($json) ? $json : '{}';
    exit;
}

function runPushEndpoint(): never
{
    try {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $method = is_string($method) && $method !== '' ? strtoupper($method) : 'GET';

        if ($method === 'GET') {
            $action = $_GET['action'] ?? 'config';
            if ($action !== 'config') {
                pushJsonResponse(400, ['error' => 'Unsupported action']);
            }

            $config = pushConfig();
            pushJsonResponse(200, ['publicKey' => $config['public_key']]);
        }

        if ($method !== 'POST') {
            header('Allow: GET, POST');
            pushJsonResponse(405, ['error' => 'Method not allowed']);
        }

        $path = requestPath();
        if (!checkRateLimit(['max' => 60, 'window' => 600], 'push-admin', $path)) {
            pushJsonResponse(429, ['error' => 'Too many requests']);
        }

        $contentLength = $_SERVER['CONTENT_LENGTH'] ?? null;
        if (is_string($contentLength) && ctype_digit($contentLength) && (int) $contentLength > 65536) {
            pushJsonResponse(413, ['error' => 'Request too large']);
        }

        $raw = file_get_contents('php://input');
        if (!is_string($raw) || $raw === '') {
            throw new InvalidArgumentException('Empty request');
        }
        if (strlen($raw) > 65536) {
            pushJsonResponse(413, ['error' => 'Request too large']);
        }

        $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new InvalidArgumentException('Invalid request');
        }

        $config = pushConfig();
        $token = $data['token'] ?? null;
        if (!is_string($token) || !hash_equals($config['admin_token'], $token)) {
            pushJsonResponse(403, ['error' => 'Forbidden']);
        }

        $action = $data['action'] ?? null;
        if (!in_array($action, ['subscribe', 'unsubscribe'], true)) {
            pushJsonResponse(400, ['error' => 'Unsupported action']);
        }

        $channel = validatePushChannel($data['channel'] ?? null);

        if ($action === 'subscribe') {
            $subscription = validatePushSubscription($data['subscription'] ?? null);
            storePushSubscription($channel, $subscription);
            pushJsonResponse(200, ['ok' => true]);
        }

        deletePushSubscription($channel, $data['endpoint'] ?? null);
        pushJsonResponse(200, ['ok' => true]);
    } catch (JsonException) {
        pushJsonResponse(400, ['error' => 'Invalid JSON']);
    } catch (InvalidArgumentException $e) {
        pushJsonResponse(400, ['error' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('Push endpoint failed: ' . $e->getMessage());
        pushJsonResponse(500, ['error' => 'Server error']);
    }
}
