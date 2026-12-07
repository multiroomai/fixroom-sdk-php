<?php

declare(strict_types=1);

namespace Fixroom\Transport;

/** What Fixroom answered. `status` 0 means no answer at all (`error` says why). */
final class Response
{
    /**
     * @param array<string, string> $headers lowercase names
     */
    public function __construct(
        public readonly int $status,
        public readonly string $body = '',
        public readonly array $headers = [],
        public readonly ?string $error = null,
    ) {
    }

    public static function unreachable(string $error): self
    {
        return new self(0, '', [], $error);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** @return array<string, mixed> */
    public function json(): array
    {
        $decoded = json_decode($this->body, true);
        return is_array($decoded) ? $decoded : [];
    }
}
