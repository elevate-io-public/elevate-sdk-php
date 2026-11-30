<?php

declare(strict_types=1);

namespace Elevate\Http;

/**
 * A run of bytes in an open file, which a request sends as its body.
 */
final readonly class FileRange
{
    /**
     * @param resource $handle a stream that seeks, such as one that `fopen()` returns for a file
     * @param int      $offset the position of the first byte
     * @param int      $length the number of bytes
     *
     * @throws \InvalidArgumentException the offset or the length is below zero
     */
    public function __construct(
        public mixed $handle,
        public int $offset,
        public int $length,
    ) {
        if ($offset < 0 || $length < 0) {
            throw new \InvalidArgumentException('The offset and the length of a file range are zero or more.');
        }
    }
}
