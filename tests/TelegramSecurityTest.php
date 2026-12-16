<?php

declare(strict_types=1);

namespace TelegramBot\Tests;

use PHPUnit\Framework\TestCase;
use TelegramBot\Exception\TelegramSecurityException;
use TelegramBot\Telegram;

final class TelegramSecurityTest extends TestCase
{
    /** @var array<mixed, mixed> */
    private array $serverBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->serverBackup = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
        parent::tearDown();
    }

    public function testIsTelegramIp(): void
    {
        self::assertTrue(Telegram::isTelegramIp('149.154.160.1'));
        self::assertTrue(Telegram::isTelegramIp('91.108.4.5'));
        self::assertFalse(Telegram::isTelegramIp('8.8.8.8'));
        self::assertFalse(Telegram::isTelegramIp('not-an-ip'));
        self::assertFalse(Telegram::isTelegramIp(''));
        self::assertTrue(Telegram::isTelegramIp('10.0.0.5', ['10.0.0.0/24']));
        self::assertTrue(Telegram::isTelegramIp('192.168.1.10', ['192.168.1.10']));

        $_SERVER['REMOTE_ADDR'] = '149.154.167.50';
        self::assertTrue(Telegram::isTelegramIp());

        $_SERVER['REMOTE_ADDR'] = '1.2.3.4';
        self::assertFalse(Telegram::isTelegramIp());
    }

    public function testIsTelegramCrawlerIp(): void
    {
        self::assertTrue(Telegram::isTelegramCrawlerIp('185.76.151.10'));
        self::assertTrue(Telegram::isTelegramCrawlerIp('2001:b28:f23d::1'));
        self::assertTrue(Telegram::isTelegramCrawlerIp('2a0a:f280::1'));
        self::assertFalse(Telegram::isTelegramCrawlerIp('8.8.8.8'));
        self::assertFalse(Telegram::isTelegramCrawlerIp('2001:4860:4860::8888'));
    }

    public function testVerifyWebhookSecretToken(): void
    {
        self::assertTrue(Telegram::verifyWebhookSecretToken('secret-123', 'secret-123'));
        self::assertFalse(Telegram::verifyWebhookSecretToken('secret-123', 'wrong'));
        self::assertFalse(Telegram::verifyWebhookSecretToken('', ''));
        self::assertFalse(Telegram::verifyWebhookSecretToken('', 'anything'));

        unset($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN']);
        self::assertFalse(Telegram::verifyWebhookSecretToken('secret-123'));

        $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] = 'secret-123';
        self::assertTrue(Telegram::verifyWebhookSecretToken('secret-123'));
    }

    public function testIsTelegramWebhook(): void
    {
        unset($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN']);

        self::assertTrue(Telegram::isTelegramWebhook(null, '149.154.160.10'));
        self::assertFalse(Telegram::isTelegramWebhook(null, '8.8.8.8'));
        self::assertFalse(Telegram::isTelegramWebhook('my-secret', '149.154.160.10'));

        $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] = 'wrong-secret';
        self::assertFalse(Telegram::isTelegramWebhook('my-secret', '149.154.160.10'));

        $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] = 'my-secret';
        self::assertTrue(Telegram::isTelegramWebhook('my-secret', '149.154.160.10'));
    }

    public function testAssertTelegramWebhookPassesAndThrowsWithoutDying(): void
    {
        $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] = 'top-secret';

        Telegram::assertTelegramWebhook('top-secret', '149.154.160.10');
        Telegram::assertTelegramWebhook(null, '91.108.4.1');

        $this->expectException(TelegramSecurityException::class);
        $this->expectExceptionMessage('Request IP address is not an allowed Telegram webhook IP.');
        Telegram::assertTelegramWebhook('top-secret', '8.8.8.8');
    }

    public function testAssertTelegramWebhookThrowsOnInvalidSecretToken(): void
    {
        $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] = 'bad';

        $this->expectException(TelegramSecurityException::class);
        $this->expectExceptionMessage('Invalid or missing Telegram webhook secret token.');
        Telegram::assertTelegramWebhook('expected', '149.154.160.10');
    }

    public function testAssertTelegramCrawlerPassesAndThrowsWithoutDying(): void
    {
        Telegram::assertTelegramCrawler('2001:b28:f23d::1');

        $this->expectException(TelegramSecurityException::class);
        $this->expectExceptionMessage('Request IP address is not an allowed Telegram IP.');
        Telegram::assertTelegramCrawler('2001:4860:4860::8888');
    }
}
