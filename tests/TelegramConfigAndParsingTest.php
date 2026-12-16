<?php

declare(strict_types=1);

namespace TelegramBot\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use TelegramBot\RequestOptions;
use TelegramBot\ReturnType;
use TelegramBot\Telegram;

final class TelegramConfigAndParsingTest extends TestCase
{
    public function testConstructorRejectsEmptyToken(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Telegram('');
    }

    public function testConstructorRejectsWhitespaceToken(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Telegram("   \t\n ");
    }

    public function testConstructorTrimsTokenAndAcceptsDefaultOptions(): void
    {
        $tg = new Telegram('  123456789:ABC_secret  ', new RequestOptions(ReturnType::ResponseArray));

        self::assertSame(123456789, $tg->getBotId());
        self::assertSame(
            'https://api.telegram.org/file/bot123456789:ABC_secret/photos/file_0.jpg',
            $tg->getFileUrl('photos/file_0.jpg'),
        );
    }

    public function testGetBotIdEdgeCases(): void
    {
        self::assertSame(42, (new Telegram('42:token'))->getBotId());
        self::assertNull((new Telegram('notanumber:token'))->getBotId());
        self::assertNull((new Telegram('nocolon'))->getBotId());
    }

    public function testSetTimeoutValidAndInvalid(): void
    {
        $tg = new Telegram('123:abc');
        self::assertSame($tg, $tg->setTimeout(15));

        $this->expectException(InvalidArgumentException::class);
        $tg->setTimeout(0);
    }

    public function testSetConnectTimeoutValidAndInvalid(): void
    {
        $tg = new Telegram('123:abc');
        self::assertSame($tg, $tg->setConnectTimeout(5));

        $this->expectException(InvalidArgumentException::class);
        $tg->setConnectTimeout(-1);
    }

    public function testSetApiUrlAndTestEnvironmentAndGetFileUrl(): void
    {
        $tg = new Telegram('123:abc');

        self::assertSame($tg, $tg->setApiUrl('  http://localhost:8081/// '));
        self::assertSame(
            'http://localhost:8081/file/bot123:abc/docs/readme.txt',
            $tg->getFileUrl('/docs/readme.txt'),
        );

        self::assertSame($tg, $tg->useTestEnvironment());
        self::assertSame(
            'http://localhost:8081/file/bot123:abc/test/docs/readme.txt',
            $tg->getFileUrl('docs/readme.txt'),
        );

        $tg->useTestEnvironment(false);
        self::assertSame(
            'http://localhost:8081/file/bot123:abc/docs/readme.txt',
            $tg->getFileUrl('docs/readme.txt'),
        );
    }

    public function testSetApiUrlRejectsInvalidUrl(): void
    {
        $tg = new Telegram('123:abc');

        $this->expectException(InvalidArgumentException::class);
        $tg->setApiUrl('not a url');
    }

    public function testSetApiUrlRejectsNonHttpScheme(): void
    {
        $tg = new Telegram('123:abc');

        $this->expectException(InvalidArgumentException::class);
        $tg->setApiUrl('ftp://api.telegram.org');
    }

    public function testGetFileUrlRejectsEmptyPath(): void
    {
        $tg = new Telegram('123:abc');

        $this->expectException(InvalidArgumentException::class);
        $tg->getFileUrl('///');
    }

    public function testSetProxyValidClearAndInvalidPort(): void
    {
        $tg = new Telegram('123:abc');

        self::assertSame($tg, $tg->setProxy('127.0.0.1', 8080, 'user', 'pass'));
        self::assertSame($tg, $tg->setProxy(null));
        self::assertSame($tg, $tg->setProxy('   '));

        $this->expectException(InvalidArgumentException::class);
        $tg->setProxy('127.0.0.1', 65536);
    }

    public function testSetProxyRejectsZeroPort(): void
    {
        $tg = new Telegram('123:abc');

        $this->expectException(InvalidArgumentException::class);
        $tg->setProxy('127.0.0.1', 0);
    }

    public function testParseUpdateExtractsAndResetsIdsAcrossUpdateTypes(): void
    {
        $tg = new Telegram('123:abc');

        self::assertNull($tg->getUpdateUserId());
        self::assertNull($tg->getUpdateChatId());

        $messageUpdate = [
            'update_id' => 1,
            'message' => [
                'message_id' => 10,
                'from' => ['id' => 111],
                'chat' => ['id' => -222],
                'text' => 'hi',
            ],
        ];
        self::assertSame($messageUpdate, $tg->parseUpdate($messageUpdate));
        self::assertSame(111, $tg->getUpdateUserId());
        self::assertSame(-222, $tg->getUpdateChatId());

        $callbackUpdate = [
            'update_id' => 2,
            'callback_query' => [
                'id' => 'cb1',
                'from' => ['id' => 333],
                'message' => ['chat' => ['id' => -444]],
            ],
        ];
        self::assertSame($callbackUpdate, $tg->parseUpdate($callbackUpdate));
        self::assertSame(333, $tg->getUpdateUserId());
        self::assertSame(-444, $tg->getUpdateChatId());

        $channelPostUpdate = [
            'update_id' => 3,
            'edited_channel_post' => [
                'message_id' => 5,
                'chat' => ['id' => -100555],
            ],
        ];
        self::assertSame($channelPostUpdate, $tg->parseUpdate($channelPostUpdate));
        self::assertNull($tg->getUpdateUserId());
        self::assertSame(-100555, $tg->getUpdateChatId());

        $chatMemberUpdate = [
            'update_id' => 4,
            'my_chat_member' => [
                'chat' => ['id' => -100666],
                'from' => ['id' => 777],
            ],
        ];
        self::assertSame($chatMemberUpdate, $tg->parseUpdate($chatMemberUpdate));
        self::assertSame(777, $tg->getUpdateUserId());
        self::assertSame(-100666, $tg->getUpdateChatId());

        $businessUpdate = [
            'update_id' => 5,
            'business_connection' => [
                'id' => 'bc1',
                'user' => ['id' => 888],
                'user_chat_id' => 999,
            ],
        ];
        self::assertSame($businessUpdate, $tg->parseUpdate($businessUpdate));
        self::assertSame(888, $tg->getUpdateUserId());
        self::assertSame(999, $tg->getUpdateChatId());

        self::assertNull($tg->parseUpdate([]));
        self::assertNull($tg->getUpdateUserId());
        self::assertNull($tg->getUpdateChatId());
    }
}
