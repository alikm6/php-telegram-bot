<?php

declare(strict_types=1);

namespace TelegramBot\Tests;

use CURLFile;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use TelegramBot\Exception\TelegramApiException;
use TelegramBot\Exception\TelegramBatchException;
use TelegramBot\Exception\TelegramException;
use TelegramBot\Exception\TelegramTransportException;
use TelegramBot\RequestOptions;
use TelegramBot\ReturnType;
use TelegramBot\Telegram;

final class TelegramTransportIntegrationTest extends TestCase
{
    /** @var resource|null */
    private static $serverProcess = null;
    private static string $baseUrl = '';
    private static string $logFile = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            throw new RuntimeException("Unable to allocate free TCP port: {$errstr} ({$errno})");
        }

        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        if (!is_string($address) || !str_contains($address, ':')) {
            throw new RuntimeException('Failed to read allocated local port.');
        }

        self::$baseUrl = 'http://' . $address;

        $logFile = tempnam(sys_get_temp_dir(), 'tg_srv_log_');
        if ($logFile === false) {
            throw new RuntimeException('Failed to create temp log file for mock server.');
        }
        self::$logFile = $logFile;

        $router = __DIR__ . '/Fixtures/mock_telegram_server.php';
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ];

        $env = getenv();
        $env['TG_TEST_LOG_FILE'] = self::$logFile;

        $process = proc_open(
            [PHP_BINARY, '-S', $address, $router],
            $descriptors,
            $pipes,
            __DIR__,
            $env,
        );

        if (!is_resource($process)) {
            @unlink(self::$logFile);
            throw new RuntimeException('Failed to start PHP built-in mock server.');
        }

        self::$serverProcess = $process;

        $ready = false;

        for ($i = 0; $i < 50; $i++) {
            if (proc_get_status($process)['running'] === false) {
                break;
            }

            $ch = curl_init("http://{$address}/bot0:ready/getMe");
            if ($ch !== false) {
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, 100);
                curl_setopt($ch, CURLOPT_TIMEOUT_MS, 200);
                $body = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                if (is_string($body) && $code === 200) {
                    $ready = true;
                    break;
                }
            }

            usleep(50_000);
        }

        if (!$ready) {
            self::tearDownAfterClass();
            throw new RuntimeException("Mock server on {$address} did not become ready in time.");
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$serverProcess)) {
            proc_terminate(self::$serverProcess);
            proc_close(self::$serverProcess);
            self::$serverProcess = null;
        }

        if (self::$logFile !== '' && is_file(self::$logFile)) {
            @unlink(self::$logFile);
            self::$logFile = '';
        }

        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (self::$logFile !== '') {
            file_put_contents(self::$logFile, '');
        }
    }

    private function createClient(?RequestOptions $options = null): Telegram
    {
        $tg = new Telegram('123456:test-token', $options ?? new RequestOptions());
        $tg->setApiUrl(self::$baseUrl);

        return $tg;
    }

    public function testAllFiveReturnTypesAndTestEnvironment(): void
    {
        $tg = $this->createClient();

        $resultArray = $tg->getMe();
        self::assertIsArray($resultArray);
        self::assertSame(123456, $resultArray['id']);
        self::assertFalse($resultArray['is_test_env']);
        self::assertSame('/bot123456:test-token/getMe', $resultArray['uri']);

        $resultObject = $tg->getMe([], new RequestOptions(ReturnType::ResultObject));
        self::assertInstanceOf(stdClass::class, $resultObject);
        self::assertSame(123456, $resultObject->id);

        $raw = $tg->getMe([], new RequestOptions(ReturnType::RawResponse));
        self::assertIsString($raw);
        self::assertStringContainsString('"first_name":"TestBot"', $raw);

        $responseArray = $tg->getMe([], new RequestOptions(ReturnType::ResponseArray));
        self::assertIsArray($responseArray);
        self::assertTrue($responseArray['ok']);
        self::assertIsArray($responseArray['result']);
        self::assertSame('TestBot', $responseArray['result']['first_name']);

        $responseObject = $tg->getMe([], new RequestOptions(ReturnType::ResponseObject));
        self::assertInstanceOf(stdClass::class, $responseObject);
        self::assertTrue($responseObject->ok);
        self::assertInstanceOf(stdClass::class, $responseObject->result);
        self::assertSame('TestBot', $responseObject->result->first_name);

        $tg->useTestEnvironment();
        $testResult = $tg->sendMethod('getMe');
        self::assertIsArray($testResult);
        self::assertTrue($testResult['is_test_env']);
        self::assertSame('/bot123456:test-token/test/getMe', $testResult['uri']);

        self::assertNull($tg->getLastError());
        self::assertIsString($tg->getLastResponse());
    }

    public function testNonMultipartUrlEncodedBooleansAndNulls(): void
    {
        $tg = $this->createClient();

        $result = $tg->sendMessage([
            'chat_id' => 12345,
            'text' => 'hello',
            'disable_notification' => false,
            'protect_content' => true,
            'ignored_null' => null,
            'link_preview_options' => Telegram::disableLinkPreview(),
        ]);

        self::assertIsArray($result);
        self::assertIsArray($result['post']);
        self::assertSame('12345', $result['post']['chat_id']);
        self::assertSame('hello', $result['post']['text']);
        self::assertSame('false', $result['post']['disable_notification']);
        self::assertSame('true', $result['post']['protect_content']);
        self::assertArrayNotHasKey('ignored_null', $result['post']);
        self::assertSame('{"is_disabled":true}', $result['post']['link_preview_options']);
        self::assertSame([], $result['files']);
    }

    public function testMultipartUploadWithCurlFileBooleansAndNestedJson(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'tg_upload_');
        self::assertIsString($tmpFile);
        file_put_contents($tmpFile, 'hello-telegram-file');

        try {
            $tg = $this->createClient();

            $result = $tg->sendDocument([
                'chat_id' => 98765,
                'document' => new CURLFile($tmpFile, 'text/plain', 'greeting.txt'),
                'disable_notification' => false,
                'protect_content' => true,
                'ignored_null' => null,
                'reply_markup' => Telegram::inlineKeyboardMarkup([
                    [['text' => 'Open', 'url' => 'https://example.com']],
                ]),
            ]);

            self::assertIsArray($result);
            self::assertIsArray($result['post']);
            self::assertSame('98765', $result['post']['chat_id']);
            self::assertSame('false', $result['post']['disable_notification']);
            self::assertSame('true', $result['post']['protect_content']);
            self::assertArrayNotHasKey('ignored_null', $result['post']);
            self::assertSame(
                '{"inline_keyboard":[[{"text":"Open","url":"https://example.com"}]]}',
                $result['post']['reply_markup'],
            );

            self::assertIsArray($result['files']);
            self::assertIsArray($result['files']['document']);
            self::assertSame('greeting.txt', $result['files']['document']['name']);
            self::assertSame('text/plain', $result['files']['document']['type']);
            self::assertSame('hello-telegram-file', $result['files']['document']['content']);
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testHttp429ApiErrorThrowsTelegramApiExceptionAndInvokesOnError(): void
    {
        $tg = $this->createClient();

        /** @var list<TelegramException> $captured */
        $captured = [];
        $tg->onError(static function (TelegramException $e) use (&$captured): void {
            $captured[] = $e;
        });

        try {
            $tg->sendMessage(['chat_id' => 'api_error_429', 'text' => 'hi']);
            self::fail('Expected TelegramApiException was not thrown.');
        } catch (TelegramApiException $e) {
            self::assertSame('sendMessage', $e->method);
            self::assertSame(429, $e->errorCode);
            self::assertSame(429, $e->httpStatusCode);
            self::assertSame(429, $e->getCode());
            self::assertSame('Too Many Requests: retry after 30', $e->getMessage());
            self::assertSame(30, $e->getRetryAfter());
            self::assertNull($e->getMigrateToChatId());
            self::assertIsArray($e->decodedResponse);
            self::assertSame($e, $tg->getLastError());
            self::assertIsString($tg->getLastResponse());
            self::assertStringContainsString('"error_code":429', $tg->getLastResponse());
            self::assertSame([$e], $captured);
        }
    }

    public function testHttp400MigrateApiErrorExposesMigrateToChatId(): void
    {
        $tg = $this->createClient();

        try {
            $tg->sendMessage(['chat_id' => 'api_error_migrate', 'text' => 'hi']);
            self::fail('Expected TelegramApiException was not thrown.');
        } catch (TelegramApiException $e) {
            self::assertSame(400, $e->errorCode);
            self::assertSame(400, $e->httpStatusCode);
            self::assertNull($e->getRetryAfter());
            self::assertSame(-1001234567890, $e->getMigrateToChatId());
        }
    }

    public function testNonJson502AndEmptyBodyThrowTelegramTransportException(): void
    {
        $tg = $this->createClient();

        /** @var list<TelegramException> $captured */
        $captured = [];
        $tg->onError(static function (TelegramException $e) use (&$captured): void {
            $captured[] = $e;
        });

        try {
            $tg->sendMessage(['chat_id' => 'bad_gateway', 'text' => 'hi']);
            self::fail('Expected TelegramTransportException was not thrown for 502 HTML.');
        } catch (TelegramTransportException $e) {
            self::assertSame('sendMessage', $e->method);
            self::assertSame(0, $e->curlErrorCode);
            self::assertSame(502, $e->httpStatusCode);
            self::assertSame(502, $e->getCode());
            self::assertSame('<html><body>502 Bad Gateway</body></html>', $e->rawResponse);
            self::assertSame($e, $tg->getLastError());
            self::assertCount(1, $captured);
        }

        try {
            $tg->sendMessage(['chat_id' => 'empty_body', 'text' => 'hi']);
            self::fail('Expected TelegramTransportException was not thrown for empty body.');
        } catch (TelegramTransportException $e) {
            self::assertSame('sendMessage', $e->method);
            self::assertSame(0, $e->curlErrorCode);
            self::assertSame(200, $e->httpStatusCode);
            self::assertSame(200, $e->getCode());
            self::assertSame('Empty response received from Telegram API.', $e->getMessage());
            self::assertSame($e, $tg->getLastError());
            self::assertCount(2, $captured);
        }
    }

    public function testUnreachablePortThrowsTelegramTransportException(): void
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertNotFalse($socket);
        $unusedAddress = stream_socket_get_name($socket, false);
        fclose($socket);
        self::assertIsString($unusedAddress);

        $tg = (new Telegram('123456:test-token'))
            ->setApiUrl('http://' . $unusedAddress)
            ->setConnectTimeout(1)
            ->setTimeout(2);

        try {
            $tg->getMe();
            self::fail('Expected TelegramTransportException was not thrown for unreachable port.');
        } catch (TelegramTransportException $e) {
            self::assertSame('getMe', $e->method);
            self::assertGreaterThan(0, $e->curlErrorCode);
            self::assertSame(0, $e->httpStatusCode);
            self::assertSame($e->curlErrorCode, $e->getCode());
        }
    }

    public function testSendBatchEmptyAndSuccessPreservingKeys(): void
    {
        $tg = $this->createClient();

        self::assertSame([], $tg->sendBatch('sendMessage', []));

        $results = $tg->sendBatch('sendMessage', [
            'first' => ['chat_id' => '100', 'text' => 'one'],
            42 => ['chat_id' => '200', 'text' => 'two'],
        ]);

        self::assertSame(['first', 42], array_keys($results));
        self::assertIsArray($results['first']);
        self::assertIsArray($results[42]);
        self::assertIsArray($results['first']['post']);
        self::assertIsArray($results[42]['post']);
        self::assertSame('one', $results['first']['post']['text']);
        self::assertSame('two', $results[42]['post']['text']);
        self::assertNull($tg->getLastError());
    }

    public function testSendBatchPartialFailureThrowsTelegramBatchException(): void
    {
        $tg = $this->createClient();

        /** @var list<TelegramException> $captured */
        $captured = [];
        $tg->onError(static function (TelegramException $e) use (&$captured): void {
            $captured[] = $e;
        });

        try {
            $tg->sendBatch('sendMessage', [
                'ok_item' => ['chat_id' => '100', 'text' => 'hello'],
                'rate_limited' => ['chat_id' => 'api_error_429', 'text' => 'wait'],
                'gateway_err' => ['chat_id' => 'bad_gateway', 'text' => 'oops'],
            ]);
            self::fail('Expected TelegramBatchException was not thrown.');
        } catch (TelegramBatchException $e) {
            self::assertSame('sendMessage', $e->method);
            self::assertSame($e, $tg->getLastError());

            $results = $e->getResults();
            $errors = $e->getErrors();

            self::assertArrayHasKey('ok_item', $results);
            self::assertIsArray($results['ok_item']);
            self::assertArrayNotHasKey('rate_limited', $results);
            self::assertArrayNotHasKey('gateway_err', $results);

            self::assertSame(['rate_limited', 'gateway_err'], array_keys($errors));
            self::assertInstanceOf(TelegramApiException::class, $errors['rate_limited']);
            self::assertSame(429, $errors['rate_limited']->errorCode);
            self::assertSame(429, $errors['rate_limited']->httpStatusCode);
            self::assertSame(30, $errors['rate_limited']->getRetryAfter());
            self::assertInstanceOf(TelegramTransportException::class, $errors['gateway_err']);
            self::assertSame(0, $errors['gateway_err']->curlErrorCode);
            self::assertSame(502, $errors['gateway_err']->httpStatusCode);

            self::assertCount(2, $captured);
            self::assertSame($errors['rate_limited'], $captured[0]);
            self::assertSame($errors['gateway_err'], $captured[1]);
        }
    }

    public function testOnErrorAcceptsNonClosureCallableAndCanBeCleared(): void
    {
        $tg = $this->createClient();

        $collector = new class {
            /** @var list<TelegramException> */
            public array $errors = [];

            public function __invoke(TelegramException $e): void
            {
                $this->errors[] = $e;
            }
        };

        $tg->onError($collector);

        try {
            $tg->sendMessage(['chat_id' => 'api_error_429', 'text' => 'hi']);
            self::fail('Expected TelegramApiException was not thrown.');
        } catch (TelegramApiException) {
        }

        self::assertCount(1, $collector->errors);

        $tg->onError(null);

        try {
            $tg->sendMessage(['chat_id' => 'api_error_429', 'text' => 'hi']);
            self::fail('Expected TelegramApiException was not thrown.');
        } catch (TelegramApiException) {
        }

        self::assertCount(1, $collector->errors);
    }

    public function testRunInBackgroundDeliversRequestToServer(): void
    {
        $tg = $this->createClient();

        $return = $tg->sendMessage(
            ['chat_id' => '777', 'text' => 'async hello', 'disable_notification' => false],
            RequestOptions::background(),
        );

        self::assertNull($return);

        $logged = null;
        for ($i = 0; $i < 60; $i++) {
            $raw = file_get_contents(self::$logFile);
            if (is_string($raw) && trim($raw) !== '') {
                $lines = explode("\n", trim($raw));
                $decoded = json_decode($lines[0], true);
                if (is_array($decoded)) {
                    $logged = $decoded;
                    break;
                }
            }
            usleep(50_000);
        }

        self::assertIsArray($logged, 'Background curl request did not reach the mock server in time.');
        self::assertSame('sendMessage', $logged['method']);
        self::assertIsArray($logged['post']);
        self::assertSame('777', $logged['post']['chat_id']);
        self::assertSame('async hello', $logged['post']['text']);
        self::assertSame('false', $logged['post']['disable_notification']);
    }
}
