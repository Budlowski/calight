<?php

declare(strict_types=1);

namespace App\Infrastructure\WebDav;

final readonly class WebDavResponse
{
    /** @param array<string,string> $headers Kopfzeilen mit kleingeschriebenen Namen */
    public function __construct(public int $status, public array $headers, public string $body, public string $url)
    {
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
