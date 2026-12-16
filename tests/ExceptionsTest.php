<?php

declare(strict_types=1);

namespace TelegramBot\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use TelegramBot\Exception\TelegramApiException;
use TelegramBot\Exception\TelegramBatchException;
use TelegramBot\Exception\TelegramException;
use TelegramBot\Exception\TelegramSecurityException;
use TelegramBot\Exception\TelegramTransportException;

final class ExceptionsTest extends TestCase
{
    public function testExceptionHierarchy(): void
    {
        $base = new TelegramException('base');
        $security = new TelegramSecurityException('forbidden');
        $transport = new TelegramTransportException('network', 'getMe');
        $api = new TelegramApiException('bad request', 'sendMessage', 400);
        $batch = new TelegramBatchException('sendMessage', [], []);

        self::assertInstanceOf(RuntimeException::class, $base);
        self::assertInstanceOf(TelegramException::class, $security);
        self::assertInstanceOf(TelegramException::class, $transport);
        self::assertInstanceOf(TelegramException::class, $api);
        self::assertInstanceOf(TelegramException::class, $batch);
    }

    public function testTransportExceptionProperties(): void
    {
        $previous = new RuntimeException('inner');
        $e = new TelegramTransportException(
            'Connection timed out',
            'sendMessage',
            28,
            504,
            'partial-raw',
            $previous,
        );

        self::assertSame('Connection timed out', $e->getMessage());
        self::assertSame(28, $e->getCode());
        self::assertSame('sendMessage', $e->method);
        self::assertSame(28, $e->curlErrorCode);
        self::assertSame(504, $e->httpStatusCode);
        self::assertSame('partial-raw', $e->rawResponse);
        self::assertSame($previous, $e->getPrevious());

        $httpOnly = new TelegramTransportException('Bad Gateway', 'getMe', 0, 502, '<html>502</html>');
        self::assertSame(0, $httpOnly->curlErrorCode);
        self::assertSame(502, $httpOnly->httpStatusCode);
        self::assertSame(502, $httpOnly->getCode());
    }

    public function testApiExceptionPropertiesAndHelpers(): void
    {
        $decoded = [
            'ok' => false,
            'error_code' => 429,
            'description' => 'Too Many Requests: retry after 15',
            'parameters' => [
                'retry_after' => 15,
                'migrate_to_chat_id' => -100999888777,
            ],
        ];
        $raw = '{"ok":false}';

        $e = new TelegramApiException(
            'Too Many Requests: retry after 15',
            'sendMessage',
            429,
            $decoded['parameters'],
            $raw,
            $decoded,
            429,
        );

        self::assertSame('Too Many Requests: retry after 15', $e->getMessage());
        self::assertSame(429, $e->getCode());
        self::assertSame('sendMessage', $e->method);
        self::assertSame(429, $e->errorCode);
        self::assertSame(429, $e->httpStatusCode);
        self::assertSame($decoded['parameters'], $e->responseParameters);
        self::assertSame($raw, $e->rawResponse);
        self::assertSame($decoded, $e->decodedResponse);
        self::assertSame(15, $e->getRetryAfter());
        self::assertSame(-100999888777, $e->getMigrateToChatId());
    }

    public function testApiExceptionHelpersReturnNullWhenMissingOrNonInt(): void
    {
        $withoutParams = new TelegramApiException('Not Found', 'getChat', 404);
        self::assertSame(0, $withoutParams->httpStatusCode);
        self::assertNull($withoutParams->getRetryAfter());
        self::assertNull($withoutParams->getMigrateToChatId());

        $nonIntParams = new TelegramApiException(
            'Bad Request',
            'sendMessage',
            400,
            ['retry_after' => '30', 'migrate_to_chat_id' => '12345'],
        );
        self::assertNull($nonIntParams->getRetryAfter());
        self::assertNull($nonIntParams->getMigrateToChatId());
    }

    public function testBatchExceptionDefaultsAndCustomMessage(): void
    {
        $err1 = new TelegramApiException('Forbidden', 'sendMessage', 403);
        $err2 = new TelegramTransportException('Timeout', 'sendMessage', 28);

        $results = ['ok_user' => ['message_id' => 1]];
        $errors = ['blocked_user' => $err1, 'timeout_user' => $err2];

        $batch = new TelegramBatchException('sendMessage', $results, $errors);

        self::assertSame('sendMessage', $batch->method);
        self::assertSame($results, $batch->getResults());
        self::assertSame($errors, $batch->getErrors());
        self::assertSame("Batch request 'sendMessage' failed with 2 error(s).", $batch->getMessage());
        self::assertSame($err1, $batch->getPrevious());
        self::assertSame(0, $batch->getCode());

        $explicitPrev = new RuntimeException('root');
        $custom = new TelegramBatchException('sendPhoto', [], [], 'Custom failure', $explicitPrev);
        self::assertSame('Custom failure', $custom->getMessage());
        self::assertSame($explicitPrev, $custom->getPrevious());
    }
}
