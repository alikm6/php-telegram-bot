<?php

declare(strict_types=1);

namespace TelegramBot\Exception;

use Throwable;

class TelegramBatchException extends TelegramException
{
    /**
     * @param array<int|string, mixed> $results
     * @param array<int|string, TelegramException> $errors
     */
    public function __construct(
        public readonly string $method,
        public readonly array $results,
        public readonly array $errors,
        ?string $message = null,
        ?Throwable $previous = null,
    ) {
        $resolvedMessage = $message ?? sprintf("Batch request '%s' failed with %d error(s).", $method, count($errors));
        $resolvedPrevious = $previous ?? ($errors !== [] ? reset($errors) : null);

        parent::__construct($resolvedMessage, 0, $resolvedPrevious);
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getResults(): array
    {
        return $this->results;
    }

    /**
     * @return array<int|string, TelegramException>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }
}
