<?php

declare(strict_types=1);

namespace TelegramBot\Tests;

use PHPUnit\Framework\TestCase;
use TelegramBot\Telegram;

final class TelegramBuildersTest extends TestCase
{
    public function testReplyKeyboardMarkupOmitsNullOptionalKeys(): void
    {
        $keyboard = [[['text' => 'Yes'], ['text' => 'No']]];

        self::assertSame(
            ['keyboard' => $keyboard],
            Telegram::replyKeyboardMarkup($keyboard),
        );

        self::assertSame(
            [
                'keyboard' => $keyboard,
                'is_persistent' => true,
                'resize_keyboard' => true,
                'one_time_keyboard' => false,
                'input_field_placeholder' => 'Pick one',
                'selective' => true,
            ],
            Telegram::replyKeyboardMarkup(
                keyboard: $keyboard,
                isPersistent: true,
                resizeKeyboard: true,
                oneTimeKeyboard: false,
                inputFieldPlaceholder: 'Pick one',
                selective: true,
            ),
        );
    }

    public function testInlineKeyboardMarkup(): void
    {
        $rows = [
            [['text' => 'Docs', 'url' => 'https://core.telegram.org/bots/api']],
        ];

        self::assertSame(
            ['inline_keyboard' => $rows],
            Telegram::inlineKeyboardMarkup($rows),
        );
    }

    public function testReplyKeyboardRemove(): void
    {
        self::assertSame(['remove_keyboard' => true], Telegram::replyKeyboardRemove());
        self::assertSame(
            ['remove_keyboard' => true, 'selective' => false],
            Telegram::replyKeyboardRemove(selective: false),
        );
        self::assertSame(
            ['remove_keyboard' => true, 'selective' => true],
            Telegram::replyKeyboardRemove(selective: true),
        );
    }

    public function testForceReply(): void
    {
        self::assertSame(['force_reply' => true], Telegram::forceReply());
        self::assertSame(
            [
                'force_reply' => true,
                'input_field_placeholder' => 'Enter name...',
                'selective' => false,
            ],
            Telegram::forceReply(inputFieldPlaceholder: 'Enter name...', selective: false),
        );
    }

    public function testReplyParameters(): void
    {
        self::assertSame(
            ['message_id' => 42],
            Telegram::replyParameters(42),
        );

        $entities = [['type' => 'bold', 'offset' => 0, 'length' => 5]];
        self::assertSame(
            [
                'message_id' => 42,
                'chat_id' => '@my_channel',
                'allow_sending_without_reply' => true,
                'quote' => 'Hello',
                'quote_parse_mode' => 'HTML',
                'quote_entities' => $entities,
                'quote_position' => 3,
                'checklist_task_id' => 7,
            ],
            Telegram::replyParameters(
                messageId: 42,
                chatId: '@my_channel',
                allowSendingWithoutReply: true,
                quote: 'Hello',
                quoteParseMode: 'HTML',
                quoteEntities: $entities,
                quotePosition: 3,
                checklistTaskId: 7,
            ),
        );
    }

    public function testLinkPreviewOptionsAndDisableLinkPreview(): void
    {
        self::assertSame([], Telegram::linkPreviewOptions());

        self::assertSame(
            [
                'is_disabled' => false,
                'url' => 'https://example.com',
                'prefer_small_media' => true,
                'prefer_large_media' => false,
                'show_above_text' => true,
            ],
            Telegram::linkPreviewOptions(
                isDisabled: false,
                url: 'https://example.com',
                preferSmallMedia: true,
                preferLargeMedia: false,
                showAboveText: true,
            ),
        );

        self::assertSame(
            ['is_disabled' => true],
            Telegram::disableLinkPreview(),
        );
    }
}
