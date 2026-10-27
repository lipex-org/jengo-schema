<?php

declare(strict_types=1);

namespace Jengo\Schema\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final class UseSchema
{
    /**
     * @param class-string $schema The schema class name linked to the model.
     */
    public function __construct(
        public string $schema
    ) {
    }
}
