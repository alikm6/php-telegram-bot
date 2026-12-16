<?php

declare(strict_types=1);

namespace TelegramBot;

final readonly class RequestOptions
{
    public function __construct(
        public ReturnType $returnType = ReturnType::ResultArray,
        public bool $runInBackground = false,
    ) {}

    public static function background(ReturnType $returnType = ReturnType::ResultArray): self
    {
        return new self($returnType, true);
    }

    public function withReturnType(ReturnType $returnType): self
    {
        return new self($returnType, $this->runInBackground);
    }

    public function withRunInBackground(bool $runInBackground = true): self
    {
        return new self($this->returnType, $runInBackground);
    }
}
