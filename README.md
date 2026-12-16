# PHP Telegram Bot API

A strict PHP 8.3+ client for the [Telegram Bot API](https://core.telegram.org/bots/api) (Bot API **10.5**, Client **v2.1.0**) with typed options, structured exceptions, concurrent batching, and webhook security helpers.

## Requirements

- **PHP `^8.3`** (64-bit PHP recommended for 64-bit Telegram user and chat IDs)
- **`ext-curl`** and **`ext-json`**
- **`php-curl-class/php-curl-class` `^13.0`**
- `exec()` enabled and `curl` CLI available on `PATH` (only required when using `RequestOptions::background()`)
- Composer

## Installation

```console
composer require alikm6/php-telegram-bot:^2.1
```

## Quick Start

```php
<?php

declare(strict_types=1);

use TelegramBot\RequestOptions;
use TelegramBot\ReturnType;
use TelegramBot\Telegram;

$tg = new Telegram('123456789:your-bot-token');

// Optionally set client-wide default RequestOptions:
$tg = new Telegram(
    '123456789:your-bot-token',
    new RequestOptions(returnType: ReturnType::ResultObject),
);

$me = $tg->getMe();
```

### `ReturnType` and `RequestOptions`

Every Bot API method accepts an optional `?RequestOptions $options = null` argument to override the client's default `RequestOptions`:

```php
use TelegramBot\RequestOptions;
use TelegramBot\ReturnType;

$options = new RequestOptions(
    returnType: ReturnType::ResultArray, // default
    runInBackground: false,              // default
);

// Fluent immutable helpers:
$asObject = $options->withReturnType(ReturnType::ResultObject);
$inBackground = RequestOptions::background(); // returns null immediately
```

Available `TelegramBot\ReturnType` cases:

| Case | Value | Returned value on success |
|---|---|---|
| `ReturnType::ResultArray` | `'result_array'` | Decoded `result` field as an associative `array` (default) |
| `ReturnType::ResultObject` | `'result_object'` | Decoded `result` field as `stdClass` / scalar / `array` |
| `ReturnType::RawResponse` | `'response'` | Raw JSON response `string` |
| `ReturnType::ResponseArray` | `'response_array'` | Full decoded Telegram response envelope (`ok`, `result`, ...) as an `array` |
| `ReturnType::ResponseObject` | `'response_object'` | Full decoded Telegram response envelope as `stdClass` |

## Calling Bot API Methods

All 194 Telegram Bot API methods follow the signature `(array $parameters = [], ?RequestOptions $options = null): mixed`:

```php
use CURLFile;
use TelegramBot\RequestOptions;
use TelegramBot\ReturnType;

// Send a text message (default: ResultArray)
$message = $tg->sendMessage([
    'chat_id' => 123456789,
    'text' => 'Hello from v2.1!',
]);

// Upload a file using CURLFile (booleans & nested arrays are normalized automatically)
$photo = $tg->sendPhoto([
    'chat_id' => 123456789,
    'photo' => new CURLFile('/path/to/photo.jpg'),
    'disable_notification' => true,
    'reply_markup' => Telegram::inlineKeyboardMarkup([
        [['text' => 'Open', 'url' => 'https://core.telegram.org/bots/api']],
    ]),
]);

// Override return type for a single call
$responseObj = $tg->getMe(
    options: new RequestOptions(returnType: ReturnType::ResponseObject),
);

// Fire-and-forget background request (returns null immediately)
$tg->sendChatAction(
    ['chat_id' => 123456789, 'action' => 'typing'],
    RequestOptions::background(),
);
```

## Concurrent Batching (`sendBatch()`)

Use `sendBatch()` to dispatch multiple requests for the same Bot API method concurrently via `MultiCurl`. Original `int|string` keys are preserved in both the returned results and any `TelegramBatchException`:

```php
use TelegramBot\Exception\TelegramBatchException;

try {
    $results = $tg->sendBatch('sendMessage', [
        'alice' => ['chat_id' => 111111, 'text' => 'Message 1'],
        'bob' => ['chat_id' => 222222, 'text' => 'Message 2'],
    ]);
} catch (TelegramBatchException $e) {
    // Successful items remain accessible under their original keys:
    $succeeded = $e->getResults(); // e.g. ['alice' => [...]]
    $failed = $e->getErrors();     // e.g. ['bob' => TelegramApiException]
}
```

## Error Handling & Observability

In v2.1.0, failed API and transport calls throw typed exceptions extending `TelegramBot\Exception\TelegramException` (which extends `\RuntimeException`):

- `TelegramBot\Exception\TelegramApiException` — Telegram returned JSON with `"ok": false` (even on HTTP 4xx/5xx):
  - Properties: `$method`, `$errorCode` (Telegram Bot API `error_code`), `$httpStatusCode`, `$responseParameters`, `$rawResponse`, `$decodedResponse`
  - Helpers: `getRetryAfter(): ?int`, `getMigrateToChatId(): ?int`
- `TelegramBot\Exception\TelegramTransportException` — cURL/network failure, invalid/empty response, JSON encode/decode failure, or background dispatch failure:
  - Properties: `$method`, `$curlErrorCode`, `$httpStatusCode`, `$rawResponse` (`getCode()` returns `$curlErrorCode !== 0 ? $curlErrorCode : $httpStatusCode`)
- `TelegramBot\Exception\TelegramBatchException` — one or more requests in `sendBatch()` failed:
  - Properties & getters: `$method`, `$results` / `getResults()`, `$errors` / `getErrors()`
- `TelegramBot\Exception\TelegramSecurityException` — thrown by `assertTelegramWebhook()` and `assertTelegramCrawler()`

You can also register an `onError` listener and inspect the last error/response:

```php
use TelegramBot\Exception\TelegramApiException;
use TelegramBot\Exception\TelegramException;
use TelegramBot\Exception\TelegramTransportException;

$tg->onError(function (TelegramException $error): void {
    error_log(sprintf('[%s] %s', $error->getCode(), $error->getMessage()));
});

try {
    $tg->sendMessage(['chat_id' => 123456789, 'text' => 'Hi']);
} catch (TelegramApiException $e) {
    $retryAfter = $e->getRetryAfter();
    $migrateTo = $e->getMigrateToChatId();
} catch (TelegramTransportException $e) {
    $raw = $tg->getLastResponse();
    $lastError = $tg->getLastError();
}
```

## Webhook Parsing

`parseUpdate(?array $update = null): ?array` reads `php://input` (or accepts an already-decoded update array), returns `null` when empty or invalid JSON, and extracts the user ID and chat ID:

```php
$update = $tg->parseUpdate();
if ($update !== null) {
    $userId = $tg->getUpdateUserId(); // ?int
    $chatId = $tg->getUpdateChatId(); // ?int
    $botId = $tg->getBotId();        // ?int
}
```

## Webhook & Crawler Security Helpers

None of the v2.x security helpers call `die()` or `exit()`. Use the assertion helpers to fail with `TelegramSecurityException` (so your framework or entrypoint controls the HTTP response), or use the boolean predicates directly:

```php
use TelegramBot\Exception\TelegramSecurityException;
use TelegramBot\Telegram;

// Assert both official webhook IPv4 range and X-Telegram-Bot-Api-Secret-Token header:
try {
    Telegram::assertTelegramWebhook(secretToken: $_ENV['WEBHOOK_SECRET']);
} catch (TelegramSecurityException $e) {
    http_response_code(403);
    exit;
}

// Assert official Telegram DC / link-preview crawler IPv4/IPv6 ranges:
Telegram::assertTelegramCrawler();
```

Available constants and static methods:

- `Telegram::TELEGRAM_WEBHOOK_CIDRS` — official webhook IPv4 CIDR list
- `Telegram::TELEGRAM_CIDRS` — all official Telegram server, DC, and crawler IPv4/IPv6 CIDRs
- `Telegram::assertTelegramWebhook(?string $secretToken = null, ?string $ip = null, array $allowedCidrs = Telegram::TELEGRAM_WEBHOOK_CIDRS): void`
- `Telegram::assertTelegramCrawler(?string $ip = null, array $allowedCidrs = Telegram::TELEGRAM_CIDRS): void`
- `Telegram::isTelegramIp(?string $ip = null, array $allowedCidrs = Telegram::TELEGRAM_WEBHOOK_CIDRS): bool`
- `Telegram::isTelegramCrawlerIp(?string $ip = null, array $allowedCidrs = Telegram::TELEGRAM_CIDRS): bool`
- `Telegram::verifyWebhookSecretToken(string $expectedToken, ?string $providedToken = null): bool`
- `Telegram::isTelegramWebhook(?string $secretToken = null, ?string $ip = null, array $allowedCidrs = Telegram::TELEGRAM_WEBHOOK_CIDRS): bool`

When `$ip` is `null`, only `$_SERVER['REMOTE_ADDR']` is inspected (never spoofable `X-Forwarded-For` or `Client-IP` headers). Behind a reverse proxy or CDN, configure your web server (e.g., Nginx `set_real_ip_from`) to restore the client IP.

## Typed Static Array Builders

Static builders accept typed PHP 8.3 parameters (ideal with named arguments), omit `null` optional keys, and return `array<string, mixed>` ready to pass directly to API methods:

```php
use TelegramBot\Telegram;

$tg->sendMessage([
    'chat_id' => 123456789,
    'text' => 'Choose an option:',
    'reply_markup' => Telegram::replyKeyboardMarkup(
        keyboard: [[['text' => 'Option A'], ['text' => 'Option B']]],
        resizeKeyboard: true,
        oneTimeKeyboard: true,
    ),
    'reply_parameters' => Telegram::replyParameters(
        messageId: 42,
        allowSendingWithoutReply: true,
    ),
    'link_preview_options' => Telegram::disableLinkPreview(),
]);
```

Available builders:

- `Telegram::replyKeyboardMarkup(array $keyboard, ?bool $isPersistent = null, ?bool $resizeKeyboard = null, ?bool $oneTimeKeyboard = null, ?string $inputFieldPlaceholder = null, ?bool $selective = null): array`
- `Telegram::inlineKeyboardMarkup(array $inlineKeyboard): array`
- `Telegram::replyKeyboardRemove(?bool $selective = null): array`
- `Telegram::forceReply(?string $inputFieldPlaceholder = null, ?bool $selective = null): array`
- `Telegram::replyParameters(int $messageId, int|string|null $chatId = null, ?bool $allowSendingWithoutReply = null, ?string $quote = null, ?string $quoteParseMode = null, ?array $quoteEntities = null, ?int $quotePosition = null, ?int $checklistTaskId = null): array`
- `Telegram::linkPreviewOptions(?bool $isDisabled = null, ?string $url = null, ?bool $preferSmallMedia = null, ?bool $preferLargeMedia = null, ?bool $showAboveText = null): array`
- `Telegram::disableLinkPreview(): array`

## Configuration & File Downloads

```php
$tg->setTimeout(60)
    ->setConnectTimeout(10)
    ->setApiUrl('http://127.0.0.1:8081') // Self-hosted Local Bot API Server
    ->useTestEnvironment(false)
    ->setProxy('socks5h://127.0.0.1', 1080); // Pass null to clear proxy

$file = $tg->getFile(['file_id' => $fileId]);
$downloadUrl = $tg->getFileUrl($file['file_path']);
$botId = $tg->getBotId();
```

## Development Checks

Run the full quality and test suite:

```console
composer check
```

Or run individual checks:

- `composer lint` — PHP parallel syntax lint (`src/` and `tests/`)
- `composer analyse` — PHPStan static analysis (`level: max`, PHP 8.3)
- `composer format:check` — Laravel Pint PER coding style check (`composer format` to fix)
- `composer test` — PHPUnit 11 test suite

## Upgrading from v1.x to v2.0

| Area | v1.x | v2.0.0 |
|---|---|---|
| PHP & HTTP client | PHP `>=7.4`, `php-curl-class` v9 | PHP `^8.3` (`strict_types=1`), `php-curl-class` `^13.0` |
| Request options | Associative array (`['return' => 'result_object', 'run_in_background' => true]`) + `validate_options()` | `RequestOptions` + `ReturnType` enum (`new RequestOptions(ReturnType::ResultObject)`, `RequestOptions::background()`) |
| Error handling | Returned `false`; `send_error` / `$ch_error_id` / `dispatch_send_error()` / `truncate_text()` | Throws `TelegramApiException`, `TelegramTransportException`, `TelegramBatchException`, `TelegramSecurityException`; `send_error` removed |
| `onError()` & `getLastError()` | Received/returned `array` | `onError(callable(TelegramException): void)`, `getLastError(): ?TelegramException` |
| Concurrent batching | List auto-detection or `'multi' => true` in API methods | Explicit `$tg->sendBatch($method, $requests, ?RequestOptions $options)` |
| Update IDs | Public properties `$tg->update_from`, `$tg->update_from_chat` | Encapsulated getters `$tg->getUpdateUserId()`, `$tg->getUpdateChatId()` |
| `parseUpdate()` | Returned `false` on empty/invalid input | Returns `?array` (`null` on empty/invalid input) |
| Security helpers | `limit_access_to_telegram_only()` / `limit_access_to_telegram_crawler()` called `die()` / `exit()` | `assertTelegramWebhook()` / `assertTelegramCrawler()` throw `TelegramSecurityException` |
| Static builders | Returned JSON strings; forced `'selective' => false`; included `ephemeralMessageParameters()` & `inputRichMessage()` | Typed named-argument methods returning `array`; removed `encode_json()`, `ephemeralMessageParameters()`, `inputRichMessage()` |
| Naming | Mixed `snake_case` and `camelCase` | 100% `camelCase` methods, parameters, and private properties (Bot API method & parameter payload keys unchanged) |

## License

This package is licensed under the MIT License. See the `LICENSE` file for details.
