<?php

declare(strict_types=1);

namespace Fixroom;

/** Whether Fixroom took the feedback: the ticket's id, or why not. */
final class FeedbackResult
{
    private function __construct(
        public readonly bool $ok,
        public readonly ?string $id = null,
        public readonly ?int $status = null,
        public readonly ?string $error = null,
    ) {
    }

    public static function accepted(string $id): self
    {
        return new self(true, $id);
    }

    public static function failed(string $error, ?int $status = null): self
    {
        return new self(false, null, $status, $error);
    }
}
