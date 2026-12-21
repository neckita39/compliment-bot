<?php

declare(strict_types=1);

namespace App\Dto;

use App\Enum\Role;

final class ComplimentContext
{
    /**
     * @param string[] $previousCompliments
     * @param ?string $currentDateTime текущие дата и время — справка для модели,
     *                                 упоминать в тексте запрещено
     * @param ?string $occasion особый повод (праздник, ДР) — можно обыгрывать
     * @param ?string $dayFlavor редкий «колорит дня» (сезон, выходные)
     * @param ?string $newYearTask обязательное новогоднее задание для всех ролей
     * @param ?string $recipientLabel человекочитаемая метка получателя для алертов
     *                                админу (в генерацию не попадает)
     */
    public function __construct(
        public readonly ?string $name,
        public readonly Role $role,
        public readonly array $previousCompliments = [],
        public readonly ?string $profileNotes = null,
        public readonly ?string $currentDateTime = null,
        public readonly ?string $occasion = null,
        public readonly ?string $dayFlavor = null,
        public readonly ?string $styleInstruction = null,
        public readonly ?string $recipientLabel = null,
        public readonly ?string $newYearTask = null,
    ) {
    }
}
