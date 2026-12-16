<?php

declare(strict_types=1);

namespace TelegramBot\Tests;

use PHPUnit\Framework\TestCase;
use TelegramBot\RequestOptions;
use TelegramBot\ReturnType;

final class ReturnTypeAndRequestOptionsTest extends TestCase
{
    public function testReturnTypeCasesAndValues(): void
    {
        $expected = [
            'ResultArray' => 'result_array',
            'ResultObject' => 'result_object',
            'RawResponse' => 'response',
            'ResponseArray' => 'response_array',
            'ResponseObject' => 'response_object',
        ];

        $cases = ReturnType::cases();
        self::assertCount(5, $cases);

        $actual = [];
        foreach ($cases as $case) {
            $actual[$case->name] = $case->value;
        }

        self::assertSame($expected, $actual);
    }

    public function testRequestOptionsDefaults(): void
    {
        $options = new RequestOptions();

        self::assertSame(ReturnType::ResultArray, $options->returnType);
        self::assertFalse($options->runInBackground);
    }

    public function testRequestOptionsBackgroundFactory(): void
    {
        $defaultBg = RequestOptions::background();
        self::assertSame(ReturnType::ResultArray, $defaultBg->returnType);
        self::assertTrue($defaultBg->runInBackground);

        $rawBg = RequestOptions::background(ReturnType::RawResponse);
        self::assertSame(ReturnType::RawResponse, $rawBg->returnType);
        self::assertTrue($rawBg->runInBackground);
    }

    public function testRequestOptionsWithersAreImmutable(): void
    {
        $original = new RequestOptions();

        $withReturn = $original->withReturnType(ReturnType::ResponseObject);
        self::assertNotSame($original, $withReturn);
        self::assertSame(ReturnType::ResultArray, $original->returnType);
        self::assertFalse($original->runInBackground);
        self::assertSame(ReturnType::ResponseObject, $withReturn->returnType);
        self::assertFalse($withReturn->runInBackground);

        $withBg = $withReturn->withRunInBackground();
        self::assertNotSame($withReturn, $withBg);
        self::assertFalse($withReturn->runInBackground);
        self::assertSame(ReturnType::ResponseObject, $withBg->returnType);
        self::assertTrue($withBg->runInBackground);

        $withSync = $withBg->withRunInBackground(false);
        self::assertNotSame($withBg, $withSync);
        self::assertTrue($withBg->runInBackground);
        self::assertFalse($withSync->runInBackground);
        self::assertSame(ReturnType::ResponseObject, $withSync->returnType);
    }
}
