<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ComplimentContext;

interface ComplimentGeneratorInterface
{
    public function generateCompliment(ComplimentContext $context): string;
}
