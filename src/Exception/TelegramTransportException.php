<?php

declare(strict_types=1);

namespace TelegramBot\Exception;

use Throwable;

class TelegramTransportException extends TelegramException
{
    public function __construct(
        string $message,
        public readonly string $method,
        public readonly int $errorCode = 0,
        public readonly ?string $rawResponse = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $errorCode, $previous);
    }
}
