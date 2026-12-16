<?php

declare(strict_types=1);

$rawUri = $_SERVER['REQUEST_URI'] ?? '/';
$uri = is_string($rawUri) ? $rawUri : '/';
$path = parse_url($uri, PHP_URL_PATH);
$path = is_string($path) ? $path : '/';

$isTestEnv = false;
$method = 'unknown';

if (preg_match('#^/bot[^/]+(/test)?/([^/]+)$#', $path, $matches) === 1) {
    $isTestEnv = $matches[1] === '/test';
    $method = $matches[2];
}

$uploadedFiles = [];
foreach ($_FILES as $field => $info) {
    if (!is_array($info)) {
        continue;
    }

    $tmpName = $info['tmp_name'] ?? null;
    $content = is_string($tmpName) && is_file($tmpName) ? file_get_contents($tmpName) : false;

    $uploadedFiles[(string) $field] = [
        'name' => $info['name'] ?? null,
        'type' => $info['type'] ?? null,
        'content' => is_string($content) ? $content : null,
    ];
}

$logFile = getenv('TG_TEST_LOG_FILE');
if (is_string($logFile) && $logFile !== '') {
    $entry = json_encode(
        [
            'path' => $path,
            'method' => $method,
            'is_test_env' => $isTestEnv,
            'post' => $_POST,
            'files' => $uploadedFiles,
        ],
        JSON_THROW_ON_ERROR,
    );
    file_put_contents($logFile, $entry . "\n", FILE_APPEND | LOCK_EX);
}

$chatId = $_POST['chat_id'] ?? null;
if ($chatId === 'api_error_429') {
    http_response_code(429);
    header('Content-Type: application/json');
    echo json_encode(
        [
            'ok' => false,
            'error_code' => 429,
            'description' => 'Too Many Requests: retry after 30',
            'parameters' => ['retry_after' => 30],
        ],
        JSON_THROW_ON_ERROR,
    );

    return;
}

if ($chatId === 'api_error_migrate') {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(
        [
            'ok' => false,
            'error_code' => 400,
            'description' => 'Bad Request: group chat was upgraded to a supergroup chat',
            'parameters' => ['migrate_to_chat_id' => -1001234567890],
        ],
        JSON_THROW_ON_ERROR,
    );

    return;
}

if ($chatId === 'bad_gateway') {
    http_response_code(502);
    header('Content-Type: text/html');
    echo '<html><body>502 Bad Gateway</body></html>';

    return;
}

if ($chatId === 'empty_body') {
    http_response_code(200);

    return;
}

header('Content-Type: application/json');

if ($method === 'getMe') {
    echo json_encode(
        [
            'ok' => true,
            'result' => [
                'id' => 123456,
                'is_bot' => true,
                'first_name' => 'TestBot',
                'is_test_env' => $isTestEnv,
                'uri' => $path,
            ],
        ],
        JSON_THROW_ON_ERROR,
    );

    return;
}

echo json_encode(
    [
        'ok' => true,
        'result' => [
            'method' => $method,
            'uri' => $path,
            'is_test_env' => $isTestEnv,
            'post' => $_POST,
            'files' => $uploadedFiles,
        ],
    ],
    JSON_THROW_ON_ERROR,
);
