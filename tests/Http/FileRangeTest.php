<?php

declare(strict_types=1);

namespace Elevate\Tests\Http;

use Elevate\Http\FileRange;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class FileRangeTest extends TestCase
{
    #[TestWith([-1, 4])]
    #[TestWith([0, -1])]
    public function testRefusesAnOffsetOrALengthBelowZero(int $offset, int $length): void
    {
        $file = tmpfile();
        self::assertIsResource($file);

        $this->expectException(\InvalidArgumentException::class);

        new FileRange($file, $offset, $length);
    }
}
