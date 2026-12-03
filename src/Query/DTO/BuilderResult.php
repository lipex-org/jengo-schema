<?php

declare(strict_types=1);

namespace Jengo\Schema\Query\DTO;

final class BuilderResult
{
    public function __construct(
        public readonly array $rows,
        public readonly int $total,
        /**
         * Effective offset page for cursor-based requests (when the
         * request used "after" and a limit was set). Null otherwise.
         */
        public readonly ?int $effectivePage = null,
    ) {
    }
}
