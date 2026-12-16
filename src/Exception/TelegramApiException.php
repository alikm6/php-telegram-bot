<?php

declare(strict_types=1);

namespace TelegramBot\Exception;

use Throwable;

class TelegramApiException extends TelegramException
{
    /**
     * @param array<string, mixed>|null $responseParameters
     * @param array<string, mixed>|null $decodedResponse
     */
    public function __construct(
        string $description,
        public readonly string $method,
        public readonly int $errorCode = 0,
        public readonly ?array $responseParameters = null,
        public readonly ?string $rawResponse = null,
        public readonly ?array $decodedResponse = null,
        public readonly int $httpStatusCode = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($description, $errorCode, $previous);
    }

    public function getRetryAfter(): ?int
    {
        $retryAfter = $this->responseParameters['retry_after'] ?? null;

        return is_int($retryAfter) ? $retryAfter : null;
    }

    public function getMigrateToChatId(): ?int
    {
        $migrateToChatId = $this->responseParameters['migrate_to_chat_id'] ?? null;

        return is_int($migrateToChatId) ? $migrateToChatId : null;
    }
}
