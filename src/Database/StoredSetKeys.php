<?php

declare(strict_types=1);

namespace App\Database;

use RuntimeException;
use SplTempFileObject;

/**
 * One slice of a request-local buffer. A category scan can contain millions
 * of movie/collection links. Keep short values inline and let PHP spill the
 * long lists to a temporary file after 8 MiB. No persistent index to rebuild.
 */
final readonly class StoredSetKeys
{
    private function __construct(
        private SplTempFileObject $buffer,
        private int $offset,
        private int $length,
    ) {
    }

    public static function store(string $keys, ?SplTempFileObject &$buffer): string|self
    {
        $length = strlen($keys);
        if ($length <= 256) {
            return $keys;
        }
        $buffer ??= new SplTempFileObject(8 * 1024 * 1024);
        $offset = $buffer->ftell();
        if ($offset === false || $buffer->fwrite($keys) !== $length) {
            throw new RuntimeException('Could not buffer collection membership.');
        }

        return new self($buffer, $offset, $length);
    }

    public function __toString(): string
    {
        if ($this->buffer->fseek($this->offset) !== 0) {
            throw new RuntimeException('Could not seek to collection membership.');
        }
        $keys = $this->buffer->fread($this->length);
        if ($keys === false || strlen($keys) !== $this->length) {
            throw new RuntimeException('Could not read collection membership.');
        }

        return $keys;
    }
}
