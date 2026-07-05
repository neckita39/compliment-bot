<?php

declare(strict_types=1);

namespace App\Dto;

use App\Enum\Role;

final class ComplimentContext
{
    /**
     * @param string[] $previousCompliments
     * @param ?string $recipientLabel человекочитаемая метка получателя для алертов
     *                                админу (в генерацию не попадает)
     */
    public function __construct(
        public readonly ?string $name,
        public readonly Role $role,
        public readonly array $previousCompliments = [],
        public readonly ?string $profileNotes = null,
        public readonly ?string $dayContext = null,
        public readonly ?string $styleInstruction = null,
        public readonly ?string $recipientLabel = null,
    ) {
    }
}
