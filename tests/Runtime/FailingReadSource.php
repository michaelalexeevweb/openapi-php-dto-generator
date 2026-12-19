<?php

declare(strict_types=1);

namespace OpenapiPhpDtoGenerator\Tests\Runtime;

/**
 * A stream wrapper whose first read hands over a whole line and the start of the next, and whose
 * second read fails without the stream ever reaching its end — a connection that breaks mid-body.
 * The method names are the ones PHP calls on a stream wrapper.
 */
final class FailingReadSource
{
    /** @var resource|null */
    public $context;

    private int $reads = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): string|false
    {
        $this->reads++;

        return $this->reads === 1 ? "1\n2" : false;
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_tell(): int
    {
        return 0;
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        return $offset === 0;
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return [];
    }
}
