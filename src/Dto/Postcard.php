<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class Postcard
{
    public function __construct(
        public string $url,
        public ?string $localPath = null,
        public ?string $sourceUrl = null,
    ) {
    }
}
